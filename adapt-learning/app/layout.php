<?php
/**
 * Khung giao diện: trang trong ứng dụng (có thanh bên) và trang công khai.
 */
declare(strict_types=1);

function site_name(): string
{
    return setting('site_name', is_uni() ? 'Hệ thống học tập thích ứng' : 'Toán Thích Ứng');
}

function head_tags(string $title): void
{
    $full = $title !== '' ? $title . ' · ' . site_name() : site_name();
    ?>
<!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<script>document.documentElement.classList.add('js')</script>
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<title><?= e($full) ?></title>
<link rel="icon" type="image/png" href="assets/img/favicon.png">
<link rel="apple-touch-icon" href="assets/img/icon-180.png">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:wght@400;500;600;700;800&family=Dancing+Script:wght@600;700&display=swap">
<link rel="stylesheet" href="assets/vendor/katex/katex.min.css">
<link rel="stylesheet" href="assets/css/app.css?v=<?= APP_VERSION ?>">
<?php if (is_uni()): ?><link rel="stylesheet" href="assets/css/uni-large.css?v=<?= APP_VERSION ?>"><?php else: ?><link rel="stylesheet" href="assets/css/violet.css?v=<?= APP_VERSION ?>"><?php endif; ?>
</head>
<?php
}

function menu_for(string $role): array
{
    // Menu gọn, chia nhóm (['#', 'Tên nhóm'] là tiêu đề nhóm). Thông báo & Hồ sơ đã có ở góc phải trên cùng nên không lặp lại.
    $m = [
        'student' => [
            ['#', 'Học tập'],
            ['dashboard', 'Tổng quan', 'home'],
            ['learn', 'Khóa học của tôi', 'book-open'],
            ['classes', 'Lớp của tôi', 'users'],
            ['schedule', 'Học trực tuyến', 'monitor'],
            ['#', 'Luyện tập'],
            ['assignments', 'Bài tập về nhà', 'pen'],
            ['practice', 'Ôn tập & luyện tập', 'refresh'],
            ['exams', 'Luyện đề & thi thử', 'clipboard'],
            ['placement', 'Kiểm tra đầu vào', 'target'],
            ['#', 'Thành tích'],
            ['learner', 'Năng lực của em', 'layers'],
            ['certs', 'Giấy khen của em', 'medal'],
            ['leaderboard', 'Bảng xếp hạng', 'trophy'],
            ['orders', 'Đơn mua khóa học', 'receipt'],
        ],
        'teacher' => [
            ['#', 'Giảng dạy'],
            ['dashboard', 'Tổng quan', 'home'],
            ['t_classes', 'Lớp học', 'users'],
            ['schedule', 'Lịch dạy trực tuyến', 'monitor'],
            ['care', 'Tình hình học sinh', 'heart'],
            ['board', 'Bảng tin lớp', 'message'],
            ['#', 'Nội dung'],
            ['t_courses', 'Khóa học', 'book-open'],
            ['t_questions', 'Ngân hàng câu hỏi', 'database'],
            ['t_smartimport', 'Nhập đề Word / PDF', 'upload'],
            ['t_aicourse', 'Giáo viên AI', 'bot'],
            ['#', 'Giao bài & kiểm tra'],
            ['t_assignments', 'Bài tập về nhà', 'pen'],
            ['t_exams', 'Đề luyện & thi thử', 'clipboard'],
            ['t_placements', 'Test đầu vào', 'target'],
            ['leaderboard', 'Bảng xếp hạng', 'trophy'],
        ],
        'parent' => [
            ['dashboard', 'Tổng quan', 'home'],
            ['p_children', 'Con của tôi', 'heart'],
            ['schedule', 'Lịch học của con', 'monitor'],
            ['board', 'Bảng tin lớp', 'message'],
        ],
        'admin' => [
            ['#', 'Quản lý'],
            ['dashboard', 'Tổng quan', 'home'],
            ['a_users', 'Học sinh & tài khoản', 'users'],
            ['a_classes', 'Lớp học', 'school'],
            ['care', 'Tình hình học sinh', 'heart'],
            ['a_learning', 'Báo cáo học tập', 'chart'],
            ['schedule', 'Lịch học trực tuyến', 'monitor'],
            ['#', 'Nội dung'],
            ['t_courses', 'Khóa học', 'book-open'],
            ['t_questions', 'Ngân hàng câu hỏi', 'database'],
            ['t_smartimport', 'Nhập đề Word / PDF', 'upload'],
            ['t_exams', 'Đề luyện & thi thử', 'clipboard'],
            ['t_placements', 'Test đầu vào', 'target'],
            ['t_aicourse', 'Giáo viên AI', 'bot'],
            ['#', 'Hệ thống'],
            ['a_settings', 'Cài đặt', 'settings'],
            ['a_ai', 'Nguồn AI', 'sparkle'],
            ['a_voice', 'Giọng đọc bài giảng', 'play'],
            ['a_import', 'Nhập từ Excel', 'sheet'],
            ['a_catalog', 'Khối & môn học', 'layers'],
            ['a_orders', 'Bán hàng & doanh thu', 'wallet'],
            ['a_system', 'Hệ thống & sao lưu', 'shield'],
        ],
    ];
    $items = $m[$role] ?? [];
    // Bản đại học (đề tài): thêm Phiếu tự đánh giá, bỏ phần bán khóa học
    if (function_exists('sv_on') && sv_on()) {
        $ins = $role === 'student' ? ['survey', 'Phiếu tự đánh giá', 'clipboard'] : (in_array($role, ['teacher', 'admin'], true) ? ['t_survey', 'Phiếu tự đánh giá', 'clipboard'] : null);
        if ($ins) { $pos = array_search($role === 'student' ? 'learner' : 'care', array_column($items, 0), true); array_splice($items, $pos === false ? 1 : $pos + 1, 0, [$ins]); }
    }
    if (is_uni()) $items = array_values(array_filter($items, fn($x) => !in_array($x[0], ['a_orders', 'orders'], true)));
    if (function_exists('sell_on') && !sell_on()) $items = array_values(array_filter($items, fn($x) => $x[0] !== 'orders'));
    return $items;
}

