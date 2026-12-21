<?php
/** Quản trị: tình trạng hệ thống, sao lưu & khôi phục, hướng dẫn đưa lên mạng, nhật ký lỗi */
$u = require_role('admin');
$self = url('a_system');

if ($dl = input('download')) {
    $p = backup_path($dl);
    if (!$p) { http_response_code(404); render_error(404, 'Không tìm thấy bản sao lưu.'); return; }
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize($p));
    header('Content-Disposition: attachment; filename="' . basename($p) . '"');
    header('X-Content-Type-Options: nosniff');
    readfile($p);
    exit;
}

if (is_post()) {
    verify_csrf();
    $action = input('action');
    try {
        switch ($action) {
            case 'backup':
                $name = backup_create(isset($_POST['with_files']), 'thu-cong');
                flash('success', 'Đã tạo bản sao lưu ' . $name . '. Hãy tải về và cất ở nơi khác (Google Drive, USB…).');
                redirect(url_q($self) . 'tab=backup');
            case 'settings':
                set_setting('backup_auto', isset($_POST['backup_auto']) ? '1' : '0');
                set_setting('backup_files', isset($_POST['backup_files']) ? '1' : '0');
                set_setting('backup_keep', (string)max(1, min(90, input_int('backup_keep', 7))));
                flash('success', 'Đã lưu cài đặt sao lưu tự động.');
                redirect(url_q($self) . 'tab=backup');
            case 'delete':
                if ($p = backup_path(input('name'))) { @unlink($p); flash('success', 'Đã xóa bản sao lưu.'); }
                redirect(url_q($self) . 'tab=backup');
            case 'restore':
                if (mb_strtoupper(trim(input('confirm'))) !== 'KHÔI PHỤC') { flash('error', 'Hãy gõ đúng chữ KHÔI PHỤC để xác nhận.'); redirect(url_q($self) . 'tab=backup'); }
                if (!empty($_FILES['file']['name'])) {
                    if (($_FILES['file']['error'] ?? 1) !== UPLOAD_ERR_OK) throw new RuntimeException('Tải tệp lên không thành công (có thể tệp lớn hơn giới hạn upload_max_filesize).');
                    $orig = strtolower((string)$_FILES['file']['name']);
                    if (!preg_match('/\.(sql|sql\.gz|zip)$/', $orig)) throw new RuntimeException('Chỉ nhận tệp .sql, .sql.gz hoặc .zip do hệ thống sao lưu.');
                    $ext = str_ends_with($orig, '.sql.gz') ? 'sql.gz' : pathinfo($orig, PATHINFO_EXTENSION);
                    $src = backup_dir() . '/tai-len-' . date('Ymd-His') . '.' . $ext;
                    move_uploaded_file($_FILES['file']['tmp_name'], $src);
                } else {
                    $src = backup_path(input('name'));
                    if (!$src) throw new RuntimeException('Hãy chọn bản sao lưu cần khôi phục.');
                }
                $pre = backup_create(false, 'truoc-khoi-phuc');
                $uid = (int)$u['id'];
                $n = backup_restore($src);
                // Nâng cấp CSDL nếu bản sao lưu cũ hơn phiên bản hiện tại
                run_migrations();
                if (!val('SELECT 1 FROM users WHERE id = ? AND role = \'admin\'', [$uid])) { session_destroy(); session_start(); }
                flash('success', 'Đã khôi phục dữ liệu (' . $n . ' câu lệnh). Bản sao lưu trước khi khôi phục: ' . $pre . '.');
                redirect(url_q($self) . 'tab=backup');
            case 'maintenance':
                set_setting('maintenance', setting('maintenance') === '1' ? '0' : '1');
                set_setting('maintenance_msg', mb_substr(input('maintenance_msg'), 0, 300));
                flash('success', setting('maintenance') === '1' ? 'Đã bật chế độ bảo trì: chỉ quản trị viên vào được trang.' : 'Đã tắt chế độ bảo trì.');
                redirect($self);
            case 'clear_log':
                @file_put_contents(ROOT . '/storage/error.log', '');
                flash('success', 'Đã xóa nhật ký lỗi.');
                redirect(url_q($self) . 'tab=logs');
        }
    } catch (Throwable $ex) {
        log_error($ex);
        flash('error', $ex instanceof RuntimeException ? $ex->getMessage() : 'Lỗi: ' . $ex->getMessage());
        redirect(url_q($self) . 'tab=' . ($action === 'maintenance' ? 'status' : 'backup'));
    }
    redirect($self);
}

