<?php
/**
 * Luyện đề & thi thử: đề lấy từ ngân hàng câu hỏi, rút ngẫu nhiên, chấm tự động,
 * thang điểm 10, giới hạn số lần làm, mở/đóng theo giờ, xếp hạng theo từng đề.
 */
declare(strict_types=1);

function exam_kind_label(string $k): string
{
    return ['practice' => 'Luyện đề', 'exam' => 'Thi thử', 'contest' => 'Phòng thi HSG'][$k] ?? $k;
}

function exam_kind_badge(string $k): string
{
    if ($k === 'contest') return '<span class="badge b-purple">' . icon('shield') . 'Phòng thi HSG</span>';
    return $k === 'exam' ? '<span class="badge b-red">' . icon('clock') . 'Thi thử</span>' : '<span class="badge b-blue">' . icon('rotate') . 'Luyện đề</span>';
}

/** Kho đề theo khóa học: các loại đề, đúng thứ tự trong năm học */
const EXAM_CATS = ['tx' => 'Đánh giá thường xuyên', 'gk1' => 'Giữa học kì I', 'ck1' => 'Cuối học kì I', 'gk2' => 'Giữa học kì II', 'ck2' => 'Cuối học kì II', 'thi' => 'Đề thi'];
const EXAM_CAT_ICONS = ['tx' => 'pen', 'gk1' => 'clipboard', 'ck1' => 'award', 'gk2' => 'clipboard', 'ck2' => 'award', 'thi' => 'trophy'];

/** Tên loại đề; "Đề thi" đổi theo khối: lớp 9 → thi vào lớp 10, lớp 12 → thi tốt nghiệp THPT */
function exam_cat_label(?string $cat, ?string $gradeName = null): string
{
    if ($cat === 'thi') {
        $g = (int)preg_replace('/\D+/', '', (string)$gradeName);
        return $g === 9 ? 'Đề thi vào lớp 10' : ($g === 12 ? 'Đề thi tốt nghiệp THPT' : 'Đề thi');
    }
    return EXAM_CATS[$cat] ?? '';
}

function exam_cats_on(): bool
{
    static $on = null;
    return $on ??= column_exists('exams', 'cat');
}

/** Đề trong kho đề của khóa có thu phí: học sinh chưa mua thì khóa (trừ đề làm thử miễn phí). Trả về thông tin mua hoặc null */
function exam_locked(array $e, int $uid): ?array
{
    if (empty($e['course_id']) || !empty($e['free']) || !function_exists('sell_on') || !sell_on()) return null;
    static $memo = [];
    $k = $uid . ':' . (int)$e['course_id'];
    if (array_key_exists($k, $memo)) return $memo[$k];
    $co = row('SELECT * FROM courses WHERE id = ?', [(int)$e['course_id']]);
    if (!$co || course_price($co) <= 0) return $memo[$k] = null;
    // Đã vào học khóa (mua, được ghi danh hoặc học trong lớp được giao khóa) thì mở toàn bộ kho đề
    if (val('SELECT 1 FROM ' . student_courses_sql() . ' x WHERE x.course_id = ? LIMIT 1', [$uid, $uid, (int)$co['id']])) return $memo[$k] = null;
    return $memo[$k] = $co;
}

/** Kho đề của một khóa học, gom theo loại đề */
function course_exam_bank(int $courseId, ?int $uid = null): array
{
    if (!exam_cats_on()) return [];
    $rows = rows("SELECT ex.*, g.name grade_name, (SELECT COUNT(*) FROM exam_questions eq WHERE eq.exam_id = ex.id) qn"
        . ($uid ? ", (SELECT MAX(a.percent) FROM exam_attempts a WHERE a.exam_id = ex.id AND a.user_id = " . (int)$uid . " AND a.submitted_at IS NOT NULL) my_best" : '')
        . " FROM exams ex LEFT JOIN grades g ON g.id = ex.grade_id WHERE ex.course_id = ? AND ex.status = 'published' AND ex.cat IS NOT NULL ORDER BY ex.id", [$courseId]);
    $out = [];
    foreach (array_keys(EXAM_CATS) as $c) foreach ($rows as $r) if ($r['cat'] === $c) $out[$c][] = $r;
    return $out;
}

