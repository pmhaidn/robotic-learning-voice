<?php
/** Đăng ký tài khoản học viên hoặc phụ huynh (ai cũng đăng ký được). Giáo viên do trung tâm tạo. */
if (current_user()) redirect(url('dashboard'));

$errors = [];
$grades = rows('SELECT * FROM grades ORDER BY sort_order');
if (is_post()) {
    verify_csrf();
    $name = input('name');
    $email = mb_strtolower(input('email'));
    $pass = (string)($_POST['password'] ?? '');
    $roleIn = input('role');
    $role = $roleIn === 'parent' ? 'parent' : 'student';
    // Bản đại học: “Sinh viên” chọn Năm 1–4, “Học sinh” chọn lớp phổ thông; cả hai đều là tài khoản người học
    $gradeId = (is_uni() && $roleIn === 'pupil' ? input_int('grade_id_hs') : input_int('grade_id')) ?: null;
    $code = strtoupper(input('code'));

    if (mb_strlen($name) < 2) $errors['name'] = 'Vui lòng nhập họ tên.';
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors['email'] = 'Email không hợp lệ.';
    elseif (val('SELECT 1 FROM users WHERE email = ?', [$email])) $errors['email'] = 'Email này đã có tài khoản. Hãy đăng nhập.';
    if (mb_strlen($pass) < 6) $errors['password'] = 'Mật khẩu cần ít nhất 6 ký tự.';
    $class = null;
    if ($code !== '') {
        if ($role === 'student') {
            $class = row("SELECT * FROM classes WHERE join_code = ? AND status = 'active'", [$code]);
            if (!$class) $errors['code'] = 'Không tìm thấy lớp với mã này.';
        } else {
            $child = row("SELECT * FROM users WHERE link_code = ? AND role = 'student'", [$code]);
            if (!$child) $errors['code'] = 'Không tìm thấy học sinh với mã liên kết này.';
        }
    }

    if (!$errors) {
        $uid = create_user(['name' => $name, 'email' => $email, 'password' => $pass, 'role' => $role, 'grade_id' => $role === 'student' ? $gradeId : null]);
        if ($class) {
            q('INSERT IGNORE INTO class_students (class_id, student_id) VALUES (?, ?)', [$class['id'], $uid]);
            notify([$class['teacher_id']], $name . ' đã vào lớp ' . $class['name'], 'Học sinh mới đăng ký và tham gia bằng mã lớp.', url('t_class', ['id' => $class['id']]), 'class');
        }
        if ($role === 'parent' && !empty($child)) {
            q('INSERT IGNORE INTO parent_links (parent_id, student_id) VALUES (?, ?)', [$uid, $child['id']]);
            notify([$child['id']], 'Phụ huynh đã liên kết với tài khoản của bạn', $name . ' có thể xem tiến độ học tập của bạn.', url('profile'));
        }
        notify([$uid], 'Chào mừng bạn đến với ' . site_name() . '!', $role === 'student' ? 'Chọn một khóa học để bắt đầu — có nhiều khóa miễn phí và bài học thử.' : 'Hãy liên kết với tài khoản của con để theo dõi tiến độ.', url($role === 'student' ? 'catalog' : 'p_children'), 'success');
        login_user(row('SELECT * FROM users WHERE id = ?', [$uid]));
        clear_old();
        flash('success', 'Tạo tài khoản thành công. Chào mừng ' . first_name($name) . '!');
        redirect(!empty($_SESSION['after_login']) ? after_login_target() : url($role === 'student' ? 'catalog' : 'dashboard'));
    }
    keep_old($_POST);
}
$role = old('role', 'student');
$uniG = ['dh' => [], 'hs' => []];
foreach ($grades as $g) $uniG[$g['level'] === 'dai_hoc' ? 'dh' : 'hs'][] = $g;