/** Mở khung trang ứng dụng. $active là mã trang để tô sáng menu. */
function app_start(string $title, string $active = ''): void
{
    $u = current_user();
    $unread = (int)val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$u['id']]);
    $notes = rows('SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 6', [$u['id']]);
    head_tags($title);
    ?>
<body class="app role-<?= e($u['role']) ?>">
<script>try{if(localStorage.getItem('sbMini')==='1')document.body.classList.add('sb-mini')}catch(e){}</script>
<a class="skip" href="#main">Bỏ qua tới nội dung</a>
<div class="shell">
  <aside class="sidebar" id="sidebar">
    <a class="brand" href="<?= e(url('dashboard')) ?>"><img class="brand-full" src="assets/img/logo.png" alt="<?= e(site_name()) ?>"><img class="brand-mini" src="assets/img/favicon.png" alt=""></a>
    <nav class="nav" aria-label="Menu chính">
      <?php foreach (menu_for($u['role']) as $mi): [$page, $label] = $mi; $ic = $mi[2] ?? '';
          if ($page === '#') { echo '<div class="nav-group">' . e($label) . '</div>'; continue; }
          $on = $page === $active; ?>
        <a href="<?= e(url($page)) ?>" class="nav-item<?= $on ? ' active' : '' ?>"<?= $on ? ' aria-current="page"' : '' ?> title="<?= e($label) ?>">
          <?= icon($ic) ?><span><?= e($label) ?></span>
          <?php if ($page === 'notifications' && $unread): ?><b class="nav-count"><?= $unread ?></b><?php endif; ?>
        </a>
      <?php endforeach; ?>
    </nav>
    <?php if ($u['role'] === 'student'): $s = streak((int)$u['id']); ?>
      <div class="side-card streak-card">
        <div class="streak-flame<?= $s ? ' lit' : '' ?>"><?= icon('flame') ?></div>
        <div><b><?= $s ?> ngày liên tiếp</b><span><?= $s ? 'Học hôm nay để giữ chuỗi nhé!' : 'Học một bài để bắt đầu chuỗi.' ?></span></div>
      </div>
    <?php elseif (in_array($u['role'], ['teacher', 'admin'], true)): ?>
      <button type="button" class="side-card ai-side ag-open" data-ag-open>
        <div class="side-card-ic"><?= icon('bot') ?></div>
        <div><b>Trợ lý AI điều hành <?= ai_ready() ? '<i class="dot-on"></i>' : '' ?></b><span><?= ai_ready() ? 'Nói việc cần làm, trợ lý làm giúp: đăng thông báo, tạo đề, nhắc học viên…' : ($u['role'] === 'admin' ? 'Chưa có nguồn AI. Vào Nguồn AI.' : 'Chưa được trung tâm bật.') ?></span></div>
      </button>
    <?php else: ?>
      <div class="side-card ai-side">
        <div class="side-card-ic"><?= icon('sparkle') ?></div>
        <div><b>Trợ lý AI <?= ai_ready() ? '<i class="dot-on"></i>' : '' ?></b><span><?= ai_ready() ? 'Giúp con học: giải thích bài, nhận xét bài làm.' : 'Chưa được trung tâm bật.' ?></span></div>
      </div>
    <?php endif; ?>
  </aside>
  <script>try{(function(){var s=document.querySelector('.sidebar');if(!s)return;var v=sessionStorage.getItem('sbScroll');if(v!==null)s.scrollTop=+v;var a=s.querySelector('.active,[aria-current="page"]');if(a){var r=a.getBoundingClientRect(),q=s.getBoundingClientRect();if(r.top<q.top||r.bottom>q.bottom)s.scrollTop+=r.top-q.top-q.height/2;}s.addEventListener('scroll',function(){sessionStorage.setItem('sbScroll',s.scrollTop);},{passive:true});})();}catch(e){}</script>
  <div class="sidebar-backdrop" data-close-sidebar></div>

  <div class="main-wrap">
    <header class="topbar">
      <button class="icon-btn only-mobile" type="button" data-open-sidebar aria-label="Mở menu"><?= icon('menu') ?></button>
      <button class="icon-btn sb-toggle" type="button" data-toggle-sidebar aria-label="Thu gọn / mở rộng menu" title="Thu gọn / mở rộng menu"><?= icon('panel-left', 'ic-close') ?><?= icon('panel-open', 'ic-open') ?></button>
      <div class="topbar-title"><?= e($title) ?></div>
      <div class="topbar-right">
        <div class="dropdown" data-dropdown>
          <button class="icon-btn" type="button" data-dropdown-toggle aria-label="Thông báo<?= $unread ? ", $unread chưa đọc" : '' ?>" aria-expanded="false">
            <?= icon('bell') ?><?php if ($unread): ?><span class="dot-badge"><?= $unread > 9 ? '9+' : $unread ?></span><?php endif; ?>
          </button>
          <div class="dropdown-menu notif-menu" role="menu">
            <div class="dropdown-head"><b>Thông báo</b>
              <?php if ($unread): ?><button type="button" class="link-btn" data-read-all>Đánh dấu đã đọc</button><?php endif; ?>
            </div>
            <?php if (!$notes): ?>
              <div class="dropdown-empty"><?= icon('bell') ?><span>Chưa có thông báo nào</span></div>
            <?php endif; ?>
            <?php foreach ($notes as $n): ?>
              <a class="notif<?= $n['is_read'] ? '' : ' unread' ?>" href="<?= e(app_link($n['link']) ?: url('notifications')) ?>" data-notif="<?= (int)$n['id'] ?>">
                <span class="notif-ic k-<?= e($n['kind']) ?>"><?= icon(['success' => 'check', 'lesson' => 'play', 'class' => 'users', 'warn' => 'alert'][$n['kind']] ?? 'bell') ?></span>
                <span class="notif-body"><b><?= e($n['title']) ?></b><?php if ($n['body']): ?><small><?= e($n['body']) ?></small><?php endif; ?><em><?= e(time_ago($n['created_at'])) ?></em></span>
              </a>
            <?php endforeach; ?>
            <a class="dropdown-foot" href="<?= e(url('notifications')) ?>">Xem tất cả</a>
          </div>
        </div>
        <div class="dropdown" data-dropdown>
          <button class="user-btn" type="button" data-dropdown-toggle aria-expanded="false" aria-label="Tài khoản">
            <?= avatar($u) ?><span class="user-meta"><b><?= e($u['name']) ?></b><small><?= e(role_label($u['role'])) ?></small></span><?= icon('chevron-down', 'chev') ?>
          </button>
          <div class="dropdown-menu" role="menu">
            <a href="<?= e(url('profile')) ?>"><?= icon('user') ?>Hồ sơ của tôi</a>
            <a href="<?= e(url('home')) ?>"><?= icon('globe') ?>Trang giới thiệu</a>
            <form method="post" action="<?= e(url('logout')) ?>"><?= csrf_field() ?><button type="submit"><?= icon('logout') ?>Đăng xuất</button></form>
          </div>
        </div>
      </div>
    </header>
    <main id="main" class="content">
      <?php render_flashes(); ?>
