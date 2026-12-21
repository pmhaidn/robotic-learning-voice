<?php
/** Giáo viên: bảng xét chứng nhận của một khóa học — điểm từng phần, tổng kết, xếp loại, cấp / thu hồi giấy */
$u = require_role('teacher', 'admin');
$id = input_int('course');
$co = row('SELECT co.*, s.name subject_name FROM courses co LEFT JOIN subjects s ON s.id = co.subject_id WHERE co.id = ?', [$id]);
if (!$co || !can_manage_course($u, $co)) { http_response_code(404); render_error(404, 'Khóa học không tồn tại hoặc bạn không phụ trách.'); return; }
$self = url('t_certs', ['course' => $id]);

if (is_post()) {
    verify_csrf();
    $action = input('action');
    if ($action === 'issue') {
        $sid = input_int('student_id');
        $students = cert_course_students($id);
        if (isset($students[$sid])) {
            $c = cert_issue($sid, $co, (int)$u['id'], null, $students[$sid]['class_id'] ? (int)$students[$sid]['class_id'] : null);
            flash($c ? 'success' : 'error', $c ? 'Đã cấp giấy chứng nhận cho ' . $students[$sid]['name'] . ' (mã ' . $c['code'] . ').' : $students[$sid]['name'] . ' chưa đủ điều kiện nhận giấy.');
        }
    } elseif ($action === 'issue_all') {
        $n = 0;
        foreach (cert_course_students($id) as $s) if (!val('SELECT 1 FROM certificates WHERE user_id = ? AND course_id = ? AND revoked_at IS NULL', [$s['id'], $id])) {
            if (cert_issue((int)$s['id'], $co, (int)$u['id'], null, $s['class_id'] ? (int)$s['class_id'] : null)) $n++;
        }
        flash('success', $n ? "Đã cấp $n giấy chứng nhận cho các em đủ điều kiện." : 'Không có em nào mới đủ điều kiện.');
    } elseif ($action === 'revoke') {
        $c = row('SELECT * FROM certificates WHERE id = ? AND course_id = ? AND revoked_at IS NULL', [input_int('cert_id'), $id]);
        if ($c) {
            q('UPDATE certificates SET revoked_at = NOW() WHERE id = ?', [$c['id']]);
            notify([(int)$c['user_id']], 'Giấy chứng nhận ' . $c['code'] . ' đã bị thu hồi', 'Liên hệ giáo viên phụ trách khóa "' . $c['course_title'] . '" để biết thêm.', url('certs'), 'class');
            flash('info', 'Đã thu hồi giấy ' . $c['code'] . '. Trang xác thực sẽ báo giấy không còn giá trị.');
        }
    }
    redirect($self);
}

$students = cert_course_students($id);
$certs = [];
foreach (rows('SELECT * FROM certificates WHERE course_id = ? AND revoked_at IS NULL', [$id]) as $c) $certs[(int)$c['user_id']] = $c;
$list = [];
$dist = ['Xuất sắc đặc biệt' => 0, 'Xuất sắc' => 0, 'Giỏi' => 0, 'Khá' => 0, 'Trung bình' => 0, 'Ghi nhận nỗ lực' => 0, 'Hoàn thành' => 0, 'Chưa đạt' => 0];
foreach ($students as $sid => $s) {
    $ev = cert_eval((int)$sid, $co);
    $list[] = ['s' => $s, 'ev' => $ev, 'cert' => $certs[(int)$sid] ?? null];
    $dist[$certs[(int)$sid]['rank_label'] ?? $ev['rank']]++;
}
$win = course_window($co);
$nOk = count(array_filter($list, fn($r) => $r['ev']['eligible']));
$avg = array_filter(array_map(fn($r) => $r['ev']['score'], $list), fn($x) => $x !== null);
$avg = $avg ? array_sum($avg) / count($avg) : null;
$rankCls = ['Xuất sắc đặc biệt' => 'b-red', 'Ghi nhận nỗ lực' => 'b-green', 'Xuất sắc' => 'b-violet', 'Giỏi' => 'b-green', 'Khá' => 'b-blue', 'Trung bình' => 'b-amber', 'Hoàn thành' => 'b-green', 'Chưa đạt' => 'b-red'];

