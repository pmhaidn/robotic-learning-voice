<?php
/**
 * Hàm tiện ích dùng chung: an toàn dữ liệu, điều hướng, thông báo, tiến độ, tải tệp.
 */
declare(strict_types=1);

/* ---------- Hiển thị an toàn ---------- */

function e($v): string
{
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Máy chủ có bật viết lại đường dẫn (.htaccess + mod_rewrite) không. Khi có, đường dẫn gọn: "practice?skill=3"
 * thay vì "index.php?p=practice&skill=3". Không có (hoặc chạy nền) thì vẫn dùng dạng cũ — dạng cũ luôn dùng được.
 */
function pretty_urls(): bool
{
    static $on = null;
    if ($on !== null) return $on;
    // .htaccess đặt biến HTU_PRETTY (sau khi viết lại, Apache đổi tên thành REDIRECT_HTU_PRETTY); giữ cả tên cũ EDTECH_PRETTY
    foreach (['HTU_PRETTY', 'REDIRECT_HTU_PRETTY', 'REDIRECT_REDIRECT_HTU_PRETTY', 'EDTECH_PRETTY', 'REDIRECT_EDTECH_PRETTY'] as $k) {
        if (!empty($_SERVER[$k]) || getenv($k)) return $on = true;
    }
    if (PHP_SAPI === 'cli') return $on = false;
    // Hosting không chuyển biến môi trường cho PHP: nếu đã từng nhận một yêu cầu dạng gọn (/catalog) thì máy chủ chắc chắn viết lại được
    // → ghi nhớ theo tên miền vào storage/, từ đó mọi liên kết sinh ra ở dạng gọn
    $host = strtolower(preg_replace('/[^a-z0-9.\-]/i', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    $flag = ROOT . '/storage/pretty_' . md5($host) . '.ok';
    if (is_file($flag)) return $on = true;
    $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    if (isset($_GET['p']) && is_string($_GET['p']) && preg_match('~/([a-z0-9_]+)$~', $path, $m) && $m[1] === $_GET['p'] && strcasecmp($m[1], 'index') !== 0) {
        @file_put_contents($flag, date('c'));
        return $on = true;
    }
    return $on = false;
}

/** Đường dẫn trong ứng dụng, luôn tương đối với thư mục gốc của web */
function url(string $page = 'home', array $params = []): string
{
    if (pretty_urls()) {
        $qs = $params ? '?' . http_build_query($params) : '';
        return ($page === 'home' ? './' : $page) . $qs;
    }
    return 'index.php?' . http_build_query(array_merge(['p' => $page], $params));
}

/** Đổi đường dẫn đã lưu dạng cũ (index.php?p=x&…) sang dạng hiện hành, giữ nguyên phần #… */
function app_link(?string $l): string
{
    $l = (string)$l;
    if (!pretty_urls() || !preg_match('~^index\.php\?([^#]*)(#.*)?$~', $l, $m)) return $l;
    parse_str($m[1], $q);
    $p = is_string($q['p'] ?? null) ? $q['p'] : 'home';
    unset($q['p']);
    return url($p, $q) . ($m[2] ?? '');
}

/** Nối thêm tham số vào một đường dẫn đã có: url_q($self) . 'tab=x' */
function url_q(string $u): string
{
    return $u . (str_contains($u, '?') ? '&' : '?');
}

function redirect(string $to): void
{
    // Chống vòng lặp chuyển hướng: chuỗi chuyển hướng liên tiếp (không có trang nào hiện ra ở giữa) tới cùng một đích quá 5 lần
    // thì dừng và báo lỗi, thay vì để trình duyệt báo ERR_TOO_MANY_REDIRECTS. Mỗi trang hiện ra bình thường sẽ xóa chuỗi (xem index.php).
    if (session_status() === PHP_SESSION_ACTIVE && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
        $r = $GLOBALS['RD_PREV'] ?? null;
        $r = $r && $r['to'] === $to && time() - $r['t'] <= 8 ? ['to' => $to, 'n' => $r['n'] + 1, 't' => time()] : ['to' => $to, 'n' => 1, 't' => time()];
        $_SESSION['_rd'] = $r;
        if ($r['n'] > 5) {
            unset($_SESSION['_rd']);
            log_error(new RuntimeException('Vòng lặp chuyển hướng tới ' . $to . ' từ ' . ($_SERVER['REQUEST_URI'] ?? '')));
            http_response_code(500);
            render_error(500, 'Trang này đang tự chuyển hướng lặp lại. Hệ thống đã ghi nhận lỗi, bạn quay lại Tổng quan và thử lại nhé.');
            exit;
        }
    }
    header('Location: ' . $to);
    exit;
}

function back(string $fallback = './'): void
{
    $ref = $_SERVER['HTTP_REFERER'] ?? '';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($ref !== '' && parse_url($ref, PHP_URL_HOST) === parse_url('http://' . $host, PHP_URL_HOST)) {
        redirect($ref);
    }
    redirect($fallback);
}

/** Địa chỉ tuyệt đối tới thư mục ứng dụng (dùng cho Google OAuth) */
function base_url(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443);
    $scheme = $https ? 'https' : 'http';
    $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
    $dir = rtrim($dir, '/');
    $parts = array_map('rawurlencode', array_map('rawurldecode', explode('/', $dir)));
    return $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . implode('/', $parts) . '/';
}

/* ---------- Thông báo nhanh (flash) ---------- */

function flash(string $type, string $msg): void
{
    $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg];
}

function take_flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function old(string $key, string $default = ''): string
{
    return (string)($_SESSION['old'][$key] ?? $default);
}

function keep_old(array $data): void
{
    unset($data['password'], $data['password2'], $data['_csrf']);
    $_SESSION['old'] = $data;
}

function clear_old(): void
{
    unset($_SESSION['old']);
}

/* ---------- CSRF ---------- */

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    $sent = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($sent) || !hash_equals(csrf_token(), $sent)) {
        http_response_code(419);
        if (is_ajax()) {
            json_out(['ok' => false, 'error' => 'Phiên làm việc đã hết hạn, vui lòng tải lại trang.'], 419);
        }
        flash('error', 'Phiên làm việc đã hết hạn, vui lòng thử lại.');
        back();
    }
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function is_ajax(): bool
{
    return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
}

