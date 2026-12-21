<?php
/**
 * Video bài giảng: slide + lời giảng cho từng bài (cột lessons.lecture, JSON {slides:[…]}).
 * Giọng đọc AI tiếng Việt: Gemini, lưu thành mp3 trong uploads/tts/<id bài>/ nên trình duyệt nào cũng nghe được.
 * Giọng dự phòng tạo sẵn (mã nguồn mở) nằm ở assets/tts/, tự xóa dần khi slide đã có giọng Gemini.
 * Chưa có file giọng thì trình phát dùng giọng đọc của trình duyệt, không có thì chỉ hiện phụ đề.
 */

const TTS_MODEL_DEFAULT = 'gemini-2.5-flash-preview-tts';

/** Giọng đọc bài giảng (Gemini, tạo sẵn thành mp3 trong uploads/tts/) */
function tts_voices(): array
{
    return [
        'Kore' => ['Kore', 'Nữ · rõ ràng, chắc chắn'],
        'Aoede' => ['Aoede', 'Nữ · nhẹ nhàng'],
        'Leda' => ['Leda', 'Nữ · trẻ trung'],
        'Charon' => ['Charon', 'Nam · truyền cảm'],
        'Orus' => ['Orus', 'Nam · trầm, chắc chắn'],
    ];
}

function tts_voice(): string
{
    $v = setting('tts_voice');
    return isset(tts_voices()[$v]) ? $v : 'Kore';
}

/** Đã có khóa Gemini chưa */
function tts_ready(string $voice = ''): bool
{
    foreach (ai_pool() as $x) if ($x['kind'] === 'gemini') return true;
    return false;
}

/** Chuẩn hóa lời giảng trước khi đọc: chữ cái, kí hiệu toán đọc theo kiểu Việt (R → e-rờ, x → ích, AB → a bê) */
function tts_norm(string $t): string
{
    static $L = ['a' => 'a', 'b' => 'bê', 'c' => 'xê', 'd' => 'đê', 'đ' => 'đê', 'e' => 'e', 'f' => 'ép', 'g' => 'giê', 'h' => 'hát', 'i' => 'i', 'j' => 'gi', 'k' => 'ca',
        'l' => 'e-lờ', 'm' => 'em-mờ', 'n' => 'en-nờ', 'o' => 'o', 'p' => 'pê', 'q' => 'qui', 'r' => 'e-rờ', 's' => 'ét', 't' => 'tê', 'u' => 'u', 'v' => 'vê', 'w' => 'vê kép', 'x' => 'ích', 'y' => 'i', 'z' => 'dét'];
    static $W = ['cos' => 'cô-sin', 'Cos' => 'Cô-sin', 'cot' => 'cô-tang', 'tan' => 'tang', 'Tan' => 'Tang', 'alpha' => 'an-pha', 'beta' => 'bê-ta', 'delta' => 'đen-ta', 'Delta' => 'Đen-ta',
        'video' => 'vi-đê-ô', 'parabol' => 'pa-ra-bôn', 'Parabol' => 'Pa-ra-bôn', 'GeoGebra' => 'Giê-ô-giê-bra', 'Pythagore' => 'Pi-ta-go', 'COUNTIF' => 'Cao-ních-ép', 'COUNTIFS' => 'Cao-ních-ép-ét',
        'SUM' => 'Xăm', 'Enter' => 'En-tơ', 'Excel' => 'Ếch-xeo', 'Mendel' => 'Men-đen', 'wifi' => 'oai-phai', 'Google' => 'Gu-gồ', 'compa' => 'com-pa', 'inox' => 'i-nốc', 'radian' => 'ra-đi-an'];
    return preg_replace_callback('/(?<![\p{L}\p{N}-])[A-Za-zĐđ]+(?![\p{L}\p{N}])/u', function ($m) use ($L, $W) {
        $w = $m[0];
        if (isset($W[$w])) return $W[$w];
        if (preg_match('/^[A-ZĐ]{1,5}$/u', $w)) return implode(' ', array_map(fn($c) => $L[mb_strtolower($c)] ?? $c, mb_str_split($w)));
        if (preg_match('/^[a-zđ]$/u', $w)) return $L[$w] ?? $w;
        return $w;
    }, $t);
}

function lecture_data(array $l): ?array
{
    if (empty($l['lecture'])) return null;
    $d = json_decode((string)$l['lecture'], true);
    return is_array($d) && !empty($d['slides']) && is_array($d['slides']) ? $d : null;
}

