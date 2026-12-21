<?php
/**
 * Đăng nhập, phiên làm việc và phân quyền theo vai trò.
 */
declare(strict_types=1);

function current_user(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    $id = (int)($_SESSION['uid'] ?? 0);
    $user = $id ? row('SELECT * FROM users WHERE id = ? AND status = "active"', [$id]) : null;
    if ($id && !$user) {
        unset($_SESSION['uid']);
    }
    return $user;
}

function login_user(array $u): void
{
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    q('UPDATE users SET last_login_at = NOW() WHERE id = ?', [$u['id']]);
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'] ?? '', (bool)$p['secure'], (bool)$p['httponly']);
    }
    session_destroy();
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && is_string($_GET['p'] ?? null)) $_SESSION['after_login'] = url($_GET['p'], array_diff_key($_GET, ['p' => 1]));
        flash('info', 'Vui lòng đăng nhập để tiếp tục.');
        redirect(url('login'));
    }
    return $u;
}

function require_role(string ...$roles): array
{
    $u = require_login();
    if (!in_array($u['role'], $roles, true)) {
        http_response_code(403);
        render_error(403, 'Bạn không có quyền truy cập trang này.');
        exit;
    }
    return $u;
}

/** Sau khi đăng nhập, quay lại trang đang xem nếu đó là trang trong ứng dụng */
function after_login_target(): string
{
    $t = $_SESSION['after_login'] ?? '';
    unset($_SESSION['after_login']);
    if (is_string($t) && preg_match('~^(index\.php\?p=)?[a-z_]+([?&]|$)~', $t) && !preg_match('~(^|=)(login|logout)\b~', $t) && !str_contains($t, '://')) return $t;
    return url('dashboard');
}

/** Chống dò mật khẩu: tối đa 8 lần sai trong 10 phút cho mỗi phiên */
function login_throttled(): bool
{
    $a = array_filter($_SESSION['login_fail'] ?? [], fn($t) => $t > time() - 600);
    $_SESSION['login_fail'] = $a;
    return count($a) >= 8;
}

function login_failed(): void
{
    $_SESSION['login_fail'][] = time();
}

function create_user(array $d): int
{
    $palette = avatar_palette();
    return insert('users', [
        'name'          => $d['name'],
        'email'         => mb_strtolower($d['email']),
        'password_hash' => isset($d['password']) && $d['password'] !== '' ? password_hash($d['password'], PASSWORD_DEFAULT) : null,
        'google_id'     => $d['google_id'] ?? null,
        'role'          => $d['role'] ?? 'student',
        'grade_id'      => $d['grade_id'] ?? null,
        'phone'         => $d['phone'] ?? null,
        'avatar_color'  => $palette[array_rand($palette)],
        'link_code'     => ($d['role'] ?? 'student') === 'student' ? unique_code('users', 'link_code', 8) : null,
    ]);
}
