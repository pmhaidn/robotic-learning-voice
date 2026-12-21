<?php
/** Quản trị: bán hàng — doanh thu, đơn hàng, mã giảm giá, cài đặt thanh toán */
$u = require_role('admin');
$tab = in_array(input('tab'), ['orders', 'coupons', 'pay'], true) ? input('tab') : 'overview';
$self = fn(array $p = []) => url('a_orders', array_filter(array_merge(['tab' => $tab === 'overview' ? '' : $tab], $p), fn($v) => $v !== '' && $v !== null));

if (is_post()) {
    verify_csrf();
    $a = input('action');
    if ($a === 'confirm' || $a === 'cancel' || $a === 'reopen') {
        $o = row('SELECT * FROM orders WHERE id = ?', [input_int('id')]);
        if ($o && $a === 'confirm') {
            order_mark_paid($o, (int)$u['id'], input_int('paid_amount') ?: (int)$o['amount'], 'Xác nhận tay · ' . $u['name']);
            if (is_ajax()) json_out(['ok' => true, 'msg' => 'Đã xác nhận ' . $o['code'] . '. Học viên đã được mở khóa học.']);
            flash('success', 'Đã xác nhận ' . $o['code'] . ' — học viên đã được mở khóa học.');
        } elseif ($o && $a === 'cancel' && $o['status'] === 'pending') {
            q("UPDATE orders SET status = 'cancelled' WHERE id = ?", [$o['id']]);
            flash('info', 'Đã hủy đơn ' . $o['code'] . '.');
        } elseif ($o && $a === 'reopen' && $o['status'] === 'cancelled') {
            q("UPDATE orders SET status = 'pending' WHERE id = ?", [$o['id']]);
            flash('info', 'Đã mở lại đơn ' . $o['code'] . '.');
        }
        redirect(url('a_orders', ['tab' => 'orders', 'q' => input('q')]));
    }
    if ($a === 'grant') {
        $stu = row("SELECT id, name FROM users WHERE email = ? AND role = 'student'", [mb_strtolower(trim(input('email')))]);
        $cid = input_int('course_id');
        if (!$stu) flash('error', 'Không tìm thấy học viên với email này.');
        elseif (!val('SELECT 1 FROM courses WHERE id = ?', [$cid])) flash('error', 'Hãy chọn khóa học.');
        else {
            enroll((int)$stu['id'], $cid, 'admin');
            notify([(int)$stu['id']], 'Bạn được mở khóa học mới', 'Trung tâm đã ghi danh bạn vào: ' . val('SELECT title FROM courses WHERE id = ?', [$cid]), url('course', ['id' => $cid]), 'success');
            flash('success', 'Đã ghi danh ' . $stu['name'] . ' vào khóa học.');
        }
        redirect(url('a_orders', ['tab' => 'orders']));
    }
    if ($a === 'coupon_save') {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', input('code')));
        $pct = max(0, min(100, input_int('percent')));
        $amt = max(0, input_int('amount_off'));
        if ($code === '' || (!$pct && !$amt)) { flash('error', 'Nhập mã và mức giảm (phần trăm hoặc số tiền).'); redirect(url('a_orders', ['tab' => 'coupons'])); }
        $data = ['code' => $code, 'percent' => $pct, 'amount_off' => $pct ? 0 : $amt, 'course_id' => input_int('course_id') ?: null, 'max_uses' => max(0, input_int('max_uses')),
            'expires_at' => input('expires_at') !== '' ? date('Y-m-d 23:59:59', strtotime(input('expires_at'))) : null, 'note' => mb_substr(input('note'), 0, 160) ?: null];
        try {
            if ($cid = input_int('id')) update('coupons', $data, 'id = ?', [$cid]); else insert('coupons', $data);
            flash('success', 'Đã lưu mã ' . $code . '.');
        } catch (PDOException $e) { flash('error', 'Mã ' . $code . ' đã tồn tại.'); }
        redirect(url('a_orders', ['tab' => 'coupons']));
    }
    if ($a === 'coupon_toggle') { q('UPDATE coupons SET active = 1 - active WHERE id = ?', [input_int('id')]); redirect(url('a_orders', ['tab' => 'coupons'])); }
    if ($a === 'coupon_delete') { q('DELETE FROM coupons WHERE id = ? AND used = 0', [input_int('id')]) ->rowCount() ? flash('success', 'Đã xóa mã.') : flash('error', 'Mã đã được dùng — hãy tắt thay vì xóa.'); redirect(url('a_orders', ['tab' => 'coupons'])); }
    if ($a === 'pay_save') {
        set_setting('store_enabled', isset($_POST['store_enabled']) ? '1' : '0');
        set_setting('sell_enabled', isset($_POST['sell_enabled']) ? '1' : '0');
        set_setting('advisor_enabled', isset($_POST['advisor_enabled']) ? '1' : '0');
        set_setting('bank_bin', preg_replace('/\D/', '', input('bank_bin')));
        set_setting('bank_account', preg_replace('/[^0-9A-Za-z]/', '', input('bank_account')));
        set_setting('bank_holder', mb_strtoupper(mb_substr(trim(input('bank_holder')), 0, 60)));
        set_setting('pay_prefix', substr(preg_replace('/[^A-Z0-9]/', '', strtoupper(input('pay_prefix'))), 0, 6) ?: 'HLS');
        set_setting('contact_phone', mb_substr(trim(input('contact_phone')), 0, 20));
        set_setting('store_note', mb_substr(trim(input('store_note')), 0, 80));
        if (isset($_POST['hook_new'])) set_setting('pay_hook_key', bin2hex(random_bytes(16)));
        if (isset($_POST['hook_off'])) set_setting('pay_hook_key', '');
        flash('success', 'Đã lưu cài đặt bán hàng.');
        redirect(url('a_orders', ['tab' => 'pay']));
    }
    redirect($self());
}

