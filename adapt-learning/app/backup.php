<?php
/**
 * Sao lưu & khôi phục: xuất toàn bộ CSDL ra tệp .sql.gz bằng PHP thuần (không cần mysqldump),
 * kèm tùy chọn nén cả thư mục tệp tải lên thành .zip; tự sao lưu mỗi ngày qua tác vụ nền.
 */
declare(strict_types=1);

function backup_dir(): string
{
    $d = ROOT . '/storage/backups';
    if (!is_dir($d)) @mkdir($d, 0775, true);
    if (!is_file($d . '/.htaccess')) @file_put_contents($d . '/.htaccess', "Require all denied\n");
    return $d;
}

/** Ghi CSDL ra tệp .sql.gz, mỗi câu lệnh một dòng. Trả về đường dẫn tệp. */
function backup_dump_db(string $file): void
{
    $db = db();
    $gz = gzopen($file, 'wb6');
    if (!$gz) throw new RuntimeException('Không tạo được tệp sao lưu. Hãy kiểm tra quyền ghi thư mục storage.');
    $w = fn(string $s) => gzwrite($gz, $s . "\n");
    $w('-- ' . site_name() . ' · sao lưu CSDL · EdTech');
    $w('-- Phiên bản ' . APP_VERSION . ' · CSDL v' . (string)val("SELECT svalue FROM settings WHERE skey = 'db_version'") . ' · ' . date('Y-m-d H:i:s'));
    $w('SET NAMES utf8mb4;');
    $w('SET FOREIGN_KEY_CHECKS = 0;');
    $tables = $db->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
    foreach ($tables as [$t, $type]) {
        if ($type !== 'BASE TABLE') continue;
        $create = $db->query('SHOW CREATE TABLE `' . str_replace('`', '``', $t) . '`')->fetch(PDO::FETCH_NUM)[1];
        $w('DROP TABLE IF EXISTS `' . $t . '`;');
        $w(preg_replace('/\s*\n\s*/', ' ', $create) . ';');
        $cols = null;
        for ($off = 0; ; $off += 500) {
            $rows = $db->query('SELECT * FROM `' . str_replace('`', '``', $t) . '` LIMIT 500 OFFSET ' . $off)->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) break;
            $cols ??= '(`' . implode('`,`', array_keys($rows[0])) . '`)';
            $vals = [];
            foreach ($rows as $r) {
                $vals[] = '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : str_replace(["\n", "\r"], ['\\n', '\\r'], $db->quote((string)$v)), $r)) . ')';
                if (count($vals) >= 100) { $w('INSERT INTO `' . $t . '` ' . $cols . ' VALUES ' . implode(',', $vals) . ';'); $vals = []; }
            }
            if ($vals) $w('INSERT INTO `' . $t . '` ' . $cols . ' VALUES ' . implode(',', $vals) . ';');
            if (count($rows) < 500) break;
        }
    }
    $w('SET FOREIGN_KEY_CHECKS = 1;');
    gzclose($gz);
}

/** Tạo bản sao lưu. $withFiles: nén thêm uploads + bài nộp (cần ZipArchive). Trả về tên tệp. */
function backup_create(bool $withFiles = false, string $kind = 'manual'): string
{
    @set_time_limit(600);
    $dir = backup_dir();
    $stamp = date('Ymd-His');
    $sql = $dir . '/' . ($withFiles ? '.tam-' . bin2hex(random_bytes(4)) : 'csdl-' . $stamp . '-' . $kind) . '.sql.gz';
    backup_dump_db($sql);
    if (!$withFiles) return basename($sql);
    if (!class_exists('ZipArchive')) { @unlink($sql); throw new RuntimeException('Máy chủ chưa bật tiện ích zip của PHP (extension=zip trong php.ini) nên chỉ sao lưu được CSDL.'); }
    $zipFile = $dir . '/day-du-' . $stamp . '-' . $kind . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Không tạo được tệp nén.');
    $zip->addFile($sql, 'csdl.sql.gz');
    foreach (['uploads' => ROOT . '/uploads', 'storage/homework' => ROOT . '/storage/homework', 'storage/board' => ROOT . '/storage/board'] as $prefix => $path) {
        if (!is_dir($path)) continue;
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) if ($f->isFile()) $zip->addFile($f->getPathname(), $prefix . '/' . str_replace('\\', '/', substr($f->getPathname(), strlen($path) + 1)));
    }
    $zip->close();
    @unlink($sql);
    return basename($zipFile);
}

