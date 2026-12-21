<?php
/**
 * Trung tâm học online: ghi danh tự do, bán khóa học, mã giảm giá, thanh toán chuyển khoản VietQR,
 * tự xác nhận qua webhook ngân hàng (SePay / Casso) hoặc admin bấm xác nhận.
 */

function store_on(): bool { return setting('store_enabled', '1') === '1'; }

/** Bán khóa học có phí (mặc định tắt: mọi khóa công khai đều ghi danh miễn phí) */
function sell_on(): bool { return setting('sell_enabled', '0') === '1'; }

function money(int $n): string { return $n <= 0 ? 'Miễn phí' : number_format($n, 0, ',', '.') . 'đ'; }

/** Giá đang bán (ưu tiên giá khuyến mãi) */
function course_price(array $co): int
{
    if (!sell_on()) return 0;
    $p = (int)($co['price'] ?? 0);
    $s = $co['sale_price'] ?? null;
    return ($s !== null && $s !== '' && (int)$s < $p) ? (int)$s : $p;
}

function price_html(array $co, string $cls = ''): string
{
    $now = course_price($co);
    $list = sell_on() ? (int)($co['price'] ?? 0) : 0;
    if ($now <= 0) return '<span class="price free ' . $cls . '">Miễn phí</span>';
    $h = '<span class="price ' . $cls . '"><b>' . money($now) . '</b>';
    if ($now < $list) $h .= '<s>' . money($list) . '</s><span class="price-off">-' . (int)round(100 - $now * 100 / $list) . '%</span>';
    return $h . '</span>';
}

/** Truy vấn con: mã các khóa học sinh được học (qua lớp hoặc tự ghi danh). Cần 2 tham số: [uid, uid] */
function student_courses_sql(): string
{
    return "(SELECT cc.course_id FROM class_courses cc JOIN class_students cs ON cs.class_id = cc.class_id JOIN classes cl ON cl.id = cc.class_id AND cl.status = 'active' WHERE cs.student_id = ?
             UNION SELECT en.course_id FROM enrollments en WHERE en.user_id = ? AND (en.expires_at IS NULL OR en.expires_at > NOW()))";
}

function enrollment(int $uid, int $courseId): ?array
{
    return row('SELECT * FROM enrollments WHERE user_id = ? AND course_id = ? AND (expires_at IS NULL OR expires_at > NOW())', [$uid, $courseId]);
}

function enroll(int $uid, int $courseId, string $source = 'free', ?int $orderId = null): void
{
    $days = (int)val('SELECT access_days FROM courses WHERE id = ?', [$courseId]);
    $exp = $days > 0 ? date('Y-m-d H:i:s', time() + $days * 86400) : null;
    q('INSERT INTO enrollments (user_id, course_id, source, order_id, expires_at) VALUES (?, ?, ?, ?, ?)
       ON DUPLICATE KEY UPDATE source = VALUES(source), order_id = COALESCE(VALUES(order_id), order_id), expires_at = VALUES(expires_at), created_at = IF(expires_at IS NOT NULL AND expires_at < NOW(), NOW(), created_at)',
      [$uid, $courseId, $source, $orderId, $exp]);
}

