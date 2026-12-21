<?php
/**
 * Tách đề thi (từ Word / văn bản / AI) thành câu hỏi: trắc nghiệm, nhiều đáp án, đúng/sai (4 ý),
 * trả lời ngắn, tự luận; nhận đáp án từ định dạng, dòng "Đáp án:", bảng đáp án cuối đề.
 */
declare(strict_types=1);

function ep_plain(string $s): string { return trim(str_replace([DX_MARK_ON, DX_MARK_OFF, DX_BOLD_ON, DX_BOLD_OFF], '', $s)); }
function ep_marked(string $s): bool { return str_contains($s, DX_MARK_ON); }
function ep_norm(string $s): string
{
    $s = str_replace(["\u{00A0}", "\u{2002}", "\u{2003}", "\u{2009}", "\r"], ' ', $s);
    return preg_replace('/[ ]{2,}/u', ' ', $s);
}
/** Tách chuỗi gốc thành ký tự thường + cờ đánh dấu / in đậm cho từng ký tự */
function ep_chars(string $line): array
{
    $plain = []; $mk = []; $bd = [];
    $m = 0; $b = 0;
    foreach (mb_str_split($line) as $ch) {
        if ($ch === DX_MARK_ON) { $m++; continue; }
        if ($ch === DX_MARK_OFF) { $m = max(0, $m - 1); continue; }
        if ($ch === DX_BOLD_ON) { $b++; continue; }
        if ($ch === DX_BOLD_OFF) { $b = max(0, $b - 1); continue; }
        $plain[] = $ch; $mk[] = $m > 0; $bd[] = $b > 0;
    }
    return [$plain, $mk, $bd];
}

/** Một dòng có phải chuỗi phương án A. B. C. D. (một hoặc nhiều trên cùng dòng) → [[letter, text, mark, star, bold], …] */
function ep_split_options(string $line, string $first = 'A'): ?array
{
    [$pc, $mk, $bd] = ep_chars($line);
    $n = count($pc);
    $starts = [];
    $letter = $first;
    $i = 0;
    while ($i < $n && $letter <= 'H') {
        $found = -1;
        for ($k = $i; $k < $n; $k++) {
            if ($pc[$k] !== $letter) continue;
            $star = $k > 0 && $pc[$k - 1] === '*';
            $prev2 = $star ? ($k > 1 ? $pc[$k - 2] : '') : ($k > 0 ? $pc[$k - 1] : '');
            if (!($prev2 === '' || $prev2 === ' ' || $prev2 === "\t")) continue;
            $j = $k + 1;
            while ($j < $n && $pc[$j] === ' ') $j++;
            if ($j < $n && ($pc[$j] === '.' || $pc[$j] === ')')) { $found = $k; break; }
        }
        if ($found < 0) break;
        if (!$starts) {
            $before = trim(implode('', array_slice($pc, 0, $found)), " \t*");
            if ($before !== '') return null;
        }
        $j = $found + 1;
        while ($j < $n && $pc[$j] === ' ') $j++;
        $starts[] = ['letter' => $letter, 'at' => $found, 'body' => $j + 1, 'star' => $found > 0 && $pc[$found - 1] === '*'];
        $i = $j + 1;
        $letter = chr(ord($letter) + 1);
    }
    if (!$starts) return null;
    $out = [];
    foreach ($starts as $x => $st) {
        $end = isset($starts[$x + 1]) ? $starts[$x + 1]['at'] - ($starts[$x + 1]['star'] ? 1 : 0) : $n;
        $text = trim(implode('', array_slice($pc, $st['body'], max(0, $end - $st['body']))), " \t");
        $marked = false;
        for ($k = $st['at']; $k < $end; $k++) if ($mk[$k] && $pc[$k] !== ' ' && $pc[$k] !== "\t") { $marked = true; break; }
        $out[] = ['letter' => $st['letter'], 'text' => $text, 'mark' => $marked, 'star' => $st['star'], 'bold' => $bd[$st['at']]];
    }
    return $out;
}

/** Đáp án dạng chữ: "B", "A, C", "Đúng", "2,5"… */
function ep_answer_letters(string $s): array
{
    $s = strtoupper(ep_plain($s));
    if (!preg_match('/^[\s,;và&ABCDEFGH]+$/u', str_replace('VÀ', ',', $s))) return [];
    preg_match_all('/[A-H]/', $s, $m);
    return array_values(array_unique($m[0]));
}