<?php
}

function app_end(): void
{
    ?>
    </main>
    <footer class="app-foot">© <?= date('Y') ?> <?= e(site_name()) ?> · <?= is_uni() ? 'Đề tài: ' . e(uni_project()) : 'Học Toán vừa sức – tiến bộ hơn mỗi ngày' ?></footer>
  </div>
</div>
<div class="toast-stack" id="toasts" aria-live="polite"></div>
<?php $cu = current_user(); if ($cu && in_array($cu['role'], ['teacher', 'admin'], true) && ai_ready()): ?>
<button type="button" class="ag-fab" data-ag-open aria-label="Mở trợ lý AI điều hành"><img src="assets/img/art/robot.webp?v=<?= APP_VERSION ?>" alt=""><span>Trợ lý AI</span></button>
<section class="ag-panel card" data-ag data-url="<?= e(url('agent')) ?>" hidden aria-label="Trợ lý AI điều hành">
  <header><img class="ag-ava" src="assets/img/art/robot.webp?v=<?= APP_VERSION ?>" alt=""><div class="grow"><b>Trợ lý AI điều hành</b><small>Việc thay đổi dữ liệu luôn hỏi bạn trước</small></div>
    <button type="button" class="icon-btn" data-ag-clear title="Xóa cuộc trò chuyện" aria-label="Xóa cuộc trò chuyện"><?= icon('trash') ?></button><button type="button" class="icon-btn" data-ag-close aria-label="Đóng"><?= icon('x') ?></button></header>
  <div class="ag-feed" data-ag-feed><div class="tl-msg ai"><span class="ai-orb sm"><?= icon('sparkle') ?></span><div class="tl-bubble">Chào <?= e(first_name($cu['name'])) ?>! Bạn cần mình làm gì? Ví dụ: <?= is_uni() ? '<i>“Sinh viên nào lớp CSLT26 lâu không học?”</i>, <i>“Tạo đề luyện 10 câu vòng lặp Python cho lớp CSLT26, hạn thứ Sáu”</i>' : '<i>“Em nào lớp 9A lâu không học?”</i>, <i>“Tạo đề luyện 10 câu hệ phương trình cho lớp 9A, hạn thứ Sáu”</i>' ?>.</div></div></div>
  <div class="adv-chips ag-chips">
    <button type="button" data-ag-q="Tổng quan hôm nay thế nào?">Tổng quan hôm nay</button>
    <button type="button" data-ag-q="Em nào chưa nộp bài tập? Nhắc giúp mình.">Nhắc nộp bài tập</button>
    <button type="button" data-ag-q="Học viên hay vướng ở bài nào khi học cùng thầy AI?">Học viên vướng ở đâu?</button>
    <?php if ($cu['role'] === 'admin'): ?><button type="button" data-ag-q="Doanh thu 30 ngày qua thế nào?">Doanh thu 30 ngày</button><?php endif; ?>
  </div>
  <form class="adv-form" data-ag-form data-no-loading><textarea name="text" rows="1" maxlength="2000" placeholder="Nhập việc cần làm…" aria-label="Yêu cầu"></textarea><button class="btn btn-ai btn-sm" type="submit" aria-label="Gửi"><?= icon('send') ?></button></form>
</section>
<?php endif; ?>
<?= katex_scripts() ?>
<?= !empty($GLOBALS['NEED_CODE']) ? code_assets() : '' ?>
<?= !empty($GLOBALS['NEED_MATH_DLG']) ? math_dialogs() : '' ?>
<script src="assets/js/app.js?v=<?= APP_VERSION ?>"></script>
<?php foreach (array_unique($GLOBALS['PAGE_JS'] ?? []) as $js): ?><script src="<?= e($js) ?>?v=<?= APP_VERSION ?>"></script><?php endforeach; ?>
</body>
</html>
<?php
}

