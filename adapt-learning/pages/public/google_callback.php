<?php
/** Google gọi lại sau khi người dùng đồng ý */
$state = $_SESSION['oauth_state'] ?? '';
$purpose = $_SESSION['oauth_purpose'] ?? 'login';
unset($_SESSION['oauth_state'], $_SESSION['oauth_purpose']);
if ($state === '' || !hash_equals($state, (string)($_GET['state'] ?? ''))) {
    flash('error', 'Phiên đăng nhập Google không hợp lệ, vui lòng thử lại.');
    redirect(url($purpose === 'gmail_send' ? 'a_settings' : 'login'));
}
if (!empty($_GET['error']) || empty($_GET['code'])) {
    flash('info', $purpose === 'gmail_send' ? 'Bạn đã hủy kết nối Gmail API.' : 'Bạn đã hủy đăng nhập Google.');
    redirect(url($purpose === 'gmail_send' ? 'a_settings' : 'login'));
}

function google_http(string $url, ?array $post = null, ?string $token = null): array
{
    $ch = curl_init($url);
    $headers = ['Accept: application/json'];
    if ($token) $headers[] = 'Authorization: Bearer ' . $token;
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => $headers]);
    // XAMPP trên Windows thường chưa khai báo bộ chứng chỉ SSL: dùng bộ có sẵn nếu tìm thấy
    if (!ini_get('curl.cainfo')) {
        foreach (['C:/xampp/apache/bin/curl-ca-bundle.crt', 'C:/xampp/php/extras/ssl/cacert.pem', dirname(PHP_BINARY) . '/extras/ssl/cacert.pem'] as $ca) {
            if (is_file($ca)) { curl_setopt($ch, CURLOPT_CAINFO, $ca); break; }
        }
    }
    if ($post !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    }
    $body = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($body === false) {
        throw new RuntimeException('Không kết nối được tới Google: ' . $err . '. Nếu dùng XAMPP, hãy khai báo curl.cainfo trong php.ini.');
    }
    return json_decode((string)$body, true) ?: [];
}

try {
    $tok = google_http('https://oauth2.googleapis.com/token', [
        'code' => $_GET['code'], 'client_id' => setting('google_client_id'), 'client_secret' => setting('google_client_secret'),
        'redirect_uri' => base_url() . 'index.php?p=google_cb', 'grant_type' => 'authorization_code',
    ]);
    if (empty($tok['access_token'])) throw new RuntimeException('Google từ chối: ' . ($tok['error_description'] ?? $tok['error'] ?? 'không rõ lý do'));
    if ($purpose === 'gmail_send') {
        $me = current_user();
        if (!$me || $me['role'] !== 'admin') throw new RuntimeException('Chỉ quản trị viên mới được kết nối Gmail API.');
        $rt = (string)($tok['refresh_token'] ?? '');
        if ($rt === '') throw new RuntimeException('Google chưa trả về refresh_token. Hãy thử bấm kết nối lại và đồng ý quyền gửi email.');
        set_setting('gmail_refresh_token', $rt);
        set_setting('mail_enabled', '1');
        flash('success', 'Đã kết nối gửi email chính chủ qua Gmail API (cổng 443 · hiện đủ Avatar Gmail)!');
        redirect(url('a_settings'));
    }
    $info = google_http('https://openidconnect.googleapis.com/v1/userinfo', null, $tok['access_token']);
    if (empty($info['sub']) || empty($info['email']) || empty($info['email_verified'])) throw new RuntimeException('Tài khoản Google chưa xác minh email.');
} catch (Throwable $ex) {
    log_error($ex);
    flash('error', $ex->getMessage());
    redirect(url('login'));
}

$email = mb_strtolower($info['email']);
$u = row('SELECT * FROM users WHERE google_id = ?', [$info['sub']]) ?: row('SELECT * FROM users WHERE email = ?', [$email]);
if ($u) {
    if ($u['status'] !== 'active') {
        flash('error', 'Tài khoản đang bị khóa. Vui lòng liên hệ quản trị viên.');
        redirect(url('login'));
    }
    if (!$u['google_id']) q('UPDATE users SET google_id = ? WHERE id = ?', [$info['sub'], $u['id']]);
} else {
    $uid = create_user(['name' => $info['name'] ?? strstr($email, '@', true), 'email' => $email, 'google_id' => $info['sub'], 'role' => 'student']);
    notify([$uid], 'Chào mừng bạn đến với ' . site_name() . '!', 'Hãy nhập mã lớp giáo viên gửi để bắt đầu học.', url('classes'), 'success');
    $u = row('SELECT * FROM users WHERE id = ?', [$uid]);
}
login_user($u);
flash('success', greeting() . ', ' . first_name($u['name']) . '!');
redirect(after_login_target());