/** Đọc một dòng bảng đáp án: "1.A 2.C 3-B", "1A 2C", "Câu 1: B"… → [số => chữ] */
function ep_key_pairs(string $s): array
{
    $out = [];
    $p = ep_plain($s);
    if (preg_match_all('/(?:Câu\s*)?(\d{1,3})\s*[.:\-–)]?\s*([A-H])(?![\p{L}])/u', $p, $m, PREG_SET_ORDER)) foreach ($m as $x) $out[(int)$x[1]] = $x[2];
    return $out;
}

function ep_tf_val(string $s): ?int
{
    $t = mb_strtolower(trim(ep_plain($s), " .:()[]"));
    if (in_array($t, ['đ', 'đúng', 'd', 'true', 't'], true)) return 1;
    if (in_array($t, ['s', 'sai', 'false', 'f'], true)) return 0;
    return null;
}

/**
 * Tách các dòng thành câu hỏi.
 * Mỗi câu: no, type, content, options[], correct[], statements[[text, val]], accepted[], rubric, explanation, source, warn
 */
function exam_parse_lines(array $lines): array
{
    $lines = array_map('ep_norm', $lines);
    $plainAll = implode("\n", array_map('ep_plain', $lines));
    $useCau = (bool)preg_match('/^\s*(Câu|Bài|Question)\s*\d+/imu', $plainAll);
    $qs = [];
    $cur = null;
    $section = 'mc';
    $mode = 'content'; // content | options | expl
    $inKey = false;
    $key = []; $keyTf = []; $keyShort = [];
    $keyNums = null;
    $solveFor = null;
    $flush = function () use (&$cur, &$qs) { if ($cur) $qs[] = $cur; $cur = null; };
    foreach ($lines as $raw) {
        $p = trim(ep_plain($raw));
        if ($p === '') continue;
        // Phần / mục
        if (preg_match('/^(PHẦN|Phần|PHAN)\s+([IVX]+|\d+)\b\.?(.*)$/u', $p, $m) || preg_match('/^([IVX]+)\s*[.\-–]\s*(TRẮC NGHIỆM|TỰ LUẬN|Trắc nghiệm|Tự luận)(.*)$/u', $p, $m)) {
            $low = mb_strtolower($p);
            $flush();
            if (str_contains($low, 'đúng sai') || str_contains($low, 'đúng/sai') || str_contains($low, 'đúng - sai')) $section = 'tf';
            elseif (str_contains($low, 'trả lời ngắn') || str_contains($low, 'điền')) $section = 'short';
            elseif (str_contains($low, 'tự luận')) $section = 'essay';
            elseif (str_contains($low, 'trắc nghiệm')) $section = 'mc';
            $inKey = false;
            continue;
        }
        if (preg_match('/^(TỰ LUẬN|PHẦN TỰ LUẬN|B\.\s*TỰ LUẬN)\b/u', $p)) { $flush(); $section = 'essay'; continue; }
        // Bảng đáp án / lời giải cuối đề
        if (preg_match('/^(BẢNG\s+)?(ĐÁP\s*ÁN|HƯỚNG\s+DẪN\s+(GIẢI|CHẤM)|LỜI\s+GIẢI\s+CHI\s+TIẾT)(\s+(VÀ|&).*)?\s*:?$/u', mb_strtoupper($p))) { $flush(); $inKey = true; $keyNums = null; $solveFor = null; continue; }
        if ($inKey) {
            $cells = array_values(array_filter(array_map('trim', explode("\t", $p)), fn($x) => $x !== ''));
            $nums = array_values(array_filter($cells, fn($x) => preg_match('/^\d{1,3}$/', $x)));
            $lets = array_values(array_filter($cells, fn($x) => preg_match('/^[A-H]$/', $x) || ep_tf_val($x) !== null || preg_match('/^[ĐSđs]{2,4}$/u', $x)));
            if (count($nums) >= 2 && count($nums) >= count($cells) - 1) { $keyNums = $nums; continue; }
            if ($keyNums && count($lets) >= 2) {
                foreach ($keyNums as $i => $n) if (isset($lets[$i])) {
                    if (preg_match('/^[A-H]$/', $lets[$i])) $key[(int)$n] = $lets[$i];
                    elseif (preg_match('/^[ĐSđs]{2,4}$/u', $lets[$i])) $keyTf[(int)$n] = $lets[$i];
                }
                $keyNums = null;
                continue;
            }
            if (preg_match('/^(Câu|Bài)\s*(\d{1,3})\s*[.:)]?\s*(.*)$/u', $p, $m)) {
                $solveFor = (int)$m[2];
                $rest = $m[3];
                if (preg_match('/^(?:Chọn|Đáp án|ĐA)?\s*[:.]?\s*([A-H])\b/u', $rest, $mm) && mb_strlen($rest) < 40) $key[$solveFor] = $mm[1];
                elseif (preg_match('/a\)\s*([ĐS])\s*[,;]?\s*b\)\s*([ĐS])\s*[,;]?\s*c\)\s*([ĐS])\s*[,;]?\s*d\)\s*([ĐS])/u', $rest, $mm)) $keyTf[$solveFor] = $mm[1] . $mm[2] . $mm[3] . $mm[4];
                elseif (preg_match('/^[:\s]*([\-−]?\d+(?:[.,]\d+)?)\s*$/u', $rest, $mm)) $keyShort[$solveFor] = $mm[1];
                elseif ($rest !== '') { $qs[] = ['_sol' => $solveFor, 'text' => $rest]; }
                continue;
            }
            $pairs = ep_key_pairs($p);
            if (count($pairs) >= 2) { $key = $pairs + $key; continue; }
            if (preg_match('/^(Chọn|Đáp án)\s*[:.]?\s*([A-H])\b/u', $p, $mm) && $solveFor) { $key[$solveFor] = $mm[2]; continue; }
            if ($solveFor) $qs[] = ['_sol' => $solveFor, 'text' => $p];
            continue;
        }
        // Dòng bảng đáp án gọn không có tiêu đề (≥ 4 cặp số–chữ)
        if (count(ep_key_pairs($p)) >= 4 && !preg_match('/^(Câu|Bài)\s*\d+\s*[.:)]\s*\D{12,}/u', $p)) { $key = ep_key_pairs($p) + $key; continue; }
        // Bắt đầu câu mới
        $startRe = $useCau ? '/^\s*\**\s*(?:Câu|Bài|Question|Cau)\s*(\d{1,3})\s*[.:)\-–]?\s*(\((?:[^()]*điểm|[^()]*đ)\)\s*[.:]?)?\s*/iu' : '/^\s*(\d{1,3})\s*[.)]\s+/u';
        if (preg_match($startRe, $p, $m)) {
            $flush();
            $cur = ['no' => (int)$m[1], 'section' => $section, 'content' => trim(mb_substr($p, mb_strlen($m[0]))), 'options' => [], 'statements' => [], 'answer_line' => '', 'explanation' => '', 'raw_first' => $raw];
            $mode = 'content';
            continue;
        }
        if (!$cur) continue; // phần đầu đề (tên trường, thời gian…)
        // Đáp án / lời giải trong câu
        if (preg_match('/^(Đáp án|Đáp số|ĐA|Answer|ANSWER|Trả lời)\s*(đúng)?\s*[:.]\s*(.+)$/u', $p, $m)) { $cur['answer_line'] = trim($m[3]); continue; }
        if (preg_match('/^(Lời giải|Hướng dẫn chấm|Hướng dẫn giải|Hướng dẫn|HDC|HD|Biểu điểm|Đáp án chi tiết|Giải thích|Giải)\s*[:.]\s*(.*)$/u', $p, $m)) { $mode = 'expl'; if (trim($m[2]) !== '') $cur['explanation'] .= trim($m[2]) . "\n"; continue; }
        if (preg_match('/^Chọn\s*[:.]?\s*([A-H])\s*\.?$/u', $p, $m)) { $cur['answer_line'] = $m[1]; continue; }
        if ($mode === 'expl') { $cur['explanation'] .= $p . "\n"; continue; }
        // Phương án
        if ($opts = ep_split_options($raw)) {
            $cur['options'] = array_merge($cur['options'], $opts);
            $mode = 'options';
            continue;
        }
        if ($cur['options'] && count($cur['options']) < 8) {
            $next = chr(65 + count($cur['options']));
            if ($more = ep_split_options($raw, $next)) { $cur['options'] = array_merge($cur['options'], $more); $mode = 'options'; continue; }
        }
        // Ý a) b) c) d) của câu đúng/sai
        if (preg_match('/^\s*([a-h])\s*[).]\s*(.+)$/u', $p, $m) && ($section === 'tf' || count($cur['statements']) > 0 || !$cur['options'])) {
            $txt = $m[2];
            $val = null;
            if (preg_match('/\s*[\(\[]\s*(Đ|S|Đúng|Sai)\s*[\)\]]\s*$/u', $txt, $mm)) { $val = ep_tf_val($mm[1]); $txt = trim(mb_substr($txt, 0, -mb_strlen($mm[0]))); }
            elseif (ep_marked($raw)) $val = 1;
            $cur['statements'][] = [$txt, $val, $m[1]];
            $mode = 'options';
            continue;
        }
        if ($mode === 'options' && $cur['options']) { $last = count($cur['options']) - 1; $cur['options'][$last]['text'] .= "\n" . $p; continue; }
        if ($mode === 'options' && $cur['statements']) { $last = count($cur['statements']) - 1; $cur['statements'][$last][0] .= "\n" . $p; continue; }
        $cur['content'] .= "\n" . $p;
    }
    $flush();

    // Gắn lời giải ở cuối đề vào đúng câu
    $sols = [];
    $final = [];
    foreach ($qs as $q) { if (isset($q['_sol'])) $sols[$q['_sol']][] = $q['text']; else $final[] = $q; }
    $items = [];
    foreach ($final as $q) {
        $n = $q['no'];
        $expl = trim($q['explanation'] . (isset($sols[$n]) && !$q['explanation'] ? implode("\n", $sols[$n]) : ''));
        $base = ['no' => $n, 'content' => trim($q['content']), 'explanation' => $expl, 'warn' => ''];
        // Câu đúng/sai 4 ý → tách thành các câu Đúng/Sai
        $hasTfInfo = $q['section'] === 'tf' || isset($keyTf[$n]) || array_filter($q['statements'], fn($x) => $x[1] !== null) || preg_match('/^[ĐSđs\s,;]{4,}$/u', (string)$q['answer_line']);
        if ($q['statements'] && !$q['options'] && !$hasTfInfo) {
            // a) b) c) là các ý của bài tự luận / trả lời ngắn → gộp lại vào đề
            foreach ($q['statements'] as [$txt, $val, $lab]) $q['content'] .= "\n" . $lab . ') ' . $txt;
            $base['content'] = trim($q['content']);
            $q['statements'] = [];
        }
        if ($q['statements'] && !$q['options'] && $q['section'] !== 'essay') {
            $kt = $keyTf[$n] ?? '';
            $ansLine = preg_replace('/[^ĐSđs]/u', '', (string)$q['answer_line']);
            foreach ($q['statements'] as $i => [$txt, $val, $lab]) {
                if ($val === null && $kt !== '') $val = ep_tf_val(mb_substr($kt, $i, 1));
                if ($val === null && mb_strlen($ansLine) === count($q['statements'])) $val = ep_tf_val(mb_substr($ansLine, $i, 1));
                $items[] = ['type' => 'truefalse', 'stem' => $q['content'], 'content' => trim($q['content']) . "\n\n**" . $lab . ")** " . trim($txt), 'tf' => $val, 'source' => $val === null ? 'none' : 'doc', 'part' => $lab] + $base;
                $items[count($items) - 1]['warn'] = $val === null ? 'Chưa biết ý này Đúng hay Sai' : '';
            }
            continue;
        }
        if (count($q['options']) >= 2) {
            $opts = array_map(fn($o) => ep_plain($o['text']), $q['options']);
            $correct = [];
            $src = 'none';
            $stars = array_keys(array_filter($q['options'], fn($o) => $o['star']));
            $marks = array_keys(array_filter($q['options'], fn($o) => $o['mark']));
            $bolds = array_keys(array_filter($q['options'], fn($o) => $o['bold']));
            if ($stars) { $correct = $stars; $src = 'doc'; }
            elseif ($marks && count($marks) < count($q['options'])) { $correct = $marks; $src = 'doc'; }
            elseif (count($bolds) === 1) { $correct = $bolds; $src = 'doc'; }
            if (!$correct && $q['answer_line'] !== '') {
                foreach (ep_answer_letters($q['answer_line']) as $L) { $i = ord($L) - 65; if (isset($opts[$i])) $correct[] = $i; }
                if ($correct) $src = 'doc';
            }
            if (!$correct && isset($key[$n])) { $i = ord($key[$n]) - 65; if (isset($opts[$i])) { $correct = [$i]; $src = 'key'; } }
            $items[] = ['type' => count($correct) > 1 ? 'multiple' : 'single', 'options' => $opts, 'correct' => array_values($correct), 'source' => $src,
                'warn' => $correct ? '' : 'Chưa có đáp án — bấm vào phương án đúng'] + $base;
            continue;
        }
        // Không có phương án: trả lời ngắn hoặc tự luận
        $ans = $q['answer_line'] !== '' ? ep_plain($q['answer_line']) : ($keyShort[$n] ?? '');
        $tf = $ans !== '' ? ep_tf_val($ans) : null;
        if ($tf !== null && $q['section'] !== 'essay') { $items[] = ['type' => 'truefalse', 'tf' => $tf, 'source' => 'doc'] + $base; continue; }
        $isShort = $q['section'] === 'short' || ($ans !== '' && mb_strlen($ans) <= 40 && $q['section'] !== 'essay');
        if ($isShort) {
            $acc = array_values(array_filter(array_map('trim', preg_split('/\s*(?:\||;| hoặc )\s*/u', $ans))));
            if ($acc && preg_match('/^-?\d+,\d+$/', $acc[0])) $acc[] = str_replace(',', '.', $acc[0]);
            $items[] = ['type' => 'short', 'accepted' => $acc, 'source' => $acc ? 'doc' : 'none', 'warn' => $acc ? '' : 'Chưa có đáp án — nhập kết quả đúng'] + $base;
        } else {
            $items[] = ['type' => 'essay', 'rubric' => trim($ans . ($expl !== '' ? "\n" . $expl : '')), 'source' => 'doc', 'warn' => ''] + $base;
        }
    }
    return $items;
}

