<?php
/** Giáo viên: soạn bài test đầu vào và xem kết quả xếp loại */
$u = require_role('teacher', 'admin');
$isAdmin = $u['role'] === 'admin';
$id = input_int('id');
$t = row('SELECT pt.*, s.name subject_name, g.name grade_name FROM placement_tests pt LEFT JOIN subjects s ON s.id = pt.subject_id LEFT JOIN grades g ON g.id = pt.grade_id WHERE pt.id = ?', [$id]);
if (!$t || (!$isAdmin && (int)$t['owner_id'] !== (int)$u['id'])) { http_response_code(404); render_error(404, 'Bài test không tồn tại hoặc bạn không có quyền.'); return; }
$self = url('t_placement', ['id' => $id]);
$myClasses = rows('SELECT id, name, level_tag FROM classes WHERE status = \'active\' AND ' . ($isAdmin ? '1=1' : 'teacher_id = ' . (int)$u['id']) . ' AND (subject_id <=> ? OR subject_id IS NULL) ORDER BY name', [$t['subject_id']]);

if (is_post()) {
    verify_csrf();
    $action = input('action');
    if ($action === 'save') {
        $picked = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['qids'] ?? [])))));
        $gioi = max(1, min(100, input_int('th_gioi', 85))); $kha = max(1, min($gioi - 1, input_int('th_kha', 70))); $tb = max(1, min($kha - 1, input_int('th_tb', 50)));
        $status = input('status') === 'published' ? 'published' : 'draft';
        if ($status === 'published' && !$picked) { flash('error', 'Hãy chọn câu hỏi trước khi mở bài test cho học sinh.'); $status = 'draft'; }
        update('placement_tests', ['title' => mb_substr(input('title'), 0, 160) ?: $t['title'], 'subject_id' => input_int('subject_id') ?: $t['subject_id'], 'grade_id' => input_int('grade_id') ?: null,
            'description' => (string)($_POST['description'] ?? ''), 'time_limit_min' => max(0, min(240, input_int('time_limit_min', 30))), 'draw_count' => max(0, min(200, input_int('draw_count'))),
            'th_gioi' => $gioi, 'th_kha' => $kha, 'th_tb' => $tb, 'status' => $status,
            'auto_class' => isset($_POST['auto_class']) ? 1 : 0, 'readjust' => isset($_POST['readjust']) ? 1 : 0], 'id = ?', [$id]);
        q('DELETE FROM placement_questions WHERE test_id = ?', [$id]);
        foreach ($picked as $i => $qid) q('INSERT IGNORE INTO placement_questions (test_id, question_id, sort_order) VALUES (?, ?, ?)', [$id, $qid, $i + 1]);
        if ($status === 'published' && $t['status'] !== 'published') {
            $sids = array_map('intval', array_column(rows("SELECT id FROM users WHERE role = 'student' AND status = 'active'" . ($t['grade_id'] ? ' AND grade_id = ' . (int)$t['grade_id'] : '')), 'id'));
            notify($sids, 'Bài test đầu vào mới: ' . input('title'), 'Làm bài để biết năng lực và được gợi ý lớp phù hợp.', url('placement'), 'info');
        }
        if ($status === 'published' && isset($_POST['auto_class'])) { try { level_autosetup(); } catch (Throwable $e) { log_error($e); } }
        flash('success', 'Đã lưu bài test' . ($status === 'published' ? ' và mở cho học sinh.' : ' (nháp).'));
        redirect($self);
    }
    if ($action === 'make_classes') {
        if (!$t['subject_id']) { flash('error', 'Hãy chọn môn cho bài test trước.'); redirect($self); }
        $n = placement_make_level_classes($t, (int)($t['owner_id'] ?: $u['id']));
        flash('success', $n ? "Đã tạo $n lớp cấp độ. Sinh viên làm bài xong sẽ được tự xếp vào đúng lớp." : 'Môn này đã đủ 4 lớp cấp độ.');
        redirect($self);
    }
    if ($action === 'auto_all') {
        $map = level_classes((int)$t['subject_id'], $t['grade_id'] ? (int)$t['grade_id'] : null, $t['owner_id'] ? (int)$t['owner_id'] : null);
        $n = 0;
        if ($map) foreach (rows('SELECT * FROM placement_attempts WHERE test_id = ? AND submitted_at IS NOT NULL AND level IS NOT NULL', [$id]) as $a) {
            if (student_level_class((int)$a['user_id'], (int)$t['subject_id'])) continue;
            $to = level_target($map, $a['level']);
            if ($to && class_move((int)$a['user_id'], $to, null, 'Kết quả bài test đầu vào "' . $t['title'] . '": ' . $a['percent'] . '%, xếp loại ' . lv_label($a['level']) . '.')) $n++;
        }
        flash($map ? 'success' : 'error', $map ? "Đã tự xếp $n sinh viên chưa có lớp cấp độ vào đúng lớp." : 'Chưa có lớp cấp độ cho môn này. Bấm "Tạo nhanh 4 lớp cấp độ" trước.');
        redirect(url_q($self) . 'tab=results');
    }
    if ($action === 'assign') {
        $cid = input_int('class_id');
        $c = array_filter($myClasses, fn($x) => (int)$x['id'] === $cid);
        $sids = array_map('intval', (array)($_POST['sids'] ?? []));
        if ($c && $sids) {
            $c = row('SELECT * FROM classes WHERE id = ?', [$cid]);
            $n = 0;
            foreach ($sids as $sid) {
                if (!val('SELECT 1 FROM placement_attempts WHERE test_id = ? AND user_id = ?', [$id, $sid])) continue;
                if ($c['level_tag']) $n += class_move($sid, $c, (int)$u['id'], 'Thầy cô chuyển em sang lớp ' . $c['name'] . '.') ? 1 : 0;
                elseif (q('INSERT IGNORE INTO class_students (class_id, student_id) VALUES (?, ?)', [$cid, $sid])->rowCount()) {
                    $n++; notify([$sid], 'Bạn được xếp vào lớp ' . $c['name'], 'Theo kết quả bài test đầu vào.', url('class', ['id' => $cid]), 'class');
                }
            }
            flash('success', "Đã chuyển $n sinh viên vào lớp " . $c['name'] . '.');
        } else flash('error', 'Hãy chọn sinh viên và lớp.');
        redirect(url_q($self) . 'tab=results');
    }
    if ($action === 'reset') {
        q('DELETE FROM placement_attempts WHERE test_id = ? AND user_id = ?', [$id, input_int('sid')]);
        flash('success', 'Đã xóa bài làm. Học sinh có thể làm lại.');
        redirect(url_q($self) . 'tab=results');
    }
    redirect($self);
}