function json_out(array $data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function input(string $key, string $default = ''): string
{
    $v = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

function input_int(string $key, int $default = 0): int
{
    $v = $_POST[$key] ?? $_GET[$key] ?? null;
    return is_numeric($v) ? (int)$v : $default;
}

/* ---------- Cài đặt hệ thống ---------- */

function setting(string $key, string $default = ''): string
{
    if (!isset($GLOBALS['__settings'])) {
        $GLOBALS['__settings'] = [];
        foreach (rows('SELECT skey, svalue FROM settings') as $r) {
            $GLOBALS['__settings'][$r['skey']] = (string)$r['svalue'];
        }
    }
    return $GLOBALS['__settings'][$key] ?? $default;
}

function set_setting(string $key, string $value): void
{
    q('INSERT INTO settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)', [$key, $value]);
    if (isset($GLOBALS['__settings'])) $GLOBALS['__settings'][$key] = $value;
}

/* ---------- Văn bản tiếng Việt ---------- */

function role_label(string $role): string
{
    return [
        'admin'   => 'Quản trị',
        'teacher' => 'Giáo viên',
        'student' => 'Học viên',
        'parent'  => 'Phụ huynh',
    ][$role] ?? $role;
}

function level_label(string $level): string
{
    return ['tieu_hoc' => 'Tiểu học', 'thcs' => 'THCS', 'thpt' => 'THPT', 'dai_hoc' => 'Đại học'][$level] ?? $level;
}

function lesson_type_label(string $type): string
{
    return ['video' => 'Video', 'slide' => 'Slide', 'document' => 'Tài liệu', 'text' => 'Bài đọc', 'quiz' => 'Bài kiểm tra'][$type] ?? $type;
}

function lesson_type_icon(string $type): string
{
    return ['video' => 'play', 'slide' => 'presentation', 'document' => 'file', 'text' => 'text', 'quiz' => 'quiz'][$type] ?? 'file';
}

function initials(string $name): string
{
    $parts = preg_split('/\s+/u', trim($name)) ?: [];
    $parts = array_values(array_filter($parts));
    if (!$parts) {
        return '?';
    }
    $last = mb_substr(end($parts), 0, 1);
    $first = count($parts) > 1 ? mb_substr($parts[count($parts) - 2], 0, 1) : '';
    return mb_strtoupper($first . $last);
}

function avatar(array $u, string $size = ''): string
{
    $color = preg_match('/^#[0-9a-f]{6}$/i', $u['avatar_color'] ?? '') ? $u['avatar_color'] : '#1D3B9A';
    $img = avatar_photo($u);
    if ($img) return '<span class="avatar has-img ' . e($size) . '" style="--av:' . $color . '" aria-hidden="true"><img src="' . e($img) . '" alt="" loading="lazy"></span>';
    return '<span class="avatar ' . e($size) . '" style="--av:' . $color . '" aria-hidden="true">' . e(initials($u['name'] ?? '?')) . '</span>';
}

/** Ảnh đại diện (nếu người dùng đã tải lên). Tra một lần cho cả trang khi dòng dữ liệu không có cột avatar_url. */
function avatar_photo(array $u): ?string
{
    if (array_key_exists('avatar_url', $u)) return $u['avatar_url'] ?: null;
    if (empty($u['id']) || (!isset($u['avatar_color']) && !isset($u['email']))) return null;
    static $map = null;
    if ($map === null) {
        $map = [];
        try { foreach (rows("SELECT id, avatar_url FROM users WHERE avatar_url IS NOT NULL AND avatar_url <> ''") as $r) $map[(int)$r['id']] = $r['avatar_url']; } catch (Throwable $e) {}
    }
    return $map[(int)$u['id']] ?? null;
}

/** Lưu ảnh đại diện: cắt vuông giữa ảnh, thu về 256×256. Trả về đường dẫn tương đối. */
function save_avatar_upload(array $file, int $uid): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) throw new RuntimeException(($file['error'] ?? 4) === UPLOAD_ERR_NO_FILE ? 'Chưa chọn ảnh.' : 'Không tải được ảnh lên, ảnh có thể quá lớn.');
    if ($file['size'] > 8 * 1024 * 1024) throw new RuntimeException('Ảnh lớn hơn 8 MB.');
    if (!function_exists('imagecreatefromstring')) throw new RuntimeException('Máy chủ chưa bật tiện ích xử lý ảnh (gd).');
    $info = @getimagesize($file['tmp_name']);
    if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) throw new RuntimeException('Chỉ nhận ảnh JPG, PNG, WEBP hoặc GIF.');
    $src = @imagecreatefromstring((string)file_get_contents($file['tmp_name']));
    if (!$src) throw new RuntimeException('Không đọc được ảnh.');
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $o = (int)(@exif_read_data($file['tmp_name'])['Orientation'] ?? 1);
        if (in_array($o, [3, 6, 8], true)) $src = imagerotate($src, [3 => 180, 6 => -90, 8 => 90][$o], 0);
    }
    $w = imagesx($src); $h = imagesy($src); $side = min($w, $h);
    $dst = imagecreatetruecolor(256, 256);
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    imagecopyresampled($dst, $src, 0, 0, (int)(($w - $side) / 2), (int)(($h - $side) / 2), 256, 256, $side, $side);
    $dir = ROOT . '/uploads/avatars';
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new RuntimeException('Không tạo được thư mục lưu ảnh.');
    $webp = function_exists('imagewebp');
    $name = 'u' . $uid . '_' . bin2hex(random_bytes(5)) . ($webp ? '.webp' : '.jpg');
    $ok = $webp ? imagewebp($dst, $dir . '/' . $name, 82) : imagejpeg($dst, $dir . '/' . $name, 85);
    imagedestroy($src); imagedestroy($dst);
    if (!$ok) throw new RuntimeException('Không lưu được ảnh.');
    return 'uploads/avatars/' . $name;
}