app_start('Xét chứng nhận · ' . $co['title'], 't_courses');
page_head('Bảng xét chứng nhận',
    e($co['title']) . ' · ' . e(course_dates_text($co)) . ' &nbsp;' . course_window_badge($co),
    ($win !== 'ended'
        ? '<form method="post" action="' . e(url('t_course', ['id' => $id])) . '" data-confirm="Kết thúc khóa học ngay bây giờ? Học sinh sẽ không học tiếp được; hệ thống chốt điểm và cấp giấy cho các em đủ điều kiện." data-danger>' . csrf_field() . '<input type="hidden" name="action" value="finish_now"><button class="btn btn-red">' . icon('medal') . 'Kết thúc khóa &amp; cấp giấy</button></form>'
        : '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="issue_all"><button class="btn btn-primary">' . icon('medal') . 'Cấp cho các em đủ điều kiện</button></form>')
    . '<a class="btn btn-outline" href="' . e(url('t_course', ['id' => $id])) . '">' . icon('calendar') . 'Đổi thời gian / tiêu chí</a>',
    crumbs(['Khóa học' => url('t_courses'), $co['title'] => url('t_course', ['id' => $id]), 'Xét chứng nhận' => null]));
?>
<div class="grid g-4">
  <div class="card stat" data-anim><span class="stat-ic"><?= icon('users') ?></span><div><div class="stat-label">Học sinh</div><div class="stat-value" data-count="<?= count($list) ?>">0</div></div></div>
  <div class="card stat" data-anim><span class="stat-ic green"><?= icon('check-circle') ?></span><div><div class="stat-label">Đủ điều kiện</div><div class="stat-value" data-count="<?= $nOk ?>">0</div></div></div>
  <div class="card stat" data-anim><span class="stat-ic amber"><?= icon('medal') ?></span><div><div class="stat-label">Đã cấp giấy</div><div class="stat-value" data-count="<?= count($certs) ?>">0</div></div></div>
  <div class="card stat" data-anim><span class="stat-ic red"><?= icon('target') ?></span><div><div class="stat-label">Điểm TB tổng kết</div><div class="stat-value"><?= e(vn_num($avg)) ?></div></div></div>
</div>

<div class="card card-pad mt-3 cert-rules" data-anim>
  <div class="row" style="gap:8px;flex-wrap:wrap">
    <b><?= icon('info') ?> Tiêu chí:</b>
    <span class="badge">Tiến độ ≥ <?= (int)$co['cert_min_progress'] ?>%</span>
    <span class="badge">Điểm tổng kết ≥ <?= e(vn_num((float)$co['cert_min_score'])) ?></span>
    <span class="muted small">· Tổng kết = KT trong khóa 30% · đề thi 40% · bài tập 30% · bài được giao mà không làm tính 0</span>
  </div>
  <div class="cert-dist mt-2">
    <?php foreach ($dist as $k => $n): if (!$n && in_array($k, ['Hoàn thành', 'Xuất sắc đặc biệt', 'Ghi nhận nỗ lực'], true)) continue; ?>
      <div class="cd"><span class="badge <?= $rankCls[$k] ?>"><?= e($k) ?></span><b><?= $n ?></b><i style="--w:<?= count($list) ? round($n * 100 / count($list)) : 0 ?>%"></i></div>
    <?php endforeach; ?>
  </div>
  <?php if ($win !== 'ended'): ?><p class="small muted mt-2"><?= icon('clock', 'ic-xs') ?> Khóa học <?= $win === 'upcoming' ? 'chưa mở' : 'đang diễn ra' ?>. Hết hạn (<?= e(vn_date($co['ends_at'], true)) ?>) hệ thống <b>tự chốt điểm và cấp giấy</b>; thầy cô cũng có thể cấp sớm cho em đã hoàn thành.</p><?php endif; ?>