/** Khóa học công khai trên cửa hàng */
function store_courses(string $where = '1=1', array $params = [], string $order = 'co.featured DESC, n_students DESC, s.sort_order, g.sort_order, co.id DESC', int $limit = 60): array
{
    return rows("SELECT co.*, s.name subject_name, s.color subject_color, s.icon subject_icon, g.name grade_name, g.sort_order grade_order, IF(t.role = 'admin', NULL, t.name) teacher_name,
                        (SELECT COUNT(*) FROM enrollments en WHERE en.course_id = co.id) n_students,
                        (SELECT COUNT(*) FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = co.id AND l.status = 'published') n_lessons,
                        (SELECT ROUND(AVG(r.rating), 1) FROM course_reviews r WHERE r.course_id = co.id AND r.hidden = 0) rating,
                        (SELECT COUNT(*) FROM course_reviews r WHERE r.course_id = co.id AND r.hidden = 0) n_reviews
                   FROM courses co LEFT JOIN subjects s ON s.id = co.subject_id LEFT JOIN grades g ON g.id = co.grade_id LEFT JOIN users t ON t.id = co.teacher_id
                  WHERE co.listed = 1 AND co.status = 'published' AND $where ORDER BY $order LIMIT $limit", $params);
}

/** Ảnh bìa mặc định riêng cho từng khóa (Toán theo khối hoặc khóa Bồi dưỡng AI), dùng khi chưa tải ảnh bìa */
function course_default_cover(array $co): ?string
{
    $t = ($co['title'] ?? '') . ' ' . ($co['grade_name'] ?? '') . ' ' . ($co['subject_name'] ?? '');
    if (preg_match('/AI\s*Agent|Trí tuệ nhân tạo|Bồi dưỡng Giảng viên|Bồi dưỡng Giáo viên/iu', $t)) {
        foreach (['webp', 'jpg', 'png'] as $ext) {
            if (is_file(ROOT . '/assets/img/cover/ai_giangvien.' . $ext)) return 'assets/img/cover/ai_giangvien.' . $ext . '?v=' . APP_VERSION;
        }
    }
    if (!preg_match('/Toán\s*(\d{1,2})|lớp\s*(\d{1,2})/iu', $t, $m) || !preg_match('/Toán/iu', $t)) return null;
    $g = (int)($m[1] ?: $m[2]);
    foreach (['webp', 'jpg', 'png'] as $ext) {
        if (is_file(ROOT . '/assets/img/cover/toan' . $g . '.' . $ext)) return 'assets/img/cover/toan' . $g . '.' . $ext . '?v=' . APP_VERSION;
    }
    return null;
}

function course_cover_src(array $co): ?string
{
    return !empty($co['cover']) ? $co['cover'] : course_default_cover($co);
}

function course_cover(array $co, string $cls = ''): string
{
    if ($src = course_cover_src($co)) return '<div class="cover ' . $cls . '"><img src="' . e($src) . '" alt="" loading="lazy"></div>';
    $c = preg_match('/^#[0-9a-f]{6}$/i', (string)($co['subject_color'] ?? '')) ? $co['subject_color'] : '#1D3B9A';
    $g = preg_match('/(\d{1,2})\s*$/', (string)($co['grade_name'] ?? ''), $m) ? (int)$m[1] : 0;
    if ($g) $c = ['#2F6FDE', '#E0712B', '#1C9A6B', '#8B4FD8', '#D43F6A', '#1B8FB3', '#C9822B', '#4C5BD4', '#2E8B57', '#B5452F', '#6D4BC2', '#1F2537'][($g - 1) % 12];
    return '<div class="cover gen ' . $cls . '" style="--c:' . $c . '"><span class="cover-ic">' . icon($co['subject_icon'] ?: 'book-open') . '</span>'
        . ($g ? '<span class="cover-g"><small>Lớp</small><b>' . $g . '</b></span>' : '') . '<span class="cover-t">' . e($co['subject_name'] ?? '') . '</span></div>';
}

function stars(float $r): string
{
    $h = '<span class="stars" aria-label="' . $r . ' trên 5 sao">';
    for ($i = 1; $i <= 5; $i++) $h .= '<i class="' . ($r >= $i - 0.25 ? 'on' : ($r >= $i - 0.75 ? 'half' : '')) . '">★</i>';
    return $h . '</span>';
}

function course_card(array $co, ?int $uid = null): string
{
    $mine = $uid && enrollment($uid, (int)$co['id']);
    $h = '<a class="card hover shop-card" href="' . e(url('c', ['id' => $co['id']])) . '" data-anim data-search="' . e($co['title'] . ' ' . ($co['subject_name'] ?? '') . ' ' . ($co['grade_name'] ?? '') . ' ' . ($co['teacher_name'] ?? '')) . '">'
        . course_cover($co) . '<div class="shop-body"><div class="row small muted">' . e($co['subject_name'] ?? '') . ($co['grade_name'] ? ' · ' . e($co['grade_name']) : '') . '</div>'
        . '<h3>' . e($co['title']) . '</h3><div class="small muted">' . e($co['teacher_name'] ?: 'Đội ngũ ' . site_name()) . '</div><div class="shop-meta small">'
        . ((int)$co['n_reviews'] ? '<span>' . stars((float)$co['rating']) . ' <b>' . $co['rating'] . '</b> (' . (int)$co['n_reviews'] . ')</span>' : '')
        . '<span>' . icon('book-open') . (int)$co['n_lessons'] . ' bài</span>' . ((int)$co['n_students'] ? '<span>' . icon('users') . num((int)$co['n_students']) . ' học viên</span>' : '') . '</div>'
        . '<div class="shop-foot">' . ($mine ? '<span class="badge b-green">' . icon('check') . 'Đã ghi danh</span>' : price_html($co)) . '</div></div></a>';
    return $h;
}

/* ---------------- Mã giảm giá ---------------- */
/** Trả về [coupon, số tiền giảm] hoặc chuỗi lỗi */
function coupon_apply(string $code, array $co, int $price)
{
    $code = strtoupper(trim($code));
    if ($code === '') return [null, 0];
    $c = row('SELECT * FROM coupons WHERE code = ?', [$code]);
    if (!$c || !$c['active']) return 'Mã giảm giá không đúng.';
    if ($c['expires_at'] && strtotime($c['expires_at']) < time()) return 'Mã giảm giá đã hết hạn.';
    if ((int)$c['max_uses'] > 0 && (int)$c['used'] >= (int)$c['max_uses']) return 'Mã giảm giá đã hết lượt dùng.';
    if ($c['course_id'] && (int)$c['course_id'] !== (int)$co['id']) return 'Mã này không áp dụng cho khóa học này.';
    $off = (int)$c['percent'] ? (int)round($price * (int)$c['percent'] / 100 / 1000) * 1000 : (int)$c['amount_off'];
    return [$c, max(0, min($price, $off))];
}

/* ---------------- Đơn hàng ---------------- */
function order_find(string $code): ?array { return row('SELECT * FROM orders WHERE code = ?', [strtoupper($code)]); }

function order_new_code(): string
{
    $pre = preg_replace('/[^A-Z0-9]/', '', strtoupper(setting('pay_prefix', 'HLS'))) ?: 'HLS';
    do { $c = $pre . random_int(100000, 999999); } while (val('SELECT 1 FROM orders WHERE code = ?', [$c]));
    return $c;
}

/** Tạo (hoặc cập nhật) đơn chờ thanh toán của học viên cho một khóa */
function order_create(array $u, array $co, string $couponCode = ''): array
{
    $price = course_price($co);
    $ap = coupon_apply($couponCode, $co, $price);
    if (is_string($ap)) throw new RuntimeException($ap);
    [$cp, $off] = $ap;
    $amount = $price - $off;
    $o = row("SELECT * FROM orders WHERE user_id = ? AND course_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1", [$u['id'], $co['id']]);
    $data = ['list_price' => $price, 'discount' => $off, 'amount' => $amount, 'coupon_id' => $cp['id'] ?? null];
    if ($o) { update('orders', $data, 'id = ?', [$o['id']]); $id = (int)$o['id']; }
    else {
        $id = insert('orders', $data + ['code' => order_new_code(), 'user_id' => $u['id'], 'course_id' => $co['id']]);
        $admins = array_map('intval', array_column(rows("SELECT id FROM users WHERE role = 'admin' AND status = 'active'"), 'id'));
        if ($amount > 0) notify($admins, 'Đơn mới: ' . $co['title'], $u['name'] . ' đặt mua · ' . money($amount), url('a_orders'), 'info');
    }
    $o = row('SELECT * FROM orders WHERE id = ?', [$id]);
    if ($amount <= 0) order_mark_paid($o, null, 0, 'Mã giảm giá 100%');
    return row('SELECT * FROM orders WHERE id = ?', [$id]);
}

/** Ghi nhận đã thanh toán → mở khóa học ngay, báo học viên */
function order_mark_paid(array $o, ?int $by, ?int $paidAmount = null, string $ref = ''): bool
{
    if ($o['status'] === 'paid') return false;
    $n = q("UPDATE orders SET status = 'paid', paid_at = NOW(), paid_amount = ?, bank_ref = ?, confirmed_by = ? WHERE id = ? AND status <> 'paid'",
        [$paidAmount ?? $o['amount'], $ref !== '' ? mb_substr($ref, 0, 120) : null, $by, $o['id']])->rowCount();
    if (!$n) return false;
    if ($o['coupon_id']) q('UPDATE coupons SET used = used + 1 WHERE id = ?', [$o['coupon_id']]);
    enroll((int)$o['user_id'], (int)$o['course_id'], 'paid', (int)$o['id']);
    $co = row('SELECT id, title FROM courses WHERE id = ?', [$o['course_id']]);
    notify([(int)$o['user_id']], 'Đã mở khóa: ' . $co['title'], 'Thanh toán đơn ' . $o['code'] . ' thành công. Chúc bạn học tốt!', url('course', ['id' => $co['id']]), 'success');
    if (function_exists('mail_user')) {
        try { mail_user((int)$o['user_id'], 'Đã mở khóa học: ' . $co['title'], 'Thanh toán thành công!', '<p>Trung tâm đã nhận thanh toán đơn <b>' . e($o['code']) . '</b> (' . money((int)($paidAmount ?? $o['amount'])) . ').</p><p>Khóa học <b>' . e($co['title']) . '</b> đã được mở cho bạn. Chúc bạn học tốt!</p>', 'Vào học ngay', url('course', ['id' => $co['id']])); }
        catch (Throwable $e) { log_error($e); }
    }
    return true;
}

/** Ảnh mã QR chuyển khoản (chuẩn VietQR, quét bằng mọi app ngân hàng) */
function vietqr_url(array $o): ?string
{
    $bin = preg_replace('/\D/', '', setting('bank_bin'));
    $acc = preg_replace('/[^0-9A-Za-z]/', '', setting('bank_account'));
    if ($bin === '' || $acc === '') return null;
    return 'https://img.vietqr.io/image/' . $bin . '-' . $acc . '-compact2.png?' . http_build_query(['amount' => (int)$o['amount'], 'addInfo' => $o['code'], 'accountName' => setting('bank_holder')]);
}

/** Ngân hàng phổ biến (mã BIN theo NAPAS) */
function vn_banks(): array
{
    return ['970436' => 'Vietcombank', '970415' => 'VietinBank', '970418' => 'BIDV', '970405' => 'Agribank', '970422' => 'MB Bank', '970407' => 'Techcombank',
        '970416' => 'ACB', '970432' => 'VPBank', '970423' => 'TPBank', '970403' => 'Sacombank', '970437' => 'HDBank', '970441' => 'VIB', '970443' => 'SHB',
        '970448' => 'OCB', '970426' => 'MSB', '970454' => 'Bản Việt', '970431' => 'Eximbank', '970440' => 'SeABank', '970428' => 'Nam A Bank', '963388' => 'Timo / BVBank', '970449' => 'LPBank'];
}

/**
 * Webhook biến động số dư: tìm mã đơn trong nội dung chuyển khoản, đủ tiền thì mở khóa tự động.
 * Hỗ trợ dữ liệu của SePay ({content, transferAmount, transferType, referenceCode}) và Casso ({data:[{description, amount}]}).
 */
function pay_hook_process(array $payload): array
{
    $items = isset($payload['data']) && is_array($payload['data']) ? (array_is_list_compat($payload['data']) ? $payload['data'] : [$payload['data']]) : [$payload];
    $res = [];
    $pre = preg_replace('/[^A-Z0-9]/', '', strtoupper(setting('pay_prefix', 'HLS'))) ?: 'HLS';
    foreach ($items as $it) {
        if (($it['transferType'] ?? 'in') !== 'in') continue;
        $text = strtoupper((string)($it['content'] ?? $it['description'] ?? $it['code'] ?? ''));
        $amount = (int)($it['transferAmount'] ?? $it['amount'] ?? 0);
        $ref = (string)($it['referenceCode'] ?? $it['tid'] ?? $it['id'] ?? '');
        if (!preg_match('/' . preg_quote($pre, '/') . '\s*(\d{6})/', $text, $m)) { $res[] = ['skip' => 'no_code']; continue; }
        $o = order_find($pre . $m[1]);
        if (!$o) { $res[] = ['skip' => 'unknown', 'code' => $pre . $m[1]]; continue; }
        if ($amount < (int)$o['amount']) {
            q('UPDATE orders SET note = ? WHERE id = ?', ['Nhận ' . money($amount) . ' (thiếu so với ' . money((int)$o['amount']) . ')', $o['id']]);
            $res[] = ['code' => $o['code'], 'skip' => 'short']; continue;
        }
        $res[] = ['code' => $o['code'], 'paid' => order_mark_paid($o, null, $amount, 'Tự động · ' . $ref)];
    }
    return $res;
}

/* ---------------- Đánh giá ---------------- */
function course_rating(int $courseId): array
{
    $r = row('SELECT ROUND(AVG(rating), 1) avg, COUNT(*) n FROM course_reviews WHERE course_id = ? AND hidden = 0', [$courseId]);
    return ['avg' => (float)$r['avg'], 'n' => (int)$r['n']];
}

/* ---------------- Doanh thu ---------------- */
function revenue_between(string $from, string $to): int
{
    return (int)val("SELECT COALESCE(SUM(COALESCE(paid_amount, amount)), 0) FROM orders WHERE status = 'paid' AND paid_at >= ? AND paid_at < ?", [$from, $to]);
}