function time_ago(?string $dt): string
{
    if (!$dt) {
        return '';
    }
    $diff = time() - strtotime($dt);
    if ($diff < 60) return 'Vừa xong';
    if ($diff < 3600) return floor($diff / 60) . ' phút trước';
    if ($diff < 86400) return floor($diff / 3600) . ' giờ trước';
    if ($diff < 172800) return 'Hôm qua';
    if ($diff < 604800) return floor($diff / 86400) . ' ngày trước';
    return date('d/m/Y', strtotime($dt));
}

function vn_date(?string $dt, bool $withTime = false): string
{
    if (!$dt) return '';
    return date($withTime ? 'd/m/Y H:i' : 'd/m/Y', strtotime($dt));
}

function vn_today(): string
{
    $days = ['Chủ nhật', 'Thứ Hai', 'Thứ Ba', 'Thứ Tư', 'Thứ Năm', 'Thứ Sáu', 'Thứ Bảy'];
    return $days[(int)date('w')] . ', ' . date('d/m/Y');
}

function greeting(): string
{
    $h = (int)date('G');
    if ($h < 11) return 'Chào buổi sáng';
    if ($h < 14) return 'Chào buổi trưa';
    if ($h < 18) return 'Chào buổi chiều';
    return 'Chào buổi tối';
}

function first_name(string $name): string
{
    $parts = preg_split('/\s+/u', trim($name)) ?: [$name];
    return (string)end($parts);
}

function num(int|float $n): string
{
    return number_format((float)$n, 0, ',', '.');
}

/** Mã ngẫu nhiên dễ đọc (bỏ ký tự dễ nhầm như 0/O, 1/I) */
function random_code(int $len = 6): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $s = '';
    for ($i = 0; $i < $len; $i++) {
        $s .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $s;
}

function unique_code(string $table, string $col, int $len = 6): string
{
    do {
        $code = random_code($len);
    } while (val("SELECT COUNT(*) FROM $table WHERE $col = ?", [$code]));
    return $code;
}

function avatar_palette(): array
{
    return ['#1D3B9A', '#D8232A', '#1C7C54', '#B7591F', '#6B3FA0', '#0F6E8C', '#9A2A5A', '#3A5A1C'];
}

/**
 * Nội dung bài đọc: chữ thường, an toàn tuyệt đối (escape trước rồi mới định dạng).
 * Hỗ trợ: dòng trống tách đoạn, "## " tiêu đề, "- " gạch đầu dòng, **in đậm**.
 */