/** Toàn bộ lời giảng của một slide (lời mở đầu + lời từng ý), đúng thứ tự trình phát đọc */
function lecture_slide_text(array $s): string
{
    $t = [trim((string)($s['say'] ?? ''))];
    foreach ((array)($s['parts'] ?? []) as $p) $t[] = trim((string)($p['say'] ?? ''));
    return trim(implode(' ', array_filter($t, fn($x) => $x !== '')));
}

/** Đường dẫn file giọng của một slide; đổi lời giảng hoặc giọng thì tên file đổi theo */
function lecture_audio_path(int $lessonId, int $idx, string $text, ?string $voice = null): string
{
    return 'uploads/tts/' . $lessonId . '/' . $idx . '-' . substr(md5(($voice ?? tts_voice()) . '|' . $text), 0, 10) . '.mp3';
}

/** Các slide đã có file giọng: [số slide => đường dẫn] */
/**
 * Tệp giọng Gemini đã có của một slide. Tên tệp "<số slide>-<mã nội dung>.mp3": khi chèn thêm slide (số slide đổi)
 * vẫn tìm lại được theo mã nội dung, không phải tạo lại giọng cho các slide cũ.
 */
function lecture_audio_find(int $lessonId, int $idx, string $text): ?string
{
    static $dir = [];
    $p = lecture_audio_path($lessonId, $idx, $text);
    if (is_file(ROOT . '/' . $p)) return $p;
    if (!isset($dir[$lessonId])) {
        $dir[$lessonId] = [];
        foreach (glob(ROOT . '/uploads/tts/' . $lessonId . '/*-*.mp3') ?: [] as $f) {
            if (preg_match('/-([0-9a-f]{10})\.mp3$/', $f, $m)) $dir[$lessonId][$m[1]] = 'uploads/tts/' . $lessonId . '/' . basename($f);
        }
    }
    return $dir[$lessonId][substr(md5(tts_voice() . '|' . $text), 0, 10)] ?? null;
}

function lecture_audio_map(int $lessonId, array $data): array
{
    $out = [];
    foreach ($data['slides'] as $i => $s) {
        $txt = lecture_slide_text($s);
        if ($txt === '') continue;
        $p = lecture_audio_find($lessonId, $i, $txt);
        if ($p !== null) { $out[$i] = $p . '?v=' . filemtime(ROOT . '/' . $p); continue; }
        // Giọng mã nguồn mở (Piper, tiếng Việt) tạo sẵn, đưa lên cùng mã nguồn: tên tệp theo nội dung lời giảng
        $q = 'assets/tts/' . substr(md5('piper25h|' . $txt), 0, 12) . '.mp3';
        if (is_file(ROOT . '/' . $q)) $out[$i] = $q . '?v=' . filemtime(ROOT . '/' . $q);
    }
    return $out;
}

/** Thời lượng ước tính (phút) của video bài giảng */
function lecture_minutes(array $data): int
{
    $chars = 0;
    foreach ($data['slides'] as $s) $chars += mb_strlen(lecture_slide_text($s));
    return max(1, (int)round($chars / 14.5 / 60 + count($data['slides']) * 0.02));
}

