<?php
/** Bảng xếp hạng thi đua theo lớp / khối / toàn trường, theo tuần / tháng / mọi lúc */
$u = require_login();
$uid = (int)$u['id'];
$role = $u['role'];

// Phạm vi được xem
$scopes = [];
if ($role === 'student') {
    foreach (rows("SELECT cl.id, cl.name FROM class_students cs JOIN classes cl ON cl.id = cs.class_id AND cl.status = 'active' WHERE cs.student_id = ? ORDER BY cs.joined_at DESC", [$uid]) as $c) $scopes['c' . $c['id']] = ['class', (int)$c['id'], 'Lớp ' . $c['name']];
    if ($u['grade_id']) $scopes['g' . $u['grade_id']] = ['grade', (int)$u['grade_id'], 'Cả ' . mb_strtolower((string)val('SELECT name FROM grades WHERE id = ?', [$u['grade_id']]))];
} elseif ($role === 'parent') {
    foreach (rows("SELECT DISTINCT cl.id, cl.name FROM parent_links pl JOIN class_students cs ON cs.student_id = pl.student_id JOIN classes cl ON cl.id = cs.class_id AND cl.status = 'active' WHERE pl.parent_id = ? ORDER BY cl.name", [$uid]) as $c) $scopes['c' . $c['id']] = ['class', (int)$c['id'], 'Lớp ' . $c['name']];
} else {
    foreach (rows("SELECT id, name FROM classes WHERE status = 'active'" . ($role === 'teacher' ? ' AND teacher_id = ' . $uid : '') . ' ORDER BY name LIMIT 200') as $c) $scopes['c' . $c['id']] = ['class', (int)$c['id'], 'Lớp ' . $c['name']];
    foreach (rows('SELECT id, name FROM grades ORDER BY sort_order') as $g) $scopes['g' . $g['id']] = ['grade', (int)$g['id'], 'Cả ' . mb_strtolower($g['name'])];
}
$scopes['all'] = ['all', 0, 'Toàn trường'];
$sk = input('scope');
if (!isset($scopes[$sk])) $sk = array_key_first($scopes);
$period = in_array(input('period'), ['week', 'month', 'all'], true) ? input('period') : 'week';
$scope = $scopes[$sk];
$board = xp_leaderboard([$scope[0], $scope[1]], $period, 200);
$kids = $role === 'parent' ? array_map('intval', array_column(rows('SELECT student_id FROM parent_links WHERE parent_id = ?', [$uid]), 'student_id')) : [];
$isMe = fn(array $r) => (int)$r['id'] === $uid || in_array((int)$r['id'], $kids, true);
$mine = null; $above = null;
foreach ($board as $i => $r) if ($isMe($r)) { $mine = $r; $above = $board[$i - 1] ?? null; break; }
$top = array_slice($board, 0, 3);
$rest = array_slice($board, 3);
$maxXp = $board ? max(1, $board[0]['xp']) : 1;
$link = fn(array $p) => url('leaderboard', array_merge(['scope' => $sk, 'period' => $period], $p));
if ($period === 'week') { $ends = strtotime('monday next week'); $left = $ends - time(); }

app_start('Bảng xếp hạng', 'leaderboard');
page_head('Bảng xếp hạng', 'Thi đua học tập: học bài, làm đề, giữ chuỗi ngày học để ghi điểm XP');
?>
<div class="lb-bar card" data-anim>
  <div class="segmented"><?php foreach (['week' => 'Tuần này', 'month' => 'Tháng này', 'all' => 'Mọi lúc'] as $k => $lbl): ?><a class="seg<?= $period === $k ? ' on' : '' ?>" href="<?= e($link(['period' => $k])) ?>"><?= $lbl ?></a><?php endforeach; ?></div>
  <form method="get" class="row"><input type="hidden" name="p" value="leaderboard"><input type="hidden" name="period" value="<?= e($period) ?>">
    <label class="sr" for="lb-scope">Phạm vi</label><select id="lb-scope" name="scope" class="select-sm" data-autosubmit><?php foreach ($scopes as $k => $s): ?><option value="<?= e($k) ?>"<?= $k === $sk ? ' selected' : '' ?>><?= e($s[2]) ?></option><?php endforeach; ?></select></form>
  <?php if ($period === 'week'): ?><span class="small muted lb-reset"><?= icon('clock', 'ic-xs') ?> Tuần mới bắt đầu sau <b><?= intdiv($left, 86400) ? intdiv($left, 86400) . ' ngày ' : '' ?><?= intdiv($left % 86400, 3600) ?> giờ</b></span><?php endif; ?>
</div>