function render_text(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", trim($text));
    if ($text === '') return '';
    $slots = [];
    $text = rich_slots($text, $slots);
    // Khối ``` … ``` (đặt tính, bảng chữ thô) giữ nguyên định dạng, đứng thành đoạn riêng
    $text = preg_replace_callback('/```[a-z]*\n?([\s\S]*?)```/u', function ($m) use (&$slots) {
        $slots[] = '<pre class="calc">' . e(rtrim($m[1], "\n")) . '</pre>';
        return "\n\n\u{E000}" . (count($slots) - 1) . "\u{E001}\n\n";
    }, $text);
    // Giữ nguyên công thức (không định dạng *, ** bên trong; công thức $$…$$ nhiều dòng không bị tách đoạn)
    $text = preg_replace_callback('/\$\$[\s\S]+?\$\$|\\\[[\s\S]+?\\\]|\\\([\s\S]+?\\\)|\$[^$\n]+?\$/u', function ($m) use (&$slots) {
        $slots[] = e($m[0]);
        return "\u{E000}" . (count($slots) - 1) . "\u{E001}";
    }, $text);
    $fmt = function (string $s): string {
        $s = e($s);
        $s = preg_replace('/`([^`\n]{1,200})`/u', '<code>$1</code>', $s);
        $s = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $s);
        return preg_replace('/(?<![*\w])\*(?!\s)([^*\n]+?)(?<!\s)\*(?![*\w])/u', '<em>$1</em>', $s);
    };
    $out = [];
    foreach (preg_split("/\n{2,}/", $text) as $block) {
        // Gom các dòng liền nhau cùng kiểu: tiêu đề, gạch đầu dòng, đánh số, đoạn văn
        $groups = [];
        foreach (explode("\n", $block) as $l) {
            $t = preg_match('/^\s*(-{3,}|\*{3,})\s*$/u', $l) ? 'hr' : (preg_match('/^#{2,3}\s+/u', $l) ? 'h' : (preg_match('/^\s*[-•]\s+/u', $l) ? 'ul' : (preg_match('/^\s*\d+[.)]\s+/u', $l) ? 'ol' : 'p')));
            if (!in_array($t, ['h', 'hr'], true) && $groups && end($groups)[0] === $t) $groups[count($groups) - 1][1][] = $l;
            else $groups[] = [$t, [$l]];
        }
        foreach ($groups as [$t, $lines]) {
            if ($t === 'hr') $out[] = '<hr>';
            elseif ($t === 'h') $out[] = '<h3>' . $fmt(preg_replace('/^#{2,3}\s+/u', '', $lines[0])) . '</h3>';
            elseif ($t === 'ul') $out[] = '<ul>' . implode('', array_map(fn($l) => '<li>' . $fmt(preg_replace('/^\s*[-•]\s+/u', '', $l)) . '</li>', $lines)) . '</ul>';
            elseif ($t === 'ol' && count($lines) > 1) $out[] = '<ol>' . implode('', array_map(fn($l) => '<li>' . $fmt(preg_replace('/^\s*\d+[.)]\s+/u', '', $l)) . '</li>', $lines)) . '</ol>';
            else $out[] = '<p>' . implode('<br>', array_map($fmt, $lines)) . '</p>';
        }
    }
    $html = preg_replace("/<p>(\u{E000}\d+\u{E001})<\/p>/u", '$1', implode("\n", $out));
    return nt(rich_fill($html, $slots));
}

/** Nhúng video: YouTube, Google Drive, Google Slides, hoặc tệp mp4 */
function embed_url(?string $url): ?string
{
    $url = trim((string)$url);
    if ($url === '') return null;
    if (preg_match('~(?:youtube\.com/(?:watch\?v=|embed/|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{6,})~', $url, $m)) {
        return 'https://www.youtube-nocookie.com/embed/' . $m[1] . '?rel=0';
    }
    if (preg_match('~docs\.google\.com/presentation/d/([A-Za-z0-9_-]+)~', $url, $m)) {
        return 'https://docs.google.com/presentation/d/' . $m[1] . '/embed?start=false&loop=false';
    }
    if (preg_match('~drive\.google\.com/file/d/([A-Za-z0-9_-]+)~', $url, $m)) {
        return 'https://drive.google.com/file/d/' . $m[1] . '/preview';
    }
    if (preg_match('~^https?://~i', $url)) {
        return $url;
    }
    return null;
}

/* ---------- Tải tệp lên ---------- */

function upload_rules(): array
{
    return [
        'pdf'  => 'application/pdf',
        'pptx' => null, 'ppt' => null, 'docx' => null, 'doc' => null, 'xlsx' => null, 'xls' => null,
        'mp4'  => 'video/mp4', 'webm' => 'video/webm',
        'png'  => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'zip'  => null, 'txt' => 'text/plain',
    ];
}

/**
 * Lưu tệp tải lên vào uploads/<thư mục con>/ với tên ngẫu nhiên.
 * Trả về [đường_dẫn_tương_đối, tên_gốc] hoặc ném lỗi tiếng Việt.
 */
function save_upload(array $file, string $subdir, array $allowExt): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        $map = [
            UPLOAD_ERR_INI_SIZE   => 'Tệp vượt quá dung lượng máy chủ cho phép (upload_max_filesize trong php.ini).',
            UPLOAD_ERR_FORM_SIZE  => 'Tệp quá lớn.',
            UPLOAD_ERR_PARTIAL    => 'Tệp mới tải lên được một phần, vui lòng thử lại.',
            UPLOAD_ERR_NO_FILE    => 'Chưa chọn tệp.',
        ];
        throw new RuntimeException($map[$file['error'] ?? 4] ?? 'Không tải được tệp lên.');
    }
    $orig = basename((string)$file['name']);
    $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowExt, true)) {
        throw new RuntimeException('Định dạng .' . $ext . ' không được hỗ trợ. Cho phép: ' . implode(', ', $allowExt) . '.');
    }
    $maxMb = (int)($GLOBALS['CONFIG']['max_upload_mb'] ?? 200);
    if ($file['size'] > $maxMb * 1024 * 1024) {
        throw new RuntimeException("Tệp lớn hơn {$maxMb} MB.");
    }
    $expect = upload_rules()[$ext] ?? null;
    if ($expect && function_exists('finfo_open')) {
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if ($mime && $mime !== $expect && !($ext === 'mp4' && str_starts_with($mime, 'video/')) && !($ext === 'webm' && str_starts_with($mime, 'audio/'))) {
            throw new RuntimeException('Nội dung tệp không khớp với đuôi .' . $ext . '.');
        }
    }
    $dir = ROOT . '/uploads/' . $subdir . '/' . date('Y/m');
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Không tạo được thư mục lưu tệp. Hãy kiểm tra quyền ghi của thư mục uploads.');
    }
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
        throw new RuntimeException('Không lưu được tệp lên máy chủ.');
    }
    return ['uploads/' . $subdir . '/' . date('Y/m') . '/' . $name, $orig];
}