/** Điểm thang 10 từ phần trăm, kiểu Việt Nam: 8,25 */
function score10($percentOrScore, $max = null): string
{
    $v = $max === null ? (float)$percentOrScore / 10 : ((float)$max > 0 ? (float)$percentOrScore * 10 / (float)$max : 0);
    $v = round($v * 4) / 4;
    return rtrim(rtrim(number_format($v, 2, ',', ''), '0'), ',');
}

function score10_class(float $s10): string
{
    return $s10 >= 8 ? 'sc-gioi' : ($s10 >= 6.5 ? 'sc-kha' : ($s10 >= 5 ? 'sc-tb' : 'sc-yeu'));
}

/** upcoming | open | closed */
function exam_state(array $e): string
{
    $now = time();
    if ($e['open_at'] && strtotime($e['open_at']) > $now) return 'upcoming';
    if ($e['close_at'] && strtotime($e['close_at']) <= $now) return 'closed';
    return 'open';
}

function exam_duration_label(int $sec): string
{
    return $sec >= 60 ? intdiv($sec, 60) . ' phút ' . ($sec % 60 ? $sec % 60 . ' giây' : '') : $sec . ' giây';
}

/** Học sinh có được thấy đề này không */
function exam_visible_to(array $e, array $u): bool
{
    if ($e['status'] !== 'published') return false;
    if ($e['audience'] === 'self') return (int)$e['owner_id'] === (int)$u['id'];
    if ($e['audience'] === 'classes') {
        return (bool)val('SELECT 1 FROM exam_classes ec JOIN class_students cs ON cs.class_id = ec.class_id WHERE ec.exam_id = ? AND cs.student_id = ? LIMIT 1', [$e['id'], $u['id']]);
    }
    if (!$e['grade_id'] || (int)$e['grade_id'] === (int)($u['grade_id'] ?? 0)) return true;
    return !empty($e['course_id']) && (bool)val('SELECT 1 FROM ' . student_courses_sql() . ' x WHERE x.course_id = ? LIMIT 1', [$u['id'], $u['id'], (int)$e['course_id']]);
}

