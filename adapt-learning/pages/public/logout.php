<?php
/** Đăng xuất (chỉ nhận POST để tránh bị đăng xuất bởi đường link lạ) */
if (is_post()) {
    verify_csrf();
    logout_user();
    session_start();
    flash('success', 'Bạn đã đăng xuất. Hẹn gặp lại!');
}
redirect(url('login'));