function delete_upload(?string $path): void
{
    if ($path && str_starts_with($path, 'uploads/') && !str_contains($path, '..')) {
        $full = ROOT . '/' . $path;
        if (is_file($full)) @unlink($full);
    }
}

function file_size_label(?string $path): string
{
    if (!$path || !is_file(ROOT . '/' . $path)) return '';
    $b = filesize(ROOT . '/' . $path);
    if ($b > 1048576) return number_format($b / 1048576, 1, ',', '.') . ' MB';
    return max(1, (int)round($b / 1024)) . ' KB';
}

/* ---------- Thông báo trong hệ thống ---------- */

function notify(array $userIds, string $title, string $body = '', string $link = '', string $kind = 'info'): void
{
    $userIds = array_unique(array_filter(array_map('intval', $userIds)));
    foreach ($userIds as $uid) {
        insert('notifications', [
            'user_id' => $uid, 'kind' => $kind, 'title' => mb_substr($title, 0, 200),
            'body' => mb_substr($body, 0, 500), 'link' => $link,
        ]);
    }
}

/* ---------- Học tập: tiến độ, chuỗi ngày ---------- */

function mark_study_day(int $userId): void
{
    $new = q('INSERT IGNORE INTO study_days (user_id, day) VALUES (?, CURDATE())', [$userId])->rowCount() > 0;
    if ($new && function_exists('award_xp') && val('SELECT role FROM users WHERE id = ?', [$userId]) === 'student') {
        award_xp($userId, 'day', (int)date('Ymd'), streak($userId) >= 7 ? 10 : 5);
    }
}

function streak(int $userId): int
{
    $days = array_column(rows('SELECT day FROM study_days WHERE user_id = ? AND day >= CURDATE() - INTERVAL 400 DAY ORDER BY day DESC', [$userId]), 'day');
    if (!$days) return 0;
    $set = array_flip($days);
    $d = new DateTimeImmutable('today');
    if (!isset($set[$d->format('Y-m-d')])) {
        $d = $d->modify('-1 day');
        if (!isset($set[$d->format('Y-m-d')])) return 0;
    }
    $n = 0;
    while (isset($set[$d->format('Y-m-d')])) {
        $n++;
        $d = $d->modify('-1 day');
    }
    return $n;
}

/** Số bài đã đăng và đã học của một học sinh trong một khóa */
function course_progress(int $courseId, int $userId): array
{
    $r = row(
        "SELECT COUNT(l.id) total, COUNT(lp.completed_at) done
           FROM lessons l JOIN chapters c ON c.id = l.chapter_id
      LEFT JOIN lesson_progress lp ON lp.lesson_id = l.id AND lp.user_id = ? AND lp.completed_at IS NOT NULL
          WHERE c.course_id = ? AND l.status = 'published'",
        [$userId, $courseId]
    );
    $total = (int)$r['total'];
    $done = (int)$r['done'];
    return ['total' => $total, 'done' => $done, 'pct' => $total ? (int)round($done * 100 / $total) : 0];
}

/** Tiến độ của học sinh trong một lớp (gộp mọi khóa được giao) */
function class_progress(int $classId, int $userId): array
{
    $r = row(
        "SELECT COUNT(l.id) total, COUNT(lp.completed_at) done
           FROM class_courses cc
           JOIN courses co ON co.id = cc.course_id AND co.status = 'published'
           JOIN chapters c ON c.course_id = co.id
           JOIN lessons l ON l.chapter_id = c.id AND l.status = 'published'
      LEFT JOIN lesson_progress lp ON lp.lesson_id = l.id AND lp.user_id = ? AND lp.completed_at IS NOT NULL
          WHERE cc.class_id = ?",
        [$userId, $classId]
    );
    $total = (int)$r['total'];
    $done = (int)$r['done'];
    return ['total' => $total, 'done' => $done, 'pct' => $total ? (int)round($done * 100 / $total) : 0];
}

/** Học sinh có quyền xem khóa học này không (qua lớp đã tham gia) */
function student_can_view_course(int $studentId, int $courseId): bool
{
    return (bool)val('SELECT 1 FROM ' . student_courses_sql() . ' x WHERE x.course_id = ? LIMIT 1', [$studentId, $studentId, $courseId]);
}

function can_manage_course(array $user, array $course): bool
{
    return $user['role'] === 'admin' || (int)$course['teacher_id'] === (int)$user['id'];
}

function can_manage_class(array $user, array $class): bool
{
    return $user['role'] === 'admin' || (int)$class['teacher_id'] === (int)$user['id'];
}

function progress_bar(int $pct, string $extra = ''): string
{
    $pct = max(0, min(100, $pct));
    return '<div class="progress ' . e($extra) . '" role="progressbar" aria-valuenow="' . $pct . '" aria-valuemin="0" aria-valuemax="100"><span style="--w:' . $pct . '%"></span></div>';
}

function subject_badge(?array $s): string
{
    if (!$s || empty($s['subject_name'])) return '';
    $c = preg_match('/^#[0-9a-f]{6}$/i', $s['subject_color'] ?? '') ? $s['subject_color'] : '#1D3B9A';
    return '<span class="subject-tag" style="--c:' . $c . '">' . e($s['subject_name']) . '</span>';
}

