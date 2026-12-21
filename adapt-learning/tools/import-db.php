<?php
/**
 * Nạp csdl_moi_nhat.sql.gz vào MySQL (không cần mysql client).
 * Chạy: php tools/import-db.php
 * CSDL đã có bảng thì bỏ qua để không ghi đè dữ liệu đang chạy.
 */
declare(strict_types=1);

$env = static fn(string $k, string $d = ''): string => (($v = getenv($k)) === false || $v === '') ? $d : $v;

$host = $env('DB_HOST', '127.0.0.1');
$port = (int)$env('DB_PORT', '3306');
$user = $env('DB_USER', 'root');
$pass = $env('DB_PASS');
$name = $env('DB_NAME', 'toan_thich_ung');
$file = dirname(__DIR__) . '/csdl_moi_nhat.sql.gz';

$pdo = new PDO("mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$tables = (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn();
if ($tables > 0) {
    echo "CSDL $name da co $tables bang - bo qua import.\n";
    exit(0);
}
if (!is_file($file)) {
    fwrite(STDERR, "Khong tim thay " . basename($file) . "\n");
    exit(1);
}

echo "Dang import " . basename($file) . " vao $name ...\n";
$fh = gzopen($file, 'rb');
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$pdo->exec('SET NAMES utf8mb4');

$buf = '';
$done = 0;
while (($line = gzgets($fh)) !== false) {
    $trim = trim($line);
    if ($trim === '' || str_starts_with($trim, '--') || str_starts_with($trim, '/*!40')) {
        continue;
    }
    $buf .= $line;
    if (str_ends_with($trim, ';')) {
        $pdo->exec($buf);
        $buf = '';
        $done++;
    }
}
gzclose($fh);
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
echo "Xong: $done lenh.\n";
