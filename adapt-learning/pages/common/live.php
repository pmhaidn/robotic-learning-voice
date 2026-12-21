<?php
/**
 * Phòng học trực tuyến của một buổi: video nhúng trong web (Jitsi), điểm danh tự động,
 * phiếu chuẩn bị cho giáo viên, nhật ký buổi học & nhận xét từng em gửi phụ huynh.
 */
$u = require_login();
$id = input_int('id');
$s = $id ? live_session($id) : null;
if (!$s && $id && !is_post()) { flash('info', 'Buổi học này đã bị xóa khỏi lịch.'); redirect(url('schedule')); }
if (!$s || !live_can_view($u, $s)) { http_response_code(404); render_error(404, 'Không tìm thấy buổi học hoặc bạn không thuộc lớp này.'); return; }
$host = live_is_host($u, $s);
$isStudent = $u['role'] === 'student';
$self = url('live', ['id' => $id]);
// Cho khung phòng học (máy chủ video khác tên miền) dùng camera, micro, chia sẻ màn hình, toàn màn hình
if (!headers_sent()) header('Permissions-Policy: ' . live_permissions_policy());

if (is_post()) {
    verify_csrf();
    $act = input('action');
    if ($act === 'beat') {
        if (!$host && !$isStudent) json_out(['ok' => false], 403);
        if (live_state($s, $host) !== 'open' || $s['status'] === 'cancelled') json_out(['ok' => false, 'closed' => true]);
        live_beat($s, (int)$u['id'], $host);
        json_out(['ok' => true, 'online' => $host ? live_online($id) : []]);
    }
    try {
        if (!$host) throw new InvalidArgumentException('Chỉ giáo viên phụ trách làm được việc này.');
        $sids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$s['class_id']]), 'student_id'));
        $draft = empty($s['announced_at']);
        if ($act === 'announce') {
            q('UPDATE live_sessions SET announced_at = NOW() WHERE id = ? AND announced_at IS NULL', [$id]);
            notify($sids, 'Lịch học trực tuyến mới: ' . $s['title'], live_time_label($s) . ' · ' . $s['class_name'], $self, 'info');
            live_mail_class((int)$s['class_id'], 'Lịch học trực tuyến mới: ' . $s['title'], 'Lịch học trực tuyến mới', '<p>Lớp <b>' . e($s['class_name']) . '</b> có buổi học trực tuyến <b>' . e($s['title']) . '</b> lúc <b>' . e(live_time_label($s)) . '</b>.</p><p>Phòng mở trước giờ học ' . LIVE_OPEN_BEFORE . ' phút.</p>', $self, true, true);
            flash('success', 'Đã báo buổi học cho học sinh.');
            redirect($self);
        }
        if ($act === 'call') {
            if ($draft) q('UPDATE live_sessions SET announced_at = NOW() WHERE id = ?', [$id]);
            if (live_state($s, true) !== 'open') throw new InvalidArgumentException('Phòng học chưa mở hoặc đã kết thúc.');
            $last = (int)($_SESSION['live_call'][$id] ?? 0);
            if (time() - $last < 120) throw new InvalidArgumentException('Vừa gọi rồi, đợi 2 phút rồi gọi lại nhé.');
            $_SESSION['live_call'][$id] = time();
            $online = live_online($id);
            $todo = array_values(array_diff($sids, $online));
            notify($todo, 'Thầy cô đã mở phòng học: ' . $s['title'], 'Bấm để vào lớp ngay · ' . $s['class_name'], $self, 'info');
            if ($todo) live_mail_class((int)$s['class_id'], 'Vào lớp ngay: ' . $s['title'], 'Thầy cô đã mở phòng học', '<p>Buổi <b>' . e($s['title']) . '</b> (' . e($s['class_name']) . ') <b>đang diễn ra</b>. Em bấm nút bên dưới để vào lớp ngay nhé.</p>', $self, false, true, $todo);
            if (is_ajax()) json_out(['ok' => true, 'msg' => $todo ? 'Đã gọi ' . count($todo) . ' học sinh chưa vào phòng.' : 'Cả lớp đã ở trong phòng.']);
            flash('success', $todo ? 'Đã gọi ' . count($todo) . ' học sinh chưa vào phòng.' : 'Cả lớp đã ở trong phòng.');
            redirect($self);
        }
        if ($act === 'report') {
            $n = live_report_save($u, $s, $_POST);
            flash('success', 'Đã lưu nhật ký và điểm danh' . ($n ? ', đã gửi cho ' . $n . ' học sinh và phụ huynh.' : '.'));
            redirect($self);
        }
        if ($act === 'edit') {
            $date = input('date'); $time = input('time');
            $at = strtotime($date . ' ' . $time);
            if (!$at) throw new InvalidArgumentException('Ngày giờ không hợp lệ.');
            $moved = date('Y-m-d H:i:s', $at) !== $s['starts_at'];
            q('UPDATE live_sessions SET title = ?, starts_at = ?, duration_min = ?, reminded = IF(?, 0, reminded) WHERE id = ?',
                [mb_substr(input('title') ?: $s['title'], 0, 160), date('Y-m-d H:i:s', $at), max(15, min(240, input_int('duration', 90))), $moved ? 1 : 0, $id]);
            if ($moved && !$draft) {
                notify($sids, 'Đổi giờ học: ' . $s['title'], 'Chuyển sang ' . LIVE_WEEKDAYS[(int)date('N', $at)] . ' ' . date('d/m H:i', $at), $self, 'info');
                live_mail_class((int)$s['class_id'], 'Đổi giờ học: ' . $s['title'], 'Buổi học trực tuyến được đổi giờ', '<p>Buổi <b>' . e($s['title']) . '</b> (' . e($s['class_name']) . ') đổi từ <s>' . e(live_time_label($s)) . '</s> sang <b>' . LIVE_WEEKDAYS[(int)date('N', $at)] . ', ' . date('d/m/Y H:i', $at) . '</b>.</p>', $self, true, true);
            }
            flash('success', $moved && !$draft ? 'Đã đổi lịch và báo cho học sinh.' : 'Đã lưu.');
            redirect($self);
        }
        if ($act === 'cancel') {
            $all = input('all') === '1' && $s['series'];
            $n = $all ? q("UPDATE live_sessions SET status = 'cancelled' WHERE status = 'scheduled' AND series = ? AND starts_at >= ?", [$s['series'], $s['starts_at']])->rowCount()
                      : q("UPDATE live_sessions SET status = 'cancelled' WHERE status = 'scheduled' AND id = ?", [$id])->rowCount();
            if (!$draft) notify($sids, ($all ? 'Hủy các buổi học: ' : 'Hủy buổi học: ') . $s['title'], $all ? 'Từ ' . date('d/m', strtotime($s['starts_at'])) . ' · ' . $n . ' buổi' : live_time_label($s) . (input('reason') ? ' · ' . input('reason') : ''), url('schedule'), 'info');
            if ($n && !$draft) live_mail_class((int)$s['class_id'], ($all ? 'Hủy các buổi học: ' : 'Hủy buổi học: ') . $s['title'], 'Buổi học trực tuyến bị hủy',
                '<p>' . ($all ? 'Các buổi học <b>' . e($s['title']) . '</b> từ ' . date('d/m/Y', strtotime($s['starts_at'])) . ' (' . $n . ' buổi)' : 'Buổi học <b>' . e($s['title']) . '</b> lúc ' . e(live_time_label($s))) . ' của lớp ' . e($s['class_name']) . ' <b>đã bị hủy</b>.</p>'
                . (input('reason') ? '<p>Lý do: ' . e(input('reason')) . '</p>' : '') . '<p>Thầy cô sẽ báo lịch học bù (nếu có).</p>', url('schedule'), true, true);
            flash('success', 'Đã hủy ' . $n . ' buổi' . ($draft ? '.' : ' và báo cho học sinh.'));
            redirect($self);
        }
        if ($act === 'restore') {
            q("UPDATE live_sessions SET status = 'scheduled' WHERE id = ? AND status = 'cancelled'", [$id]);
            if (!$draft) notify($sids, 'Buổi học được mở lại: ' . $s['title'], live_time_label($s), $self, 'info');
            if (!$draft) live_mail_class((int)$s['class_id'], 'Buổi học được mở lại: ' . $s['title'], 'Buổi học trực tuyến được mở lại', '<p>Buổi <b>' . e($s['title']) . '</b> lúc <b>' . e(live_time_label($s)) . '</b> vẫn diễn ra như lịch cũ.</p>', $self, true, true);
            redirect($self);
        }
        throw new InvalidArgumentException('Thao tác không hợp lệ.');
    } catch (InvalidArgumentException $ex) {
        if (is_ajax()) json_out(['ok' => false, 'error' => $ex->getMessage()], 400);
        flash('error', $ex->getMessage());
        redirect($self);
    }
}

