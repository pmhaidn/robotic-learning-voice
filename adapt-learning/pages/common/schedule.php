<?php
/** Lịch học trực tuyến theo tuần: học sinh, phụ huynh xem lịch & vào lớp; giáo viên xếp lịch lặp lại cho lớp nhóm hoặc kèm 1-1 */
$u = require_login();
$role = $u['role'];
$isStaff = in_array($role, ['teacher', 'admin'], true);
$classId = input_int('class') ?: null;
$w = max(-26, min(26, input_int('w')));
$self = url('schedule', array_filter(['class' => $classId, 'w' => $w ?: null]));

if (is_post() && $isStaff && input('action') === 'delete') {
    verify_csrf();
    $s = live_session(input_int('id'));
    if (!$s || !live_is_host($u, $s)) { flash('error', 'Không tìm thấy buổi học hoặc bạn không phụ trách lớp này.'); redirect($self); }
    $n = live_delete($s, input('all') === '1');
    flash('success', 'Đã xóa ' . $n . ' buổi học' . ($s['status'] === 'scheduled' && !empty($s['announced_at']) && strtotime($s['starts_at']) > time() ? ' và báo cho học sinh.' : '.'));
    redirect($self);
}

/* Lịch nháp: báo cho học sinh hoặc bỏ */
if (is_post() && $isStaff && in_array(input('action'), ['announce', 'discard'], true)) {
    verify_csrf();
    $cid = input_int('class_id') ?: null;
    if (input('action') === 'announce') {
        $n = live_announce($u, $cid);
        flash($n ? 'success' : 'info', $n ? 'Đã báo ' . $n . ' buổi học cho học sinh (thông báo trên web + email).' : 'Không có buổi nháp nào để báo.');
    } else {
        $d = live_drafts($u, $cid);
        foreach ($d as $x) q('DELETE FROM live_sessions WHERE id = ? AND announced_at IS NULL', [$x['id']]);
        flash('success', 'Đã xóa ' . count($d) . ' buổi nháp. Học sinh không nhận được thông báo nào.');
    }
    redirect($self);
}

if (is_post() && $isStaff) {
    verify_csrf();
    $cls = row('SELECT * FROM classes WHERE id = ?', [input_int('class_id')]);
    try {
        if (!$cls || !can_manage_class($u, $cls)) throw new InvalidArgumentException('Chọn lớp bạn phụ trách.');
        $announce = input('announce') === '1';
        $n = live_create_series($u, $cls, $_POST, $announce);
        flash($n ? 'success' : 'info', $n ? ($announce ? 'Đã xếp ' . $n . ' buổi học cho ' . $cls['name'] . ' và báo cho học sinh.' : 'Đã lưu nháp ' . $n . ' buổi học cho ' . $cls['name'] . '. Học sinh chưa được báo: kiểm tra lại trên lịch rồi bấm “Báo cho học sinh”.') : 'Không có buổi nào mới (trùng giờ đã có, hoặc ngày đã qua).');
    } catch (InvalidArgumentException $ex) { flash('error', $ex->getMessage()); }
    redirect(url('schedule', ['class' => $cls['id'] ?? null]));
}

$mon = strtotime('monday this week') + $w * 7 * 86400;
$list = live_list($u, date('Y-m-d 00:00:00', $mon), date('Y-m-d 00:00:00', $mon + 7 * 86400), $classId);
$byDay = [];
foreach ($list as $s) $byDay[date('Y-m-d', strtotime($s['starts_at']))][] = $s;
$myClasses = $isStaff ? rows("SELECT c.id, c.name, (SELECT COUNT(*) FROM class_students x WHERE x.class_id = c.id) n FROM classes c WHERE c.status = 'active'" . ($role === 'admin' ? '' : ' AND c.teacher_id = ' . (int)$u['id']) . ' ORDER BY c.name')
    : rows('SELECT c.id, c.name FROM classes c WHERE c.id IN (' . in_list(live_class_ids($u)) . ') ORDER BY c.name', live_class_ids($u) ?: [0]);
$prov = live_provider();
$drafts = $isStaff ? live_drafts($u, $classId) : [];
$draftBy = [];
foreach ($drafts as $d) { $draftBy[(int)$d['class_id']]['name'] = $d['class_name']; $draftBy[(int)$d['class_id']]['list'][] = $d; }
$next = live_next($u, 1)[0] ?? null;
$weekLabel = date('d/m', $mon) . ' – ' . date('d/m/Y', $mon + 6 * 86400);

