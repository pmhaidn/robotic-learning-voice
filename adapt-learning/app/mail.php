<?php
/**
 * Gửi email qua SMTP (Gmail, Outlook, máy chủ của trường…) không cần thư viện ngoài.
 * Email được xếp hàng đợi (bảng mail_queue) và gửi dần ở tác vụ nền, trừ email khẩn (đặt lại mật khẩu).
 */
declare(strict_types=1);

function mail_settings(): array
{
    return [
        'enabled'     => setting('mail_enabled', '0') === '1',
        'gmail_token' => setting('gmail_refresh_token'),
        'brevo_key'   => setting('brevo_api_key'),
        'host'        => setting('smtp_host'),
        'port'        => (int)(setting('smtp_port') ?: 587),
        'secure'      => in_array(setting('smtp_secure'), ['tls', 'ssl', 'none'], true) ? setting('smtp_secure') : 'tls',
        'user'        => setting('smtp_user'),
        'pass'        => setting('smtp_pass'),
        'from'        => setting('mail_from') ?: setting('smtp_user'),
        'name'        => setting('mail_from_name') ?: site_name(),
    ];
}

function mail_ready(): bool
{
    $s = mail_settings();
    return $s['enabled'] && ($s['gmail_token'] !== '' || $s['brevo_key'] !== '' || $s['host'] !== '') && filter_var($s['from'], FILTER_VALIDATE_EMAIL);
}

/* ================= Khung email & khối nội dung =================
 * Phong cách: logo ở đầu, lời chào riêng, tiêu đề mục đánh số, danh sách ✅, nút lớn ở giữa,
 * chân thư có logo, khẩu hiệu, nút Zalo/Facebook, địa chỉ, hotline, website, quản lý nhận tin.
 * Logo gắn trực tiếp trong thư (cid) nên vẫn hiện kể cả khi máy chủ chặn tải ảnh từ ngoài. */
const MAIL_FONT = "'Be Vietnam Pro',Segoe UI,Helvetica,Arial,sans-serif";
const MAIL_C = ['navy' => '#1F2537', 'red' => '#D0372D', 'copper' => '#B4703E', 'green' => '#1E7B52', 'amber' => '#9A5A06', 'blue' => '#2457C5', 'ink' => '#353B48', 'muted' => '#5D6575', 'line' => '#E4E7EC'];

/** Tiêu đề mục: "1. Kết quả tuần này" */
function mail_h(string $title, $n = null): string
{
    return '<h2 style="margin:26px 0 10px;font-size:19px;line-height:1.35;color:' . MAIL_C['navy'] . ';font-weight:800">'
        . ($n !== null ? '<span style="color:' . MAIL_C['red'] . '">' . e((string)$n) . '.</span> ' : '') . e($title) . '</h2>';
}

/** Danh sách có dấu ✅ (mỗi mục là HTML đã escape) */
function mail_checks(array $items, string $mark = '✅'): string
{
    $h = '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:6px 0 10px">';
    foreach ($items as $it) $h .= '<tr><td valign="top" style="padding:3px 8px 3px 0;font-size:15px;line-height:1.6">' . $mark . '</td><td style="padding:3px 0;font-size:15px;line-height:1.6;color:' . MAIL_C['ink'] . '">' . $it . '</td></tr>';
    return $h . '</table>';
}

/** Hộp lưu ý: tone amber | blue | green | red */
function mail_note(string $html, string $icon = '⚠️', string $tone = 'amber'): string
{
    $bg = ['amber' => '#FFF6E5', 'blue' => '#EDF2FD', 'green' => '#E8F5EE', 'red' => '#FDEDEC'][$tone] ?? '#FFF6E5';
    $bd = ['amber' => '#F2C46D', 'blue' => '#A9C1F2', 'green' => '#9ED3B5', 'red' => '#F1A7A1'][$tone] ?? '#F2C46D';
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:14px 0"><tr><td style="background:' . $bg . ';border-left:4px solid ' . $bd . ';border-radius:8px;padding:12px 16px;font-size:14.5px;line-height:1.6;color:' . MAIL_C['ink'] . '">' . $icon . ' ' . $html . '</td></tr></table>';
}

