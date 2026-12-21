<?php
/** Bắt đầu đăng nhập Google (OAuth 2.0) */
$cid = setting('google_client_id');
if ($cid === '' || setting('google_client_secret') === '') {
    flash('info', 'Đăng nhập Google chưa được cấu hình.');
    redirect(url('login'));
}
$_SESSION['oauth_state'] = bin2hex(random_bytes(16));
$params = [
    'client_id'     => $cid,
    'redirect_uri'  => base_url() . 'index.php?p=google_cb',
    'response_type' => 'code',
    'scope'         => 'openid email profile',
    'state'         => $_SESSION['oauth_state'],
    'prompt'        => 'select_account',
];
redirect('https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params));
