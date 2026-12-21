<?php
/** Bài test đầu vào: tạo đề, chấm, xếp loại Giỏi / Khá / Trung bình / Yếu, gợi ý lớp */
declare(strict_types=1);

function lv_label(?string $l): string
{
    return ['gioi' => 'Giỏi', 'kha' => 'Khá', 'tb' => 'Trung bình', 'yeu' => 'Yếu'][$l] ?? 'Chưa xếp loại';
}

function level_badge(?string $l, string $extra = ''): string
{
    if (!$l) return '<span class="badge ' . e($extra) . '">Chưa xếp loại</span>';
    return '<span class="badge lv lv-' . e($l) . ' ' . e($extra) . '">' . e(lv_label($l)) . '</span>';
}

function placement_level(int $pct, array $t): string
{
    return $pct >= (int)$t['th_gioi'] ? 'gioi' : ($pct >= (int)$t['th_kha'] ? 'kha' : ($pct >= (int)$t['th_tb'] ? 'tb' : 'yeu'));
}

/** Đề cho từng học sinh: rút ngẫu nhiên đều các chủ đề, trộn phương án */
function placement_start(array $t, int $uid): int
{
    $qs = rows('SELECT q.* FROM placement_questions pq JOIN questions q ON q.id = pq.question_id WHERE pq.test_id = ? ORDER BY pq.sort_order', [$t['id']]);
    $n = (int)$t['draw_count'] > 0 ? min((int)$t['draw_count'], count($qs)) : count($qs);
    $by = [];
    foreach ($qs as $q) $by[$q['topic'] ?: '-'][] = $q;
    foreach ($by as &$g) shuffle($g);
    unset($g);
    $pick = [];
    while (count($pick) < $n && $by) {
        foreach (array_keys($by) as $k) {
            if (count($pick) >= $n) break;
            $pick[] = array_shift($by[$k]);
            if (!$by[$k]) unset($by[$k]);
        }
    }
    // Sắp từ dễ đến khó để học sinh tự tin hơn
    $rank = ['easy' => 0, 'medium' => 1, 'hard' => 2];
    usort($pick, fn($a, $b) => $rank[$a['difficulty']] <=> $rank[$b['difficulty']]);
    $pick = group_by_passage($pick);
    $layout = [];
    foreach ($pick as $q) {
        $perm = array_keys(q_options($q));
        if (empty($q['passage_id']) && in_array($q['type'], ['single', 'multiple'], true)) shuffle($perm);
        $layout[] = ['q' => (int)$q['id'], 'o' => $perm, 'p' => ['easy' => 1.0, 'medium' => 1.5, 'hard' => 2.0][$q['difficulty']] ?? 1.0];
    }
    $deadline = $t['time_limit_min'] ? date('Y-m-d H:i:s', time() + (int)$t['time_limit_min'] * 60) : null;
    return insert('placement_attempts', ['test_id' => $t['id'], 'user_id' => $uid, 'layout' => json_encode($layout), 'answers' => '{}', 'deadline_at' => $deadline]);
}

