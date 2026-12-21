<?php
/**
 * Đọc câu hỏi theo các định dạng chuẩn của Moodle: Aiken, GIFT, Moodle XML.
 * Mỗi hàm trả về danh sách [vị_trí, dữ_liệu_biểu_mẫu | null, lý_do_bỏ_qua].
 * Dữ liệu biểu mẫu có dạng đầu vào của question_from_input().
 */
declare(strict_types=1);

/** Tự nhận dạng định dạng theo đuôi tệp và nội dung */
function detect_qformat(string $name, string $text): string
{
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($ext === 'xml' || preg_match('/^\s*(<\?xml|<quiz)/i', $text)) return 'xml';
    if ($ext === 'gift' || preg_match('/\{\s*(=|~|T\b|F\b|TRUE|FALSE|#)/', $text) || str_contains($text, '::')) return 'gift';
    if (preg_match('/^\s*ANSWER\s*:\s*[A-Z]\s*$/mi', $text)) return 'aiken';
    return 'word';
}

/* ================= Aiken ================= */
function parse_aiken(string $text): array
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $out = []; $q = []; $opts = []; $n = 0;
    $flush = function (?string $ans) use (&$q, &$opts, &$out, &$n) {
        if (!$q && !$opts) return;
        $n++;
        $content = trim(implode("\n", $q));
        if (!$opts || $ans === null) { $out[] = ['Câu ' . $n, null, 'Thiếu phương án hoặc dòng ANSWER:']; }
        else {
            $idx = ord(strtoupper($ans)) - 65;
            $out[] = ['Câu ' . $n, ['type' => 'single', 'content' => $content, 'options' => $opts, 'correct' => [$idx]], ''];
        }
        $q = []; $opts = [];
    };
    foreach (explode("\n", $text) as $line) {
        $t = trim($line);
        if ($t === '') { if ($opts) continue; if ($q) $q[] = ''; continue; }
        if (preg_match('/^ANSWER\s*:\s*([A-Za-z])\s*$/i', $t, $m)) { $flush($m[1]); continue; }
        if (preg_match('/^([A-Z])[.)]\s+(.+)$/', $t, $m) && ($opts || $q)) { $opts[] = $m[2]; continue; }
        if ($opts) $flush(null); // gặp câu mới khi câu trước thiếu ANSWER
        $q[] = $t;
    }
    $flush(null);
    return $out;
}

/* ================= GIFT ================= */
function gift_unescape(string $s): string
{
    return trim(strtr($s, ['\\~' => '~', '\\=' => '=', '\\#' => '#', '\\{' => '{', '\\}' => '}', '\\:' => ':']));
}

/** Tách theo ký tự đặc biệt không bị thoát bằng \ */
function gift_split(string $s, string $chars): array
{
    $parts = []; $cur = ''; $kinds = [''];
    $len = strlen($s); $math = false;
    for ($i = 0; $i < $len; $i++) {
        $c = $s[$i];
        if ($c === '\\' && $i + 1 < $len) { $cur .= $c . $s[$i + 1]; $i++; continue; }
        if ($c === '$') $math = !$math; // không tách bên trong công thức $…$
        if (!$math && str_contains($chars, $c)) { $parts[] = $cur; $kinds[] = $c; $cur = ''; continue; }
        $cur .= $c;
    }
    $parts[] = $cur;
    return [$parts, $kinds];
}

