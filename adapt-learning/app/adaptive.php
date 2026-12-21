<?php
/**
 * Mô hình thích ứng theo mức độ nhận thức (Toán Thích Ứng).
 *
 * 1) Phân loại câu hỏi: mỗi câu trong ngân hàng được gắn mức Nhận biết (NB) · Thông hiểu (TH) · Vận dụng (VD) · Vận dụng cao (VDC)
 *    và cờ "Thực tiễn" (bài toán gắn với đời sống). Giáo viên không chọn thì hệ thống tự phân loại: dùng AI nếu đã bật,
 *    chưa bật AI thì dùng bộ nhận diện theo từ khóa. Độ khó (dễ/vừa/khó) đi theo mức nhận thức.
 * 2) Ma trận theo lớp cấp độ: mỗi lớp Yếu / Trung bình / Khá / Giỏi có tỉ lệ NB–TH–VD–VDC riêng. Đề kiểm tra trong bài học,
 *    bài luyện tập tự giao và bài giao theo cấp độ đều rút câu theo ma trận này, luôn xếp từ dễ đến khó.
 */
declare(strict_types=1);

const COG_ORDER = ['nb' => 0, 'th' => 1, 'vd' => 2, 'vdc' => 3];
const COG_DIFF = ['nb' => 'easy', 'th' => 'medium', 'vd' => 'hard', 'vdc' => 'hard'];
const LV_MIX_DEFAULT = [
    'yeu'  => ['nb' => 50, 'th' => 35, 'vd' => 15, 'vdc' => 0],
    'tb'   => ['nb' => 35, 'th' => 40, 'vd' => 20, 'vdc' => 5],
    'kha'  => ['nb' => 20, 'th' => 35, 'vd' => 35, 'vdc' => 10],
    'gioi' => ['nb' => 10, 'th' => 25, 'vd' => 40, 'vdc' => 25],
];
/** Số câu mặc định của bài luyện tập theo cấp độ */
const LV_MIX_N = ['yeu' => 10, 'tb' => 10, 'kha' => 12, 'gioi' => 15];

/** Ma trận đang dùng (quản trị chỉnh được, lưu trong cài đặt "lv_mix") */
function lv_mix(): array
{
    static $m = null;
    if ($m !== null) return $m;
    $m = LV_MIX_DEFAULT;
    $saved = json_decode((string)setting('lv_mix', ''), true);
    if (is_array($saved)) foreach ($m as $lv => $row) foreach ($row as $c => $v) if (isset($saved[$lv][$c])) $m[$lv][$c] = max(0, min(100, (int)$saved[$lv][$c]));
    return $m;
}

function lv_mix_text(string $lv): string
{
    $m = lv_mix()[$lv] ?? null;
    if (!$m) return '';
    $short = ['nb' => 'NB', 'th' => 'TH', 'vd' => 'VD', 'vdc' => 'VDC'];
    return implode(' · ', array_map(fn($c) => $m[$c] . '% ' . $short[$c], array_keys(array_filter($m))));
}

/** Mức nhận thức của một câu (thiếu thì suy từ độ khó) */
function q_cog(array $q): string
{
    $c = (string)($q['cog_level'] ?? '');
    if (isset(COG_ORDER[$c])) return $c;
    return ['easy' => 'nb', 'hard' => 'vd'][$q['difficulty'] ?? 'medium'] ?? 'th';
}

/** Chia $n câu theo tỉ lệ phần trăm (phần dư lớn nhất), mức có tỉ lệ > 0 được ít nhất 1 câu khi đủ chỗ */
function mix_counts(array $pct, int $n): array
{
    $sum = array_sum($pct) ?: 1;
    $out = []; $rem = [];
    foreach ($pct as $c => $p) { $x = $n * $p / $sum; $out[$c] = (int)floor($x); $rem[$c] = $x - $out[$c]; }
    arsort($rem);
    foreach (array_keys($rem) as $c) { if (array_sum($out) >= $n) break; $out[$c]++; }
    foreach ($pct as $c => $p) if ($p > 0 && !$out[$c] && $n >= count(array_filter($pct))) {
        $donor = array_search(max($out), $out, true); $out[$donor]--; $out[$c]++;
    }
    return $out;
}

