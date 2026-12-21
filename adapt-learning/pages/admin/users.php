<?php
/** Quản trị: người dùng — tìm kiếm, lọc, thêm, sửa, khóa, đặt lại mật khẩu */
$u = require_role('admin');
$grades = rows('SELECT * FROM grades ORDER BY sort_order');
$self = url('a_users', array_filter(['role' => input('role'), 'status' => input('status'), 'q' => input('q'), 'page' => input('page')]));

if (is_post()) {
    verify_csrf();
    $action = input('action');
    $tid = input_int('id');
    $target = $tid ? row('SELECT * FROM users WHERE id = ?', [$tid]) : null;
    $roles = ['admin', 'teacher', 'student', 'parent'];
    switch ($action) {
        case 'create':
            $name = input('name');
            $email = mb_strtolower(input('email'));
            $role = in_array(input('role_new'), $roles, true) ? input('role_new') : 'student';
            $pass = (string)($_POST['password'] ?? '');
            if (mb_strlen($name) < 2 || !filter_var($email, FILTER_VALIDATE_EMAIL)) { flash('error', 'Họ tên hoặc email không hợp lệ.'); break; }
            if (val('SELECT 1 FROM users WHERE email = ?', [$email])) { flash('error', 'Email ' . $email . ' đã có tài khoản.'); break; }
            $generated = $pass === '';
            if ($generated) $pass = random_code(8);
            elseif (mb_strlen($pass) < 6) { flash('error', 'Mật khẩu cần ít nhất 6 ký tự.'); break; }
            $nid = create_user(['name' => $name, 'email' => $email, 'password' => $pass, 'role' => $role, 'grade_id' => $role === 'student' ? (input_int('grade_id') ?: null) : null]);
            notify([$nid], 'Chào mừng bạn đến với ' . site_name() . '!', 'Tài khoản ' . role_label($role) . ' đã được trung tâm tạo cho bạn.', url('dashboard'), 'success');
            $mailed = isset($_POST['send_mail']) && mail_ready() && send_account_mail($nid);
            flash('success', 'Đã tạo tài khoản ' . $email . ($mailed ? ' · Đã gửi email để người dùng tự đặt mật khẩu.' : ($generated ? ' · Mật khẩu tạm: ' . $pass . ' (hãy gửi cho người dùng và nhắc đổi mật khẩu)' : '.')));
            break;
        case 'update':
            if (!$target) break;
            $email = mb_strtolower(input('email'));
            $role = in_array(input('role_edit'), $roles, true) ? input('role_edit') : $target['role'];
            if ((int)$target['id'] === (int)$u['id'] && $role !== 'admin') { flash('error', 'Bạn không thể tự bỏ quyền quản trị của chính mình.'); break; }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen(input('name')) < 2) { flash('error', 'Họ tên hoặc email không hợp lệ.'); break; }
            if (val('SELECT 1 FROM users WHERE email = ? AND id <> ?', [$email, $tid])) { flash('error', 'Email đã được dùng cho tài khoản khác.'); break; }
            $data = ['name' => input('name'), 'email' => $email, 'role' => $role, 'phone' => input('phone') ?: null, 'grade_id' => $role === 'student' ? (input_int('grade_id') ?: null) : null];
            if ($role === 'student' && !$target['link_code']) $data['link_code'] = unique_code('users', 'link_code', 8);
            update('users', $data, 'id = ?', [$tid]);
            flash('success', 'Đã cập nhật ' . $data['name'] . '.');
            break;
        case 'lock':
            if (!$target || (int)$target['id'] === (int)$u['id']) { flash('error', 'Không thể khóa chính bạn.'); break; }
            $to = $target['status'] === 'active' ? 'locked' : 'active';
            q('UPDATE users SET status = ? WHERE id = ?', [$to, $tid]);
            flash('success', ($to === 'locked' ? 'Đã khóa ' : 'Đã mở khóa ') . $target['name'] . '.');
            break;
        case 'reset':
            if (!$target) break;
            $np = random_code(8);
            q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($np, PASSWORD_DEFAULT), $tid]);
            flash('success', 'Mật khẩu mới của ' . $target['email'] . ': ' . $np . ' (hãy gửi cho người dùng).');
            break;
        case 'invite':
            if (!$target) break;
            if (!mail_ready()) { flash('error', 'Chưa cấu hình gửi email. Vào Cài đặt → Email & nhắc học.'); break; }
            $ok = send_account_mail($tid);
            flash($ok ? 'success' : 'error', $ok ? 'Đã gửi email đặt mật khẩu tới ' . $target['email'] . '.' : 'Không gửi được email tới ' . $target['email'] . '.');
            break;
        case 'delete':
            if (!$target || (int)$target['id'] === (int)$u['id']) { flash('error', 'Không thể xóa chính bạn.'); break; }
            q('DELETE FROM users WHERE id = ?', [$tid]);
            flash('success', 'Đã xóa tài khoản ' . $target['email'] . '.');
            break;
    }
    redirect($self);
}

