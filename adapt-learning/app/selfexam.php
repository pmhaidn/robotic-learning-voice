<?php
/**
 * Đề tự luyện: học sinh tự tạo đề tính giờ cho BẤT KỲ môn nào mình học, bốc từ ngân hàng câu hỏi đúng khối,
 * chia đều theo chủ điểm và theo ma trận mức độ (NB 40% · TH 30% · VD 20% · VDC 10%) như đề kiểm tra thật.
 * Đề là đề riêng của em (exams.audience = 'self'), làm bằng đúng giao diện thi thử: tính giờ, chấm ngay, phân tích chủ điểm.
 *
 * Chỉ bốc câu đã công khai cho học sinh: câu trong bài học đã xuất bản của khóa đã xuất bản,
 * hoặc câu trong đề đã mở và cho xem đáp án ngay. Câu thầy cô đang soạn cho đề thi sắp tới không bao giờ lọt ra.
 */
declare(strict_types=1);

const SELFEXAM_SIZES = [10, 15, 20, 30, 40];
const SELFEXAM_DAILY_MAX = 20;
const SELFEXAM_MATRIX = ['nb' => 0.4, 'th' => 0.3, 'vd' => 0.2, 'vdc' => 0.1];

/** Mức độ nhận thức hiệu lực của một câu: câu chưa phân loại thì suy từ độ khó */
function selfexam_level(array $q): string
{
    if (!empty($q['cog_level'])) return $q['cog_level'];
    return ['easy' => 'nb', 'medium' => 'th', 'hard' => 'vd'][$q['difficulty']] ?? 'th';
}

/** Thời gian gợi ý: khoảng 1,5 phút một câu, làm tròn 5 phút */
function selfexam_minutes(int $n): int
{
    return max(10, (int)(round($n * 1.5 / 5) * 5));
}