function render_flashes(): void
{
    $f = take_flashes();
    if (!$f) return;
    echo '<div class="flash-data" hidden>';
    foreach ($f as $m) {
        echo '<span data-type="' . e($m['type']) . '">' . e($m['msg']) . '</span>';
    }
    echo '</div>';
}

/** Khung trang công khai (trang chủ, đăng nhập) */
function public_start(string $title, string $bodyClass = ''): void
{
    head_tags($title);
    echo '<body class="public ' . e($bodyClass) . '">';
    render_flashes();
}

/** Thanh điều hướng trang công khai (trang chủ, danh mục, trang khóa học) */
function site_header(string $active = ''): void
{
    $user = current_user();
    $links = is_uni()
        ? [['catalog', 'Học phần', url('catalog')], ['model', 'Mô hình người học', url('home') . '#mo-hinh'], ['cycle', 'Chu trình thích ứng', url('home') . '#chu-trinh'], ['how', 'Cách tham gia', url('home') . '#cach-hoc']]
        : [['home', 'Trang chủ', url('home')], ['catalog', 'Khóa học', url('catalog')], ['about', 'Giới thiệu', url('home') . '#gioi-thieu'], ['levels', 'Cấp độ', url('home') . '#cap-do'], ['how', 'Cách học', url('home') . '#cach-hoc']];
    ?>
<header class="site-nav">
  <div class="inner">
    <a class="logo" href="<?= e(url('home')) ?>"><img src="assets/img/logo.png" alt="<?= e(site_name()) ?>"></a>
    <nav class="site-links" aria-label="Điều hướng">
      <?php foreach ($links as [$k, $t, $h]): ?><a href="<?= e($h) ?>"<?= $k === $active ? ' class="on" aria-current="page"' : '' ?>><?= e($t) ?></a><?php endforeach; ?>
      <?php if ($user): ?><a class="only-m m-cta" href="<?= e(url('dashboard')) ?>">Vào trang học</a>
      <?php elseif (is_uni()): ?><a class="only-m m-cta" href="<?= e(url('login')) ?>">Đăng nhập</a>
      <?php else: ?><a class="only-m m-cta" href="<?= e(url('register')) ?>">Đăng ký miễn phí</a><?php endif; ?>
    </nav>
    <div class="cta">
      <?php if ($user): ?>
        <a class="btn btn-primary" href="<?= e(url('dashboard')) ?>"><?= icon('grid') ?><span class="hide-sm">Vào trang học</span></a>
      <?php else: ?>
        <?php if (is_uni()): ?><a class="btn btn-primary" href="<?= e(url('login')) ?>"><?= icon('arrow-right') ?>Đăng nhập</a>
        <?php else: ?><a class="btn btn-outline hide-xs" href="<?= e(url('register')) ?>">Đăng ký</a>
        <a class="btn btn-red" href="<?= e(url('login')) ?>"><?= icon('user') ?>Đăng nhập</a><?php endif; ?>
      <?php endif; ?>
      <button type="button" class="nav-burger" data-nav-toggle aria-label="Mở menu" aria-expanded="false"><?= icon('menu') ?></button>
    </div>
  </div>
</header>
<?php
}

