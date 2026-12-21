<?php
/** Phụ huynh: liên kết với con bằng mã */
$u = require_role('parent');
if (is_post()) {
    verify_csrf();
    if (input('action') === 'unlink') {
        q('DELETE FROM parent_links WHERE parent_id = ? AND student_id = ?', [$u['id'], input_int('student_id')]);
        flash('success', 'Đã hủy liên kết.');
    } else {
        $code = strtoupper(preg_replace('/\s+/', '', input('code')));
        $st = $code !== '' ? row("SELECT * FROM users WHERE link_code = ? AND role = 'student'", [$code]) : null;
        if (!$st) {
            flash('error', 'Mã liên kết không đúng. Mã nằm trong trang Hồ sơ của tài khoản học sinh.');
        } elseif (q('INSERT IGNORE INTO parent_links (parent_id, student_id) VALUES (?, ?)', [$u['id'], $st['id']])->rowCount()) {
            notify([$st['id']], 'Phụ huynh đã liên kết với tài khoản của bạn', $u['name'] . ' có thể xem tiến độ học tập của bạn.', url('profile'));
            flash('success', 'Đã liên kết với ' . $st['name'] . '.');
        } else {
            flash('info', 'Bạn đã liên kết với ' . $st['name'] . ' rồi.');
        }
    }
    redirect(url('p_children'));
}
$children = rows('SELECT us.*, g.name grade_name FROM parent_links pl JOIN users us ON us.id = pl.student_id LEFT JOIN grades g ON g.id = us.grade_id WHERE pl.parent_id = ? ORDER BY us.name', [$u['id']]);

app_start('Con của tôi', 'p_children');
page_head('Con của tôi', 'Liên kết với tài khoản học sinh để theo dõi tiến độ.');
?>
<form method="post" class="card card-pad row" style="gap:16px" data-anim>
  <?= csrf_field() ?>
  <span class="banner-ic" style="background:var(--red-50);color:var(--red)"><?= icon('link') ?></span>
  <div class="grow" style="min-width:220px"><b>Liên kết với con</b><div class="muted small">Con đăng nhập, vào trang <b>Hồ sơ</b> để xem mã liên kết 8 ký tự.</div></div>
  <div class="field" style="flex:0 1 240px"><label class="sr" for="code">Mã liên kết</label><input id="code" type="text" name="code" maxlength="12" required placeholder="VD: K7M2Q9XA" style="text-transform:uppercase;letter-spacing:.12em;font-weight:700"></div>
  <button class="btn btn-primary" type="submit"><?= icon('link') ?>Liên kết</button>
</form>
<?php if (!$children): ?>
  <div class="card mt-3"><?= empty_state('heart', 'Chưa liên kết với tài khoản nào', 'Nhập mã liên kết của con vào ô phía trên.') ?></div>
<?php else: ?>
  <div class="grid g-3 mt-3">
    <?php foreach ($children as $c): $n = count(student_classes((int)$c['id'])); ?>
      <div class="card class-card" data-anim>
        <div class="person"><?= avatar($c, 'lg') ?><span><b style="font-size:17px"><?= e($c['name']) ?></b><small><?= e($c['grade_name'] ?? 'Chưa chọn khối') ?> · <?= $n ?> lớp</small></span></div>
        <div class="row small muted" style="gap:16px"><span><?= icon('flame', 'ic-xs') ?> <?= streak((int)$c['id']) ?> ngày liên tiếp</span><span><?= icon('check-circle', 'ic-xs') ?> <?= (int)val('SELECT COUNT(*) FROM lesson_progress WHERE user_id = ? AND completed_at IS NOT NULL', [$c['id']]) ?> bài đã học</span></div>
        <div class="foot row">
          <a class="btn btn-primary grow" href="<?= e(url('p_child', ['id' => $c['id']])) ?>"><?= icon('chart') ?>Xem tiến độ</a>
          <form method="post" data-confirm="Hủy liên kết với <?= e($c['name']) ?>?" data-danger><?= csrf_field() ?><input type="hidden" name="action" value="unlink"><input type="hidden" name="student_id" value="<?= (int)$c['id'] ?>"><button class="btn btn-icon btn-ghost" aria-label="Hủy liên kết"><?= icon('x') ?></button></form>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php app_end();