<div class="grid g-main mt-3">
  <div class="stack">
    <?php if (!$board): ?>
      <div class="card"><?= empty_state('trophy', 'Chưa có ai ghi điểm ' . mb_strtolower(xp_period_label($period)), 'Học một bài hoặc làm một đề luyện để mở màn bảng xếp hạng!', $role === 'student' ? '<a class="btn btn-primary" href="' . e(url('exams')) . '">' . icon('clipboard') . 'Làm đề ngay</a>' : '') ?></div>
    <?php else: ?>
      <section class="card podium-card" data-anim>
        <h2 class="sr"><?= e($scope[2]) ?> · <?= e(xp_period_label($period)) ?></h2>
        <div class="podium">
          <?php foreach ([1, 0, 2] as $pos): $r = $top[$pos] ?? null; if (!$r) { echo '<div class="pod empty"></div>'; continue; } ?>
            <div class="pod pod-<?= $r['rank'] ?><?= $isMe($r) ? ' me' : '' ?>">
              <?php if ($r['rank'] === 1): ?><span class="crown" aria-hidden="true"><?= icon('trophy') ?></span><?php endif; ?>
              <?= avatar($r, 'lg') ?>
              <b class="pod-name"><?= e($r['name']) ?></b>
              <span class="pod-xp"><?= num($r['xp']) ?> XP</span>
              <div class="pod-block"><span><?= (int)$r['rank'] ?></span></div>
            </div>
          <?php endforeach; ?>
        </div>
      </section>
      <?php if ($rest): ?>
        <section class="card" data-anim>
          <ol class="lb-list">
            <?php foreach ($rest as $r): ?>
              <li class="<?= $isMe($r) ? 'me' : '' ?>"><span class="rk"><?= (int)$r['rank'] ?></span><?= avatar($r, 'sm') ?>
                <span class="nm"><b><?= e($r['name']) ?><?= (int)$r['id'] === $uid ? ' <small>(bạn)</small>' : (in_array((int)$r['id'], $kids, true) ? ' <small>(con)</small>' : '') ?></b><span class="progress"><span style="--w:<?= (int)round($r['xp'] * 100 / $maxXp) ?>%"></span></span></span>
                <span class="lb-days small muted" title="Số ngày có học"><?= icon('flame', 'ic-xs') ?><?= (int)$r['days'] ?></span>
                <b class="lb-xp"><?= num($r['xp']) ?> <small>XP</small></b></li>
            <?php endforeach; ?>
          </ol>
        </section>
      <?php endif; ?>
    <?php endif; ?>
  </div>
  <aside class="stack">
    <?php if ($role === 'student'): $total = xp_total($uid); $lv = xp_level($total); ?>
      <section class="card card-pad me-card" data-anim>
        <div class="row" style="flex-wrap:nowrap"><?= avatar($u, 'lg') ?><div class="grow"><b><?= e($u['name']) ?></b><div class="small muted">Cấp <?= $lv['level'] ?> · <?= num($total) ?> XP tích lũy</div></div></div>
        <div class="progress lg mt-2"><span style="--w:<?= $lv['pct'] ?>%"></span></div>
        <div class="small muted mt-1">Còn <b><?= num($lv['need'] - $lv['into']) ?> XP</b> để lên cấp <?= $lv['level'] + 1 ?></div>
        <div class="me-rank mt-2">
          <?php if ($mine): ?>
            <div><b>#<?= (int)$mine['rank'] ?></b><small><?= e($scope[2]) ?></small></div><div><b><?= num($mine['xp']) ?></b><small>XP <?= mb_strtolower(xp_period_label($period)) ?></small></div>
          <?php else: ?><p class="small muted" style="margin:0">Bạn chưa có điểm <?= mb_strtolower(xp_period_label($period)) ?>. Học một bài để vào bảng!</p><?php endif; ?>
        </div>
        <?php if ($mine && $above): ?><p class="small mt-2" style="margin-bottom:0"><?= icon('zap', 'ic-xs') ?> Thêm <b><?= num($above['xp'] - $mine['xp'] + 1) ?> XP</b> nữa để vượt <b><?= e(first_name($above['name'])) ?></b>!</p>
        <?php elseif ($mine && (int)$mine['rank'] === 1): ?><p class="small mt-2" style="margin-bottom:0"><?= icon('trophy', 'ic-xs') ?> Bạn đang dẫn đầu. Giữ vững nhé!</p><?php endif; ?>
      </section>
    <?php endif; ?>
    <section class="card card-pad" data-anim>
      <h2 class="card-title">Cách ghi điểm XP</h2>
      <ul class="xp-rules"><?php foreach (xp_rules() as [$ic, $txt, $pts]): ?><li><span class="xp-ic"><?= icon($ic) ?></span><span class="grow"><?= e($txt) ?></span><b><?= e($pts) ?></b></li><?php endforeach; ?></ul>
      <p class="small muted" style="margin:10px 0 0">Làm lại một đề chỉ tính lần điểm cao nhất, nên hãy tập trung học thật, không cần làm ẩu nhiều lần.</p>
    </section>
  </aside>
</div>
<?php app_end();