$where = ['1=1']; $params = [];
$role = input('role');
if (in_array($role, ['admin', 'teacher', 'student', 'parent'], true)) { $where[] = 'u.role = ?'; $params[] = $role; }
if (in_array(input('status'), ['active', 'locked'], true)) { $where[] = 'u.status = ?'; $params[] = input('status'); }
if (input('q') !== '') { $where[] = '(u.name LIKE ? OR u.email LIKE ?)'; $params[] = '%' . input('q') . '%'; $params[] = '%' . input('q') . '%'; }
$w = implode(' AND ', $where);
$total = (int)val("SELECT COUNT(*) FROM users u WHERE $w", $params);
$per = 20;
$pages = max(1, (int)ceil($total / $per));
$pg = min($pages, max(1, input_int('page', 1)));
$list = rows("SELECT u.*, g.name grade_name FROM users u LEFT JOIN grades g ON g.id = u.grade_id WHERE $w ORDER BY u.created_at DESC, u.id DESC LIMIT $per OFFSET " . (($pg - 1) * $per), $params);
$counts = [];
foreach (rows('SELECT role, COUNT(*) n FROM users GROUP BY role') as $r) $counts[$r['role']] = (int)$r['n'];

$mailOn = mail_ready();
app_start('Người dùng', 'a_users');
page_head('Người dùng', num($total) . ' tài khoản phù hợp', '<a class="btn btn-outline" href="' . e(url('a_import')) . '">' . icon('sheet') . 'Nhập từ Excel</a><button class="btn btn-primary" type="button" data-modal-open="new-user">' . icon('user-plus') . 'Thêm người dùng</button>');
?>
<div class="tabs">
  <?php foreach (['' => 'Tất cả', 'student' => 'Học sinh', 'teacher' => 'Giáo viên', 'parent' => 'Phụ huynh', 'admin' => 'Quản trị'] as $k => $lbl): ?>
    <a class="tab<?= $role === $k ? ' active' : '' ?>" href="<?= e(url('a_users', array_filter(['role' => $k]))) ?>"><?= e($lbl) ?> <span class="badge"><?= num($k === '' ? array_sum($counts) : ($counts[$k] ?? 0)) ?></span></a>
  <?php endforeach; ?>
</div>
<form class="filters" method="get" data-anim>
  <input type="hidden" name="p" value="a_users"><?php if ($role): ?><input type="hidden" name="role" value="<?= e($role) ?>"><?php endif; ?>
  <div class="search-box"><?= icon('search') ?><input type="search" name="q" value="<?= e(input('q')) ?>" placeholder="Tìm theo tên hoặc email, nhấn Enter" aria-label="Tìm người dùng"></div>
  <select class="select-sm" name="status" data-autosubmit aria-label="Trạng thái"><option value="">Mọi trạng thái</option><option value="active"<?= input('status') === 'active' ? ' selected' : '' ?>>Đang hoạt động</option><option value="locked"<?= input('status') === 'locked' ? ' selected' : '' ?>>Đã khóa</option></select>
</form>