$tab = in_array(input('tab'), ['status', 'backup', 'logs'], true) ? input('tab') : 'status';
app_start('Hệ thống & sao lưu', 'a_system');
page_head('Hệ thống & sao lưu', 'Kiểm tra máy chủ, sao lưu và khôi phục dữ liệu, xem nhật ký lỗi');
?>
<?php if (setting('maintenance') === '1'): ?><div class="alert alert-info" data-anim><?= icon('info') ?><span><b>Đang bật chế độ bảo trì.</b> Giáo viên, học sinh và phụ huynh tạm thời không vào được. Tắt ở tab Tình trạng hệ thống.</span></div><div class="mt-2"></div><?php endif; ?>
<div class="tabs">
  <?php foreach (['status' => ['shield', 'Tình trạng hệ thống'], 'backup' => ['database', 'Sao lưu & khôi phục'], 'logs' => ['file', 'Nhật ký lỗi']] as $k => [$ic, $lbl]): ?>
    <a class="tab<?= $tab === $k ? ' active' : '' ?>" href="<?= e(url_q($self) . 'tab=' . $k) ?>"><?= icon($ic) ?><?= $lbl ?></a>
  <?php endforeach; ?>
</div>

<?php if ($tab === 'status'):
$checks = system_checks();
$bad = count(array_filter($checks, fn($c) => $c['st'] === 'bad')); $warn = count(array_filter($checks, fn($c) => $c['st'] === 'warn'));
$dbSize = (int)val('SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE()');
$counts = row("SELECT (SELECT COUNT(*) FROM users) users, (SELECT COUNT(*) FROM lessons) lessons, (SELECT COUNT(*) FROM questions) questions, (SELECT COUNT(*) FROM quiz_attempts) + (SELECT COUNT(*) FROM exam_attempts) attempts");
$groups = [];
foreach ($checks as $c) $groups[$c['group']][] = $c;
?>
<div class="grid g-4">
  <div class="card stat" data-anim><span class="stat-ic <?= $bad ? 'red' : ($warn ? 'amber' : 'green') ?>"><?= icon($bad ? 'x' : 'check-circle') ?></span><div><div class="stat-label">Tình trạng</div><div class="stat-value" style="font-size:20px"><?= $bad ? $bad . ' lỗi cần sửa' : ($warn ? $warn . ' khuyến nghị' : 'Rất tốt') ?></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic"><?= icon('database') ?></span><div><div class="stat-label">Dung lượng CSDL</div><div class="stat-value" style="font-size:20px"><?= size_label($dbSize) ?></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic green"><?= icon('users') ?></span><div><div class="stat-label">Người dùng · Bài giảng</div><div class="stat-value" style="font-size:20px"><?= num((int)$counts['users']) ?> · <?= num((int)$counts['lessons']) ?></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic amber"><?= icon('clipboard') ?></span><div><div class="stat-label">Câu hỏi · Lượt làm bài</div><div class="stat-value" style="font-size:20px"><?= num((int)$counts['questions']) ?> · <?= num((int)$counts['attempts']) ?></div></div></div>