function site_footer(): void
{
    ?>
<footer class="site-foot<?= is_uni() ? '' : ' vfoot' ?>">
  <?php if (!is_uni()): ?><svg class="vf-wave" viewBox="0 0 1440 100" preserveAspectRatio="none" aria-hidden="true"><path d="M0 50 C 240 0, 520 10, 760 46 S 1220 96, 1440 36 L1440 100 L0 100 Z" fill="#F8FBFF" opacity=".25"/><path d="M0 70 C 260 30, 520 34, 760 64 S 1220 100, 1440 60 L1440 100 L0 100 Z" fill="#F8FBFF"/></svg><?php endif; ?>
  <div class="wrap">
    <?php if (is_uni()): ?>
    <img src="assets/img/logo.png" alt="<?= e(site_name()) ?>">
    <nav class="foot-links"><a href="<?= e(url('catalog')) ?>">Học phần</a><a href="<?= e(url('home')) ?>#mo-hinh">Mô hình người học</a><a href="<?= e(url('home')) ?>#cach-hoc">Cách tham gia</a><a href="<?= e(url('login')) ?>">Đăng nhập</a><a href="<?= e(url('privacy')) ?>">Chính sách dữ liệu</a></nav>
    <span>© <?= date('Y') ?> <?= e(site_name()) ?> · Hệ thống phục vụ thử nghiệm sư phạm, dữ liệu chỉ dùng cho học tập và nghiên cứu</span>
    <?php else: ?>
    <div class="vf-grid">
      <div class="vf-brand"><span class="vf-logo"><img src="assets/img/logo.png" alt="<?= e(site_name()) ?>"></span><p>Học Toán theo mô hình học tập thích ứng: bài test đầu vào, lớp cấp độ, đề vừa sức và thầy AI kèm từng bước.</p></div>
      <div><h4>Học tập</h4><a href="<?= e(url('catalog')) ?>">Khóa học</a><a href="<?= e(url('home')) ?>#cap-do">Lớp cấp độ</a><a href="<?= e(url('home')) ?>#cach-hoc">Cách học</a></div>
      <div><h4>Tài khoản</h4><a href="<?= e(url('register')) ?>">Đăng ký</a><a href="<?= e(url('login')) ?>">Đăng nhập</a><a href="<?= e(url('privacy')) ?>">Chính sách &amp; điều khoản</a></div>
      <div><h4>Liên hệ</h4><?php if (setting('mail_address')): ?><a href="https://www.google.com/maps/search/?api=1&amp;query=<?= e(rawurlencode(setting('mail_address'))) ?>" target="_blank" rel="noopener"><?= icon('map') ?><?= e(setting('mail_address')) ?></a><?php endif; ?><?php if (setting('contact_phone')): ?><a href="tel:<?= e(preg_replace('/[^0-9+]/', '', setting('contact_phone'))) ?>"><?= icon('message') ?><?= e(setting('contact_phone')) ?></a><?php endif; ?><?php if (setting('contact_email')): ?><a href="mailto:<?= e(setting('contact_email')) ?>"><?= icon('mail') ?><?= e(setting('contact_email')) ?></a><?php endif; ?><a href="<?= e(url('home')) ?>"><?= icon('globe') ?><?= e($_SERVER['HTTP_HOST'] ?? site_name()) ?></a></div>
    </div>
    <span class="vf-copy">© <?= date('Y') ?> <?= e(site_name()) ?> · Học Toán vừa sức – tiến bộ hơn mỗi ngày</span>
    <?php endif; ?>
  </div>
</footer>
<?php
}

/** Dải sóng trang trí (đồng + nền kem) ở cạnh dưới một khối tối */
function wave_divider(string $fill = '#F5F6F8', string $cls = ''): string
{
    if ($fill === '#F5F6F8' && !is_uni()) $fill = '#F8FBFF';
    return '<svg class="wv ' . e($cls) . '" viewBox="0 0 1440 140" preserveAspectRatio="none" aria-hidden="true"><defs><linearGradient id="wvg" x1="0" x2="1">' . (is_uni() ? '<stop offset="0" stop-color="#E9C6A3"/><stop offset=".5" stop-color="#C07A48"/><stop offset="1" stop-color="#8E5129"/>' : '<stop offset="0" stop-color="#93C5FD"/><stop offset=".5" stop-color="#67E8F9"/><stop offset="1" stop-color="#5EEAD4"/>') . '</linearGradient></defs>'
        . '<path d="M0 70 C 240 10, 480 10, 720 60 S 1200 120, 1440 40 L1440 64 C 1200 140, 960 90, 720 82 S 240 34, 0 96 Z" fill="url(#wvg)" opacity=".95"><animate attributeName="d" dur="11s" repeatCount="indefinite" calcMode="spline" keySplines=".45 0 .55 1;.45 0 .55 1" keyTimes="0;.5;1" values="M0 70 C 240 10, 480 10, 720 60 S 1200 120, 1440 40 L1440 64 C 1200 140, 960 90, 720 82 S 240 34, 0 96 Z;M0 58 C 260 22, 500 0, 720 50 S 1180 106, 1440 54 L1440 78 C 1180 128, 960 78, 720 72 S 260 46, 0 84 Z;M0 70 C 240 10, 480 10, 720 60 S 1200 120, 1440 40 L1440 64 C 1200 140, 960 90, 720 82 S 240 34, 0 96 Z"/></path>'
        . '<path d="M0 100 C 240 50, 480 60, 720 96 S 1200 140, 1440 80 L1440 140 L0 140 Z" fill="' . e($fill) . '"><animate attributeName="d" dur="14s" repeatCount="indefinite" calcMode="spline" keySplines=".45 0 .55 1;.45 0 .55 1" keyTimes="0;.5;1" values="M0 100 C 240 50, 480 60, 720 96 S 1200 140, 1440 80 L1440 140 L0 140 Z;M0 92 C 260 62, 500 48, 720 88 S 1180 128, 1440 92 L1440 140 L0 140 Z;M0 100 C 240 50, 480 60, 720 96 S 1200 140, 1440 80 L1440 140 L0 140 Z"/></path></svg>';
}