function parse_gift(string $text): array
{
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = preg_replace('/^\x{FEFF}/u', '', $text);
    $lines = array_filter(explode("\n", $text), fn($l) => !preg_match('/^\s*\/\//', $l));
    $blocks = preg_split('/\n\s*\n/', implode("\n", $lines));
    $out = []; $topic = null; $n = 0;
    foreach ($blocks as $b) {
        $b = trim($b);
        if ($b === '') continue;
        if (preg_match('/^\$CATEGORY:\s*(.+)$/mi', $b, $m)) {
            $path = array_values(array_filter(array_map('trim', explode('/', $m[1])), fn($x) => $x !== '' && !preg_match('/^\$(course|system|module)\$$/', $x) && $x !== 'top'));
            $topic = $path ? end($path) : null;
            $b = trim(preg_replace('/^\$CATEGORY:.*$/mi', '', $b));
            if ($b === '') continue;
        }
        $n++;
        $where = 'Câu ' . $n;
        $title = null;
        if (preg_match('/^::(.*?)::/s', $b, $m)) { $title = trim($m[1]); $b = trim(substr($b, strlen($m[0]))); }
        $b = preg_replace('/^\[(html|markdown|plain|moodle)\]/i', '', $b);
        // Tìm khối đáp án { … } không bị thoát
        $open = -1; $close = -1;
        for ($i = 0, $L = strlen($b); $i < $L; $i++) {
            if ($b[$i] === '\\') { $i++; continue; }
            if ($b[$i] === '{' && $open < 0) $open = $i;
            elseif ($b[$i] === '}' && $open >= 0) { $close = $i; break; }
        }
        if ($open < 0 || $close < 0) { $out[] = [$where, null, 'Không thấy khối đáp án { }']; continue; }
        $before = substr($b, 0, $open); $after = substr($b, $close + 1); $ans = trim(substr($b, $open + 1, $close - $open - 1));
        $content = gift_unescape($before) . (trim($after) !== '' ? ' _____ ' . gift_unescape($after) : '');
        if (gift_html($b)) $content = qf_html_to_text($content);
        if (trim($content) === '' && $title) $content = $title;
        $general = '';
        if (preg_match('/####(.*)$/s', $ans, $m)) { $general = gift_unescape($m[1]); $ans = trim(substr($ans, 0, -strlen($m[0]))); }
        $base = ['content' => $content, 'explanation' => $general, 'topic' => $topic];

        if ($ans === '') { $out[] = [$where, $base + ['type' => 'essay', 'rubric' => ''], '']; continue; }
        if (preg_match('/^(T|TRUE|F|FALSE)\b(.*)$/is', $ans, $m)) {
            $out[] = [$where, $base + ['type' => 'truefalse', 'tf' => in_array(strtoupper($m[1]), ['T', 'TRUE'], true) ? '0' : '1'], ''];
            continue;
        }
        if ($ans[0] === '#') {
            [$parts] = gift_split(substr($ans, 1), '=');
            $vals = [];
            foreach ($parts as $p) {
                $p = preg_replace('/^%-?\d+(\.\d+)?%/', '', trim($p));
                $p = trim(explode('#', $p)[0]);
                if ($p === '') continue;
                if (preg_match('/^(-?[\d.]+)\.\.(-?[\d.]+)$/', $p, $r)) $vals[] = (string)((+$r[1] + +$r[2]) / 2);
                else $vals[] = trim(explode(':', $p)[0]);
            }
            if (!$vals) { $out[] = [$where, null, 'Câu số thiếu đáp án']; continue; }
            $out[] = [$where, $base + ['type' => 'short', 'accepted' => implode("\n", $vals)], ''];
            continue;
        }
        if (str_contains($ans, '->')) { $out[] = [$where, null, 'Dạng ghép đôi (matching) chưa được hỗ trợ']; continue; }
        [$parts, $kinds] = gift_split($ans, '=~');
        $opts = []; $correct = []; $hasWrong = false; $partial = false;
        foreach ($parts as $k => $p) {
            if ($k === 0) continue; // phần trước dấu = hoặc ~ đầu tiên
            $kind = $kinds[$k];
            $p = trim($p);
            $w = null;
            if (preg_match('/^%(-?\d+(?:\.\d+)?)%/', $p, $m)) { $w = (float)$m[1]; $p = substr($p, strlen($m[0])); $partial = true; }
            [$txt] = gift_split($p, '#');
            $txt = gift_unescape($txt[0]);
            if ($txt === '') continue;
            $isRight = $kind === '=' || ($w !== null && $w > 0);
            if ($kind === '~') $hasWrong = true;
            if ($isRight) $correct[] = count($opts);
            $opts[] = $txt;
        }
        if (!$opts) { $out[] = [$where, null, 'Không đọc được phương án']; continue; }
        if (!$hasWrong) { $out[] = [$where, $base + ['type' => 'short', 'accepted' => implode("\n", $opts)], '']; continue; }
        if (!$correct) { $out[] = [$where, null, 'Không có phương án đúng']; continue; }
        $out[] = [$where, $base + ['type' => count($correct) > 1 || $partial && count($correct) > 1 ? 'multiple' : 'single', 'options' => $opts, 'correct' => $correct], ''];
    }
    return $out;
}