$state = live_state($s, $host);
$prov = live_provider();
$canEnter = ($host || $isStudent) && $state === 'open' && $prov !== '';
$embed = [];
$embedErr = '';
if ($canEnter) {
    try { $embed = live_embed($u, $s, $host); } catch (RuntimeException $ex) { $embedErr = $ex->getMessage(); }
}
$brief = $host ? live_brief($s) : [];
$online = $host ? live_online($id) : [];
$tab = $host && (input('tab') === 'report' || in_array($state, ['ended', 'done'], true)) ? 'report' : 'room';
$myAtt = $isStudent ? row('SELECT * FROM live_attendance WHERE session_id = ? AND user_id = ?', [$id, $u['id']]) : null;
$children = $u['role'] === 'parent' ? rows('SELECT u.id, u.name FROM parent_links pl JOIN users u ON u.id = pl.student_id JOIN class_students cs ON cs.student_id = u.id AND cs.class_id = ? WHERE pl.parent_id = ?', [$s['class_id'], $u['id']]) : [];
$prevHw = row("SELECT title, homework, starts_at FROM live_sessions WHERE class_id = ? AND starts_at < ? AND homework IS NOT NULL AND status = 'done' ORDER BY starts_at DESC LIMIT 1", [$s['class_id'], $s['starts_at']]);
$courses = rows("SELECT co.id, co.title FROM class_courses cc JOIN courses co ON co.id = cc.course_id AND co.status = 'published' WHERE cc.class_id = ? ORDER BY co.title LIMIT 4", [$s['class_id']]);
$startTs = strtotime($s['starts_at']);
$opensAt = $startTs - ($host ? LIVE_TEACHER_BEFORE : LIVE_OPEN_BEFORE) * 60;
$stateBadge = ['upcoming' => '<span class="badge b-blue">Sắp tới</span>', 'open' => '<span class="badge b-red b-dot">' . ($startTs <= time() ? 'Đang học' : 'Đã mở phòng') . '</span>',
    'ended' => '<span class="badge">Đã kết thúc</span>', 'done' => '<span class="badge b-green">Đã học</span>', 'cancelled' => '<span class="badge b-ghost">Đã hủy</span>'][$state];