</div>
<div class="grid g-main mt-3">
  <section class="card" data-anim>
    <?php foreach ($groups as $g => $items): ?>
      <div class="card-head"><h2 class="card-title" style="margin:0"><?= e($g) ?></h2></div>
      <div class="list">
        <?php foreach ($items as $c): ?>
          <div class="list-item check-item st-<?= $c['st'] ?>"><span class="ck-ic"><?= icon($c['st'] === 'ok' ? 'check' : ($c['st'] === 'bad' ? 'x' : 'info')) ?></span>
            <span class="meta"><b><?= e($c['name']) ?></b><small><?= e($c['detail']) ?></small><?php if ($c['st'] !== 'ok' && $c['fix']): ?><small class="ck-fix"><?= e($c['fix']) ?></small><?php endif; ?></span></div>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
  </section>
  <aside class="stack">
    <form method="post" class="card card-pad form" data-anim>
      <?= csrf_field() ?><input type="hidden" name="action" value="maintenance">
      <h2 class="card-title">Chế độ bảo trì</h2>
      <p class="small muted" style="margin:0">Bật khi nâng cấp hoặc khôi phục dữ liệu: chỉ quản trị viên vào được, người khác thấy thông báo bảo trì.</p>
      <div class="field"><label for="mmsg">Lời nhắn</label><input id="mmsg" type="text" name="maintenance_msg" maxlength="300" value="<?= e(setting('maintenance_msg') ?: 'Hệ thống đang được nâng cấp, các em quay lại sau ít phút nhé!') ?>"></div>
      <button class="btn <?= setting('maintenance') === '1' ? 'btn-primary' : 'btn-outline' ?>" type="submit"><?= icon('settings') ?><?= setting('maintenance') === '1' ? 'Tắt bảo trì' : 'Bật bảo trì' ?></button>
    </form>
    <div class="card card-pad small" data-anim style="line-height:1.8">
      <b>Thông tin</b><br>
      Phiên bản: <b><?= APP_VERSION ?></b> · CSDL v<?= e((string)val("SELECT svalue FROM settings WHERE skey = 'db_version'")) ?><br>
      PHP <?= PHP_VERSION ?> · <?= e((string)val('SELECT VERSION()')) ?><br>
      Máy chủ: <?= e(php_uname('s') . ' · ' . ($_SERVER['SERVER_SOFTWARE'] ?? '')) ?><br>
      Giờ máy chủ: <?= date('d/m/Y H:i') ?> (<?= e(date_default_timezone_get()) ?>)
    </div>
  </aside>
</div>