function backup_list(): array
{
    $out = [];
    foreach (glob(backup_dir() . '/*.{gz,zip,sql}', GLOB_BRACE) ?: [] as $f) {
        $n = basename($f);
        $out[] = ['name' => $n, 'size' => filesize($f), 'time' => filemtime($f), 'auto' => str_contains($n, '-auto.'), 'full' => str_ends_with($n, '.zip'), 'pre' => str_contains($n, '-truoc-khoi-phuc.')];
    }
    usort($out, fn($a, $b) => $b['time'] <=> $a['time']);
    return $out;
}

/** Tên tệp hợp lệ trong thư mục sao lưu (chống ../) */
function backup_path(string $name): ?string
{
    if (!preg_match('/^[A-Za-z0-9._-]+\.(sql|sql\.gz|zip)$/', $name)) return null;
    $p = backup_dir() . '/' . $name;
    return is_file($p) ? $p : null;
}

/** Khôi phục từ tệp .sql / .sql.gz / .zip (do hệ thống tạo). Trả về số câu lệnh đã chạy. */
function backup_restore(string $path): int
{
    @set_time_limit(900);
    $tmpDir = null;
    if (str_ends_with($path, '.zip')) {
        if (!class_exists('ZipArchive')) throw new RuntimeException('Máy chủ chưa bật tiện ích zip của PHP.');
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) throw new RuntimeException('Không mở được tệp nén.');
        $tmpDir = ROOT . '/storage/restore-' . bin2hex(random_bytes(4));
        @mkdir($tmpDir, 0775, true);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $n = $zip->getNameIndex($i);
            if (str_contains($n, '..') || !preg_match('#^(csdl\.sql\.gz|uploads/|storage/(homework|board)/)#', $n)) continue;
            if (str_ends_with($n, '/')) continue;
            if (preg_match('/\.(php|phtml|phar|htaccess)$/i', $n)) continue;
            $dest = ($n === 'csdl.sql.gz' ? $tmpDir : ROOT) . '/' . $n;
            @mkdir(dirname($dest), 0775, true);
            copy('zip://' . $path . '#' . $n, $dest);
        }
        $zip->close();
        $path = $tmpDir . '/csdl.sql.gz';
        if (!is_file($path)) throw new RuntimeException('Tệp nén không có dữ liệu CSDL (csdl.sql.gz).');
    }
    $fh = str_ends_with($path, '.gz') ? gzopen($path, 'rb') : fopen($path, 'rb');
    if (!$fh) throw new RuntimeException('Không đọc được tệp sao lưu.');
    $read = str_ends_with($path, '.gz') ? fn() => gzgets($fh) : fn() => fgets($fh);
    $db = db();
    $buf = ''; $n = 0;
    try {
        $db->exec('SET FOREIGN_KEY_CHECKS = 0');
        $first = $read();
        if ($first !== false && str_contains($first, 'EdTech')) {
            // Bản sao lưu của hệ thống: xóa sạch bảng hiện có để dữ liệu khớp đúng bản sao lưu
            foreach ($db->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM) as [$t]) $db->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $t) . '`');
        } elseif ($first !== false && !str_starts_with(ltrim($first), '--')) {
            $buf = rtrim($first, "\r\n");
            if (str_ends_with(rtrim($buf), ';')) { $db->exec($buf); $buf = ''; $n++; }
        }
        while (($line = $read()) !== false) {
            $t = rtrim($line, "\r\n");
            if ($buf === '' && (trim($t) === '' || str_starts_with(ltrim($t), '--') || str_starts_with(ltrim($t), '#'))) continue;
            $buf .= ($buf === '' ? '' : "\n") . $t;
            if (str_ends_with(rtrim($t), ';')) {
                $db->exec($buf);
                $buf = '';
                $n++;
            }
        }
        if (trim($buf) !== '') { $db->exec($buf); $n++; }
        $db->exec('SET FOREIGN_KEY_CHECKS = 1');
    } finally {
        str_ends_with($path, '.gz') ? gzclose($fh) : fclose($fh);
        if ($tmpDir) { @unlink($tmpDir . '/csdl.sql.gz'); @rmdir($tmpDir); }
    }
    if ($n < 3) throw new RuntimeException('Tệp không chứa dữ liệu hợp lệ.');
    return $n;
}

