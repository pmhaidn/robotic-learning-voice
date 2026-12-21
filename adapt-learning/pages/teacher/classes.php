<?php
/** Giáo viên: danh sách lớp + tạo lớp. Quản trị dùng chung trang này để xem mọi lớp. */
$u = require_role('teacher', 'admin');
$isAdmin = $u['role'] === 'admin';
$subjects = rows('SELECT * FROM subjects ORDER BY sort_order, name');
$grades = rows('SELECT * FROM grades ORDER BY sort_order');
$teachers = $isAdmin ? rows("SELECT id, name FROM users WHERE role = 'teacher' AND status = 'active' ORDER BY name") : [];

if (is_post() && input('action') === 'create') {
    verify_csrf();
    $name = input('name');
    if (mb_strlen($name) < 2) {
        flash('error', 'Vui lòng nhập tên lớp.');
        redirect(url($isAdmin ? 'a_classes' : 't_classes'));
    }
    $teacherId = $isAdmin ? (input_int('teacher_id') ?: null) : (int)$u['id'];
    $id = insert('classes', [
        'name' => $name, 'subject_id' => input_int('subject_id') ?: null, 'grade_id' => input_int('grade_id') ?: null,
        'teacher_id' => $teacherId, 'join_code' => unique_code('classes', 'join_code', 6),
        'description' => mb_substr(input('description'), 0, 500) ?: null, 'is_hsg' => isset($_POST['is_hsg']) ? 1 : 0,
    ]);
    if ($isAdmin && $teacherId) notify([$teacherId], 'Bạn được phân công lớp ' . $name, 'Quản trị viên vừa tạo lớp và giao cho bạn.', url('t_class', ['id' => $id]), 'class');
    flash('success', 'Đã tạo lớp ' . $name . '. Gửi mã lớp cho học sinh để các em tham gia.');
    redirect(url('t_class', ['id' => $id]));
}