/**
 * Rút câu cho một lớp cấp độ theo ma trận; thiếu câu ở mức nào thì lấy mức kề bên.
 * Trả về các câu đã xếp từ dễ đến khó (NB → TH → VD → VDC), trong cùng mức thì xáo trộn.
 */
function mix_pick(array $qs, string $lv, ?int $n = null, bool $shuffle = true): array
{
    if (!$qs) return [];
    $mix = lv_mix()[$lv] ?? null;
    $n = max(1, min($n ?? count($qs), count($qs)));
    if (!$mix) return array_slice($qs, 0, $n);
    $by = ['nb' => [], 'th' => [], 'vd' => [], 'vdc' => []];
    foreach ($qs as $q) $by[q_cog($q)][] = $q;
    if ($shuffle) foreach ($by as &$g) shuffle($g);
    unset($g);
    $need = mix_counts($mix, $n);
    $pick = [];
    $keys = array_keys(COG_ORDER);
    foreach ($need as $c => $k) {
        $take = array_splice($by[$c], 0, $k);
        $short = $k - count($take);
        // Thiếu: lấy mức kề (lớp yếu ưu tiên mức dễ hơn, lớp giỏi ưu tiên mức khó hơn)
        $i = COG_ORDER[$c];
        $order = in_array($lv, ['yeu', 'tb'], true) ? [$i - 1, $i + 1, $i - 2, $i + 2, $i - 3, $i + 3] : [$i + 1, $i - 1, $i + 2, $i - 2, $i + 3, $i - 3];
        foreach ($order as $j) {
            if ($short <= 0) break;
            if (!isset($keys[$j])) continue;
            $more = array_splice($by[$keys[$j]], 0, $short);
            $take = array_merge($take, $more); $short -= count($more);
        }
        $pick = array_merge($pick, $take);
    }
    usort($pick, fn($a, $b) => COG_ORDER[q_cog($a)] <=> COG_ORDER[q_cog($b)]);
    return $pick;
}

/* ---------------- Web chỉ dạy môn Toán ---------------- */

/** Mã môn Toán (web chỉ có một môn) */
function math_subject_id(): int
{
    static $id = null;
    return $id ??= (int)(val("SELECT id FROM subjects WHERE name = 'Toán'") ?: val('SELECT MIN(id) FROM subjects') ?: 0);
}

/** Tên chủ đề lấy từ tên chương: "Chương III. Căn bậc hai…" → "Căn bậc hai…" */
function chapter_topic(string $title): string
{
    return trim((string)preg_replace('/^(Chương|Chủ đề)\s+[IVXLC\d]+[.:]?\s*/u', '', $title));
}

/** Các chủ đề (chương) của các khóa Toán theo đúng thứ tự học: [chủ đề => thứ tự] */
function math_topics(?array $courseIds = null): array
{
    static $cache = [];
    $key = $courseIds ? implode(',', $courseIds) : '*';
    if (isset($cache[$key])) return $cache[$key];
    $w = $courseIds ? 'ch.course_id IN (' . in_list($courseIds) . ')' : 'co.subject_id = ?';
    $out = [];
    foreach (rows("SELECT ch.title FROM chapters ch JOIN courses co ON co.id = ch.course_id WHERE $w ORDER BY co.id, ch.sort_order, ch.id", $courseIds ? array_map('intval', $courseIds) : [math_subject_id()]) as $r) {
        $t = chapter_topic((string)$r['title']);
        if ($t !== '' && !isset($out[$t])) $out[$t] = count($out);
    }
    return $cache[$key] = $out;
}