/* Xem bài làm của một học sinh */
if ($aid = input_int('attempt')) {
    $att = row('SELECT pa.*, us.name student_name FROM placement_attempts pa JOIN users us ON us.id = pa.user_id WHERE pa.id = ? AND pa.test_id = ?', [$aid, $id]);
    if (!$att) { http_response_code(404); render_error(404, 'Không tìm thấy bài làm.'); return; }
    $layout = json_decode($att['layout'], true) ?: [];
    $qs = [];
    $ids = array_column($layout, 'q');
    if ($ids) foreach (rows('SELECT * FROM questions WHERE id IN (' . in_list($ids) . ')', $ids) as $q) $qs[$q['id']] = $q;
    app_start($att['student_name'] . ' · ' . $t['title'], 't_placements');
    page_head($att['student_name'], e($t['title']) . ' · ' . level_badge($att['level']) . ' ' . (int)$att['percent'] . '%', '', crumbs(['Test đầu vào' => url('t_placements'), $t['title'] => url_q($self) . 'tab=results', $att['student_name'] => null]));
    ?>
    <div class="grid g-main">
      <div><?php quiz_review(['layout' => array_values(array_filter($layout, fn($it) => isset($qs[$it['q']]))), 'qs' => $qs, 'answers' => json_decode((string)$att['answers'], true) ?: [], 'marks' => json_decode((string)$att['marks'], true) ?: [], 'reveal' => true, 'attempt_id' => (int)$att['id'], 'ai_url' => null, 'mark_url' => null]); ?></div>
      <aside class="stack">
        <section class="card card-pad"><h2 class="card-title">Theo chủ đề</h2><div class="topic-bars mt-2">
          <?php foreach (json_decode((string)$att['topics'], true) ?: [] as $x): ?><div class="tbar"><div class="row-between small"><b><?= e($x['topic']) ?></b><span><?= level_badge($x['level']) ?> <?= (int)$x['percent'] ?>%</span></div><div class="progress lvbar lv-<?= e($x['level']) ?>"><span style="--w:<?= (int)$x['percent'] ?>%"></span></div></div><?php endforeach; ?>
        </div></section>
        <?php if ($att['ai_comment']): ?><section class="card ai-card"><div class="ai-card-head"><span class="ai-orb"><?= icon('sparkle') ?></span><b>AI nhận xét</b></div><div class="ai-out"><?= ai_render($att['ai_comment']) ?></div></section><?php endif; ?>
      </aside>
    </div>
    <?php app_end();
    return;
}