$st = ['pending' => ['Chờ thanh toán', 'b-amber'], 'paid' => ['Đã thanh toán', 'b-green'], 'cancelled' => ['Đã hủy', '']];
$today = date('Y-m-d');
$pendingN = (int)val("SELECT COUNT(*) FROM orders WHERE status = 'pending' AND amount > 0");
$payReady = setting('bank_bin') !== '' && setting('bank_account') !== '';

app_start('Bán hàng & doanh thu', 'a_orders');
page_head('Bán hàng & doanh thu', 'Doanh thu, đơn mua khóa học, mã giảm giá và cách nhận tiền.', '<a class="btn btn-outline" href="' . e(url('catalog')) . '" target="_blank">' . icon('globe') . 'Xem cửa hàng</a>');
?>
<?php if (!sell_on()): ?>
  <div class="banner mb-3" data-anim><span class="banner-ic"><?= icon('tag') ?></span><div class="grow"><b>Đang tắt bán khóa học</b><p>Mọi khóa học mở công khai đều ghi danh miễn phí, không hiện giá. Đặt giá sẵn trong từng khóa học, khi sẵn sàng thì bật bán ở "Cài đặt thanh toán".</p></div><a class="btn btn-primary" href="<?= e(url('a_orders', ['tab' => 'pay'])) ?>">Bật bán khóa học</a></div>
<?php elseif (!$payReady): ?>
  <div class="banner mb-3" data-anim><span class="banner-ic"><?= icon('wallet') ?></span><div class="grow"><b>Chưa có tài khoản nhận tiền</b><p>Nhập số tài khoản ngân hàng để học viên quét mã QR thanh toán khóa học có phí.</p></div><a class="btn btn-primary" href="<?= e(url('a_orders', ['tab' => 'pay'])) ?>">Cài đặt ngay</a></div>
<?php endif; ?>
<div class="tabs-line" role="tablist" data-anim>
  <?php foreach (['overview' => ['Tổng quan', 'chart'], 'orders' => ['Đơn hàng' . ($pendingN ? ' (' . $pendingN . ')' : ''), 'receipt'], 'coupons' => ['Mã giảm giá', 'tag'], 'pay' => ['Cài đặt thanh toán', 'settings']] as $k => [$t, $ic]): ?>
    <a class="tab-link<?= $tab === $k ? ' on' : '' ?>" href="<?= e(url('a_orders', $k === 'overview' ? [] : ['tab' => $k])) ?>"<?= $tab === $k ? ' aria-current="page"' : '' ?>><?= icon($ic) ?><?= e($t) ?></a>
  <?php endforeach; ?>
