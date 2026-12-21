<?php
/** Thanh toán khóa học: mã giảm giá → quét mã QR chuyển khoản → tự mở khóa khi trung tâm nhận tiền */
$u = require_role('student');
$uid = (int)$u['id'];

// Trạng thái đơn (trang tự hỏi mỗi vài giây)
if (input('action') === 'status') {
    $o = order_find(input('order'));
    if (!$o || (int)$o['user_id'] !== $uid) json_out(['ok' => false], 404);
    json_out(['ok' => true, 'status' => $o['status'], 'go' => $o['status'] === 'paid' ? url('course', ['id' => $o['course_id']]) : null]);
}

$o = input('order') !== '' ? order_find(input('order')) : null;
if (!sell_on() && (!$o || $o['status'] !== 'pending')) { redirect($o ? url('orders') : url('c', ['id' => input_int('course')])); }
if ($o && (int)$o['user_id'] !== $uid) $o = null;
$cid = $o ? (int)$o['course_id'] : input_int('course');
$co = row("SELECT co.*, s.name subject_name, s.color subject_color, s.icon subject_icon, t.name teacher_name FROM courses co LEFT JOIN subjects s ON s.id = co.subject_id LEFT JOIN users t ON t.id = co.teacher_id
            WHERE co.id = ? AND co.listed = 1 AND co.status = 'published'", [$cid]);
if (!$co) { flash('error', 'Khóa học không tồn tại hoặc đã ngừng bán.'); redirect(url('catalog')); }
if (student_can_view_course($uid, $cid) && (!$o || $o['status'] !== 'pending')) { flash('success', 'Bạn đã có khóa học này.'); redirect(url('course', ['id' => $cid])); }

$self = fn(array $o) => url('checkout', ['order' => $o['code']]);
if (is_post()) {
    verify_csrf();
    $action = input('action');
    try {
        if ($action === 'coupon' || $action === 'start') {
            $o = order_create($u, $co, input('coupon'));
            if ($o['status'] === 'paid') { flash('success', 'Đã mở khóa học. Chúc bạn học tốt!'); redirect(url('course', ['id' => $cid])); }
            if ($action === 'coupon') flash('success', input('coupon') !== '' ? 'Đã áp dụng mã giảm giá.' : 'Đã bỏ mã giảm giá.');
            redirect($self($o));
        }
        if ($o && $o['status'] === 'pending' && $action === 'claimed') {
            q('UPDATE orders SET note = ? WHERE id = ?', ['Học viên báo đã chuyển khoản lúc ' . date('H:i d/m'), $o['id']]);
            $admins = array_map('intval', array_column(rows("SELECT id FROM users WHERE role = 'admin' AND status = 'active'"), 'id'));
            notify($admins, 'Cần xác nhận: ' . $o['code'] . ' · ' . money((int)$o['amount']), $u['name'] . ' báo đã chuyển khoản cho khóa ' . $co['title'], url('a_orders', ['q' => $o['code']]), 'warn');
            flash('success', 'Đã báo trung tâm. Khóa học sẽ mở ngay khi trung tâm nhận được tiền.');
            redirect($self($o));
        }
        if ($o && $o['status'] === 'pending' && $action === 'cancel') {
            q("UPDATE orders SET status = 'cancelled' WHERE id = ?", [$o['id']]);
            flash('info', 'Đã hủy đơn ' . $o['code'] . '.');
            redirect(url('c', ['id' => $cid]));
        }
    } catch (RuntimeException $e) {
        flash('error', $e->getMessage());
        redirect($o ? $self($o) : url('checkout', ['course' => $cid]));
    }
}
if (!$o) {
    try { $o = order_create($u, $co, input('coupon')); } catch (RuntimeException $e) { flash('error', $e->getMessage()); $o = order_create($u, $co, ''); }
    if ($o['status'] === 'paid') { flash('success', 'Đã mở khóa học. Chúc bạn học tốt!'); redirect(url('course', ['id' => $cid])); }
    redirect($self($o));
}
$coupon = $o['coupon_id'] ? row('SELECT code, percent, amount_off FROM coupons WHERE id = ?', [$o['coupon_id']]) : null;
$qr = vietqr_url($o);
$banks = vn_banks();
$bankName = $banks[setting('bank_bin')] ?? 'Ngân hàng';

app_start('Thanh toán', 'orders');
echo crumbs(['Khóa học' => url('catalog'), $co['title'] => url('c', ['id' => $cid]), 'Thanh toán' => null]);
?>
<div class="checkout" data-checkout="<?= e(url('checkout', ['order' => $o['code'], 'action' => 'status'])) ?>"<?= $o['status'] === 'pending' && $qr ? ' data-poll' : '' ?>>
  <section class="card checkout-pay" data-anim>
    <?php if ($o['status'] === 'paid'): ?>
      <?= empty_state('check-circle', 'Đã thanh toán', 'Khóa học đã được mở cho bạn.', '<a class="btn btn-primary" href="' . e(url('course', ['id' => $cid])) . '">' . icon('play-solid') . 'Vào học</a>') ?>
    <?php elseif ($o['status'] === 'cancelled'): ?>
      <?= empty_state('x', 'Đơn đã hủy', 'Bạn có thể đặt mua lại bất cứ lúc nào.', '<form method="post" action="' . e(url('checkout', ['course' => $cid])) . '">' . csrf_field() . '<input type="hidden" name="action" value="start"><button class="btn btn-primary" type="submit">' . icon('cart') . 'Đặt mua lại</button></form>') ?>
    <?php elseif (!$qr): ?>
      <?= empty_state('wallet', 'Trung tâm đang cập nhật thông tin thanh toán', 'Bạn vui lòng liên hệ trung tâm' . (setting('contact_phone') ? ' qua số ' . setting('contact_phone') : '') . ' và báo mã đơn ' . $o['code'] . ' để được mở khóa học.') ?>
    <?php else: ?>
      <div class="pay-head"><span class="step-n">1</span><div><b>Mở app ngân hàng, quét mã QR</b><small>Số tiền và nội dung đã điền sẵn — bạn chỉ cần xác nhận.</small></div></div>
      <div class="pay-grid">
        <div class="qr-box"><img src="<?= e($qr) ?>" alt="Mã QR chuyển khoản <?= e(money((int)$o['amount'])) ?> cho đơn <?= e($o['code']) ?>" width="260" height="300"><span class="small muted">Quét bằng mọi app ngân hàng / ví hỗ trợ VietQR</span></div>
        <dl class="pay-info">
          <div><dt>Ngân hàng</dt><dd><?= e($bankName) ?></dd></div>
          <div><dt>Số tài khoản</dt><dd><b><?= e(setting('bank_account')) ?></b><button type="button" class="link-btn" data-copy="<?= e(setting('bank_account')) ?>"><?= icon('copy') ?>Chép</button></dd></div>
          <div><dt>Chủ tài khoản</dt><dd><?= e(setting('bank_holder')) ?></dd></div>
          <div><dt>Số tiền</dt><dd><b class="amount"><?= money((int)$o['amount']) ?></b><button type="button" class="link-btn" data-copy="<?= (int)$o['amount'] ?>"><?= icon('copy') ?>Chép</button></dd></div>
          <div class="hl"><dt>Nội dung chuyển khoản</dt><dd><b class="code"><?= e($o['code']) ?></b><button type="button" class="link-btn" data-copy="<?= e($o['code']) ?>"><?= icon('copy') ?>Chép</button></dd></div>
        </dl>
      </div>
      <div class="alert alert-info mt-2"><?= icon('info') ?><span>Ghi <b>đúng nội dung <?= e($o['code']) ?></b> để hệ thống nhận ra đơn của bạn. <?= setting('pay_hook_key') !== '' ? 'Khóa học <b>tự mở trong khoảng 1 phút</b> sau khi chuyển.' : 'Khóa học được mở ngay khi trung tâm xác nhận đã nhận tiền.' ?></span></div>
      <div class="pay-head mt-3"><span class="step-n">2</span><div><b>Chờ mở khóa</b><small data-pay-status>Đang chờ thanh toán… trang sẽ tự chuyển khi xong.</small></div><span class="pay-spin" aria-hidden="true"></span></div>
      <div class="row mt-2">
        <form method="post" action="<?= e($self($o)) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="claimed"><button class="btn btn-primary" type="submit"<?= str_starts_with((string)$o['note'], 'Học viên báo') ? ' disabled' : '' ?>><?= icon('check') ?><?= str_starts_with((string)$o['note'], 'Học viên báo') ? 'Đã báo trung tâm' : 'Tôi đã chuyển khoản' ?></button></form>
        <form method="post" action="<?= e($self($o)) ?>" data-confirm="Hủy đơn <?= e($o['code']) ?>?"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><button class="btn btn-ghost" type="submit">Hủy đơn</button></form>
      </div>
    <?php endif; ?>
  </section>

  <aside class="card checkout-sum" data-anim>
    <?= course_cover($co, 'sum-cover') ?>
    <div class="card-pad">
      <div class="small muted">Đơn <?= e($o['code']) ?> · <?= e(vn_date($o['created_at'], true)) ?></div>
      <h3><?= e($co['title']) ?></h3>
      <div class="small muted"><?= e($co['teacher_name'] ?? '') ?></div>
      <dl class="sum-lines">
        <div><dt>Học phí</dt><dd><?= money((int)$o['list_price']) ?></dd></div>
        <?php if ((int)$o['discount']): ?><div class="off"><dt>Mã <?= e($coupon['code'] ?? '') ?></dt><dd>−<?= money((int)$o['discount']) ?></dd></div><?php endif; ?>
        <div class="total"><dt>Thanh toán</dt><dd><?= money((int)$o['amount']) ?></dd></div>
      </dl>
      <?php if ($o['status'] === 'pending'): ?>
        <form method="post" action="<?= e($self($o)) ?>" class="coupon-form"><?= csrf_field() ?><input type="hidden" name="action" value="coupon">
          <label class="sr" for="coupon">Mã giảm giá</label>
          <input id="coupon" type="text" name="coupon" value="<?= e($coupon['code'] ?? '') ?>" placeholder="Mã giảm giá" maxlength="30" style="text-transform:uppercase">
          <button class="btn btn-outline btn-sm" type="submit"><?= $coupon ? 'Đổi mã' : 'Áp dụng' ?></button>
        </form>
      <?php endif; ?>
    </div>
  </aside>
</div>
<?php app_end();