app_start($s['title'], 'schedule');
page_head($s['title'], $stateBadge . ' ' . e(live_time_label($s)) . ' · ' . e($s['class_name']) . ' · ' . e($s['teacher_name'] ?? '') . ((int)$s['n_students'] === 1 ? ' · kèm 1-1' : ' · ' . (int)$s['n_students'] . ' học sinh'),
    $host && $state !== 'cancelled' ? '<a class="btn btn-outline" href="' . e(url_q($self) . 'tab=report') . '">' . icon('clipboard') . 'Điểm danh & nhật ký</a>' : '',
    crumbs([($u['role'] === 'teacher' ? 'Lịch dạy' : 'Lịch học') => url('schedule'), $s['title'] => null]));
?>
<?php if ($host && empty($s['announced_at']) && $state !== 'cancelled'): ?>
  <div class="alert alert-info live-draft" data-anim><?= icon('clock') ?><span class="grow"><b>Buổi này đang là lịch nháp:</b> học sinh chưa thấy và chưa được báo. Kiểm tra lại giờ học rồi bấm báo.</span>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="announce"><button class="btn btn-sm btn-primary" type="submit"><?= icon('send') ?>Báo cho học sinh</button></form></div>
<?php endif; ?>
<?php if ($state === 'cancelled'): ?>
  <div class="card"><?= empty_state('x', 'Buổi học này đã bị hủy', 'Thầy cô sẽ báo lịch học bù (nếu có) qua thông báo.', $host ? '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="restore"><button class="btn btn-outline" type="submit">' . icon('rotate') . 'Mở lại buổi học</button></form>' : '<a class="btn btn-outline" href="' . e(url('schedule')) . '">Về lịch học</a>') ?></div>
