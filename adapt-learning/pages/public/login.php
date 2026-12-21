<?php
/** Đăng nhập bằng email + mật khẩu, Google, hoặc tài khoản dùng thử */
if (current_user()) redirect(url('dashboard'));

$error = '';
if (is_post()) {
    verify_csrf();
    $email = mb_strtolower(input('email'));
    $pass = (string)($_POST['password'] ?? '');
    if (login_throttled()) {
        $error = 'Bạn đã nhập sai quá nhiều lần. Vui lòng thử lại sau 10 phút.';
    } elseif ($email === '' || $pass === '') {
        $error = 'Vui lòng nhập email và mật khẩu.';
    } else {
        $u = row('SELECT * FROM users WHERE email = ?', [$email]);
        if (!$u || !$u['password_hash'] || !password_verify($pass, $u['password_hash'])) {
            login_failed();
            $error = $u && !$u['password_hash'] ? 'Tài khoản này đăng nhập bằng Google. Hãy bấm "Tiếp tục với Google".' : 'Email hoặc mật khẩu không đúng.';
        } elseif ($u['status'] !== 'active') {
            $error = 'Tài khoản đang bị khóa. Vui lòng liên hệ quản trị viên.';
        } else {
            if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
                q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
            }
            login_user($u);
            flash('success', greeting() . ', ' . first_name($u['name']) . '!');
            redirect(after_login_target());
        }
    }
    keep_old($_POST);
}

$googleOn = setting('google_client_id') !== '' && setting('google_client_secret') !== '';

public_start('Đăng nhập');
?>
<div class="auth">
  <div class="auth-form">
    <a class="logo" href="<?= e(url('home')) ?>"><img src="assets/img/logo.png" alt="<?= e(site_name()) ?>" style="width:auto"></a>
    <div class="auth-box">
      <h1 data-anim>Chào mừng trở lại</h1>
      <p class="sub" data-anim>Đăng nhập để tiếp tục học tập cùng <?= e(site_name()) ?>.</p>

      <?php if ($error): ?><div class="alert alert-error" role="alert" data-anim><?= icon('alert') ?><span><?= e($error) ?></span></div><div class="mt-2"></div><?php endif; ?>

      <div data-anim>
        <?php if ($googleOn): ?>
          <a class="btn btn-google" href="<?= e(url('google')) ?>"><?= icon('google') ?>Tiếp tục với Google</a>
        <?php else: ?>
          <button class="btn btn-google" type="button" onclick="htu.toast('Đăng nhập Google chưa được bật. Quản trị viên vào Cài đặt để nhập Google Client ID.', 'info', 6000)"><?= icon('google') ?>Tiếp tục với Google</button>
        <?php endif; ?>
      </div>
      <div class="divider" data-anim>hoặc đăng nhập bằng email</div>

      <form method="post" class="form" data-anim novalidate>
        <?= csrf_field() ?>
        <div class="field">
          <label for="email">Email</label>
          <div class="input-icon"><?= icon('mail') ?><input id="email" type="email" name="email" value="<?= e(old('email')) ?>" autocomplete="username" required placeholder="ten@email.com"></div>
        </div>
        <div class="field">
          <label for="password" class="row-between">Mật khẩu <a href="<?= e(url('forgot')) ?>" class="small" style="font-weight:600">Quên mật khẩu?</a></label>
          <div class="input-icon"><?= icon('lock') ?><input id="password" type="password" name="password" autocomplete="current-password" required placeholder="Nhập mật khẩu">
            <button type="button" class="toggle-pass" data-toggle-pass aria-label="Hiện mật khẩu"><?= icon('eye') ?></button></div>
        </div>
        <button class="btn btn-primary btn-lg btn-block" type="submit">Đăng nhập<?= icon('arrow-right') ?></button>
      </form>
      <p class="mt-3 muted" data-anim>Chưa có tài khoản? <a href="<?= e(url('register')) ?>"><b>Đăng ký miễn phí</b></a></p>

    </div>
  </div>

  <?php if (is_uni()): echo auth_side_uni(); else: ?>
  <aside class="auth-side">
    <img class="auth-art" src="assets/img/art/hero.webp?v=<?= APP_VERSION ?>" alt="" aria-hidden="true">
    <div class="inner">
      <h2 data-anim>Học đúng trình độ, tiến bộ mỗi ngày</h2>
      <p data-anim>Học Toán vừa sức cùng thầy AI: làm bài test đầu vào, vào đúng lớp, luyện đề từ dễ đến khó. Tiến độ rõ ràng cho học sinh và phụ huynh.</p>
      <div class="auth-cards" aria-hidden="true">
        <div class="hv-card" style="left:0;top:0;width:280px;--r:-2deg">
          <div class="row-between" style="margin-bottom:10px"><b style="font-size:14px">Toán 9 · Hệ phương trình</b><span class="badge b-green">Đã học</span></div>
          <?= progress_bar(72) ?>
          <div class="small muted" style="margin-top:8px">13/18 bài · 72%</div>
        </div>
        <div class="hv-card" style="right:0;top:90px;width:250px;display:flex;gap:12px;align-items:center;--r:2deg;animation-delay:-2s">
          <span class="streak-flame lit" style="background:var(--primary-50);color:var(--primary)"><?= icon('layers') ?></span>
          <div><b style="font-size:14px;display:block">Lớp Khá → Lớp Giỏi</b><small class="muted">Làm tốt 3 bài liên tiếp</small></div>
        </div>
        <div class="hv-card" style="left:40px;bottom:0;width:300px;display:flex;gap:12px;align-items:center;--r:1deg;animation-delay:-4s">
          <span class="notif-ic k-lesson"><?= icon('play') ?></span>
          <div><b style="font-size:14px;display:block">Bài mới: Góc nội tiếp</b><small class="muted">Toán 9 · Chương V. Đường tròn</small></div>
        </div>
      </div>
    </div>
  </aside>
  <?php endif; ?>
</div>
<?php clear_old(); public_end(); ?>