/** Ô số liệu: [[giá trị, nhãn, màu?], …] (tối đa 4 ô một hàng) */
function mail_stats(array $cells): string
{
    $w = (int)floor(100 / max(1, count($cells)));
    $h = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:12px 0 6px;border-collapse:separate;border-spacing:6px 0"><tr>';
    foreach ($cells as $c) {
        $col = MAIL_C[$c[2] ?? 'navy'] ?? ($c[2] ?? MAIL_C['navy']);
        $h .= '<td width="' . $w . '%" align="center" style="background:#F6F7F9;border:1px solid #ECEEF2;border-radius:10px;padding:12px 6px">'
            . '<div style="font-size:24px;font-weight:800;line-height:1.1;color:' . $col . '">' . e((string)$c[0]) . '</div>'
            . '<div style="font-size:12.5px;color:' . MAIL_C['muted'] . ';margin-top:4px;line-height:1.35">' . e((string)$c[1]) . '</div></td>';
    }
    return $h . '</tr></table>';
}

/** Bảng 2 cột: [[nhãn, giá trị HTML, màu?], …] */
function mail_rows(array $rows): string
{
    $h = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:8px 0 12px;border-collapse:collapse;font-size:14.5px">';
    foreach ($rows as $r) $h .= '<tr><td style="padding:8px 10px 8px 0;border-bottom:1px solid #EEF0F3;color:' . MAIL_C['muted'] . '">' . $r[0] . '</td><td align="right" style="padding:8px 0;border-bottom:1px solid #EEF0F3;font-weight:700;color:' . (MAIL_C[$r[2] ?? 'navy'] ?? MAIL_C['navy']) . '">' . $r[1] . '</td></tr>';
    return $h . '</table>';
}

/** Nút lớn ở giữa thư. $color: red | navy | green */
function mail_btn(string $text, string $href, string $color = 'red'): string
{
    $bg = ['red' => MAIL_C['red'], 'navy' => MAIL_C['navy'], 'green' => '#2E9E5B', 'copper' => MAIL_C['copper']][$color] ?? MAIL_C['red'];
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:22px 0 8px"><tr><td align="center">'
        . '<a href="' . e(abs_url($href)) . '" style="display:inline-block;background:' . $bg . ';color:#ffffff;text-decoration:none;font-weight:800;font-size:15.5px;letter-spacing:.3px;text-transform:uppercase;padding:15px 34px;border-radius:8px;mso-padding-alt:0">' . e($text) . '</a></td></tr></table>';
}

/** Một dòng học sinh trong thư (tên, nhãn tình trạng, các lý do) */
function mail_person(string $name, string $badge, string $tone, array $lines, string $href = ''): string
{
    $bg = ['red' => '#FDEDEC', 'amber' => '#FFF4E0', 'green' => '#E6F4EC', 'blue' => '#EDF2FD'][$tone] ?? '#F1F3F7';
    $fg = ['red' => '#AE2B22', 'amber' => '#8A5004', 'green' => '#1E7B52', 'blue' => '#2457C5'][$tone] ?? MAIL_C['navy'];
    $n = $href ? '<a href="' . e(abs_url($href)) . '" style="color:' . MAIL_C['navy'] . ';text-decoration:none">' . e($name) . '</a>' : e($name);
    return '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 10px;border:1px solid #ECEEF2;border-radius:10px"><tr><td style="padding:12px 14px">'
        . '<b style="font-size:15.5px;color:' . MAIL_C['navy'] . '">' . $n . '</b> &nbsp;<span style="display:inline-block;background:' . $bg . ';color:' . $fg . ';font-size:12.5px;font-weight:700;padding:2px 10px;border-radius:99px">' . e($badge) . '</span>'
        . ($lines ? '<div style="font-size:13.5px;line-height:1.6;color:' . MAIL_C['muted'] . ';margin-top:6px">• ' . implode('<br>• ', array_map('e', $lines)) . '</div>' : '')
        . '</td></tr></table>';
}

/** Thông tin chân thư (cài trong Quản trị → Cài đặt → Email) */
function mail_brand(): array
{
    $uni = is_uni();
    $phone = setting('contact_phone') ?: '';
    $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';
    return [
        'org'     => setting('mail_org') ?: site_name(),
        'tagline' => setting('mail_tagline') ?: ($uni ? "Dạy học thích ứng dựa trên mô hình hóa người học\nThử nghiệm sư phạm của đề tài luận án" : "Học Toán vừa sức – tiến bộ hơn mỗi ngày\nBài học, bài tập đúng trình độ từng em\nTự lên lớp khi tiến bộ, nhận giấy khen khi hoàn thành"),
        'address' => setting('mail_address') ?: '',
        'phone'   => $phone,
        'email'   => setting('mail_support') ?: '',
        'web'     => setting('site_url') ?: base_url(),
        'zalo'    => setting('mail_zalo') ?: ($digits !== '' ? 'https://zalo.me/' . $digits : ''),
        'fb'      => setting('mail_facebook'),
    ];
}