/** Xóa bản tự động cũ hơn $days ngày */
function backup_prune(int $days): int
{
    $n = 0;
    foreach (backup_list() as $b) if (($b['auto'] || $b['pre']) && $b['time'] < time() - $days * 86400) { @unlink(backup_dir() . '/' . $b['name']); $n++; }
    return $n;
}

/** Gọi từ tác vụ nền: mỗi ngày một bản (sau 1 giờ sáng) */
function backup_auto_tick(): ?string
{
    if (setting('backup_auto', '1') !== '1' || (int)date('G') < 1 || setting('backup_day') === date('Y-m-d')) return null;
    set_setting('backup_day', date('Y-m-d'));
    $name = backup_create(setting('backup_files') === '1' && class_exists('ZipArchive'), 'auto');
    backup_prune(max(1, (int)(setting('backup_keep') ?: 7)));
    return $name;
}

function size_label(int $b): string
{
    return $b >= 1073741824 ? number_format($b / 1073741824, 2, ',', '.') . ' GB' : ($b >= 1048576 ? number_format($b / 1048576, 1, ',', '.') . ' MB' : max(1, (int)round($b / 1024)) . ' KB');
}

function ini_bytes(string $v): int
{
    $v = trim($v);
    $n = (int)$v;
    return match (strtolower(substr($v, -1))) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n };
}