/** Từ khóa nhận ra câu hỏi thuộc chương nào (khi chưa bật AI). Khóa = một phần tên chương; chấm điểm theo số nhóm từ khóa khớp, hòa thì lấy chương đứng trước */
const TOPIC_KEYS = [
    'nội tiếp'         => ['/nội tiếp|ngoại tiếp|tứ giác nội/u', '/đa giác đều|lục giác đều|ngũ giác đều|phép quay/u', '/tam giác đều.*(tròn|bán kính)|(tròn|bán kính).*tam giác đều|tiếp xúc (cả )?ba/u'],
    'Xác suất'         => ['/xác suất|biến cố|không gian mẫu/u', '/gieo|xúc xắc|đồng xu|ngẫu nhiên|vòng quay/u'],
    'Tần số'           => ['/tần số|cỡ mẫu|ghép nhóm|mẫu dữ liệu/u', '/biểu đồ|bảng thống kê|khảo sát|chiếm \$?\d/u'],
    'hình khối'        => ['/hình trụ|hình nón|hình cầu|mặt cầu|quả bóng|bồn|lon|nón lá/u', '/đường sinh|diện tích xung quanh|thể tích|\\\\pi r/u'],
    'hai ẩn'           => ['/hệ phương trình|hệ hai phương trình|bậc nhất hai ẩn|\\\\begin\{cases\}/u', '/phương pháp thế|cộng đại số|cặp số|\(x_0; ?y_0\)|[0-9a-z] ?[+-] ?\d*y ?=/u'],
    'bậc hai một ẩn'   => ['/parabol|phương trình bậc hai|vi-?ét|viète|biệt thức|nghiệm kép/u', '/x\^2|x\^\{2\}|ax\^|x_1|x_2|\\\\delta/u'],
    'tam giác vuông'   => ['/\\\\sin|\\\\cos|\\\\tan|\\\\cot|tỉ số lượng giác|hệ thức lượng/u', '/góc nâng|vuông tại|góc nhọn|thang .*tường|dựa vào tường|chiều cao (tháp|cây|tòa)/u'],
    'Căn bậc'          => ['/căn bậc|trục căn|khai phương|căn thức/u', '/\\\\sqrt/u'],
    'bất phương trình' => ['/bất phương trình|bất đẳng thức|bậc nhất một ẩn/u', '/phương trình tích|ẩn ở mẫu|điều kiện xác định của phương trình|tối đa|nhiều nhất|ít nhất|\\\\(le|ge)q?|[<>]/u'],
    'Đường tròn'       => ['/đường tròn|tiếp tuyến|tiếp điểm|dây cung|\(O[;)]/u', '/độ dài cung|hình quạt|đường kính|bán kính|bánh xe|chu vi/u'],
];

/** Đoán chương của câu hỏi theo từ khóa; trả về tên chủ đề đúng như trong khóa học hoặc '' */
function topic_heuristic(array $q): string
{
    $topics = array_keys(math_topics());
    if (!$topics) return '';
    $t = mb_strtolower(strip_tags((string)$q['content']) . ' ' . strip_tags((string)($q['options'] ?? '')));
    $best = ''; $bestScore = 0;
    foreach (TOPIC_KEYS as $part => $res) {
        $score = 0;
        foreach ($res as $k => $re) if (preg_match($re, $t)) $score += $k === 0 ? 2 : 1;
        if ($score <= $bestScore) continue;
        foreach ($topics as $name) if (mb_stripos($name, $part) !== false) { $best = $name; $bestScore = $score; break; }
    }
    return $best;
}

/* ---------------- Phân loại mức nhận thức ---------------- */