app_start('Lịch học trực tuyến', 'schedule');
page_head($role === 'teacher' ? 'Lịch dạy trực tuyến' : ($role === 'parent' ? 'Lịch học của con' : 'Lịch học trực tuyến'),
    'Học trực tiếp với thầy cô ngay trong web · phòng mở trước giờ học ' . LIVE_OPEN_BEFORE . ' phút · tự điểm danh khi vào lớp',
    $isStaff ? '<a class="btn btn-primary" href="#plan">' . icon('plus') . 'Xếp lịch học</a>' : '');
?>
<?php if (!$prov): ?>
  <div class="alert alert-info" data-anim><?= icon('info') ?><span><b>Phòng học video chưa được cấu hình.</b> Lịch học vẫn dùng được, nhưng chưa vào phòng được.
    <?= $role === 'admin' ? '<a href="' . e(url('a_settings')) . '#live"><b>Cấu hình ngay</b></a>' : 'Hãy báo quản trị viên trung tâm.' ?></span></div>
<?php endif; ?>

<?php if ($next && live_state($next, live_is_host($u, $next)) === 'open'): ?>
  <div class="banner dark live-now" data-anim>
    <span class="banner-ic live-pulse"><?= icon('monitor') ?></span>
    <div class="grow"><b><?= strtotime($next['starts_at']) <= time() ? 'Đang diễn ra' : 'Sắp bắt đầu' ?>: <?= e($next['title']) ?></b><p><?= e(live_time_label($next)) ?> · <?= e($next['class_name']) ?></p></div>
    <?= live_join_button($u, $next, '') ?>
  </div>
<?php endif; ?>

<?php if ($draftBy): ?>
  <div class="card draft-box mt-3" data-anim>
    <div class="draft-head"><span class="draft-ic"><?= icon('clock') ?></span><div class="grow"><b>Lịch nháp, học sinh chưa được báo</b><small class="muted">Kiểm tra lại ngày giờ trên lịch tuần (buổi nháp có viền nét đứt). Đúng rồi thì bấm báo; xếp nhầm thì xóa, không ai nhận thông báo.</small></div></div>
    <?php foreach ($draftBy as $cid => $g): $first = $g['list'][0]; $last = end($g['list']); ?>
      <div class="draft-row">
        <div class="grow"><b><?= e($g['name']) ?></b> · <?= count($g['list']) ?> buổi<br><small class="muted"><?= e(LIVE_WEEKDAYS[(int)date('N', strtotime($first['starts_at']))] . ' ' . date('d/m H:i', strtotime($first['starts_at']))) ?><?= count($g['list']) > 1 ? ' → ' . e(LIVE_WEEKDAYS[(int)date('N', strtotime($last['starts_at']))] . ' ' . date('d/m H:i', strtotime($last['starts_at']))) : '' ?> · <?= e($first['title']) ?></small></div>
        <form method="post" action="<?= e($self) ?>" data-confirm="Báo <?= count($g['list']) ?> buổi học của <?= e($g['name']) ?> cho học sinh (thông báo + email)?"><?= csrf_field() ?><input type="hidden" name="action" value="announce"><input type="hidden" name="class_id" value="<?= (int)$cid ?>"><button class="btn btn-sm btn-primary" type="submit"><?= icon('send') ?>Báo cho học sinh</button></form>
        <form method="post" action="<?= e($self) ?>" data-confirm="Xóa <?= count($g['list']) ?> buổi nháp của <?= e($g['name']) ?>? Học sinh không nhận được thông báo nào." data-danger><?= csrf_field() ?><input type="hidden" name="action" value="discard"><input type="hidden" name="class_id" value="<?= (int)$cid ?>"><button class="btn btn-sm btn-ghost" type="submit"><?= icon('trash') ?>Xóa lịch nháp</button></form>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<div class="sched-bar mt-3">
  <div class="row">
    <a class="btn btn-icon btn-outline" href="<?= e(url('schedule', array_filter(['class' => $classId, 'w' => $w - 1]))) ?>" aria-label="Tuần trước"><?= icon('chevron-left') ?></a>
    <b class="sched-week"><?= $w === 0 ? 'Tuần này' : ($w === 1 ? 'Tuần sau' : ($w === -1 ? 'Tuần trước' : 'Tuần')) ?> · <?= e($weekLabel) ?></b>
    <a class="btn btn-icon btn-outline" href="<?= e(url('schedule', array_filter(['class' => $classId, 'w' => $w + 1]))) ?>" aria-label="Tuần sau"><?= icon('chevron-right') ?></a>
    <?php if ($w !== 0): ?><a class="btn btn-sm btn-ghost" href="<?= e(url('schedule', array_filter(['class' => $classId]))) ?>">Về tuần này</a><?php endif; ?>
  </div>
  <?php if (count($myClasses) > 1): ?>
    <select class="input sched-filter" data-nav-select aria-label="Lọc theo lớp">
      <option value="<?= e(url('schedule', array_filter(['w' => $w ?: null]))) ?>">Tất cả lớp</option>
      <?php foreach ($myClasses as $c): ?><option value="<?= e(url('schedule', array_filter(['class' => $c['id'], 'w' => $w ?: null]))) ?>"<?= (int)$c['id'] === $classId ? ' selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?>
    </select>
  <?php endif; ?>
