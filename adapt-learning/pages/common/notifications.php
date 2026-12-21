<?php
/** Danh sách thông báo + đánh dấu đã đọc */
$u = require_login();
if (is_post()) {
    verify_csrf();
    $action = input('action');
    if ($action === 'read') {
        q('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?', [input_int('id'), $u['id']]);
    } elseif ($action === 'read_all') {
        q('UPDATE notifications SET is_read = 1 WHERE user_id = ?', [$u['id']]);
    } elseif ($action === 'clear') {
        q('DELETE FROM notifications WHERE user_id = ? AND is_read = 1', [$u['id']]);
        flash('success', 'Đã xóa các thông báo đã đọc.');
    }
    if (is_ajax()) json_out(['ok' => true]);
    redirect(url('notifications'));
}
$filter = input('f') === 'unread' ? 'unread' : 'all';
$list = rows('SELECT * FROM notifications WHERE user_id = ?' . ($filter === 'unread' ? ' AND is_read = 0' : '') . ' ORDER BY id DESC LIMIT 100', [$u['id']]);
$unread = (int)val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$u['id']]);

app_start('Thông báo', 'notifications');
$actions = '';
if ($unread) $actions .= '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="read_all"><button class="btn btn-outline">' . icon('check') . 'Đánh dấu đã đọc tất cả</button></form>';
$actions .= '<form method="post" data-confirm="Xóa tất cả thông báo đã đọc?" data-danger>' . csrf_field() . '<input type="hidden" name="action" value="clear"><button class="btn btn-ghost">' . icon('trash') . 'Dọn thông báo cũ</button></form>';
page_head('Thông báo', $unread ? "Bạn có <b>$unread</b> thông báo chưa đọc." : 'Bạn đã đọc hết thông báo.', $actions);
?>
<div class="tabs">
  <a class="tab<?= $filter === 'all' ? ' active' : '' ?>" href="<?= e(url('notifications')) ?>">Tất cả</a>
  <a class="tab<?= $filter === 'unread' ? ' active' : '' ?>" href="<?= e(url('notifications', ['f' => 'unread'])) ?>">Chưa đọc <?php if ($unread): ?><span class="badge b-red"><?= $unread ?></span><?php endif; ?></a>
</div>
<div class="card" data-anim>
  <?php if (!$list): ?>
    <?= empty_state('bell', 'Không có thông báo', 'Thông báo về bài giảng mới, lớp học sẽ hiện ở đây.') ?>
  <?php else: ?>
    <div class="list">
      <?php foreach ($list as $n): ?>
        <a class="list-item notif<?= $n['is_read'] ? '' : ' unread' ?>" href="<?= e(app_link($n['link']) ?: url('notifications')) ?>" data-notif="<?= (int)$n['id'] ?>" style="padding:16px 22px!important">
          <span class="notif-ic k-<?= e($n['kind']) ?>"><?= icon(['success' => 'check', 'lesson' => 'play', 'class' => 'users', 'warn' => 'alert'][$n['kind']] ?? 'bell') ?></span>
          <span class="meta"><b><?= e($n['title']) ?></b><?php if ($n['body']): ?><small><?= e($n['body']) ?></small><?php endif; ?></span>
          <span class="small muted nowrap"><?= e(time_ago($n['created_at'])) ?></span>
        </a>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>
<?php app_end();