/** Nhận diện nhanh theo từ khóa khi chưa bật AI */
function cog_heuristic(array $q): array
{
    $t = mb_strtolower(strip_tags((string)$q['content']) . ' ' . strip_tags((string)($q['explanation'] ?? '')));
    $len = mb_strlen(strip_tags((string)$q['content']));
    $real = (int)preg_match('/(?<!\pL)(mét|km|cm|lít|kg|gam|đồng|nghìn đồng|triệu|giá (bán|tiền|vé|mua|niêm yết|thành|của|\d)|mua|bán|lãi suất|tiết kiệm|xe|ô tô|tàu|thuyền|bể|hồ nước|vườn|ruộng|sân|ngôi nhà|cột|cây|quả bóng|tháp|thang|khán giả|học sinh|công nhân|máy|giờ|phút|vận tốc|quãng đường|mảnh đất|người|thùng|chiếc hộp|bình nước|khảo sát|cửa hàng|bồn)(?!\pL)/u', $t);
    if (!$real && $len < 160 && preg_match('/(là gì|định nghĩa|công thức (nào|tính|của)|khẳng định nào (đúng|sai)|phát biểu nào|kí hiệu|ký hiệu|gọi là)/u', $t)) $cog = 'nb';
    elseif (preg_match('/(chứng minh|tìm giá trị (lớn|nhỏ) nhất|giá trị lớn nhất|giá trị nhỏ nhất|(?<!\pL)max(?!\pL)|(?<!\pL)min(?!\pL)|với mọi|tồn tại|biện luận|có bao nhiêu giá trị nguyên|tham số m)/u', $t)) $cog = 'vdc';
    elseif ($real || preg_match('/(giải bài toán|lập (phương trình|hệ)|tính (diện tích|thể tích|chiều)|bao nhiêu|hỏi sau|tìm m |tìm m để)/u', $t) || $len > 260) $cog = 'vd';
    elseif (preg_match('/(tính|rút gọn|giải phương trình|giải hệ|giải bất phương trình|tìm x|so sánh|biến đổi|vẽ đồ thị|xác định hệ số|nghiệm của)/u', $t)) $cog = 'th';
    elseif (preg_match('/(định nghĩa|là gì|khẳng định nào đúng|khẳng định nào sai|phát biểu|công thức|kí hiệu|ký hiệu|gọi là|chọn đáp án đúng|điều kiện xác định|bằng bao nhiêu)/u', $t) || $len < 90) $cog = 'nb';
    else $cog = 'th';
    if ($cog === 'nb' && $real) $cog = 'vd';
    return ['cog' => $cog, 'real' => $real, 'why' => 'Nhận diện theo từ khóa', 'topic' => topic_heuristic($q)];
}

/**
 * Phân loại một nhóm câu (tối đa ~25 câu một lượt). AI trả JSON; lỗi hoặc chưa bật AI thì dùng nhận diện theo từ khóa.
 * Trả về [id => ['cog', 'real', 'why', 'by' => 'ai'|'rule']]
 */