function subject_tile(?string $icon, ?string $color, string $size = ''): string
{
    $c = preg_match('/^#[0-9a-f]{6}$/i', (string)$color) ? $color : '#1D3B9A';
    return '<span class="subject-tile ' . e($size) . '" style="--c:' . $c . '">' . icon($icon ?: 'book') . '</span>';
}

function empty_state(string $iconName, string $title, string $text = '', string $action = ''): string
{
    return '<div class="empty" data-anim><div class="empty-icon">' . icon($iconName) . '</div><h3>' . e($title) . '</h3>'
        . ($text ? '<p>' . e($text) . '</p>' : '') . $action . '</div>';
}

/** Ghi lỗi ra tệp nhật ký thay vì lộ cho người dùng */
function log_error(Throwable $ex): void
{
    $dir = ROOT . '/storage';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    @file_put_contents($dir . '/error.log', '[' . date('c') . '] ' . $ex->getMessage() . ' @ ' . $ex->getFile() . ':' . $ex->getLine() . "\n", FILE_APPEND);
}

/* ---------- Truy vấn dùng nhiều nơi ---------- */

/** Các lớp học sinh đang tham gia, kèm môn và giáo viên */
function student_classes(int $studentId): array
{
    return rows(
        "SELECT cl.*, s.name subject_name, s.color subject_color, s.icon subject_icon, t.name teacher_name, g.name grade_name
           FROM class_students cs JOIN classes cl ON cl.id = cs.class_id AND cl.status = 'active'
      LEFT JOIN subjects s ON s.id = cl.subject_id LEFT JOIN users t ON t.id = cl.teacher_id LEFT JOIN grades g ON g.id = cl.grade_id
          WHERE cs.student_id = ? ORDER BY cs.joined_at DESC",
        [$studentId]
    );
}

/** Sĩ số, số bài và tiến độ trung bình của một lớp */
function class_stats(int $classId): array
{
    $students = (int)val('SELECT COUNT(*) FROM class_students WHERE class_id = ?', [$classId]);
    $lessonIds = array_column(rows(
        "SELECT l.id FROM class_courses cc JOIN courses co ON co.id = cc.course_id AND co.status = 'published'
           JOIN chapters c ON c.course_id = co.id JOIN lessons l ON l.chapter_id = c.id AND l.status = 'published'
          WHERE cc.class_id = ?",
        [$classId]
    ), 'id');
    $done = 0;
    if ($lessonIds && $students) {
        $done = (int)val(
            'SELECT COUNT(*) FROM lesson_progress lp JOIN class_students cs ON cs.student_id = lp.user_id AND cs.class_id = ?
              WHERE lp.completed_at IS NOT NULL AND lp.lesson_id IN (' . in_list($lessonIds) . ')',
            array_merge([$classId], $lessonIds)
        );
    }
    $total = count($lessonIds);
    return ['students' => $students, 'lessons' => $total, 'avg' => ($students && $total) ? (int)round($done * 100 / ($students * $total)) : 0];
}

/** Bài tiếp theo học sinh nên học */
function next_lesson_for(int $studentId): ?array
{
    $base = "SELECT l.id, l.title, l.type, co.id course_id, co.title course_title, s.color subject_color, s.icon subject_icon, s.name subject_name
               FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id AND co.status = 'published'
          LEFT JOIN subjects s ON s.id = co.subject_id
              WHERE l.status = 'published'
                AND co.id IN (SELECT x.course_id FROM " . student_courses_sql() . " x)
                AND NOT EXISTS (SELECT 1 FROM lesson_progress lp WHERE lp.lesson_id = l.id AND lp.user_id = ? AND lp.completed_at IS NOT NULL)";
    $lastCourse = val(
        'SELECT ch.course_id FROM lesson_progress lp JOIN lessons l ON l.id = lp.lesson_id JOIN chapters ch ON ch.id = l.chapter_id
          WHERE lp.user_id = ? ORDER BY lp.last_view_at DESC LIMIT 1',
        [$studentId]
    );
    // Theo lộ trình của từng khóa: bài nên học tiếp là bài đầu tiên chưa học mà đã mở (không gợi ý bài đang khóa)
    $cids = array_map('intval', array_column(rows('SELECT DISTINCT co.id FROM courses co WHERE co.status = \'published\' AND co.id IN (SELECT x.course_id FROM ' . student_courses_sql() . ' x) ORDER BY co.id', [$studentId, $studentId]), 'id'));
    if ($lastCourse && in_array((int)$lastCourse, $cids, true)) $cids = array_values(array_unique(array_merge([(int)$lastCourse], $cids)));
    foreach ($cids as $cid) {
        $nx = course_path($cid, $studentId)['next'] ?? null;
        if ($nx && ($r = row($base . ' AND l.id = ?', [$studentId, $studentId, $studentId, (int)$nx['id']]))) return $r;
    }
    return null;
}