function gift_html(string $b): bool
{
    return (bool)preg_match('/<(p|br|div|span|b|strong|i|em|sup|sub|img)\b/i', $b);
}

/* ================= Moodle XML ================= */
/** Đổi HTML của Moodle thành chữ thường; ảnh nhúng được lưu lại và chèn dưới dạng ![](…) */
function qf_html_to_text(string $html, array $files = []): string
{
    $html = preg_replace_callback('/<img\b[^>]*src=["\']([^"\']+)["\'][^>]*>/i', function ($m) use ($files) {
        $src = html_entity_decode($m[1]);
        if (preg_match('~@@PLUGINFILE@@/(.+)$~', $src, $f)) {
            $name = rawurldecode($f[1]);
            return isset($files[$name]) ? "\n![hình](" . $files[$name] . ")\n" : '';
        }
        if (preg_match('~^data:image/[a-z]+;base64,(.+)$~i', $src, $d)) { $p = save_image_bytes((string)base64_decode($d[1], true)); return $p ? "\n![hình]($p)\n" : ''; }
        return preg_match('~^https://~', $src) ? "\n![hình]($src)\n" : '';
    }, $html);
    $html = preg_replace('/<sup>(.*?)<\/sup>/is', '$^{$1}$', $html);
    $html = preg_replace('/<sub>(.*?)<\/sub>/is', '$_{$1}$', $html);
    $html = preg_replace('/<br\s*\/?>/i', "\n", $html);
    $html = preg_replace('/<\/(p|div|li|tr|h[1-6])>/i', "\n", $html);
    $html = preg_replace('/<li[^>]*>/i', '- ', $html);
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace("\u{00A0}", ' ', $text);
    $text = preg_replace("/[ \t]+\n/", "\n", $text);
    return trim(preg_replace("/\n{3,}/", "\n\n", $text));
}

/** Lấy ảnh nhúng (base64) trong một phần tử XML, lưu vào uploads */
function qf_files(?SimpleXMLElement $el): array
{
    $files = [];
    if (!$el) return $files;
    foreach ($el->file ?? [] as $f) {
        $name = (string)$f['name'];
        $p = save_image_bytes((string)base64_decode(preg_replace('/\s+/', '', (string)$f), true));
        if ($p) $files[$name] = $p;
    }
    return $files;
}

function qf_text(?SimpleXMLElement $el): string
{
    if (!$el) return '';
    $raw = (string)($el->text ?? '');
    if (isset($el->text) && $el->text->children()->count()) {
        // <text> có thẻ con (HTML không bọc CDATA): lấy nguyên phần bên trong
        $raw = preg_replace('~^<text[^>]*>|</text>$~', '', trim((string)$el->text->asXML()));
    }
    $fmt = (string)($el['format'] ?? 'html');
    return in_array($fmt, ['html', 'moodle_auto_format'], true) || preg_match('/<[a-z][^>]*>/i', $raw) ? qf_html_to_text($raw, qf_files($el)) : trim($raw);
}

