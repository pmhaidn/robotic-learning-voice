<?php
/**
 * Webhook biến động số dư ngân hàng (SePay / Casso / dịch vụ tương tự).
 * Cấu hình ở dịch vụ: URL = <địa chỉ web>/index.php?p=pay_hook, khóa xác thực = "Khóa webhook" trong Quản trị → Bán hàng → Cài đặt thanh toán.
 * Header được chấp nhận: "Authorization: Apikey <khóa>", "Authorization: Bearer <khóa>", "Secure-Token: <khóa>" (Casso) hoặc ?key=<khóa>.
 */
header('Content-Type: application/json; charset=utf-8');
$key = setting('pay_hook_key');
if ($key === '' || $_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code($key === '' ? 503 : 405); echo json_encode(['success' => false, 'error' => $key === '' ? 'webhook_disabled' : 'post_only']); exit; }
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
$given = trim((string)preg_replace('/^(Apikey|Bearer)\s+/i', '', $auth));
if ($given === '') $given = (string)($_SERVER['HTTP_SECURE_TOKEN'] ?? ($_GET['key'] ?? ''));
if (!hash_equals($key, $given)) { http_response_code(401); echo json_encode(['success' => false, 'error' => 'unauthorized']); exit; }
$payload = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($payload)) { http_response_code(400); echo json_encode(['success' => false, 'error' => 'bad_json']); exit; }
$res = pay_hook_process($payload);
set_setting('pay_hook_last', date('Y-m-d H:i:s'));
echo json_encode(['success' => true, 'results' => $res], JSON_UNESCAPED_UNICODE);
exit;