/** Chấm, xếp loại theo tổng điểm và từng chủ đề, lưu năng lực theo môn, AI nhận xét */
function placement_submit(int $aid, bool $withAi = true): array
{
    $att = row('SELECT * FROM placement_attempts WHERE id = ?', [$aid]);
    if (!$att || ($att['submitted_at'] && $att['level'])) return $att ?: [];
    q('UPDATE placement_attempts SET submitted_at = COALESCE(submitted_at, NOW()) WHERE id = ?', [$aid]);
    $t = row('SELECT * FROM placement_tests WHERE id = ?', [$att['test_id']]);
    $layout = json_decode($att['layout'], true) ?: [];
    $answers = json_decode((string)$att['answers'], true) ?: [];
    $marks = json_decode((string)$att['marks'], true) ?: [];
    $ids = array_column($layout, 'q');
    $qs = [];
    if ($ids) foreach (rows('SELECT * FROM questions WHERE id IN (' . in_list($ids) . ')', $ids) as $q) $qs[$q['id']] = $q;
    $score = 0.0; $max = 0.0; $topics = [];
    foreach ($layout as $it) {
        $q = $qs[$it['q']] ?? null;
        if (!$q) continue;
        if (q_open($q) && !isset($marks[$q['id']])) {
            $txt = trim((string)($answers[$q['id']] ?? ''));
            try { $marks[$q['id']] = $txt === '' ? ['score' => 0, 'by' => 'auto'] : ai_grade_open($q, $txt, (int)$att['user_id']); }
            catch (Throwable $e) { $marks[$q['id']] = ['score' => 5, 'by' => 'auto', 'feedback' => 'Chưa chấm được bằng AI, tạm tính 5/10.']; }
        }
        $f = question_fraction($q, $answers[$q['id']] ?? null, $marks[$q['id']] ?? null);
        $score += $it['p'] * $f; $max += $it['p'];
        $tp = $q['topic'] ?: 'Khác';
        $topics[$tp] = [($topics[$tp][0] ?? 0) + $it['p'] * $f, ($topics[$tp][1] ?? 0) + $it['p'], ($topics[$tp][2] ?? 0) + 1];
    }
    $pct = $max > 0 ? (int)round($score * 100 / $max) : 0;
    $level = placement_level($pct, $t);
    $tstats = [];
    foreach ($topics as $name => [$s, $m, $n]) { $p = $m > 0 ? (int)round($s * 100 / $m) : 0; $tstats[] = ['topic' => $name, 'percent' => $p, 'count' => $n, 'level' => placement_level($p, $t)]; }
    usort($tstats, fn($a, $b) => $a['percent'] <=> $b['percent']);
    q('UPDATE placement_attempts SET score = ?, max_score = ?, percent = ?, level = ?, topics = ?, marks = ? WHERE id = ?',
      [round($score, 2), $max, $pct, $level, json_encode($tstats, JSON_UNESCAPED_UNICODE), $marks ? json_encode($marks, JSON_UNESCAPED_UNICODE) : null, $aid]);
    if ($t['subject_id']) {
        q('INSERT INTO student_levels (user_id, subject_id, level, percent, attempt_id) VALUES (?, ?, ?, ?, ?)
           ON DUPLICATE KEY UPDATE level = VALUES(level), percent = VALUES(percent), attempt_id = VALUES(attempt_id)', [$att['user_id'], $t['subject_id'], $level, $pct, $aid]);
    }
    mastery_from_attempt('placement', $aid, (int)$att['user_id'], $layout, $qs, $answers, $marks);
    mark_study_day((int)$att['user_id']);
    award_xp((int)$att['user_id'], 'placement', (int)$att['test_id'], 10);
    // Em chưa khai khối (đăng ký bằng Google): lấy khối của bài test đầu vào
    if ($t['grade_id']) q('UPDATE users SET grade_id = ? WHERE id = ? AND grade_id IS NULL', [$t['grade_id'], $att['user_id']]);
    $att = row('SELECT * FROM placement_attempts WHERE id = ?', [$aid]);
    try { $placed = placement_auto_class($t, $att); } catch (Throwable $e) { log_error($e); $placed = null; }
    if ($withAi && function_exists('ai_ready') && ai_ready()) {
        try { placement_ai_comment($att); } catch (Throwable $e) { /* nhận xét AI có thể tạo lại sau */ }
    }
    // Báo cho giáo viên ra đề
    if ($t['owner_id']) {
        $name = (string)val('SELECT name FROM users WHERE id = ?', [$att['user_id']]);
        notify([(int)$t['owner_id']], $name . ' vừa làm ' . $t['title'], 'Kết quả: ' . lv_label($level) . ' · ' . $pct . '%' . ($placed ? ' · đã tự xếp vào ' . $placed['name'] : ''), url('t_placement', ['id' => $t['id'], 'tab' => 'results']), 'info');
    }
    return row('SELECT * FROM placement_attempts WHERE id = ?', [$aid]);
}

function placement_ai_comment(array $att): string
{
    $t = row('SELECT pt.*, s.name subject_name, g.name grade_name FROM placement_tests pt LEFT JOIN subjects s ON s.id = pt.subject_id LEFT JOIN grades g ON g.id = pt.grade_id WHERE pt.id = ?', [$att['test_id']]);
    $layout = json_decode($att['layout'], true) ?: [];
    $answers = json_decode((string)$att['answers'], true) ?: [];
    $marks = json_decode((string)$att['marks'], true) ?: [];
    $wrong = [];
    foreach ($layout as $i => $it) {
        $q = row('SELECT * FROM questions WHERE id = ?', [$it['q']]);
        if (!$q) continue;
        if (question_fraction($q, $answers[$q['id']] ?? null, $marks[$q['id']] ?? null) < 1) $wrong[] = 'Câu ' . ($i + 1) . ' [' . ($q['topic'] ?: 'Khác') . ', ' . difficulty_label($q['difficulty']) . '] ' . mb_strimwidth(ai_question_brief($q, $answers[$q['id']] ?? null, true), 0, 500, '…');
    }
    $tp = '';
    foreach (json_decode((string)$att['topics'], true) ?: [] as $x) $tp .= '- ' . $x['topic'] . ': ' . $x['percent'] . '% (' . lv_label($x['level']) . ', ' . $x['count'] . " câu)\n";
    $brief = 'Bài test đầu vào: ' . $t['title'] . ' (môn ' . ($t['subject_name'] ?: '?') . ($t['grade_name'] ? ', ' . $t['grade_name'] : '') . ")\n"
        . 'Kết quả chung: ' . $att['percent'] . '% → xếp loại ' . lv_label($att['level']) . "\nTheo chủ đề:\n" . $tp . "\nCác câu chưa đúng:\n" . (implode("\n", array_slice($wrong, 0, 12)) ?: '(không có)');
    $sys = ai_base_rules() . "\nBạn là chuyên gia đánh giá năng lực học sinh. Viết nhận xét năng lực sau bài test đầu vào, gửi trực tiếp cho học sinh (xưng 'em'), giọng khích lệ, cụ thể.\n"
        . "Gồm: '## Năng lực hiện tại' (2 câu), '## Điểm mạnh', '## Lỗ hổng cần bù' (theo chủ đề, nêu lỗi sai cụ thể), '## Lộ trình 2 tuần tới' (3–4 bước, mỗi bước một dòng). Tối đa 220 chữ.";
    $r = ai_call('placement', $sys, [['role' => 'user', 'text' => $brief]], ['temperature' => 0.5, 'max_tokens' => 1800, 'no_quota' => true, 'user' => ['id' => (int)$att['user_id'], 'role' => 'student']]);
    q('UPDATE placement_attempts SET ai_comment = ? WHERE id = ?', [$r['text'], $att['id']]);
    return $r['text'];
}

/** Lớp phù hợp với mức năng lực: cùng môn, cùng khối, đúng mức trước, rồi lớp không phân mức */
function placement_suggest_classes(array $t, ?string $level, int $uid): array
{
    if (!$t['subject_id']) return [];
    $order = ['gioi' => ['gioi', 'kha'], 'kha' => ['kha', 'gioi', 'tb'], 'tb' => ['tb', 'kha', 'yeu'], 'yeu' => ['yeu', 'tb']][$level] ?? [];
    $rows = rows("SELECT cl.*, t.name teacher_name, (SELECT COUNT(*) FROM class_students cs WHERE cs.class_id = cl.id) n
                    FROM classes cl LEFT JOIN users t ON t.id = cl.teacher_id
                   WHERE cl.status = 'active' AND cl.subject_id = ? AND (cl.grade_id <=> ? OR ? IS NULL OR cl.grade_id IS NULL)
                     AND cl.id NOT IN (SELECT class_id FROM class_students WHERE student_id = ?)", [$t['subject_id'], $t['grade_id'], $t['grade_id'], $uid]);
    foreach ($rows as &$r) {
        $pos = $r['level_tag'] ? array_search($r['level_tag'], $order, true) : false;
        $r['fit'] = $r['level_tag'] === $level ? 'best' : ($r['level_tag'] === null ? 'open' : ($pos !== false ? 'near' : 'no'));
        $r['rank'] = ['best' => 0, 'open' => 1, 'near' => 2, 'no' => 3][$r['fit']];
    }
    unset($r);
    $rows = array_values(array_filter($rows, fn($r) => $r['fit'] !== 'no'));
    usort($rows, fn($a, $b) => [$a['rank'], $a['name']] <=> [$b['rank'], $b['name']]);
    return array_slice($rows, 0, 5);
}

/** Các bài test đầu vào học sinh nên làm (đã đăng, đúng khối, chưa làm). Em chưa khai khối (VD đăng nhập bằng Google) thấy mọi bài */
function placement_pending(array $u): array
{
    return rows("SELECT pt.*, s.name subject_name, s.color subject_color, s.icon subject_icon FROM placement_tests pt LEFT JOIN subjects s ON s.id = pt.subject_id
                  WHERE pt.status = 'published' AND (pt.grade_id IS NULL OR ? IS NULL OR pt.grade_id = ?)
                    AND NOT EXISTS (SELECT 1 FROM placement_attempts pa WHERE pa.test_id = pt.id AND pa.user_id = ? AND pa.submitted_at IS NOT NULL)
                  ORDER BY pt.created_at DESC", [$u['grade_id'] ?? null, $u['grade_id'] ?? null, $u['id']]);
}

/* ================= Xếp lớp tự động theo cấp độ (mô hình thích ứng) ================= */

const LV_ORDER = ['yeu', 'tb', 'kha', 'gioi'];

/** Các lớp theo cấp độ của một môn (mỗi cấp một lớp): ưu tiên lớp của giáo viên ra đề, cùng khối */
function level_classes(?int $subjectId, ?int $gradeId = null, ?int $teacherId = null): array
{
    if (!$subjectId) return [];
    $rows = rows("SELECT cl.*, (SELECT COUNT(*) FROM class_students cs WHERE cs.class_id = cl.id) n FROM classes cl
                   WHERE cl.status = 'active' AND cl.subject_id = ? AND cl.level_tag IS NOT NULL AND (? IS NULL OR cl.grade_id IS NULL OR cl.grade_id = ?)
                   ORDER BY (cl.teacher_id <=> ?) DESC, (cl.grade_id <=> ?) DESC, cl.id", [$subjectId, $gradeId, $gradeId, $teacherId, $gradeId]);
    $map = [];
    foreach ($rows as $r) $map[$r['level_tag']] ??= $r;
    return $map;
}

/** Lớp đích cho một mức: đúng mức, nếu thiếu thì mức gần nhất */
function level_target(array $map, string $level): ?array
{
    if (isset($map[$level])) return $map[$level];
    $i = array_search($level, LV_ORDER, true);
    foreach ([1, -1, 2, -2, 3, -3] as $d) { $k = LV_ORDER[$i + $d] ?? null; if ($k && isset($map[$k])) return $map[$k]; }
    return null;
}

/** Lớp cấp độ hiện tại của học sinh trong một môn */
function student_level_class(int $uid, int $subjectId): ?array
{
    return row("SELECT cl.* FROM class_students cs JOIN classes cl ON cl.id = cs.class_id AND cl.status = 'active'
                 WHERE cs.student_id = ? AND cl.subject_id = ? AND cl.level_tag IS NOT NULL ORDER BY cs.joined_at DESC LIMIT 1", [$uid, $subjectId]);
}

/**
 * Chuyển học sinh vào lớp cấp độ: rời các lớp cấp độ khác cùng môn, ghi nhật ký, báo học sinh (thông báo + email) và giáo viên.
 * $by = null là hệ thống tự chuyển; có id là giáo viên chuyển tay.
 */
function class_move(int $uid, array $to, ?int $by, string $reason): bool
{
    $from = $to['subject_id'] ? student_level_class($uid, (int)$to['subject_id']) : null;
    if ($from && (int)$from['id'] === (int)$to['id']) return false;
    if ($to['subject_id']) q('DELETE cs FROM class_students cs JOIN classes cl ON cl.id = cs.class_id
                               WHERE cs.student_id = ? AND cl.subject_id = ? AND cl.level_tag IS NOT NULL AND cl.id <> ?', [$uid, $to['subject_id'], $to['id']]);
    $new = q('INSERT IGNORE INTO class_students (class_id, student_id) VALUES (?, ?)', [$to['id'], $uid])->rowCount() > 0;
    insert('class_moves', ['user_id' => $uid, 'subject_id' => $to['subject_id'] ?: null, 'from_class_id' => $from['id'] ?? null, 'to_class_id' => $to['id'],
        'from_level' => $from['level_tag'] ?? null, 'to_level' => $to['level_tag'], 'by_user_id' => $by, 'reason' => mb_substr($reason, 0, 255)]);
    $name = (string)val('SELECT name FROM users WHERE id = ?', [$uid]);
    $up = $from && array_search($to['level_tag'], LV_ORDER, true) > array_search($from['level_tag'], LV_ORDER, true);
    $title = $from ? ($up ? '🎉 Em được lên lớp ' . $to['name'] : 'Em được chuyển sang lớp ' . $to['name']) : 'Em được xếp vào lớp ' . $to['name'];
    notify([$uid], $title, $reason, url('class', ['id' => $to['id']]), 'class');
    $tip = ['gioi' => 'Lớp Giỏi học các bài nâng cao, chuyên đề và thử thách. Giữ phong độ nhé!',
            'kha' => 'Lớp Khá củng cố kiến thức và luyện bài vận dụng. Ôn thêm chủ đề còn yếu là em lên được lớp Giỏi.',
            'tb' => 'Lớp Trung bình học chắc từng chủ đề, có nhiều bài luyện tập vừa sức.',
            'yeu' => 'Lớp này học lại kiến thức nền từng bước, có thầy cô kèm sát. Mỗi ngày 15 phút là em sẽ tiến bộ.'][$to['level_tag']] ?? '';
    mail_user($uid, $title, $title,
        '<p>' . e($reason) . '</p>' . ($from ? '<p>Lớp trước: <b>' . e($from['name']) . '</b> → lớp mới: <b>' . e($to['name']) . '</b>.</p>' : '')
        . '<p>' . e($tip) . '</p><p>Hệ thống sẽ tiếp tục theo dõi kết quả học tập và tự điều chỉnh lớp cho phù hợp với em.</p>', 'Vào lớp học', url('class', ['id' => $to['id']]));
    $tids = array_filter([(int)($to['teacher_id'] ?? 0), (int)($from['teacher_id'] ?? 0)]);
    if ($tids && !$by) notify($tids, $name . ($from ? ' chuyển ' . lv_label($from['level_tag']) . ' → ' . lv_label($to['level_tag']) : ' vào lớp ' . $to['name']), $reason, url('t_class', ['id' => $to['id']]), 'class');
    return $new || (bool)$from;
}

/** Sau bài test đầu vào: tự xếp vào lớp đúng cấp độ (nếu bài test bật tự động) */
function placement_auto_class(array $t, array $att): ?array
{
    if (!(int)($t['auto_class'] ?? 0) || !$t['subject_id'] || !$att['level']) return null;
    $to = level_target(level_ensure($t), $att['level']);
    if (!$to) return null;
    class_move((int)$att['user_id'], $to, null, 'Kết quả bài test đầu vào "' . $t['title'] . '": ' . $att['percent'] . '%, xếp loại ' . lv_label($att['level']) . '.');
    return $to;
}

/** Tạo nhanh đủ 4 lớp cấp độ cho môn của bài test (lớp nào có rồi thì giữ) */
function placement_make_level_classes(array $t, int $teacherId): int
{
    $base = (int)val("SELECT teacher_id FROM classes WHERE status = 'active' AND subject_id = ? AND level_tag IS NULL AND teacher_id IS NOT NULL ORDER BY id LIMIT 1", [$t['subject_id']]);
    if ($base) $teacherId = $base;
    $have = level_classes((int)$t['subject_id'], $t['grade_id'] ? (int)$t['grade_id'] : null, $teacherId);
    $subj = (string)val('SELECT name FROM subjects WHERE id = ?', [$t['subject_id']]);
    $grade = $t['grade_id'] ? (string)val('SELECT name FROM grades WHERE id = ?', [$t['grade_id']]) : '';
    // Đặt tên theo lớp học phần đang có (vd "Cơ sở lập trình – 26CCG" → "Cơ sở lập trình – Lớp Giỏi")
    $baseName = (string)val("SELECT name FROM classes WHERE status = 'active' AND subject_id = ? AND level_tag IS NULL ORDER BY (grade_id <=> ?) DESC, id LIMIT 1", [$t['subject_id'], $t['grade_id'] ?: null]);
    if ($baseName !== '') { $subj = trim(preg_split('/\s+[–-]\s+/u', $baseName)[0]); $grade = ''; }
    $n = 0;
    foreach (array_reverse(LV_ORDER) as $lv) {
        if (isset($have[$lv])) continue;
        insert('classes', ['name' => $subj . ($grade ? ' ' . $grade : '') . ' – Lớp ' . lv_label($lv), 'subject_id' => $t['subject_id'], 'grade_id' => $t['grade_id'] ?: null,
            'teacher_id' => $teacherId, 'join_code' => unique_code('classes', 'join_code', 6), 'level_tag' => $lv,
            'description' => 'Lớp cấp độ ' . lv_label($lv) . ': hệ thống tự xếp sinh viên theo bài test đầu vào và kết quả học tập.']);
        $n++;
    }
    level_sync_courses((int)$t['subject_id'], $t['grade_id'] ? (int)$t['grade_id'] : null);
    return $n;
}

/** Giao sẵn khóa học của môn cho các lớp cấp độ: khóa đang giao cho lớp thường cùng môn, cùng khối; chưa có thì khóa đã xuất bản của môn đúng khối */
function level_sync_courses(int $subjectId, ?int $gradeId = null): int
{
    $n = 0;
    $byGrade = [];
    foreach (rows("SELECT id, grade_id FROM classes WHERE status = 'active' AND subject_id = ? AND level_tag IS NOT NULL" . ($gradeId ? ' AND (grade_id = ? OR grade_id IS NULL)' : ''), $gradeId ? [$subjectId, $gradeId] : [$subjectId]) as $c) {
        $g = $c['grade_id'] ? (int)$c['grade_id'] : null;
        $k = (string)$g;
        if (!isset($byGrade[$k])) {
            $cids = array_map('intval', array_column(rows("SELECT DISTINCT cc.course_id FROM class_courses cc JOIN classes cl ON cl.id = cc.class_id AND cl.status = 'active' AND cl.subject_id = ? AND cl.level_tag IS NULL AND cl.grade_id <=> ?
                                                             JOIN courses co ON co.id = cc.course_id AND co.status = 'published' AND (co.grade_id IS NULL OR co.grade_id <=> ?)", [$subjectId, $g, $g]), 'course_id'));
            if (!$cids) $cids = array_map('intval', array_column(rows("SELECT id FROM courses WHERE status = 'published' AND subject_id = ? AND (? IS NULL OR grade_id IS NULL OR grade_id = ?)", [$subjectId, $g, $g]), 'id'));
            $byGrade[$k] = $cids;
        }
        foreach ($byGrade[$k] as $co) $n += q('INSERT IGNORE INTO class_courses (class_id, course_id) VALUES (?, ?)', [$c['id'], $co])->rowCount();
    }
    return $n;
}

/** Bảo đảm môn của bài test có đủ 4 lớp cấp độ (tự tạo, tự giao khóa học) */
function level_ensure(array $t): array
{
    if (!(int)($t['auto_class'] ?? 0) || !$t['subject_id']) return [];
    $map = level_classes((int)$t['subject_id'], $t['grade_id'] ? (int)$t['grade_id'] : null, $t['owner_id'] ? (int)$t['owner_id'] : null);
    if (count($map) < 4) {
        $owner = (int)($t['owner_id'] ?: val("SELECT id FROM users WHERE role = 'admin' AND status = 'active' ORDER BY id LIMIT 1"));
        placement_make_level_classes($t, $owner);
        $map = level_classes((int)$t['subject_id'], $t['grade_id'] ? (int)$t['grade_id'] : null, $t['owner_id'] ? (int)$t['owner_id'] : null);
    }
    return $map;
}

/** Tự thiết lập toàn bộ: đủ lớp cấp độ cho mọi bài test đầu vào đang mở, giao khóa học, xếp các em đã làm bài mà chưa có lớp cấp độ */
function level_autosetup(): array
{
    $stat = ['tests' => 0, 'placed' => 0];
    foreach (rows("SELECT * FROM placement_tests WHERE status = 'published' AND auto_class = 1 AND subject_id IS NOT NULL") as $t) {
        $map = level_ensure($t);
        if (!$map) continue;
        $stat['tests']++;
        level_sync_courses((int)$t['subject_id'], $t['grade_id'] ? (int)$t['grade_id'] : null);
        $atts = rows('SELECT pa.* FROM placement_attempts pa JOIN users u ON u.id = pa.user_id AND u.status = \'active\' AND u.role = \'student\'
                       WHERE pa.test_id = ? AND pa.submitted_at IS NOT NULL AND pa.level IS NOT NULL
                         AND pa.id = (SELECT MAX(p2.id) FROM placement_attempts p2 WHERE p2.test_id = pa.test_id AND p2.user_id = pa.user_id AND p2.submitted_at IS NOT NULL)', [$t['id']]);
        foreach ($atts as $a) {
            if (student_level_class((int)$a['user_id'], (int)$t['subject_id'])) continue;
            $to = level_target($map, $a['level']);
            if ($to && class_move((int)$a['user_id'], $to, null, 'Kết quả bài test đầu vào "' . $t['title'] . '": ' . $a['percent'] . '%, xếp loại ' . lv_label($a['level']) . '.')) $stat['placed']++;
        }
    }
    try { $stat['practice'] = level_weekly_practice(); } catch (Throwable $e) { log_error($e); }
    return $stat;
}

/** Đánh giá lại cấp độ hằng tuần: điểm các bài kiểm tra 3 tuần gần nhất lệch mức lớp thì chuyển một bậc */
function level_readjust(): array
{
    $stat = ['checked' => 0, 'up' => 0, 'down' => 0];
    $rows = rows("SELECT cs.student_id, cl.* FROM class_students cs JOIN classes cl ON cl.id = cs.class_id AND cl.status = 'active' AND cl.level_tag IS NOT NULL AND cl.subject_id IS NOT NULL
                   JOIN users u ON u.id = cs.student_id AND u.status = 'active' AND u.role = 'student'");
    foreach ($rows as $r) {
        $uid = (int)$r['student_id']; $sid = (int)$r['subject_id'];
        $t = row("SELECT * FROM placement_tests WHERE subject_id = ? AND status = 'published' ORDER BY (grade_id <=> ?) DESC, id DESC LIMIT 1", [$sid, $r['grade_id']]);
        if ($t && !(int)$t['readjust']) continue;
        if (val('SELECT 1 FROM class_moves WHERE user_id = ? AND subject_id = ? AND created_at > NOW() - INTERVAL 14 DAY', [$uid, $sid])) continue;
        $qz = rows("SELECT a.percent FROM quiz_attempts a JOIN lessons l ON l.id = a.lesson_id JOIN chapters ch ON ch.id = l.chapter_id
                     JOIN class_courses cc ON cc.course_id = ch.course_id AND cc.class_id = ?
                    WHERE a.user_id = ? AND a.submitted_at >= NOW() - INTERVAL 21 DAY ORDER BY a.submitted_at DESC LIMIT 8", [$r['id'], $uid]);
        $stat['checked']++;
        if (count($qz) < 4) continue;
        $avg = (int)round(array_sum(array_column($qz, 'percent')) / count($qz));
        $th = $t ?: ['th_gioi' => 85, 'th_kha' => 70, 'th_tb' => 50];
        $now = array_search($r['level_tag'], LV_ORDER, true);
        $fit = array_search(placement_level($avg, $th), LV_ORDER, true);
        if ($fit === $now) continue;
        $step = $fit > $now ? 1 : -1;
        $map = level_classes($sid, $r['grade_id'] ? (int)$r['grade_id'] : null, $r['teacher_id'] ? (int)$r['teacher_id'] : null);
        $to = $map[LV_ORDER[$now + $step]] ?? null;
        if (!$to) continue;
        class_move($uid, $to, null, 'Điểm trung bình ' . count($qz) . ' bài kiểm tra gần nhất là ' . $avg . '%, phù hợp với lớp ' . lv_label($to['level_tag']) . ' hơn.');
        $stat[$step > 0 ? 'up' : 'down']++;
    }
    return $stat;
}

/* ---------- Bài luyện tập hằng tuần theo cấp độ: hệ thống tự soạn từ ngân hàng câu hỏi, tự chấm ---------- */

const LV_PRACTICE = ['yeu' => [['easy'], 10], 'tb' => [['easy', 'medium'], 10], 'kha' => [['medium'], 10], 'gioi' => [['medium', 'hard'], 15]];

/** Chủ đề nên luyện cho một lớp cấp độ: ưu tiên chủ đề cả lớp làm yếu nhất ở bài test đầu vào, đổi chủ đề mỗi tuần */
function level_practice_topics(array $c, array $diff, int $n): array
{
    // Toán Thích Ứng: chủ đề theo chương của khóa học — "học đến đâu, luyện đến đó" + ôn lại chương làm yếu nhất
    if (function_exists('math_topics')) { $t = level_practice_topics_math($c); if ($t) return $t; }
    $test = row("SELECT id FROM placement_tests WHERE subject_id = ? AND status = 'published' ORDER BY id DESC LIMIT 1", [$c['subject_id']]);
    $base = $test ? rows('SELECT q.topic, q.difficulty, COUNT(*) k FROM placement_questions pq JOIN questions q ON q.id = pq.question_id WHERE pq.test_id = ? AND q.topic <> \'\' GROUP BY q.topic, q.difficulty', [$test['id']]) : [];
    $allowed = array_unique(array_column($base, 'topic'));
    $cnt = [];
    foreach (rows('SELECT q.topic, COUNT(*) k FROM questions q WHERE q.subject_id = ? AND q.type IN (' . DRILL_AUTO_TYPES . ') AND q.topic IS NOT NULL AND q.topic <> \'\' AND q.difficulty IN (' . in_list($diff) . ') GROUP BY q.topic', array_merge([$c['subject_id']], $diff)) as $r)
        if (!$allowed || in_array($r['topic'], $allowed, true)) $cnt[$r['topic']] = (int)$r['k'];
    if (!$cnt) return [];
    // Điểm từng chủ đề của các em trong lớp (bài test đầu vào gần nhất)
    $score = [];
    foreach (rows('SELECT pa.topics FROM placement_attempts pa JOIN class_students cs ON cs.student_id = pa.user_id AND cs.class_id = ? WHERE pa.submitted_at IS NOT NULL', [$c['id']]) as $r)
        foreach (json_decode((string)$r['topics'], true) ?: [] as $x) { $score[$x['topic']][] = (int)$x['percent']; }
    $avg = fn($t) => isset($score[$t]) ? array_sum($score[$t]) / count($score[$t]) : 60;
    $last = json_decode((string)val("SELECT practice_cfg FROM assignments WHERE class_id = ? AND auto_gen = 1 ORDER BY id DESC LIMIT 1", [$c['id']]), true)['topics'] ?? [];
    $topics = array_keys($cnt);
    $week = (int)date('W');
    usort($topics, function ($a, $b) use ($avg, $last, $c, $week) {
        $ka = [in_array($a, $last, true) ? 1 : 0, $c['level_tag'] === 'gioi' ? crc32($a . $week) % 97 : $avg($a)];
        $kb = [in_array($b, $last, true) ? 1 : 0, $c['level_tag'] === 'gioi' ? crc32($b . $week) % 97 : $avg($b)];
        return $ka <=> $kb;
    });
    $pick = []; $sum = 0;
    foreach ($topics as $t) { $pick[] = $t; $sum += $cnt[$t]; if (count($pick) >= 3 || ($sum >= $n && count($pick) >= 2)) break; }
    return $pick;
}

/**
 * Chủ đề luyện tập tuần cho lớp cấp độ môn Toán:
 *  1) Chương đang học = chương xa nhất mà học sinh trong lớp đã học xong bài (chưa ai học thì tính theo lịch khóa học);
 *  2) Thêm 1 chương đã học để ôn: chương cả lớp làm bài kiểm tra kém nhất (chưa có điểm thì xoay vòng theo tuần).
 * Chỉ lấy chương có đủ câu tự chấm trong ngân hàng. Trả về [] để dùng cách cũ khi lớp chưa gắn khóa học.
 */
function level_practice_topics_math(array $c): array
{
    $courses = array_map('intval', array_column(rows('SELECT course_id FROM class_courses WHERE class_id = ?', [$c['id']]), 'course_id'));
    if (!$courses) return [];
    $chs = rows('SELECT ch.id, ch.title, ch.course_id FROM chapters ch WHERE ch.course_id IN (' . in_list($courses) . ') ORDER BY ch.course_id, ch.sort_order, ch.id', $courses);
    if (!$chs) return [];
    $cnt = [];
    foreach (rows('SELECT q.topic, COUNT(*) k FROM questions q WHERE q.subject_id = ? AND q.type IN (' . DRILL_AUTO_TYPES . ") AND q.topic IS NOT NULL AND q.topic <> '' GROUP BY q.topic", [$c['subject_id']]) as $r) $cnt[$r['topic']] = (int)$r['k'];
    $list = [];
    foreach ($chs as $i => $ch) $list[$i] = ['id' => (int)$ch['id'], 'topic' => chapter_topic((string)$ch['title'])];
    // Chương đang học theo tiến độ thật của lớp
    $done = [];
    foreach (rows('SELECT l.chapter_id, COUNT(*) k FROM lesson_progress lp JOIN class_students cs ON cs.student_id = lp.user_id AND cs.class_id = ? JOIN lessons l ON l.id = lp.lesson_id WHERE lp.completed_at IS NOT NULL GROUP BY l.chapter_id', [$c['id']]) as $r) $done[(int)$r['chapter_id']] = (int)$r['k'];
    $cur = -1;
    foreach ($list as $i => $x) if (!empty($done[$x['id']])) $cur = $i;
    if ($cur < 0) {
        // Chưa ai học: tính theo lịch khóa học (đã qua bao nhiêu phần thời gian thì đến chương tương ứng)
        $co = row('SELECT starts_at, ends_at FROM courses WHERE id = ?', [$courses[0]]);
        $a = $co && $co['starts_at'] ? strtotime($co['starts_at']) : 0; $b = $co && $co['ends_at'] ? strtotime($co['ends_at']) : 0;
        $cur = ($a && $b > $a) ? (int)floor(max(0, min(0.999, (time() - $a) / ($b - $a))) * count($list)) : 0;
    }
    // Lùi về chương gần nhất có đủ câu trong ngân hàng
    $has = fn($i) => isset($list[$i]) && ($cnt[$list[$i]['topic']] ?? 0) >= 3;
    while ($cur > 0 && !$has($cur)) $cur--;
    if (!$has($cur)) { foreach ($list as $i => $x) if ($has($i)) { $cur = $i; break; } }
    if (!$has($cur)) return [];
    $pick = [$list[$cur]['topic']];
    // Chương ôn lại: điểm bài kiểm tra chương thấp nhất của lớp; không có điểm thì xoay vòng theo tuần
    $prev = array_values(array_filter(array_keys($list), fn($i) => $i < $cur && $has($i)));
    if ($prev) {
        $avg = [];
        foreach (rows("SELECT l.chapter_id, AVG(a.percent) p FROM quiz_attempts a JOIN lessons l ON l.id = a.lesson_id JOIN class_students cs ON cs.student_id = a.user_id AND cs.class_id = ? WHERE a.submitted_at IS NOT NULL GROUP BY l.chapter_id", [$c['id']]) as $r) $avg[(int)$r['chapter_id']] = (float)$r['p'];
        $last = json_decode((string)val('SELECT practice_cfg FROM assignments WHERE class_id = ? AND auto_gen = 1 ORDER BY id DESC LIMIT 1', [$c['id']]), true)['topics'] ?? [];
        $week = (int)date('W');
        usort($prev, function ($a, $b) use ($avg, $list, $last, $week) {
            $ka = [in_array($list[$a]['topic'], $last, true) ? 1 : 0, $avg[$list[$a]['id']] ?? 50 + crc32($list[$a]['topic'] . $week) % 40];
            $kb = [in_array($list[$b]['topic'], $last, true) ? 1 : 0, $avg[$list[$b]['id']] ?? 50 + crc32($list[$b]['topic'] . $week) % 40];
            return $ka <=> $kb;
        });
        $pick[] = $list[$prev[0]]['topic'];
    }
    return $pick;
}

/** Mỗi lớp cấp độ: nếu 6 ngày qua chưa có bài luyện tập tự động thì giao một bài mới (đúng độ khó của cấp độ, tự chấm) */
function level_weekly_practice(): int
{
    if (setting('level_weekly_hw', '1') !== '1' || !column_exists('assignments', 'auto_gen')) return 0;
    $made = 0;
    foreach (rows("SELECT * FROM classes WHERE status = 'active' AND level_tag IS NOT NULL AND subject_id IS NOT NULL") as $c) {
        if (!val('SELECT 1 FROM class_students WHERE class_id = ? LIMIT 1', [$c['id']])) continue;
        if (val('SELECT 1 FROM assignments WHERE class_id = ? AND auto_gen = 1 AND created_at > NOW() - INTERVAL 6 DAY', [$c['id']])) continue;
        [$diff, $n] = LV_PRACTICE[$c['level_tag']];
        $topics = level_practice_topics($c, $diff, $n);
        if (!$topics) continue;
        $cfg = ['subject_id' => (int)$c['subject_id'], 'grade_id' => null, 'owner' => null, 'topics' => $topics, 'diff' => $diff, 'cog' => [], 'n' => $n];
        // Toán Thích Ứng: lấy mọi mức trong chủ đề, rút theo ma trận nhận thức của lớp (dễ → khó)
        if (function_exists('mix_pick')) { $cfg['diff'] = []; $cfg['n'] = LV_MIX_N[$c['level_tag']] ?? $n; $cfg['mix'] = $c['level_tag']; }
        if (!hw_practice_pool($cfg)) continue;
        $lv = lv_label($c['level_tag']);
        $guide = ['yeu' => "Bài luyện tập dành cho lớp Yếu: câu dễ, tập trung kiến thức nền.\nLàm chậm, đọc kỹ đề. Sai câu nào, xem lời giải rồi làm lại lượt mới đến khi đạt từ 8 điểm.",
                  'tb' => "Bài luyện tập dành cho lớp Trung bình: câu dễ và vừa.\nLàm hết các câu, xem lại câu sai, có thể làm thêm lượt để nâng điểm.",
                  'kha' => "Bài luyện tập dành cho lớp Khá: câu mức vừa, có vận dụng.\nCố gắng đạt từ 8 điểm để chuẩn bị lên lớp Giỏi.",
                  'gioi' => "Bài luyện tập dành cho lớp Giỏi: câu vừa và khó, nhiều câu hơn.\nThử thách bản thân, giải thích được vì sao chọn đáp án."][$c['level_tag']];
        $due = date('Y-m-d 21:00:00', strtotime('sunday this week') < time() + 86400 * 3 ? strtotime('sunday next week') : strtotime('sunday this week'));
        $title = 'Luyện tập tuần ' . date('W') . ' · Lớp ' . $lv . ': ' . implode(', ', array_slice($topics, 0, 3));
        $aid = insert('assignments', ['class_id' => $c['id'], 'teacher_id' => $c['teacher_id'] ?: null, 'title' => mb_strimwidth($title, 0, 160, '…'),
            'instructions' => $guide . "\n\nChủ đề tuần này: " . implode('; ', $topics) . '. Hệ thống tự chấm ngay khi nộp.',
            'rubric' => '', 'files' => '[]', 'submit_type' => 'both', 'due_at' => $due, 'allow_late' => 1, 'max_score' => 10, 'status' => 'published',
            'practice_cfg' => json_encode($cfg, JSON_UNESCAPED_UNICODE), 'auto_gen' => 1]);
        $sids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$c['id']]), 'student_id'));
        notify($sids, 'Bài luyện tập tuần mới: ' . implode(', ', array_slice($topics, 0, 2)), 'Lớp ' . $c['name'] . '. Hạn nộp ' . vn_date($due, true) . '. Tự chấm ngay khi nộp.', url('assignment', ['id' => $aid]), 'info');
        $made++;
    }
    return $made;
}

/**
 * Lên / xuống lớp ngay sau mỗi bài kiểm tra (kiểu Duolingo): 3 bài kiểm tra liên tiếp gần nhất trong lớp
 * đều từ 85% → lên 1 lớp; đều dưới 40% → xuống 1 lớp. Không xét lại trong 3 ngày sau lần chuyển trước.
 */
const LV_FAST_UP = 85, LV_FAST_DOWN = 40, LV_FAST_N = 3;
function level_quiz_check(int $uid, int $lessonId): ?string
{
    if (setting('level_readjust', '1') !== '1') return null;
    $c = lesson_level_class($lessonId, $uid);
    if (!$c || !$c['subject_id']) return null;
    $sid = (int)$c['subject_id'];
    $t = row("SELECT readjust FROM placement_tests WHERE subject_id = ? AND status = 'published' ORDER BY (grade_id <=> ?) DESC, id DESC LIMIT 1", [$sid, $c['grade_id']]);
    if ($t && !(int)$t['readjust']) return null;
    $since = val('SELECT MAX(created_at) FROM class_moves WHERE user_id = ? AND subject_id = ?', [$uid, $sid]);
    if ($since && strtotime($since) > time() - 3 * 86400) return null;
    $joined = val('SELECT joined_at FROM class_students WHERE class_id = ? AND student_id = ?', [$c['id'], $uid]);
    $from = max((string)$since, (string)$joined);
    // Điểm cao nhất của mỗi bài, lấy 3 bài làm gần nhất kể từ khi vào lớp hiện tại
    $qz = rows("SELECT a.lesson_id, MAX(a.percent) p, MAX(a.submitted_at) at FROM quiz_attempts a JOIN lessons l ON l.id = a.lesson_id JOIN chapters ch ON ch.id = l.chapter_id
                  JOIN class_courses cc ON cc.course_id = ch.course_id AND cc.class_id = ?
                 WHERE a.user_id = ? AND a.submitted_at IS NOT NULL AND a.needs_review = 0 AND a.submitted_at >= ?
                 GROUP BY a.lesson_id ORDER BY at DESC LIMIT " . LV_FAST_N, [$c['id'], $uid, $from ?: '2000-01-01']);
    if (count($qz) < LV_FAST_N) return null;
    $ps = array_map('intval', array_column($qz, 'p'));
    $now = array_search($c['level_tag'], LV_ORDER, true);
    $step = min($ps) >= LV_FAST_UP ? 1 : (max($ps) < LV_FAST_DOWN ? -1 : 0);
    if (!$step || !isset(LV_ORDER[$now + $step])) return null;
    $map = level_classes($sid, $c['grade_id'] ? (int)$c['grade_id'] : null, $c['teacher_id'] ? (int)$c['teacher_id'] : null);
    $to = $map[LV_ORDER[$now + $step]] ?? null;
    if (!$to) return null;
    $why = $step > 0 ? LV_FAST_N . ' bài kiểm tra liên tiếp đạt từ ' . LV_FAST_UP . '% trở lên (' . implode('%, ', $ps) . '%): tiến bộ rõ, lên lớp ' . lv_label($to['level_tag']) . '.'
                     : LV_FAST_N . ' bài kiểm tra liên tiếp dưới ' . LV_FAST_DOWN . '% (' . implode('%, ', $ps) . '%): chuyển sang lớp ' . lv_label($to['level_tag']) . ' để củng cố nền tảng.';
    class_move($uid, $to, null, $why);
    if ($step > 0) award_xp($uid, 'levelup', (int)$to['id'], 50);
    return $to['level_tag'];
}