/** Biểu đồ đường SVG nhỏ gọn, vẽ phía máy chủ */
function line_chart(array $values, array $labels): string
{
    $w = 640; $h = 220; $pl = 34; $pr = 12; $pt = 14; $pb = 28;
    $n = count($values);
    $max = max(1, (int)ceil(max($values ?: [0]) * 1.2));
    $x = fn($i) => $pl + ($n > 1 ? $i * ($w - $pl - $pr) / ($n - 1) : 0);
    $y = fn($v) => $pt + ($h - $pt - $pb) * (1 - $v / $max);
    $pts = [];
    foreach ($values as $i => $v) $pts[] = round($x($i), 1) . ',' . round($y($v), 1);
    $svg = '<svg class="chart" viewBox="0 0 ' . $w . ' ' . $h . '" role="img" aria-label="Biểu đồ hoạt động">';
    $svg .= '<defs><linearGradient id="chartFill" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="#B26B3D" stop-opacity=".18"/><stop offset="1" stop-color="#1D3B9A" stop-opacity="0"/></linearGradient></defs>';
    for ($k = 0; $k <= 4; $k++) {
        $gy = $pt + ($h - $pt - $pb) * $k / 4;
        $svg .= '<line class="grid-line" x1="' . $pl . '" x2="' . ($w - $pr) . '" y1="' . $gy . '" y2="' . $gy . '"/>';
        $svg .= '<text x="' . ($pl - 8) . '" y="' . ($gy + 4) . '" text-anchor="end">' . (int)round($max * (4 - $k) / 4) . '</text>';
    }
    if ($n) {
        $svg .= '<polygon class="area" points="' . $pl . ',' . ($h - $pb) . ' ' . implode(' ', $pts) . ' ' . round($x($n - 1), 1) . ',' . ($h - $pb) . '"/>';
        $svg .= '<polyline class="line" points="' . implode(' ', $pts) . '"/>';
        foreach ($labels as $i => $lb) {
            if ($i % max(1, (int)ceil($n / 6)) === 0 || $i === $n - 1) {
                $svg .= '<text x="' . round($x($i), 1) . '" y="' . ($h - 8) . '" text-anchor="middle">' . e($lb) . '</text>';
            }
        }
        $svg .= '<circle class="dot" cx="' . round($x($n - 1), 1) . '" cy="' . round($y(end($values)), 1) . '" r="5"/>';
    }
    return $svg . '</svg>';
}

/** Học sinh của các lớp được giao một khóa học */
function course_student_ids(int $courseId): array
{
    return array_map('intval', array_column(rows(
        "SELECT cs.student_id FROM class_courses cc JOIN class_students cs ON cs.class_id = cc.class_id
           JOIN classes cl ON cl.id = cc.class_id AND cl.status = 'active' WHERE cc.course_id = ?
         UNION SELECT en.user_id FROM enrollments en WHERE en.course_id = ? AND (en.expires_at IS NULL OR en.expires_at > NOW())",
        [$courseId, $courseId]
    ), 'student_id'));
}

/** Báo cho học sinh khi một bài giảng được đăng (chỉ khi khóa học đã xuất bản) */
function announce_lesson(int $lessonId): void
{
    $l = row("SELECT l.id, l.title, l.type, co.id course_id, co.title course_title, co.status FROM lessons l
                JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id WHERE l.id = ?", [$lessonId]);
    if (!$l || $l['status'] !== 'published') return;
    notify(course_student_ids((int)$l['course_id']), 'Bài giảng mới: ' . $l['title'], $l['course_title'] . ' · ' . lesson_type_label($l['type']), url('lesson', ['id' => $lessonId]), 'lesson');
}


/* ---------- Nội dung có công thức, hình ảnh, đồ thị ---------- */

/**
 * Hiển thị câu hỏi / đáp án / lời giải an toàn: thoát HTML, giữ nguyên công thức LaTeX ($…$, $$…$$, \(…\))
 * để KaTeX vẽ ở trình duyệt; đổi ![mô tả](uploads/…) thành ảnh và [[graph …]] thành đồ thị hàm số.
 */
function rich_text(?string $s, bool $inline = false): string
{
    $s = str_replace(["\r\n", "\r"], "\n", trim((string)$s));
    if ($s === '') return '';
    $slots = [];
    $s = rich_slots($s, $slots);
    $h = rich_md(e($s));
    $h = $inline ? str_replace("\n", ' ', $h) : nl2br($h, false);
    return nt(rich_fill($h, $slots));
}

/** Định dạng nhẹ ngoài công thức: **đậm**, `mã`, *nghiêng* */
function rich_md(string $h): string
{
    $parts = preg_split('/(\$\$.*?\$\$|\$[^$\n]*\$|\\\(.*?\\\)|\\\[.*?\\\])/su', $h, -1, PREG_SPLIT_DELIM_CAPTURE);
    foreach ($parts as $i => &$p) {
        if ($i % 2) continue;
        $p = preg_replace('/`([^`\n]{1,200})`/u', '<code>$1</code>', $p);
        $p = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $p);
        $p = preg_replace('/(?<![*\w])\*(?!\s)([^*\n]+?)(?<!\s)\*(?![*\w])/u', '<em>$1</em>', $p);
    }
    return implode('', $parts);
}

