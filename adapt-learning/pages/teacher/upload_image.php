<?php
/** Tải ảnh minh họa cho câu hỏi / bài giảng (gọi nền, trả về đường dẫn để chèn vào nội dung) */
$u = require_role('teacher', 'admin');
if (!is_post()) json_out(['ok' => false, 'error' => 'Yêu cầu không hợp lệ.'], 400);
verify_csrf();
try {
    if (!empty($_FILES['image']['name'])) {
        [$path] = save_upload($_FILES['image'], 'questions', ['png', 'jpg', 'jpeg', 'gif', 'webp']);
        if (!@getimagesize(ROOT . '/' . $path)) { delete_upload($path); throw new RuntimeException('Tệp không phải ảnh hợp lệ.'); }
    } elseif (preg_match('~^data:image/(png|jpe?g|gif|webp);base64,(.+)$~', (string)($_POST['data'] ?? ''), $m)) {
        $path = save_image_bytes((string)base64_decode($m[2], true));
        if (!$path) throw new RuntimeException('Ảnh dán vào không hợp lệ.');
    } else {
        throw new RuntimeException('Chưa chọn ảnh.');
    }
    json_out(['ok' => true, 'path' => $path, 'md' => '![hình](' . $path . ')']);
} catch (RuntimeException $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()]);
}
