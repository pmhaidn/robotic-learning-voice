<?php
/** Học sinh: danh sách bài tập về nhà */
$u = require_role('student');
$all = hw_for_student((int)$u['id']);
$tab = in_array(input('tab'), ['todo', 'done', 'all'], true) ? input('tab') : 'todo';
$groups = ['todo' => [], 'done' => []];
foreach ($all as $a) {
    $st = $a['sub_id'] ? $a['sub_status'] : hw_status($a, null);
    $a['st'] = $st;
    $groups[in_array($st, ['todo', 'late', 'returned'], true) ? 'todo' : 'done'][] = $a;
}
$list = $tab === 'all' ? array_merge($groups['todo'], $groups['done']) : $groups[$tab];
$graded = array_filter($all, fn($a) => $a['sub_status'] === 'graded');
$avg = $graded ? array_sum(array_map(fn($a) => (float)$a['score'] * 10 / max(1, (float)$a['max_score']), $graded)) / count($graded) : null;
$onTime = count(array_filter($all, fn($a) => $a['sub_id'] && !$a['is_late']));
app_start('Bài tập về nhà', 'assignments');
page_head('Bài tập về nhà', 'Nộp bài bằng ảnh chụp, tệp hoặc gõ trực tiếp, xem điểm và nhận xét của thầy cô');
?>
<div class="grid g-4">
  <div class="card stat" data-anim><span class="stat-ic red"><?= icon('pen') ?></span><div><div class="stat-label">Cần làm</div><div class="stat-value" data-count="<?= count($groups['todo']) ?>">0</div></div></div>
  <div class="card stat" data-anim><span class="stat-ic green"><?= icon('check-circle') ?></span><div><div class="stat-label">Đã nộp</div><div class="stat-value" data-count="<?= count($groups['done']) ?>">0</div></div></div>
  <div class="card stat" data-anim><span class="stat-ic"><?= icon('clock') ?></span><div><div class="stat-label">Nộp đúng hạn</div><div class="stat-value" data-count="<?= $onTime ?>">0</div></div></div>
  <div class="card stat" data-anim><span class="stat-ic amber"><?= icon('target') ?></span><div><div class="stat-label">Điểm TB (thang 10)</div><div class="stat-value"><?= $avg !== null ? hw_score(round($avg * 4) / 4) : '—' ?></div></div></div>
</div>

<div class="tabs mt-3">
  <a class="tab<?= $tab === 'todo' ? ' active' : '' ?>" href="<?= e(url('assignments')) ?>"><?= icon('pen') ?>Cần làm <span class="badge"><?= count($groups['todo']) ?></span></a>
  <a class="tab<?= $tab === 'done' ? ' active' : '' ?>" href="<?= e(url('assignments', ['tab' => 'done'])) ?>"><?= icon('check-circle') ?>Đã nộp <span class="badge"><?= count($groups['done']) ?></span></a>
  <a class="tab<?= $tab === 'all' ? ' active' : '' ?>" href="<?= e(url('assignments', ['tab' => 'all'])) ?>"><?= icon('list') ?>Tất cả</a>
</div>

<?php if (!$list): ?>
  <div class="card"><?= $tab === 'todo' ? empty_state('check-circle', 'Em đã làm hết bài tập', 'Tuyệt vời! Bài tập mới của thầy cô sẽ hiện ở đây kèm thông báo.') : empty_state('pen', 'Chưa có bài nào', 'Các bài em đã nộp sẽ hiện ở đây.') ?></div>
<?php else: ?>
  <div class="card"><div class="list hw-list">
    <?php foreach ($list as $a): $over = $a['due_at'] && strtotime($a['due_at']) < time(); $soon = $a['due_at'] && !$over && strtotime($a['due_at']) - time() < 86400; ?>
      <a class="list-item hw-row st-<?= e($a['st']) ?>" href="<?= e(url('assignment', ['id' => $a['id']])) ?>">
        <?= subject_tile($a['subject_icon'], $a['subject_color'], 'sm') ?>
        <span class="meta"><b><?= e($a['title']) ?></b><small><?= e($a['class_name']) ?> · <?= e($a['teacher_name'] ?? '') ?></small></span>
        <span class="hw-due small<?= in_array($a['st'], ['todo', 'late', 'returned'], true) && ($over || $soon) ? ' urgent' : '' ?>"><?= icon('clock', 'ic-xs') ?><?= $a['due_at'] ? e(vn_date($a['due_at'], true)) : 'Không hạn' ?>
          <?php if (in_array($a['st'], ['todo', 'returned'], true) && $a['due_at']): ?><small><?= e(hw_due_label($a['due_at'])) ?></small><?php endif; ?></span>
        <?= hw_status_badge($a['st'], $a['sub_id'] ? ['is_late' => $a['is_late'], 'score' => $a['score']] : null, $a) ?>
        <?= icon('chevron-right') ?>
      </a>
    <?php endforeach; ?>
  </div></div>
<?php endif; ?>
<?php app_end();