</div>

<?php if ($tab === 'overview'):
    $rev = ['today' => revenue_between($today, date('Y-m-d', strtotime('+1 day'))), 'd7' => revenue_between(date('Y-m-d', strtotime('-6 days')), date('Y-m-d', strtotime('+1 day'))),
        'month' => revenue_between(date('Y-m-01'), date('Y-m-d', strtotime('+1 day'))), 'all' => (int)val("SELECT COALESCE(SUM(COALESCE(paid_amount, amount)), 0) FROM orders WHERE status = 'paid'")];
    $newStudents = (int)val("SELECT COUNT(*) FROM users WHERE role = 'student' AND created_at >= ?", [date('Y-m-d', strtotime('-29 days'))]);
    $enr30 = (int)val('SELECT COUNT(*) FROM enrollments WHERE created_at >= ?', [date('Y-m-d', strtotime('-29 days'))]);
    $series = []; $labels = [];
    $byDay = [];
    foreach (rows("SELECT DATE(paid_at) d, SUM(COALESCE(paid_amount, amount)) s FROM orders WHERE status = 'paid' AND paid_at >= ? GROUP BY DATE(paid_at)", [date('Y-m-d', strtotime('-29 days'))]) as $r) $byDay[$r['d']] = (int)$r['s'];
    for ($i = 29; $i >= 0; $i--) { $d = date('Y-m-d', strtotime("-$i days")); $series[] = (int)round(($byDay[$d] ?? 0) / 1000); $labels[] = date('d/m', strtotime($d)); }
    $top = rows("SELECT co.id, co.title, co.price, co.sale_price, COUNT(DISTINCT en.user_id) learners, (SELECT COALESCE(SUM(COALESCE(o.paid_amount, o.amount)), 0) FROM orders o WHERE o.course_id = co.id AND o.status = 'paid') revenue
                   FROM courses co LEFT JOIN enrollments en ON en.course_id = co.id WHERE co.listed = 1 GROUP BY co.id ORDER BY revenue DESC, learners DESC LIMIT 8");
?>
  <div class="grid g-4 mt-3">
    <div class="card stat" data-anim><span class="stat-ic green"><?= icon('wallet') ?></span><div><div class="stat-label">Hôm nay</div><div class="stat-value"><?= money($rev['today']) === 'Miễn phí' ? '0đ' : money($rev['today']) ?></div></div></div>
    <div class="card stat" data-anim><span class="stat-ic"><?= icon('chart') ?></span><div><div class="stat-label">7 ngày</div><div class="stat-value"><?= $rev['d7'] ? money($rev['d7']) : '0đ' ?></div></div></div>
    <div class="card stat" data-anim><span class="stat-ic amber"><?= icon('calendar') ?></span><div><div class="stat-label">Tháng này</div><div class="stat-value"><?= $rev['month'] ? money($rev['month']) : '0đ' ?></div></div></div>
    <div class="card stat" data-anim><span class="stat-ic"><?= icon('users') ?></span><div><div class="stat-label">Học viên mới (30 ngày)</div><div class="stat-value"><span data-count="<?= $newStudents ?>">0</span> <small>· <?= $enr30 ?> lượt ghi danh</small></div></div></div>
  </div>
  <div class="grid g-main mt-3">
    <section class="card card-pad" data-anim><div class="row-between"><h2 class="card-title">Doanh thu 30 ngày</h2><span class="small muted">nghìn đồng · tổng từ trước tới nay <?= $rev['all'] ? money($rev['all']) : '0đ' ?></span></div><?= line_chart($series, $labels) ?></section>
    <section class="card card-pad" data-anim>
      <h2 class="card-title">Cần xử lý</h2>
      <?php $need = rows("SELECT o.*, u.name, co.title FROM orders o JOIN users u ON u.id = o.user_id JOIN courses co ON co.id = o.course_id WHERE o.status = 'pending' AND o.amount > 0 ORDER BY (o.note LIKE 'Học viên báo%') DESC, o.id DESC LIMIT 6"); ?>
      <?php if (!$need): ?><p class="muted small">Không có đơn nào đang chờ. <?= setting('pay_hook_key') !== '' ? 'Webhook ngân hàng đang bật — đơn tự xác nhận.' : '' ?></p><?php endif; ?>
      <?php foreach ($need as $o): ?>
        <div class="order-mini"><div class="grow"><b><?= e($o['code']) ?></b> · <?= money((int)$o['amount']) ?><div class="small muted ellipsis"><?= e($o['name']) ?> · <?= e($o['title']) ?></div><?php if ($o['note']): ?><div class="small" style="color:var(--amber-d,#9a5b00)"><?= e($o['note']) ?></div><?php endif; ?></div>
          <form method="post" action="<?= e(url('a_orders')) ?>" data-confirm="Xác nhận đã nhận <?= e(money((int)$o['amount'])) ?> cho đơn <?= e($o['code']) ?>? Học viên sẽ được mở khóa học ngay."><?= csrf_field() ?><input type="hidden" name="action" value="confirm"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><button class="btn btn-sm btn-primary" type="submit"><?= icon('check') ?>Đã nhận tiền</button></form></div>
      <?php endforeach; ?>
    </section>
  </div>
  <section class="card mt-3 table-wrap" data-anim>
    <div class="card-pad" style="padding-bottom:0"><h2 class="card-title">Khóa học bán chạy</h2></div>
    <table class="table"><thead><tr><th>Khóa học</th><th class="text-right">Giá</th><th class="text-right">Học viên</th><th class="text-right">Doanh thu</th></tr></thead><tbody>
      <?php foreach ($top as $t): ?><tr><td><a href="<?= e(url('c', ['id' => $t['id']])) ?>"><?= e($t['title']) ?></a></td><td class="text-right"><?= money(course_price($t)) ?></td><td class="text-right"><?= (int)$t['learners'] ?></td><td class="text-right"><b><?= (int)$t['revenue'] ? money((int)$t['revenue']) : '—' ?></b></td></tr><?php endforeach; ?>
      <?php if (!$top): ?><tr><td colspan="4" class="muted">Chưa có khóa học nào mở bán. Vào Khóa học → bật "Mở bán trên cửa hàng".</td></tr><?php endif; ?>
    </tbody></table>
  </section>

<?php elseif ($tab === 'orders'):
    $f = ['status' => input('status'), 'q' => trim(input('q'))];
    $where = ['1=1']; $params = [];
    if (isset($st[$f['status']])) { $where[] = 'o.status = ?'; $params[] = $f['status']; }
    if ($f['q'] !== '') { $where[] = '(o.code LIKE ? OR u.email LIKE ? OR u.name LIKE ? OR co.title LIKE ?)'; $lk = '%' . $f['q'] . '%'; array_push($params, $lk, $lk, $lk, $lk); }
    $orders = rows('SELECT o.*, u.name, u.email, co.title, c.code coupon_code FROM orders o JOIN users u ON u.id = o.user_id JOIN courses co ON co.id = o.course_id LEFT JOIN coupons c ON c.id = o.coupon_id
                     WHERE ' . implode(' AND ', $where) . ' ORDER BY o.id DESC LIMIT 200', $params);
    $courses = rows('SELECT id, title FROM courses ORDER BY title');
?>
  <div class="row-between mt-3" data-anim>
    <form class="filters" method="get"><input type="hidden" name="p" value="a_orders"><input type="hidden" name="tab" value="orders">
      <div class="search-box"><?= icon('search') ?><input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Mã đơn, email, tên, khóa học…" aria-label="Tìm đơn"></div>
      <select name="status" onchange="this.form.submit()" aria-label="Trạng thái"><option value="">Mọi trạng thái</option><?php foreach ($st as $k => [$t]): ?><option value="<?= $k ?>"<?= $f['status'] === $k ? ' selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select>
    </form>
    <button class="btn btn-outline" type="button" data-modal-open="grant-modal"><?= icon('user-plus') ?>Ghi danh thủ công</button>
  </div>
  <div class="card table-wrap mt-2" data-anim>
    <table class="table">
      <thead><tr><th>Mã đơn</th><th>Học viên</th><th>Khóa học</th><th class="text-right">Số tiền</th><th>Trạng thái</th><th>Thời gian</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($orders as $o): ?>
        <tr><td><b><?= e($o['code']) ?></b><?php if ($o['coupon_code']): ?><div class="small muted"><?= icon('tag') ?><?= e($o['coupon_code']) ?></div><?php endif; ?></td>
          <td><?= e($o['name']) ?><div class="small muted"><?= e($o['email']) ?></div></td><td class="ellipsis" style="max-width:220px"><?= e($o['title']) ?></td>
          <td class="text-right"><b><?= money((int)$o['amount']) ?></b><?php if ((int)$o['discount']): ?><div class="small muted"><s><?= money((int)$o['list_price']) ?></s></div><?php endif; ?></td>
          <td><span class="badge <?= $st[$o['status']][1] ?>"><?= $st[$o['status']][0] ?></span><?php if ($o['note']): ?><div class="small muted"><?= e($o['note']) ?></div><?php endif; ?><?php if ($o['bank_ref']): ?><div class="small muted"><?= e($o['bank_ref']) ?></div><?php endif; ?></td>
          <td class="small muted"><?= e(vn_date($o['created_at'], true)) ?><?= $o['paid_at'] ? '<br>Trả: ' . e(vn_date($o['paid_at'], true)) : '' ?></td>
          <td class="text-right nowrap">
            <?php if ($o['status'] === 'pending'): ?>
              <form method="post" class="inline" data-confirm="Xác nhận đã nhận <?= e(money((int)$o['amount'])) ?> cho đơn <?= e($o['code']) ?>?"><?= csrf_field() ?><input type="hidden" name="action" value="confirm"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><input type="hidden" name="q" value="<?= e($f['q']) ?>"><button class="btn btn-sm btn-primary" type="submit"><?= icon('check') ?>Đã nhận tiền</button></form>
              <form method="post" class="inline" data-confirm="Hủy đơn <?= e($o['code']) ?>?"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><button class="btn btn-sm btn-ghost" type="submit">Hủy</button></form>
            <?php elseif ($o['status'] === 'cancelled'): ?>
              <form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="reopen"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>"><button class="btn btn-sm btn-ghost" type="submit">Mở lại</button></form>
            <?php endif; ?>
          </td></tr>
      <?php endforeach; ?>
      <?php if (!$orders): ?><tr><td colspan="7"><?= empty_state('receipt', 'Chưa có đơn nào', 'Đơn mua khóa học của học viên sẽ hiện ở đây.') ?></td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <dialog class="modal" id="grant-modal">
    <form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="action" value="grant">
      <div class="modal-head"><h2>Ghi danh thủ công</h2><button type="button" class="icon-btn" data-modal-close aria-label="Đóng"><?= icon('x') ?></button></div>
      <div class="modal-body">
        <p class="small muted">Dùng khi học viên đóng tiền mặt tại trung tâm hoặc được tặng khóa học.</p>
        <div class="field"><label for="g-email">Email học viên</label><input id="g-email" type="email" name="email" required></div>
        <div class="field"><label for="g-course">Khóa học</label><select id="g-course" name="course_id" required><option value="">Chọn khóa học</option><?php foreach ($courses as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['title']) ?></option><?php endforeach; ?></select></div>
      </div>
      <div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close>Hủy</button><button class="btn btn-primary" type="submit">Ghi danh</button></div>
    </form>
  </dialog>

<?php elseif ($tab === 'coupons'):
    $coupons = rows('SELECT c.*, co.title course_title FROM coupons c LEFT JOIN courses co ON co.id = c.course_id ORDER BY c.active DESC, c.id DESC');
    $courses = rows("SELECT id, title FROM courses WHERE listed = 1 ORDER BY title");
?>
  <div class="grid g-main mt-3">
    <div class="card table-wrap" data-anim>
      <table class="table"><thead><tr><th>Mã</th><th>Giảm</th><th>Áp dụng</th><th>Đã dùng</th><th>Hạn</th><th></th></tr></thead><tbody>
        <?php foreach ($coupons as $c): ?>
          <tr class="<?= $c['active'] ? '' : 'muted' ?>"><td><b><?= e($c['code']) ?></b><?php if ($c['note']): ?><div class="small muted"><?= e($c['note']) ?></div><?php endif; ?></td>
            <td><?= (int)$c['percent'] ? (int)$c['percent'] . '%' : money((int)$c['amount_off']) ?></td><td class="small"><?= e($c['course_title'] ?? 'Mọi khóa học') ?></td>
            <td><?= (int)$c['used'] ?><?= (int)$c['max_uses'] ? '/' . (int)$c['max_uses'] : '' ?></td><td class="small"><?= $c['expires_at'] ? e(vn_date($c['expires_at'])) : 'Không hạn' ?></td>
            <td class="text-right nowrap"><form method="post" class="inline"><?= csrf_field() ?><input type="hidden" name="action" value="coupon_toggle"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="btn btn-sm btn-ghost" type="submit"><?= $c['active'] ? 'Tắt' : 'Bật' ?></button></form>
              <?php if (!(int)$c['used']): ?><form method="post" class="inline" data-confirm="Xóa mã <?= e($c['code']) ?>?" data-danger><?= csrf_field() ?><input type="hidden" name="action" value="coupon_delete"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="btn btn-sm btn-ghost" type="submit" aria-label="Xóa"><?= icon('trash') ?></button></form><?php endif; ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$coupons): ?><tr><td colspan="6"><?= empty_state('tag', 'Chưa có mã giảm giá') ?></td></tr><?php endif; ?>
      </tbody></table>
    </div>
    <form method="post" class="card card-pad form" data-anim><?= csrf_field() ?><input type="hidden" name="action" value="coupon_save">
      <h2 class="card-title"><?= icon('plus') ?> Tạo mã giảm giá</h2>
      <div class="field"><label for="c-code">Mã</label><input id="c-code" name="code" required maxlength="30" style="text-transform:uppercase" placeholder="VD: KHAIGIANG"></div>
      <div class="row"><div class="field grow"><label for="c-pct">Giảm %</label><input id="c-pct" type="number" name="percent" min="0" max="100" placeholder="20"></div><div class="field grow"><label for="c-amt">hoặc giảm (đ)</label><input id="c-amt" type="number" name="amount_off" min="0" step="1000" placeholder="50000"></div></div>
      <div class="field"><label for="c-course">Áp dụng cho</label><select id="c-course" name="course_id"><option value="">Mọi khóa học</option><?php foreach ($courses as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['title']) ?></option><?php endforeach; ?></select></div>
      <div class="row"><div class="field grow"><label for="c-max">Số lượt tối đa</label><input id="c-max" type="number" name="max_uses" min="0" placeholder="0 = không giới hạn"></div><div class="field grow"><label for="c-exp">Hết hạn</label><input id="c-exp" type="date" name="expires_at"></div></div>
      <div class="field"><label for="c-note">Ghi chú</label><input id="c-note" name="note" maxlength="160" placeholder="VD: Khuyến mãi khai giảng"></div>
      <button class="btn btn-primary" type="submit">Lưu mã</button>
    </form>
  </div>

<?php else: $banks = vn_banks(); $hook = setting('pay_hook_key'); $hookUrl = rtrim(setting('site_url') ?: base_url(), '/') . '/index.php?p=pay_hook'; ?>
  <form method="post" class="grid g-main mt-3"><?= csrf_field() ?><input type="hidden" name="action" value="pay_save">
    <div class="stack">
      <section class="card card-pad form" data-anim>
        <h2 class="card-title"><?= icon('qr') ?> Tài khoản nhận tiền (VietQR)</h2>
        <p class="small muted">Học viên quét mã QR là chuyển đúng số tiền và đúng nội dung. Không cần đăng ký cổng thanh toán.</p>
        <div class="field"><label for="bank_bin">Ngân hàng</label><select id="bank_bin" name="bank_bin"><option value="">Chọn ngân hàng</option><?php foreach ($banks as $bin => $n): ?><option value="<?= $bin ?>"<?= setting('bank_bin') === (string)$bin ? ' selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="bank_account">Số tài khoản</label><input id="bank_account" name="bank_account" value="<?= e(setting('bank_account')) ?>" inputmode="numeric" autocomplete="off"></div>
        <div class="field"><label for="bank_holder">Tên chủ tài khoản</label><input id="bank_holder" name="bank_holder" value="<?= e(setting('bank_holder')) ?>" style="text-transform:uppercase" placeholder="NGUYEN VAN A"></div>
        <div class="field"><label for="pay_prefix">Tiền tố mã đơn</label><input id="pay_prefix" name="pay_prefix" value="<?= e(setting('pay_prefix', 'HLS')) ?>" maxlength="6" style="text-transform:uppercase"><span class="hint">Nội dung chuyển khoản sẽ là <b><?= e(setting('pay_prefix', 'HLS')) ?>123456</b>.</span></div>
      </section>
      <section class="card card-pad form" data-anim>
        <h2 class="card-title"><?= icon('zap') ?> Tự động mở khóa khi nhận tiền</h2>
        <p class="small muted">Kết nối dịch vụ báo biến động số dư (SePay hoặc Casso, có gói miễn phí). Khi tiền về đúng nội dung, khóa học tự mở trong vài giây — không cần ai bấm xác nhận.<br><b>Lưu ý:</b> cần đưa web lên mạng (có tên miền) thì dịch vụ mới gọi về được.</p>
        <?php if ($hook !== ''): ?>
          <div class="field"><label>Địa chỉ webhook</label><div class="copy-row"><code><?= e($hookUrl) ?></code><button type="button" class="btn btn-sm btn-ghost" data-copy="<?= e($hookUrl) ?>"><?= icon('copy') ?></button></div></div>
          <div class="field"><label>Khóa xác thực (API key)</label><div class="copy-row"><code data-secret><?= e(substr($hook, 0, 4)) ?>••••••••<?= e(substr($hook, -4)) ?></code><button type="button" class="btn btn-sm btn-ghost" data-copy="<?= e($hook) ?>"><?= icon('copy') ?>Chép khóa</button></div><span class="hint">SePay: chọn kiểu xác thực "API Key". Casso: dán vào ô "Secure token". Lần gọi gần nhất: <?= setting('pay_hook_last') ? e(vn_date(setting('pay_hook_last'), true)) : 'chưa có' ?>.</span></div>
          <div class="row"><button class="btn btn-sm btn-outline" type="submit" name="hook_new" value="1" data-confirm="Tạo khóa mới? Khóa cũ sẽ ngừng hoạt động.">Tạo khóa mới</button><button class="btn btn-sm btn-ghost" type="submit" name="hook_off" value="1">Tắt tự động</button></div>
        <?php else: ?>
          <button class="btn btn-outline" type="submit" name="hook_new" value="1"><?= icon('zap') ?>Bật tự động xác nhận (tạo khóa webhook)</button>
        <?php endif; ?>
      </section>
    </div>
    <div class="stack">
      <section class="card card-pad form" data-anim>
        <h2 class="card-title"><?= icon('globe') ?> Cửa hàng</h2>
        <label class="switch"><input type="checkbox" name="store_enabled" value="1"<?= store_on() ? ' checked' : '' ?>><span class="track"></span><span><b>Mở danh mục khóa học công khai</b><br><span class="small muted">Khách xem danh mục, học thử, tự ghi danh.</span></span></label>
        <label class="switch"><input type="checkbox" name="sell_enabled" value="1"<?= sell_on() ? ' checked' : '' ?>><span class="track"></span><span><b>Bán khóa học (thu phí)</b><br><span class="small muted">Tắt: mọi khóa học đều miễn phí. Bật: khóa có đặt giá phải thanh toán mới học được.</span></span></label>
        <label class="switch"><input type="checkbox" name="advisor_enabled" value="1"<?= setting('advisor_enabled', '1') === '1' ? ' checked' : '' ?>><span class="track"></span><span><b>Tư vấn viên AI</b><br><span class="small muted">Nút chat tư vấn chọn khóa học cho khách (cần nguồn AI).</span></span></label>
        <div class="field"><label for="contact_phone">Số điện thoại / Zalo liên hệ</label><input id="contact_phone" name="contact_phone" value="<?= e(setting('contact_phone')) ?>" maxlength="20"></div>
        <div class="field"><label for="store_note">Dòng giới thiệu ngắn</label><input id="store_note" name="store_note" value="<?= e(setting('store_note')) ?>" maxlength="80" placeholder="VD: Hoàn tiền trong 7 ngày nếu không hài lòng"></div>
      </section>
      <button class="btn btn-primary btn-lg" type="submit"><?= icon('check') ?>Lưu cài đặt</button>
    </div>
  </form>
<?php endif; ?>
<?php app_end();