/** Khung email có thương hiệu. $o: name (lời chào), pre (dòng xem trước trong hộp thư), sign (lời ký) */
function mail_layout(string $title, string $bodyHtml, string $ctaText = '', string $ctaUrl = '', array $o = []): string
{
    $b = mail_brand();
    $site = e(site_name());
    $C = MAIL_C;
    $logo = fn(int $w) => '<img src="cid:edtech-logo" width="' . $w . '" alt="' . $site . '" style="display:block;margin:0 auto;border:0;outline:none;height:auto;max-width:' . $w . 'px;font-size:20px;font-weight:800;color:' . $C['red'] . '">';
    $greet = '';
    if (!empty($o['name']) && !preg_match('~^\s*<p>\s*(Chào|Kính|Thân)~u', $bodyHtml)) {
        $greet = '<p style="margin:0 0 6px;font-style:italic;color:' . $C['muted'] . ';font-size:15px">Thân gửi ' . e((string)$o['name']) . ',</p>';
    }
    $cta = $ctaText && $ctaUrl ? mail_btn($ctaText, $ctaUrl) : '';
    $sign = $o['sign'] ?? ('Trân trọng,<br><b style="color:' . $C['navy'] . '">Đội ngũ ' . $site . '</b>');
    $pre = isset($o['pre']) ? '<div style="display:none;max-height:0;overflow:hidden;opacity:0;color:transparent">' . e((string)$o['pre']) . str_repeat('&#8199;&#65279;', 40) . '</div>' : '';
    $tag = implode('<br>', array_map('e', array_filter(array_map('trim', explode("\n", $b['tagline'])))));
    $btns = '';
    if ($b['zalo']) $btns .= '<td style="padding:4px"><a href="' . e($b['zalo']) . '" style="display:inline-block;background:#0068FF;color:#fff;text-decoration:none;font-weight:700;font-size:14px;padding:11px 20px;border-radius:6px">Nhắn tư vấn qua Zalo</a></td>';
    if ($b['fb'])   $btns .= '<td style="padding:4px"><a href="' . e($b['fb']) . '" style="display:inline-block;background:#3B5998;color:#fff;text-decoration:none;font-weight:700;font-size:14px;padding:11px 20px;border-radius:6px">Trang Facebook</a></td>';
    $web = preg_replace('~^https?://|/$~', '', $b['web']);
    $foot = '<div style="font-weight:700;color:' . $C['ink'] . ';margin-bottom:4px">' . e($b['org']) . '</div>'
        . ($b['address'] ? '<div>' . e($b['address']) . '</div>' : '')
        . ($b['phone'] ? '<div>Hotline / Zalo: <a href="tel:' . e(preg_replace('/[^0-9+]/', '', $b['phone'])) . '" style="color:' . $C['ink'] . ';text-decoration:none;font-weight:700">' . e($b['phone']) . '</a></div>' : '')
        . '<div><a href="' . e($b['web']) . '" style="color:' . $C['ink'] . ';text-decoration:none;font-weight:700">' . e($web) . '</a></div>'
        . ($b['email'] ? '<div><a href="mailto:' . e($b['email']) . '" style="color:#2457C5">' . e($b['email']) . '</a></div>' : '')
        . '<div style="margin-top:10px"><a href="' . e(abs_url(url('profile'))) . '" style="color:' . $C['muted'] . '">Quản lý nhận tin</a></div>';
    return '<!doctype html><html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="x-apple-disable-message-reformatting"><title>' . e($title) . '</title></head>'
        . '<body style="margin:0;padding:0;background:#EEF0F4;font-family:' . MAIL_FONT . ';color:' . $C['ink'] . '">' . $pre
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#EEF0F4"><tr><td align="center" style="padding:24px 10px">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:14px;overflow:hidden;border:1px solid ' . $C['line'] . '">'
        // logo + dải màu thương hiệu
        . '<tr><td align="center" style="padding:26px 24px 18px">' . $logo(170) . '</td></tr>'
        . '<tr><td style="padding:0"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td height="4" style="background:' . $C['red'] . ';font-size:0;line-height:0" width="34%">&nbsp;</td><td height="4" style="background:' . $C['copper'] . ';font-size:0;line-height:0" width="33%">&nbsp;</td><td height="4" style="background:' . $C['navy'] . ';font-size:0;line-height:0" width="33%">&nbsp;</td></tr></table></td></tr>'
        // nội dung
        . '<tr><td style="padding:26px 36px 8px">' . $greet
        . '<h1 style="margin:0 0 14px;font-size:23px;line-height:1.35;color:' . $C['navy'] . ';font-weight:800">' . e($title) . '</h1>'
        . '<div style="font-size:15px;line-height:1.7;color:' . $C['ink'] . '">' . $bodyHtml . '</div>' . $cta
        . '<p style="margin:22px 0 4px;font-size:14.5px;line-height:1.6;color:' . $C['muted'] . '">' . $sign . '</p></td></tr>'
        // chân thư
        . '<tr><td style="padding:24px 24px 26px;border-top:1px solid #EEF0F3;background:#FAFBFC" align="center">'
        . $logo(130)
        . '<div style="margin:10px 0 14px;font-size:13.5px;line-height:1.75;color:#98A0AE">' . $tag . '</div>'
        . ($btns ? '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 auto 14px"><tr>' . $btns . '</tr></table>' : '')
        . '<div style="font-size:13px;line-height:1.8;color:' . $C['muted'] . '">' . $foot . '</div>'
        . '</td></tr></table>'
        . '<div style="max-width:600px;font-size:11.5px;line-height:1.6;color:#98A0AE;padding:12px 10px 0">Email tự động từ ' . $site . '. Bạn nhận được thư này vì có tài khoản trên hệ thống; có thể tắt email thông báo trong mục Hồ sơ.</div>'
        . '</td></tr></table></body></html>';
}