/* ---------------- AI đọc đề (PDF, ảnh chụp, đề MathType) ---------------- */
/** AI đọc đề: $files = [['mime','path'],...] (PDF / ảnh) hoặc $text (chữ đã trích từ Word) */
function exam_ai_extract(array $files, array $u, string $hint = '', string $text = ''): array
{
    $sys = ai_base_rules() . "\nBạn là trợ lý số hóa đề thi. Đọc TOÀN BỘ đề trong tệp, chép lại CHÍNH XÁC từng câu (không tóm tắt, không sửa nội dung), công thức viết LaTeX trong \$…\$ (nhân đôi dấu \\ trong JSON).\n"
        . "Quy tắc:\n- type: single (1 đáp án đúng), multiple (nhiều đáp án), truefalse (một mệnh đề đúng/sai), short (trả lời ngắn/điền số), essay (tự luận).\n"
        . "- Câu Đúng/Sai có 4 ý a) b) c) d): tách thành 4 câu truefalse, content = phần dẫn + ý tương ứng.\n"
        . "- answer: CHỈ điền khi trong tệp có đáp án (khoanh, gạch chân, tô màu, bảng đáp án, lời giải). Không có thì để null — TUYỆT ĐỐI không tự giải.\n"
        . "  single: chỉ số 0-3; multiple: mảng chỉ số; truefalse: true/false; short: mảng các cách viết đúng; essay: đáp án/hướng dẫn chấm nếu có.\n"
        . "- options: chỉ nội dung, bỏ nhãn A. B.; hình vẽ không chép được thì ghi [Hình vẽ] vào nội dung.\n"
        . 'Trả về JSON: {"title":"tên đề nếu có","questions":[{"no":1,"type":"single","content":"...","options":["..."],"answer":0,"explanation":"..."}]}';
    $msg = 'Số hóa đề thi này.' . ($hint !== '' ? ' Ghi chú: ' . $hint : '');
    if ($text !== '') $msg .= "\n\nNỘI DUNG ĐỀ (trích từ tệp Word; đoạn trong [[ ]] là chữ được gạch chân / tô màu / in đậm — thường là đáp án đúng):\n" . mb_substr($text, 0, 60000);
    $turn = ['role' => 'user', 'text' => $msg];
    if ($files) $turn['files'] = $files;
    $r = ai_call('qimport', $sys, [$turn],
        ['json' => true, 'temperature' => 0.1, 'max_tokens' => 16000, 'no_quota' => true, 'user' => $u, 'timeout' => 170]);
    $j = ai_json($r['text']);
    $items = [];
    foreach ((array)($j['questions'] ?? []) as $k => $x) {
        if (!is_array($x) || trim((string)($x['content'] ?? '')) === '') continue;
        $type = in_array($x['type'] ?? '', ['single', 'multiple', 'truefalse', 'short', 'essay'], true) ? $x['type'] : 'single';
        $a = $x['answer'] ?? null;
        $it = ['no' => (int)($x['no'] ?? $k + 1), 'type' => $type, 'content' => trim((string)$x['content']), 'explanation' => trim((string)($x['explanation'] ?? '')), 'source' => 'none', 'warn' => ''];
        if (in_array($type, ['single', 'multiple'], true)) {
            $it['options'] = array_values(array_map(fn($o) => trim(preg_replace('/^[A-H][.)]\s*/u', '', (string)$o)), (array)($x['options'] ?? [])));
            $c = $a === null ? [] : array_values(array_filter(array_map('intval', (array)$a), fn($i) => $i >= 0 && $i < count($it['options'])));
            $it['correct'] = $c; $it['source'] = $c ? 'doc' : 'none';
            if (count($it['options']) < 2) { $it['type'] = 'essay'; $it['rubric'] = ''; }
        } elseif ($type === 'truefalse') { $it['tf'] = $a === null ? null : (int)(bool)$a; $it['source'] = $a === null ? 'none' : 'doc'; }
        elseif ($type === 'short') { $it['accepted'] = $a === null ? [] : array_values(array_map('strval', (array)$a)); $it['source'] = $it['accepted'] ? 'doc' : 'none'; }
        else { $it['rubric'] = is_string($a) ? $a : ''; $it['source'] = 'doc'; }
        $items[] = exam_item_warn($it);
    }
    return ['title' => trim((string)($j['title'] ?? '')), 'items' => $items];
}

