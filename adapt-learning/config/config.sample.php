<?php
// Mẫu cấu hình. Trình cài đặt (install.php) sẽ tự tạo config.php từ thông tin bạn nhập.
return [
    'db' => ['host' => '127.0.0.1', 'port' => 3306, 'user' => 'root', 'pass' => '', 'name' => 'toan_thich_ung'],
    'debug' => false,          // true: hiện chi tiết lỗi khi đang phát triển
    'max_upload_mb' => 200,    // giới hạn tệp tải lên của ứng dụng (còn phụ thuộc php.ini)
];
