<?php
/** Thẻ "Thông báo" dùng trong trang tổng quan */
$__notes = rows('SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 4', [$u['id']]);
?>
<div class="card" data-anim>
  <div class="card-head"><h2>Thông báo</h2><a class="small" href="<?= e(url('notifications')) ?>"><b>Tất cả</b></a></div>
  <?php if (!$__notes): ?><p class="card-body muted small">Chưa có thông báo nào.</p><?php endif; ?>
  <div class="list">
    <?php foreach ($__notes as $n): ?>
      <a class="list-item" href="<?= e(app_link($n['link']) ?: url('notifications')) ?>">
        <span class="notif-ic k-<?= e($n['kind']) ?>"><?= icon(['success' => 'check', 'lesson' => 'play', 'class' => 'users', 'warn' => 'alert'][$n['kind']] ?? 'bell') ?></span>
        <span class="meta"><b class="ellipsis"><?= e($n['title']) ?></b><small><?= e(time_ago($n['created_at'])) ?></small></span>
        <?php if (!$n['is_read']): ?><span class="badge b-red" style="height:8px;width:8px;padding:0" aria-label="Chưa đọc"></span><?php endif; ?>
      </a>
    <?php endforeach; ?>
  </div>
</div>