/** Danh sách đề học sinh được làm, kèm thống kê bài làm của em */
function exams_for_student(array $u): array
{
    return rows("SELECT ex.*, s.name subject_name, s.color subject_color, s.icon subject_icon, g.name grade_name,
                        (SELECT COUNT(*) FROM exam_questions eq WHERE eq.exam_id = ex.id) qn,
                        (SELECT COUNT(*) FROM exam_attempts a WHERE a.exam_id = ex.id AND a.user_id = ? AND a.submitted_at IS NOT NULL) my_n,
                        (SELECT MAX(a.percent) FROM exam_attempts a WHERE a.exam_id = ex.id AND a.user_id = ? AND a.submitted_at IS NOT NULL) my_best,
                        (SELECT a.id FROM exam_attempts a WHERE a.exam_id = ex.id AND a.user_id = ? AND a.submitted_at IS NULL ORDER BY a.id DESC LIMIT 1) my_open,
                        (SELECT COUNT(DISTINCT a.user_id) FROM exam_attempts a WHERE a.exam_id = ex.id AND a.submitted_at IS NOT NULL) takers,
                        (SELECT AVG(a.percent) FROM exam_attempts a WHERE a.exam_id = ex.id AND a.submitted_at IS NOT NULL) avg_pct
                   FROM exams ex LEFT JOIN subjects s ON s.id = ex.subject_id LEFT JOIN grades g ON g.id = ex.grade_id
                  WHERE ex.status = 'published'
                    AND ((ex.audience = 'grade' AND (ex.grade_id IS NULL OR ex.grade_id <=> ?))" . (exam_cats_on() ? "
                      OR (ex.audience = 'grade' AND ex.course_id IN (SELECT x.course_id FROM " . student_courses_sql() . " x))" : '') . "
                      OR (ex.audience = 'classes' AND EXISTS (SELECT 1 FROM exam_classes ec JOIN class_students cs ON cs.class_id = ec.class_id WHERE ec.exam_id = ex.id AND cs.student_id = ?)))
                  ORDER BY ex.created_at DESC", array_merge([$u['id'], $u['id'], $u['id'], $u['grade_id'] ?? null], exam_cats_on() ? [$u['id'], $u['id']] : [], [$u['id']]));
}

function exam_attempts_left(array $e, int $used): ?int
{
    return (int)$e['max_attempts'] > 0 ? max(0, (int)$e['max_attempts'] - $used) : null;
}

/** Tạo lượt làm: rút câu, trộn câu và phương án, chốt hạn nộp (không quá giờ đóng đề) */
function exam_start(array $e, int $uid): int
{
    $qs = rows('SELECT q.* FROM exam_questions eq JOIN questions q ON q.id = eq.question_id WHERE eq.exam_id = ? ORDER BY eq.sort_order', [$e['id']]);
    if ((int)$e['draw_count'] > 0 && (int)$e['draw_count'] < count($qs)) {
        // Rút đều theo chủ đề để đề nào cũng phủ đủ kiến thức
        $by = [];
        foreach ($qs as $q) $by[$q['topic'] ?: '-'][] = $q;
        foreach ($by as &$g) shuffle($g);
        unset($g);
        $pick = [];
        while (count($pick) < (int)$e['draw_count'] && $by) {
            foreach (array_keys($by) as $k) {
                if (count($pick) >= (int)$e['draw_count']) break;
                $pick[] = array_shift($by[$k]);
                if (!$by[$k]) unset($by[$k]);
            }
        }
        $qs = $pick;
        if (!$e['shuffle']) {
            $pos = array_flip(array_map('intval', array_column(rows('SELECT question_id FROM exam_questions WHERE exam_id = ? ORDER BY sort_order', [$e['id']]), 'question_id')));
            usort($qs, fn($a, $b) => ($pos[$a['id']] ?? 0) <=> ($pos[$b['id']] ?? 0));
        }
    }
    if ($e['shuffle']) {
        shuffle($qs);
        $rank = ['easy' => 0, 'medium' => 1, 'hard' => 2];
        usort($qs, fn($a, $b) => $rank[$a['difficulty']] <=> $rank[$b['difficulty']]); // dễ trước, khó sau
    }
    $qs = group_by_passage($qs);
    $layout = [];
    foreach ($qs as $q) {
        $perm = array_keys(q_options($q));
        if ($e['shuffle'] && empty($q['passage_id']) && in_array($q['type'], ['single', 'multiple'], true)) shuffle($perm);
        $p = $e['weighted'] ? (['easy' => 1.0, 'medium' => 1.5, 'hard' => 2.0][$q['difficulty']] ?? 1.0) : 1.0;
        $layout[] = ['q' => (int)$q['id'], 'o' => $perm, 'p' => $p];
    }
    $dl = $e['time_limit_min'] ? time() + (int)$e['time_limit_min'] * 60 : null;
    if ($e['close_at']) $dl = $dl ? min($dl, strtotime($e['close_at'])) : strtotime($e['close_at']);
    return insert('exam_attempts', ['exam_id' => $e['id'], 'user_id' => $uid, 'layout' => json_encode($layout), 'answers' => '{}', 'deadline_at' => $dl ? date('Y-m-d H:i:s', $dl) : null]);
}

/** Nộp và chấm (câu tự luận do AI chấm nếu đã bật, nếu không thì chờ giáo viên) */
function exam_submit(int $aid, bool $withAi = true): array
{
    $att = row('SELECT * FROM exam_attempts WHERE id = ?', [$aid]);
    if (!$att) return [];
    if (!q('UPDATE exam_attempts SET submitted_at = NOW(), duration_sec = LEAST(GREATEST(TIMESTAMPDIFF(SECOND, started_at, NOW()), 0), 86400) WHERE id = ? AND submitted_at IS NULL', [$aid])->rowCount()) {
        return $att;
    }
    $layout = json_decode($att['layout'], true) ?: [];
    $answers = json_decode((string)$att['answers'], true) ?: [];
    $ids = array_column($layout, 'q');
    $marks = [];
    if ($ids) foreach (rows("SELECT * FROM questions WHERE type IN ('essay','speaking') AND id IN (" . in_list($ids) . ')', $ids) as $q) {
        $text = trim((string)($answers[$q['id']] ?? ''));
        if ($text === '') { $marks[$q['id']] = ['score' => 0, 'feedback' => 'Bài để trống.', 'by' => 'auto']; continue; }
        try {
            if (!$withAi || !function_exists('ai_ready') || !ai_ready()) throw new RuntimeException('AI chưa bật');
            $marks[$q['id']] = ai_grade_open($q, $text, (int)$att['user_id']);
        } catch (Throwable $e) {
            $marks[$q['id']] = ['pending' => true, 'note' => mb_substr($e->getMessage(), 0, 200)];
        }
    }
    q('UPDATE exam_attempts SET marks = ? WHERE id = ?', [$marks ? json_encode($marks, JSON_UNESCAPED_UNICODE) : null, $aid]);
    $res = exam_rescore($aid);
    mark_study_day((int)$att['user_id']);
    return $res;
}

function exam_rescore(int $aid): array
{
    $att = row('SELECT * FROM exam_attempts WHERE id = ?', [$aid]);
    $layout = json_decode($att['layout'], true) ?: [];
    $answers = json_decode((string)$att['answers'], true) ?: [];
    $marks = json_decode((string)$att['marks'], true) ?: [];
    $ids = array_column($layout, 'q');
    $qs = [];
    if ($ids) foreach (rows('SELECT * FROM questions WHERE id IN (' . in_list($ids) . ')', $ids) as $q) $qs[$q['id']] = $q;
    $score = 0.0; $max = 0.0; $pending = 0;
    foreach ($layout as $it) {
        $q = $qs[$it['q']] ?? null;
        if (!$q) continue;
        $max += $it['p'];
        $m = $marks[$it['q']] ?? null;
        if (q_open($q) && (!$m || !empty($m['pending']))) $pending++;
        $score += $it['p'] * question_fraction($q, $answers[$it['q']] ?? null, $m);
    }
    $pct = $max > 0 ? (int)round($score * 100 / $max) : 0;
    q('UPDATE exam_attempts SET score = ?, max_score = ?, percent = ?, needs_review = ? WHERE id = ?', [round($score, 2), $max, $pct, $pending ? 1 : 0, $aid]);
    mastery_from_attempt('exam', $aid, (int)$att['user_id'], $layout, $qs, $answers, $marks);
    // Điểm thi đua: lấy theo lần làm tốt nhất của đề (tối đa 30). Đề tự luyện: tính theo ngày (tối đa 15) để không "cày" bằng cách tạo nhiều đề
    if (val('SELECT audience FROM exams WHERE id = ?', [$att['exam_id']]) === 'self') award_xp((int)$att['user_id'], 'selfexam', (int)date('Ymd'), 5 + (int)round($pct / 10));
    else award_xp((int)$att['user_id'], 'exam', (int)$att['exam_id'], 10 + (int)round($pct / 5));
    return row('SELECT * FROM exam_attempts WHERE id = ?', [$aid]);
}

function exam_expire_if_needed(?array $att): ?array
{
    if ($att && !$att['submitted_at'] && $att['deadline_at'] && strtotime($att['deadline_at']) + 5 < time()) return exam_submit((int)$att['id']);
    return $att;
}

/** Có được xem đáp án không */
function exam_reveal(array $e, bool $isStudent): bool
{
    if (!$isStudent) return true;
    return $e['show_answers'] === 'submit' || ($e['show_answers'] === 'close' && exam_state($e) === 'closed');
}

/** Bảng xếp hạng một đề: lần làm tốt nhất của mỗi học sinh, bằng điểm thì ai nhanh hơn xếp trên */
function exam_ranking(int $examId, int $limit = 0): array
{
    $rows = rows('SELECT a.user_id, a.id attempt_id, a.percent, a.score, a.max_score, a.duration_sec, a.submitted_at, u.name, u.avatar_color
                    FROM exam_attempts a JOIN users u ON u.id = a.user_id
                   WHERE a.exam_id = ? AND a.submitted_at IS NOT NULL
                   ORDER BY a.percent DESC, a.duration_sec ASC, a.submitted_at ASC', [$examId]);
    $seen = []; $out = [];
    foreach ($rows as $r) {
        if (isset($seen[$r['user_id']])) continue;
        $seen[$r['user_id']] = true;
        $r['rank'] = count($out) + 1;
        $out[] = $r;
    }
    return $limit ? array_slice($out, 0, $limit) : $out;
}

/** Thống kê từng câu: tỉ lệ làm đúng trên các bài đã nộp */
function exam_question_stats(int $examId): array
{
    $stat = [];
    $qcache = [];
    foreach (rows('SELECT layout, answers, marks FROM exam_attempts WHERE exam_id = ? AND submitted_at IS NOT NULL', [$examId]) as $a) {
        $ans = json_decode((string)$a['answers'], true) ?: [];
        $mk = json_decode((string)$a['marks'], true) ?: [];
        foreach (json_decode($a['layout'], true) ?: [] as $it) {
            $qid = (int)$it['q'];
            if (!array_key_exists($qid, $qcache)) $qcache[$qid] = row('SELECT * FROM questions WHERE id = ?', [$qid]);
            if (!$qcache[$qid]) continue;
            $f = question_fraction($qcache[$qid], $ans[$qid] ?? null, $mk[$qid] ?? null);
            $stat[$qid] = [($stat[$qid][0] ?? 0) + $f, ($stat[$qid][1] ?? 0) + 1];
        }
    }
    $out = [];
    foreach ($stat as $qid => [$s, $n]) $out[] = ['q' => $qcache[$qid], 'n' => $n, 'pct' => (int)round($s * 100 / max(1, $n))];
    usort($out, fn($a, $b) => $a['pct'] <=> $b['pct']);
    return $out;
}

/** Danh sách xếp hạng (top N) — dòng của mình được tô sáng, nếu mình ngoài top thì thêm ở cuối */
function exam_rank_list(array $rows, int $meId, ?array $me): string
{
    $html = '<ol class="rank-list">';
    $inTop = false;
    $line = function (array $r, bool $mine): string {
        $medal = $r['rank'] <= 3 ? ' medal-' . $r['rank'] : '';
        return '<li class="' . ($mine ? 'me' : '') . '"><span class="rk' . $medal . '">' . (int)$r['rank'] . '</span>' . avatar($r, 'sm')
            . '<span class="nm"><b>' . e($r['name']) . ($mine ? ' <small>(em)</small>' : '') . '</b><small>' . e(exam_duration_label((int)$r['duration_sec'])) . '</small></span>'
            . '<b class="score-pill ' . score10_class((float)$r['percent'] / 10) . '">' . score10($r['percent']) . '</b></li>';
    };
    foreach ($rows as $r) {
        $mine = (int)$r['user_id'] === $meId;
        $inTop = $inTop || $mine;
        $html .= $line($r, $mine);
    }
    if ($me && !$inTop) $html .= '<li class="gap">…</li>' . $line($me, true);
    return $html . '</ol>';
}
