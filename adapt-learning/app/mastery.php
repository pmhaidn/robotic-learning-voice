<?php
/**
 * Dạy học thích ứng: bản đồ kỹ năng, mức thành thạo của từng học sinh, lịch ôn tập ngắt quãng.
 * Vòng lặp: chẩn đoán (test đầu vào) → hồ sơ năng lực → chọn việc tiếp theo → phản hồi → ôn lại.
 * Kỹ năng = chủ đề của câu hỏi (hoặc tên chương), gom theo môn + khối.
 */
declare(strict_types=1);

const REVIEW_DAYS = [0, 1, 3, 7, 14, 30];   // hộp Leitner 0..5: số ngày đến lần ôn sau
const MASTERY_PRIOR = 0.35;

/** Bỏ tiền tố "Chương I.", "Chủ đề 2:", "Bài 3." khỏi tên kỹ năng */
function skill_norm(string $name): string
{
    $s = preg_replace('/^\s*(Chương|Chủ đề|Bài|Phần|Unit)\s+[IVXLC\d]+\s*[.:\-–]?\s*/iu', '', $name) ?? $name;
    $s = trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    return mb_substr($s !== '' ? $s : trim($name), 0, 120);
}

function skill_key(string $name): string
{
    return mb_substr(trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower(skill_norm($name))) ?? ''), 0, 120);
}

