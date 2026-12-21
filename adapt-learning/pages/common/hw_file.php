<?php
/** Tải / xem tệp bài tập về nhà (kiểm tra quyền trước khi gửi tệp) */
$u = require_login();
$i = input_int('i');
if ($pid = input_int('post')) {
    $post = row('SELECT * FROM class_posts WHERE id = ?', [$pid]);
    $ok = $post && board_access((int)$post['class_id'], $u) !== null;
    $files = $ok ? hw_files($post['files']) : [];
} elseif ($sid = input_int('sub')) {
    $sub = row('SELECT * FROM assignment_submissions WHERE id = ?', [$sid]);
    $a = $sub ? row('SELECT * FROM assignments WHERE id = ?', [$sub['assignment_id']]) : null;
    $ok = $sub && $a && hw_can_view($sub, $a, $u);
    $files = $ok ? hw_files($sub['files']) : [];
} else {
    $a = row('SELECT * FROM assignments WHERE id = ?', [input_int('a')]);
    $ok = $a && ($u['role'] === 'admin' || hw_teacher_owns($a, $u)
        || ($u['role'] === 'student' && $a['status'] === 'published' && val('SELECT 1 FROM class_students WHERE class_id = ? AND student_id = ?', [$a['class_id'], $u['id']]))
        || ($u['role'] === 'parent' && val('SELECT 1 FROM parent_links pl JOIN class_students cs ON cs.student_id = pl.student_id WHERE pl.parent_id = ? AND cs.class_id = ?', [$u['id'], $a['class_id']])));
    $files = $ok ? hw_files($a['files']) : [];
}
$f = $files[$i] ?? null;
$full = $f ? ROOT . '/storage/' . $f['path'] : '';
if (!$f || str_contains($f['path'], '..') || !is_file($full)) { http_response_code(404); render_error(404, 'Không tìm thấy tệp hoặc bạn không có quyền xem.'); return; }
$ext = strtolower(pathinfo($full, PATHINFO_EXTENSION));
$types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'pdf' => 'application/pdf', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'mp4' => 'video/mp4', 'txt' => 'text/plain; charset=utf-8'];
$inline = isset($types[$ext]) && !input('dl');
while (ob_get_level()) ob_end_clean();
header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
header('Content-Length: ' . filesize($full));
header('X-Content-Type-Options: nosniff');
if ($ext !== 'pdf') header("Content-Security-Policy: default-src 'none'; img-src 'self'; media-src 'self'; style-src 'unsafe-inline'; sandbox");
header('Cache-Control: private, max-age=3600');
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode($f['name']));
readfile($full);
exit;
