<?php
/** Học viên: lịch sử mua khóa học */
$u = require_role('student');
$orders = rows('SELECT o.*, co.title course_title FROM orders o JOIN courses co ON co.id = o.course_id WHERE o.user_id = ? ORDER BY o.id DESC LIMIT 100', [$u['id']]);
$st = ['pending' => ['Chờ thanh toán', 'b-amber'], 'paid' => ['Đã thanh toán', 'b-green'], 'cancelled' => ['Đã hủy', '']];
app_start('Đơn mua khóa học', 'orders');
page_head('Đơn mua khóa học', 'Lịch sử thanh toán các khóa học của bạn.', '<a class="btn btn-primary" href="' . e(url('catalog')) . '">' . icon('compass') . 'Khám phá khóa học</a>');
?>
<?php if (!$orders): ?>
  <div class="card"><?= empty_state('receipt', 'Bạn chưa mua khóa học nào', 'Có nhiều khóa học miễn phí và bài học thử đang chờ bạn.', '<a class="btn btn-primary" href="' . e(url('catalog')) . '">' . icon('compass') . 'Xem khóa học</a>') ?></div>
<?php else: ?>
  <div class="card table-wrap" data-anim>
    <table class="table">
      <thead><tr><th>Mã đơn</th><th>Khóa học</th><th class="text-right">Số tiền</th><th>Trạng thái</th><th>Ngày</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($orders as $o): ?>
        <tr><td><b><?= e($o['code']) ?></b></td><td><?= e($o['course_title']) ?></td><td class="text-right"><?= money((int)$o['amount']) ?></td>
          <td><span class="badge <?= $st[$o['status']][1] ?>"><?= $st[$o['status']][0] ?></span></td><td class="small muted"><?= e(vn_date($o['paid_at'] ?: $o['created_at'], true)) ?></td>
          <td class="text-right"><?php if ($o['status'] === 'pending'): ?><a class="btn btn-sm btn-primary" href="<?= e(url('checkout', ['order' => $o['code']])) ?>">Thanh toán</a><?php elseif ($o['status'] === 'paid'): ?><a class="btn btn-sm btn-ghost" href="<?= e(url('course', ['id' => $o['course_id']])) ?>">Vào học<?= icon('chevron-right') ?></a><?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
<?php app_end();
