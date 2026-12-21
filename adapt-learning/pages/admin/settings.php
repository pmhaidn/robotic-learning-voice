<?php
/** Quản trị: cài đặt hệ thống */
$u = require_role('admin');
/* Gửi email thử / chạy tác vụ nền ngay */
if (is_post() && in_array(input('action'), ['mail_test', 'cron_now'], true)) {
    verify_csrf();
    if (input('action') === 'cron_now') {
        $log = cron_tick(true, isset($_POST['remind']));
        $m = $log['mail'] ?? [];
        json_out(['ok' => true, 'msg' => 'Đã chạy tác vụ nền. Email gửi: ' . (int)($m['sent'] ?? 0) . ', lỗi: ' . (int)($m['failed'] ?? 0) . (!empty($m['skipped']) ? ' (email chưa bật)' : '') . (isset($log['remind']) ? ' · Nhắc học: ' . array_sum($log['remind']) . ' em' : '')]);
    }
    if (!mail_ready()) json_out(['ok' => false, 'error' => 'Hãy bật gửi email, nhập máy chủ SMTP và email gửi đi rồi bấm Lưu cài đặt trước.']);
    $to = trim(input('to'));
    if ($to !== '' && !filter_var($to, FILTER_VALIDATE_EMAIL)) json_out(['ok' => false, 'error' => 'Địa chỉ email nhận thư không hợp lệ.']);
    $toEmail = $to !== '' ? $to : $u['email'];
    try {
        smtp_send(mail_settings(), $toEmail, $to !== '' ? $to : $u['name'], 'Email thử từ ' . site_name(), mail_layout('Gửi email thành công!', '<p>Nếu bạn đọc được thư này, hệ thống đã gửi được email tới học sinh, giáo viên và phụ huynh.</p>', 'Mở ' . site_name(), abs_url(url('dashboard'))));
        json_out(['ok' => true, 'msg' => 'Đã gửi email thử tới ' . $toEmail . '. Hãy kiểm tra hộp thư (cả mục Spam).']);
    } catch (Throwable $e) {
        json_out(['ok' => false, 'error' => $e->getMessage()]);
    }
}

/* Xem trước mẫu email trong trình duyệt */
if (isset($_GET['mail_preview'])) {
    $demo = '<p>Đây là mẫu email hệ thống gửi cho học sinh, phụ huynh và giáo viên. Nội dung bên dưới chỉ để xem thử giao diện.</p>'
        . mail_h('Kết quả tuần này', 1)
        . mail_stats([['5/7', 'ngày học', 'green'], ['12', 'bài hoàn thành'], ['86%', 'điểm trung bình', 'red']])
        . mail_checks(['Hoàn thành <b>12 bài học</b> và <b>3 bài kiểm tra</b>', 'Giữ chuỗi <b>9 ngày</b> học liên tục', 'Tiến bộ rõ ở chủ điểm <b>Phân số</b>'])
        . mail_h('Cần chú ý', 2)
        . mail_note('Em còn <b>1 bài tập</b> chưa nộp, hạn <b>20:00 thứ Sáu</b>.')
        . mail_rows([['Bài kiểm tra Chương 2', '92%', 'green'], ['Luyện đề giữa kỳ', '64%', 'red']]);
    header('Content-Type: text/html; charset=utf-8');
    echo mail_preview_html(mail_layout('Báo cáo học tập tuần · Nguyễn Minh An', $demo, 'Xem chi tiết trên web', abs_url(url('dashboard')), ['name' => $u['name']]));
    exit;
}

/* Phòng học JaaS: máy chủ tự tạo cặp khóa — khóa riêng không rời máy chủ, chỉ cần dán khóa công khai lên JaaS */
if (is_post() && input('action') === 'live_keygen') {
    verify_csrf();
    try {
        [$priv, $pub] = live_keygen();
        set_setting('live_jaas_key', $priv); set_setting('live_jaas_pub', $pub); set_setting('live_jaas_kid', '');
        flash('success', 'Đã tạo cặp khóa. Chép khóa công khai bên dưới dán vào JaaS (Add public API key), rồi điền Key ID JaaS trả về.');
    } catch (RuntimeException $ex) { flash('error', $ex->getMessage()); }
    redirect(url('a_settings') . '#live');
}