$status = input('status') === 'archived' ? 'archived' : 'active';
$where = ['cl.status = ?'];
$params = [$status];
if (!$isAdmin) { $where[] = 'cl.teacher_id = ?'; $params[] = $u['id']; }
if ($isAdmin && input_int('teacher')) { $where[] = 'cl.teacher_id = ?'; $params[] = input_int('teacher'); }
if (input_int('subject')) { $where[] = 'cl.subject_id = ?'; $params[] = input_int('subject'); }
$classes = rows("SELECT cl.*, s.name subject_name, s.color subject_color, s.icon subject_icon, g.name grade_name, t.name teacher_name
                   FROM classes cl LEFT JOIN subjects s ON s.id = cl.subject_id LEFT JOIN grades g ON g.id = cl.grade_id LEFT JOIN users t ON t.id = cl.teacher_id
                  WHERE " . implode(' AND ', $where) . ' ORDER BY cl.created_at DESC, cl.id DESC', $params);

// Gom các lớp cấp độ theo môn để hiện thành bảng 4 cột Giỏi – Khá – TB – Yếu
$levelGroups = [];
if ($status === 'active') {
    foreach ($classes as $c) if ($c['level_tag'] && $c['subject_id']) $levelGroups[(int)$c['subject_id']][$c['level_tag']] ??= $c;
    $levelIds = [];
    foreach ($levelGroups as $g) foreach ($g as $c) $levelIds[] = (int)$c['id'];
    $classes = array_values(array_filter($classes, fn($c) => !in_array((int)$c['id'], $levelIds, true)));
    // Lớp gốc của học phần đã chia cấp độ: gom vào thẻ học phần
    $baseBySubject = [];
    foreach ($classes as $c) if ($c['subject_id'] && isset($levelGroups[(int)$c['subject_id']]) && !$c['level_tag']) $baseBySubject[(int)$c['subject_id']][] = $c;
    $classes = array_values(array_filter($classes, fn($c) => !($c['subject_id'] && isset($baseBySubject[(int)$c['subject_id']]) && in_array($c, $baseBySubject[(int)$c['subject_id']], true))));
}
$page = $isAdmin ? 'a_classes' : 't_classes';
app_start('Lớp học', $page);
page_head($isAdmin ? 'Tất cả lớp học' : 'Lớp học của tôi', (count($classes) + array_sum(array_map('count', $levelGroups))) . ' lớp ' . ($status === 'active' ? 'đang hoạt động' : 'đã lưu trữ'),
    '<button class="btn btn-primary" type="button" data-modal-open="new-class">' . icon('plus') . 'Tạo lớp học</button>');
?>
<form class="filters" method="get" data-anim>
  <input type="hidden" name="p" value="<?= e($page) ?>">
  <div class="search-box"><?= icon('search') ?><input type="search" placeholder="Tìm lớp…" data-filter="class-grid" aria-label="Tìm lớp"></div>
  <select class="select-sm" name="subject" data-autosubmit aria-label="Lọc theo môn"><option value="">Tất cả môn</option><?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"<?= input_int('subject') === (int)$s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select>
  <?php if ($isAdmin): ?><select class="select-sm" name="teacher" data-autosubmit aria-label="Lọc theo giáo viên"><option value="">Tất cả giáo viên</option><?php foreach ($teachers as $t): ?><option value="<?= (int)$t['id'] ?>"<?= input_int('teacher') === (int)$t['id'] ? ' selected' : '' ?>><?= e($t['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
  <select class="select-sm" name="status" data-autosubmit aria-label="Trạng thái"><option value="active">Đang hoạt động</option><option value="archived"<?= $status === 'archived' ? ' selected' : '' ?>>Đã lưu trữ</option></select>
</form>

<?php if ($levelGroups): ?>
  <h2 class="section-title">Học phần chia lớp theo cấp độ</h2>
  <div class="grid g-3 mb-3">
  <?php foreach ($levelGroups as $subjId => $g):
    $any = reset($g);
    $base = trim(preg_split('/\s+[–-]\s+/u', $any['name'])[0]);
    $cnt = [];
    foreach (['gioi', 'kha', 'tb', 'yeu'] as $lv) $cnt[$lv] = isset($g[$lv]) ? (int)val('SELECT COUNT(*) FROM class_students WHERE class_id = ?', [$g[$lv]['id']]) : 0;
    $total = array_sum($cnt);
    $origin = $baseBySubject[$subjId] ?? [];
    $waiting = $origin ? (int)val("SELECT COUNT(DISTINCT cs.student_id) FROM class_students cs WHERE cs.class_id IN (" . in_list(array_column($origin, 'id')) . ")
                                    AND NOT EXISTS (SELECT 1 FROM class_students c2 JOIN classes l2 ON l2.id = c2.class_id AND l2.subject_id = ? AND l2.level_tag IS NOT NULL WHERE c2.student_id = cs.student_id)", array_merge(array_map('intval', array_column($origin, 'id')), [$subjId])) : 0;
    $todo = (int)val("SELECT COUNT(*) FROM assignment_submissions x JOIN assignments a ON a.id = x.assignment_id WHERE x.status = 'submitted' AND a.class_id IN (" . in_list(array_values(array_map(fn($c) => (int)$c['id'], $g))) . ')', array_values(array_map(fn($c) => (int)$c['id'], $g)));
  ?>
    <a class="card hover class-card subj-card" href="<?= e(url('t_levels', ['subject' => $subjId])) ?>" data-anim data-search="<?= e($base . ' ' . $any['subject_name']) ?>">
      <div class="row-between"><?= subject_tile($any['subject_icon'], $any['subject_color'], 'lg') ?><span class="badge b-blue"><?= icon('layers', 'ic-xs') ?>4 lớp cấp độ</span></div>
      <div><h3><?= e($base) ?></h3><div class="sub"><?= e($any['subject_name'] ?? '') ?><?= $origin ? ' · lớp gốc: ' . e(implode(', ', array_map(fn($o) => trim(preg_split('/\s+[–-]\s+/u', $o['name'])[1] ?? $o['name']), $origin))) : '' ?></div></div>
      <div class="lvdist"><?php foreach ($cnt as $lv => $n): if (!$n) continue; ?><span class="lv-<?= $lv ?>" style="flex:<?= $n ?>" title="Lớp <?= e(lv_label($lv)) ?>: <?= $n ?> sinh viên"><?= $n ?></span><?php endforeach; ?><?php if (!$total): ?><span style="flex:1;background:var(--line-2);color:var(--muted)">Chưa có sinh viên</span><?php endif; ?></div>
      <div class="subj-legend small"><?php foreach ($cnt as $lv => $n): ?><span><i class="dot lv-<?= $lv ?>"></i><?= e(lv_label($lv)) ?> <b><?= $n ?></b></span><?php endforeach; ?></div>
      <div class="foot"><div class="pct-row"><span><?= icon('user', 'ic-xs') ?> <?= $total ?> đã xếp lớp<?= $waiting ? ' · <b class="t-red">' . $waiting . ' chưa xếp</b>' : '' ?></span><?= $todo ? '<span class="badge b-amber">' . $todo . ' bài chờ chấm</span>' : '<span class="small muted">Xem chi tiết ›</span>' ?></div></div>
    </a>
  <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php if ($levelGroups && $classes): ?><h2 class="section-title">Lớp khác</h2><?php endif; ?>
<?php if (!$classes && !$levelGroups): ?>
  <div class="card"><?= empty_state('users', $status === 'active' ? 'Chưa có lớp nào' : 'Không có lớp lưu trữ', 'Tạo lớp học, hệ thống sẽ cấp mã để học sinh tham gia.', '<button class="btn btn-primary" type="button" data-modal-open="new-class">' . icon('plus') . 'Tạo lớp học</button>') ?></div>
<?php elseif ($classes): ?>
  <div class="grid g-3" id="class-grid">
    <?php foreach ($classes as $c): $st = class_stats((int)$c['id']); ?>
      <a class="card hover class-card" href="<?= e(url('t_class', ['id' => $c['id']])) ?>" data-anim data-search="<?= e($c['name'] . ' ' . $c['subject_name'] . ' ' . $c['teacher_name'] . ' ' . $c['join_code']) ?>">
        <div class="row-between"><?= subject_tile($c['subject_icon'], $c['subject_color'], 'lg') ?><div class="row" style="gap:6px"><?php if ($c['is_hsg']): ?><span class="badge b-red"><?= icon('trophy') ?>HSG</span><?php endif; ?><?= $c['level_tag'] ? level_badge($c['level_tag']) : '' ?><code class="badge b-blue"><?= e($c['join_code']) ?></code></div></div>
        <div><h3><?= e($c['name']) ?></h3><div class="sub"><?= e($c['subject_name'] ?? 'Chưa chọn môn') ?><?= $c['grade_name'] ? ' · ' . e($c['grade_name']) : '' ?><?= $isAdmin ? ' · ' . e($c['teacher_name'] ?? 'Chưa phân công') : '' ?></div></div>
        <div class="foot">
          <div class="pct-row"><span><?= icon('user', 'ic-xs') ?> <?= $st['students'] ?> học sinh · <?= $st['lessons'] ?> bài</span><b><?= $st['avg'] ?>%</b></div>
          <?= progress_bar($st['avg']) ?>
        </div>
      </a>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<dialog class="modal" id="new-class" aria-labelledby="new-class-title">
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <div class="modal-head"><h2 id="new-class-title">Tạo lớp học</h2><button type="button" class="btn btn-ghost btn-icon btn-sm" data-modal-close aria-label="Đóng"><?= icon('x') ?></button></div>
    <div class="modal-body form">
      <div class="field"><label for="c-name">Tên lớp</label><input id="c-name" type="text" name="name" required maxlength="120" placeholder="VD: Toán 9A"></div>
      <div class="form-row">
        <div class="field"><label for="c-subject">Môn học</label><select id="c-subject" name="subject_id"><option value="">Chọn môn</option><?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="c-grade">Khối</label><select id="c-grade" name="grade_id"><option value="">Chọn khối</option><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"><?= e($g['name']) ?></option><?php endforeach; ?></select></div>
      </div>
      <?php if ($isAdmin): ?>
        <div class="field"><label for="c-teacher">Giáo viên phụ trách</label><select id="c-teacher" name="teacher_id"><option value="">Chưa phân công</option><?php foreach ($teachers as $t): ?><option value="<?= (int)$t['id'] ?>"><?= e($t['name']) ?></option><?php endforeach; ?></select></div>
      <?php endif; ?>
      <div class="field"><label for="c-desc">Mô tả (không bắt buộc)</label><textarea id="c-desc" name="description" maxlength="500" style="min-height:80px" placeholder="Lịch học, mục tiêu của lớp…"></textarea></div>
      <label class="switch"><input type="checkbox" name="is_hsg" value="1"><span class="track"></span><span>Lớp bồi dưỡng học sinh giỏi</span></label>
    </div>
    <div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close>Hủy</button><button class="btn btn-primary" type="submit"><?= icon('plus') ?>Tạo lớp</button></div>
  </form>
</dialog>
<script>if (location.hash === '#new') document.addEventListener('DOMContentLoaded', () => document.getElementById('new-class').showModal());</script>
<?php app_end();