/** Các môn em đang học (theo khóa học + đề được giao): [subject_id => row] */
function selfexam_subjects(int $uid): array
{
    $out = [];
    foreach (rows("SELECT DISTINCT s.id, s.name, s.icon, s.color, s.sort_order FROM courses co JOIN subjects s ON s.id = co.subject_id
                    WHERE co.status = 'published' AND co.id IN (SELECT x.course_id FROM " . student_courses_sql() . " x) ORDER BY s.sort_order, s.name", [$uid, $uid]) as $s) $out[(int)$s['id']] = $s;
    return $out;
}

/** Kho câu cho đề tự luyện của một môn + khối */
function selfexam_pool(int $subjectId, int $gradeId): array
{
    static $cache = [];
    $k = $subjectId . '-' . $gradeId;
    if (isset($cache[$k])) return $cache[$k];
    $rows = rows("SELECT q.id, q.topic, q.skill_id, q.difficulty, q.cog_level FROM questions q
                   WHERE q.subject_id = ? AND (q.grade_id = ? OR q.grade_id IS NULL) AND q.passage_id IS NULL AND q.type IN (" . DRILL_AUTO_TYPES . ")
                     AND (EXISTS (SELECT 1 FROM lesson_questions lq JOIN lessons l ON l.id = lq.lesson_id AND l.status = 'published'
                                    JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id AND co.status = 'published'
                                   WHERE lq.question_id = q.id)
                       OR EXISTS (SELECT 1 FROM exam_questions eq JOIN exams ex ON ex.id = eq.exam_id
                                   WHERE eq.question_id = q.id AND ex.status = 'published' AND ex.audience <> 'self' AND ex.kind <> 'contest'
                                     AND ex.show_answers = 'submit' AND (ex.open_at IS NULL OR ex.open_at <= NOW())" . (function_exists('exam_cats_on') && exam_cats_on() ? " AND (ex.course_id IS NULL OR ex.free = 1)" : '') . "))", [$subjectId, $gradeId]);
    foreach ($rows as &$r) { $r['id'] = (int)$r['id']; $r['lv'] = selfexam_level($r); }
    unset($r);
    return $cache[$k] = $rows;
}

/** Số câu sẵn có, theo từng mức độ */
function selfexam_counts(int $subjectId, int $gradeId): array
{
    $c = ['total' => 0, 'nb' => 0, 'th' => 0, 'vd' => 0, 'vdc' => 0, 'topics' => 0];
    $t = [];
    foreach (selfexam_pool($subjectId, $gradeId) as $q) { $c['total']++; $c[$q['lv']]++; $t[$q['skill_id'] ?: ($q['topic'] ?: '-')] = 1; }
    $c['topics'] = count($t);
    return $c;
}

/**
 * Bốc đề theo ma trận. $focus = 'all' (phủ đều cả chương trình) | 'weak' (dồn vào chủ điểm em còn yếu / chưa làm).
 * Trong mỗi mức độ: xoay vòng qua các chủ điểm để đề nào cũng phủ rộng; ưu tiên câu em chưa làm hoặc từng làm sai.
 */
function selfexam_pick(int $uid, array $pool, int $n, string $focus = 'all'): array
{
    if (!$pool) return [];
    $best = [];
    foreach (rows('SELECT question_id, MAX(score) b FROM learn_events WHERE user_id = ? GROUP BY question_id', [$uid]) as $b) $best[(int)$b['question_id']] = (float)$b['b'];
    $mastery = [];
    foreach (user_mastery($uid) as $sid => $m) $mastery[$sid] = (float)$m['mastery'];
    $topicOf = fn(array $q) => $q['skill_id'] ? 's' . $q['skill_id'] : 't' . ($q['topic'] ?: '-');

    // Chủ điểm yếu: đã có điểm thành thạo < 0,7 hoặc chưa làm câu nào
    $weakTopics = [];
    if ($focus === 'weak') {
        foreach ($pool as $q) {
            $m = $q['skill_id'] ? ($mastery[(int)$q['skill_id']] ?? null) : null;
            if ($m === null || $m < 0.7) $weakTopics[$topicOf($q)] = $m ?? 0.5;
        }
        asort($weakTopics);
    }

    // Câu chưa làm / làm sai lên trước, rồi ngẫu nhiên
    $byLv = [];
    shuffle($pool);
    usort($pool, fn($a, $b) => (isset($best[$a['id']]) && $best[$a['id']] >= 0.999 ? 1 : 0) <=> (isset($best[$b['id']]) && $best[$b['id']] >= 0.999 ? 1 : 0));
    foreach ($pool as $q) $byLv[$q['lv']][$topicOf($q)][] = $q;

    $quota = [];
    $left = $n;
    foreach (SELFEXAM_MATRIX as $lv => $share) { $quota[$lv] = (int)floor($n * $share); $left -= $quota[$lv]; }
    foreach (['nb', 'th', 'vd', 'vdc'] as $lv) { if ($left <= 0) break; $quota[$lv]++; $left--; }

    $picked = [];
    $take = function (string $lv, int $want, bool $weakOnly) use (&$byLv, &$picked, $weakTopics): int {
        $got = 0;
        while ($got < $want && !empty($byLv[$lv])) {
            $keys = array_keys($byLv[$lv]);
            if ($weakOnly) $keys = array_values(array_filter($keys, fn($k) => isset($weakTopics[$k])));
            if (!$keys) break;
            if ($weakOnly) usort($keys, fn($a, $b) => $weakTopics[$a] <=> $weakTopics[$b]);
            foreach ($keys as $k) {
                if ($got >= $want) break;
                $picked[] = array_shift($byLv[$lv][$k]);
                $got++;
                if (!$byLv[$lv][$k]) unset($byLv[$lv][$k]);
            }
        }
        return $got;
    };
    $short = 0;
    foreach ($quota as $lv => $want) {
        $got = $focus === 'weak' && $weakTopics ? $take($lv, $want, true) : 0;
        $got += $take($lv, $want - $got, false);
        $short += $want - $got;
    }
    // Thiếu câu ở mức nào thì bù bằng mức gần nhất còn câu
    foreach (['th', 'nb', 'vd', 'vdc'] as $lv) { if ($short <= 0) break; $short -= $take($lv, $short, false); }
    return array_map(fn($q) => (int)$q['id'], array_slice($picked, 0, $n));
}

/** Đọc cấu hình từ form, chuẩn hóa */
function selfexam_input(array $u): array
{
    $n = input_int('n');
    $min = input('minutes') === 'auto' || input('minutes') === null ? -1 : input_int('minutes');
    $n = in_array($n, SELFEXAM_SIZES, true) ? $n : 20;
    return [
        'subject_id' => input_int('subject_id'),
        'grade_id' => input_int('grade_id') ?: (int)($u['grade_id'] ?? 0),
        'n' => $n,
        'minutes' => $min < 0 ? selfexam_minutes($n) : max(0, min(180, $min)),
        'focus' => input('focus') === 'weak' ? 'weak' : 'all',
    ];
}

/** Tạo đề tự luyện. Trả về [exam_id, null] hoặc [null, lỗi] */
function selfexam_create(array $u, array $cfg): array
{
    $uid = (int)$u['id'];
    $subj = row('SELECT id, name FROM subjects WHERE id = ?', [$cfg['subject_id']]);
    $grade = $cfg['grade_id'] ? row('SELECT id, name FROM grades WHERE id = ?', [$cfg['grade_id']]) : null;
    if (!$subj) return [null, 'Em hãy chọn môn.'];
    if (!$grade) return [null, 'Em hãy chọn khối lớp.'];
    $today = (int)val("SELECT COUNT(*) FROM exams WHERE owner_id = ? AND audience = 'self' AND created_at >= CURDATE()", [$uid]);
    if ($today >= SELFEXAM_DAILY_MAX) return [null, 'Hôm nay em đã tạo ' . SELFEXAM_DAILY_MAX . ' đề rồi. Làm lại các đề đã tạo hoặc mai tạo tiếp nhé!'];
    $pool = selfexam_pool((int)$subj['id'], (int)$grade['id']);
    if (count($pool) < 5) return [null, 'Ngân hàng chưa đủ câu hỏi ' . $subj['name'] . ' · ' . $grade['name'] . ' để tạo đề (cần ít nhất 5 câu). Em chọn môn hoặc khối khác nhé.'];
    $ids = selfexam_pick($uid, $pool, $cfg['n'], $cfg['focus']);
    $no = 1 + (int)val("SELECT COUNT(*) FROM exams WHERE owner_id = ? AND audience = 'self' AND subject_id = ?", [$uid, $subj['id']]);
    $title = 'Đề tự luyện ' . $subj['name'] . ' · ' . $grade['name'] . ' · số ' . $no;
    $desc = 'Đề em tự tạo: ' . count($ids) . ' câu bốc từ ngân hàng ' . $subj['name'] . ' ' . mb_strtolower($grade['name'])
        . ($cfg['focus'] === 'weak' ? ', ưu tiên **chủ điểm em còn yếu**' : ', phủ đều các chủ điểm')
        . ', chia theo ma trận Nhận biết · Thông hiểu · Vận dụng · Vận dụng cao. Nộp bài xem ngay lời giải.';
    $id = insert('exams', ['title' => $title, 'description' => $desc, 'kind' => 'practice', 'subject_id' => $subj['id'], 'grade_id' => $grade['id'], 'owner_id' => $uid,
        'status' => 'published', 'audience' => 'self', 'time_limit_min' => $cfg['minutes'], 'draw_count' => 0, 'shuffle' => 1, 'weighted' => 0, 'max_attempts' => 0,
        'show_answers' => 'submit', 'self_cfg' => json_encode($cfg)]);
    foreach ($ids as $i => $qid) q('INSERT IGNORE INTO exam_questions (exam_id, question_id, sort_order) VALUES (?, ?, ?)', [$id, $qid, $i + 1]);
    return [$id, null];
}

/** Đề tự luyện của em (mới nhất trước), kèm điểm cao nhất */
function selfexam_list(int $uid, int $subjectId = 0, int $limit = 6): array
{
    return rows("SELECT ex.*, s.name subject_name, s.color subject_color, s.icon subject_icon, g.name grade_name,
                        (SELECT COUNT(*) FROM exam_questions eq WHERE eq.exam_id = ex.id) qn,
                        (SELECT COUNT(*) FROM exam_attempts a WHERE a.exam_id = ex.id AND a.submitted_at IS NOT NULL) my_n,
                        (SELECT MAX(a.percent) FROM exam_attempts a WHERE a.exam_id = ex.id AND a.submitted_at IS NOT NULL) my_best,
                        (SELECT a.id FROM exam_attempts a WHERE a.exam_id = ex.id AND a.submitted_at IS NULL ORDER BY a.id DESC LIMIT 1) my_open
                   FROM exams ex LEFT JOIN subjects s ON s.id = ex.subject_id LEFT JOIN grades g ON g.id = ex.grade_id
                  WHERE ex.audience = 'self' AND ex.owner_id = ?" . ($subjectId ? ' AND ex.subject_id = ' . $subjectId : '') . '
                  ORDER BY ex.id DESC LIMIT ' . (int)$limit, [$uid]);
}
