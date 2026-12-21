<?php
/**
 * Trình cài đặt: tạo cơ sở dữ liệu, bảng, tài khoản quản trị và dữ liệu dùng thử.
 * Chạy một lần tại http://localhost/<thư mục>/install.php
 */
declare(strict_types=1);

define('ROOT', __DIR__);
define('APP_VERSION', '1.4.0');
const DEMO_PASSWORD = 'Demo@2026';
mb_internal_encoding('UTF-8');
date_default_timezone_set('Asia/Ho_Chi_Minh');
session_name('htu_install');
session_start();

require ROOT . '/app/db.php';
require ROOT . '/app/helpers.php';
require ROOT . '/app/edition.php';
require ROOT . '/app/icons.php';

// Bản đại học (nhân bản cho đề tài): có tệp config/edition.txt ghi "university"
$uniEd = is_file(ROOT . '/config/edition.txt') && trim((string)file_get_contents(ROOT . '/config/edition.txt')) === 'university';

$lock = ROOT . '/config/installed.lock';
$configFile = ROOT . '/config/config.php';
$installed = is_file($lock);

$checks = [
    ['PHP 8.0 trở lên (đang dùng ' . PHP_VERSION . ')', version_compare(PHP_VERSION, '8.0.0', '>=')],
    ['Tiện ích PDO MySQL', extension_loaded('pdo_mysql')],
    ['Tiện ích mbstring', extension_loaded('mbstring')],
    ['Thư mục config ghi được', is_writable(ROOT . '/config')],
    ['Thư mục uploads ghi được', is_writable(ROOT . '/uploads')],
    ['Tiện ích zip (nhập Excel, không bắt buộc)', class_exists('ZipArchive'), true],
    ['Tiện ích cURL (đăng nhập Google, không bắt buộc)', function_exists('curl_init'), true],
];
$ready = !in_array(false, array_map(fn($c) => $c[1] || !empty($c[2]), $checks), true);

$f = [
    'host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => '', 'name' => 'toan_thich_ung',
    'site' => $uniEd ? 'Hệ thống học tập thích ứng' : 'Toán Thích Ứng', 'admin_name' => 'Quản trị viên', 'admin_email' => $uniEd ? '' : 'admin@example.com', 'demo' => '', 'reset' => '',
];
$error = '';
$done = false;