</div>

<div class="week-grid mt-2">
  <?php for ($i = 0; $i < 7; $i++): $d = $mon + $i * 86400; $key = date('Y-m-d', $d); $today = $key === date('Y-m-d'); ?>
    <div class="wday<?= $today ? ' today' : '' ?><?= empty($byDay[$key]) ? ' empty' : '' ?>">
      <div class="wday-head"><b><?= LIVE_WEEKDAYS[$i + 1] ?></b><span><?= date('d/m', $d) ?></span><?= $today ? '<em>Hôm nay</em>' : '' ?></div>
      <?php foreach ($byDay[$key] ?? [] as $s): $host = live_is_host($u, $s); $state = live_state($s, $host); ?>
        <div class="sess st-<?= e($state) ?><?= empty($s['announced_at']) ? ' draft' : '' ?>" style="--c:<?= e($s['subject_color'] ?: '#1F2537') ?>">
          <a class="sess-link" href="<?= e(url('live', ['id' => $s['id']])) ?>" aria-label="<?= e($s['title']) ?>"></a>
          <span class="sess-time"><?= date('H:i', strtotime($s['starts_at'])) ?>–<?= date('H:i', strtotime($s['starts_at']) + (int)$s['duration_min'] * 60) ?></span>
          <b><?= e($s['title']) ?></b>
          <small><?= e($s['class_name']) ?><?= (int)$s['n_students'] === 1 ? ' · kèm 1-1' : ' · ' . (int)$s['n_students'] . ' HS' ?></small>
          <span class="sess-foot">
            <?php if ($state === 'cancelled'): ?><span class="badge b-ghost">Đã hủy</span>
            <?php elseif (empty($s['announced_at'])): ?><span class="badge b-amber" title="Học sinh chưa thấy và chưa được báo">Nháp</span>
            <?php elseif ($state === 'open'): ?><span class="badge b-red b-dot"><?= strtotime($s['starts_at']) <= time() ? 'Đang học' : 'Đã mở phòng' ?></span>
            <?php elseif ($state === 'done'): ?><span class="badge b-green">Đã học<?= isset($s['me']) && $s['me'] && $s['me']['status'] ? ' · ' . e(LIVE_STATUS[$s['me']['status']]) : '' ?></span>
            <?php elseif ($state === 'ended'): ?><span class="badge"><?= $host ? 'Chưa ghi nhật ký' : 'Đã kết thúc' ?></span>
            <?php else: ?><span class="badge b-blue">Sắp tới</span><?php endif; ?>
          </span>
          <?php if ($host): ?>
            <span class="sess-acts">
              <?php if (in_array($state, ['upcoming', 'open'], true)): ?><a class="btn btn-icon btn-sm btn-ghost" href="<?= e(url('live', ['id' => $s['id']])) ?>#sua" title="Sửa / dời giờ" aria-label="Sửa buổi <?= e($s['title']) ?>"><?= icon('edit') ?></a><?php endif; ?>
              <form method="post" action="<?= e($self) ?>" data-confirm="Xóa hẳn buổi “<?= e($s['title']) ?>” (<?= e(live_time_label($s)) ?>)?<?= $s['reported_at'] ? ' Nhật ký và điểm danh của buổi này cũng bị xóa.' : '' ?><?= $s['status'] === 'scheduled' && !empty($s['announced_at']) && strtotime($s['starts_at']) > time() ? ' Học sinh sẽ được báo.' : '' ?>" data-danger>
                <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>">
                <button class="btn btn-icon btn-sm btn-ghost" type="submit" title="Xóa buổi" aria-label="Xóa buổi <?= e($s['title']) ?>"><?= icon('trash') ?></button>
              </form>
              <?php if ($s['series']): ?>
                <form method="post" action="<?= e($self) ?>" data-confirm="Xóa buổi này và TẤT CẢ các buổi sau của lịch lặp “<?= e($s['title']) ?>”?<?= empty($s['announced_at']) ? '' : ' Học sinh sẽ được báo.' ?>" data-danger>
                  <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$s['id'] ?>"><input type="hidden" name="all" value="1">
                  <button class="btn btn-sm btn-ghost sess-all" type="submit" title="Xóa buổi này và các buổi sau">Xóa cả lịch</button>
                </form>
              <?php endif; ?>
            </span>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
      <?php if (empty($byDay[$key])): ?><span class="wday-none">Không có buổi</span><?php endif; ?>
    </div>
  <?php endfor; ?>