<div class="card" data-anim>
  <?php if (!$list): ?><?= empty_state('users', 'Không tìm thấy người dùng', 'Thử bỏ bớt bộ lọc.') ?><?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Người dùng</th><th>Vai trò</th><th>Khối</th><th>Đăng nhập gần nhất</th><th>Trạng thái</th><th class="text-right">Thao tác</th></tr></thead>
    <tbody>
    <?php foreach ($list as $x): ?>
      <tr>
        <td><span class="person"><?= avatar($x) ?><span><b><?= $x['role'] === 'student' ? '<a href="' . e(url('learner', ['id' => $x['id']])) . '" title="Hồ sơ người học">' . e($x['name']) . '</a>' : e($x['name']) ?><?= (int)$x['id'] === (int)$u['id'] ? ' <span class="badge b-blue">Bạn</span>' : '' ?></b><small><?= e($x['email']) ?></small></span></span></td>
        <td><span class="badge <?= ['admin' => 'b-red', 'teacher' => 'b-blue', 'parent' => 'b-amber', 'student' => ''][$x['role']] ?>"><?= e(role_label($x['role'])) ?></span></td>
        <td class="small"><?= e($x['grade_name'] ?? '—') ?></td>
        <td class="small muted"><?= $x['last_login_at'] ? e(time_ago($x['last_login_at'])) : 'Chưa đăng nhập' ?></td>
        <td><?= $x['status'] === 'active' ? '<span class="badge b-green b-dot">Hoạt động</span>' : '<span class="badge b-red b-dot">Đã khóa</span>' ?></td>
        <td class="text-right nowrap">
          <button class="btn btn-sm btn-icon btn-ghost" type="button" aria-label="Sửa" data-edit-user='<?= e(json_encode(['id' => $x['id'], 'name' => $x['name'], 'email' => $x['email'], 'role' => $x['role'], 'phone' => $x['phone'], 'grade_id' => $x['grade_id']], JSON_UNESCAPED_UNICODE)) ?>'><?= icon('edit') ?></button>
          <div class="dropdown" data-dropdown style="display:inline-block">
            <button class="btn btn-sm btn-icon btn-ghost" type="button" data-dropdown-toggle aria-label="Thêm thao tác" aria-expanded="false"><?= icon('chevron-down') ?></button>
            <div class="dropdown-menu" role="menu">
              <?php if ($mailOn): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="invite"><input type="hidden" name="id" value="<?= (int)$x['id'] ?>"><button type="submit"><?= icon('mail') ?>Gửi email đặt mật khẩu</button></form><?php endif; ?>
              <form method="post" data-confirm="Đặt lại mật khẩu cho <?= e($x['email']) ?>?"><?= csrf_field() ?><input type="hidden" name="action" value="reset"><input type="hidden" name="id" value="<?= (int)$x['id'] ?>"><button type="submit"><?= icon('key') ?>Đặt lại mật khẩu</button></form>
              <?php if ((int)$x['id'] !== (int)$u['id']): ?>
                <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="lock"><input type="hidden" name="id" value="<?= (int)$x['id'] ?>"><button type="submit"><?= icon($x['status'] === 'active' ? 'lock' : 'unlock') ?><?= $x['status'] === 'active' ? 'Khóa tài khoản' : 'Mở khóa' ?></button></form>
                <form method="post" data-confirm="Xóa vĩnh viễn tài khoản <?= e($x['email']) ?>? Tiến độ học và lớp học liên quan sẽ bị xóa." data-danger><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$x['id'] ?>"><button type="submit" style="color:var(--red-600)"><?= icon('trash') ?>Xóa tài khoản</button></form>
              <?php endif; ?>
            </div>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if ($pages > 1): ?>
    <div class="pager">
      <?php for ($i = 1; $i <= $pages; $i++): ?>
        <?php if ($i === $pg): ?><span class="on"><?= $i ?></span><?php else: ?><a href="<?= e(url('a_users', array_filter(['role' => $role, 'status' => input('status'), 'q' => input('q'), 'page' => $i]))) ?>"><?= $i ?></a><?php endif; ?>
      <?php endfor; ?>
    </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<dialog class="modal" id="new-user" aria-labelledby="nu-title">
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="create">
    <div class="modal-head"><h2 id="nu-title">Thêm người dùng</h2><button type="button" class="btn btn-ghost btn-icon btn-sm" data-modal-close aria-label="Đóng"><?= icon('x') ?></button></div>
    <div class="modal-body form">
      <div class="field"><label for="nu-name">Họ và tên</label><input id="nu-name" type="text" name="name" required></div>
      <div class="field"><label for="nu-email">Email</label><input id="nu-email" type="email" name="email" required></div>
      <div class="form-row">
        <div class="field"><label for="nu-role">Vai trò</label><select id="nu-role" name="role_new"><option value="student">Học sinh</option><option value="teacher">Giáo viên</option><option value="parent">Phụ huynh</option><option value="admin">Quản trị</option></select></div>
        <div class="field" data-show-for="role_new:student"><label for="nu-grade">Khối</label><select id="nu-grade" name="grade_id"><option value="">Chưa chọn</option><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"><?= e($g['name']) ?></option><?php endforeach; ?></select></div>
      </div>
      <?php if ($mailOn): ?><label class="switch"><input type="checkbox" name="send_mail" value="1" checked><span class="track"></span><span><b>Gửi email chào mừng</b><br><span class="small muted">Người dùng nhận liên kết tự đặt mật khẩu (hiệu lực 7 ngày).</span></span></label><?php endif; ?>
      <div class="field"><label for="nu-pass">Mật khẩu</label><div class="input-icon"><?= icon('lock') ?><input id="nu-pass" type="password" name="password" autocomplete="new-password" placeholder="Để trống để hệ thống tự tạo"><button type="button" class="toggle-pass" data-toggle-pass aria-label="Hiện mật khẩu"><?= icon('eye') ?></button></div></div>
    </div>
    <div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close>Hủy</button><button class="btn btn-primary" type="submit"><?= icon('user-plus') ?>Tạo tài khoản</button></div>
  </form>