function cog_classify(array $qs): array
{
    $out = [];
    foreach ($qs as $q) $out[(int)$q['id']] = cog_heuristic($q) + ['by' => 'rule'];
    if (!$qs || !function_exists('ai_ready') || !ai_ready()) return $out;
    $list = [];
    foreach ($qs as $q) {
        $opts = '';
        if (in_array($q['type'], ['single', 'multiple'], true)) {
            $o = json_decode((string)$q['options'], true) ?: [];
            foreach (array_values($o) as $i => $x) $opts .= "\n  " . chr(65 + $i) . '. ' . (is_array($x) ? ($x['text'] ?? '') : $x);
        }
        $list[] = '[id ' . $q['id'] . '] ' . mb_strimwidth(trim(strip_tags((string)$q['content'])), 0, 700, '…') . $opts;
    }
    $topicList = array_keys(math_topics());
    $sys = "Bạn là chuyên gia khảo thí môn Toán theo Chương trình GDPT 2018 của Việt Nam. Phân loại MỨC ĐỘ NHẬN THỨC của từng câu hỏi theo 4 mức:\n"
        . "- nb (Nhận biết): nhắc lại, nhận ra định nghĩa, công thức, kí hiệu, tính chất; tính toán một bước.\n"
        . "- th (Thông hiểu): hiểu và áp dụng trực tiếp một quy tắc/công thức quen thuộc, biến đổi, giải dạng chuẩn vài bước.\n"
        . "- vd (Vận dụng): phối hợp nhiều kiến thức, giải bài toán có lời văn, bài toán thực tế quen thuộc.\n"
        . "- vdc (Vận dụng cao): tình huống mới, lập luận nhiều bước, chứng minh, cực trị, tham số, bài toán thực tế phức tạp.\n"
        . "Đồng thời cho biết câu có phải bài toán THỰC TIỄN (gắn với tình huống đời sống, nghề nghiệp, đo đạc, tiền bạc…) hay không.\n"
        . ($topicList ? "Cho biết câu thuộc CHƯƠNG nào, chọn đúng nguyên văn một tên trong danh sách sau (không hợp chương nào thì để trống):\n- " . implode("\n- ", $topicList) . "\n" : '')
        . 'Chỉ trả về JSON dạng {"items":[{"id":123,"cog":"nb|th|vd|vdc","real":true|false,"topic":"tên chương","why":"lý do ngắn (≤ 15 từ)"}]}, đủ mọi câu, không thêm chữ nào khác.';
    try {
        $r = ai_call('cog_classify', $sys, [['role' => 'user', 'text' => implode("\n\n", $list)]], ['json' => true, 'temperature' => 0.1, 'max_tokens' => 4000, 'no_quota' => true, 'timeout' => 90]);
        $j = ai_json($r['text']);
        foreach ((array)($j['items'] ?? $j) as $x) {
            $id = (int)($x['id'] ?? 0);
            $c = strtolower((string)($x['cog'] ?? ''));
            if (!isset($out[$id]) || !isset(COG_ORDER[$c])) continue;
            $tp = trim((string)($x['topic'] ?? ''));
            $out[$id] = ['cog' => $c, 'real' => !empty($x['real']) ? 1 : 0, 'why' => mb_substr((string)($x['why'] ?? ''), 0, 160), 'by' => 'ai',
                'topic' => in_array($tp, $topicList, true) ? $tp : $out[$id]['topic']];
        }
    } catch (Throwable $e) { log_error($e); }
    return $out;
}

/** Ghi kết quả phân loại vào ngân hàng; độ khó đi theo mức nhận thức */
function cog_apply(array $res): int
{
    $n = 0;
    foreach ($res as $id => $r) {
        // Mức do giáo viên tự chọn thì giữ nguyên; chủ đề chỉ điền khi câu chưa có chủ đề
        q("UPDATE questions SET real_life = IF(cog_level IS NULL, ?, real_life), cog_auto = IF(cog_level IS NULL, ?, cog_auto), difficulty = IF(cog_level IS NULL, ?, difficulty),
              cog_level = COALESCE(cog_level, ?), topic = IF((topic IS NULL OR topic = '') AND ? <> '', ?, topic) WHERE id = ?",
            [(int)$r['real'], $r['by'] === 'ai' ? 2 : 1, COG_DIFF[$r['cog']], $r['cog'], (string)($r['topic'] ?? ''), (string)($r['topic'] ?? ''), $id]);
        $n++;
    }
    return $n;
}

/** Phân loại các câu chưa có mức (hoặc chỉ định danh sách id). Trả về số câu đã phân loại */
function cog_classify_pending(int $limit = 25, ?array $ids = null, ?int $owner = null, bool $withTopic = false): int
{
    $w = ["q.type <> 'speaking'"]; $p = [];
    if ($ids) { $w[] = 'q.id IN (' . in_list($ids) . ')'; $p = array_merge($p, array_map('intval', $ids)); }
    elseif ($withTopic) $w[] = "(q.cog_level IS NULL OR ((q.topic IS NULL OR q.topic = '') AND q.subject_id <=> " . math_subject_id() . " AND q.passage_id IS NULL))";
    else $w[] = 'q.cog_level IS NULL';
    if ($owner) { $w[] = 'q.owner_id = ?'; $p[] = $owner; }
    $qs = rows('SELECT q.id, q.type, q.content, q.options, q.explanation, q.difficulty, q.cog_level FROM questions q WHERE ' . implode(' AND ', $w) . ' ORDER BY q.id DESC LIMIT ' . max(1, $limit), $p);
    $done = 0;
    foreach (array_chunk($qs, 25) as $chunk) $done += cog_apply(cog_classify($chunk));
    return $done;
}

