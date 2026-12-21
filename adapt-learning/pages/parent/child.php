<?php
/** Phụ huynh: kết quả học tập chi tiết của một con — điểm, bài tập, năng lực, thi đua, lịch học */
$u = require_role('parent');
$id = input_int('id');
$c = row('SELECT us.*, g.name grade_name FROM parent_links pl JOIN users us ON us.id = pl.student_id LEFT JOIN grades g ON g.id = us.grade_id WHERE pl.parent_id = ? AND pl.student_id = ?', [$u['id'], $id]);
if (!$c) { http_response_code(404); render_error(404, 'Bạn chưa liên kết với tài khoản học sinh này.'); return; }

$classes = student_classes($id);
$start = (new DateTimeImmutable('monday this week'))->modify('-3 weeks');
$days = array_flip(array_column(rows('SELECT day FROM study_days WHERE user_id = ? AND day >= ?', [$id, $start->format('Y-m-d')]), 'day'));
$recent = rows("SELECT l.title, l.type, lp.completed_at, co.title course_title FROM lesson_progress lp JOIN lessons l ON l.id = lp.lesson_id
                  JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id
                 WHERE lp.user_id = ? AND lp.completed_at IS NOT NULL ORDER BY lp.completed_at DESC LIMIT 8", [$id]);
$done = (int)val('SELECT COUNT(*) FROM lesson_progress WHERE user_id = ? AND completed_at IS NOT NULL', [$id]);

// ---- Bảng điểm tổng hợp (thang 10)
$items = [];
foreach (rows("SELECT a.lesson_id, l.title, s.name subject, s.color, MAX(a.percent) best, MAX(a.passed) passed, MAX(a.submitted_at) at, COUNT(*) n
                 FROM quiz_attempts a JOIN lessons l ON l.id = a.lesson_id JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id LEFT JOIN subjects s ON s.id = co.subject_id
                WHERE a.user_id = ? AND a.submitted_at IS NOT NULL GROUP BY a.lesson_id, l.title, s.name, s.color", [$id]) as $r)
    $items[] = ['type' => 'Kiểm tra bài học', 'icon' => 'check-circle', 'title' => $r['title'], 'subject' => $r['subject'], 'color' => $r['color'], 'at' => $r['at'], 's10' => $r['best'] / 10, 'note' => ($r['passed'] ? 'Đạt' : 'Chưa đạt') . ' · ' . $r['n'] . ' lần làm'];
foreach (rows("SELECT ex.title, ex.kind, s.name subject, s.color, MAX(a.percent) best, MAX(a.submitted_at) at, COUNT(*) n
                 FROM exam_attempts a JOIN exams ex ON ex.id = a.exam_id LEFT JOIN subjects s ON s.id = ex.subject_id
                WHERE a.user_id = ? AND a.submitted_at IS NOT NULL GROUP BY a.exam_id, ex.title, ex.kind, s.name, s.color", [$id]) as $r)
    $items[] = ['type' => exam_kind_label($r['kind']), 'icon' => 'clipboard', 'title' => $r['title'], 'subject' => $r['subject'], 'color' => $r['color'], 'at' => $r['at'], 's10' => $r['best'] / 10, 'note' => $r['n'] . ' lần làm · lấy lần cao nhất'];
$hw = hw_for_student($id);
foreach ($hw as $h) if ($h['sub_status'] === 'graded')
    $items[] = ['type' => 'Bài tập về nhà', 'icon' => 'pen', 'title' => $h['title'], 'subject' => $h['class_name'], 'color' => $h['subject_color'], 'at' => $h['graded_at'], 's10' => (float)$h['score'] * 10 / max(1, (float)$h['max_score']), 'note' => hw_score($h['score']) . '/' . hw_score($h['max_score']) . ($h['is_late'] ? ' · nộp muộn' : '')];
usort($items, fn($a, $b) => strcmp((string)$b['at'], (string)$a['at']));
$avg10 = $items ? array_sum(array_column($items, 's10')) / count($items) : null;
$trend = array_reverse(array_slice($items, 0, 12));
$levels = rows('SELECT sl.*, s.name subject_name, s.color subject_color, s.icon subject_icon FROM student_levels sl JOIN subjects s ON s.id = sl.subject_id WHERE sl.user_id = ? ORDER BY s.sort_order', [$id]);
$hwPending = array_values(array_filter($hw, fn($h) => !$h['sub_id'] || $h['sub_status'] === 'returned'));
$hwOnTime = count(array_filter($hw, fn($h) => $h['sub_id'] && !$h['is_late']));
$feedback = rows("SELECT a.title, sub.feedback, sub.score, a.max_score, sub.graded_at, t.name teacher FROM assignment_submissions sub JOIN assignments a ON a.id = sub.assignment_id LEFT JOIN users t ON t.id = sub.graded_by
                   WHERE sub.student_id = ? AND sub.feedback IS NOT NULL AND sub.feedback <> '' ORDER BY sub.graded_at DESC LIMIT 4", [$id]);
$rank = xp_my_rank($c);
$tab = in_array(input('tab'), ['scores', 'homework', 'activity'], true) ? input('tab') : 'scores';
$self = url('p_child', ['id' => $id]);

app_start($c['name'], 'p_children');
page_head($c['name'], e(($c['grade_name'] ?? 'Chưa chọn khối') . ' · Hoạt động gần nhất: ' . ($c['last_login_at'] ? time_ago($c['last_login_at']) : 'chưa đăng nhập')), '<a class="btn btn-primary" href="' . e(url('learner', ['id' => $id])) . '">' . icon('layers') . 'Hồ sơ người học</a>', crumbs(['Con của tôi' => url('p_children'), $c['name'] => null]));
?>
<div class="grid g-4">
  <div class="card stat" data-anim><span class="stat-ic amber"><?= icon('target') ?></span><div><div class="stat-label">Điểm trung bình</div><div class="stat-value"><?= $avg10 !== null ? '<span class="' . score10_class($avg10) . '" style="color:var(--sc)">' . score10($avg10 * 10) . '</span>' : '—' ?> <small class="muted">/10</small></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic red"><?= icon('pen') ?></span><div><div class="stat-label">Bài tập chưa nộp</div><div class="stat-value" data-count="<?= count($hwPending) ?>">0</div></div></div>
  <div class="card stat" data-anim><span class="stat-ic"><?= icon('trophy') ?></span><div><div class="stat-label">Hạng tuần · <?= e($rank['scope']) ?></div><div class="stat-value"><?= $rank['rank'] ? '#' . $rank['rank'] . ' <small class="muted">/ ' . $rank['of'] . '</small>' : '—' ?></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic green"><?= icon('flame') ?></span><div><div class="stat-label">Chuỗi ngày học</div><div class="stat-value"><span data-count="<?= streak($id) ?>">0</span> <small>ngày</small></div></div></div>
</div>

<div class="tabs mt-3">
  <a class="tab<?= $tab === 'scores' ? ' active' : '' ?>" href="<?= e($self) ?>"><?= icon('chart') ?>Bảng điểm <span class="badge"><?= count($items) ?></span></a>
  <a class="tab<?= $tab === 'homework' ? ' active' : '' ?>" href="<?= e(url_q($self) . 'tab=homework') ?>"><?= icon('pen') ?>Bài tập về nhà <span class="badge"><?= count($hw) ?></span></a>
  <a class="tab<?= $tab === 'activity' ? ' active' : '' ?>" href="<?= e(url_q($self) . 'tab=activity') ?>"><?= icon('calendar') ?>Học tập & lớp</a>
</div>

<?php if ($tab === 'scores'): ?>
<div class="grid g-main">
  <div class="stack">
    <?php if (count($trend) >= 2):
      $w = 640; $h = 170; $pad = 28; $n = count($trend);
      $pts = [];
      foreach ($trend as $i => $t) $pts[] = [$pad + ($w - 2 * $pad) * $i / max(1, $n - 1), $h - $pad - ($h - 2 * $pad) * min(10, $t['s10']) / 10, $t];
      $path = implode(' ', array_map(fn($p) => round($p[0], 1) . ',' . round($p[1], 1), $pts)); ?>
      <section class="card card-pad" data-anim>
        <div class="row-between"><h2 class="card-title" style="margin:0">Diễn biến điểm gần đây</h2><span class="small muted"><?= $n ?> bài gần nhất</span></div>
        <svg class="trend" viewBox="0 0 <?= $w ?> <?= $h ?>" role="img" aria-label="Biểu đồ điểm các bài gần đây">
          <?php foreach ([5, 8] as $g): $y = $h - $pad - ($h - 2 * $pad) * $g / 10; ?><line x1="<?= $pad ?>" x2="<?= $w - $pad ?>" y1="<?= $y ?>" y2="<?= $y ?>" class="tg<?= $g ?>"/><text x="4" y="<?= $y + 4 ?>"><?= $g ?></text><?php endforeach; ?>
          <polyline points="<?= $path ?>" class="tl"/>
          <?php foreach ($pts as [$x, $y, $t]): ?><circle cx="<?= round($x, 1) ?>" cy="<?= round($y, 1) ?>" r="5" class="tp <?= score10_class($t['s10']) ?>"><title><?= e($t['title'] . ': ' . score10($t['s10'] * 10)) ?></title></circle><?php endforeach; ?>
        </svg>
      </section>
    <?php endif; ?>
    <?php $cm = user_mastery($id); if ($cm): uasort($cm, fn($a, $b) => (float)$a['mastery'] <=> (float)$b['mastery']); $weakC = array_slice(array_filter($cm, fn($r) => (float)$r['mastery'] < 0.7), 0, 4); $strongC = array_slice(array_reverse(array_filter($cm, fn($r) => (float)$r['mastery'] >= 0.7), true), 0, 4); ?>
    <section class="card" data-anim>
      <div class="card-head"><h2 class="card-title" style="margin:0">Năng lực theo kỹ năng</h2><span class="small muted"><?= count(array_filter($cm, fn($r) => (float)$r['mastery'] >= 0.7)) ?>/<?= count($cm) ?> kỹ năng đã vững</span></div>
      <div class="grid g-2 card-body" style="gap:18px">
        <div><b class="small">Con cần củng cố</b><?php if (!$weakC): ?><p class="small muted">Không có kỹ năng nào yếu. Tuyệt vời!</p><?php endif; ?>
          <?php foreach ($weakC as $r): ?><div class="pk-row"><span class="ellipsis"><?= e($r['name']) ?></span><?= mastery_chip((float)$r['mastery']) ?></div><?php endforeach; ?></div>
        <div><b class="small">Con làm tốt</b><?php if (!$strongC): ?><p class="small muted">Chưa có kỹ năng nào đạt mức vững.</p><?php endif; ?>
          <?php foreach ($strongC as $r): ?><div class="pk-row"><span class="ellipsis"><?= e($r['name']) ?></span><?= mastery_chip((float)$r['mastery']) ?></div><?php endforeach; ?></div>
      </div>
      <p class="small muted card-body" style="padding-top:0">Hệ thống tự nhắc con ôn lại những phần chưa vững trong mục "Ôn tập thông minh".</p>
    </section>
    <?php endif; ?>
    <section class="card" data-anim>
      <div class="card-head"><h2 class="card-title" style="margin:0">Bảng điểm của con</h2><span class="small muted">Thang điểm 10</span></div>
      <?php if (!$items): ?><?= empty_state('chart', 'Chưa có điểm', 'Điểm bài kiểm tra, đề luyện và bài tập về nhà sẽ hiện ở đây.') ?><?php else: ?>
      <div class="table-wrap"><table class="table">
        <thead><tr><th>Bài</th><th>Loại</th><th class="text-center">Điểm</th><th>Ngày</th></tr></thead>
        <tbody>
        <?php foreach ($items as $it): ?>
          <tr><td><span class="person"><span class="dot-mark" style="--c:<?= e($it['color'] ?: '#1D3B9A') ?>"></span><span><b><?= e($it['title']) ?></b><small><?= e(($it['subject'] ?? '') . ' · ' . $it['note']) ?></small></span></span></td>
            <td class="small nowrap"><?= icon($it['icon'], 'ic-xs') ?> <?= e($it['type']) ?></td>
            <td class="text-center"><b class="score-pill <?= score10_class($it['s10']) ?>"><?= score10($it['s10'] * 10) ?></b></td>
            <td class="small muted nowrap"><?= e(vn_date($it['at'])) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </section>
  </div>
  <aside class="stack">
    <section class="card card-pad" data-anim>
      <h2 class="card-title">Năng lực theo môn</h2>
      <?php if (!$levels): ?><p class="small muted">Con chưa làm bài test đầu vào nào.</p><?php endif; ?>
      <div class="stack mt-1" style="gap:10px"><?php foreach ($levels as $lv): ?><div class="row" style="flex-wrap:nowrap"><?= subject_tile($lv['subject_icon'], $lv['subject_color'], 'sm') ?><span class="grow"><b><?= e($lv['subject_name']) ?></b></span><?= level_badge($lv['level']) ?><b class="small"><?= (int)$lv['percent'] ?>%</b></div><?php endforeach; ?></div>
    </section>
    <?php if ($feedback): ?>
      <section class="card" data-anim>
        <div class="card-head"><h2 class="card-title" style="margin:0">Nhận xét của thầy cô</h2></div>
        <div class="list"><?php foreach ($feedback as $f): ?><div class="list-item fb-item"><span class="meta"><b><?= e($f['title']) ?> · <?= hw_score($f['score']) ?>/<?= hw_score($f['max_score']) ?></b><small class="fb-text"><?= e(mb_strimwidth($f['feedback'], 0, 220, '…')) ?></small><small class="muted"><?= e(($f['teacher'] ?? '') . ' · ' . time_ago($f['graded_at'])) ?></small></span></div><?php endforeach; ?></div>
      </section>
    <?php endif; ?>
  </aside>
</div>

<?php elseif ($tab === 'homework'): ?>
<div class="card" data-anim>
  <div class="card-head"><h2 class="card-title" style="margin:0">Bài tập về nhà</h2><span class="small muted">Nộp đúng hạn <?= $hwOnTime ?>/<?= count($hw) ?></span></div>
  <?php if (!$hw): ?><?= empty_state('pen', 'Chưa có bài tập', 'Bài tập thầy cô giao sẽ hiện ở đây.') ?><?php endif; ?>
  <div class="list hw-list">
    <?php foreach ($hw as $h): $st = $h['sub_id'] ? $h['sub_status'] : hw_status($h, null); ?>
      <div class="list-item hw-row"><?= subject_tile($h['subject_icon'], $h['subject_color'], 'sm') ?>
        <span class="meta"><b><?= e($h['title']) ?></b><small><?= e($h['class_name']) ?><?= $h['submitted_at'] ? ' · nộp ' . e(vn_date($h['submitted_at'], true)) : '' ?></small></span>
        <span class="hw-due small"><?= $h['due_at'] ? e(vn_date($h['due_at'], true)) : 'Không hạn' ?><small><?= in_array($st, ['todo', 'late', 'returned'], true) && $h['due_at'] ? e(hw_due_label($h['due_at'])) : '' ?></small></span>
        <?= hw_status_badge($st, $h['sub_id'] ? ['is_late' => $h['is_late'], 'score' => $h['score']] : null, $h) ?></div>
    <?php endforeach; ?>
  </div>
</div>

<?php else: ?>
<div class="grid g-main">
  <div class="stack">
    <section class="card" data-anim>
      <div class="card-head"><h2>Các lớp của con</h2></div>
      <div class="card-body bars">
        <?php foreach ($classes as $cl): $p = class_progress((int)$cl['id'], $id); $unread = board_unread((int)$cl['id'], (int)$u['id']); ?>
          <div class="bar-row" style="grid-template-columns:200px 1fr 90px 110px"><span class="person"><?= subject_tile($cl['subject_icon'], $cl['subject_color'], 'sm') ?><span><b class="ellipsis"><?= e($cl['name']) ?></b><small><?= e($cl['teacher_name'] ?? '') ?></small></span></span><?= progress_bar($p['pct'], $p['pct'] >= 100 ? 'done' : '') ?><b><?= $p['done'] ?>/<?= $p['total'] ?> · <?= $p['pct'] ?>%</b>
            <a class="btn btn-sm btn-ghost" href="<?= e(url('board', ['class' => $cl['id']])) ?>"><?= icon('message') ?>Bảng tin<?= $unread ? ' <span class="badge b-red">' . $unread . '</span>' : '' ?></a></div>
        <?php endforeach; ?>
        <?php if (!$classes): ?><p class="muted">Con chưa tham gia lớp nào.</p><?php endif; ?>
      </div>
    </section>
    <section class="card" data-anim>
      <div class="card-head"><h2>Bài học gần đây · <?= $done ?> bài đã học xong</h2></div>
      <?php if (!$recent): ?><p class="card-body muted">Chưa có bài nào được hoàn thành.</p><?php endif; ?>
      <div class="list">
        <?php foreach ($recent as $r): ?>
          <div class="list-item"><span class="done-ic" style="width:28px;height:28px;border-radius:50%;background:var(--green);color:#fff;display:flex;align-items:center;justify-content:center"><?= icon('check', 'ic-xs') ?></span><span class="meta"><b><?= e($r['title']) ?></b><small><?= e($r['course_title']) ?> · <?= e(lesson_type_label($r['type'])) ?></small></span><span class="small muted nowrap"><?= e(time_ago($r['completed_at'])) ?></span></div>
        <?php endforeach; ?>
      </div>
    </section>
  </div>
  <aside class="card card-pad" data-anim>
    <h2 class="card-title">Lịch học 4 tuần qua</h2>
    <p class="muted small mt-1">Ô màu xanh là ngày con có học · <?= count($days) ?>/28 ngày.</p>
    <div class="heatmap mt-2">
      <?php foreach (['T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'CN'] as $d): ?><span class="hm-label"><?= $d ?></span><?php endforeach; ?>
      <?php for ($i = 0; $i < 28; $i++):
          $d = $start->modify("+$i day");
          $future = $d > new DateTimeImmutable('today');
          $on = isset($days[$d->format('Y-m-d')]); ?>
        <span class="hm-cell<?= $on ? ' on' : '' ?><?= $future ? ' future' : '' ?>" title="<?= $d->format('d/m') ?><?= $on ? ' · có học' : '' ?>" style="--i:<?= $i ?>"></span>
      <?php endfor; ?>
    </div>
  </aside>
</div>
<?php endif; ?>
<?php app_end();