<?php elseif ($tab === 'backup'): $list = backup_list(); ?>
<div class="grid g-main">
  <div class="stack">
    <form method="post" class="card card-pad backup-hero" data-anim>
      <?= csrf_field() ?><input type="hidden" name="action" value="backup">
      <div class="row" style="flex-wrap:nowrap;gap:16px"><span class="xp-ic" style="width:52px;height:52px"><?= icon('database') ?></span>
        <div class="grow"><h2 class="card-title" style="margin:0">Sao lưu ngay</h2><p class="small muted" style="margin:4px 0 0">Xuất toàn bộ dữ liệu: tài khoản, lớp, bài giảng, câu hỏi, điểm, bài nộp… Nên tải bản sao lưu về và cất ở nơi khác.</p></div></div>
      <div class="row mt-2"><label class="check"><input type="checkbox" name="with_files" value="1"<?= class_exists('ZipArchive') ? '' : ' disabled' ?>><span>Kèm tệp tải lên (video, ảnh, bài nộp) · tệp .zip lớn hơn<?= class_exists('ZipArchive') ? '' : ' (cần bật extension zip)' ?></span></label>
        <button class="btn btn-primary" type="submit" style="margin-left:auto"><?= icon('download') ?>Tạo bản sao lưu</button></div>
    </form>
    <section class="card" data-anim>
      <div class="card-head"><h2 class="card-title" style="margin:0">Các bản sao lưu</h2><span class="small muted"><?= count($list) ?> bản · <?= size_label((int)array_sum(array_column($list, 'size'))) ?></span></div>
      <?php if (!$list): ?><?= empty_state('database', 'Chưa có bản sao lưu nào', 'Bấm "Tạo bản sao lưu" ở trên.') ?><?php endif; ?>
      <div class="list">
        <?php foreach ($list as $b): ?>
          <div class="list-item"><span class="xp-ic"><?= icon($b['full'] ? 'layers' : 'database') ?></span>
            <span class="meta"><b><?= e($b['name']) ?></b><small><?= date('d/m/Y H:i', $b['time']) ?> · <?= size_label($b['size']) ?> · <?= $b['full'] ? 'CSDL + tệp' : 'Chỉ CSDL' ?><?= $b['auto'] ? ' · tự động' : '' ?><?= $b['pre'] ? ' · trước khi khôi phục' : '' ?></small></span>
            <a class="btn btn-sm btn-ghost" href="<?= e(url_q($self) . 'download=' . rawurlencode($b['name'])) ?>"><?= icon('download') ?>Tải về</a>
            <form method="post" data-confirm="Xóa bản sao lưu <?= e($b['name']) ?>?" data-danger><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="name" value="<?= e($b['name']) ?>"><button class="btn btn-sm btn-ghost btn-icon" type="submit" aria-label="Xóa"><?= icon('trash') ?></button></form>
          </div>
        <?php endforeach; ?>
      </div>
    </section>
  </div>
  <aside class="stack">
    <form method="post" class="card card-pad form" data-anim>
      <?= csrf_field() ?><input type="hidden" name="action" value="settings">
      <h2 class="card-title">Sao lưu tự động</h2>
      <label class="switch"><input type="checkbox" name="backup_auto" value="1"<?= setting('backup_auto', '1') === '1' ? ' checked' : '' ?>><span class="track"></span><span><b>Mỗi ngày một bản</b><br><span class="small muted">Chạy sau 1 giờ sáng bằng tác vụ nền.</span></span></label>
      <label class="switch"><input type="checkbox" name="backup_files" value="1"<?= setting('backup_files') === '1' ? ' checked' : '' ?>><span class="track"></span><span><b>Kèm tệp tải lên</b><br><span class="small muted">Tốn nhiều dung lượng hơn.</span></span></label>
      <div class="field"><label for="bkeep">Giữ bản tự động trong</label><select id="bkeep" name="backup_keep"><?php foreach ([3, 7, 14, 30] as $d): ?><option value="<?= $d ?>"<?= (int)(setting('backup_keep') ?: 7) === $d ? ' selected' : '' ?>><?= $d ?> ngày</option><?php endforeach; ?></select></div>
      <button class="btn btn-outline" type="submit"><?= icon('check') ?>Lưu</button>
    </form>
    <form method="post" enctype="multipart/form-data" class="card card-pad form restore-card" data-anim data-confirm="Khôi phục sẽ GHI ĐÈ toàn bộ dữ liệu hiện tại bằng dữ liệu trong bản sao lưu. Tiếp tục?" data-danger>
      <?= csrf_field() ?><input type="hidden" name="action" value="restore">
      <h2 class="card-title" style="color:var(--red-600)"><?= icon('rotate') ?> Khôi phục dữ liệu</h2>
      <p class="small muted" style="margin:0">Dữ liệu hiện tại sẽ bị thay thế. Hệ thống tự sao lưu một bản trước khi khôi phục.</p>
      <div class="field"><label for="rname">Chọn bản có sẵn</label><select id="rname" name="name"><option value="">—</option><?php foreach ($list as $b): ?><option value="<?= e($b['name']) ?>"><?= e($b['name']) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="rfile">Hoặc tải lên tệp sao lưu</label><input id="rfile" type="file" name="file" accept=".sql,.gz,.zip"></div>
      <div class="field"><label for="rconfirm">Gõ <b>KHÔI PHỤC</b> để xác nhận</label><input id="rconfirm" type="text" name="confirm" autocomplete="off" required></div>
      <button class="btn btn-red" type="submit"><?= icon('rotate') ?>Khôi phục</button>
    </form>
  </aside>
</div>

<?php else: $log = is_file(ROOT . '/storage/error.log') ? (string)file_get_contents(ROOT . '/storage/error.log', false, null, max(0, filesize(ROOT . '/storage/error.log') - 40000)) : ''; $lines = array_reverse(array_slice(array_filter(explode("\n", $log)), -150)); ?>
<section class="card" data-anim>
  <div class="card-head"><div><h2 class="card-title" style="margin:0">Nhật ký lỗi</h2><span class="small muted">150 dòng gần nhất, mới nhất ở trên. Gửi cho người hỗ trợ kỹ thuật khi cần.</span></div>
    <?php if ($lines): ?><form method="post" data-confirm="Xóa toàn bộ nhật ký lỗi?"><?= csrf_field() ?><input type="hidden" name="action" value="clear_log"><button class="btn btn-sm btn-ghost" type="submit"><?= icon('trash') ?>Xóa nhật ký</button></form><?php endif; ?></div>
  <?php if (!$lines): ?><?= empty_state('check-circle', 'Không có lỗi nào', 'Hệ thống đang hoạt động ổn định.') ?><?php else: ?>
    <pre class="code-pre log-view"><?= e(implode("\n", $lines)) ?></pre>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php app_end();
