<?php
/**
 * Chạy tác vụ nền: gửi email, nhắc học, báo cáo tuần.
 * Cách 1 (khuyên dùng) – Task Scheduler của Windows, mỗi 10 phút:
 *     C:\xampp\php\php.exe "C:\xampp\htdocs\HỌC TẬP THÍCH ỨNG\cron.php"
 * Cách 2 – gọi qua web: index của trang + cron.php?key=<mã trong Cài đặt → Email>
 */
declare(strict_types=1);
$cli = PHP_SAPI === 'cli';
if ($cli) { $_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost'; $_SERVER['SCRIPT_NAME'] = $_SERVER['SCRIPT_NAME'] ?? '/cron.php'; }
require __DIR__ . '/app/bootstrap.php';
if (!$cli && (!hash_equals(setting('cron_key', 'x' . random_bytes(8)), (string)($_GET['key'] ?? '')))) { http_response_code(403); exit('Forbidden'); }
db();
run_migrations();
set_setting('cron_external', (string)time());
$log = cron_tick(true, isset($_GET['remind']) || in_array('--remind', $argv ?? [], true));
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['ok' => true, 'time' => date('c'), 'log' => $log], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