$picked = array_map('intval', array_column(rows('SELECT question_id FROM placement_questions WHERE test_id = ? ORDER BY sort_order', [$id]), 'question_id'));
$pool = rows('SELECT q.id, q.type, q.content, q.topic, q.difficulty, q.set_id, q.options, q.answer FROM questions q WHERE ((q.subject_id <=> ?) AND (? IS NULL OR q.grade_id <=> ? OR q.grade_id IS NULL)) OR q.set_id IS NOT NULL ORDER BY q.topic, q.difficulty, q.id DESC LIMIT 1000', [$t['subject_id'], $t['grade_id'], $t['grade_id']]);
$poolIds = array_map('intval', array_column($pool, 'id'));
$missing = array_values(array_diff($picked, $poolIds));
if ($missing) $pool = array_merge($pool, rows('SELECT q.id, q.type, q.content, q.topic, q.difficulty, q.set_id, q.options, q.answer FROM questions q WHERE q.id IN (' . in_list($missing) . ')', $missing));
$order = array_flip($picked);
usort($pool, fn($a, $b) => [isset($order[$a['id']]) ? 0 : 1, $order[$a['id']] ?? 0] <=> [isset($order[$b['id']]) ? 0 : 1, $order[$b['id']] ?? 0]);
$qTypes = question_types();
$topicsInTest = [];
foreach ($pool as $pq) if (isset($order[$pq['id']])) $topicsInTest[$pq['topic'] ?: 'Khác'] = ($topicsInTest[$pq['topic'] ?: 'Khác'] ?? 0) + 1;

$atts = rows('SELECT pa.*, us.name, us.email, us.avatar_color FROM placement_attempts pa JOIN users us ON us.id = pa.user_id WHERE pa.test_id = ? AND pa.submitted_at IS NOT NULL ORDER BY pa.percent DESC', [$id]);
$dist = ['gioi' => 0, 'kha' => 0, 'tb' => 0, 'yeu' => 0];
$allTopics = [];
foreach ($atts as &$a) {
    $dist[$a['level']] = ($dist[$a['level']] ?? 0) + 1;
    $a['tp'] = [];
    foreach (json_decode((string)$a['topics'], true) ?: [] as $x) { $a['tp'][$x['topic']] = $x; $allTopics[$x['topic']] = true; }
    $a['classes'] = array_column(rows("SELECT cl.name FROM class_students cs JOIN classes cl ON cl.id = cs.class_id WHERE cs.student_id = ? AND cl.subject_id <=> ? AND cl.status = 'active'", [$a['user_id'], $t['subject_id']]), 'name');
}
unset($a);
$allTopics = array_keys($allTopics);
$avg = $atts ? (int)round(array_sum(array_column($atts, 'percent')) / count($atts)) : 0;
$tab = input('tab') === 'results' ? 'results' : 'setup';
if ($t['status'] === 'published' && (int)($t['auto_class'] ?? 0) && $t['subject_id']) { try { level_autosetup(); } catch (Throwable $e) { log_error($e); } }
$levelMap = level_classes($t['subject_id'] ? (int)$t['subject_id'] : null, $t['grade_id'] ? (int)$t['grade_id'] : null, $t['owner_id'] ? (int)$t['owner_id'] : null);
$unplaced = $levelMap ? count(array_filter($atts, fn($a) => !student_level_class((int)$a['user_id'], (int)$t['subject_id']))) : 0;
$subjects = rows('SELECT id, name FROM subjects ORDER BY sort_order, name');
$grades = rows('SELECT id, name FROM grades ORDER BY sort_order');