/** AI giải các câu chưa có đáp án (đánh dấu là "AI đề xuất" để giáo viên kiểm tra) */
function exam_ai_solve(array $items, array $u): array
{
    $list = [];
    foreach ($items as $i => $it) {
        $line = '#' . $i . ' [' . $it['type'] . '] ' . $it['content'];
        if (!empty($it['options'])) foreach ($it['options'] as $k => $o) $line .= "\n  " . chr(65 + $k) . '. ' . $o;
        $list[] = $line;
    }
    $sys = ai_base_rules() . "\nBạn là giáo viên giỏi. Giải từng câu hỏi dưới đây thật cẩn thận (tự kiểm tra lại), trả về đáp án và lời giải ngắn gọn (LaTeX trong \$…\$).\n"
        . 'Trả về JSON: {"answers":[{"id":0,"answer": chỉ số 0-3 | mảng chỉ số | true/false | ["giá trị"] ,"explanation":"...","confidence":"cao|vừa|thấp"}]}';
    $r = ai_call('qimport_solve', $sys, [['role' => 'user', 'text' => implode("\n\n", $list)]], ['json' => true, 'temperature' => 0.2, 'max_tokens' => 12000, 'no_quota' => true, 'user' => $u, 'timeout' => 170]);
    $out = [];
    foreach ((array)(ai_json($r['text'])['answers'] ?? []) as $a) if (isset($a['id'])) $out[(int)$a['id']] = $a;
    return $out;
}

