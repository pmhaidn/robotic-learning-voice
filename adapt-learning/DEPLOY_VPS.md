# Hướng dẫn Deploy `Toán Thích Ứng` lên VPS

Phiên bản hiện tại: **v2.26.25** (Đủ 12 lớp Toán 1–12 chuẩn SGK Kết nối tri thức GDPT 2018 + Khóa Bồi dưỡng Giảng viên AI Agent + 12 slide tương tác/bài + 65 lớp phân hóa tự động).

## 1. Yêu cầu môi trường VPS
- **PHP:** `8.1` trở lên (khuyên dùng PHP `8.2` hoặc `8.3`).
- **PHP Extensions cần bật:** `pdo_mysql`, `mbstring`, `curl`, `zip`, `gd`, `json`, `fileinfo`, `openssl`.
- **Database:** MySQL `8.0+` hoặc MariaDB `10.5+` (charset `utf8mb4_unicode_ci`).
- **Web server:** Nginx hoặc Apache (có bật `mod_rewrite`).
- **Khuyến nghị `php.ini`:** `upload_max_filesize = 64M`, `post_max_size = 64M`, `max_execution_time = 300`, `memory_limit = 256M`.

## 2. Cấu hình nhanh trong 3 bước

### Bước 1: Tạo database & cấu hình kết nối
```bash
cp config/config.sample.php config/config.php
```
Sửa thông tin kết nối MySQL (`host`, `database`, `username`, `password`) và `base_url` trong `config/config.php`.

### Bước 2: Import cơ sở dữ liệu (nếu có file `.sql.gz` gửi kèm)
```bash
gunzip < csdl_moi_nhat.sql.gz | mysql -u <db_user> -p <db_name>
```
*(Nếu cài mới trắng tinh không import dump cũ: bỏ qua bước này, mở trình duyệt vào `https://domain-cua-ban/install.php` để hệ thống tự cài bảng và tự nạp đủ 13 khóa học trong `database/content/`).*

### Bước 3: Phân quyền thư mục ghi
```bash
mkdir -p uploads/tts storage/backups storage/logs
chown -R www-data:www-data uploads storage config
chmod -R 775 uploads storage
```

## 3. Cấu hình Rewrite (Nginx)
```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}

location ~ ^/(config|storage|database|app)/ {
    deny all;
}
```
*(Nếu dùng Apache, file `.htaccess` đã được cấu hình sẵn trong thư mục gốc).*
