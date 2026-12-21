<?php
/** Quản trị: nhập tài khoản hàng loạt từ Excel (.xlsx) hoặc CSV */
$u = require_role('admin');

/* Tải tệp mẫu */
if (input('template') === '1') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="mau-nhap-nguoi-dung.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Họ và tên', 'Email', 'Vai trò', 'Khối', 'Mật khẩu', 'Mã lớp']);
    fputcsv($out, ['Nguyễn Minh Anh', 'minhanh@truong.edu.vn', 'Học sinh', 'Lớp 9', '', '']);
    fputcsv($out, ['Trần Thu Hà', 'thuha@truong.edu.vn', 'Giáo viên', '', '', '']);
    fputcsv($out, ['Nguyễn Văn Bình', 'phuhuynh.anh@gmail.com', 'Phụ huynh', '', '', '']);
    exit;
}
/* Tải danh sách tài khoản vừa tạo */
if (input('download') === '1' && !empty($_SESSION['import_result'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="tai-khoan-vua-tao-' . date('Ymd-His') . '.csv"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Họ và tên', 'Email', 'Vai trò', 'Mật khẩu tạm']);
    foreach ($_SESSION['import_result']['created'] as $r) fputcsv($out, [$r['name'], $r['email'], role_label($r['role']), $r['password']]);
    exit;
}

require_once ROOT . '/app/sheet.php';

$result = null;
if (is_post()) {
    verify_csrf();
    try {
        if (empty($_FILES['file']['name'])) throw new RuntimeException('Vui lòng chọn tệp Excel hoặc CSV.');
        if (($_FILES['file']['error'] ?? 1) !== UPLOAD_ERR_OK) throw new RuntimeException('Tải tệp lên không thành công.');
        $ext = strtolower(pathinfo($_FILES['file']['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['xlsx', 'csv', 'txt'], true)) throw new RuntimeException('Chỉ nhận tệp .xlsx hoặc .csv. Với tệp .xls cũ, hãy lưu lại thành .xlsx.');
        $data = $ext === 'xlsx' ? read_xlsx($_FILES['file']['tmp_name']) : read_csv($_FILES['file']['tmp_name']);
        if (count($data) < 2) throw new RuntimeException('Tệp không có dữ liệu (cần dòng tiêu đề và ít nhất một dòng).');

        $alias = ['hovaten' => 'name', 'hoten' => 'name', 'ten' => 'name', 'name' => 'name', 'fullname' => 'name', 'email' => 'email', 'mail' => 'email',
                  'vaitro' => 'role', 'role' => 'role', 'khoi' => 'grade', 'lop' => 'grade', 'grade' => 'grade', 'matkhau' => 'password', 'password' => 'password', 'malop' => 'code', 'classcode' => 'code'];
        $map = [];
        foreach ($data[0] as $i => $h) if (isset($alias[vn_key((string)$h)])) $map[$alias[vn_key((string)$h)]] = $i;
        if (!isset($map['name'], $map['email'])) throw new RuntimeException('Không thấy cột "Họ và tên" và "Email" ở dòng đầu. Hãy dùng tệp mẫu.');

        $roleMap = ['hocsinh' => 'student', 'hs' => 'student', 'student' => 'student', 'giaovien' => 'teacher', 'gv' => 'teacher', 'teacher' => 'teacher',
                    'phuhuynh' => 'parent', 'ph' => 'parent', 'parent' => 'parent', 'quantri' => 'admin', 'admin' => 'admin'];
        $grades = [];
        foreach (rows('SELECT id, name FROM grades') as $g) { $grades[vn_key($g['name'])] = (int)$g['id']; $grades[preg_replace('/\D/', '', $g['name'])] = (int)$g['id']; }

        $result = ['created' => [], 'skipped' => [], 'joined' => 0, 'mailed' => 0];
        $sendMail = isset($_POST['send_mail']) && mail_ready();
        db()->beginTransaction();
        foreach (array_slice($data, 1) as $n => $r) {
            $line = $n + 2;
            $get = fn($k) => isset($map[$k]) ? trim((string)($r[$map[$k]] ?? '')) : '';
            $name = $get('name');
            $email = mb_strtolower($get('email'));
            if ($name === '' && $email === '') continue;
            if (mb_strlen($name) < 2 || !filter_var($email, FILTER_VALIDATE_EMAIL)) { $result['skipped'][] = [$line, $email ?: $name, 'Họ tên hoặc email không hợp lệ']; continue; }
            if (val('SELECT 1 FROM users WHERE email = ?', [$email])) { $result['skipped'][] = [$line, $email, 'Email đã có tài khoản']; continue; }
            $role = $roleMap[vn_key($get('role'))] ?? 'student';
            $gk = $get('grade');
            $gradeId = $gk === '' ? null : ($grades[vn_key($gk)] ?? $grades[preg_replace('/\D/', '', $gk)] ?? null);
            $pass = $get('password');
            if (mb_strlen($pass) < 6) $pass = random_code(8);
            $nid = create_user(['name' => $name, 'email' => $email, 'password' => $pass, 'role' => $role, 'grade_id' => $role === 'student' ? $gradeId : null]);
            $result['created'][] = ['name' => $name, 'email' => $email, 'role' => $role, 'password' => $pass];
            if ($sendMail && send_account_mail($nid, $pass, false)) $result['mailed']++;
            if ($role === 'student' && ($code = strtoupper($get('code'))) !== '') {
                $cid = val("SELECT id FROM classes WHERE join_code = ? AND status = 'active'", [$code]);
                if ($cid) { q('INSERT IGNORE INTO class_students (class_id, student_id) VALUES (?, ?)', [$cid, $nid]); $result['joined']++; }
            }
        }
        db()->commit();
        $_SESSION['import_result'] = $result;
        if ($result['created']) flash('success', 'Đã tạo ' . count($result['created']) . ' tài khoản.' . ($result['mailed'] ? ' Đã xếp ' . $result['mailed'] . ' email chào mừng (gửi dần trong vài phút).' : ''));
    } catch (Throwable $ex) {
        if (db()->inTransaction()) db()->rollBack();
        if (!($ex instanceof RuntimeException)) log_error($ex);
        flash('error', $ex instanceof RuntimeException ? $ex->getMessage() : 'Không đọc được tệp. Hãy kiểm tra định dạng và thử lại.');
        redirect(url('a_import'));
    }
}

app_start('Nhập từ Excel', 'a_import');
page_head('Nhập người dùng từ Excel', 'Tạo hàng loạt tài khoản học sinh, giáo viên, phụ huynh.', '<a class="btn btn-outline" href="' . e(url('a_import', ['template' => 1])) . '">' . icon('download') . 'Tải tệp mẫu</a>');
?>
<div class="grid g-main">
  <div class="stack">
    <form method="post" enctype="multipart/form-data" class="card card-pad form" data-anim>
      <?= csrf_field() ?>
      <label class="dropzone" style="padding:44px">
        <input type="file" name="file" accept=".xlsx,.csv" required aria-label="Chọn tệp Excel hoặc CSV">
        <?= icon('sheet') ?>
        <b>Kéo tệp Excel (.xlsx) hoặc CSV vào đây</b>
        <span class="small">hoặc bấm để chọn tệp từ máy tính</span>
        <div class="file-chosen"></div>
      </label>
      <?php if (mail_ready()): ?><label class="switch"><input type="checkbox" name="send_mail" value="1" checked><span class="track"></span><span><b>Gửi email chào mừng cho từng tài khoản</b><br><span class="small muted">Kèm tên đăng nhập, mật khẩu tạm và liên kết tự đặt mật khẩu.</span></span></label>
      <?php else: ?><p class="small muted"><?= icon('info') ?> Bật gửi email trong <a href="<?= e(url('a_settings')) ?>#mail">Cài đặt</a> để tự gửi thông tin đăng nhập cho từng người.</p><?php endif; ?>
      <div><button class="btn btn-primary btn-lg" type="submit"><?= icon('upload') ?>Nhập dữ liệu</button></div>
    </form>

    <?php if ($result): ?>
      <section class="card" data-anim>
        <div class="card-head"><h2>Kết quả nhập</h2>
          <?php if ($result['created']): ?><a class="btn btn-sm btn-primary" href="<?= e(url('a_import', ['download' => 1])) ?>"><?= icon('download') ?>Tải danh sách tài khoản (CSV)</a><?php endif; ?></div>
        <div class="card-body">
          <div class="row" style="gap:12px"><span class="badge b-green"><?= icon('check') ?>Đã tạo <?= count($result['created']) ?></span><span class="badge b-amber"><?= icon('alert') ?>Bỏ qua <?= count($result['skipped']) ?></span><?php if ($result['joined']): ?><span class="badge b-blue"><?= icon('users') ?>Đã xếp lớp <?= $result['joined'] ?></span><?php endif; ?></div>
          <?php if ($result['created']): ?><p class="small muted mt-2">Mật khẩu tạm được tạo cho các dòng để trống cột Mật khẩu. Tải danh sách để gửi cho từng người, và nhắc họ đổi mật khẩu sau khi đăng nhập.</p><?php endif; ?>
        </div>
        <?php if ($result['skipped']): ?>
          <div class="table-wrap"><table class="table"><thead><tr><th>Dòng</th><th>Email / Tên</th><th>Lý do bỏ qua</th></tr></thead><tbody>
            <?php foreach ($result['skipped'] as [$line, $who, $why]): ?><tr><td><?= (int)$line ?></td><td><?= e($who) ?></td><td class="muted"><?= e($why) ?></td></tr><?php endforeach; ?>
          </tbody></table></div>
        <?php endif; ?>
      </section>
    <?php endif; ?>
  </div>
  <aside class="card card-pad" data-anim>
    <h2 class="card-title">Định dạng tệp</h2>
    <p class="small muted mt-1">Dòng đầu là tiêu đề cột. Bắt buộc có <b>Họ và tên</b> và <b>Email</b>.</p>
    <div class="table-wrap mt-2"><table class="table" style="font-size:13px">
      <thead><tr><th>Cột</th><th>Ví dụ</th></tr></thead>
      <tbody>
        <tr><td><b>Họ và tên</b></td><td>Nguyễn Minh Anh</td></tr>
        <tr><td><b>Email</b></td><td>minhanh@truong.edu.vn</td></tr>
        <tr><td>Vai trò</td><td>Học sinh / Giáo viên / Phụ huynh</td></tr>
        <tr><td>Khối</td><td>Lớp 9</td></tr>
        <tr><td>Mật khẩu</td><td>để trống: tự tạo</td></tr>
        <tr><td>Mã lớp</td><td>xếp học sinh vào lớp</td></tr>
      </tbody>
    </table></div>
    <p class="small muted mt-2">Email đã có tài khoản sẽ được bỏ qua, không ghi đè.</p>
  </aside>
</div>
<?php app_end();