function parse_moodle_xml(string $xml): array
{
    libxml_use_internal_errors(true);
    $doc = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
    if (!$doc) throw new RuntimeException('Tệp XML không hợp lệ (không đọc được cấu trúc Moodle XML).');
    $out = []; $topic = null; $n = 0;
    foreach ($doc->question as $q) {
        $type = (string)$q['type'];
        if ($type === 'category') {
            $path = array_values(array_filter(array_map('trim', explode('/', (string)($q->category->text ?? ''))), fn($x) => $x !== '' && !preg_match('/^\$(course|system|module)\$$/', $x) && $x !== 'top' && $x !== 'Default for' ));
            $topic = $path ? mb_substr(end($path), 0, 120) : null;
            continue;
        }
        $n++;
        $name = trim((string)($q->name->text ?? ''));
        $where = 'Câu ' . $n . ($name !== '' ? ' (' . mb_strimwidth($name, 0, 40, '…') . ')' : '');
        $content = qf_text($q->questiontext);
        if ($content === '') $content = $name;
        $expl = qf_text($q->generalfeedback);
        $base = ['content' => $content, 'explanation' => $expl, 'topic' => $topic];
        $answers = [];
        foreach ($q->answer ?? [] as $a) $answers[] = ['f' => (float)$a['fraction'], 't' => qf_text($a)];
        switch ($type) {
            case 'multichoice':
                $opts = array_column($answers, 't');
                $correct = array_keys(array_filter($answers, fn($a) => $a['f'] > 0));
                $single = strtolower(trim((string)($q->single ?? 'true'))) !== 'false';
                if (count($opts) < 2 || !$correct) { $out[] = [$where, null, 'Thiếu phương án hoặc đáp án đúng']; break; }
                $out[] = [$where, $base + ['type' => $single && count($correct) === 1 ? 'single' : 'multiple', 'options' => $opts, 'correct' => array_values($correct)], ''];
                break;
            case 'truefalse':
                $right = null;
                foreach ($answers as $a) if ($a['f'] > 0) $right = mb_strtolower($a['t']);
                if ($right === null) { $out[] = [$where, null, 'Thiếu đáp án đúng']; break; }
                $out[] = [$where, $base + ['type' => 'truefalse', 'tf' => in_array($right, ['true', 'đúng', 'dung'], true) ? '0' : '1'], ''];
                break;
            case 'shortanswer':
            case 'numerical':
                $acc = array_values(array_filter(array_map(fn($a) => $a['t'], array_filter($answers, fn($a) => $a['f'] >= 100 || ($a['f'] > 0 && $type === 'numerical'))), fn($t) => $t !== '' && $t !== '*'));
                if (!$acc) $acc = array_values(array_filter(array_column(array_filter($answers, fn($a) => $a['f'] > 0), 't')));
                if (!$acc) { $out[] = [$where, null, 'Thiếu đáp án']; break; }
                $out[] = [$where, $base + ['type' => 'short', 'accepted' => implode("\n", $acc)], ''];
                break;
            case 'essay':
                $out[] = [$where, $base + ['type' => 'essay', 'rubric' => qf_text($q->graderinfo)], ''];
                break;
            default:
                $labels = ['description' => 'Đoạn mô tả (không phải câu hỏi)', 'cloze' => 'Dạng Cloze (điền nhiều chỗ trống)', 'multianswer' => 'Dạng Cloze (điền nhiều chỗ trống)', 'matching' => 'Dạng ghép đôi', 'ddwtos' => 'Dạng kéo thả', 'gapselect' => 'Dạng chọn từ điền chỗ trống', 'calculated' => 'Dạng tính toán có tham số'];
                $out[] = [$where, null, ($labels[$type] ?? 'Dạng ' . $type) . ' chưa được hỗ trợ'];
        }
    }
    if (!$n) throw new RuntimeException('Không tìm thấy câu hỏi nào trong tệp Moodle XML.');
    return $out;
}
