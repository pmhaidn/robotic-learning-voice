<?php
// Cấu hình đọc từ biến môi trường (Coolify) để không lưu mật khẩu trong mã nguồn.
$env = static function (string $k, string $d = ''): string {
    $v = getenv($k);
    return ($v === false || $v === '') ? $d : $v;
};

return [
    'db' => [
        'host' => $env('DB_HOST', '127.0.0.1'),
        'port' => (int)$env('DB_PORT', '3306'),
        'user' => $env('DB_USER', 'root'),
        'pass' => $env('DB_PASS', ''),
        'name' => $env('DB_NAME', 'toan_thich_ung'),
    ],
    'debug' => $env('APP_DEBUG', 'false') === 'true',
    'max_upload_mb' => (int)$env('MAX_UPLOAD_MB', '200'),
];