/** Nút "Tư vấn AI" nổi trên các trang công khai */
function advisor_widget(): string
{
    if (!ai_ready() || setting('advisor_enabled', '1') !== '1') return '';
    if (is_uni()) return advisor_widget_uni();
    return '<div class="adv" data-advisor data-url="' . e(url('advisor')) . '">'
        . '<button type="button" class="adv-fab" data-adv-open aria-expanded="false"><img src="assets/img/art/robot.webp?v=' . APP_VERSION . '" alt=""><span>Tư vấn chọn khóa học</span></button>'
        . '<section class="adv-panel card" hidden aria-label="Tư vấn khóa học bằng AI"><header><img class="ag-ava" src="assets/img/art/robot.webp?v=' . APP_VERSION . '" alt=""><div class="grow"><b>Tư vấn viên AI</b><small>Hỏi gì cũng được: học gì, khóa nào hợp, học phí…</small></div><button type="button" class="icon-btn" data-adv-clear title="Bắt đầu cuộc trò chuyện mới" aria-label="Xóa cuộc trò chuyện">' . icon('refresh') . '</button><button type="button" class="icon-btn" data-adv-close aria-label="Đóng">' . icon('x') . '</button></header>'
        . '<div class="adv-feed" data-adv-feed><div class="tl-msg ai"><span class="ai-orb sm">' . icon('sparkle') . '</span><div class="tl-bubble">Chào bạn! Bạn (hoặc con bạn) đang học lớp mấy và muốn cải thiện môn nào? Mình sẽ gợi ý khóa học phù hợp nhé.</div></div></div>'
        . '<div class="adv-chips"><button type="button" data-adv-q="Con tôi học lớp 9, sắp thi vào 10, nên học khóa nào?">Ôn thi vào 10</button><button type="button" data-adv-q="Có khóa nào miễn phí không?">Khóa miễn phí</button><button type="button" data-adv-q="Học với thầy AI thì học thế nào?">Thầy AI dạy thế nào?</button></div>'
        . '<form class="adv-form" data-adv-form data-no-loading><input type="text" name="q" maxlength="500" placeholder="Nhập câu hỏi…" autocomplete="off" aria-label="Câu hỏi"><button class="btn btn-ai btn-sm" type="submit">' . icon('send') . '</button></form></section></div>';
}

/** Trợ lý AI nổi trên trang công khai của bản đại học: giải đáp về đề tài, học phần, Phiếu tự đánh giá, cách dùng hệ thống */
function advisor_widget_uni(): string
{
    $r = 'assets/img/art/robot.webp?v=' . APP_VERSION;
    return '<div class="adv" data-advisor data-url="' . e(url('advisor')) . '">'
        . '<button type="button" class="adv-fab" data-adv-open aria-expanded="false"><img src="' . $r . '" alt=""><span>Hỏi trợ lý AI</span></button>'
        . '<section class="adv-panel card" hidden aria-label="Trợ lý AI"><header><img class="ag-ava" src="' . $r . '" alt=""><div class="grow"><b>Trợ lý AI</b><small>Hỏi về học phần, Phiếu tự đánh giá, cách dùng hệ thống…</small></div><button type="button" class="icon-btn" data-adv-clear title="Bắt đầu cuộc trò chuyện mới" aria-label="Xóa cuộc trò chuyện">' . icon('refresh') . '</button><button type="button" class="icon-btn" data-adv-close aria-label="Đóng">' . icon('x') . '</button></header>'
        . '<div class="adv-feed" data-adv-feed><div class="tl-msg ai"><span class="ai-orb sm">' . icon('sparkle') . '</span><div class="tl-bubble">Chào bạn! Mình là trợ lý của ' . e(site_name()) . '. Bạn muốn tìm hiểu về học phần, Phiếu tự đánh giá hay cách đăng nhập vào hệ thống?</div></div></div>'
        . '<div class="adv-chips"><button type="button" data-adv-q="Phiếu tự đánh giá là gì, làm mất bao lâu?">Phiếu tự đánh giá</button><button type="button" data-adv-q="Mình đăng nhập vào hệ thống thế nào?">Cách đăng nhập</button><button type="button" data-adv-q="Mô hình người học và cảnh báo thích ứng là gì?">Mô hình người học</button></div>'
        . '<form class="adv-form" data-adv-form data-no-loading><input type="text" name="q" maxlength="500" placeholder="Nhập câu hỏi…" autocomplete="off" aria-label="Câu hỏi"><button class="btn btn-ai btn-sm" type="submit">' . icon('send') . '</button></form></section></div>';
}

function public_end(): void
{
    echo '<div class="toast-stack" id="toasts" aria-live="polite"></div>';
    echo katex_scripts() . '<script src="assets/js/app.js?v=' . APP_VERSION . '"></script></body></html>';
}