/** Khối trình phát đặt trong trang bài học */
/** $free: được tua tự do (đã học xong bài, hoặc giáo viên/quản trị xem); học sinh học lần đầu phải xem lần lượt và trả lời câu hỏi giữa video */
function lecture_block(array $l, string $course, bool $free = true): string
{
    $d = lecture_data($l);
    if (!$d) return '';
    $payload = ['slides' => $d['slides'], 'audio' => (object)lecture_audio_map((int)$l['id'], $d), 'theme' => (string)($d['theme'] ?? '')];
    $json = str_replace('</', '<\/', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    $photo = $d['photo'] ?? 'assets/img/home/online.webp';
    return '<link rel="stylesheet" href="assets/css/lecture.css?v=' . APP_VERSION . '">'
        . '<section class="lec-wrap" data-anim><div class="lec-head"><span class="lec-head-ic">' . icon('play-solid') . '</span><div><b>Video bài giảng</b><small>'
        . count($d['slides']) . ' slide · khoảng ' . lecture_minutes($d) . ' phút · có phụ đề' . ($payload['audio'] != new stdClass() ? ' · giọng AI' : '') . '</small></div></div>'
        . '<div data-lecture data-free="' . ($free ? '1' : '0') . '" data-course="' . e($course) . '" data-lesson="' . e($l['title']) . '" data-photo="' . e($photo) . '"><script type="application/json">' . $json . '</script></div></section>'
        . '<script src="assets/js/lecture.js?v=' . APP_VERSION . '"></script>';
}

/** Gọi Gemini đọc một đoạn tiếng Việt. Trả về PCM 16-bit (base64) và tần số lấy mẫu. */
/**
 * Gọi Gemini đọc lời giảng. $parts > 1: nhiều slide trong một lần gọi (ngăn bằng dòng trống), dặn nghỉ dài giữa các đoạn
 * để trang quản trị cắt lại thành từng slide — tiết kiệm lượt miễn phí (mỗi video một lần gọi thay vì mỗi slide một lần).
 */
function tts_gemini(string $text, string $voice, int $parts = 1): array
{
    // Có nhiều khóa Gemini (Quản trị → Nguồn AI) thì khóa nào hết lượt giọng đọc trong ngày sẽ được bỏ qua, chuyển sang khóa khác.
    // Lượt miễn phí tính theo dự án Google và đặt lại lúc 0 giờ theo giờ Thái Bình Dương (khoảng 14–15 giờ Việt Nam).
    $keys = array_values(array_filter(ai_pool(), fn($x) => $x['kind'] === 'gemini'));
    if (!$keys) throw new RuntimeException('Chưa có khóa Gemini. Vào Quản trị → Nguồn AI để thêm khóa (miễn phí tại aistudio.google.com).');
    $day = (new DateTime('now', new DateTimeZone('America/Los_Angeles')))->format('Y-m-d');
    $model = trim((string)setting('tts_model')) ?: TTS_MODEL_DEFAULT;
    // Lời dặn ngắn kiểu "đạo diễn" (dài quá thì model TTS tưởng phải viết chữ và báo lỗi 400). Nhiều slide: mỗi đoạn kết bằng "..." để nghỉ dài.
    $clean = tts_norm($text);
    if ($parts > 1) $clean = implode("\n\n", array_map(fn($x) => rtrim(trim($x), ' .') . '. ...', preg_split('/\n\s*\n/u', $clean)));
    $prompt = 'Read aloud in natural, expressive Vietnamese like an inspiring, warm, human university lecturer — use natural intonation, gentle emphasis on key phrases, authentic breathing pauses, and a lively, engaging cadence (never robotic or monotone)' . ($parts > 1 ? ', with a clear long pause between paragraphs' : '') . ":\n\n" . $clean;
    $body = ['contents' => [['parts' => [['text' => $prompt]]]],
        'generationConfig' => ['responseModalities' => ['AUDIO'], 'speechConfig' => ['voiceConfig' => ['prebuiltVoiceConfig' => ['voiceName' => $voice]]]]];
    $tried = 0; $daily = 0; $last = '';
    foreach ($keys as $p) {
        $flag = 'ttsday:' . substr(md5((string)$p['api_key']), 0, 12);
        if (setting($flag) === $day) { $daily++; continue; }
        $tried++;
        [$code, $j] = ai_http(ai_base_of($p) . '/models/' . rawurlencode($model) . ':generateContent', ['x-goog-api-key: ' . $p['api_key']], $body, 170);
        if ($code === 429) {
            $last = (string)($j['error']['message'] ?? 'Hết lượt tạm thời');
            if (preg_match('/per ?day|PerDay|daily/i', $last . json_encode($j['error']['details'] ?? []))) { set_setting($flag, $day); $daily++; }
            continue;
        }
        if ($code !== 200) throw new RuntimeException('Gemini báo lỗi ' . $code . ': ' . mb_substr((string)($j['error']['message'] ?? json_encode($j)), 0, 300));
        $inline = $j['candidates'][0]['content']['parts'][0]['inlineData'] ?? $j['candidates'][0]['content']['parts'][0]['inline_data'] ?? null;
        if (!$inline || empty($inline['data'])) throw new RuntimeException('Gemini không trả về âm thanh (model ' . $model . ').');
        $rate = preg_match('/rate=(\d+)/', (string)($inline['mimeType'] ?? $inline['mime_type'] ?? ''), $m) ? (int)$m[1] : 24000;
        return ['pcm' => $inline['data'], 'rate' => $rate];
    }
    if ($daily >= count($keys)) throw new RuntimeException('RATEDAY:Cả ' . count($keys) . ' khóa Gemini đã hết lượt giọng đọc hôm nay. Lượt mới có lại sau khoảng 14–15 giờ chiều (giờ Việt Nam).');
    throw new RuntimeException('RATE:Gemini tạm giới hạn số lần gọi mỗi phút. ' . mb_substr($last, 0, 160));
}