</div>

<div class="card mt-3" data-anim>
  <div class="card-head"><h2 class="card-title" style="margin:0">Học sinh (<?= count($list) ?>)</h2>
    <div class="search-box" style="max-width:260px"><?= icon('search') ?><input type="search" placeholder="Tìm tên…" data-filter="cert-table" aria-label="Tìm học sinh"></div></div>
  <?php if (!$list): ?><?= empty_state('users', 'Khóa học chưa có học sinh', 'Giao khóa học cho lớp ở trang soạn khóa học.') ?>
  <?php else: ?>
  <div class="table-wrap"><table class="table cert-table" id="cert-table">
    <thead><tr><th>Học sinh</th><th style="width:16%">Tiến độ</th><th class="text-center">KT trong khóa</th><th class="text-center">Đề thi</th><th class="text-center">Bài tập</th><th class="text-center">Tổng kết<?= $win !== 'ended' ? '<small class="muted d-block">tạm tính</small>' : '' ?></th><th>Xếp loại</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($list as $r): $s = $r['s']; $ev = $r['ev']; $c = $r['cert']; $rk = $c['rank_label'] ?? $ev['rank']; ?>
      <tr data-search="<?= e($s['name']) ?>">
        <td><b><a href="<?= e(url('learner', ['id' => $s['id']])) ?>"><?= e($s['name']) ?></a></b><?php if (!$ev['eligible'] && !$c): ?><small class="cert-why"><?= e(implode(' · ', $ev['why'])) ?></small><?php endif; ?></td>
        <td><div class="row" style="flex-wrap:nowrap;gap:6px"><div class="grow"><?= progress_bar($ev['progress'], $ev['progress'] >= (int)$co['cert_min_progress'] ? 'done' : '') ?></div><b class="small nowrap"><?= $ev['progress'] ?>%</b></div></td>
        <td class="text-center"><?= $ev['quiz'] === null ? '<span class="muted">—</span>' : e(vn_num($ev['quiz'])) ?></td>
        <td class="text-center"><?= $ev['exam'] === null ? '<span class="muted">—</span>' : e(vn_num($ev['exam'])) ?></td>
        <td class="text-center"><?= $ev['hw'] === null ? '<span class="muted">—</span>' : e(vn_num($ev['hw'])) ?><?= $ev['hw_pending'] ? '<small class="muted d-block">' . $ev['hw_pending'] . ' chờ chấm</small>' : '' ?></td>
        <td class="text-center"><b class="cert-score"><?= e(vn_score($c ? (float)$c['score'] : $ev['score'])) ?></b></td>
        <td><span class="badge <?= $rankCls[$rk] ?? '' ?>"><?= e($rk) ?></span></td>
        <td class="text-right nowrap">
          <?php if ($c): ?>
            <a class="btn btn-sm btn-outline" href="<?= e(cert_url($c)) ?>" target="_blank"><?= icon('medal') ?>Xem giấy</a>
            <form method="post" style="display:inline" data-confirm="Thu hồi giấy <?= e($c['code']) ?> của <?= e($s['name']) ?>? Trang xác thực sẽ báo giấy không còn giá trị." data-danger><?= csrf_field() ?><input type="hidden" name="action" value="revoke"><input type="hidden" name="cert_id" value="<?= (int)$c['id'] ?>"><button class="btn btn-sm btn-icon btn-ghost" aria-label="Thu hồi giấy" title="Thu hồi giấy"><?= icon('x') ?></button></form>
          <?php elseif ($ev['eligible']): ?>
            <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="issue"><input type="hidden" name="student_id" value="<?= (int)$s['id'] ?>"><button class="btn btn-sm btn-primary"><?= icon('check') ?><?= $win === 'ended' ? 'Cấp giấy' : 'Cấp sớm' ?></button></form>
          <?php else: ?><span class="muted small">Chưa đạt</span><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<?php app_end();