/** Nhãn "Thực tiễn" */
function real_badge($v): string
{
    return (int)$v ? '<span class="badge b-violet" title="Bài toán gắn với thực tiễn đời sống">' . icon('globe') . 'Thực tiễn</span>' : '';
}

/* ---------------- Giao bài theo cấp độ cho cả 4 lớp ---------------- */

/** Chủ đề có trong ngân hàng của một môn (kèm số câu theo mức) */
function bank_topics(int $subjectId, ?int $gradeId = null): array
{
    $w = ['q.subject_id = ?', 'q.type IN (' . DRILL_AUTO_TYPES . ')', "q.topic IS NOT NULL", "q.topic <> ''"]; $p = [$subjectId];
    if ($gradeId) { $w[] = '(q.grade_id = ? OR q.grade_id IS NULL)'; $p[] = $gradeId; }
    $out = [];
    foreach (rows('SELECT q.topic, ' . "COALESCE(q.cog_level, CASE q.difficulty WHEN 'easy' THEN 'nb' WHEN 'hard' THEN 'vd' ELSE 'th' END)" . ' c, COUNT(*) k FROM questions q WHERE ' . implode(' AND ', $w) . ' GROUP BY q.topic, c', $p) as $r) {
        $out[$r['topic']] ??= ['nb' => 0, 'th' => 0, 'vd' => 0, 'vdc' => 0, 'all' => 0];
        $out[$r['topic']][$r['c']] += (int)$r['k'];
        $out[$r['topic']]['all'] += (int)$r['k'];
    }
    // Xếp theo thứ tự chương trong khóa học; chủ đề ngoài khóa xếp sau
    $ord = math_topics();
    uksort($out, fn($a, $b) => [$ord[$a] ?? 999, $a] <=> [$ord[$b] ?? 999, $b]);
    return $out;
}

/**
 * Tạo bài luyện tập (tự chấm) cho từng lớp cấp độ của một môn: cùng chủ đề, mỗi lớp một ma trận câu riêng.
 * $classes: các lớp cấp độ [level_tag => class row]. Trả về [level_tag => assignment id]
 */
function level_assign_mix(array $classes, array $topics, string $title, ?string $due, ?int $teacherId, array $nByLv = []): array
{
    $made = [];
    foreach ($classes as $lv => $c) {
        $n = (int)($nByLv[$lv] ?? LV_MIX_N[$lv] ?? 10);
        $cfg = ['subject_id' => (int)$c['subject_id'], 'grade_id' => null, 'owner' => null, 'topics' => array_values($topics), 'diff' => [], 'cog' => [], 'n' => $n, 'mix' => $lv];
        if (!hw_practice_pool($cfg)) continue;
        $aid = insert('assignments', ['class_id' => $c['id'], 'teacher_id' => $teacherId ?: ($c['teacher_id'] ?: null),
            'title' => mb_strimwidth($title . ' · Lớp ' . lv_label($lv), 0, 160, '…'),
            'instructions' => 'Bài dành riêng cho lớp ' . lv_label($lv) . ': ' . $n . ' câu, ' . lv_mix_text($lv) . ', xếp từ dễ đến khó.' . "\nChủ đề: " . implode('; ', $topics) . '. Hệ thống tự chấm ngay khi nộp, được làm lại để nâng điểm.',
            'rubric' => '', 'files' => '[]', 'submit_type' => 'both', 'due_at' => $due, 'allow_late' => 1, 'max_score' => 10, 'status' => 'published',
            'practice_cfg' => json_encode($cfg, JSON_UNESCAPED_UNICODE), 'auto_gen' => 1]);
        $sids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$c['id']]), 'student_id'));
        if ($sids) notify($sids, 'Bài luyện tập mới: ' . mb_strimwidth($title, 0, 60, '…'), 'Lớp ' . $c['name'] . ($due ? '. Hạn nộp ' . vn_date($due, true) : '') . '. Đề vừa sức lớp em, tự chấm ngay khi nộp.', url('assignment', ['id' => $aid]), 'info');
        $made[$lv] = $aid;
    }
    return $made;
}