/** Bản xem trước trong trình duyệt (thay ảnh logo gắn kèm bằng đường dẫn thật) */
function mail_preview_html(string $html): string
{
    return str_replace('cid:edtech-logo', 'assets/img/' . (is_uni() ? 'uni/' : '') . 'logo-mail.png', $html);
}

/** Đưa email vào hàng đợi. $urgent = gửi ngay (vd đặt lại mật khẩu). Trả về true nếu đã xếp / đã gửi. */
function queue_mail(string $to, string $toName, string $subject, string $html, bool $urgent = false): bool
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || str_ends_with(strtolower($to), '@demo.edtech.vn') && !setting('mail_demo')) return false;
    $subject = uni_terms($subject); $html = uni_terms($html);
    $id = insert('mail_queue', ['to_email' => $to, 'to_name' => mb_substr($toName, 0, 120), 'subject' => mb_substr($subject, 0, 200), 'html' => $html]);
    // Thư thường: gửi ngay sau khi trả trang (index.php), không phải chờ lượt cron 5 phút
    if (!$urgent) $GLOBALS['MAIL_FLUSH'] = (int)($GLOBALS['MAIL_FLUSH'] ?? 0) + 1;
    if ($urgent && mail_ready()) {
        try { smtp_send(mail_settings(), $to, $toName, $subject, $html); q("UPDATE mail_queue SET status = 'sent', sent_at = NOW(), attempts = attempts + 1 WHERE id = ?", [$id]); }
        catch (Throwable $e) { q("UPDATE mail_queue SET attempts = attempts + 1, error = ? WHERE id = ?", [mb_substr($e->getMessage(), 0, 250), $id]); return false; }
    }
    return true;
}

/** Gửi email cho người dùng nếu họ bật nhận email */
function mail_user(int $userId, string $subject, string $title, string $bodyHtml, string $ctaText = '', string $ctaUrl = '', string $pre = ''): bool
{
    $u = row('SELECT id, name, email, email_notify, status, role FROM users WHERE id = ?', [$userId]);
    if (!$u || !$u['email_notify'] || $u['status'] !== 'active') return false;
    // Bản đại học: thư gửi sinh viên dùng cách gọi theo chức năng (không nêu chữ “AI”)
    if (function_exists('uni_learner_view') && is_uni()) uni_learner_view($u['role'] === 'student');
    try {
        return queue_mail($u['email'], $u['name'], $subject, mail_layout($title, $bodyHtml, $ctaText, $ctaUrl ? abs_url($ctaUrl) : '', ['name' => $u['name'], 'pre' => $pre ?: trim(mb_substr(strip_tags($bodyHtml), 0, 140))]));
    } finally {
        if (function_exists('uni_learner_view') && is_uni()) uni_learner_view(null, true);
    }
}