/** Tách đồ thị và ảnh ra chỗ giữ chỗ trước khi thoát HTML */
function rich_slots(string $s, array &$slots): string
{
    $s = preg_replace_callback('/\[\[\s*(?:graph|dothi|đồ thị)\s*:?\s*(.*?)\]\]/isu', function ($m) use (&$slots) {
        $slots[] = '<span class="graph-embed" data-graph="' . e(trim(preg_replace('/\s+/u', ' ', $m[1]))) . '"></span>';
        return "\u{E000}" . (count($slots) - 1) . "\u{E001}";
    }, $s);
    // Nhiều ảnh liền nhau trên một dòng (tranh kể chuyện, thảo luận theo tranh): xếp thành hàng
    $s = preg_replace_callback('/(?:!\[[^\]\n]{0,120}\]\((?:(?:uploads|assets\/img)\/[A-Za-z0-9_\/.\-]+|https:\/\/[^\s)]+)\)[ \t]*){2,}/u', function ($m) use (&$slots) {
        $html = preg_replace_callback('/!\[([^\]\n]{0,120})\]\(([^)\s]+)\)/u', fn($x) => str_contains($x[2], '..') ? '' : '<img class="q-img" src="' . e($x[2]) . '" alt="' . e($x[1] ?: 'Hình minh họa') . '" loading="lazy">', trim($m[0]));
        $slots[] = '<span class="q-imgs">' . preg_replace('/>\s+</u', '><', $html) . '</span>';
        return "\u{E000}" . (count($slots) - 1) . "\u{E001}";
    }, $s);
    $s = preg_replace_callback('/!\[([^\]\n]{0,120})\]\(((?:(?:uploads|assets\/img)\/[A-Za-z0-9_\/.\-]+)|(?:https:\/\/[^\s)]+))\)/u', function ($m) use (&$slots) {
        if (str_contains($m[2], '..')) return $m[0];
        $slots[] = '<img class="q-img" src="' . e($m[2]) . '" alt="' . e($m[1] ?: 'Hình minh họa') . '" loading="lazy">';
        return "\u{E000}" . (count($slots) - 1) . "\u{E001}";
    }, $s);
    // Liên kết tải tài liệu / đường dẫn an toàn [nhãn](assets/docs/... hoặc https://...)
    return preg_replace_callback('/(?<!!)\[([^\]\n]{1,180})\]\(((?:(?:uploads|assets\/docs)\/[A-Za-z0-9_\/.\-]+)|(?:https?:\/\/[^\s)]+))\)/u', function ($m) use (&$slots) {
        if (str_contains($m[2], '..')) return $m[0];
        $isDoc = str_starts_with($m[2], 'assets/docs/') || str_starts_with($m[2], 'uploads/');
        $attr = $isDoc ? ' class="doc-dl" download' : ' target="_blank" rel="noopener"';
        $slots[] = '<a href="' . e($m[2]) . '"' . $attr . '>' . e($m[1]) . '</a>';
        return "\u{E000}" . (count($slots) - 1) . "\u{E001}";
    }, $s);
}

function rich_fill(string $h, array $slots): string
{
    return preg_replace_callback("/\u{E000}(\d+)\u{E001}/u", fn($m) => $slots[(int)$m[1]] ?? '', $h);
}

/** Lưu ảnh dạng dữ liệu nhị phân (ảnh nhúng trong tệp Moodle XML, ảnh dán vào trình soạn) */
function save_image_bytes(string $bytes, string $subdir = 'questions'): ?string
{
    if ($bytes === '' || strlen($bytes) > 8 * 1024 * 1024) return null;
    $info = @getimagesizefromstring($bytes);
    $ext = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp'][$info['mime'] ?? ''] ?? null;
    if (!$ext) return null;
    $dir = ROOT . '/uploads/' . $subdir . '/' . date('Y/m');
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) return null;
    $name = bin2hex(random_bytes(12)) . '.' . $ext;
    if (file_put_contents($dir . '/' . $name, $bytes) === false) return null;
    return 'uploads/' . $subdir . '/' . date('Y/m') . '/' . $name;
}

/** array_is_list cho PHP 8.0 */
function array_is_list_compat(array $a): bool
{
    $i = 0;
    foreach ($a as $k => $_) { if ($k !== $i++) return false; }
    return true;
}

/** Bài có đủ mục "## …" để trình chiếu thành slide */
function lesson_slide_count(?string $content): int
{
    $n = preg_match_all('/^#{2,3}\s+\S/mu', (string)$content);
    return $n >= 2 ? $n + 1 : 0;
}

/** Nút trình chiếu slide cho một bài học */
function slideshow_button(string $target, string $title, string $sub, int $n, string $cls = ''): string
{
    if ($n < 2) return '';
    return '<button type="button" class="slide-cta ' . $cls . '" data-slideshow="' . e($target) . '" data-title="' . e($title) . '" data-sub="' . e($sub) . '">'
        . '<span class="slide-cta-ic">' . icon('presentation') . '</span><span class="grow"><b>Trình chiếu bài giảng</b><small>' . $n . ' slide · bấm ← → để chuyển, F để toàn màn hình</small></span>'
        . '<span class="btn btn-primary btn-sm">' . icon('play-solid') . 'Xem slide</span></button>';
}

/** Nhãn nhỏ trong danh sách bài: có slide / bài kiểm tra gồm trắc nghiệm + tự luận */
function quiz_chips(array $l): string
{
    if (($l['type'] ?? '') === 'quiz') {
        $n = (int)($l['nq'] ?? 0); $es = (int)($l['ness'] ?? 0);
        if (!$n) return '';
        return '<span class="ls-chip q">' . icon('quiz') . ($n - $es) . ' trắc nghiệm' . ($es ? ' + ' . $es . ' tự luận' : '') . '</span>';
    }
    $has = isset($l['slides']) ? (bool)$l['slides'] : lesson_slide_count($l['content'] ?? '') > 0;
    return $has ? '<span class="ls-chip">' . icon('presentation') . 'Slide</span>' : '';
}