</div>
<?php if (!$list): ?>
  <p class="muted small mt-2"><?= $isStaff ? 'Tuần này chưa có buổi nào. Xếp lịch ở phía dưới.' : 'Tuần này chưa có buổi học trực tuyến nào.' ?></p>
<?php endif; ?>

<?php if ($isStaff): ?>
<section class="card mt-4" id="plan" data-anim>
  <div class="card-head"><div><h2 style="margin:0">Xếp lịch học</h2><small class="muted">Tạo nhiều buổi lặp lại theo tuần. Kèm 1-1: tạo một lớp chỉ có một học sinh rồi xếp lịch cho lớp đó.</small></div></div>
  <?php if (!$myClasses): ?>
    <div class="card-body"><?= empty_state('users', 'Bạn chưa có lớp nào', 'Tạo lớp và thêm học sinh trước, rồi quay lại xếp lịch.', '<a class="btn btn-primary" href="' . e(url($role === 'admin' ? 'a_classes' : 't_classes')) . '">Tới trang lớp học</a>') ?></div>
  <?php else: ?>
  <form method="post" action="<?= e(url('schedule')) ?>" class="card-body plan-form"><?= csrf_field() ?>
    <div class="grid g-2">
      <div class="field"><label for="pl-class">Lớp</label><select id="pl-class" name="class_id" required>
        <?php foreach ($myClasses as $c): ?><option value="<?= (int)$c['id'] ?>"<?= (int)$c['id'] === $classId ? ' selected' : '' ?>><?= e($c['name']) ?> · <?= (int)$c['n'] === 1 ? 'kèm 1-1' : (int)$c['n'] . ' học sinh' ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="pl-title">Tên buổi học</label><input id="pl-title" type="text" name="title" maxlength="160" placeholder="VD: Toán 6 – Chữa bài & luyện đề"></div>
    </div>
    <fieldset class="sv-q"><legend>Học vào các thứ</legend><div class="chips">
      <?php foreach (LIVE_WEEKDAYS as $k => $l): ?><label class="chip"><input type="checkbox" name="days[]" value="<?= $k ?>"><span><?= $l ?></span></label><?php endforeach; ?>
    </div><span class="hint small muted">Không chọn thứ nào = tạo một buổi lẻ đúng ngày bắt đầu.</span></fieldset>
    <div class="grid g-4">
      <div class="field"><label for="pl-time">Giờ bắt đầu</label><input id="pl-time" type="time" name="time" value="19:30" required></div>
      <div class="field"><label for="pl-dur">Thời lượng</label><select id="pl-dur" name="duration"><?php foreach ([45, 60, 75, 90, 120, 150] as $m): ?><option value="<?= $m ?>"<?= $m === 90 ? ' selected' : '' ?>><?= $m ?> phút</option><?php endforeach; ?></select></div>
      <div class="field"><label for="pl-from">Từ ngày</label><input id="pl-from" type="date" name="from" value="<?= date('Y-m-d') ?>" required></div>
      <div class="field"><label for="pl-weeks">Lặp trong</label><select id="pl-weeks" name="weeks"><?php foreach ([1, 2, 4, 8, 12, 16, 26] as $k): ?><option value="<?= $k ?>"<?= $k === 4 ? ' selected' : '' ?>><?= $k ?> tuần</option><?php endforeach; ?></select></div>
    </div>
    <div class="row plan-acts">
      <button class="btn btn-primary" type="submit" name="announce" value="0"><?= icon('calendar') ?>Lưu lịch (chưa báo học sinh)</button>
      <button class="btn btn-outline" type="submit" name="announce" value="1" data-confirm="Tạo lịch và báo ngay cho học sinh (thông báo + email)?"><?= icon('send') ?>Lưu &amp; báo học sinh ngay</button>
    </div>
    <span class="hint small muted">Nên lưu trước: lịch hiện trên tuần dạng nháp để thầy cô kiểm tra. Đúng rồi mới bấm <b>Báo cho học sinh</b>, xếp nhầm thì xóa mà học sinh không bị làm phiền.</span>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php app_end();