/** Email chào mừng kèm liên kết tự đặt mật khẩu (hiệu lực 7 ngày) cho tài khoản do trung tâm tạo */
function send_account_mail(int $userId, string $tempPass = '', bool $now = true): bool
{
    $u = row("SELECT id, name, email, role FROM users WHERE id = ? AND status = 'active'", [$userId]);
    if (!$u) return false;
    $token = bin2hex(random_bytes(24));
    insert('password_resets', ['user_id' => $u['id'], 'token_hash' => hash('sha256', $token), 'expires_at' => date('Y-m-d H:i:s', time() + 7 * 86400), 'ip' => 'invite']);
    $body = '<p>Trung tâm đã tạo tài khoản <b>' . e(role_label($u['role'])) . '</b> cho bạn trên hệ thống học trực tuyến <b>' . e(site_name()) . '</b>.</p>'
        . '<table style="font-size:14.5px;margin:6px 0 4px"><tr><td style="color:#586174;padding:3px 14px 3px 0">Tên đăng nhập</td><td><b>' . e($u['email']) . '</b></td></tr>'
        . ($tempPass !== '' ? '<tr><td style="color:#586174;padding:3px 14px 3px 0">Mật khẩu tạm</td><td><b>' . e($tempPass) . '</b></td></tr>' : '') . '</table>'
        . '<p>Bấm nút bên dưới để <b>tự đặt mật khẩu của riêng bạn</b> (liên kết có hiệu lực 7 ngày). Bạn cũng có thể đăng nhập bằng tài khoản Google có cùng email.</p>';
    return queue_mail($u['email'], $u['name'], 'Tài khoản ' . site_name() . ' của bạn đã sẵn sàng', mail_layout('Chào mừng bạn đến với ' . site_name() . '!', $body, 'Đặt mật khẩu và vào học', abs_url(url('reset', ['token' => $token])), ['name' => $u['name'], 'pre' => 'Tài khoản của bạn đã sẵn sàng, đặt mật khẩu để bắt đầu học.']), $now && mail_ready());
}

/** Lỗi gửi email gần nhất (để báo cho quản trị biết vì sao chưa gửi được) */
function mail_last_error(string $to = ''): string
{
    return (string)($to !== '' ? val('SELECT error FROM mail_queue WHERE to_email = ? AND error IS NOT NULL ORDER BY id DESC LIMIT 1', [mb_strtolower($to)]) : val('SELECT error FROM mail_queue WHERE error IS NOT NULL ORDER BY id DESC LIMIT 1'));
}

/** Đường dẫn tuyệt đối (dùng trong email) */
function abs_url(string $relative): string
{
    if (preg_match('~^https?://~', $relative)) return $relative;
    $relative = preg_replace('~^\./~', '', $relative) ?? $relative;
    $base = setting('site_url') ?: base_url();
    return rtrim($base, '/') . '/' . ltrim($relative, '/');
}

/** Gửi dần các email đang chờ */
function process_mail_queue(int $limit = 15): array
{
    if (!mail_ready()) return ['sent' => 0, 'failed' => 0, 'skipped' => true];
    $s = mail_settings();
    $sent = 0; $failed = 0;
    foreach (rows("SELECT * FROM mail_queue WHERE status = 'pending' AND attempts < 4 ORDER BY id LIMIT " . (int)$limit) as $m) {
        try {
            smtp_send($s, $m['to_email'], (string)$m['to_name'], $m['subject'], $m['html']);
            q("UPDATE mail_queue SET status = 'sent', sent_at = NOW(), attempts = attempts + 1, error = NULL WHERE id = ?", [$m['id']]);
            $sent++;
        } catch (Throwable $e) {
            q("UPDATE mail_queue SET attempts = attempts + 1, error = ?, status = IF(attempts + 1 >= 4, 'failed', 'pending') WHERE id = ?", [mb_substr($e->getMessage(), 0, 250), $m['id']]);
            $failed++;
            if (str_contains($e->getMessage(), 'xác thực') || str_contains($e->getMessage(), 'kết nối')) break; // lỗi cấu hình: dừng lượt này
        }
    }
    return ['sent' => $sent, 'failed' => $failed, 'skipped' => false];
}