if (is_post()) {
    verify_csrf();
    if (isset($_POST['gmail_connect'])) {
        $cid = setting('google_client_id');
        if ($cid === '' || setting('google_client_secret') === '') {
            flash('error', 'Hãy lưu Google Client ID và Client Secret trước khi kết nối Gmail API.');
            redirect(url('a_settings') . '#mail');
        }
        $_SESSION['oauth_state'] = bin2hex(random_bytes(16));
        $_SESSION['oauth_purpose'] = 'gmail_send';
        $params = [
            'client_id'     => $cid,
            'redirect_uri'  => base_url() . 'index.php?p=google_cb',
            'response_type' => 'code',
            'scope'         => 'https://www.googleapis.com/auth/gmail.send email',
            'access_type'   => 'offline',
            'prompt'        => 'consent',
            'state'         => $_SESSION['oauth_state'],
        ];
        if (setting('smtp_user') !== '') $params['login_hint'] = setting('smtp_user');
        header('Location: https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query($params));
        exit;
    }
    if (isset($_POST['gmail_disconnect'])) {
        set_setting('gmail_refresh_token', '');
        flash('info', 'Đã ngắt kết nối Gmail API.');
        redirect(url('a_settings') . '#mail');
    }
    $name = input('site_name');
    if ($name !== '') set_setting('site_name', mb_substr($name, 0, 80));
    set_setting('google_client_id', input('google_client_id'));
    if (input('google_client_secret') !== '') set_setting('google_client_secret', input('google_client_secret'));
    if (isset($_POST['google_clear'])) { set_setting('google_client_id', ''); set_setting('google_client_secret', ''); }
    if (input('form_mail') === '1') {
        set_setting('mail_enabled', isset($_POST['mail_enabled']) ? '1' : '0');
        set_setting('smtp_host', trim(input('smtp_host')));
        set_setting('smtp_port', (string)max(1, min(65535, input_int('smtp_port', 587))));
        set_setting('smtp_secure', in_array(input('smtp_secure'), ['tls', 'ssl', 'none'], true) ? input('smtp_secure') : 'tls');
        set_setting('smtp_user', trim(input('smtp_user')));
        $sp = preg_replace('/\s+/', '', (string)($_POST['smtp_pass'] ?? ''));
        if ($sp !== '') set_setting('smtp_pass', $sp);
        $bk = trim((string)($_POST['brevo_api_key'] ?? ''));
        if ($bk !== '') set_setting('brevo_api_key', $bk);
        if (isset($_POST['brevo_clear'])) set_setting('brevo_api_key', '');
        set_setting('mail_from', trim(input('mail_from')));
        set_setting('mail_from_name', mb_substr(trim(input('mail_from_name')), 0, 80));
        $su = trim(input('site_url'));
        if ($su !== '' && preg_match('~^https?://~', $su)) set_setting('site_url', rtrim($su, '/') . '/');
        set_setting('remind_enabled', isset($_POST['remind_enabled']) ? '1' : '0');
        set_setting('remind_daily_mail', isset($_POST['remind_daily_mail']) ? '1' : '0');
        set_setting('level_readjust', isset($_POST['level_readjust']) ? '1' : '0');
        set_setting('level_weekly_hw', isset($_POST['level_weekly_hw']) ? '1' : '0');
        set_setting('remind_hour', (string)max(6, min(22, input_int('remind_hour', 19))));
        set_setting('weekly_report', isset($_POST['weekly_report']) ? '1' : '0');
        set_setting('email_parents_results', isset($_POST['email_parents_results']) ? '1' : '0');
        set_setting('care_digest', isset($_POST['care_digest']) ? '1' : '0');
        foreach (['mail_org' => 120, 'mail_tagline' => 300, 'mail_address' => 200, 'mail_support' => 120, 'mail_zalo' => 200, 'mail_facebook' => 200] as $k => $max) set_setting($k, mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max));
        if (isset($_POST['contact_phone'])) set_setting('contact_phone', mb_substr(trim(input('contact_phone')), 0, 20));
    }
    if (input('form_live') === '1') {
        set_setting('live_provider', in_array(input('live_provider'), ['jaas', 'jitsi'], true) ? input('live_provider') : '');
        set_setting('live_jaas_app', trim(input('live_jaas_app')));
        set_setting('live_jaas_kid', trim(input('live_jaas_kid')));
        $pk = trim((string)($_POST['live_jaas_key'] ?? ''));
        if ($pk !== '') {
            if (!openssl_pkey_get_private($pk)) { flash('error', 'Khóa riêng (Private key) JaaS không đúng định dạng. Hãy mở tệp .pk tải về, chép toàn bộ từ dòng -----BEGIN đến -----END.'); redirect(url('a_settings') . '#live'); }
            set_setting('live_jaas_key', $pk);
        }
        set_setting('live_jitsi_domain', preg_replace('~^https?://|/.*$~', '', trim(input('live_jitsi_domain'))) ?? '');
    }
    flash('success', 'Đã lưu cài đặt.');
    redirect(url('a_settings'));
}
$redirectUri = base_url() . 'index.php?p=google_cb';
$dbVersion = (string)val('SELECT VERSION()');
$ai = ai_settings();
$aiStats = row("SELECT COUNT(*) n, SUM(ok = 1) okn, COALESCE(SUM(tokens_in + tokens_out), 0) tk, COUNT(DISTINCT user_id) users FROM ai_logs WHERE created_at >= CURDATE()");
$aiByFeature = rows("SELECT feature, COUNT(*) n FROM ai_logs WHERE ok = 1 AND created_at >= CURDATE() - INTERVAL 6 DAY GROUP BY feature ORDER BY n DESC");
if (setting('cron_key') === '') set_setting('cron_key', bin2hex(random_bytes(12)));
if (setting('site_url') === '') set_setting('site_url', base_url());
$mail = mail_settings();
$mq = row("SELECT SUM(status = 'pending') pending, SUM(status = 'sent' AND sent_at >= CURDATE()) today, SUM(status = 'failed') failed FROM mail_queue");
$lastErr = val("SELECT error FROM mail_queue WHERE error IS NOT NULL ORDER BY id DESC LIMIT 1");
$featureNames = ['explain' => 'Giải thích câu sai', 'review' => 'Nhận xét bài làm', 'tutor' => 'Trợ lý bài học', 'essay_grade' => 'Chấm tự luận', 'qgen' => 'Soạn câu hỏi', 'class_analysis' => 'Phân tích lớp', 'test' => 'Kiểm tra kết nối', 'course_outline' => 'Lập khung khóa học', 'course_lesson' => 'Soạn bài giảng', 'course_quiz' => 'Soạn bài kiểm tra', 'teach' => 'Thầy AI dạy', 'agent' => 'Trợ lý điều hành', 'advisor' => 'Tư vấn khách'];
$demoCount = (int)val("SELECT COUNT(*) FROM users WHERE email LIKE '%@demo.edtech.vn'");