if (!$installed && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['_csrf'] ?? ''))) {
        $error = 'Phiên làm việc đã hết hạn, vui lòng thử lại.';
    } else {
        foreach ($f as $k => $v) $f[$k] = trim((string)($_POST[$k] ?? ($k === 'demo' || $k === 'reset' ? '' : $v)));
        $adminPass = (string)($_POST['admin_pass'] ?? '');
        try {
            if (!$ready) throw new RuntimeException('Máy chủ chưa đáp ứng yêu cầu ở bên phải.');
            if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $f['name'])) throw new RuntimeException('Tên CSDL chỉ gồm chữ không dấu, số và dấu gạch dưới.');
            if (!filter_var($f['admin_email'], FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Email quản trị không hợp lệ.');
            if (mb_strlen($adminPass) < 6) throw new RuntimeException('Mật khẩu quản trị cần ít nhất 6 ký tự.');

            $dsn = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $f['host'], (int)$f['port']);
            try {
                $pdo = new PDO($dsn, $f['user'], $f['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            } catch (PDOException $ex) {
                throw new RuntimeException('Không kết nối được MySQL (' . $ex->getMessage() . '). Hãy bật MySQL trong XAMPP Control Panel và kiểm tra cổng, tài khoản.');
            }
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$f['name']}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

            $GLOBALS['CONFIG'] = [
                'db' => ['host' => $f['host'], 'port' => (int)$f['port'], 'user' => $f['user'], 'pass' => $f['pass'], 'name' => $f['name']],
                'debug' => false, 'max_upload_mb' => 200,
            ] + ($uniEd ? ['edition' => 'university'] : []);
            $db = db();
            if ($f['reset']) {
                $db->exec('SET FOREIGN_KEY_CHECKS = 0');
                foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
                    $db->exec("DROP TABLE IF EXISTS `$t`");
                }
                $db->exec('SET FOREIGN_KEY_CHECKS = 1');
            }
            $sql = preg_replace('/^\s*--.*$/m', '', file_get_contents(ROOT . '/database/schema.sql'));
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $stmt) $db->exec($stmt);

            if ((int)val('SELECT COUNT(*) FROM users')) {
                throw new RuntimeException('CSDL "' . $f['name'] . '" đã có dữ liệu. Chọn "Xóa dữ liệu cũ và cài lại" hoặc dùng tên CSDL khác.');
            }
            require ROOT . '/database/seed.php';
            $db->beginTransaction();
            seed_catalog($f['site'] ?: ($uniEd ? 'Hệ thống học tập thích ứng' : 'Toán Thích Ứng'));
            insert('users', ['name' => $f['admin_name'] ?: 'Quản trị viên', 'email' => mb_strtolower($f['admin_email']), 'password_hash' => password_hash($adminPass, PASSWORD_DEFAULT), 'role' => 'admin', 'avatar_color' => '#D8232A']);
            // Không tạo tài khoản dùng thử: hệ thống bắt đầu sạch
            $db->commit();
            require_once ROOT . '/app/ai.php';
            require_once ROOT . '/app/aiteacher.php';
            require_once ROOT . '/app/store.php';
            require_once ROOT . '/app/agent.php';
            require_once ROOT . '/app/docx.php';
            require_once ROOT . '/app/examparse.php';
            require_once ROOT . '/app/annotate.php';
            require_once ROOT . '/app/quiz.php';
            require_once ROOT . '/app/mastery.php';
            require_once ROOT . '/app/placement.php';
            require_once ROOT . '/app/xp.php';
            require_once ROOT . '/app/exam.php';
            require_once ROOT . '/app/homework.php';
            require_once ROOT . '/app/board.php';
            require_once ROOT . '/app/backup.php';
            require_once ROOT . '/app/mail.php';
            require_once ROOT . '/app/cron.php';
            require ROOT . '/app/migrate.php';
            run_migrations();

            $cfg = "<?php\n// Tạo tự động bởi install.php lúc " . date('d/m/Y H:i') . "\nreturn " . var_export($GLOBALS['CONFIG'], true) . ";\n";
            if (file_put_contents($configFile, $cfg) === false) throw new RuntimeException('Không ghi được config/config.php.');
            file_put_contents($lock, date('c'));
            $done = true;
        } catch (Throwable $ex) {
            if (isset($db) && $db->inTransaction()) $db->rollBack();
            $error = $ex instanceof RuntimeException ? $ex->getMessage() : 'Lỗi: ' . $ex->getMessage();
        }
    }
}
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
?>
<!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<script>document.documentElement.classList.add('js')</script>
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Cài đặt · <?= $uniEd ? 'Hệ thống học tập thích ứng' : 'Toán Thích Ứng' ?></title>
<link rel="icon" type="image/png" href="assets/img/<?= $uniEd ? 'uni/' : '' ?>favicon.png">
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:wght@400;500;600;700;800&display=swap">
<link rel="stylesheet" href="assets/css/app.css?v=<?= APP_VERSION ?>">
</head>
<body class="public installer">
<div class="box">
  <div class="head" data-anim><img src="assets/img/<?= $uniEd ? 'uni/' : '' ?>logo.png" alt=""><div><h1 style="font-size:26px"><?= $uniEd ? 'Cài đặt hệ thống học tập thích ứng' : 'Cài đặt Toán Thích Ứng' ?></h1><p class="muted"><?= $uniEd ? 'Bản thử nghiệm sư phạm của đề tài luận án' : 'Học Toán vừa sức – tiến bộ hơn mỗi ngày' ?></p></div></div>

  <?php if ($done || $installed): ?>
    <div class="card card-pad" data-anim>
      <div class="alert alert-ok"><?= icon('check-circle') ?><span><b><?= $done ? 'Cài đặt thành công!' : 'Hệ thống đã được cài đặt.' ?></b> <?= $done ? 'Cơ sở dữ liệu, bảng và tài khoản đã sẵn sàng.' : 'Muốn cài lại, hãy xóa tệp config/installed.lock rồi tải lại trang này.' ?></span></div>
      <?php if ($done): ?>
        <h2 class="card-title mt-3">Tài khoản quản trị</h2>
        <p class="mt-1">Email: <code><?= e($f['admin_email']) ?></code> · mật khẩu bạn vừa nhập.</p>
        <?php if ($f['demo']): ?>
          <h2 class="card-title mt-3">Tài khoản dùng thử</h2>
          <p class="muted small mt-1">Ở trang đăng nhập có nút <b>đăng nhập nhanh</b> cho từng vai trò. Danh sách đầy đủ và mật khẩu chung nằm trong tệp <code>README.md</code>. Nhớ tắt chế độ dùng thử trong Cài đặt trước khi dùng thật.</p>
        <?php endif; ?>
      <?php endif; ?>
      <div class="row mt-3"><a class="btn btn-primary btn-lg" href="index.php?p=login"><?= icon('arrow-right') ?>Vào trang đăng nhập</a><a class="btn btn-outline btn-lg" href="index.php">Xem trang chủ</a></div>
    </div>
  <?php else: ?>
    <?php if ($error): ?><div class="alert alert-error" role="alert" data-anim><?= icon('alert') ?><span><?= e($error) ?></span></div><div class="mt-2"></div><?php endif; ?>
    <form method="post" class="grid g-main" style="grid-template-columns:minmax(0,1fr) 280px">
      <input type="hidden" name="_csrf" value="<?= e($_SESSION['csrf']) ?>">
      <div class="stack">
        <section class="card card-pad form" data-anim>
          <h2 class="card-title">1. Kết nối MySQL</h2>
          <p class="muted small" style="margin-top:-8px">Mặc định của XAMPP: máy chủ 127.0.0.1, cổng 3306, tài khoản root, mật khẩu để trống.</p>
          <div class="form-row">
            <div class="field"><label for="host">Máy chủ</label><input id="host" type="text" name="host" value="<?= e($f['host']) ?>" required></div>
            <div class="field"><label for="port">Cổng</label><input id="port" type="number" name="port" value="<?= e($f['port']) ?>" required></div>
          </div>
          <div class="form-row">
            <div class="field"><label for="user">Tài khoản MySQL</label><input id="user" type="text" name="user" value="<?= e($f['user']) ?>" required autocomplete="off"></div>
            <div class="field"><label for="pass">Mật khẩu MySQL</label><input id="pass" type="password" name="pass" value="<?= e($f['pass']) ?>" autocomplete="off" placeholder="(để trống nếu không có)"></div>
          </div>
          <div class="field"><label for="name">Tên cơ sở dữ liệu</label><input id="name" type="text" name="name" value="<?= e($f['name']) ?>" required pattern="[A-Za-z0-9_]+"><span class="hint">Sẽ được tạo tự động nếu chưa có.</span></div>
        </section>
        <section class="card card-pad form" data-anim>
          <h2 class="card-title">2. Hệ thống & quản trị viên</h2>
          <div class="field"><label for="site">Tên hệ thống</label><input id="site" type="text" name="site" value="<?= e($f['site']) ?>" maxlength="80"></div>
          <div class="form-row">
            <div class="field"><label for="admin_name">Họ tên quản trị</label><input id="admin_name" type="text" name="admin_name" value="<?= e($f['admin_name']) ?>" required></div>
            <div class="field"><label for="admin_email">Email đăng nhập</label><input id="admin_email" type="email" name="admin_email" value="<?= e($f['admin_email']) ?>" required></div>
          </div>
          <div class="field"><label for="admin_pass">Mật khẩu quản trị</label><div class="input-icon"><?= icon('lock') ?><input id="admin_pass" type="password" name="admin_pass" required minlength="6" autocomplete="new-password" placeholder="Ít nhất 6 ký tự"><button type="button" class="toggle-pass" data-toggle-pass aria-label="Hiện mật khẩu"><?= icon('eye') ?></button></div></div>
          <label class="switch"><input type="checkbox" name="reset" value="1"<?= $f['reset'] ? ' checked' : '' ?>><span class="track"></span><span><b>Xóa dữ liệu cũ và cài lại</b><br><span class="small muted">Chỉ chọn khi muốn làm lại từ đầu với CSDL đã tồn tại.</span></span></label>
        </section>
        <div><button class="btn btn-primary btn-lg" type="submit"<?= $ready ? '' : ' disabled' ?>><?= icon('zap') ?>Cài đặt ngay</button></div>
      </div>
      <aside class="card card-pad" data-anim style="align-self:start">
        <h2 class="card-title">Kiểm tra máy chủ</h2>
        <div class="req mt-2">
          <?php foreach ($checks as $c): ?>
            <div class="<?= $c[1] ? 'ok' : (!empty($c[2]) ? 'muted' : 'bad') ?>"><?= icon($c[1] ? 'check-circle' : (!empty($c[2]) ? 'info' : 'alert')) ?><span><?= e($c[0]) ?></span></div>
          <?php endforeach; ?>
        </div>
        <?php if (!$ready): ?><p class="small mt-2" style="color:var(--red-600)">Hãy khắc phục các mục màu đỏ rồi tải lại trang.</p><?php endif; ?>
      </aside>
    </form>
  <?php endif; ?>
</div>
<div class="toast-stack" id="toasts"></div>
<script src="assets/js/app.js?v=<?= APP_VERSION ?>"></script>
</body>
</html>