/* ================= Tạo nội dung MIME RFC-2822 chuẩn (dùng chung cho Gmail API & SMTP) ================= */
function mail_build_mime(array $s, string $to, string $toName, string $subject, string $html, bool $forGmailApi = false): string
{
    $boundary = 'b' . bin2hex(random_bytes(8));
    $enc = fn($t) => '=?UTF-8?B?' . base64_encode($t) . '?=';
    $text = trim(html_entity_decode(strip_tags(preg_replace(['~<a\s[^>]*href="([^"]+)"[^>]*>(.*?)</a>~is', '~<br\s*/?>~i', '~</(p|div|h1|h2|tr|li)>~i'], ['$2: $1', "\n", "\n"], str_replace('</td>', '</td> ', preg_replace(['~<head.*?</head>~is', '~<div style="display:none.*?</div>~is', '~<img[^>]*>~i'], '', $html) ?? $html))), ENT_QUOTES, 'UTF-8'));
    $text = preg_replace('/[ \t\x{2007}\x{FEFF}]+/u', ' ', $text) ?? $text;
    $text = preg_replace('/ *\n */', "\n", $text) ?? $text;
    $text = preg_replace("/\n\s*\n+/", "\n\n", $text);
    $headers = [];
    if (!$forGmailApi) $headers[] = 'Date: ' . date('r');
    $headers[] = 'From: ' . $enc($s['name']) . ' <' . $s['from'] . '>';
    $headers[] = 'Reply-To: ' . $enc($s['name']) . ' <' . $s['from'] . '>';
    $headers[] = 'To: ' . ($toName !== '' ? $enc($toName) . ' ' : '') . '<' . $to . '>';
    $headers[] = 'Subject: ' . $enc($subject);
    if (!$forGmailApi) $headers[] = 'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . (explode('@', $s['from'])[1] ?? 'edtech.local') . '>';
    $headers[] = 'MIME-Version: 1.0';
    if ($forGmailApi) {
        $html = str_replace('cid:edtech-logo', abs_url('assets/img/' . (is_uni() ? 'uni/' : '') . 'logo-mail.png'), $html);
        $alt = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . quoted_printable_encode($text) . "\r\n"
            . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . quoted_printable_encode($html) . "\r\n"
            . "--$boundary--\r\n";
        $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
        return implode("\r\n", $headers) . "\r\n\r\n" . $alt;
    }
    $alt = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text)) . "\r\n"
        . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "\r\n"
        . "--$boundary--\r\n";
    $logo = ROOT . '/assets/img/' . (is_uni() ? 'uni/' : '') . 'logo-mail.png';
    if (str_contains($html, 'cid:edtech-logo') && is_file($logo)) {
        $rel = 'r' . bin2hex(random_bytes(8));
        $headers[] = 'Content-Type: multipart/related; type="multipart/alternative"; boundary="' . $rel . '"';
        return implode("\r\n", $headers) . "\r\n\r\n"
            . "--$rel\r\nContent-Type: multipart/alternative; boundary=\"$boundary\"\r\n\r\n" . $alt . "\r\n"
            . "--$rel\r\nContent-Type: image/png; name=\"logo.png\"\r\nContent-Transfer-Encoding: base64\r\nContent-ID: <edtech-logo>\r\nContent-Disposition: inline; filename=\"logo.png\"\r\n\r\n" . chunk_split(base64_encode((string)file_get_contents($logo))) . "\r\n"
            . "--$rel--\r\n";
    }
    $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
    return implode("\r\n", $headers) . "\r\n\r\n" . $alt;
}

/* ================= Gửi chính chủ qua Gmail REST API (cổng 443 · giữ nguyên Avatar Gmail) ================= */
function gmail_api_send(array $s, string $to, string $toName, string $subject, string $html): void
{
    static $cachedToken = null, $cachedExp = 0;
    if (!$cachedToken || time() >= $cachedExp) {
        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_POSTFIELDS     => http_build_query([
                'client_id'     => setting('google_client_id'),
                'client_secret' => setting('google_client_secret'),
                'refresh_token' => $s['gmail_token'],
                'grant_type'    => 'refresh_token',
            ]),
        ]);
        $tBody = curl_exec($ch);
        $tErr  = curl_error($ch);
        curl_close($ch);
        if ($tBody === false) throw new RuntimeException('Không kết nối được Google OAuth: ' . $tErr);
        $tj = json_decode((string)$tBody, true) ?: [];
        if (empty($tj['access_token'])) {
            throw new RuntimeException('Gmail API hết hạn hoặc bị thu hồi xác thực (' . ($tj['error_description'] ?? $tj['error'] ?? 'lỗi token') . '). Hãy bấm "Kết nối lại Gmail API" trong Cài đặt.');
        }
        $cachedToken = (string)$tj['access_token'];
        $cachedExp   = time() + max(60, (int)($tj['expires_in'] ?? 3000) - 120);
    }
    $raw = rtrim(strtr(base64_encode(mail_build_mime($s, $to, $toName, $subject, $html, true)), '+/', '-_'), '=');
    $ch = curl_init('https://gmail.googleapis.com/gmail/v1/users/me/messages/send');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $cachedToken, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode(['raw' => $raw]),
    ]);
    $body = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false) throw new RuntimeException('Không kết nối được Gmail API: ' . $err);
    if ($code < 200 || $code >= 300) {
        $j = json_decode((string)$body, true);
        $msg = is_array($j) ? (string)($j['error']['message'] ?? $body) : (string)$body;
        throw new RuntimeException('Gmail API báo lỗi (mã ' . $code . '): ' . mb_substr($msg, 0, 180));
    }
}