/** Kỹ năng của một câu hỏi (tạo mới nếu chưa có). null khi không xác định được chủ đề. */
function skill_id_for(array $q): ?int
{
    if (!empty($q['skill_id'])) return (int)$q['skill_id'];
    $name = trim((string)($q['topic'] ?? ''));
    $subject = $q['subject_id'] ?? null; $grade = $q['grade_id'] ?? null;
    if ($name === '' || in_array(mb_strtolower($name), ['khác', 'tổng hợp', 'chung'], true)) {
        $ch = row("SELECT ch.title, co.subject_id, co.grade_id FROM lesson_questions lq JOIN lessons l ON l.id = lq.lesson_id
                     JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id WHERE lq.question_id = ? LIMIT 1", [$q['id']]);
        if (!$ch) return null;
        $name = (string)$ch['title']; $subject = $subject ?: $ch['subject_id']; $grade = $grade ?: $ch['grade_id'];
    }
    $key = skill_key($name);
    if ($key === '') return null;
    $sid = (int)val('SELECT id FROM skills WHERE skey = ? AND subject_id <=> ? AND grade_id <=> ?', [$key, $subject, $grade]);
    if (!$sid) {
        q('INSERT IGNORE INTO skills (subject_id, grade_id, name, skey) VALUES (?, ?, ?, ?)', [$subject, $grade, skill_norm($name), $key]);
        $sid = (int)val('SELECT id FROM skills WHERE skey = ? AND subject_id <=> ? AND grade_id <=> ?', [$key, $subject, $grade]);
    }
    if ($sid) q('UPDATE questions SET skill_id = ? WHERE id = ?', [$sid, $q['id']]);
    return $sid ?: null;
}

/** Nhãn + lớp màu theo mức thành thạo (0..1) */
function mastery_level(?float $m): array
{
    if ($m === null) return ['Chưa có dữ liệu', 'm0'];
    if ($m >= 0.9) return ['Thành thạo', 'm4'];
    if ($m >= 0.7) return ['Khá vững', 'm3'];
    if ($m >= 0.4) return ['Đang tiến bộ', 'm2'];
    return ['Chưa vững', 'm1'];
}

function mastery_chip(?float $m, bool $withPct = true): string
{
    [$label, $cls] = mastery_level($m);
    return '<span class="mchip ' . $cls . '">' . e($label) . ($withPct && $m !== null ? ' · ' . (int)round($m * 100) . '%' : '') . '</span>';
}

function mastery_bar(?float $m): string
{
    [, $cls] = mastery_level($m);
    return '<span class="mbar ' . $cls . '"><span style="--w:' . ($m === null ? 0 : (int)round($m * 100)) . '%"></span></span>';
}

/**
 * Ghi một câu trả lời và cập nhật mức thành thạo. $f = tỉ lệ đúng 0..1.
 * $ref (vd "quiz:12:345") chống tính trùng khi một lượt làm bài được chấm lại.
 * Trả về skill_id nếu đã ghi, null nếu bỏ qua.
 */
function mastery_record(int $uid, array $q, float $f, string $source, ?string $ref = null): ?int
{
    $sid = skill_id_for($q);
    if (!$sid) return null;
    $f = max(0.0, min(1.0, $f));
    $ins = q('INSERT IGNORE INTO learn_events (user_id, question_id, skill_id, source, ref, score) VALUES (?, ?, ?, ?, ?, ?)',
        [$uid, $q['id'], $sid, $source, $ref, round($f, 3)]);
    if ($ref !== null && !$ins->rowCount()) return null;
    $cur = row('SELECT mastery, n FROM skill_mastery WHERE user_id = ? AND skill_id = ?', [$uid, $sid]);
    $m = $cur ? (float)$cur['mastery'] : MASTERY_PRIOR;
    $n = $cur ? (int)$cur['n'] : 0;
    $k = max(0.15, 0.45 / (1 + 0.3 * $n));
    $d = (string)($q['difficulty'] ?? 'medium');
    $w = $f >= 0.5 ? (['easy' => 0.8, 'hard' => 1.25][$d] ?? 1.0) : (['easy' => 1.25, 'hard' => 0.8][$d] ?? 1.0);
    $m = max(0.02, min(0.99, $m + $k * $w * ($f - $m)));
    q('INSERT INTO skill_mastery (user_id, skill_id, mastery, n, n_correct, last_at) VALUES (?, ?, ?, 1, ?, NOW())
       ON DUPLICATE KEY UPDATE mastery = VALUES(mastery), n = n + 1, n_correct = n_correct + VALUES(n_correct), last_at = NOW()',
        [$uid, $sid, round($m, 3), round($f, 3)]);
    return $sid;
}

/** Cập nhật lịch ôn (hộp Leitner) sau một lượt luyện của một kỹ năng; $score = tỉ lệ đúng trung bình của lượt */
function mastery_schedule(int $uid, int $sid, float $score): void
{
    $box = (int)(val('SELECT box FROM skill_mastery WHERE user_id = ? AND skill_id = ?', [$uid, $sid]) ?? 0);
    if ($score >= 0.8) $box = min(5, $box + 1);
    elseif ($score < 0.5) $box = 1;
    else $box = max(1, $box);
    q('UPDATE skill_mastery SET box = ?, due_at = DATE_ADD(NOW(), INTERVAL ? DAY) WHERE user_id = ? AND skill_id = ?', [$box, REVIEW_DAYS[$box], $uid, $sid]);
}

/** Ghi nhận cả một lượt làm bài (bài kiểm tra trong khóa, đề thi, test đầu vào) */
function mastery_from_attempt(string $source, int $attemptId, int $uid, array $layout, array $qs, array $answers, array $marks): void
{
    try {
        if (val('SELECT role FROM users WHERE id = ?', [$uid]) !== 'student') return;
        $per = [];
        foreach ($layout as $it) {
            $q = $qs[$it['q']] ?? null;
            if (!$q) continue;
            $m = $marks[$q['id']] ?? null;
            if (q_open($q) && (!$m || !empty($m['pending']))) continue; // chờ chấm xong mới tính
            $f = question_fraction($q, $answers[$q['id']] ?? null, $m);
            $sid = mastery_record($uid, $q, $f, $source, $source . ':' . $attemptId . ':' . $q['id']);
            if ($sid) $per[$sid][] = $f;
        }
        foreach ($per as $sid => $fs) mastery_schedule($uid, (int)$sid, array_sum($fs) / count($fs));
    } catch (Throwable $e) {
        log_error($e);
    }
}

/** Kỹ năng của một khóa học, theo thứ tự chương: [skill_id => ['id','name','chapter','n_q']] */
function course_skills(int $courseId): array
{
    $qs = rows("SELECT q.id, q.topic, q.subject_id, q.grade_id, q.skill_id, ch.sort_order ch_order, ch.id ch_id
                  FROM lesson_questions lq JOIN questions q ON q.id = lq.question_id JOIN lessons l ON l.id = lq.lesson_id AND l.status = 'published'
                  JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = ? ORDER BY ch.sort_order, ch.id, l.sort_order, lq.sort_order", [$courseId]);
    $out = [];
    foreach ($qs as $q) {
        $sid = skill_id_for($q);
        if (!$sid) continue;
        if (!isset($out[$sid])) $out[$sid] = ['id' => $sid, 'name' => '', 'order' => count($out), 'n_q' => 0];
        $out[$sid]['n_q']++;
    }
    if ($out) foreach (rows('SELECT id, name FROM skills WHERE id IN (' . in_list(array_keys($out)) . ')', array_keys($out)) as $s) $out[(int)$s['id']]['name'] = $s['name'];
    return $out;
}

/** Mức thành thạo của một học sinh: [skill_id => row] */
function user_mastery(int $uid, array $skillIds = []): array
{
    $sql = 'SELECT sm.*, s.name FROM skill_mastery sm JOIN skills s ON s.id = sm.skill_id WHERE sm.user_id = ?';
    $p = [$uid];
    if ($skillIds) { $sql .= ' AND sm.skill_id IN (' . in_list($skillIds) . ')'; $p = array_merge($p, array_values($skillIds)); }
    $out = [];
    foreach (rows($sql, $p) as $r) $out[(int)$r['skill_id']] = $r;
    return $out;
}

/** Câu hỏi học sinh được phép luyện (thuộc khóa học em đang học), chỉ dạng chấm tự động */
function practice_pool_sql(): string
{
    return "SELECT DISTINCT q.* FROM questions q JOIN lesson_questions lq ON lq.question_id = q.id JOIN lessons l ON l.id = lq.lesson_id AND l.status = 'published'
              JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id AND co.status = 'published'
             WHERE q.type IN ('single','multiple','truefalse','short') AND co.id IN (SELECT x.course_id FROM " . student_courses_sql() . " x)";
}

/** Kỹ năng cần ôn: đến hạn ôn trước, rồi kỹ năng yếu nhất */
function review_skills(int $uid, int $limit = 3): array
{
    return rows("SELECT sm.*, s.name FROM skill_mastery sm JOIN skills s ON s.id = sm.skill_id
                  WHERE sm.user_id = ? AND ((sm.due_at IS NOT NULL AND sm.due_at <= NOW()) OR (sm.mastery < 0.7 AND sm.n >= 1))
                  ORDER BY (sm.due_at IS NOT NULL AND sm.due_at <= NOW()) DESC, sm.mastery ASC, sm.due_at ASC LIMIT " . (int)$limit, [$uid]);
}

/** Độ khó phù hợp với mức thành thạo: yếu → dễ, trung bình → vừa, vững → khó */
function target_difficulty(?float $m): string
{
    if ($m === null || $m < 0.45) return 'easy';
    return $m < 0.75 ? 'medium' : 'hard';
}

/** Chọn câu luyện tập thích ứng. $skillId = luyện riêng một kỹ năng. Trả về danh sách id câu hỏi. */
function practice_pick(int $uid, ?int $skillId = null, int $total = 6): array
{
    $skills = [];
    if ($skillId) {
        $m = val('SELECT mastery FROM skill_mastery WHERE user_id = ? AND skill_id = ?', [$uid, $skillId]);
        $skills[] = ['skill_id' => $skillId, 'mastery' => $m === null ? null : (float)$m];
    } else {
        foreach (review_skills($uid, 3) as $r) $skills[] = ['skill_id' => (int)$r['skill_id'], 'mastery' => (float)$r['mastery']];
    }
    if (!$skills) return [];
    $per = max(2, (int)ceil($total / count($skills)));
    $picked = [];
    foreach ($skills as $s) {
        $target = target_difficulty($s['mastery']);
        $rows = rows('SELECT p.id, p.difficulty FROM (' . practice_pool_sql() . ') p
                       WHERE p.skill_id = ? AND p.id NOT IN (SELECT le.question_id FROM learn_events le WHERE le.user_id = ? AND le.score >= 0.99 AND le.created_at > DATE_SUB(NOW(), INTERVAL 2 DAY))
                       ORDER BY (p.difficulty = ?) DESC, RAND() LIMIT ' . (int)$per, [$uid, $uid, $s['skill_id'], $uid, $target]);
        foreach ($rows as $r) $picked[(int)$r['id']] = true;
    }
    $ids = array_keys($picked);
    shuffle($ids);
    return array_slice($ids, 0, $total);
}

/** Nhiệm vụ hôm nay của học sinh: ôn tập, học bài tiếp theo, củng cố kỹ năng yếu */
function missions_for(int $uid): array
{
    $todayPractice = (int)val("SELECT COUNT(*) FROM learn_events WHERE user_id = ? AND source = 'practice' AND created_at >= CURDATE()", [$uid]);
    $out = [];
    $due = review_skills($uid, 3);
    if ($due || $todayPractice) {
        $out[] = ['key' => 'review', 'icon' => 'refresh', 'title' => 'Ôn tập thông minh ~5 phút',
            'sub' => $due ? count($due) . ' kỹ năng cần ôn: ' . implode(', ', array_map(fn($r) => $r['name'], array_slice($due, 0, 2))) . (count($due) > 2 ? '…' : '') : 'Em đã ôn xong hôm nay',
            'url' => url('practice'), 'done' => $todayPractice >= 5];
    }
    $next = next_lesson_for($uid);
    $lessonToday = (int)val('SELECT COUNT(*) FROM lesson_progress WHERE user_id = ? AND completed_at >= CURDATE()', [$uid]);
    if ($next || $lessonToday) {
        $out[] = ['key' => 'lesson', 'icon' => 'play', 'title' => $next ? 'Học bài mới: ' . $next['title'] : 'Học một bài mới',
            'sub' => $next ? $next['course_title'] : 'Em đã học bài mới hôm nay', 'url' => $next ? url('lesson', ['id' => $next['id']]) : url('learn'), 'done' => $lessonToday > 0];
    }
    $weak = row('SELECT sm.skill_id, sm.mastery, s.name FROM skill_mastery sm JOIN skills s ON s.id = sm.skill_id
                  WHERE sm.user_id = ? AND sm.mastery < 0.5 AND sm.n >= 2 ORDER BY sm.mastery ASC LIMIT 1', [$uid]);
    if ($weak && val("SELECT 1 FROM adapt_actions WHERE student_id = ? AND skill_id = ? AND status = 'open' LIMIT 1", [$uid, $weak['skill_id']])) $weak = null; // thầy cô đã giao riêng kỹ năng này
    if ($weak) {
        $doneWeak = (int)val("SELECT COUNT(*) FROM learn_events WHERE user_id = ? AND skill_id = ? AND source = 'practice' AND created_at >= CURDATE()", [$uid, $weak['skill_id']]);
        $out[] = ['key' => 'weak', 'icon' => 'target', 'title' => 'Củng cố: ' . $weak['name'],
            'sub' => 'Kỹ năng em đang yếu nhất (' . (int)round($weak['mastery'] * 100) . '%) · luyện câu từ dễ đến khó', 'url' => url('practice', ['skill' => $weak['skill_id']]), 'done' => $doneWeak >= 3];
    }
    return array_merge(adapt_missions($uid), $out);
}

/** Ma trận năng lực của lớp: học sinh × kỹ năng (từ các khóa được giao cho lớp) */
function class_skill_matrix(int $classId): array
{
    $students = rows("SELECT u.id, u.name, u.email, u.avatar_color FROM class_students cs JOIN users u ON u.id = cs.student_id WHERE cs.class_id = ? ORDER BY u.name", [$classId]);
    $skills = [];
    foreach (rows('SELECT course_id FROM class_courses WHERE class_id = ?', [$classId]) as $cc) {
        foreach (course_skills((int)$cc['course_id']) as $sid => $s) if (!isset($skills[$sid])) $skills[$sid] = $s;
    }
    $cells = [];
    if ($students && $skills) {
        $sids = array_keys($skills); $uids = array_map('intval', array_column($students, 'id'));
        foreach (rows('SELECT user_id, skill_id, mastery, n FROM skill_mastery WHERE skill_id IN (' . in_list($sids) . ') AND user_id IN (' . in_list($uids) . ')', array_merge($sids, $uids)) as $r) {
            $cells[(int)$r['user_id']][(int)$r['skill_id']] = ['m' => (float)$r['mastery'], 'n' => (int)$r['n']];
        }
    }
    // Kỹ năng cả lớp còn yếu: số em < 50% (trong số em đã làm)
    foreach ($skills as $sid => &$s) {
        $vals = array_filter(array_map(fn($st) => $cells[(int)$st['id']][$sid]['m'] ?? null, $students), fn($v) => $v !== null);
        $s['n_data'] = count($vals);
        $s['n_weak'] = count(array_filter($vals, fn($v) => $v < 0.5));
        $s['avg'] = $vals ? array_sum($vals) / count($vals) : null;
    }
    unset($s);
    return ['students' => $students, 'skills' => $skills, 'cells' => $cells];
}

/** Cảnh báo sớm cho giáo viên: nghỉ học lâu, nhiều kỹ năng yếu, điểm gần đây thấp */
function class_warnings(int $classId, array $matrix): array
{
    $out = [];
    foreach ($matrix['students'] as $st) {
        $uid = (int)$st['id'];
        $why = [];
        $last = val('SELECT MAX(day) FROM study_days WHERE user_id = ?', [$uid]);
        $joined = val('SELECT joined_at FROM class_students WHERE class_id = ? AND student_id = ?', [$classId, $uid]);
        if ($last) { $d = (int)floor((strtotime('today') - strtotime((string)$last)) / 86400); if ($d >= 5) $why[] = ['clock', $d . ' ngày chưa vào học']; }
        elseif ($joined && strtotime((string)$joined) < strtotime('-3 days')) $why[] = ['clock', 'Chưa học buổi nào'];
        $weak = array_filter($matrix['cells'][$uid] ?? [], fn($c) => $c['m'] < 0.4 && $c['n'] >= 2);
        if (count($weak) >= 2) $why[] = ['target', count($weak) . ' kỹ năng chưa vững'];
        $recent = array_map('intval', array_column(rows('SELECT percent FROM quiz_attempts WHERE user_id = ? AND submitted_at IS NOT NULL ORDER BY submitted_at DESC LIMIT 3', [$uid]), 'percent'));
        if (count($recent) >= 2 && array_sum($recent) / count($recent) < 50) $why[] = ['alert', 'Điểm kiểm tra gần đây TB ' . (int)round(array_sum($recent) / count($recent)) . '%'];
        if ($why) $out[] = ['student' => $st, 'why' => $why];
    }
    usort($out, fn($a, $b) => count($b['why']) <=> count($a['why']));
    return $out;
}

/** Bảng chữ màu cho ô bản đồ nhiệt */
function heat_cell(?array $c): string
{
    if (!$c) return '<td class="skm-cell m0" title="Chưa có dữ liệu">·</td>';
    [$label, $cls] = mastery_level($c['m']);
    return '<td class="skm-cell ' . $cls . '" title="' . e($label) . ' · ' . (int)$c['n'] . ' câu đã làm">' . (int)round($c['m'] * 100) . '</td>';
}

/** Chỉ số chất lượng câu hỏi: câu hầu như ai cũng sai (có thể quá khó / sai đáp án) hoặc ai cũng đúng */
function question_quality(int $minAnswers = 8, int $limit = 40): array
{
    return rows("SELECT q.id, q.content, q.type, q.difficulty, q.topic, COUNT(*) n, AVG(le.score) rate
                   FROM learn_events le JOIN questions q ON q.id = le.question_id
                  GROUP BY q.id HAVING n >= ? AND (rate < 0.25 OR (rate > 0.97 AND n >= ?))
                  ORDER BY rate ASC, n DESC LIMIT " . (int)$limit, [$minAnswers, $minAnswers * 2]);
}