app_start('Cài đặt', 'a_settings');
page_head('Cài đặt hệ thống', 'Tên hệ thống, trí tuệ nhân tạo, đăng nhập Google, chế độ dùng thử.');
?>
<form method="post" class="grid g-main">
  <?= csrf_field() ?>
  <div class="stack">
    <section class="card card-pad form" data-anim>
      <h2 class="card-title">Chung</h2>
      <div class="field"><label for="site_name">Tên hệ thống</label><input id="site_name" type="text" name="site_name" value="<?= e(site_name()) ?>" maxlength="80"></div>
    </section>
    <section class="card card-pad ai-settings" data-anim id="ai">
      <div class="row-between"><h2 class="card-title"><span class="ai-orb sm"><?= icon('sparkle') ?></span> Trí tuệ nhân tạo (AI)</h2><?= ai_ready() ? '<span class="badge b-green b-dot">Đang bật · ' . (int)$ai['count'] . ' nguồn</span>' : '<span class="badge b-dot">Chưa cấu hình</span>' ?></div>
      <p class="small muted" style="margin:6px 0 12px">Khóa AI, thứ tự dùng, tự đổi khóa khi hết lượt và giới hạn lượt dùng nằm ở trang riêng.</p>
      <a class="btn btn-ai" href="<?= e(url('a_ai')) ?>"><?= icon('sparkle') ?>Quản lý nguồn AI</a>
    </section>
    <section class="card card-pad form" data-anim id="mail">
      <input type="hidden" name="form_mail" value="1">
      <div class="row-between"><h2 class="card-title"><?= icon('mail') ?> Email & nhắc học tự động</h2><?= mail_ready() ? '<span class="badge b-green b-dot">Đang gửi email</span>' : '<span class="badge b-dot">Chưa bật email</span>' ?></div>
      <p class="small muted" style="margin:0">Gửi kết quả bài kiểm tra cho phụ huynh, báo cáo tuần, nhắc học sinh giữ chuỗi ngày học, đặt lại mật khẩu.</p>
      <label class="switch"><input type="checkbox" name="mail_enabled" value="1"<?= $mail['enabled'] ? ' checked' : '' ?>><span class="track"></span><span><b>Bật gửi email</b></span></label>
      <div class="alert <?= setting('gmail_refresh_token') !== '' ? 'alert-success' : 'alert-info' ?>" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap">
        <span><?= icon('google') ?> <b>Gmail API (cổng HTTPS 443 · Khuyên dùng cho VPS):</b>
          <?= setting('gmail_refresh_token') !== ''
            ? 'Đang kết nối gửi chính chủ từ <b>' . e($mail['from'] ?: $mail['user']) . '</b> (hiện đủ Avatar Gmail, miễn phí 500 thư/ngày).'
            : 'Gửi trực tiếp từ Gmail chính chủ qua cổng 443, hiện đầy đủ Avatar Gmail & không bị tường lửa VPS chặn.' ?>
        </span>
        <span style="display:inline-flex;gap:8px;flex-wrap:wrap">
          <button type="submit" name="gmail_connect" value="1" class="btn btn-sm btn-primary"><?= setting('gmail_refresh_token') !== '' ? 'Kết nối lại Gmail API' : 'Kết nối Gmail API ngay' ?></button>
          <?php if (setting('gmail_refresh_token') !== ''): ?><button type="submit" name="gmail_disconnect" value="1" class="btn btn-sm btn-ghost">Ngắt kết nối</button><?php endif; ?>
        </span>
      </div>
      <div class="alert alert-info"><?= icon('info') ?><span><b>Dùng Gmail:</b> bật xác minh 2 bước cho tài khoản Google → vào <b>myaccount.google.com/apppasswords</b> → tạo <b>Mật khẩu ứng dụng</b> (16 ký tự) → dán vào ô "Mật khẩu ứng dụng". Gmail cho gửi khoảng 500 thư/ngày. <button type="button" class="btn btn-sm btn-ghost" data-preset-gmail>Điền sẵn cho Gmail</button></span></div>
      <div class="form-row">
        <div class="field"><label for="smtp_host">Máy chủ SMTP</label><input id="smtp_host" type="text" name="smtp_host" value="<?= e($mail['host']) ?>" placeholder="smtp.gmail.com"></div>
        <div class="field" style="max-width:120px"><label for="smtp_port">Cổng</label><input id="smtp_port" type="number" name="smtp_port" value="<?= (int)$mail['port'] ?>"></div>
        <div class="field" style="max-width:150px"><label for="smtp_secure">Mã hóa</label><select id="smtp_secure" name="smtp_secure"><?php foreach (['tls' => 'TLS (587)', 'ssl' => 'SSL (465)', 'none' => 'Không'] as $k => $lbl): ?><option value="<?= $k ?>"<?= $mail['secure'] === $k ? ' selected' : '' ?>><?= $lbl ?></option><?php endforeach; ?></select></div>
      </div>
      <div class="form-row">
        <div class="field"><label for="smtp_user">Tài khoản email</label><input id="smtp_user" type="email" name="smtp_user" value="<?= e($mail['user']) ?>" autocomplete="off" placeholder="truong.abc@gmail.com"></div>
        <div class="field"><label for="smtp_pass">Mật khẩu ứng dụng</label><div class="input-icon"><?= icon('key') ?><input id="smtp_pass" type="password" name="smtp_pass" autocomplete="new-password" readonly onfocus="this.removeAttribute('readonly')" placeholder="<?= setting('smtp_pass') !== '' ? 'Đã lưu, để trống nếu không đổi' : 'xxxx xxxx xxxx xxxx' ?>"><button type="button" class="toggle-pass" data-toggle-pass aria-label="Hiện"><?= icon('eye') ?></button></div></div>
      </div>
      <div class="field"><label for="brevo_api_key">Brevo API Key <span class="muted small">(gửi qua HTTPS 443, miễn phí 300 thư/ngày tại brevo.com — dùng khi VPS chặn cổng SMTP 465/587)</span></label>
        <div class="input-icon"><?= icon('key') ?><input id="brevo_api_key" type="password" name="brevo_api_key" autocomplete="new-password" readonly onfocus="this.removeAttribute('readonly')" placeholder="<?= setting('brevo_api_key') !== '' ? 'Đã lưu Brevo API Key, để trống nếu không đổi' : 'xkeysib-...' ?>"><button type="button" class="toggle-pass" data-toggle-pass aria-label="Hiện"><?= icon('eye') ?></button></div>
        <?php if (setting('brevo_api_key') !== ''): ?><label class="small muted" style="display:inline-flex;align-items:center;gap:6px;margin-top:4px"><input type="checkbox" name="brevo_clear" value="1"> Xóa Brevo API Key để quay về SMTP</label><?php endif; ?>
      </div>
      <div class="form-row">
        <div class="field"><label for="mail_from">Email người gửi</label><input id="mail_from" type="email" name="mail_from" value="<?= e(setting('mail_from')) ?>" placeholder="Để trống = tài khoản email"></div>
        <div class="field"><label for="mail_from_name">Tên người gửi</label><input id="mail_from_name" type="text" name="mail_from_name" value="<?= e(setting('mail_from_name')) ?>" placeholder="<?= e(site_name()) ?>"></div>
      </div>
      <div class="field"><label for="site_url">Địa chỉ trang web (dùng cho liên kết trong email)</label><input id="site_url" type="url" name="site_url" value="<?= e(setting('site_url')) ?>"></div>
      <details class="qexpl"><summary><?= icon('mail') ?>Chân email: thông tin liên hệ, Zalo, Facebook</summary>
        <p class="small muted" style="margin:6px 0 10px">Hiện ở cuối mọi email gửi đi (giống thư của các trung tâm lớn). Ô nào để trống thì không hiện.</p>
        <div class="form-row">
          <div class="field"><label for="mail_org">Tên đơn vị</label><input id="mail_org" type="text" name="mail_org" value="<?= e(setting('mail_org')) ?>" placeholder="<?= e(site_name()) ?>"></div>
          <div class="field"><label for="contact_phone2">Hotline / Zalo</label><input id="contact_phone2" type="tel" name="contact_phone" value="<?= e(setting('contact_phone')) ?>" maxlength="20" placeholder="<?= is_uni() ? '(không bắt buộc)' : '0915 543 469' ?>"></div>
        </div>
        <div class="field"><label for="mail_address">Địa chỉ</label><input id="mail_address" type="text" name="mail_address" value="<?= e(setting('mail_address')) ?>" placeholder="<?= is_uni() ? '(không bắt buộc)' : '10 Ngô Tất Tố, Hòa Cường, Đà Nẵng' ?>"></div>
        <div class="form-row">
          <div class="field"><label for="mail_support">Email hỗ trợ</label><input id="mail_support" type="email" name="mail_support" value="<?= e(setting('mail_support')) ?>" placeholder="email hỗ trợ"></div>
          <div class="field"><label for="mail_facebook">Trang Facebook</label><input id="mail_facebook" type="url" name="mail_facebook" value="<?= e(setting('mail_facebook')) ?>" placeholder="https://facebook.com/…"></div>
        </div>
        <div class="field"><label for="mail_zalo">Liên kết Zalo</label><input id="mail_zalo" type="url" name="mail_zalo" value="<?= e(setting('mail_zalo')) ?>" placeholder="Để trống = zalo.me/số hotline"></div>
        <div class="field"><label for="mail_tagline">Khẩu hiệu (mỗi dòng một ý)</label><textarea id="mail_tagline" name="mail_tagline" rows="3" placeholder="Học Toán vừa sức – tiến bộ hơn mỗi ngày"><?= e(setting('mail_tagline')) ?></textarea></div>
      </details>
      <div class="row"><a class="btn btn-ghost" href="<?= e(url('a_settings', ['mail_preview' => 1])) ?>" target="_blank" rel="noopener"><?= icon('eye') ?>Xem mẫu email</a></div>
      <div class="row"><input class="input" type="email" data-mail-to placeholder="Email nhận thư thử (để trống = email của bạn)" style="max-width:300px"><button type="button" class="btn btn-outline" data-mail-test="<?= e(url('a_settings')) ?>"><?= icon('send') ?>Gửi email thử</button><span class="small muted">Lưu cài đặt trước khi gửi thử.</span></div>
      <div class="ai-out" data-mail-out hidden></div>
      <hr class="sep">
      <h3 class="card-title" style="font-size:15.5px">Nhắc học & báo cáo</h3>
      <label class="switch"><input type="checkbox" name="remind_enabled" value="1"<?= setting('remind_enabled', '1') === '1' ? ' checked' : '' ?>><span class="track"></span><span><b>Nhắc học hằng ngày</b><br><span class="small muted">Nhắc em sắp mất chuỗi ngày học, em nghỉ học 3 / 7 / 14 ngày, em còn bài kiểm tra làm dở (thông báo trong web + email).</span></span></label>
      <label class="switch"><input type="checkbox" name="remind_daily_mail" value="1"<?= setting('remind_daily_mail', '1') === '1' ? ' checked' : '' ?>><span class="track"></span><span><b>Thư việc học hằng ngày theo lớp</b><br><span class="small muted">Mỗi ngày em nào chưa vào học nhận một email: bài nên học, bài tập sắp hết hạn của từng lớp và lời khuyên theo cấp độ lớp (Giỏi, Khá, TB, Yếu).</span></span></label>
      <label class="switch"><input type="checkbox" name="level_readjust" value="1"<?= setting('level_readjust', '1') === '1' ? ' checked' : '' ?>><span class="track"></span><span><b>Tự điều chỉnh lớp cấp độ hằng tuần</b><br><span class="small muted">Sáng thứ Hai, em nào có điểm trung bình các bài kiểm tra 3 tuần gần nhất lệch với cấp độ lớp sẽ được chuyển lên hoặc xuống một bậc (cần ít nhất 4 bài, mỗi lần chuyển cách nhau tối thiểu 2 tuần).</span></span></label>
      <label class="switch"><input type="checkbox" name="level_weekly_hw" value="1"<?= setting('level_weekly_hw', '1') === '1' ? ' checked' : '' ?>><span class="track"></span><span><b>Tự giao bài luyện tập hằng tuần theo cấp độ</b><br><span class="small muted">Mỗi tuần mỗi lớp cấp độ nhận một bài luyện tập soạn tự động từ ngân hàng câu hỏi: lớp Yếu câu dễ, lớp TB dễ và vừa, lớp Khá câu vừa, lớp Giỏi vừa và khó, ưu tiên chủ đề cả lớp còn yếu. Hệ thống tự chấm.</span></span></label>
      <div class="field" style="max-width:220px"><label for="remind_hour">Giờ gửi nhắc</label><select id="remind_hour" name="remind_hour"><?php for ($h = 6; $h <= 22; $h++): ?><option value="<?= $h ?>"<?= (int)(setting('remind_hour') ?: 19) === $h ? ' selected' : '' ?>><?= $h ?>:00</option><?php endfor; ?></select></div>
      <label class="switch"><input type="checkbox" name="email_parents_results" value="1"<?= setting('email_parents_results', '1') === '1' ? ' checked' : '' ?>><span class="track"></span><span><b>Báo điểm cho phụ huynh</b><br><span class="small muted">Gửi ngay khi con nộp bài kiểm tra.</span></span></label>
      <label class="switch"><input type="checkbox" name="weekly_report" value="1"<?= setting('weekly_report', '1') === '1' ? ' checked' : '' ?>><span class="track"></span><span><b>Báo cáo tuần cho phụ huynh</b><br><span class="small muted">Sáng thứ Hai: số ngày học, bài đã học, điểm kiểm tra của con.</span></span></label>
      <label class="switch"><input type="checkbox" name="care_digest" value="1"<?= setting('care_digest', '1') === '1' ? ' checked' : '' ?>><span class="track"></span><span><b>Báo cáo tình hình học sinh cho giáo viên</b><br><span class="small muted">Sáng thứ Hai: em nào đang bối rối, nản, chán, mệt, nghỉ học lâu, vắng buổi, chưa nộp bài, kèm lý do và gợi ý quan tâm. Quản trị viên nhận bản toàn trung tâm.</span></span></label>
      <details class="qexpl"><summary><?= icon('clock') ?>Chạy đúng giờ kể cả khi không ai vào web (khuyên dùng)</summary><div class="small" style="line-height:1.8">
        Mở <b>Task Scheduler</b> của Windows → <b>Create Basic Task</b> → lặp lại mỗi ngày, rồi trong <b>Triggers</b> đặt "Repeat task every 10 minutes" → Action <b>Start a program</b>:<br>
        Program: <code class="no-math">C:\xampp\php\php.exe</code><br>Arguments: <code class="no-math">"<?= e(str_replace('/', '\\', ROOT)) ?>\cron.php"</code><br>
        Hoặc gọi qua web: <code class="no-math" style="word-break:break-all"><?= e(abs_url('cron.php?key=' . setting('cron_key'))) ?></code><br>
        Nếu không cài, hệ thống vẫn tự chạy mỗi khi có người truy cập (tối đa 5 phút một lần).</div></details>
      <div class="row small"><button type="button" class="btn btn-sm btn-ghost" data-cron-now="<?= e(url('a_settings')) ?>"><?= icon('zap') ?>Chạy tác vụ nền ngay</button>
        <span class="muted">Hàng đợi: <b><?= (int)$mq['pending'] ?></b> chờ gửi · <b><?= (int)$mq['today'] ?></b> đã gửi hôm nay · <b><?= (int)$mq['failed'] ?></b> lỗi<?= setting('cron_last') ? ' · lần chạy gần nhất ' . e(time_ago(date('Y-m-d H:i:s', (int)setting('cron_last')))) : '' ?></span></div>
      <?php if ($lastErr && $mail['enabled']): ?><div class="small c-red">Lỗi gần nhất: <?= e($lastErr) ?></div><?php endif; ?>
    </section>
    <section class="card card-pad form" data-anim>
      <div class="row-between"><h2 class="card-title">Đăng nhập bằng Google</h2><?= setting('google_client_id') !== '' && setting('google_client_secret') !== '' ? '<span class="badge b-green b-dot">Đang bật</span>' : '<span class="badge b-dot">Chưa cấu hình</span>' ?></div>
      <div class="alert alert-info"><?= icon('info') ?><span>Vào <b>Google Cloud Console → APIs &amp; Services → Credentials</b>, tạo <b>OAuth client ID</b> loại <b>Web application</b>, rồi thêm địa chỉ chuyển hướng dưới đây vào mục <b>Authorized redirect URIs</b>.</span></div>
      <div class="field"><span class="label">Địa chỉ chuyển hướng (Redirect URI)</span>
        <div class="row" style="flex-wrap:nowrap"><input class="input" type="text" value="<?= e($redirectUri) ?>" readonly onclick="this.select()" aria-label="Redirect URI"><button type="button" class="btn btn-outline btn-icon" data-copy="<?= e($redirectUri) ?>" aria-label="Sao chép"><?= icon('copy') ?></button></div>
        <span class="hint">Google chỉ chấp nhận http://localhost khi chạy thử. Khi đưa lên mạng cần tên miền có https.</span></div>
      <div class="field"><label for="gid">Client ID</label><input id="gid" type="text" name="google_client_id" value="<?= e(setting('google_client_id')) ?>" placeholder="xxxxxxxx.apps.googleusercontent.com"></div>
      <div class="field"><label for="gsec">Client secret</label><div class="input-icon"><?= icon('key') ?><input id="gsec" type="password" name="google_client_secret" autocomplete="new-password" data-lpignore="true" readonly onfocus="this.removeAttribute('readonly')" placeholder="<?= setting('google_client_secret') !== '' ? 'Đã lưu, để trống nếu không đổi' : 'GOCSPX-…' ?>"><button type="button" class="toggle-pass" data-toggle-pass aria-label="Hiện"><?= icon('eye') ?></button></div></div>
      <?php if (setting('google_client_id') !== ''): ?><label class="check small"><input type="checkbox" name="google_clear" value="1">Tắt đăng nhập Google (xóa Client ID và secret)</label><?php endif; ?>
    </section>
    <section class="card card-pad form" data-anim id="live">
      <input type="hidden" name="form_live" value="1">
      <?php $lp = setting('live_provider'); ?>
      <div class="row-between"><h2 class="card-title"><?= icon('monitor') ?> Phòng học trực tuyến (video)</h2><?= live_provider() ? '<span class="badge b-green b-dot">Đang bật · ' . (live_provider() === 'jaas' ? 'JaaS' : 'Jitsi riêng') . '</span>' : '<span class="badge b-dot">Chưa cấu hình</span>' ?></div>
      <p class="small muted" style="margin:0">Học sinh học trực tiếp với thầy cô ngay trong web (Jitsi, giao diện tiếng Việt). Chọn một trong hai cách:</p>
      <div class="chips">
        <?php foreach (['' => 'Tắt', 'jaas' => 'JaaS (8x8) — miễn phí 25 người/tháng', 'jitsi' => 'Máy chủ Jitsi riêng'] as $k => $l): ?><label class="chip"><input type="radio" name="live_provider" value="<?= $k ?>"<?= $lp === $k ? ' checked' : '' ?>><span><?= e($l) ?></span></label><?php endforeach; ?>
      </div>
      <details class="live-help"<?= $lp === 'jaas' && !live_provider() ? ' open' : '' ?>><summary><b>Cách lấy mã JaaS (5 phút)</b></summary>
        <ol class="small">
          <li>Vào <b>jaas.8x8.vc</b>, đăng ký tài khoản miễn phí (gói <i>Developer</i>).</li>
          <li>Ở trang <b>API Keys</b>, bấm <b>Add API key</b> → <b>Generate API key pair</b>, đặt tên bất kỳ → tải tệp khóa riêng (<code>.pk</code>) về máy.</li>
          <li>Chép <b>AppID</b> (dạng <code>vpaas-magic-cookie-…</code>) và <b>Key ID</b> của khóa vừa tạo vào hai ô dưới.</li>
          <li>Mở tệp <code>.pk</code> bằng Notepad, chép toàn bộ (cả dòng <code>-----BEGIN…</code> và <code>-----END…</code>) vào ô Khóa riêng → Lưu cài đặt.</li>
        </ol></details>
      <div class="grid g-2">
        <div class="field"><label for="jaas-app">JaaS AppID</label><input id="jaas-app" type="text" name="live_jaas_app" value="<?= e(setting('live_jaas_app')) ?>" placeholder="vpaas-magic-cookie-…"></div>
        <div class="field"><label for="jaas-kid">Key ID</label><input id="jaas-kid" type="text" name="live_jaas_kid" value="<?= e(setting('live_jaas_kid')) ?>" placeholder="vpaas-magic-cookie-…/abc123"></div>
      </div>
      <div class="field"><span class="label">Khóa công khai (Public key) — dán vào JaaS → API keys → Add API key → <i>Add public API key</i></span>
        <?php if (setting('live_jaas_pub') !== '' && setting('live_jaas_key') !== ''): ?>
          <div class="row" style="flex-wrap:nowrap;align-items:flex-start"><textarea class="input" id="jaas-pub" rows="4" readonly onclick="this.select()" style="height:auto;font-family:monospace;font-size:12px"><?= e(setting('live_jaas_pub')) ?></textarea><button type="button" class="btn btn-outline btn-icon" data-copy="<?= e(setting('live_jaas_pub')) ?>" aria-label="Sao chép khóa công khai"><?= icon('copy') ?></button></div>
          <span class="hint">Khóa riêng tương ứng đã lưu trên máy chủ, không cần tải về. Tạo lại cặp khóa mới thì phải dán lại khóa công khai lên JaaS.</span>
        <?php endif; ?>
        <div><button class="btn btn-sm btn-outline" type="submit" name="action" value="live_keygen" formnovalidate<?= setting('live_jaas_pub') !== '' ? ' onclick="return confirm(\'Tạo cặp khóa mới? Khóa cũ trên JaaS sẽ không dùng được nữa.\')"' : '' ?>><?= icon('key') ?><?= setting('live_jaas_pub') !== '' ? 'Tạo lại cặp khóa' : 'Tạo cặp khóa tự động (khuyên dùng)' ?></button></div>
      </div>
      <div class="field"><label for="jaas-key">Hoặc dán khóa riêng (Private key) tải từ JaaS</label><textarea id="jaas-key" name="live_jaas_key" rows="3" autocomplete="off" spellcheck="false" placeholder="<?= setting('live_jaas_key') !== '' ? 'Đã lưu, để trống nếu không đổi' : '-----BEGIN PRIVATE KEY----- …' ?>"></textarea></div>
      <div class="field"><label for="jitsi-dom">Tên miền máy chủ Jitsi riêng</label><input id="jitsi-dom" type="text" name="live_jitsi_domain" value="<?= e(setting('live_jitsi_domain')) ?>" placeholder="meet.tenmien.vn"><span class="hint">Chỉ dùng khi trung tâm tự thuê máy chủ cài Jitsi (không giới hạn số người).</span></div>
    </section>
    <div><button class="btn btn-primary btn-lg" type="submit"><?= icon('check') ?>Lưu cài đặt</button></div>
  </div>
  <aside class="card card-pad" data-anim>
    <h2 class="card-title">Thông tin máy chủ</h2>
    <dl class="small" style="display:grid;grid-template-columns:auto 1fr;gap:10px 16px;margin:16px 0 0">
      <dt class="muted">Phiên bản</dt><dd style="margin:0"><b><?= APP_VERSION ?></b> · CSDL v<?= e(setting('db_version', '1')) ?></dd>
      <dt class="muted">PHP</dt><dd style="margin:0"><?= e(PHP_VERSION) ?></dd>
      <dt class="muted">MySQL / MariaDB</dt><dd style="margin:0"><?= e($dbVersion) ?></dd>
      <dt class="muted">Tải tệp tối đa</dt><dd style="margin:0"><?= e(ini_get('upload_max_filesize')) ?> (post_max_size <?= e(ini_get('post_max_size')) ?>)</dd>
      <dt class="muted">Thư mục uploads</dt><dd style="margin:0"><?= is_writable(ROOT . '/uploads') ? '<span class="badge b-green">Ghi được</span>' : '<span class="badge b-red">Không ghi được</span>' ?></dd>
      <dt class="muted">Tiện ích zip</dt><dd style="margin:0"><?= class_exists('ZipArchive') ? '<span class="badge b-green">Có</span>' : '<span class="badge b-amber">Chưa bật (nhập Excel cần lưu CSV)</span>' ?></dd>
      <dt class="muted">cURL</dt><dd style="margin:0"><?= function_exists('curl_init') ? '<span class="badge b-green">Có</span>' : '<span class="badge b-red">Chưa bật (cần cho Google)</span>' ?></dd>
    </dl>
    <h2 class="card-title mt-4">AI hôm nay</h2>
    <div class="grid g-2 mt-2" style="gap:10px">
      <div class="mini-stat"><b><?= (int)$aiStats['okn'] ?></b><span>lượt thành công</span></div>
      <div class="mini-stat"><b><?= (int)$aiStats['users'] ?></b><span>người dùng</span></div>
      <div class="mini-stat"><b><?= num((int)$aiStats['tk']) ?></b><span>token</span></div>
      <div class="mini-stat"><b><?= (int)$aiStats['n'] - (int)$aiStats['okn'] ?></b><span>lượt lỗi</span></div>
    </div>
    <?php if ($aiByFeature): ?><div class="small mt-2" style="line-height:1.9"><?php foreach ($aiByFeature as $f): ?><div class="row-between"><span class="muted"><?= e($featureNames[$f['feature']] ?? $f['feature']) ?></span><b><?= (int)$f['n'] ?></b></div><?php endforeach; ?><span class="muted" style="font-size:12px">7 ngày gần nhất</span></div><?php endif; ?>
    <p class="small muted mt-3">Muốn tải video lớn hơn, sửa <code>upload_max_filesize</code> và <code>post_max_size</code> trong <code>php.ini</code> của XAMPP rồi khởi động lại Apache.</p>
  </aside>
</form>
<?php app_end();