/* ================= Gửi qua Brevo HTTP API (cổng 443, vượt tường lửa SMTP) ================= */
function brevo_send(array $s, string $to, string $toName, string $subject, string $html): void
{
    $payload = [
        'sender'      => ['name' => $s['name'] ?: site_name(), 'email' => $s['from']],
        'to'          => [['email' => $to, 'name' => $toName !== '' ? $toName : $to]],
        'subject'     => $subject,
        'htmlContent' => str_replace('cid:edtech-logo', abs_url('assets/img/' . (is_uni() ? 'uni/' : '') . 'logo-mail.png'), $html),
    ];
    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => ['accept: application/json', 'content-type: application/json', 'api-key: ' . $s['brevo_key']],
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $body = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false) throw new RuntimeException('Không kết nối được Brevo API: ' . $err);
    if ($code < 200 || $code >= 300) {
        $j = json_decode((string)$body, true);
        $msg = is_array($j) ? (string)($j['message'] ?? $j['code'] ?? $body) : (string)$body;
        throw new RuntimeException('Brevo API từ chối (mã ' . $code . '): ' . mb_substr($msg, 0, 180));
    }
}

/* ================= Máy khách SMTP ================= */
function smtp_send(array $s, string $to, string $toName, string $subject, string $html): void
{
    if (!empty($s['gmail_token'])) { gmail_api_send($s, $to, $toName, $subject, $html); return; }
    if (!empty($s['brevo_key'])) { brevo_send($s, $to, $toName, $subject, $html); return; }
    $connectHost = $s['host'];
    if (!filter_var($connectHost, FILTER_VALIDATE_IP)) {
        $ipv4 = gethostbyname($connectHost);
        if ($ipv4 !== $connectHost && filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $connectHost = $ipv4;
        }
    }
    $remote = ($s['secure'] === 'ssl' ? 'ssl://' : 'tcp://') . $connectHost . ':' . $s['port'];
    $ctx = stream_context_create(['ssl' => smtp_ssl_opts() + ['peer_name' => $s['host']]]);
    $fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) throw new RuntimeException('Không kết nối được máy chủ email ' . $s['host'] . ':' . $s['port'] . ' (' . $errstr . ').');
    stream_set_timeout($fp, 20);
    $read = function () use ($fp): array {
        $data = '';
        while (($line = fgets($fp, 1024)) !== false) { $data .= $line; if (isset($line[3]) && $line[3] === ' ') break; if (strlen($line) < 4) break; }
        return [(int)substr($data, 0, 3), trim($data)];
    };
    $cmd = function (string $c, array $ok, string $label = '') use ($fp, $read): string {
        fwrite($fp, $c . "\r\n");
        [$code, $msg] = $read();
        if (!in_array($code, $ok, true)) {
            if ($label === 'auth' || $code === 535 || $code === 534) {
                throw new RuntimeException('Máy chủ email từ chối xác thực: sai tài khoản hoặc mật khẩu ứng dụng' . ($code ? ' (mã ' . $code . ')' : '') . '. Với Gmail cần bật xác minh 2 bước và dùng "Mật khẩu ứng dụng" 16 ký tự.');
            }
            throw new RuntimeException('Máy chủ email báo lỗi ' . ($code ?: 'mất kết nối') . ' khi gửi ' . strtok($c, ':') . ': ' . mb_substr($msg, 0, 160));
        }
        return $msg;
    };
    try {
        [$code] = $read();
        if ($code !== 220) throw new RuntimeException('Máy chủ email không phản hồi đúng (mã ' . $code . ').');
        $host = gethostname() ?: 'localhost';
        $cmd('EHLO ' . $host, [250]);
        if ($s['secure'] === 'tls') {
            $cmd('STARTTLS', [220]);
            if (!@stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) throw new RuntimeException('Không bật được mã hóa TLS với máy chủ email (kiểm tra chứng chỉ SSL của XAMPP).');
            $cmd('EHLO ' . $host, [250]);
        }
        if ($s['user'] !== '') {
            $cmd('AUTH LOGIN', [334], 'auth');
            $cmd(base64_encode($s['user']), [334], 'auth');
            $cmd(base64_encode($s['pass']), [235], 'auth');
        }
        $cmd('MAIL FROM:<' . $s['from'] . '>', [250]);
        $cmd('RCPT TO:<' . $to . '>', [250, 251]);
        $cmd('DATA', [354]);
        $boundary = 'b' . bin2hex(random_bytes(8));
        $enc = fn($t) => '=?UTF-8?B?' . base64_encode($t) . '?=';
        $text = trim(html_entity_decode(strip_tags(preg_replace(['~<a\s[^>]*href="([^"]+)"[^>]*>(.*?)</a>~is', '~<br\s*/?>~i', '~</(p|div|h1|h2|tr|li)>~i'], ['$2: $1', "\n", "\n"], str_replace('</td>', '</td> ', preg_replace(['~<head.*?</head>~is', '~<div style="display:none.*?</div>~is', '~<img[^>]*>~i'], '', $html) ?? $html))), ENT_QUOTES, 'UTF-8'));
        $text = preg_replace('/[ \t\x{2007}\x{FEFF}]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/ *\n */', "\n", $text) ?? $text;
        $text = preg_replace("/\n\s*\n+/", "\n\n", $text);
        $headers = [
            'Date: ' . date('r'),
            'From: ' . $enc($s['name']) . ' <' . $s['from'] . '>',
            'To: ' . ($toName !== '' ? $enc($toName) . ' ' : '') . '<' . $to . '>',
            'Subject: ' . $enc($subject),
            'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . (explode('@', $s['from'])[1] ?? 'edtech.local') . '>',
            'MIME-Version: 1.0',
        ];
        $alt = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($text)) . "\r\n"
            . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($html)) . "\r\n"
            . "--$boundary--\r\n";
        $logo = ROOT . '/assets/img/' . (is_uni() ? 'uni/' : '') . 'logo-mail.png';
        if (str_contains($html, 'cid:edtech-logo') && is_file($logo)) {
            // Logo gắn trực tiếp trong thư: hiện ngay, không phụ thuộc máy chủ web có cho tải ảnh hay không
            $rel = 'r' . bin2hex(random_bytes(8));
            $headers[] = 'Content-Type: multipart/related; type="multipart/alternative"; boundary="' . $rel . '"';
            $body = implode("\r\n", $headers) . "\r\n\r\n"
                . "--$rel\r\nContent-Type: multipart/alternative; boundary=\"$boundary\"\r\n\r\n" . $alt . "\r\n"
                . "--$rel\r\nContent-Type: image/png; name=\"logo.png\"\r\nContent-Transfer-Encoding: base64\r\nContent-ID: <edtech-logo>\r\nContent-Disposition: inline; filename=\"logo.png\"\r\n\r\n" . chunk_split(base64_encode((string)file_get_contents($logo))) . "\r\n"
                . "--$rel--\r\n";
        } else {
            $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
            $body = implode("\r\n", $headers) . "\r\n\r\n" . $alt;
        }
        fwrite($fp, $body . "\r\n.\r\n");
        [$code, $msg] = $read();
        if ($code !== 250) throw new RuntimeException('Máy chủ email không nhận thư (mã ' . $code . '): ' . mb_substr($msg, 0, 160));
        @fwrite($fp, "QUIT\r\n");
    } finally {
        fclose($fp);
    }
}

function smtp_ssl_opts(): array
{
    $o = ['verify_peer' => true, 'verify_peer_name' => true, 'SNI_enabled' => true];
    if (!ini_get('openssl.cafile')) {
        foreach (['C:/xampp/apache/bin/curl-ca-bundle.crt', 'C:/xampp/php/extras/ssl/cacert.pem', dirname(PHP_BINARY) . '/extras/ssl/cacert.pem'] as $ca) {
            if (is_file($ca)) { $o['cafile'] = $ca; break; }
        }
    }
    return $o;
}