<?php app_end(); return; endif; ?>

<div class="live-layout">
  <div class="live-main">
    <?php if ($tab === 'report'): ?>
      <?php $att = []; foreach (rows('SELECT * FROM live_attendance WHERE session_id = ?', [$id]) as $a) $att[(int)$a['user_id']] = $a; ?>
      <form method="post" class="card live-report" data-anim><?= csrf_field() ?><input type="hidden" name="action" value="report">
        <div class="card-head"><div><h2 style="margin:0">Điểm danh &amp; nhật ký buổi học</h2>
          <small class="muted"><?= $s['reported_at'] ? 'Đã gửi lúc ' . e(vn_date($s['reported_at'], true)) . ' · sửa rồi lưu lại' : 'Điểm danh đã điền sẵn theo thời gian các em có mặt trong phòng · kiểm tra rồi gửi' . ($state === 'open' ? ' · lưu xong thì buổi học kết thúc, phòng đóng lại' : '') ?></small></div>
          <?php if ($state === 'open'): ?><a class="btn btn-sm btn-ghost" href="<?= e($self) ?>"><?= icon('arrow-left') ?>Về phòng học</a><?php endif; ?></div>
        <div class="card-body stack-form">
          <div class="field"><label for="lr-content">Nội dung đã dạy</label><textarea id="lr-content" name="content" rows="3" placeholder="VD: Ôn phân số, chữa 5 bài tập trang 20, luyện 10 câu trắc nghiệm"><?= e($s['content'] ?? '') ?></textarea></div>
          <div class="field"><label for="lr-hw">Bài về nhà</label><textarea id="lr-hw" name="homework" rows="2" placeholder="VD: Làm bài 1–4 trang 22, ôn công thức"><?= e($s['homework'] ?? '') ?></textarea></div>
          <div class="field"><label for="lr-note">Nhận xét chung cả lớp (không bắt buộc)</label><textarea id="lr-note" name="note" rows="2"><?= e($s['note'] ?? '') ?></textarea></div>
        </div>
        <div class="table-wrap"><table class="table att-table">
          <thead><tr><th>Học sinh</th><th>Có mặt</th><th>Điểm danh</th><th style="width:42%">Nhận xét riêng (gửi phụ huynh)</th></tr></thead>
          <tbody>
          <?php foreach ($brief as $b): $st = $b['student']; $a = $b['att']; $cur = $a['status'] ?? live_auto_status($s, $a); ?>
            <tr>
              <td><span class="person"><?= avatar($st, 'sm') ?><b><a href="<?= e(url('learner', ['id' => $st['id']])) ?>"><?= e($st['name']) ?></a></b></span></td>
              <td class="small nowrap"><?= $a && $a['first_join'] ? 'Vào ' . date('H:i', strtotime($a['first_join'])) . ' · ' . (int)round($a['seconds'] / 60) . ' phút' : '<span class="muted">Không vào phòng</span>' ?></td>
              <td><select class="input input-sm" name="st[<?= (int)$st['id'] ?>]" aria-label="Điểm danh <?= e($st['name']) ?>"><?php foreach (LIVE_STATUS as $k => $l): ?><option value="<?= $k ?>"<?= $cur === $k ? ' selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></td>
              <td><textarea class="input" name="cm[<?= (int)$st['id'] ?>]" rows="2" maxlength="600" placeholder="VD: Hiểu bài nhanh, cần luyện thêm phần rút gọn phân số"><?= e($a['comment'] ?? '') ?></textarea></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
        <div class="card-foot row">
          <?php if ($s['reported_at']): ?><label class="check small"><input type="checkbox" name="resend" value="1"> Gửi lại cho học sinh và phụ huynh</label><?php endif; ?>
          <button class="btn btn-primary" type="submit"><?= icon('send') ?><?= $s['reported_at'] ? 'Lưu nhật ký' : 'Lưu & gửi phụ huynh' ?></button>
        </div>
      </form>

    <?php elseif (in_array($state, ['ended', 'done'], true)): ?>
      <section class="card card-pad live-log" data-anim>
        <h2 class="card-title">Nhật ký buổi học</h2>
        <?php if (!$s['reported_at']): ?><p class="muted">Thầy cô chưa ghi nhật ký cho buổi này.</p>
        <?php else: ?>
          <?php foreach ([['Nội dung đã học', $s['content'], 'book-open'], ['Bài về nhà', $s['homework'], 'pen'], ['Nhận xét chung', $s['note'], 'message']] as [$lbl, $txt, $ic]): if (!$txt) continue; ?>
            <div class="log-block"><b><?= icon($ic) ?><?= e($lbl) ?></b><p><?= nl2br(e($txt)) ?></p></div>
          <?php endforeach; ?>
        <?php endif; ?>
        <?php foreach ($isStudent ? [['id' => $u['id'], 'name' => 'Em']] : $children as $ch): $a = row('SELECT * FROM live_attendance WHERE session_id = ? AND user_id = ?', [$id, $ch['id']]); ?>
          <div class="log-me">
            <b><?= e($ch['name']) ?>:</b>
            <?= $a && $a['status'] ? '<span class="badge ' . (in_array($a['status'], ['present', 'late'], true) ? 'b-green' : 'b-amber') . '">' . e(LIVE_STATUS[$a['status']]) . '</span>' : '<span class="badge">Chưa điểm danh</span>' ?>
            <?= $a && $a['seconds'] >= 60 ? '<span class="small muted">có mặt ~' . (int)round($a['seconds'] / 60) . ' phút</span>' : '' ?>
            <?php if ($a && $a['comment']): ?><p class="adapt-msg"><?= icon('message') ?> <?= nl2br(e($a['comment'])) ?></p><?php endif; ?>
          </div>
        <?php endforeach; ?>
      </section>
      <?php if ($isStudent): ?><div class="mt-3"><?= checkin_card('live', $id, 'Em thấy buổi học này thế nào?') ?></div><?php endif; ?>

    <?php elseif ($state === 'upcoming'): ?>
      <section class="card live-wait" data-anim>
        <span class="live-wait-ic"><?= icon('clock') ?></span>
        <h2>Phòng học mở lúc <?= date('H:i', $opensAt) ?><?= date('Y-m-d', $opensAt) !== date('Y-m-d') ? ' ngày ' . date('d/m', $opensAt) : '' ?></h2>
        <p class="muted">Buổi học bắt đầu <?= e(live_time_label($s)) ?>. Còn <b data-countdown="<?= $opensAt ?>"></b> nữa là vào được.</p>
        <p class="small muted">Chuẩn bị: tai nghe có micro, sách vở, nơi yên tĩnh. Dùng Chrome hoặc Safari bản mới, cho phép web dùng camera và micro khi được hỏi.</p>
      </section>

    <?php elseif (!$host && !$isStudent): ?>
      <section class="card live-wait" data-anim><span class="live-wait-ic"><?= icon('monitor') ?></span><h2>Buổi học đang diễn ra</h2><p class="muted">Phụ huynh xem nhật ký và điểm danh sau khi buổi học kết thúc.</p></section>

    <?php elseif (!$prov || $embedErr): ?>
      <div class="card"><?= empty_state('monitor', 'Chưa vào được phòng học video', $embedErr ?: ($u['role'] === 'admin' ? 'Hãy cấu hình dịch vụ video ở Quản trị → Cài đặt → Phòng học trực tuyến.' : 'Trung tâm chưa cấu hình phòng học video. Hãy báo quản trị viên.'), $u['role'] === 'admin' ? '<a class="btn btn-primary" href="' . e(url('a_settings')) . '#live">Cấu hình ngay</a>' : '') ?></div>

    <?php else: ?>
      <section class="live-stage" data-live data-beat-url="<?= e($self) ?>" data-cfg="<?= e(json_encode($embed + ['name' => $u['name'], 'host' => $host, 'subject' => $s['title'] . ' · ' . $s['class_name']], JSON_UNESCAPED_UNICODE)) ?>">
        <div class="live-pre" data-live-pre>
          <span class="live-pre-ic"><?= icon('monitor') ?></span>
          <h2><?= $host ? 'Mở phòng học' : 'Vào lớp học' ?></h2>
          <p class="muted"><?= $host ? 'Học sinh vào được từ ' . date('H:i', $startTs - LIVE_OPEN_BEFORE * 60) . '. Bạn là người điều khiển phòng (tắt micro, mời ra khỏi phòng…).' : 'Bấm vào lớp, cho phép camera và micro. Hệ thống tự điểm danh khi em ở trong phòng.' ?></p>
          <button class="btn btn-red btn-lg" type="button" data-live-join><?= icon('play-solid') ?><?= $host ? 'Mở phòng học' : 'Vào lớp ngay' ?></button>
          <p class="small muted" data-live-msg></p>
        </div>
        <div class="live-frame" data-live-frame hidden></div>
        <button class="live-fs" type="button" data-live-fs hidden aria-label="Toàn màn hình" title="Toàn màn hình"><?= icon('square') ?><span>Toàn màn hình</span></button>
      </section>
      <p class="small muted mt-2"><?= icon('info') ?> Mất kết nối? Bấm <b>Vào lại</b> hoặc tải lại trang — thời gian có mặt vẫn được cộng dồn.</p>
    <?php endif; ?>
  </div>

  <aside class="live-side stack">
    <?php if ($host): ?>
      <section class="card" data-anim>
        <div class="card-head"><div><h2 style="margin:0"><?= icon('clipboard') ?> Phiếu chuẩn bị</h2><small class="muted">Từ hồ sơ người học của từng em</small></div><span class="small muted nowrap"><b data-online-count><?= count(array_intersect($online, array_map(fn($b) => (int)$b['student']['id'], $brief))) ?></b>/<?= count($brief) ?> trong phòng</span></div>
        <?php if (!$brief): ?><p class="card-body muted small">Lớp chưa có học sinh.</p><?php endif; ?>
        <div class="list brief-list">
          <?php foreach ($brief as $b): $st = $b['student']; $on = in_array((int)$st['id'], $online, true); ?>
            <a class="list-item" href="<?= e(url('learner', ['id' => $st['id']])) ?>" target="_blank" rel="noopener">
              <span class="av-wrap"><?= avatar($st, 'sm') ?><i class="on-dot<?= $on ? ' on' : '' ?>" data-online-uid="<?= (int)$st['id'] ?>" title="<?= $on ? 'Đang trong phòng' : 'Chưa vào' ?>"></i></span>
              <span class="meta grow"><b class="ellipsis"><?= e($st['name']) ?><?= $b['affect'] ? ' <span title="' . e(AFFECT_STATES[$b['affect']][1]) . '">' . AFFECT_STATES[$b['affect']][0] . '</span>' : '' ?></b>
                <?php if ($b['tips']): ?><small class="warn-tags"><?php foreach ($b['tips'] as [$ic, $t]): ?><span><?= icon($ic) ?><?= e($t) ?></span><?php endforeach; ?></small>
                <?php else: ?><small class="muted">Không có điểm cần lưu ý</small><?php endif; ?></span>
            </a>
          <?php endforeach; ?>
        </div>
      </section>
      <?php if ($state === 'open'): ?>
        <section class="card card-pad live-call" data-anim>
          <b><?= icon('bell') ?> Gọi học sinh vào lớp</b>
          <p class="small muted">Gửi thông báo “Thầy cô đã mở phòng học” cho các em chưa vào phòng. Học sinh cũng thấy nút <b>Vào lớp</b> ở Tổng quan và Lịch học.</p>
          <form method="post" data-ajax-call data-no-loading><?= csrf_field() ?><input type="hidden" name="action" value="call"><button class="btn btn-sm btn-primary" type="submit"><?= icon('send') ?>Gọi cả lớp vào học</button></form>
          <div class="row mt-2" style="flex-wrap:nowrap"><input class="input input-sm" type="text" value="<?= e(abs_url($self)) ?>" readonly onclick="this.select()" aria-label="Link phòng học"><button type="button" class="btn btn-sm btn-outline btn-icon" data-copy="<?= e(abs_url($self)) ?>" aria-label="Sao chép link phòng học"><?= icon('copy') ?></button></div>
          <p class="small muted" style="margin:6px 0 0">Link chỉ mở được với tài khoản học sinh thuộc lớp này.</p>
        </section>
      <?php endif; ?>
      <?php if (in_array($state, ['upcoming', 'open'], true)): ?>
        <details class="card live-edit" id="sua">
          <summary><?= icon('edit') ?><b>Sửa / dời / hủy buổi</b></summary>
          <form method="post" class="card-body stack-form"><?= csrf_field() ?><input type="hidden" name="action" value="edit">
            <div class="field"><label>Tên buổi</label><input type="text" name="title" value="<?= e($s['title']) ?>" maxlength="160"></div>
            <div class="grid g-2"><div class="field"><label>Ngày</label><input type="date" name="date" value="<?= date('Y-m-d', $startTs) ?>"></div><div class="field"><label>Giờ</label><input type="time" name="time" value="<?= date('H:i', $startTs) ?>"></div></div>
            <div class="field"><label>Thời lượng (phút)</label><input type="number" name="duration" min="15" max="240" value="<?= (int)$s['duration_min'] ?>"></div>
            <button class="btn btn-sm btn-primary" type="submit">Lưu thay đổi</button>
          </form>
          <form method="post" class="card-body" style="border-top:1px solid var(--line-2)" data-confirm="Hủy buổi học này và báo cho học sinh?" data-danger><?= csrf_field() ?><input type="hidden" name="action" value="cancel">
            <div class="field"><label>Lý do hủy (gửi học sinh)</label><input type="text" name="reason" maxlength="120" placeholder="VD: Giáo viên ốm, sẽ học bù"></div>
            <?php if ($s['series']): ?><label class="check small"><input type="checkbox" name="all" value="1"> Hủy luôn các buổi sau của lịch này</label><?php endif; ?>
            <button class="btn btn-sm btn-danger" type="submit"><?= icon('x') ?>Hủy buổi học</button>
          </form>
        </details>
      <?php endif; ?>
      <form method="post" action="<?= e(url('schedule')) ?>" class="live-del" data-confirm="Xóa hẳn buổi “<?= e($s['title']) ?>”?<?= $s['reported_at'] ? ' Nhật ký và điểm danh của buổi này cũng bị xóa.' : '' ?><?= $s['status'] === 'scheduled' && $startTs > time() ? ' Học sinh sẽ được báo.' : '' ?>" data-danger>
        <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$id ?>">
        <button class="btn btn-sm btn-ghost c-red" type="submit"><?= icon('trash') ?>Xóa buổi học này</button>
      </form>
    <?php else: ?>
      <section class="card card-pad" data-anim>
        <h2 class="card-title"><?= icon('info') ?> Buổi học</h2>
        <dl class="lm-facts">
          <div><dt>Thời gian</dt><dd><?= e(live_time_label($s)) ?></dd></div>
          <div><dt>Lớp</dt><dd><?= e($s['class_name']) ?></dd></div>
          <div><dt>Giáo viên</dt><dd><?= e($s['teacher_name'] ?? '—') ?></dd></div>
          <?php if ($myAtt && $myAtt['seconds']): ?><div><dt>Em đã có mặt</dt><dd><?= $myAtt['seconds'] < 60 ? 'dưới 1 phút' : '~' . (int)round($myAtt['seconds'] / 60) . ' phút' ?></dd></div><?php endif; ?>
        </dl>
      </section>
    <?php endif; ?>
    <?php if ($prevHw): ?>
      <section class="card card-pad" data-anim><h2 class="card-title"><?= icon('pen') ?> Bài về nhà buổi trước</h2><p class="small muted" style="margin:0 0 6px"><?= e($prevHw['title']) ?> · <?= date('d/m', strtotime($prevHw['starts_at'])) ?></p><p style="margin:0"><?= nl2br(e($prevHw['homework'])) ?></p></section>
    <?php endif; ?>
    <?php if ($courses): ?>
      <section class="card" data-anim><div class="card-head"><h2 style="margin:0"><?= icon('book-open') ?> Tài liệu của lớp</h2></div>
        <div class="list"><?php foreach ($courses as $co): ?><a class="list-item" href="<?= e(url($isStudent ? 'course' : 't_course', ['id' => $co['id']])) ?>" target="_blank" rel="noopener"><span class="meta grow"><b class="ellipsis"><?= e($co['title']) ?></b></span><?= icon('chevron-right') ?></a><?php endforeach; ?></div></section>
    <?php endif; ?>
  </aside>
</div>
<?php app_end();