function render_error(int $code, string $msg): void
{
    public_start('Lỗi ' . $code, 'error-page');
    ?>
    <main class="error-wrap">
      <div class="error-card" data-anim>
        <img src="assets/img/logo.png" alt="" class="error-logo">
        <?php if ($code === 503): ?>
          <div class="maint-ic"><?= icon('settings') ?></div>
          <h1>Đang bảo trì</h1>
          <p><?= e($msg) ?></p>
          <a class="btn btn-ghost" href="<?= e(url('login')) ?>"><?= icon('user') ?>Đăng nhập quản trị</a>
        <?php else: ?>
        <div class="error-code"><?= $code ?></div>
        <h1><?= $code === 404 ? 'Không tìm thấy trang' : ($code === 403 ? 'Không có quyền truy cập' : 'Đã có lỗi xảy ra') ?></h1>
        <p><?= e($msg) ?></p>
        <a class="btn btn-primary" href="<?= e(current_user() ? url('dashboard') : url('home')) ?>"><?= icon('arrow-left') ?>Quay lại</a>
        <?php endif; ?>
      </div>
    </main>
    <?php
    public_end();
}

/** Tiêu đề trang với nút hành động bên phải */
function page_head(string $title, string $sub = '', string $actions = '', string $crumbs = ''): void
{
    echo '<div class="page-head" data-anim>';
    echo '<div>' . $crumbs . '<h1>' . e($title) . '</h1>' . ($sub !== '' ? '<p>' . $sub . '</p>' : '') . '</div>';
    if ($actions !== '') echo '<div class="page-actions">' . $actions . '</div>';
    echo '</div>';
}

function crumbs(array $items): string
{
    $out = [];
    foreach ($items as $label => $href) {
        $out[] = $href ? '<a href="' . e($href) . '">' . e($label) . '</a>' : '<span>' . e($label) . '</span>';
    }
    return '<nav class="crumbs" aria-label="Đường dẫn">' . implode(icon('chevron-right'), $out) . '</nav>';
}

/** Thanh công cụ chèn công thức Toán (LaTeX), ký hiệu Hóa học, đồ thị và ảnh cho các ô nhập có thuộc tính data-math */
function math_toolbar(bool $withMedia = true): string
{
    $groups = [
        [['$\square$', '$|$', 'Công thức (đặt giữa hai dấu $)'], ['$x^{2}$', '^{|}', 'Lũy thừa / số mũ'], ['$x_{n}$', '_{|}', 'Chỉ số dưới'], ['$\frac{a}{b}$', '\frac{|}{}', 'Phân số'],
         ['$\sqrt{x}$', '\sqrt{|}', 'Căn bậc hai'], ['$\sqrt[n]{x}$', '\sqrt[3]{|}', 'Căn bậc n'], ['$|x|$', '\left| | \right|', 'Giá trị tuyệt đối']],
        [['$\le$', '\le ', 'Nhỏ hơn hoặc bằng'], ['$\ge$', '\ge ', 'Lớn hơn hoặc bằng'], ['$\ne$', '\ne ', 'Khác'], ['$\pm$', '\pm ', 'Cộng trừ'], ['$\times$', '\times ', 'Nhân'],
         ['$\cdot$', '\cdot ', 'Chấm nhân'], ['$\div$', '\div ', 'Chia'], ['$\infty$', '\infty', 'Vô cực'], ['$\pi$', '\pi', 'Pi'], ['$\Delta$', '\Delta', 'Delta'], ['$\alpha$', '\alpha', 'Alpha'], ['$^{\circ}$', '^{\circ}', 'Độ']],
        [['$\Rightarrow$', '\Rightarrow ', 'Suy ra'], ['$\Leftrightarrow$', '\Leftrightarrow ', 'Tương đương'], ['$\in$', '\in ', 'Thuộc'], ['$\mathbb{R}$', '\mathbb{R}', 'Tập số thực'],
         ['$\begin{cases}\\\\\end{cases}$', '\begin{cases} | \\\\  \end{cases}', 'Hệ phương trình'], ['$\overrightarrow{AB}$', '\overrightarrow{|}', 'Vectơ'], ['$\widehat{A}$', '\widehat{|}', 'Góc'],
         ['$\int$', '\int_{a}^{b} | \,dx', 'Tích phân'], ['$\sum$', '\sum_{i=1}^{n} |', 'Tổng'], ['$\lim$', '\lim_{x \to |}', 'Giới hạn'], ['$\log$', '\log_{|}', 'Lôgarit'], ['$\ce{H2O}$', '\ce{|}', 'Công thức Hóa học (vd: 2H2 + O2 -> 2H2O)']],
    ];
    $h = '<div class="math-bar" data-math-toolbar>';
    foreach ($groups as $g) {
        $h .= '<div class="math-group">';
        foreach ($g as [$label, $ins, $title]) $h .= '<button type="button" class="mbtn" data-ins="' . e($ins) . '" title="' . e($title) . '">' . e($label) . '</button>';
        $h .= '</div>';
    }
    if ($withMedia) {
        $h .= '<div class="math-group"><button type="button" class="mbtn wide" data-graph-open title="Chèn đồ thị hàm số">' . icon('activity') . 'Đồ thị</button>'
            . '<label class="mbtn wide" title="Chèn ảnh (hoặc dán ảnh bằng Ctrl+V)">' . icon('upload') . 'Ảnh<input type="file" accept="image/*" data-img-upload hidden></label></div>';
    }
    return $h . '<a class="math-help" href="#" data-math-help>Hướng dẫn gõ công thức</a></div>';
}

