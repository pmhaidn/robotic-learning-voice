<?php
/**
 * Báo cáo học tập cá nhân để in / lưu PDF.
 *  - report?id=HS[&class=LỚP][&course=KHÓA]: một học sinh
 *  - report?class=LỚP&all=1: mỗi học sinh trong lớp một báo cáo (giáo viên, quản trị)
 */
$u = require_login();
$classId = input_int('class');
$courseId = input_int('course');
$class = $classId ? row('SELECT * FROM classes WHERE id = ?', [$classId]) : null;
if ($classId && !$class) render_error(404, 'Không tìm thấy lớp.');
if ($class && $u['role'] === 'teacher' && (int)$class['teacher_id'] !== (int)$u['id']) render_error(403, 'Bạn không phụ trách lớp này.');
$isStaff = in_array($u['role'], ['teacher', 'admin'], true);

if (input('all') === '1') {
    if (!$isStaff || !$class) render_error(403, 'Chỉ giáo viên, quản trị xuất báo cáo cả lớp.');
    $sids = array_map('intval', array_column(rows('SELECT cs.student_id FROM class_students cs JOIN users us ON us.id = cs.student_id WHERE cs.class_id = ? ORDER BY us.name', [$classId]), 'student_id'));
    if (!$sids) render_error(404, 'Lớp chưa có học sinh.');
    $title = 'Báo cáo học tập · ' . $class['name'];
} else {
    $sid = $u['role'] === 'student' ? (int)$u['id'] : input_int('id');
    if (!$sid || !learner_can_view($u, $sid)) render_error(403, 'Bạn không xem được báo cáo của học sinh này.');
    if ($class && !val('SELECT 1 FROM class_students WHERE class_id = ? AND student_id = ?', [$classId, $sid])) $class = null;
    if (!$class && !$courseId) $class = learner_teacher_class($u['role'] === 'admin' || $u['role'] === 'teacher' ? $u : ['role' => 'admin', 'id' => 0], $sid);
    $sids = [$sid];
    $title = 'Báo cáo học tập · ' . (string)val('SELECT name FROM users WHERE id = ?', [$sid]);
}
@set_time_limit(120);
$body = '';
foreach ($sids as $s) {
    // Báo cáo một em: cho AI viết phân tích (nếu có nguồn AI); xuất cả lớp: dùng bản AI đã lưu, chưa có thì hệ thống tự viết để không chậm
    try { $dd = sr_data($s, $class, $courseId); $dd['allow_ai'] = count($sids) === 1; $body .= sr_html($dd); }
    catch (Throwable $e) { log_error($e); $body .= '<article class="sr"><p>Không tạo được báo cáo cho học sinh #' . $s . '.</p></article>'; }
}
$back = $class && $isStaff ? url('t_class', ['id' => $class['id']]) : (count($sids) === 1 ? url('learner', $u['role'] === 'student' ? [] : ['id' => $sids[0]]) : url('dashboard'));
header('Content-Type: text/html; charset=utf-8');
?><!doctype html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= e($title) ?></title>
<link rel="icon" href="assets/img/favicon.png"><style><?= sr_css() ?></style></head><body>
<div class="sr-bar-top"><a href="<?= e($back) ?>">← Quay lại</a><span><?= e($title) ?><?= count($sids) > 1 ? ' · ' . count($sids) . ' học sinh' : '' ?></span><button type="button" onclick="window.print()">In / Lưu PDF</button></div>
<?= $body ?>
<script>document.addEventListener('keydown',e=>{if((e.ctrlKey||e.metaKey)&&e.key==='p'){}});</script>
</body></html>