/** Rút câu cho một bài luyện tập: có ma trận cấp độ thì theo ma trận, không thì ngẫu nhiên */
function practice_pick_ids(array $cfg, array $pool): array
{
    if (empty($cfg['mix']) || !isset(LV_MIX_DEFAULT[$cfg['mix']]) || !$pool) { shuffle($pool); return array_slice($pool, 0, (int)$cfg['n']); }
    $qs = rows('SELECT id, cog_level, difficulty FROM questions WHERE id IN (' . in_list($pool) . ')', $pool);
    return array_map(fn($q) => (int)$q['id'], mix_pick($qs, $cfg['mix'], (int)$cfg['n']));
}

/* ---------------- Học sinh chọn khóa → làm bài kiểm tra đầu vào → tự xếp lớp ---------------- */

/**
 * Các khóa học thích ứng của trường (khóa đã giao cho lớp cấp độ, có bài kiểm tra đầu vào) và tình trạng của học sinh:
 * todo = chưa làm bài kiểm tra · testing = đang làm dở · done = làm xong nhưng chưa được xếp lớp · placed = đã vào lớp cấp độ
 */
function adaptive_courses_for(array $u): array
{
    $uid = (int)$u['id'];
    $out = [];
    $courses = rows("SELECT DISTINCT co.id, co.title, co.description, co.grade_id, co.subject_id, g.name grade_name, g.sort_order g_sort,
                        (SELECT COUNT(*) FROM chapters ch WHERE ch.course_id = co.id) n_ch,
                        (SELECT COUNT(*) FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = co.id AND l.status = 'published' AND l.type <> 'quiz') n_ls
                       FROM courses co JOIN class_courses cc ON cc.course_id = co.id
                       JOIN classes cl ON cl.id = cc.class_id AND cl.level_tag IS NOT NULL AND cl.status = 'active'
                  LEFT JOIN grades g ON g.id = co.grade_id
                      WHERE co.status = 'published' ORDER BY g_sort, co.title");
    foreach ($courses as $co) {
        $t = row("SELECT * FROM placement_tests WHERE status = 'published' AND subject_id <=> ? AND (grade_id <=> ? OR grade_id IS NULL) ORDER BY (grade_id <=> ?) DESC, id DESC LIMIT 1",
            [$co['subject_id'], $co['grade_id'], $co['grade_id']]);
        $cls = row("SELECT cl.* FROM class_students cs JOIN classes cl ON cl.id = cs.class_id AND cl.level_tag IS NOT NULL AND cl.status = 'active'
                      JOIN class_courses cc ON cc.class_id = cl.id AND cc.course_id = ? WHERE cs.student_id = ? ORDER BY cs.joined_at DESC LIMIT 1", [$co['id'], $uid]);
        $att = $t ? row('SELECT * FROM placement_attempts WHERE test_id = ? AND user_id = ? ORDER BY id DESC LIMIT 1', [$t['id'], $uid]) : null;
        $state = $cls ? 'placed' : ($att && $att['submitted_at'] ? 'done' : ($att ? 'testing' : ($t ? 'todo' : '')));
        if ($state === '') continue;
        // Khóa đang bán có phí: chưa mua thì phải mua trước rồi mới làm bài test và được xếp lớp
        $buy = $state !== 'placed' ? adaptive_need_buy($uid, (int)$co['id']) : null;
        $out[] = $co + ['test' => $t, 'class' => $cls, 'attempt' => $att, 'state' => $state, 'buy' => $buy,
                        'mine' => !empty($u['grade_id']) && (int)$u['grade_id'] === (int)$co['grade_id']];
    }
    return $out;
}

/** Khóa đang bán có phí mà em chưa mua: trả về dòng khóa học (để hiện giá), không thì null */
function adaptive_need_buy(int $uid, int $courseId): ?array
{
    if (!function_exists('sell_on') || !sell_on()) return null;
    $co = row('SELECT * FROM courses WHERE id = ?', [$courseId]);
    if (!$co || course_price($co) <= 0 || enrollment($uid, $courseId)) return null;
    return $co;
}

/** Thẻ chọn khóa học trên trang Tổng quan của học sinh */
function adaptive_course_cards(array $list): string
{
    $h = '';
    foreach ($list as $co) {
        $t = $co['test']; $st = $co['state'];
        $grade = $co['grade_name'] ?: 'Toán';
        $h .= '<article class="cpick cpick-' . $st . ($co['mine'] ? ' cpick-mine' : '') . '">'
            . '<div class="cpick-top"><span class="cpick-grade">' . e($grade) . '</span>' . ($co['mine'] && $st !== 'placed' ? '<span class="cpick-tag">Đúng khối của em</span>' : '')
            . ($st === 'placed' ? '<span class="cpick-tag ok">' . icon('check', 'ic-xs') . ' Đã vào lớp</span>' : '') . '</div>'
            . '<h3>' . e($co['title']) . '</h3>'
            . '<p class="cpick-meta">' . (int)$co['n_ch'] . ' chương · ' . (int)$co['n_ls'] . ' bài học' . ($t ? ' · kiểm tra đầu vào ' . (int)$t['time_limit_min'] . ' phút' : '') . '</p>';
        if ($st === 'placed') {
            $h .= '<p class="cpick-now">Em đang học <b>' . e($co['class']['name']) . '</b></p>'
                . '<a class="btn btn-primary btn-block" href="' . e(url('course', ['id' => $co['id']])) . '">' . icon('play-solid') . 'Vào học</a>';
        } elseif (!empty($co['buy'])) {
            $h .= '<ol class="cpick-steps"><li class="on"><b>1</b>Mua khóa học</li><li><b>2</b>Làm bài kiểm tra đầu vào</li><li><b>3</b>Hệ thống xếp lớp, học theo lộ trình riêng</li></ol>'
                . '<div class="cpick-price">' . price_html($co['buy'], 'lg') . '</div>'
                . '<a class="btn btn-red btn-block btn-lg" href="' . e(url('checkout', ['course' => $co['id']])) . '">' . icon('cart') . 'Mua khóa học · quét mã QR</a>'
                . '<a class="btn btn-ghost btn-block btn-sm mt-1" href="' . e(url('c', ['id' => $co['id']])) . '">Xem giới thiệu khóa học</a>';
        } else {
            $h .= '<ol class="cpick-steps"><li class="' . ($st === 'todo' ? 'on' : 'ok') . '"><b>1</b>Làm bài kiểm tra đầu vào</li><li class="' . ($st === 'done' ? 'on' : '') . '"><b>2</b>Hệ thống xếp lớp vừa sức</li><li><b>3</b>Học theo lộ trình riêng</li></ol>';
            if ($st === 'todo') $h .= '<form method="post" action="' . e(url('placement')) . '">' . csrf_field() . '<input type="hidden" name="action" value="start"><input type="hidden" name="test" value="' . (int)$t['id'] . '">'
                . '<button class="btn btn-red btn-block btn-lg">' . icon('play-solid') . 'Bắt đầu: làm bài kiểm tra</button></form>';
            elseif ($st === 'testing') $h .= '<a class="btn btn-red btn-block btn-lg" href="' . e(url('placement', ['attempt' => $co['attempt']['id']])) . '">' . icon('play-solid') . 'Làm tiếp bài kiểm tra</a>';
            else $h .= '<a class="btn btn-outline btn-block" href="' . e(url('placement', ['attempt' => $co['attempt']['id']])) . '">' . icon('chart') . 'Xem kết quả & lớp gợi ý</a>';
        }
        $h .= '</article>';
    }
    return $h;
}