app_start($t['title'], 't_placements');
page_head($t['title'], e(($t['subject_name'] ?? '') . ($t['grade_name'] ? ' · ' . $t['grade_name'] : '')) . ' · ' . ($t['status'] === 'published' ? '<span class="badge b-green b-dot">Đang mở cho học sinh</span>' : '<span class="badge b-dot">Nháp</span>'), '',
    crumbs(['Test đầu vào' => url('t_placements'), $t['title'] => null]));
?>
<div class="tabs">
  <a class="tab<?= $tab === 'setup' ? ' active' : '' ?>" href="<?= e($self) ?>"><?= icon('settings') ?>Đề & cài đặt</a>
  <a class="tab<?= $tab === 'results' ? ' active' : '' ?>" href="<?= e(url_q($self) . 'tab=results') ?>"><?= icon('chart') ?>Kết quả <span class="badge"><?= count($atts) ?></span></a>
</div>

<?php if ($tab === 'setup'): ?>
<form method="post" class="grid g-main" novalidate data-upload-url="<?= e(url('t_upload_image')) ?>">
  <?= csrf_field() ?><input type="hidden" name="action" value="save">
  <div class="stack">
    <section class="card card-pad form" data-anim>
      <div class="field"><label for="title">Tên bài test</label><input id="title" type="text" name="title" value="<?= e($t['title']) ?>" maxlength="160" required></div>
      <div class="field"><label for="description">Lời dặn cho học sinh</label><?= math_toolbar(false) ?><textarea id="description" name="description" data-math style="min-height:110px"><?= e($t['description']) ?></textarea></div>
    </section>
    <section class="card" data-anim data-qpicker>
      <div class="card-head"><div><h2 class="card-title">Ngân hàng câu cho bài test · <span data-qcount><?= count($picked) ?></span> câu</h2><span class="muted small">Nên chọn đủ các chủ đề và cả 3 mức Dễ – Vừa – Khó. Mỗi học sinh được rút ngẫu nhiên đều các chủ đề.</span></div>
        <a class="btn btn-ai btn-sm" href="<?= e(url('t_aigen')) ?>" target="_blank" rel="noopener"><?= icon('sparkle') ?>AI soạn thêm câu</a></div>
      <?php if ($topicsInTest): ?><div class="row" style="gap:6px;padding:12px 18px 0"><?php foreach ($topicsInTest as $tp => $n): ?><span class="badge b-blue"><?= e($tp) ?> · <?= $n ?></span><?php endforeach; ?></div><?php endif; ?>
      <?= qset_picker_tools($u, $pool) ?>
      <div class="qpick-tools">
        <div class="search-box grow"><?= icon('search') ?><input type="search" placeholder="Tìm theo nội dung hoặc chủ đề…" data-filter="qpool"></div>
        <div class="row qpick-random"><span class="small muted">Chọn ngẫu nhiên</span><input type="number" min="1" max="100" value="10" data-rand-n aria-label="Số câu">
          <select class="select-sm" data-rand-diff aria-label="Độ khó"><option value="">Mọi mức</option><option value="easy">Dễ</option><option value="medium">Vừa</option><option value="hard">Khó</option></select>
          <button type="button" class="btn btn-ghost btn-sm" data-rand-go><?= icon('shuffle') ?>Chọn</button><button type="button" class="btn btn-ghost btn-sm" data-rand-clear>Bỏ chọn hết</button></div>
      </div>
      <div class="qpool" id="qpool">
        <?php if (!$pool): ?><?= empty_state('database', 'Ngân hàng chưa có câu hỏi môn này', 'Soạn câu hỏi, nhập từ tệp hoặc nhờ AI soạn rồi quay lại đây.') ?><?php endif; ?>
        <?php foreach ($pool as $pq): $on = isset($order[$pq['id']]); ?>
          <label class="qpick<?= $on ? ' on' : '' ?>" data-set="<?= (int)($pq['set_id'] ?? 0) ?>" data-search="<?= e(mb_strtolower($pq['content'] . ' ' . $pq['topic'])) ?>" data-diff="<?= e($pq['difficulty']) ?>">
            <input type="checkbox" name="qids[]" value="<?= (int)$pq['id'] ?>"<?= $on ? ' checked' : '' ?>>
            <span class="qpick-body"><span class="qpick-text"><?= rich_text(mb_strimwidth(preg_replace('/\[\[graph.*?\]\]/su', '(đồ thị)', $pq['content']), 0, 220, '…'), true) ?></span>
              <span class="row" style="gap:6px;margin-top:6px"><?= difficulty_badge($pq['difficulty']) ?><span class="badge"><?= e($qTypes[$pq['type']][0]) ?></span><?php if ($pq['topic']): ?><span class="badge b-blue"><?= e($pq['topic']) ?></span><?php endif; ?></span><?php if (($ab = q_answer_brief($pq)) !== ''): ?><span class="qpick-ans"><?= icon('check') ?>Đáp án: <?= e($ab) ?></span><?php endif; ?></span>
          </label>
        <?php endforeach; ?>
      </div>
    </section>
  </div>
  <aside class="stack">
    <section class="card card-pad form" data-anim>
      <h2 class="card-title">Cài đặt</h2>
      <div class="form-row">
        <div class="field"><label for="subject_id">Môn</label><select id="subject_id" name="subject_id"><?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"<?= (int)$t['subject_id'] === (int)$s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="grade_id">Khối</label><select id="grade_id" name="grade_id"><option value="">Mọi khối</option><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"<?= (int)$t['grade_id'] === (int)$g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?></option><?php endforeach; ?></select></div>
      </div>
      <div class="form-row">
        <div class="field"><label for="time_limit_min">Thời gian (phút)</label><input id="time_limit_min" type="number" name="time_limit_min" min="0" max="240" value="<?= (int)$t['time_limit_min'] ?>"></div>
        <div class="field"><label for="draw_count">Số câu mỗi em</label><input id="draw_count" type="number" name="draw_count" min="0" max="200" value="<?= (int)$t['draw_count'] ?>"><span class="hint">0 = làm hết các câu đã chọn</span></div>
      </div>
      <div class="field"><span class="label">Ngưỡng xếp loại (% điểm)</span>
        <div class="grid g-3" style="gap:8px">
          <label class="th-in lv-gioi"><span>Giỏi từ</span><input type="number" name="th_gioi" min="1" max="100" value="<?= (int)$t['th_gioi'] ?>"></label>
          <label class="th-in lv-kha"><span>Khá từ</span><input type="number" name="th_kha" min="1" max="100" value="<?= (int)$t['th_kha'] ?>"></label>
          <label class="th-in lv-tb"><span>TB từ</span><input type="number" name="th_tb" min="1" max="100" value="<?= (int)$t['th_tb'] ?>"></label>
        </div><span class="hint">Dưới ngưỡng Trung bình là Yếu. Câu khó được tính điểm cao hơn (Dễ 1 · Vừa 1,5 · Khó 2).</span></div>
      <div class="field"><span class="label">Trạng thái</span><div class="segmented"><label><input type="radio" name="status" value="published"<?= $t['status'] === 'published' ? ' checked' : '' ?>><span><?= icon('check-circle') ?>Mở cho học sinh</span></label><label><input type="radio" name="status" value="draft"<?= $t['status'] === 'draft' ? ' checked' : '' ?>><span><?= icon('eye-off') ?>Nháp</span></label></div></div>
      <button class="btn btn-primary btn-block" type="submit"><?= icon('check') ?>Lưu bài test</button>
    </section>
    <section class="card card-pad form" data-anim>
      <h2 class="card-title">Xếp lớp tự động theo cấp độ</h2>
      <label class="switch"><input type="checkbox" name="auto_class" value="1"<?= (int)($t['auto_class'] ?? 1) ? ' checked' : '' ?>><span class="track"></span><span><b>Tự xếp vào lớp đúng cấp độ</b><br><span class="small muted">Làm bài xong, hệ thống tự đưa em vào lớp Giỏi / Khá / Trung bình / Yếu của môn này, gửi thông báo và email.</span></span></label>
      <label class="switch"><input type="checkbox" name="readjust" value="1"<?= (int)($t['readjust'] ?? 1) ? ' checked' : '' ?>><span class="track"></span><span><b>Tự điều chỉnh lớp hằng tuần</b><br><span class="small muted">Theo điểm các bài kiểm tra gần nhất, em tiến bộ được lên lớp, em sa sút được chuyển xuống một bậc.</span></span></label>
      <div class="lvmap">
        <?php foreach (array_reverse(LV_ORDER) as $lv): $c = $levelMap[$lv] ?? null; ?>
          <div class="lvmap-row"><?= level_badge($lv) ?><?php if ($c): ?><a class="grow small" href="<?= e(url('t_class', ['id' => $c['id']])) ?>"><b><?= e($c['name']) ?></b></a><span class="small muted nowrap"><?= (int)$c['n'] ?> SV</span><?php else: ?><span class="grow small muted">Chưa có lớp</span><?php endif; ?></div>
        <?php endforeach; ?>
      </div>
      <span class="hint">Hệ thống tự tạo đủ 4 lớp cấp độ cho môn, tự giao khóa học của môn và tự xếp sinh viên. Thầy cô chỉ cần xem, khi cần thì chuyển tay trong trang lớp.</span>
    </section>
  </aside>
