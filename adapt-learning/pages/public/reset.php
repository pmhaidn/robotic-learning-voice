<?php
/** Đặt mật khẩu mới từ liên kết trong email */
$token = (string)($_GET['token'] ?? $_POST['token'] ?? '');
$pr = preg_match('/^[a-f0-9]{48}$/', $token) ? row('SELECT pr.*, u.email, u.name FROM password_resets pr JOIN users u ON u.id = pr.user_id WHERE pr.token_hash = ?', [hash('sha256', $token)]) : null;
$valid = $pr && !$pr['used_at'] && strtotime($pr['expires_at']) > time();
$error = '';
if ($valid && is_post()) {
    verify_csrf();
    $p1 = (string)($_POST['password'] ?? ''); $p2 = (string)($_POST['password2'] ?? '');
    if (mb_strlen($p1) < 8) $error = 'Mật khẩu cần ít nhất 8 ký tự.';
    elseif ($p1 !== $p2) $error = 'Hai mật khẩu không khớp.';
    else {
        q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($p1, PASSWORD_DEFAULT), $pr['user_id']]);
        q('UPDATE password_resets SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL', [$pr['user_id']]);
        notify([(int)$pr['user_id']], 'Mật khẩu của bạn vừa được đổi', 'Nếu không phải bạn, hãy báo ngay cho quản trị viên.', url('profile'), 'info');
        flash('success', 'Đã đặt mật khẩu mới. Hãy đăng nhập.');
        redirect(url('login'));
    }
}
public_start('Đặt lại mật khẩu');
?>
<div class="auth">
  <div class="auth-form">
    <a class="logo" href="<?= e(url('home')) ?>"><img src="assets/img/logo.png" alt="<?= e(site_name()) ?>" style="width:auto"></a>
    <div class="auth-box">
      <h1 data-anim>Đặt mật khẩu mới</h1>
      <?php if (!$valid): ?>
        <div class="alert alert-error" data-anim><?= icon('alert') ?><span>Liên kết không hợp lệ hoặc đã hết hạn. Hãy yêu cầu lại.</span></div>
        <p class="mt-3"><a class="btn btn-primary" href="<?= e(url('forgot')) ?>">Gửi lại liên kết</a></p>
      <?php else: ?>
        <p class="sub" data-anim>Tài khoản: <b><?= e($pr['email']) ?></b></p>
        <?php if ($error): ?><div class="alert alert-error" data-anim><?= icon('alert') ?><span><?= e($error) ?></span></div><div class="mt-2"></div><?php endif; ?>
        <form method="post" class="form" data-anim novalidate>
          <?= csrf_field() ?><input type="hidden" name="token" value="<?= e($token) ?>">
          <div class="field"><label for="password">Mật khẩu mới</label><div class="input-icon"><?= icon('lock') ?><input id="password" type="password" name="password" required minlength="8" autocomplete="new-password"><button type="button" class="toggle-pass" data-toggle-pass aria-label="Hiện mật khẩu"><?= icon('eye') ?></button></div><span class="hint">Ít nhất 8 ký tự.</span></div>
          <div class="field"><label for="password2">Nhập lại mật khẩu</label><div class="input-icon"><?= icon('lock') ?><input id="password2" type="password" name="password2" required minlength="8" autocomplete="new-password"></div></div>
          <button class="btn btn-primary btn-lg btn-block" type="submit"><?= icon('check') ?>Lưu mật khẩu mới</button>
        </form>
      <?php endif; ?>
    </div>
  </div>
  <?php if (is_uni()): echo auth_side_uni(); else: ?>
  <aside class="auth-side"><img class="auth-art" src="assets/img/art/robot.webp?v=<?= APP_VERSION ?>" alt="" aria-hidden="true"><div class="inner"><h2 data-anim>Gần xong rồi!</h2><p data-anim>Đặt mật khẩu mới rồi đăng nhập để tiếp tục học.</p></div></aside>
  <?php endif; ?>
</div>
<?php public_end();
