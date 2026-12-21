<?php
/** Hồ sơ cá nhân: thông tin, mật khẩu, mã liên kết phụ huynh */
$u = require_login();
$errors = [];
if (is_post()) {
    verify_csrf();
    $action = input('action');
    if ($action === 'info') {
        $name = input('name');
        $phone = preg_replace('/[^0-9+ ]/', '', input('phone'));
        $color = input('avatar_color');
        if (mb_strlen($name) < 2) {
            $errors['name'] = 'Vui lòng nhập họ tên.';
        } else {
            $data = ['name' => $name, 'phone' => $phone ?: null, 'email_notify' => isset($_POST['email_notify']) ? 1 : 0];
            if (in_array($color, avatar_palette(), true)) $data['avatar_color'] = $color;
            if ($u['role'] === 'student') $data['grade_id'] = input_int('grade_id') ?: null;
            update('users', $data, 'id = ?', [$u['id']]);
            flash('success', 'Đã lưu thông tin cá nhân.');
            redirect(url('profile'));
        }
    } elseif ($action === 'avatar') {
        try {
            $path = save_avatar_upload($_FILES['photo'] ?? [], (int)$u['id']);
            delete_upload($u['avatar_url'] ?? null);
            q('UPDATE users SET avatar_url = ? WHERE id = ?', [$path, $u['id']]);
            flash('success', 'Đã cập nhật ảnh đại diện.');
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
        }
        redirect(url('profile'));
    } elseif ($action === 'avatar_remove') {
        delete_upload($u['avatar_url'] ?? null);
        q('UPDATE users SET avatar_url = NULL WHERE id = ?', [$u['id']]);
        flash('success', 'Đã xóa ảnh đại diện.');
        redirect(url('profile'));
    } elseif ($action === 'password') {
        $cur = (string)($_POST['current'] ?? '');
        $new = (string)($_POST['new'] ?? '');
        if ($u['password_hash'] && !password_verify($cur, $u['password_hash'])) $errors['current'] = 'Mật khẩu hiện tại không đúng.';
        if (mb_strlen($new) < 6) $errors['new'] = 'Mật khẩu mới cần ít nhất 6 ký tự.';
        if (!$errors) {
            q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $u['id']]);
            session_regenerate_id(true);
            flash('success', 'Đã đổi mật khẩu.');
            redirect(url('profile'));
        }
    } elseif ($action === 'new_code' && $u['role'] === 'student') {
        q('UPDATE users SET link_code = ? WHERE id = ?', [unique_code('users', 'link_code', 8), $u['id']]);
        flash('success', 'Đã tạo mã liên kết mới. Mã cũ không còn dùng được.');
        redirect(url('profile'));
    } elseif ($action === 'unlink' && $u['role'] === 'student') {
        q('DELETE FROM parent_links WHERE student_id = ? AND parent_id = ?', [$u['id'], input_int('parent_id')]);
        flash('success', 'Đã hủy liên kết phụ huynh.');
        redirect(url('profile'));
    }
}
$grades = rows('SELECT * FROM grades ORDER BY sort_order');
$parents = $u['role'] === 'student' ? rows('SELECT us.* FROM parent_links pl JOIN users us ON us.id = pl.parent_id WHERE pl.student_id = ?', [$u['id']]) : [];

