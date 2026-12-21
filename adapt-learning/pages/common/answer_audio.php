<?php
/** Bản ghi âm câu hỏi nói: học viên tải lên khi làm bài; nghe lại có kiểm tra quyền */
$u = require_login();
$uid = (int)$u['id'];
if (is_post()) {
    verify_csrf();
    if ($u['role'] !== 'student') json_out(['ok' => false, 'error' => 'Chỉ học viên nộp bài nói.'], 403);
    $f = $_FILES['audio'] ?? null;
    try {
        if (!$f || ($f['error'] ?? 4) !== UPLOAD_ERR_OK) throw new RuntimeException(($f['error'] ?? 0) === UPLOAD_ERR_INI_SIZE ? 'Bản ghi âm quá dài.' : 'Chưa tải được bản ghi âm, thử lại nhé.');
        if ($f['size'] > 12 * 1024 * 1024) throw new RuntimeException('Bản ghi âm lớn hơn 12 MB.');
        if ($f['size'] < 500) throw new RuntimeException('Bản ghi âm trống, em thử nói lại nhé.');
        $mime = function_exists('finfo_open') ? (string)(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']) : 'audio/webm';
        $ext = ['audio/webm' => 'webm', 'video/webm' => 'webm', 'audio/ogg' => 'ogg', 'application/ogg' => 'ogg', 'audio/mp4' => 'm4a', 'video/mp4' => 'mp4', 'audio/x-m4a' => 'm4a', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'audio/wave' => 'wav'][$mime] ?? null;
        if (!$ext) throw new RuntimeException('Định dạng ghi âm không hỗ trợ (' . $mime . ').');
        $rel = 'answers/' . $uid . '/' . date('Ym');
        $dir = ROOT . '/storage/' . $rel;
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Không tạo được thư mục lưu bản ghi âm.');
        $name = bin2hex(random_bytes(12)) . '.' . $ext;
        if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) throw new RuntimeException('Không lưu được bản ghi âm.');
        json_out(['ok' => true, 'path' => $rel . '/' . $name, 'url' => speech_audio_url($rel . '/' . $name)]);
    } catch (RuntimeException $ex) { json_out(['ok' => false, 'error' => $ex->getMessage()]); }
}
$p = (string)input('f');
if (!preg_match('~^answers/(\d+)/\d{6}/[a-f0-9]{20,40}\.(webm|ogg|mp4|m4a|wav)$~', $p, $m)) { http_response_code(404); exit; }
$owner = (int)$m[1];
$ok = $owner === $uid || in_array($u['role'], ['teacher', 'admin'], true)
    || ($u['role'] === 'parent' && val('SELECT 1 FROM parent_links WHERE parent_id = ? AND student_id = ?', [$uid, $owner]));
$full = ROOT . '/storage/' . $p;
if (!$ok || !is_file($full)) { http_response_code(404); exit; }
while (ob_get_level()) ob_end_clean();
$size = filesize($full);
header('Content-Type: ' . ['webm' => 'audio/webm', 'ogg' => 'audio/ogg', 'mp4' => 'audio/mp4', 'm4a' => 'audio/mp4', 'wav' => 'audio/wav'][$m[2]]);
header('Accept-Ranges: bytes');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=86400');
// Hỗ trợ tua (Range) cho trình phát âm thanh
$start = 0; $end = $size - 1;
if (preg_match('/bytes=(\d*)-(\d*)/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $r)) {
    if ($r[1] !== '') $start = (int)$r[1];
    if ($r[2] !== '') $end = min((int)$r[2], $size - 1);
    if ($r[1] === '' && $r[2] !== '') { $start = max(0, $size - (int)$r[2]); $end = $size - 1; }
    if ($start > $end || $start >= $size) { http_response_code(416); header('Content-Range: bytes */' . $size); exit; }
    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
}
header('Content-Length: ' . ($end - $start + 1));
$fh = fopen($full, 'rb');
fseek($fh, $start);
$left = $end - $start + 1;
while ($left > 0 && !feof($fh)) { $chunk = fread($fh, min(65536, $left)); echo $chunk; $left -= strlen($chunk); }
fclose($fh);
exit;
