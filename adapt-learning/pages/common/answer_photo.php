<?php
/** Ảnh bài làm tự luận (viết tay rồi chụp): học viên tải lên khi làm bài; xem lại có kiểm tra quyền */
$u = require_login();
$uid = (int)$u['id'];
if (is_post()) {
    verify_csrf();
    if ($u['role'] !== 'student') json_out(['ok' => false, 'error' => 'Chỉ học viên nộp ảnh bài làm.'], 403);
    $f = $_FILES['photo'] ?? null;
    try {
        if (!$f || ($f['error'] ?? 4) !== UPLOAD_ERR_OK) throw new RuntimeException(($f['error'] ?? 0) === UPLOAD_ERR_INI_SIZE ? 'Ảnh quá lớn.' : 'Chưa tải được ảnh, thử lại nhé.');
        if ($f['size'] > 15 * 1024 * 1024) throw new RuntimeException('Ảnh lớn hơn 15 MB.');
        $info = @getimagesize($f['tmp_name']);
        $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
        if (!$ext) throw new RuntimeException('Chỉ nhận ảnh JPG, PNG hoặc WEBP.');
        $rel = 'answers/' . $uid . '/' . date('Ym');
        $dir = ROOT . '/storage/' . $rel;
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Không tạo được thư mục lưu ảnh.');
        $name = bin2hex(random_bytes(12)) . '.' . $ext;
        if (!move_uploaded_file($f['tmp_name'], $dir . '/' . $name)) throw new RuntimeException('Không lưu được ảnh.');
        json_out(['ok' => true, 'path' => $rel . '/' . $name, 'url' => essay_photo_url($rel . '/' . $name)]);
    } catch (RuntimeException $ex) { json_out(['ok' => false, 'error' => $ex->getMessage()]); }
}
$p = (string)input('f');
if (!preg_match('~^answers/(\d+)/\d{6}/[a-f0-9]{20,40}\.(jpg|png|webp)$~', $p, $m)) { http_response_code(404); exit; }
$owner = (int)$m[1];
$ok = $owner === $uid || in_array($u['role'], ['teacher', 'admin'], true)
    || ($u['role'] === 'parent' && val('SELECT 1 FROM parent_links WHERE parent_id = ? AND student_id = ?', [$uid, $owner]));
$full = ROOT . '/storage/' . $p;
if (!$ok || !is_file($full)) { http_response_code(404); exit; }
while (ob_get_level()) ob_end_clean();
header('Content-Type: ' . ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$m[2]]);
header('Content-Length: ' . filesize($full));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=86400');
readfile($full);
exit;
