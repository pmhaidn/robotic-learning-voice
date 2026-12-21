<?php
// Giả lập .htaccess (mod_rewrite) cho máy chủ thử php -S
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$root = $_SERVER['DOCUMENT_ROOT'];
if ($path !== '/' && $path !== '/index.php' && is_file($root . $path)) return false;
$_SERVER['HTU_PRETTY'] = '1';
$_SERVER['SCRIPT_NAME'] = '/index.php';
if (preg_match('~^/([a-z0-9_]+)(?:&(.*))?$~', $path, $m)) {
    if (!empty($m[2])) { parse_str($m[2], $extra); $_GET = $extra + $_GET; }
    $_GET = ['p' => $m[1]] + $_GET;
} elseif ($path !== '/' && $path !== '/index.php') { http_response_code(404); echo 'Not found'; return true; }
chdir($root);
require $root . '/index.php';
