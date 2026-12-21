<?php
/** Giáo viên: một học phần chia 4 lớp cấp độ — sinh viên từng cấp, chuyển lớp, bài luyện tập tuần, em chưa xếp lớp */
$u = require_role('teacher', 'admin');
$isAdmin = $u['role'] === 'admin';
$sid = input_int('subject') ?: (int)val("SELECT subject_id FROM classes WHERE status = 'active' AND level_tag IS NOT NULL AND subject_id IS NOT NULL ORDER BY id LIMIT 1");
$all = rows("SELECT cl.* FROM classes cl WHERE cl.status = 'active' AND cl.subject_id = ? AND cl.level_tag IS NOT NULL" . ($isAdmin ? '' : ' AND cl.teacher_id = ' . (int)$u['id']) . " ORDER BY FIELD(cl.level_tag,'gioi','kha','tb','yeu'), cl.id", [$sid]);
$map = [];
foreach ($all as $c) $map[$c['level_tag']] ??= $c;
if (!$map) { http_response_code(404); render_error(404, 'Học phần này chưa có lớp cấp độ hoặc bạn không phụ trách.'); return; }
$any = reset($map);
$base = trim(preg_split('/\s+[–-]\s+/u', $any['name'])[0]);
$subject = row('SELECT * FROM subjects WHERE id = ?', [$sid]);
$self = url('t_levels', ['subject' => $sid]);
$ids = array_values(array_map(fn($c) => (int)$c['id'], $map));

if (is_post()) {
    verify_csrf();
    $action = input('action');
    if ($action === 'move') {
        $to = row('SELECT * FROM classes WHERE id = ?', [input_int('to_class')]);
        $st = input_int('student_id');
        if ($to && in_array((int)$to['id'], $ids, true)) {
            class_move($st, $to, (int)$u['id'], 'Thầy cô chuyển em sang lớp ' . $to['name'] . '.');
            flash('success', 'Đã chuyển sang ' . $to['name'] . '.');
        }
        redirect($self . '#lv-' . ($to['level_tag'] ?? ''));
    }
    if ($action === 'mix_assign') {
        $topics = array_values(array_filter(array_map('trim', (array)($_POST['topics'] ?? []))));
        $due = trim(input('due_at'));
        $dueAt = $due !== '' && strtotime($due) ? date('Y-m-d H:i:s', strtotime($due)) : date('Y-m-d 21:00:00', strtotime('+7 days'));
        $title = trim(input('title')) ?: 'Luyện tập: ' . implode(', ', array_slice($topics, 0, 2));
        $nBy = [];
        foreach (array_keys(LV_MIX_N) as $lv) $nBy[$lv] = max(4, min(40, input_int('n_' . $lv, LV_MIX_N[$lv])));
        if (!$topics) { flash('error', 'Chọn ít nhất một chủ đề trong ngân hàng câu hỏi.'); redirect($self . '#giao-theo-cap'); }
        $made = level_assign_mix($map, $topics, $title, $dueAt, (int)$u['id'], $nBy);
        flash($made ? 'success' : 'error', $made ? 'Đã giao "' . $title . '" cho ' . count($made) . ' lớp: mỗi lớp một đề riêng theo ma trận nhận thức, xếp từ dễ đến khó, tự chấm.' : 'Ngân hàng chưa có câu tự chấm thuộc các chủ đề đã chọn.');
        redirect($self . '#giao-theo-cap');
    }
    if ($action === 'mix_save' && $isAdmin) {
        $m = [];
        foreach (array_keys(LV_MIX_DEFAULT) as $lv) foreach (array_keys(COG_ORDER) as $c) $m[$lv][$c] = max(0, min(100, input_int("m_{$lv}_{$c}", LV_MIX_DEFAULT[$lv][$c])));
        $bad = array_filter($m, fn($r) => array_sum($r) !== 100);
        if ($bad) { flash('error', 'Tổng tỉ lệ mỗi lớp phải bằng 100%. Kiểm tra lại lớp ' . implode(', ', array_map('lv_label', array_keys($bad))) . '.'); redirect($self . '#ma-tran'); }
        set_setting('lv_mix', json_encode($m));
        flash('success', 'Đã lưu ma trận nhận thức cho 4 lớp cấp độ.');
        redirect($self . '#ma-tran');
    }
    if ($action === 'remind') {
        $sids = array_map('intval', (array)($_POST['sids'] ?? []));
        $n = 0;
        foreach ($sids as $x) {
            if (!reminder_once($x, 'pltest')) continue;
            notify([$x], 'Làm bài kiểm tra đầu vào ' . $base, 'Làm bài khoảng 30 phút để hệ thống xếp em vào lớp đúng năng lực.', url('placement'), 'info');
            mail_user($x, 'Em chưa làm bài kiểm tra đầu vào ' . $base, 'Làm bài kiểm tra đầu vào để được xếp lớp',
                '<p>Học phần <b>' . e($base) . '</b> chia thành 4 lớp theo năng lực: Giỏi, Khá, Trung bình, Yếu.</p><p>Em làm bài kiểm tra đầu vào khoảng 30 phút, hệ thống sẽ tự xếp em vào lớp phù hợp và giao bài luyện tập đúng sức.</p>', 'Làm bài ngay', url('placement'));
            $n++;
        }
        flash('success', $n ? "Đã nhắc $n em làm bài kiểm tra đầu vào." : 'Các em này đã được nhắc hôm nay rồi.');
        redirect($self . '#chua-xep');
    }
    redirect($self);
}