/** Kiểm tra môi trường máy chủ: [mục, trạng thái ok|warn|bad, chi tiết, cách sửa] */
function system_checks(): array
{
    $c = [];
    $add = function (string $group, string $name, string $st, string $detail, string $fix = '') use (&$c) { $c[] = compact('group', 'name', 'st', 'detail', 'fix'); };
    $add('PHP', 'Phiên bản PHP', version_compare(PHP_VERSION, '8.0.0', '>=') ? 'ok' : 'bad', PHP_VERSION, 'Cần PHP 8.0 trở lên.');
    foreach (['pdo_mysql' => 'Kết nối MySQL', 'mbstring' => 'Xử lý tiếng Việt', 'openssl' => 'Gửi email, đăng nhập Google', 'curl' => 'Gọi AI, đăng nhập Google', 'fileinfo' => 'Kiểm tra tệp tải lên', 'zip' => 'Đọc Excel/Word, sao lưu đầy đủ', 'gd' => 'Xử lý ảnh', 'zlib' => 'Nén bản sao lưu'] as $ext => $why)
        $add('PHP', 'Tiện ích ' . $ext, extension_loaded($ext) ? 'ok' : (in_array($ext, ['pdo_mysql', 'mbstring', 'zlib'], true) ? 'bad' : 'warn'), extension_loaded($ext) ? 'Đã bật · ' . $why : 'Chưa bật · ' . $why, 'Mở php.ini, bỏ dấu ; trước dòng extension=' . $ext . ' rồi khởi động lại Apache.');
    $up = ini_bytes((string)ini_get('upload_max_filesize')); $post = ini_bytes((string)ini_get('post_max_size'));
    $add('PHP', 'Dung lượng tải lên', $up >= 50 * 1048576 && $post >= 50 * 1048576 ? 'ok' : 'warn', 'upload_max_filesize = ' . ini_get('upload_max_filesize') . ' · post_max_size = ' . ini_get('post_max_size'), 'Video bài giảng cần lớn: đặt upload_max_filesize = 200M và post_max_size = 210M trong php.ini.');
    $mem = ini_bytes((string)ini_get('memory_limit'));
    $add('PHP', 'Bộ nhớ', $mem === -1 || $mem >= 128 * 1048576 ? 'ok' : 'warn', 'memory_limit = ' . ini_get('memory_limit'), 'Đặt memory_limit = 256M.');
    foreach (['uploads' => 'Tệp bài giảng, ảnh câu hỏi', 'storage' => 'Bài nộp, sao lưu, nhật ký', 'config' => 'Tệp cấu hình'] as $d => $why)
        $add('Thư mục', $d . '/', is_writable(ROOT . '/' . $d) ? 'ok' : 'bad', (is_writable(ROOT . '/' . $d) ? 'Ghi được' : 'Không ghi được') . ' · ' . $why, 'Cấp quyền ghi cho thư mục (chmod 775 hoặc chọn Permissions trong cPanel).');
    $free = @disk_free_space(ROOT);
    if ($free !== false) $add('Thư mục', 'Dung lượng ổ đĩa trống', $free > 2 * 1073741824 ? 'ok' : ($free > 300 * 1048576 ? 'warn' : 'bad'), size_label((int)$free), 'Xóa bớt bản sao lưu cũ hoặc nâng gói hosting.');
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $local = preg_match('/^(localhost|127\.|192\.168\.|10\.)/', $host);
    $add('Trang web', 'HTTPS (ổ khóa bảo mật)', $https ? 'ok' : ($local ? 'warn' : 'bad'), $https ? 'Đang dùng HTTPS' : ($local ? 'Đang chạy trên máy nội bộ (chưa cần)' : 'Chưa có HTTPS'), 'Bật chứng chỉ SSL miễn phí (Let\'s Encrypt / AutoSSL trong cPanel). Đăng nhập Google bắt buộc HTTPS khi lên mạng.');
    $add('Trang web', 'Địa chỉ trang web (dùng trong email)', setting('site_url') ? 'ok' : 'warn', setting('site_url') ?: 'Chưa đặt', 'Vào Cài đặt → Email, điền địa chỉ thật, ví dụ https://hoclieu.truong.edu.vn/');
    $add('Trang web', 'Chế độ gỡ lỗi', empty($GLOBALS['CONFIG']['debug']) ? 'ok' : 'warn', empty($GLOBALS['CONFIG']['debug']) ? 'Đang tắt (an toàn)' : 'Đang bật', 'Mở config/config.php, đặt \'debug\' => false trước khi đưa lên mạng.');
    $add('Trang web', 'Tệp cài đặt install.php', is_file(ROOT . '/config/installed.lock') ? 'ok' : 'warn', is_file(ROOT . '/config/installed.lock') ? 'Đã khóa sau khi cài' : 'Chưa khóa', 'Không xóa tệp config/installed.lock.');
    $last = (int)setting('cron_last', '0'); $ext = (int)setting('cron_external', '0');
    $add('Tác vụ nền', 'Nhắc học, gửi email, sao lưu tự động', $last > time() - 86400 ? 'ok' : 'warn', $last ? 'Chạy lần cuối ' . time_ago(date('Y-m-d H:i:s', $last)) . ($ext > time() - 7200 ? ' · qua lịch hệ thống (cron)' : ' · nhờ lượt truy cập web') : 'Chưa chạy lần nào', 'Web tự chạy khi có người truy cập; muốn chạy đúng giờ thì đặt lịch gọi cron.php mỗi 10 phút.');
    $add('Dịch vụ', 'Gửi email', mail_ready() ? 'ok' : 'warn', mail_ready() ? 'Đã cấu hình' : 'Chưa bật', 'Vào Cài đặt → Email & nhắc học.');
    $nAi = count(ai_pool());
    $add('Dịch vụ', 'Trợ lý AI', ai_ready() ? ($nAi > 1 ? 'ok' : 'warn') : 'warn', ai_ready() ? 'Đang hoạt động · ' . $nAi . ' nguồn AI' : 'Chưa bật', ai_ready() ? 'Nên thêm ít nhất 2 khóa AI để tự chuyển khi một khóa hết lượt miễn phí (Quản trị → Nguồn AI).' : 'Vào Quản trị → Nguồn AI, dán khóa API Gemini.');
    $add('Dịch vụ', 'Đăng nhập bằng Google', setting('google_client_id') && setting('google_client_secret') ? 'ok' : 'warn', setting('google_client_id') ? 'Đã cấu hình' : 'Chưa cấu hình', 'Vào Cài đặt → Đăng nhập bằng Google.');
    if (function_exists('sell_on') && sell_on()) {
        $bankOk = setting('bank_bin') !== '' && setting('bank_account') !== '' && setting('bank_holder') !== '';
        $add('Dịch vụ', 'Nhận tiền chuyển khoản (mã QR)', $bankOk ? 'ok' : 'bad', $bankOk ? 'Đã có tài khoản nhận tiền' : 'Đang bán khóa học nhưng chưa nhập tài khoản ngân hàng', 'Quản trị → Bán hàng & doanh thu → tab Thanh toán: chọn ngân hàng, nhập số tài khoản, tên chủ tài khoản.');
        $add('Dịch vụ', 'Tự xác nhận đã nhận tiền', setting('pay_hook_last') ? 'ok' : 'warn', setting('pay_hook_last') ? 'Đã nhận tín hiệu từ ngân hàng' : 'Chưa kết nối (đang xác nhận tay)', 'Đăng ký SePay hoặc Casso, dán địa chỉ webhook ở tab Thanh toán để đơn tự mở khóa khi khách chuyển khoản.');
    } else {
        $add('Dịch vụ', 'Bán khóa học', 'ok', 'Đang tắt — mọi khóa học miễn phí', 'Bật khi cần ở Quản trị → Bán hàng & doanh thu.');
    }
    $nDemo = (int)val("SELECT COUNT(*) FROM users WHERE email LIKE '%@demo.edtech.vn'");
    $add('Dữ liệu', 'Dữ liệu dùng thử', $nDemo ? 'warn' : 'ok', $nDemo ? 'Còn ' . $nDemo . ' tài khoản mẫu' : 'Đã dọn sạch, không còn đăng nhập nhanh', 'Đăng nhập bằng tài khoản quản trị thật để hệ thống tự dọn.');
    $defAdmin = (int)val("SELECT COUNT(*) FROM users WHERE role = 'admin' AND email IN ('admin@edtech.vn', 'admin@example.com')");
    $add('Trang web', 'Email tài khoản quản trị', $defAdmin ? 'warn' : 'ok', $defAdmin ? 'Đang dùng email mặc định khi cài' : 'Đã dùng email thật', 'Vào Hồ sơ, đổi sang email thật của trung tâm để nhận được thư quên mật khẩu.');
    $nCourse = (int)val("SELECT COUNT(*) FROM courses WHERE listed = 1 AND status = 'published'");
    $add('Dữ liệu', 'Khóa học công khai', $nCourse ? 'ok' : 'warn', $nCourse . ' khóa học', 'Tạo khóa học và bật "Hiện trên trang khóa học công khai".');
    $bk = backup_list();
    $add('Dữ liệu', 'Sao lưu gần nhất', $bk && $bk[0]['time'] > time() - 2 * 86400 ? 'ok' : 'warn', $bk ? date('d/m/Y H:i', $bk[0]['time']) . ' · ' . size_label($bk[0]['size']) : 'Chưa có bản sao lưu', 'Bấm "Sao lưu ngay" và bật sao lưu tự động.');
    return $c;
}
