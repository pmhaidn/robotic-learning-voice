<?php
/**
 * Khởi động ứng dụng: cấu hình, phiên đăng nhập, kết nối CSDL, hàm tiện ích.
 */
declare(strict_types=1);

define('ROOT', dirname(__DIR__));
define('APP_VERSION', '2.26.25'); // đổi số này mỗi lần sửa giao diện để trình duyệt tải lại CSS/JS

mb_internal_encoding('UTF-8');
date_default_timezone_set('Asia/Ho_Chi_Minh');

$configFile = ROOT . '/config/config.php';
if (!is_file($configFile)) {
    header('Location: install.php');
    exit;
}
$GLOBALS['CONFIG'] = require $configFile;

if (!empty($GLOBALS['CONFIG']['debug'])) {
    ini_set('display_errors', '1');
    error_reporting(E_ALL);
} else {
    ini_set('display_errors', '0');
}

session_name('edtech_sid');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
]);
session_start();
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(self), microphone=(self), geolocation=()');
}

require ROOT . '/app/db.php';
require ROOT . '/app/helpers.php';
require ROOT . '/app/edition.php';
require ROOT . '/app/icons.php';
require ROOT . '/app/auth.php';
require ROOT . '/app/layout.php';
require ROOT . '/app/ai.php';
require ROOT . '/app/aiteacher.php';
require ROOT . '/app/store.php';
require ROOT . '/app/agent.php';
require ROOT . '/app/docx.php';
require ROOT . '/app/examparse.php';
require ROOT . '/app/annotate.php';
require ROOT . '/app/packs.php';
require ROOT . '/app/quiz.php';
require ROOT . '/app/qsets.php';
require ROOT . '/app/passage.php';
require ROOT . '/app/mastery.php';
require ROOT . '/app/drill.php';
require ROOT . '/app/selfexam.php';
require ROOT . '/app/xlsx.php';
require ROOT . '/app/class_report.php';
require ROOT . '/app/affect.php';
require ROOT . '/app/learner.php';
require ROOT . '/app/live.php';
require ROOT . '/app/care.php';
require ROOT . '/app/behavior.php';
require ROOT . '/app/survey.php';
require ROOT . '/app/student_report.php';
require ROOT . '/app/report_ai.php';
require ROOT . '/app/quiz_ui.php';
require ROOT . '/app/placement.php';
require ROOT . '/app/xp.php';
require ROOT . '/app/exam.php';
require ROOT . '/app/homework.php';
require ROOT . '/app/board.php';
require ROOT . '/app/backup.php';
require ROOT . '/app/mail.php';
require ROOT . '/app/certificate.php';
require ROOT . '/app/adaptive.php';
require ROOT . '/app/lecture.php';
require ROOT . '/app/cron.php';
require ROOT . '/app/migrate.php';