/** Hộp thoại chèn đồ thị và hướng dẫn công thức (đặt một lần ở trang có trình soạn) */
function math_dialogs(): string
{
    ob_start(); ?>
<dialog class="modal" id="graph-dlg" aria-labelledby="graph-dlg-title">
  <div class="modal-head"><h2 id="graph-dlg-title">Chèn đồ thị hàm số</h2><button type="button" class="btn btn-ghost btn-icon btn-sm" data-modal-close aria-label="Đóng"><?= icon('x') ?></button></div>
  <div class="modal-body form">
    <div class="field"><label for="g-funcs">Hàm số (mỗi dòng một hàm)</label><textarea id="g-funcs" rows="3" placeholder="x^2 - 2x&#10;2x + 1" spellcheck="false"></textarea>
      <span class="hint">Viết theo x: <code>x^2</code>, <code>2x+1</code>, <code>sqrt(x)</code>, <code>1/x</code>, <code>abs(x)</code>, <code>sin(x)</code>, <code>ln(x)</code>, <code>pi</code>. Điểm đánh dấu: dòng <code>A(1;-1)</code>.</span></div>
    <div class="grid g-4" style="gap:10px">
      <div class="field"><label for="g-x1">x từ</label><input id="g-x1" type="number" value="-5" step="any"></div>
      <div class="field"><label for="g-x2">đến</label><input id="g-x2" type="number" value="5" step="any"></div>
      <div class="field"><label for="g-y1">y từ</label><input id="g-y1" type="number" placeholder="tự động" step="any"></div>
      <div class="field"><label for="g-y2">đến</label><input id="g-y2" type="number" placeholder="tự động" step="any"></div>
    </div>
    <div class="graph-preview" data-graph-preview></div>
  </div>
  <div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close>Hủy</button><button type="button" class="btn btn-primary" data-graph-insert><?= icon('check') ?>Chèn đồ thị</button></div>
</dialog>
<dialog class="modal" id="math-help" aria-labelledby="math-help-title">
  <div class="modal-head"><h2 id="math-help-title">Cách gõ công thức</h2><button type="button" class="btn btn-ghost btn-icon btn-sm" data-modal-close aria-label="Đóng"><?= icon('x') ?></button></div>
  <div class="modal-body small" style="line-height:1.9">
    <p style="margin-top:0">Đặt công thức giữa hai dấu <code>$</code> (cùng dòng) hoặc <code>$$</code> (đứng riêng, căn giữa). Bấm các nút trên thanh công cụ để chèn nhanh.</p>
    <table class="table"><tbody>
      <?php foreach ([['$x^2 + y^2$', 'x^2 + y^2'], ['$\frac{a+b}{2}$', '\frac{a+b}{2}'], ['$\sqrt{x-1}$', '\sqrt{x-1}'], ['$x_1, x_2$', 'x_1, x_2'], ['$x \le 3$', 'x \le 3'], ['$\begin{cases} x+y=5 \\\\ x-y=1 \end{cases}$', '\begin{cases} x+y=5 \\\\ x-y=1 \end{cases}'], ['$\int_0^1 x^2\,dx$', '\int_0^1 x^2\,dx'], ['$\ce{2H2 + O2 -> 2H2O}$', '\ce{2H2 + O2 -> 2H2O}']] as [$show, $code]): ?>
        <tr><td style="width:45%"><?= e($show) ?></td><td><code class="no-math">$<?= e($code) ?>$</code></td></tr>
      <?php endforeach; ?>
    </tbody></table>
    <p>Đồ thị: <code class="no-math">[[graph f=x^2-2x; g=2x+1; x=-3:5]]</code> · Ảnh: <code class="no-math">![mô tả](đường dẫn)</code></p>
  </div>
</dialog>
<?php return (string)ob_get_clean();
}

/** Thư viện vẽ công thức (KaTeX, kèm ký hiệu Hóa học mhchem) — chạy offline, không cần mạng */
/** Trình soạn code (CodeMirror) và bộ chạy Python (Pyodide trong Web Worker) — chỉ nạp khi trang có câu lập trình */
function code_assets(): string
{
    $v = 'assets/vendor/codemirror/';
    return '<link rel="stylesheet" href="' . $v . 'codemirror.css"><script src="' . $v . 'codemirror.js"></script><script src="' . $v . 'python.js"></script><script src="' . $v . 'matchbrackets.js"></script><script src="' . $v . 'closebrackets.js"></script><script src="' . $v . 'active-line.js"></script>'
        . '<script>window.PY_WORKER = "assets/js/pyworker.js?v=' . APP_VERSION . '";</script>';
}

function katex_scripts(): string
{
    return '<script src="assets/vendor/katex/katex.min.js"></script><script src="assets/vendor/katex/mhchem.min.js"></script><script src="assets/vendor/katex/auto-render.min.js"></script>';
}