/* Sinh viên từng lớp cấp độ */
$cols = [];
$placedIds = [];
foreach (['gioi', 'kha', 'tb', 'yeu'] as $lv) {
    $c = $map[$lv] ?? null;
    if (!$c) { $cols[$lv] = null; continue; }
    $sts = rows("SELECT us.id, us.name, us.email, us.avatar_color, us.avatar_url, cs.joined_at, (SELECT MAX(day) FROM study_days sd WHERE sd.user_id = us.id) last_day,
                        (SELECT pa.percent FROM placement_attempts pa JOIN placement_tests pt ON pt.id = pa.test_id AND pt.subject_id = ? WHERE pa.user_id = us.id AND pa.submitted_at IS NOT NULL ORDER BY pa.id DESC LIMIT 1) test_pct
                   FROM class_students cs JOIN users us ON us.id = cs.student_id AND us.status = 'active' WHERE cs.class_id = ? ORDER BY us.name", [$sid, $c['id']]);
    foreach ($sts as &$s) { $s['prog'] = class_progress((int)$c['id'], (int)$s['id']); $placedIds[] = (int)$s['id']; }
    unset($s);
    $st = class_stats((int)$c['id']);
    $hw = row("SELECT a.id, a.title, a.due_at, (SELECT COUNT(*) FROM assignment_submissions x WHERE x.assignment_id = a.id) n FROM assignments a WHERE a.class_id = ? AND a.status = 'published' ORDER BY a.auto_gen DESC, a.id DESC LIMIT 1", [$c['id']]);
    $today = $sts ? count(array_filter($sts, fn($s) => $s['last_day'] === date('Y-m-d'))) : 0;
    $cols[$lv] = ['c' => $c, 'students' => $sts, 'avg' => $st['avg'], 'hw' => $hw, 'today' => $today];
}
$total = count($placedIds);

/* Em thuộc học phần (lớp thường cùng môn) nhưng chưa có lớp cấp độ */
$unplaced = rows("SELECT DISTINCT us.id, us.name, us.email, us.avatar_color, us.avatar_url,
                         (SELECT 1 FROM placement_attempts pa JOIN placement_tests pt ON pt.id = pa.test_id AND pt.subject_id = ? WHERE pa.user_id = us.id AND pa.submitted_at IS NULL LIMIT 1) doing
                    FROM class_students cs JOIN classes cl ON cl.id = cs.class_id AND cl.status = 'active' AND cl.subject_id = ? AND cl.level_tag IS NULL" . ($isAdmin ? '' : ' AND cl.teacher_id = ' . (int)$u['id']) . "
                    JOIN users us ON us.id = cs.student_id AND us.status = 'active' AND us.role = 'student'
                   WHERE NOT EXISTS (SELECT 1 FROM class_students c2 JOIN classes l2 ON l2.id = c2.class_id AND l2.subject_id = ? AND l2.level_tag IS NOT NULL WHERE c2.student_id = us.id)
                   ORDER BY us.name", [$sid, $sid, $sid]);
$moves = rows("SELECT m.*, us.name student_name, b.name by_name FROM class_moves m JOIN users us ON us.id = m.user_id LEFT JOIN users b ON b.id = m.by_user_id
                WHERE m.subject_id = ? ORDER BY m.id DESC LIMIT 15", [$sid]);
$wk = row("SELECT SUM(from_level IS NOT NULL AND FIELD(to_level,'yeu','tb','kha','gioi') > FIELD(from_level,'yeu','tb','kha','gioi')) up,
                  SUM(from_level IS NOT NULL AND FIELD(to_level,'yeu','tb','kha','gioi') < FIELD(from_level,'yeu','tb','kha','gioi')) down
             FROM class_moves WHERE subject_id = ? AND created_at >= NOW() - INTERVAL 7 DAY", [$sid]);
$baseClasses = rows("SELECT id, name, join_code FROM classes WHERE status = 'active' AND subject_id = ? AND level_tag IS NULL" . ($isAdmin ? '' : ' AND teacher_id = ' . (int)$u['id']), [$sid]);

app_start($base . ' · lớp cấp độ', $isAdmin ? 'a_classes' : 't_classes');
page_head($base, e(($subject['name'] ?? '') . ' · ' . $total . ' sinh viên đã xếp lớp' . ($unplaced ? ' · ' . count($unplaced) . ' em chưa xếp' : '')), '',
    crumbs(['Lớp học' => url($isAdmin ? 'a_classes' : 't_classes'), $base => null]));
?>
<section class="card card-pad lvh-head" data-anim>
  <div class="grow">
    <div class="small muted">Phân bố năng lực</div>
    <?php if ($total): ?><div class="lvdist lg mt-1"><?php foreach ($cols as $lv => $col): $n = $col ? count($col['students']) : 0; if (!$n) continue; ?><a class="lv-<?= $lv ?>" style="flex:<?= $n ?>" href="#lv-<?= $lv ?>"><?= e(lv_label($lv)) ?> · <?= $n ?></a><?php endforeach; ?></div>
    <?php else: ?><div class="small muted mt-1">Chưa có sinh viên nào được xếp lớp.</div><?php endif; ?>
  </div>
  <div class="row small" style="gap:6px;align-self:flex-end"><span class="badge b-green">↑ <?= (int)($wk['up'] ?? 0) ?> lên lớp</span><span class="badge b-red">↓ <?= (int)($wk['down'] ?? 0) ?> xuống lớp</span><span class="badge">7 ngày qua</span></div>
  <p class="small muted lvh-note"><?= icon('sparkle', 'ic-xs') ?> Cả 4 lớp học chung bài giảng; đề kiểm tra và bài luyện tập tự rút câu theo <b>ma trận nhận thức</b> của từng lớp (lớp Yếu nhiều câu Nhận biết, lớp Giỏi nhiều câu Vận dụng – Vận dụng cao), luôn xếp từ dễ đến khó. Em nào làm 3 bài liên tiếp từ 85% được tự lên lớp, 3 bài dưới 40% thì xuống lớp để củng cố. Hệ thống tự giao bài luyện tập hằng tuần, email nhắc học; câu hỏi giáo viên đăng lên được AI tự phân loại mức nhận thức.</p>
</section>

<div class="lvk mt-3">
  <?php foreach ($cols as $lv => $col): ?>
    <section class="lvk-col lvb-<?= $lv ?>" id="lv-<?= $lv ?>" data-anim>
      <?php if (!$col): ?>
        <div class="lvk-head"><?= level_badge($lv) ?></div><p class="small muted" style="padding:0 14px 14px">Chưa có lớp. Hệ thống tự tạo khi có bài test đầu vào đang mở.</p>
      <?php continue; endif; $c = $col['c']; ?>
      <div class="lvk-head">
        <div class="row-between"><?= level_badge($lv) ?><code class="badge" title="Mã lớp"><?= e($c['join_code']) ?></code></div>
        <a class="lvk-name" href="<?= e(url('t_class', ['id' => $c['id']])) ?>"><?= e($c['name']) ?></a>
        <div class="lvk-mode small"><?= icon('target', 'ic-xs') ?> Đề: <b><?= e(lv_mix_text($lv)) ?></b></div>
        <div class="lvk-nums"><span><b><?= count($col['students']) ?></b> SV</span><span><b><?= $col['avg'] ?>%</b> tiến độ</span><span><b><?= $col['today'] ?></b> học hôm nay</span></div>
        <?php if ($col['hw']): ?><a class="lvk-hw small" href="<?= e(url('t_assignment', ['id' => $col['hw']['id']])) ?>"><?= icon('pen', 'ic-xs') ?> <span class="grow"><?= e(mb_strimwidth($col['hw']['title'], 0, 64, '…')) ?></span><b><?= (int)$col['hw']['n'] ?>/<?= count($col['students']) ?></b></a><?php endif; ?>
        <div class="lvk-actions">
          <a class="btn btn-sm btn-primary" href="<?= e(url('board', ['class' => $c['id']])) ?>" title="Đăng bài, thông báo lên bảng tin riêng lớp này"><?= icon('message') ?>Đăng bài</a>
          <a class="btn btn-sm btn-outline" href="<?= e(url('t_assignments', ['class' => $c['id'], 'new' => 1])) ?>" title="Giao bài tập riêng cho lớp này"><?= icon('pen') ?>Giao bài tập</a>
        </div>
        <a class="small lvk-open" href="<?= e(url('t_class', ['id' => $c['id']])) ?>"><?= icon('users', 'ic-xs') ?> Mở lớp (danh sách, tiến độ) ›</a>
      </div>
      <div class="lvk-list">
        <?php if (!$col['students']): ?><div class="small muted" style="padding:14px">Chưa có sinh viên.</div><?php endif; ?>
        <?php foreach ($col['students'] as $s): $days = $s['last_day'] ? (int)((strtotime('today') - strtotime($s['last_day'])) / 86400) : null; ?>
          <div class="lvk-st">
            <?= avatar($s, 'sm') ?>
            <div class="grow" style="min-width:0">
              <a class="lvk-st-name" href="<?= e(url('learner', ['id' => $s['id']])) ?>" title="Hồ sơ người học"><?= e($s['name']) ?></a>
              <div class="lvk-st-meta"><?= $s['test_pct'] !== null ? 'Test ' . (int)$s['test_pct'] . '% · ' : '' ?>học <?= $s['prog']['pct'] ?>% · <span class="<?= $days === null || $days > 3 ? 't-red' : ($days <= 1 ? 't-green' : '') ?>"><?= $days === null ? 'chưa học' : ($days === 0 ? 'hôm nay' : $days . ' ngày trước') ?></span></div>
            </div>
            <form method="post" class="lvk-move"><?= csrf_field() ?><input type="hidden" name="action" value="move"><input type="hidden" name="student_id" value="<?= (int)$s['id'] ?>">
              <select name="to_class" onchange="this.form.requestSubmit()" aria-label="Chuyển <?= e($s['name']) ?> sang lớp khác" title="Chuyển lớp"><option value="">⇄</option><?php foreach ($map as $l2 => $c2): if ($l2 === $lv) continue; ?><option value="<?= (int)$c2['id'] ?>">→ <?= e(lv_label($l2)) ?></option><?php endforeach; ?></select></form>
          </div>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endforeach; ?>
</div>

<?php $btopics = bank_topics($sid, $any['grade_id'] ? (int)$any['grade_id'] : null); $mix = lv_mix(); $cogShort = ['nb' => 'Nhận biết', 'th' => 'Thông hiểu', 'vd' => 'Vận dụng', 'vdc' => 'Vận dụng cao']; ?>
<div class="grid g-main mt-3">
  <section class="card card-pad" id="giao-theo-cap" data-anim>
    <h2 class="card-title" style="margin:0"><?= icon('target') ?> Giao bài cho cả 4 lớp · mỗi lớp một đề vừa sức</h2>
    <p class="small muted" style="margin:4px 0 10px">Chọn chủ đề, hệ thống tự rút câu từ ngân hàng theo ma trận của từng lớp (bên phải), xếp từ dễ đến khó, tự chấm và báo cho học sinh.</p>
    <?php if (!$btopics): ?><div class="alert alert-info"><?= icon('info') ?><span>Ngân hàng câu hỏi môn này chưa có câu tự chấm. <a href="<?= e(url('t_questions')) ?>">Thêm câu hỏi</a> trước nhé.</span></div>
    <?php else: ?>
    <form method="post" class="form"><?= csrf_field() ?><input type="hidden" name="action" value="mix_assign">
      <div class="field"><label>Chủ đề</label>
        <div class="mix-topics"><?php foreach ($btopics as $t => $k): ?><label class="mix-topic"><input type="checkbox" name="topics[]" value="<?= e($t) ?>"><span><b><?= e($t) ?></b><small><?= $k['all'] ?> câu · NB <?= $k['nb'] ?> · TH <?= $k['th'] ?> · VD <?= $k['vd'] ?> · VDC <?= $k['vdc'] ?></small></span></label><?php endforeach; ?></div></div>
      <div class="form-row">
        <div class="field grow"><label for="mx-title">Tên bài</label><input id="mx-title" type="text" name="title" placeholder="VD: Luyện tập Căn bậc hai"></div>
        <div class="field"><label for="mx-due">Hạn nộp</label><input id="mx-due" type="datetime-local" name="due_at" value="<?= e(date('Y-m-d\T21:00', strtotime('+7 days'))) ?>"></div>
      </div>
      <div class="mix-n"><?php foreach (['yeu', 'tb', 'kha', 'gioi'] as $lv): if (!isset($map[$lv])) continue; ?><label class="lvb-<?= $lv ?>"><?= level_badge($lv) ?><input type="number" name="n_<?= $lv ?>" min="4" max="40" value="<?= LV_MIX_N[$lv] ?>" aria-label="Số câu lớp <?= e(lv_label($lv)) ?>"><small>câu</small></label><?php endforeach; ?></div>
      <button class="btn btn-primary"><?= icon('check') ?>Giao cho <?= count($map) ?> lớp</button>
    </form>
    <?php endif; ?>
  </section>
  <section class="card card-pad" id="ma-tran" data-anim>
    <h2 class="card-title" style="margin:0"><?= icon('layers') ?> Ma trận nhận thức theo lớp</h2>
    <p class="small muted" style="margin:4px 0 10px">NB: Nhận biết · TH: Thông hiểu · VD: Vận dụng · VDC: Vận dụng cao. Tỉ lệ câu mỗi mức trong đề kiểm tra và bài luyện tập của từng lớp. Đề luôn mở đầu bằng câu dễ rồi tăng dần.</p>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="mix_save">
    <div class="table-wrap"><table class="table mix-table">
      <thead><tr><th class="nowrap">Lớp <small class="muted">(%)</small></th><?php foreach ($cogShort as $c => $l): ?><th class="text-center nowrap" title="<?= e($l) ?>"><span class="cogdot cb-<?= $c ?>"></span><?= ['nb' => 'NB', 'th' => 'TH', 'vd' => 'VD', 'vdc' => 'VDC'][$c] ?></th><?php endforeach; ?></tr></thead>
      <tbody><?php foreach (['yeu', 'tb', 'kha', 'gioi'] as $lv): ?><tr><td><?= level_badge($lv) ?></td>
        <?php foreach (array_keys($cogShort) as $c): ?><td class="text-center nowrap"><?php if ($isAdmin): ?><input class="mix-in" type="number" min="0" max="100" step="5" name="m_<?= $lv ?>_<?= $c ?>" value="<?= (int)$mix[$lv][$c] ?>" aria-label="<?= e(lv_label($lv) . ' – ' . $cogShort[$c] . ' (%)') ?>"><?php else: ?><b><?= (int)$mix[$lv][$c] ?>%</b><?php endif; ?></td><?php endforeach; ?></tr>
        <tr class="mix-bar-row"><td colspan="5"><div class="mix-bar"><?php foreach (array_keys($cogShort) as $c): if (!$mix[$lv][$c]) continue; ?><i class="cb-<?= $c ?>" style="flex:<?= (int)$mix[$lv][$c] ?>"></i><?php endforeach; ?></div></td></tr><?php endforeach; ?></tbody>
    </table></div>
    <?php if ($isAdmin): ?><button class="btn btn-outline btn-sm mt-2"><?= icon('check') ?>Lưu ma trận</button><?php endif; ?>
    </form>
  </section>
</div>

<div class="grid g-main mt-3">
  <section class="card" id="chua-xep" data-anim>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="remind">
      <div class="card-head"><div><h2 class="card-title" style="margin:0">Chưa xếp lớp cấp độ <span class="badge"><?= count($unplaced) ?></span></h2><small class="muted">Các em trong lớp học phần nhưng chưa làm bài kiểm tra đầu vào. Làm xong hệ thống tự xếp lớp.</small></div>
        <?php if ($unplaced): ?><button class="btn btn-sm btn-outline" type="submit"><?= icon('bell') ?>Nhắc làm test</button><?php endif; ?></div>
      <?php if (!$unplaced): ?><div class="card-body small muted">Tất cả các em đã được xếp lớp.</div><?php else: ?>
        <div class="lvk-chips"><?php foreach ($unplaced as $s): ?><label class="lvk-chip"><input type="checkbox" name="sids[]" value="<?= (int)$s['id'] ?>" checked><?= avatar($s, 'xs') ?><span><?= e($s['name']) ?></span><?= $s['doing'] ? '<span class="badge b-amber">đang làm</span>' : '' ?></label><?php endforeach; ?></div>
      <?php endif; ?>
    </form>
    <?php if ($baseClasses): ?><div class="card-body small muted" style="border-top:1px solid var(--line-2)">Lớp học phần gốc: <?php foreach ($baseClasses as $i => $b): ?><?= $i ? ', ' : '' ?><a href="<?= e(url('t_class', ['id' => $b['id']])) ?>"><?= e($b['name']) ?></a><?php endforeach; ?></div><?php endif; ?>
  </section>
  <section class="card" data-anim>
    <div class="card-head"><h2 class="card-title" style="margin:0">Chuyển lớp gần đây</h2></div>
    <?php if (!$moves): ?><div class="card-body small muted">Chưa có lượt chuyển nào.</div><?php else: ?>
      <div class="list">
        <?php foreach ($moves as $m): ?>
          <div class="list-item"><span class="meta"><b><?= e($m['student_name']) ?></b><small><?= e(vn_date($m['created_at'], true)) ?> · <?= $m['by_name'] ? e($m['by_name']) : 'Hệ thống' ?></small></span>
            <span class="nowrap"><?= $m['from_level'] ? level_badge($m['from_level']) . ' → ' : '' ?><?= level_badge($m['to_level']) ?></span></div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </section>
</div>
<?php app_end();