public_start('Đăng ký');
?>
<div class="auth">
  <div class="auth-form">
    <a class="logo" href="<?= e(url('home')) ?>"><img src="assets/img/logo.png" alt="<?= e(site_name()) ?>" style="width:auto"></a>
    <div class="auth-box">
      <h1 data-anim>Tạo tài khoản</h1>
      <p class="sub" data-anim>Miễn phí, chưa tới một phút · học thử ngay sau khi đăng ký.</p>
      <form method="post" class="form" data-anim novalidate>
        <?= csrf_field() ?>
        <div class="field">
          <span class="label">Bạn là</span>
          <?php if (is_uni()): ?>
          <div class="segmented seg-3">
            <label><input type="radio" name="role" value="student"<?= !in_array($role, ['parent', 'pupil'], true) ? ' checked' : '' ?>><span><?= icon('school') ?>Sinh viên</span></label>
            <label><input type="radio" name="role" value="pupil"<?= $role === 'pupil' ? ' checked' : '' ?>><span><?= icon('book-open') ?><?= nt('Học sinh') ?></span></label>
            <label><input type="radio" name="role" value="parent"<?= $role === 'parent' ? ' checked' : '' ?>><span><?= icon('heart') ?>Phụ huynh</span></label>
          </div>
          <?php else: ?>
          <div class="segmented">
            <label><input type="radio" name="role" value="student"<?= $role !== 'parent' ? ' checked' : '' ?>><span><?= icon('book-open') ?>Học viên</span></label>
            <label><input type="radio" name="role" value="parent"<?= $role === 'parent' ? ' checked' : '' ?>><span><?= icon('heart') ?>Phụ huynh</span></label>
          </div>
          <?php endif; ?>
        </div>
        <div class="field<?= isset($errors['name']) ? ' has-error' : '' ?>">
          <label for="name">Họ và tên</label>
          <div class="input-icon"><?= icon('user') ?><input id="name" type="text" name="name" value="<?= e(old('name')) ?>" required autocomplete="name" placeholder="Nguyễn Minh Khoa"></div>
          <?php if (isset($errors['name'])): ?><span class="error-text"><?= e($errors['name']) ?></span><?php endif; ?>
        </div>
        <div class="field<?= isset($errors['email']) ? ' has-error' : '' ?>">
          <label for="email">Email</label>
          <div class="input-icon"><?= icon('mail') ?><input id="email" type="email" name="email" value="<?= e(old('email')) ?>" required autocomplete="email" placeholder="ten@email.com"></div>
          <?php if (isset($errors['email'])): ?><span class="error-text"><?= e($errors['email']) ?></span><?php endif; ?>
        </div>
        <div class="field<?= isset($errors['password']) ? ' has-error' : '' ?>">
          <label for="password">Mật khẩu</label>
          <div class="input-icon"><?= icon('lock') ?><input id="password" type="password" name="password" required autocomplete="new-password" placeholder="Ít nhất 6 ký tự">
            <button type="button" class="toggle-pass" data-toggle-pass aria-label="Hiện mật khẩu"><?= icon('eye') ?></button></div>
          <?php if (isset($errors['password'])): ?><span class="error-text"><?= e($errors['password']) ?></span><?php endif; ?>
        </div>
        <?php if (is_uni()): ?>
        <div class="field" data-show-for="role:student">
          <label for="grade_id">Năm học</label>
          <select id="grade_id" name="grade_id">
            <option value="">Chọn năm học</option>
            <?php foreach ($uniG['dh'] as $g): ?><option value="<?= (int)$g['id'] ?>"<?= old('grade_id') == $g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?> · Đại học</option><?php endforeach; ?>
          </select>
        </div>
        <div class="field" data-show-for="role:pupil">
          <label for="grade_id_hs">Lớp</label>
          <select id="grade_id_hs" name="grade_id_hs">
            <option value="">Chọn lớp</option>
            <?php foreach ($uniG['hs'] as $g): ?><option value="<?= (int)$g['id'] ?>"<?= old('grade_id_hs') == $g['id'] ? ' selected' : '' ?>><?= nt(e($g['name']) . ' · ' . e(level_label($g['level']))) ?></option><?php endforeach; ?>
          </select>
        </div>
        <?php else: ?>
        <div class="field" data-show-for="role:student">
          <label for="grade_id">Khối lớp</label>
          <select id="grade_id" name="grade_id">
            <option value="">Chọn khối lớp</option>
            <?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"<?= old('grade_id') == $g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?> · <?= e(level_label($g['level'])) ?></option><?php endforeach; ?>
          </select>
        </div>
        <?php endif; ?>
        <div class="field<?= isset($errors['code']) ? ' has-error' : '' ?>">
          <label for="code"><span data-show-for="role:student,pupil">Mã lớp kèm (nếu trung tâm đã xếp lớp)</span><span data-show-for="role:parent">Mã liên kết của con (không bắt buộc)</span></label>
          <div class="input-icon"><?= icon('key') ?><input id="code" type="text" name="code" value="<?= e(old('code')) ?>" maxlength="12" style="text-transform:uppercase;letter-spacing:.1em" placeholder="VD: TOAN9A"></div>
          <span class="hint" data-show-for="role:student,pupil">Không có thì bỏ trống — bạn vẫn tự chọn khóa học được.</span>
          <span class="hint" data-show-for="role:parent">Mã nằm trong trang Hồ sơ của tài khoản học sinh.</span>
          <?php if (isset($errors['code'])): ?><span class="error-text"><?= e($errors['code']) ?></span><?php endif; ?>
        </div>
        <button class="btn btn-primary btn-lg btn-block" type="submit">Tạo tài khoản<?= icon('arrow-right') ?></button>
      </form>
      <p class="mt-3 muted">Đã có tài khoản? <a href="<?= e(url('login')) ?>"><b>Đăng nhập</b></a> · Giáo viên vui lòng liên hệ trung tâm để được cấp tài khoản.</p>
    </div>
  </div>
  <?php if (is_uni()): echo auth_side_uni(); else: ?>
  <aside class="auth-side">
    <img class="auth-art" src="assets/img/art/laptop.webp?v=<?= APP_VERSION ?>" alt="" aria-hidden="true">
    <div class="inner">
      <h2 data-anim>Mọi môn học, một nơi duy nhất</h2>
      <p data-anim>Toán, Ngữ văn, Tiếng Anh, Khoa học, Lịch sử, Địa lý, Tin học… từ Tiểu học đến THPT.</p>
      <div class="auth-cards" aria-hidden="true">
        <?php foreach (array_slice(rows('SELECT * FROM subjects ORDER BY sort_order LIMIT 6'), 0, 6) as $i => $s): ?>
          <div class="hv-card" style="<?= ['left:0;top:0', 'left:170px;top:20px', 'left:20px;top:100px', 'left:200px;top:120px', 'left:0;top:200px', 'left:180px;top:210px'][$i] ?>;padding:12px 16px;display:flex;gap:10px;align-items:center;--r:<?= $i % 2 ? '2' : '-2' ?>deg;animation-delay:-<?= $i ?>s">
            <?= subject_tile($s['icon'], $s['color'], 'sm') ?><b style="font-size:14px"><?= e($s['name']) ?></b>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </aside>
  <?php endif; ?>
</div>
<?php clear_old(); public_end(); ?>
