<?php
/** Học sinh: lớp của tôi + tham gia lớp bằng mã */
$u = require_role('student');
if (is_post()) {
    verify_csrf();
    $code = strtoupper(preg_replace('/\s+/', '', input('code')));
    $class = $code !== '' ? row("SELECT * FROM classes WHERE join_code = ? AND status = 'active'", [$code]) : null;
    if (!$class) {
        flash('error', 'Không tìm thấy lớp với mã "' . $code . '". Hãy kiểm tra lại với giáo viên.');
    } elseif (val('SELECT 1 FROM class_students WHERE class_id = ? AND student_id = ?', [$class['id'], $u['id']])) {
        flash('info', 'Bạn đã ở trong lớp ' . $class['name'] . ' rồi.');
        redirect(url('class', ['id' => $class['id']]));
    } else {
        insert('class_students', ['class_id' => $class['id'], 'student_id' => $u['id']]);
        notify([$class['teacher_id']], $u['name'] . ' đã vào lớp ' . $class['name'], 'Tham gia bằng mã lớp.', url('t_class', ['id' => $class['id']]), 'class');
        flash('success', 'Chào mừng bạn đến với lớp ' . $class['name'] . '!');
        redirect(url('class', ['id' => $class['id']]));
    }
    redirect(url('classes'));
}
$classes = student_classes((int)$u['id']);

app_start('Lớp của tôi', 'classes');
page_head('Lớp của tôi', count($classes) ? 'Bạn đang tham gia ' . count($classes) . ' lớp.' : 'Nhập mã lớp để bắt đầu.');
?>
<form method="post" class="card card-pad row" style="gap:16px" data-anim>
  <?= csrf_field() ?>
  <span class="banner-ic" style="background:var(--primary-50)"><?= icon('key') ?></span>
  <div class="grow" style="min-width:200px"><b>Tham gia lớp mới</b><div class="muted small">Nhập mã lớp 6 ký tự giáo viên gửi cho bạn.</div></div>
  <div class="field" style="flex:0 1 240px"><label class="sr" for="code">Mã lớp</label><input id="code" type="text" name="code" maxlength="10" required placeholder="VD: TOAN9A" style="text-transform:uppercase;letter-spacing:.14em;font-weight:700"></div>
  <button class="btn btn-primary" type="submit"><?= icon('arrow-right') ?>Vào lớp</button>
</form>

<?php if (!$classes): ?>
  <div class="card mt-3"><?= empty_state('users', 'Bạn chưa tham gia lớp nào', 'Khi có mã lớp, hãy nhập vào ô phía trên.') ?></div>
<?php else: ?>
  <div class="grid g-3 mt-3">
    <?php foreach ($classes as $c): $p = class_progress((int)$c['id'], (int)$u['id']); ?>
      <a class="card hover class-card" href="<?= e(url('class', ['id' => $c['id']])) ?>" data-anim>
        <div class="row-between"><?= subject_tile($c['subject_icon'], $c['subject_color'], 'lg') ?><?php if ($c['is_hsg']): ?><span class="badge b-red"><?= icon('trophy') ?>HSG</span><?php endif; ?></div>
        <div><h3><?= e($c['name']) ?></h3><div class="sub"><?= e($c['teacher_name'] ?? 'Chưa có giáo viên') ?><?= $c['grade_name'] ? ' · ' . e($c['grade_name']) : '' ?></div></div>
        <div class="foot"><div class="pct-row"><span><?= $p['done'] ?>/<?= $p['total'] ?> bài</span><b><?= $p['pct'] ?>%</b></div><?= progress_bar($p['pct'], $p['pct'] >= 100 ? 'done' : '') ?></div>
      </a>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php app_end();
