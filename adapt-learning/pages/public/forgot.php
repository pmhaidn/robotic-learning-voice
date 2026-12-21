<?php
/** Quên mật khẩu: gửi liên kết đặt lại qua email */
if (current_user()) redirect(url('dashboard'));
$sent = false; $error = '';
if (is_post()) {
    verify_csrf();
    $email = mb_strtolower(trim(input('email')));
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $error = 'Email không hợp lệ.';
    elseif ((int)val('SELECT COUNT(*) FROM password_resets WHERE ip = ? AND created_at > NOW() - INTERVAL 1 HOUR', [$ip]) >= 8) $error = 'Bạn yêu cầu quá nhiều lần. Vui lòng thử lại sau 1 giờ.';
    else {
        $u = row("SELECT id, name, email, status FROM users WHERE email = ? AND status = 'active'", [$email]);
        if ($u && (int)val('SELECT COUNT(*) FROM password_resets WHERE user_id = ? AND created_at > NOW() - INTERVAL 10 MINUTE', [$u['id']]) < 3) {
            $token = bin2hex(random_bytes(24));
            insert('password_resets', ['user_id' => $u['id'], 'token_hash' => hash('sha256', $token), 'expires_at' => date('Y-m-d H:i:s', time() + 3600), 'ip' => $ip]);
            $link = abs_url(url('reset', ['token' => $token]));
            queue_mail($u['email'], $u['name'], 'Đặt lại mật khẩu ' . site_name(), mail_layout('Đặt lại mật khẩu',
                '<p>Chào ' . e($u['name']) . ',</p><p>Chúng tôi nhận được yêu cầu đặt lại mật khẩu cho tài khoản <b>' . e($u['email']) . '</b>. Bấm nút bên dưới để tạo mật khẩu mới. Liên kết có hiệu lực trong <b>60 phút</b>.</p><p style="color:#586174;font-size:13.5px">Nếu bạn không yêu cầu, hãy bỏ qua email này — mật khẩu của bạn vẫn giữ nguyên.</p>',
                'Đặt lại mật khẩu', $link), true);
        }
        $sent = true; // luôn báo giống nhau để không lộ email nào có tài khoản
    }
}
public_start('Quên mật khẩu');
?>
<div class="auth">
  <div class="auth-form">
    <a class="logo" href="<?= e(url('home')) ?>"><img src="assets/img/logo.png" alt="<?= e(site_name()) ?>" style="width:auto"></a>
    <div class="auth-box">
      <h1 data-anim>Quên mật khẩu?</h1>
      <?php if ($sent): ?>
        <div class="alert alert-ok" data-anim><?= icon('mail') ?><span>Nếu email này có tài khoản, chúng tôi đã gửi liên kết đặt lại mật khẩu. Hãy kiểm tra hộp thư (cả mục <b>Thư rác / Spam</b>).</span></div>
        <?php if (!mail_ready()): ?><div class="alert alert-info mt-2" data-anim><?= icon('info') ?><span>Hệ thống chưa cấu hình gửi email. Hãy liên hệ giáo viên chủ nhiệm hoặc quản trị viên để được cấp lại mật khẩu.</span></div><?php endif; ?>
        <p class="mt-3"><a href="<?= e(url('login')) ?>"><?= icon('arrow-left') ?> Về trang đăng nhập</a></p>
      <?php else: ?>
        <p class="sub" data-anim>Nhập email đăng nhập, chúng tôi sẽ gửi liên kết để bạn tạo mật khẩu mới.</p>
        <?php if ($error): ?><div class="alert alert-error" data-anim><?= icon('alert') ?><span><?= e($error) ?></span></div><div class="mt-2"></div><?php endif; ?>
        <form method="post" class="form" data-anim novalidate>
          <?= csrf_field() ?>
          <div class="field"><label for="email">Email</label><div class="input-icon"><?= icon('mail') ?><input id="email" type="email" name="email" required autocomplete="username" placeholder="ten@email.com"></div></div>
          <button class="btn btn-primary btn-lg btn-block" type="submit"><?= icon('send') ?>Gửi liên kết đặt lại</button>
        </form>
        <p class="mt-3 muted" data-anim>Nhớ ra rồi? <a href="<?= e(url('login')) ?>"><b>Đăng nhập</b></a></p>
        <p class="small muted" data-anim>Tài khoản đăng nhập bằng Google không cần mật khẩu, hãy bấm "Tiếp tục với Google".</p>
      <?php endif; ?>
    </div>
  </div>
  <?php if (is_uni()): echo auth_side_uni(); else: ?>
  <aside class="auth-side"><img class="auth-art" src="assets/img/art/robot.webp?v=<?= APP_VERSION ?>" alt="" aria-hidden="true"><div class="inner"><h2 data-anim>An toàn cho tài khoản của bạn</h2><p data-anim>Liên kết đặt lại chỉ dùng được một lần và hết hạn sau 60 phút.</p></div></aside>
  <?php endif; ?>
</div>
<?php public_end();