</form>
<form method="post" id="make-classes" hidden><?= csrf_field() ?><input type="hidden" name="action" value="make_classes"></form>
<?= math_dialogs() ?>

<?php else: ?>
<div class="grid g-4">
  <div class="card stat" data-anim><span class="stat-ic"><?= icon('users') ?></span><div><div class="stat-label">Đã làm</div><div class="stat-value" data-count="<?= count($atts) ?>">0</div></div></div>
  <div class="card stat" data-anim><span class="stat-ic amber"><?= icon('target') ?></span><div><div class="stat-label">Điểm trung bình</div><div class="stat-value"><span data-count="<?= $avg ?>" data-suffix="%">0</span></div></div></div>
  <div class="card stat span-2" data-anim style="grid-column:span 2;display:block">
    <div class="stat-label">Phân bố năng lực</div>
    <?php if ($atts): ?><div class="lvdist lg mt-1"><?php foreach ($dist as $k => $n): if (!$n) continue; ?><span class="lv-<?= $k ?>" style="flex:<?= $n ?>"><?= e(lv_label($k)) ?> · <?= $n ?></span><?php endforeach; ?></div><?php else: ?><div class="muted small mt-1">Chưa có học sinh làm bài.</div><?php endif; ?>
  </div>
</div>

<?php if ($atts): ?>
<form method="post" class="card mt-3" data-anim>
  <?= csrf_field() ?><input type="hidden" name="action" value="assign">
  <div class="card-head">
    <h2 class="card-title" style="margin:0">Kết quả từng học sinh</h2>
    <div class="row">
      <div class="segmented sm" data-lv-filter><?php foreach (['' => 'Tất cả', 'gioi' => 'Giỏi', 'kha' => 'Khá', 'tb' => 'TB', 'yeu' => 'Yếu'] as $k => $lbl): ?><label><input type="radio" name="lvf" value="<?= $k ?>"<?= $k === '' ? ' checked' : '' ?>><span><?= $lbl ?></span></label><?php endforeach; ?></div>
      <select name="class_id" class="select-sm" aria-label="Chọn lớp"><option value="">Chuyển vào lớp…</option><?php foreach ($myClasses as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?><?= $c['level_tag'] ? ' (' . e(lv_label($c['level_tag'])) . ')' : '' ?></option><?php endforeach; ?></select>
      <button class="btn btn-primary btn-sm" type="submit"><?= icon('users') ?>Chuyển các em đã chọn</button>
    </div>
  </div>
  <div class="table-wrap"><table class="table heat">
    <thead><tr><th style="width:36px"><input type="checkbox" data-check-all aria-label="Chọn tất cả"></th><th>Học sinh</th><th>Xếp loại</th>
      <?php foreach ($allTopics as $tp): ?><th class="text-center" title="<?= e($tp) ?>"><?= e(mb_strimwidth($tp, 0, 18, '…')) ?></th><?php endforeach; ?><th>Đang học</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($atts as $a): ?>
      <tr data-lv="<?= e($a['level']) ?>">
        <td><input type="checkbox" name="sids[]" value="<?= (int)$a['user_id'] ?>" aria-label="Chọn <?= e($a['name']) ?>"></td>
        <td><span class="person"><?= avatar($a, 'sm') ?><span><b><?= e($a['name']) ?></b><small><?= e(vn_date($a['submitted_at'])) ?></small></span></span></td>
        <td><?= level_badge($a['level']) ?> <b class="small"><?= (int)$a['percent'] ?>%</b></td>
        <?php foreach ($allTopics as $tp): $x = $a['tp'][$tp] ?? null; ?><td class="text-center"><?= $x ? '<span class="heat-cell lv-' . e($x['level']) . '">' . (int)$x['percent'] . '</span>' : '<span class="muted">—</span>' ?></td><?php endforeach; ?>
        <td class="small"><?= $a['classes'] ? e(implode(', ', $a['classes'])) : '<span class="badge b-amber">Chưa có lớp</span>' ?></td>
        <td class="text-right nowrap"><a class="btn btn-sm btn-icon btn-ghost" href="<?= e(url_q($self) . 'attempt=' . $a['id']) ?>" title="Xem bài làm và nhận xét AI"><?= icon('eye') ?></a>
          <button class="btn btn-sm btn-icon btn-ghost" type="submit" form="reset-<?= (int)$a['user_id'] ?>" title="Cho làm lại"><?= icon('rotate') ?></button></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <div class="card-body small muted" style="border-top:1px solid var(--line-2)">Ô màu theo % đúng của từng chủ đề: <span class="heat-cell lv-gioi">Giỏi</span> <span class="heat-cell lv-kha">Khá</span> <span class="heat-cell lv-tb">TB</span> <span class="heat-cell lv-yeu">Yếu</span></div>
</form>
<form method="post" id="auto-all" hidden><?= csrf_field() ?><input type="hidden" name="action" value="auto_all"></form>
<?php foreach ($atts as $a): ?><form method="post" id="reset-<?= (int)$a['user_id'] ?>" data-confirm="Xóa bài làm của <?= e($a['name']) ?> để em làm lại?" data-danger hidden><?= csrf_field() ?><input type="hidden" name="action" value="reset"><input type="hidden" name="sid" value="<?= (int)$a['user_id'] ?>"></form><?php endforeach; ?>
<?php else: ?>
  <div class="card mt-3"><?= empty_state('users', 'Chưa có học sinh làm bài', $t['status'] === 'published' ? 'Học sinh thấy bài test ở mục "Kiểm tra đầu vào".' : 'Bài test đang là nháp. Mở cho học sinh ở tab "Đề & cài đặt".') ?></div>
<?php endif; ?>
<?php endif; ?>
<?php app_end();