function exam_item_warn(array $it): array
{
    $it['warn'] = '';
    if (in_array($it['type'], ['single', 'multiple'], true) && empty($it['correct'])) $it['warn'] = 'Chưa có đáp án — bấm vào phương án đúng';
    if ($it['type'] === 'truefalse' && ($it['tf'] ?? null) === null) $it['warn'] = 'Chưa biết Đúng hay Sai';
    if ($it['type'] === 'short' && empty($it['accepted'])) $it['warn'] = 'Chưa có đáp án — nhập kết quả đúng';
    return $it;
}

/** Chuyển một câu đã duyệt sang dữ liệu lưu ngân hàng (dùng question_from_input) */
function exam_item_to_input(array $it, array $def): array
{
    $in = $def + ['type' => $it['type'], 'content' => $it['content'], 'explanation' => $it['explanation'] ?? '', 'difficulty' => $it['difficulty'] ?? ($def['difficulty'] ?? 'medium'), 'topic' => ($it['topic'] ?? '') ?: ($def['topic'] ?? '')];
    if (in_array($it['type'], ['single', 'multiple'], true)) { $in['options'] = $it['options'] ?? []; $in['correct'] = $it['correct'] ?? []; }
    elseif ($it['type'] === 'truefalse') $in['tf'] = !empty($it['tf']) ? '0' : '1'; // ngân hàng: 0 = Đúng, 1 = Sai
    elseif ($it['type'] === 'short') $in['accepted'] = implode("\n", (array)($it['accepted'] ?? []));
    elseif ($it['type'] === 'essay') $in['rubric'] = $it['rubric'] ?? '';
    return $in;
}
