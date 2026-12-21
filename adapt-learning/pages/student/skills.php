<?php
/** Luyện chủ điểm & tiến độ học tập: thành thạo từng chủ điểm (điểm /100), số câu đúng/sai, tiến bộ 30 ngày, lịch sử làm bài */
$u = require_role('student');
$uid = (int)$u['id'];
$courses = rows("SELECT co.id, co.title, s.icon subject_icon, s.color subject_color FROM courses co LEFT JOIN subjects s ON s.id = co.subject_id
                  WHERE co.status = 'published' AND co.id IN (SELECT x.course_id FROM " . student_courses_sql() . " x) ORDER BY s.sort_order, co.title", [$uid, $uid]);
$all = user_mastery($uid);
$stats = skill_answer_stats($uid);
$levels = [0, 0, 0, 0];
foreach ($all as $r) { $m = (float)$r['mastery']; $levels[$m >= 0.9 ? 3 : ($m >= 0.7 ? 2 : ($m >= 0.4 ? 1 : 0))]++; }
$due = review_skills($uid, 20);
$progress = skills_progress($uid);
$daily = daily_answers($uid, 30);
$maxDay = max(1, max(array_column($daily, 'n')));
$activity = recent_activity($uid, 7);
$tab = in_array(input('tab'), ['topics', 'progress'], true) ? input('tab') : 'topics';

$topicCard = function (int $sid, string $name, ?array $r, int $nq = 0) use ($stats): string {
    $m = $r ? (float)$r['mastery'] : null;
    $pts = $m === null ? 0 : (int)round($m * 100);
    $st = $stats[$sid] ?? ['n' => 0, 'r' => 0, 'w' => 0];
    [$lvl] = mastery_level($m);
    return '<div class="card topic-card" data-anim>'
        . '<h3>' . e($name) . '</h3>'
        . '<div class="topic-pts"><span class="lvl">' . e(mb_strtoupper($lvl)) . '</span><span class="bar"><span style="--w:' . $pts . '%"></span></span><b>' . $pts . '/100</b></div>'
        . '<div class="topic-stats"><span>' . icon('help', 'ic-xs') . ' ' . $st['n'] . ' câu đã làm</span><span class="r">' . icon('check', 'ic-xs') . ' ' . $st['r'] . ' đúng</span><span class="w">' . icon('x', 'ic-xs') . ' ' . $st['w'] . ' sai</span>'
        . ($r && $r['due_at'] ? '<span>' . icon('calendar', 'ic-xs') . ' ôn ' . e(strtotime($r['due_at']) <= time() ? 'hôm nay' : vn_date($r['due_at'])) . '</span>' : '') . '</div>'
        . '<div class="topic-actions"><a class="btn btn-sm ' . ($m === null || $m < 0.7 ? 'btn-primary' : 'btn-outline') . '" href="' . e(url('practice', ['skill' => $sid])) . '">' . icon('play-solid') . 'Luyện ngay</a>'
        . '<a class="btn btn-sm btn-ghost" href="' . e(url('practice', ['build' => 1, 'skills' => [$sid]])) . '">' . icon('sliders') . 'Chọn độ khó</a></div>'
        . '</div>';
};

app_start('Luyện chủ điểm', 'skills');
page_head('Luyện chủ điểm', 'Mỗi chủ điểm em đã nắm được bao nhiêu · luyện đúng chỗ còn hổng · cập nhật sau mỗi câu em làm',
    '<a class="btn btn-outline" href="' . e(url('practice', ['new' => 1])) . '">' . icon('refresh') . 'Ôn tập thông minh' . ($due ? ' <span class="badge">' . count($due) . '</span>' : '') . '</a>'
    . '<a class="btn btn-primary" href="' . e(url('practice', ['build' => 1])) . '">' . icon('sliders') . 'Tạo phiên ôn luyện</a>');
?>
<div class="grid g-4">
  <?php foreach ([['Thành thạo', 'm4', 3], ['Khá vững', 'm3', 2], ['Đang tiến bộ', 'm2', 1], ['Chưa vững', 'm1', 0]] as [$t, $cls, $k]): ?>
    <div class="card stat" data-anim><span class="stat-ic mdot <?= $cls ?>"><?= icon('target') ?></span><div><div class="stat-label"><?= $t ?></div><div class="stat-value" data-count="<?= $levels[$k] ?>">0</div></div></div>
  <?php endforeach; ?>
</div>

<div class="tabs mt-3">
  <a class="tab<?= $tab === 'topics' ? ' active' : '' ?>" href="<?= e(url('skills')) ?>">Chủ điểm</a>
  <a class="tab<?= $tab === 'progress' ? ' active' : '' ?>" href="<?= e(url('skills', ['tab' => 'progress'])) ?>">Tiến độ học tập</a>
</div>

<?php if ($tab === 'progress'): ?>
  <div class="grid g-main mt-2">
    <div class="stack">
      <section class="card" data-anim>
        <div class="card-head"><div><h2 class="card-title" style="margin:0"><?= icon('chart') ?> Câu hỏi đã ôn 30 ngày qua</h2><small class="muted"><?= num(array_sum(array_column($daily, 'n'))) ?> câu · <?= num(array_sum(array_column($daily, 'r'))) ?> câu đúng</small></div></div>
        <div class="card-body"><div class="spark tall" aria-label="Số câu mỗi ngày"><?php foreach ($daily as $d => $v): ?><span style="--h:<?= max(3, (int)round($v['n'] * 100 / $maxDay)) ?>%" class="<?= $v['n'] ? 's-good' : 's-none' ?>" title="<?= e(vn_date($d)) ?>: <?= $v['n'] ?> câu, đúng <?= $v['r'] ?>"></span><?php endforeach; ?></div>
          <div class="row-between small muted mt-1"><span><?= e(vn_date(array_key_first($daily))) ?></span><span>Hôm nay</span></div></div>
      </section>
      <section class="card" data-anim>
        <div class="card-head"><div><h2 class="card-title" style="margin:0"><?= icon('zap') ?> Các chủ điểm đã tiến bộ</h2><small class="muted">So với 1 tháng trước</small></div></div>
        <?php if (!$progress): ?><?= empty_state('zap', 'Chưa có số liệu tiến bộ', 'Luyện đều mỗi ngày, các chủ điểm em tiến bộ sẽ hiện ở đây.') ?>
        <?php else: ?>
          <div class="table-wrap"><table class="ana-table"><thead><tr><th>Chủ điểm</th><th>1 tháng trước</th><th>Hiện tại</th><th></th></tr></thead><tbody>
            <?php foreach ($progress as $p): ?>
              <tr><td><b><?= e($p['name']) ?></b></td><td class="num muted"><?= $p['before'] === null ? 'chưa học' : (int)round($p['before'] * 100) . '/100' ?></td><td class="num"><?= (int)round($p['now'] * 100) ?>/100</td><td><span class="badge b-green">+<?= (int)round($p['delta'] * 100) ?></span></td></tr>
            <?php endforeach; ?>
          </tbody></table></div>
        <?php endif; ?>
      </section>
    </div>
    <aside class="stack">
      <section class="card" data-anim>
        <div class="card-head"><h2 class="card-title" style="margin:0"><?= icon('clock') ?> Chi tiết bài làm 7 ngày</h2></div>
        <?php if (!$activity): ?><?= empty_state('clock', 'Em chưa làm bài nào', 'Làm đề hoặc luyện chủ điểm, lịch sử sẽ hiện ở đây.') ?>
        <?php else: ?><div class="list">
          <?php foreach (array_slice($activity, 0, 15) as $a): ?>
            <a class="list-item" href="<?= e($a['url']) ?>"><span class="stat-ic sm"><?= icon($a['icon']) ?></span><span class="meta"><b class="ellipsis"><?= e($a['title']) ?></b><small><?= e($a['kind']) ?> · <?= e(vn_date($a['t'], true)) ?></small></span><b class="small"><?= e($a['score']) ?></b></a>
          <?php endforeach; ?>
        </div><?php endif; ?>
      </section>
    </aside>
  </div>
<?php else: ?>
  <?php if (!$all && !$courses): ?>
    <div class="card mt-2"><?= empty_state('target', 'Chưa có dữ liệu năng lực', 'Làm bài kiểm tra trong khóa học, đề luyện tập hoặc bài test đầu vào, hệ thống sẽ vẽ bản đồ chủ điểm của em ở đây.', '<a class="btn btn-primary" href="' . e(url('learn')) . '">' . icon('book-open') . 'Vào khóa học</a>') ?></div>
  <?php endif; ?>
  <?php $shown = [];
  foreach ($courses as $co):
      $skills = course_skills((int)$co['id']);
      if (!$skills) continue;
      $mine = array_intersect_key($all, $skills);
      $strong = count(array_filter($mine, fn($r) => (float)$r['mastery'] >= 0.7));
      $pct = (int)round($strong * 100 / count($skills)); ?>
    <section class="mt-3 skill-course">
      <div class="row-between" style="margin-bottom:10px"><div class="row" style="gap:12px;flex-wrap:nowrap"><?= subject_tile($co['subject_icon'], $co['subject_color'], 'sm') ?><div><h2 style="margin:0;font-size:18px"><?= e($co['title']) ?></h2><small class="muted"><?= $strong ?>/<?= count($skills) ?> chủ điểm đã vững</small></div></div>
        <span class="pring sm" style="--p:<?= $pct ?>"><b><?= $pct ?>%</b></span></div>
      <div class="grid g-auto">
        <?php foreach ($skills as $sid => $s): $shown[$sid] = true; echo $topicCard((int)$sid, $s['name'], $mine[$sid] ?? null, (int)$s['n_q']); endforeach; ?>
      </div>
    </section>
  <?php endforeach;
  $other = array_diff_key($all, $shown);
  if ($other): ?>
    <section class="mt-3">
      <div class="row-between" style="margin-bottom:10px"><div><h2 style="margin:0;font-size:18px">Chủ điểm từ đề luyện &amp; bài test</h2><small class="muted">Kỹ năng em đã gặp khi làm đề, bài kiểm tra đầu vào</small></div></div>
      <div class="grid g-auto"><?php foreach ($other as $sid => $r) echo $topicCard((int)$sid, $r['name'], $r); ?></div>
    </section>
  <?php endif; ?>
<?php endif; ?>
<?php app_end();
