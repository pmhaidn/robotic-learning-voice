<?php
/** Giáo viên / quản trị: danh sách khóa học + tạo khóa học */
$u = require_role('teacher', 'admin');
$isAdmin = $u['role'] === 'admin';
$subjects = rows('SELECT * FROM subjects ORDER BY sort_order, name');
$grades = rows('SELECT * FROM grades ORDER BY sort_order');

if (is_post() && input('action') === 'create') {
    verify_csrf();
    $title = input('title');
    if (mb_strlen($title) < 2) {
        flash('error', 'Vui lòng nhập tên khóa học.');
        redirect(url('t_courses'));
    }
    $id = insert('courses', [
        'title' => $title, 'subject_id' => input_int('subject_id') ?: null, 'grade_id' => input_int('grade_id') ?: null,
        'teacher_id' => $u['id'], 'description' => input('description') ?: null, 'status' => 'draft',
    ] + course_default_term());
    insert('chapters', ['course_id' => $id, 'title' => 'Chương 1', 'sort_order' => 1]);
    flash('success', 'Đã tạo khóa học. Hãy thêm bài giảng rồi xuất bản.');
    redirect(url('t_course', ['id' => $id]));
}

$where = ['1=1'];
$params = [];
if (!$isAdmin) { $where[] = 'co.teacher_id = ?'; $params[] = $u['id']; }
if (input_int('subject')) { $where[] = 'co.subject_id = ?'; $params[] = input_int('subject'); }
$fTeacher = $isAdmin ? input('teacher') : '';
if ($fTeacher === 'none') $where[] = "(t.role = 'admin' OR co.teacher_id IS NULL)";
elseif ($fTeacher !== '' && ctype_digit($fTeacher)) { $where[] = 'co.teacher_id = ?'; $params[] = (int)$fTeacher; }
$teacherOpts = $isAdmin ? rows("SELECT id, name FROM users WHERE role = 'teacher' AND status = 'active' ORDER BY name") : [];
$courses = rows("SELECT co.*, s.name subject_name, s.color subject_color, s.icon subject_icon, g.name grade_name, t.name teacher_name,
                        (SELECT COUNT(*) FROM chapters ch WHERE ch.course_id = co.id) n_ch,
                        (SELECT COUNT(*) FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = co.id) n_ls,
                        (SELECT COUNT(*) FROM class_courses cc WHERE cc.course_id = co.id) n_cl,
                        (SELECT COUNT(*) FROM enrollments en WHERE en.course_id = co.id) n_en
                   FROM courses co LEFT JOIN subjects s ON s.id = co.subject_id LEFT JOIN grades g ON g.id = co.grade_id LEFT JOIN users t ON t.id = co.teacher_id
                  WHERE " . implode(' AND ', $where) . ' ORDER BY co.updated_at DESC', $params);

app_start('Khóa học', 't_courses');
page_head($isAdmin ? 'Tất cả khóa học' : 'Khóa học của tôi', 'Soạn khóa học, mở công khai cho học viên tự ghi danh, hoặc giao cho lớp kèm.', '<a class="btn btn-ai" href="' . e(url('t_aicourse')) . '">' . icon('sparkle') . 'Cho AI soạn khóa học</a><button class="btn btn-primary" type="button" data-modal-open="new-course">' . icon('plus') . 'Tự tạo khóa học</button>');
?>
<form class="filters" method="get" data-anim>
  <input type="hidden" name="p" value="t_courses">
  <div class="search-box"><?= icon('search') ?><input type="search" placeholder="Tìm khóa học…" data-filter="course-grid" aria-label="Tìm khóa học"></div>
  <select class="select-sm" name="subject" data-autosubmit aria-label="Lọc theo môn"><option value="">Tất cả môn</option><?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"<?= input_int('subject') === (int)$s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select>
  <?php if ($isAdmin): ?><select class="select-sm" name="teacher" data-autosubmit aria-label="Lọc theo giáo viên"><option value="">Mọi giáo viên</option><option value="none"<?= $fTeacher === 'none' ? ' selected' : '' ?>>Chưa giao giáo viên</option><?php foreach ($teacherOpts as $t): ?><option value="<?= (int)$t['id'] ?>"<?= $fTeacher === (string)$t['id'] ? ' selected' : '' ?>><?= e($t['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
</form>
<?php if (!$courses): ?>
  <div class="card"><?= empty_state('book-open', 'Chưa có khóa học nào', 'Tạo khóa học, thêm chương và bài giảng, rồi giao cho lớp.', '<button class="btn btn-primary" type="button" data-modal-open="new-course">' . icon('plus') . 'Tạo khóa học</button>') ?></div>
<?php else: ?>
  <div class="grid g-3" id="course-grid">
    <?php foreach ($courses as $co): ?>
      <a class="card hover class-card" href="<?= e(url('t_course', ['id' => $co['id']])) ?>" data-anim data-search="<?= e($co['title'] . ' ' . $co['subject_name'] . ' ' . $co['teacher_name']) ?>">
        <div class="row-between"><?= subject_tile($co['subject_icon'], $co['subject_color'], 'lg') ?>
          <span class="row" style="gap:6px"><?php if ($co['listed'] && $co['status'] === 'published'): ?><span class="badge b-blue"><?= icon('globe') ?>Công khai</span><?php endif; ?><span class="badge <?= $co['status'] === 'published' ? 'b-green' : '' ?> b-dot"><?= $co['status'] === 'published' ? 'Đã xuất bản' : 'Bản nháp' ?></span><?= course_window_badge($co) ?></span></div>
        <div><h3><?= e($co['title']) ?></h3><div class="sub"><?= e($co['subject_name'] ?? 'Chưa chọn môn') ?><?= $co['grade_name'] ? ' · ' . e($co['grade_name']) : '' ?><?= $isAdmin ? ' · ' . e($co['teacher_name'] ?? '') : '' ?></div></div>
        <div class="foot"><div class="row small muted" style="gap:14px"><span><?= (int)$co['n_ch'] ?> chương</span><span><?= (int)$co['n_ls'] ?> bài</span><span><?= (int)$co['n_en'] ?> học viên</span><?php if ((int)$co['n_cl']): ?><span><?= (int)$co['n_cl'] ?> lớp</span><?php endif; ?><?php if (sell_on() && (int)$co['price']): ?><span><?= money(course_price($co)) ?></span><?php endif; ?><span class="grow text-right"><?= e(time_ago($co['updated_at'])) ?></span></div></div>
      </a>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<dialog class="modal" id="new-course" aria-labelledby="new-course-title">
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <div class="modal-head"><h2 id="new-course-title">Tạo khóa học</h2><button type="button" class="btn btn-ghost btn-icon btn-sm" data-modal-close aria-label="Đóng"><?= icon('x') ?></button></div>
    <div class="modal-body form">
      <div class="field"><label for="co-title">Tên khóa học</label><input id="co-title" type="text" name="title" required maxlength="160" placeholder="VD: Toán 9 · Học kỳ 1"></div>
      <div class="form-row">
        <div class="field"><label for="co-subject">Môn học</label><select id="co-subject" name="subject_id"><option value="">Chọn môn</option><?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="co-grade">Khối</label><select id="co-grade" name="grade_id"><option value="">Chọn khối</option><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"><?= e($g['name']) ?></option><?php endforeach; ?></select></div>
      </div>
      <div class="field"><label for="co-desc">Giới thiệu khóa học</label><textarea id="co-desc" name="description" style="min-height:90px" placeholder="Mục tiêu, nội dung chính…"></textarea></div>
    </div>
    <div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close>Hủy</button><button class="btn btn-primary" type="submit"><?= icon('plus') ?>Tạo và soạn bài</button></div>
  </form>
</dialog>
<script>if (location.hash === '#new') document.addEventListener('DOMContentLoaded', () => document.getElementById('new-course').showModal());</script>
<?php app_end();