</dialog>

<dialog class="modal" id="edit-user" aria-labelledby="eu-title">
  <form method="post" action="<?= e($self) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="id">
    <div class="modal-head"><h2 id="eu-title">Sửa người dùng</h2><button type="button" class="btn btn-ghost btn-icon btn-sm" data-modal-close aria-label="Đóng"><?= icon('x') ?></button></div>
    <div class="modal-body form">
      <div class="field"><label for="eu-name">Họ và tên</label><input id="eu-name" type="text" name="name" required></div>
      <div class="form-row">
        <div class="field"><label for="eu-email">Email</label><input id="eu-email" type="email" name="email" required></div>
        <div class="field"><label for="eu-phone">Điện thoại</label><input id="eu-phone" type="tel" name="phone"></div>
      </div>
      <div class="form-row">
        <div class="field"><label for="eu-role">Vai trò</label><select id="eu-role" name="role_edit"><option value="student">Học sinh</option><option value="teacher">Giáo viên</option><option value="parent">Phụ huynh</option><option value="admin">Quản trị</option></select></div>
        <div class="field" data-show-for="role_edit:student"><label for="eu-grade">Khối</label><select id="eu-grade" name="grade_id"><option value="">Chưa chọn</option><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"><?= e($g['name']) ?></option><?php endforeach; ?></select></div>
      </div>
    </div>
    <div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close>Hủy</button><button class="btn btn-primary" type="submit"><?= icon('check') ?>Lưu</button></div>
  </form>
</dialog>
<script>
document.addEventListener('click', (e) => {
  const b = e.target.closest('[data-edit-user]');
  if (!b) return;
  const d = JSON.parse(b.dataset.editUser), f = document.querySelector('#edit-user form');
  const el = (n) => f.elements.namedItem(n);
  el('id').value = d.id; el('name').value = d.name; el('email').value = d.email; el('phone').value = d.phone || '';
  el('role_edit').value = d.role; el('grade_id').value = d.grade_id || '';
  el('role_edit').dispatchEvent(new Event('change', { bubbles: true }));
  document.getElementById('edit-user').showModal();
});
if (location.hash === '#new') document.addEventListener('DOMContentLoaded', () => document.getElementById('new-user').showModal());
</script>
<?php app_end();