app_start('Hồ sơ', 'profile');
page_head('Hồ sơ của tôi', 'Quản lý thông tin tài khoản và bảo mật.');
?>
<form id="avatar-form" method="post" enctype="multipart/form-data" hidden><?= csrf_field() ?><input type="hidden" name="action" value="avatar"></form>
<form id="avatar-del" method="post" hidden data-confirm="Xóa ảnh đại diện?"><?= csrf_field() ?><input type="hidden" name="action" value="avatar_remove"></form>
<div class="grid g-main">
  <div class="stack">
    <section class="card" data-anim>
      <div class="card-head"><h2>Thông tin cá nhân</h2></div>
      <form method="post" class="card-body form">
        <?= csrf_field() ?><input type="hidden" name="action" value="info">
        <div class="row" style="gap:18px">
          <label class="avatar-edit" title="Đổi ảnh đại diện"><?= avatar($u, 'xl') ?><span class="ae-ic"><?= icon('camera') ?></span><input type="file" name="photo" accept="image/*" form="avatar-form" class="sr" onchange="this.form.submit()"></label>
          <div><b style="font-size:19px"><?= e($u['name']) ?></b><div class="muted"><?= e($u['email']) ?> · <?= e(role_label($u['role'])) ?></div>
            <div class="row mt-1" style="gap:8px">
              <label class="btn btn-sm btn-outline" style="cursor:pointer"><?= icon('camera') ?><?= !empty($u['avatar_url']) ? 'Đổi ảnh' : 'Tải ảnh đại diện' ?><input type="file" name="photo" accept="image/*" form="avatar-form" class="sr" onchange="this.form.submit()"></label>
              <?php if (!empty($u['avatar_url'])): ?><button class="btn btn-sm btn-ghost" type="submit" form="avatar-del"><?= icon('trash') ?>Xóa ảnh</button><?php endif; ?>
            </div>
            <small class="muted">Ảnh JPG, PNG hoặc WEBP · tự cắt vuông</small>
          </div>
        </div>
        <div class="form-row">
          <div class="field<?= isset($errors['name']) ? ' has-error' : '' ?>"><label for="name">Họ và tên</label><input id="name" type="text" name="name" value="<?= e($u['name']) ?>" required>
            <?php if (isset($errors['name'])): ?><span class="error-text"><?= e($errors['name']) ?></span><?php endif; ?></div>
          <div class="field"><label for="phone">Số điện thoại</label><input id="phone" type="tel" name="phone" value="<?= e($u['phone']) ?>" placeholder="09xx xxx xxx"></div>
        </div>
        <?php if ($u['role'] === 'student'): ?>
          <div class="field"><label for="grade_id">Khối lớp</label><select id="grade_id" name="grade_id"><option value="">Chưa chọn</option>
            <?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"<?= $u['grade_id'] == $g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?> · <?= e(level_label($g['level'])) ?></option><?php endforeach; ?></select></div>
        <?php endif; ?>
        <div class="field"><span class="label">Màu ảnh đại diện</span>
          <div class="row">
            <?php foreach (avatar_palette() as $c): ?>
              <label class="switch" title="<?= e($c) ?>" style="gap:0"><input type="radio" name="avatar_color" value="<?= e($c) ?>"<?= $u['avatar_color'] === $c ? ' checked' : '' ?>><span class="avatar" style="--av:<?= e($c) ?>;cursor:pointer;outline-offset:2px"><?= e(initials($u['name'])) ?></span></label>
            <?php endforeach; ?>
          </div>
        </div>
        <label class="switch"><input type="checkbox" name="email_notify" value="1"<?= !isset($u['email_notify']) || $u['email_notify'] ? ' checked' : '' ?>><span class="track"></span><span><b>Nhận email thông báo</b><br><span class="small muted"><?= $u['role'] === 'parent' ? 'Kết quả bài kiểm tra và báo cáo tuần của con.' : ($u['role'] === 'student' ? 'Nhắc học, nhắc giữ chuỗi ngày học, bài mới.' : 'Thông báo quan trọng của hệ thống.') ?></span></span></label>
        <div><button class="btn btn-primary" type="submit"><?= icon('check') ?>Lưu thay đổi</button></div>
      </form>
    </section>

    <section class="card" data-anim>
      <div class="card-head"><h2><?= $u['password_hash'] ? 'Đổi mật khẩu' : 'Tạo mật khẩu' ?></h2></div>
      <form method="post" class="card-body form">
        <?= csrf_field() ?><input type="hidden" name="action" value="password">
        <?php if (!$u['password_hash']): ?><div class="alert alert-info"><?= icon('info') ?><span>Bạn đang đăng nhập bằng Google. Có thể tạo mật khẩu để đăng nhập bằng email.</span></div><?php endif; ?>
        <div class="form-row">
          <?php if ($u['password_hash']): ?>
            <div class="field<?= isset($errors['current']) ? ' has-error' : '' ?>"><label for="current">Mật khẩu hiện tại</label><div class="input-icon"><?= icon('lock') ?><input id="current" type="password" name="current" autocomplete="current-password"><button type="button" class="toggle-pass" data-toggle-pass aria-label="Hiện mật khẩu"><?= icon('eye') ?></button></div>
              <?php if (isset($errors['current'])): ?><span class="error-text"><?= e($errors['current']) ?></span><?php endif; ?></div>
          <?php endif; ?>
          <div class="field<?= isset($errors['new']) ? ' has-error' : '' ?>"><label for="new">Mật khẩu mới</label><div class="input-icon"><?= icon('key') ?><input id="new" type="password" name="new" autocomplete="new-password" placeholder="Ít nhất 6 ký tự"><button type="button" class="toggle-pass" data-toggle-pass aria-label="Hiện mật khẩu"><?= icon('eye') ?></button></div>
            <?php if (isset($errors['new'])): ?><span class="error-text"><?= e($errors['new']) ?></span><?php endif; ?></div>
        </div>
        <div><button class="btn btn-primary" type="submit"><?= icon('shield') ?>Cập nhật mật khẩu</button></div>
      </form>
    </section>
  </div>

  <aside class="stack">
    <?php if ($u['role'] === 'student'): ?>
      <div class="card card-pad" data-anim>
        <h2 class="card-title">Mã liên kết phụ huynh</h2>
        <p class="muted small mt-1">Gửi mã này cho bố mẹ để họ theo dõi tiến độ học của bạn.</p>
        <div class="code-box mt-2"><code><?= e($u['link_code']) ?></code><button class="btn btn-sm btn-icon btn-ghost" type="button" data-copy="<?= e($u['link_code']) ?>" aria-label="Sao chép mã"><?= icon('copy') ?></button></div>
        <form method="post" class="mt-2" data-confirm="Tạo mã mới? Mã cũ sẽ không dùng được nữa (các liên kết đã có vẫn giữ nguyên).">
          <?= csrf_field() ?><input type="hidden" name="action" value="new_code"><button class="btn btn-sm btn-ghost" type="submit"><?= icon('refresh') ?>Tạo mã mới</button>
        </form>
        <?php if ($parents): ?>
          <div class="mt-3"><b class="small">Phụ huynh đã liên kết</b>
            <?php foreach ($parents as $p): ?>
              <div class="row-between mt-1"><span class="person"><?= avatar($p, 'sm') ?><span><b><?= e($p['name']) ?></b><small><?= e($p['email']) ?></small></span></span>
                <form method="post" data-confirm="Hủy liên kết với <?= e($p['name']) ?>?" data-danger><?= csrf_field() ?><input type="hidden" name="action" value="unlink"><input type="hidden" name="parent_id" value="<?= (int)$p['id'] ?>"><button class="btn btn-sm btn-icon btn-ghost" aria-label="Hủy liên kết"><?= icon('x') ?></button></form></div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>
    <?php endif; ?>
    <div class="card card-pad" data-anim>
      <h2 class="card-title">Tài khoản</h2>
      <dl class="small" style="display:grid;grid-template-columns:auto 1fr;gap:8px 16px;margin:14px 0 0">
        <dt class="muted">Vai trò</dt><dd style="margin:0"><b><?= e(role_label($u['role'])) ?></b></dd>
        <dt class="muted">Ngày tạo</dt><dd style="margin:0"><?= e(vn_date($u['created_at'])) ?></dd>
        <dt class="muted">Đăng nhập gần nhất</dt><dd style="margin:0"><?= e(vn_date($u['last_login_at'], true)) ?></dd>
        <dt class="muted">Google</dt><dd style="margin:0"><?= $u['google_id'] ? '<span class="badge b-green">Đã liên kết</span>' : '<span class="badge">Chưa liên kết</span>' ?></dd>
      </dl>
    </div>
  </aside>
</div>
<?php app_end();
