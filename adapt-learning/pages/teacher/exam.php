<?php
/** Giáo viên: soạn đề luyện / thi thử, giao cho lớp, xem kết quả, thống kê câu hỏi */
$u = require_role('teacher', 'admin');
$isAdmin = $u['role'] === 'admin';
$id = input_int('id');
$e = row('SELECT ex.*, s.name subject_name, g.name grade_name FROM exams ex LEFT JOIN subjects s ON s.id = ex.subject_id LEFT JOIN grades g ON g.id = ex.grade_id WHERE ex.id = ?', [$id]);
if (!$e || $e['audience'] === 'self' || (!$isAdmin && (int)$e['owner_id'] !== (int)$u['id'])) { http_response_code(404); render_error(404, 'Đề không tồn tại hoặc bạn không có quyền.'); return; }
$self = url('t_exam', ['id' => $id]);
$myClasses = rows("SELECT cl.id, cl.name, g.name grade_name, (SELECT COUNT(*) FROM class_students cs WHERE cs.class_id = cl.id) n FROM classes cl LEFT JOIN grades g ON g.id = cl.grade_id
                    WHERE cl.status = 'active' AND " . ($isAdmin ? '1=1' : 'cl.teacher_id = ' . (int)$u['id']) . ' ORDER BY (cl.subject_id <=> ?) DESC, cl.name', [$e['subject_id']]);
$assigned = array_map('intval', array_column(rows('SELECT class_id FROM exam_classes WHERE exam_id = ?', [$id]), 'class_id'));

/** Học sinh được giao đề */
$audience = function () use ($e, $id): array {
    if ($e['audience'] === 'classes') return rows("SELECT DISTINCT u.id, u.name, u.avatar_color FROM exam_classes ec JOIN class_students cs ON cs.class_id = ec.class_id JOIN users u ON u.id = cs.student_id AND u.status = 'active' WHERE ec.exam_id = ? ORDER BY u.name", [$id]);
    return rows("SELECT id, name, avatar_color FROM users WHERE role = 'student' AND status = 'active'" . ($e['grade_id'] ? ' AND grade_id = ' . (int)$e['grade_id'] : '') . ' ORDER BY name');
};

if (is_post()) {
    verify_csrf();
    $action = input('action');
    if ($action === 'save') {
        $picked = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['qids'] ?? [])))));
        $status = input('status') === 'published' ? 'published' : 'draft';
        $aud = input('audience') === 'classes' ? 'classes' : 'grade';
        $cls = array_values(array_intersect(array_map('intval', (array)($_POST['class_ids'] ?? [])), array_map('intval', array_column($myClasses, 'id'))));
        $openAt = input('open_at') ? date('Y-m-d H:i:s', strtotime(input('open_at'))) : null;
        $closeAt = input('close_at') ? date('Y-m-d H:i:s', strtotime(input('close_at'))) : null;
        if ($openAt && $closeAt && strtotime($closeAt) <= strtotime($openAt)) { flash('error', 'Giờ đóng đề phải sau giờ mở.'); $closeAt = null; }
        if ($status === 'published' && !$picked) { flash('error', 'Hãy chọn câu hỏi trước khi giao đề.'); $status = 'draft'; }
        if ($status === 'published' && $aud === 'classes' && !$cls) { flash('error', 'Hãy chọn ít nhất một lớp được giao đề.'); $status = 'draft'; }
        update('exams', ['title' => mb_substr(input('title'), 0, 160) ?: $e['title'], 'kind' => in_array(input('kind'), ['exam', 'contest'], true) ? input('kind') : 'practice',
            'max_violations' => max(0, min(50, input_int('max_violations'))), 'require_fullscreen' => isset($_POST['require_fullscreen']) ? 1 : 0, 'block_copy' => isset($_POST['block_copy']) ? 1 : 0,
            'subject_id' => input_int('subject_id') ?: $e['subject_id'], 'grade_id' => input_int('grade_id') ?: null, 'description' => (string)($_POST['description'] ?? ''),
            'time_limit_min' => max(0, min(300, input_int('time_limit_min'))), 'draw_count' => max(0, min(200, input_int('draw_count'))),
            'shuffle' => isset($_POST['shuffle']) ? 1 : 0, 'weighted' => isset($_POST['weighted']) ? 1 : 0, 'max_attempts' => max(0, min(50, input_int('max_attempts'))),
            'show_answers' => in_array(input('show_answers'), ['submit', 'close', 'never'], true) ? input('show_answers') : 'submit',
            'open_at' => $openAt, 'close_at' => $closeAt, 'audience' => $aud, 'status' => $status], 'id = ?', [$id]);
        if (exam_cats_on()) {
            $cat = isset(EXAM_CATS[input('cat')]) ? input('cat') : null;
            $cid = input_int('course_id');
            if ($cid && !can_manage_course($u, (array)row('SELECT * FROM courses WHERE id = ?', [$cid]))) $cid = 0;
            update('exams', ['cat' => $cat, 'course_id' => $cat && $cid ? $cid : null, 'free' => $cat && isset($_POST['free']) ? 1 : 0], 'id = ?', [$id]);
        }
        q('DELETE FROM exam_questions WHERE exam_id = ?', [$id]);
        foreach ($picked as $i => $qid) q('INSERT IGNORE INTO exam_questions (exam_id, question_id, sort_order) VALUES (?, ?, ?)', [$id, $qid, $i + 1]);
        q('DELETE FROM exam_classes WHERE exam_id = ?', [$id]);
        foreach ($cls as $c) q('INSERT IGNORE INTO exam_classes (exam_id, class_id) VALUES (?, ?)', [$id, $c]);
        if ($status === 'published' && $e['status'] !== 'published') {
            $e = row('SELECT * FROM exams WHERE id = ?', [$id]);
            $sids = array_map('intval', array_column($audience(), 'id'));
            $when = $e['open_at'] && strtotime($e['open_at']) > time() ? 'Mở lúc ' . vn_date($e['open_at'], true) . '. ' : '';
            notify($sids, ($e['kind'] === 'exam' ? 'Đề thi thử mới: ' : 'Đề luyện mới: ') . $e['title'], $when . ((int)$e['time_limit_min'] ? (int)$e['time_limit_min'] . ' phút · ' : '') . ($e['close_at'] ? 'Hạn chót ' . vn_date($e['close_at'], true) : 'Làm ngay nhé!'), url('exam', ['id' => $id]), 'info');
            flash('success', 'Đã giao đề cho ' . count($sids) . ' học sinh và gửi thông báo.');
        } else flash('success', 'Đã lưu đề' . ($status === 'published' ? '.' : ' (nháp).'));
        redirect($self);
    }
    if ($action === 'reset') {
        q('DELETE FROM exam_attempts WHERE exam_id = ? AND user_id = ?', [$id, input_int('sid')]);
        q("DELETE FROM xp_events WHERE user_id = ? AND kind = 'exam' AND ref_id = ?", [input_int('sid'), $id]);
        flash('success', 'Đã xóa bài làm. Học sinh có thể làm lại.');
        redirect(url_q($self) . 'tab=results');
    }
    if ($action === 'delete') {
        q('DELETE FROM xp_events WHERE kind = \'exam\' AND ref_id = ?', [$id]);
        q('DELETE FROM exams WHERE id = ?', [$id]);
        flash('success', 'Đã xóa đề ' . $e['title'] . '.');
        redirect(url('t_exams'));
    }
    redirect($self);
}

/* ===== Kết quả ===== */
$ranking = exam_ranking($id);
$tries = [];
foreach (rows('SELECT user_id, COUNT(*) n, MAX(submitted_at) last_at, SUM(needs_review) review FROM exam_attempts WHERE exam_id = ? AND submitted_at IS NOT NULL GROUP BY user_id', [$id]) as $r) $tries[(int)$r['user_id']] = $r;
$classOf = [];
foreach (rows("SELECT cs.student_id, GROUP_CONCAT(cl.name ORDER BY cl.name SEPARATOR ', ') names FROM class_students cs JOIN classes cl ON cl.id = cs.class_id AND cl.status = 'active' AND (cl.subject_id <=> ? OR ? IS NULL) WHERE cs.student_id IN (SELECT user_id FROM exam_attempts WHERE exam_id = ?) GROUP BY cs.student_id", [$e['subject_id'], $e['subject_id'], $id]) as $r) $classOf[(int)$r['student_id']] = $r['names'];

if (input('export') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="ket-qua-de-' . $id . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Hạng', 'Học sinh', 'Lớp', 'Điểm (thang 10)', 'Tỉ lệ %', 'Thời gian làm (phút)', 'Số lượt', 'Nộp lần cuối']);
    foreach ($ranking as $r) fputcsv($out, [$r['rank'], $r['name'], $classOf[(int)$r['user_id']] ?? '', score10($r['percent']), $r['percent'], round($r['duration_sec'] / 60, 1), $tries[(int)$r['user_id']]['n'] ?? 1, $tries[(int)$r['user_id']]['last_at'] ?? '']);
    fclose($out);
    exit;
}

$tab = in_array(input('tab'), ['results', 'monitor'], true) ? input('tab') : 'setup';
if ($tab === 'monitor' && $e['kind'] !== 'contest') $tab = 'results';
$state = $e['status'] === 'published' ? exam_state($e) : 'draft';
app_start($e['title'], 't_exams');
page_head($e['title'], exam_kind_badge($e['kind']) . ' ' . e(($e['subject_name'] ?? '') . ($e['grade_name'] ? ' · ' . $e['grade_name'] : '')) . ' · '
    . ['draft' => '<span class="badge b-dot">Nháp</span>', 'open' => '<span class="badge b-green b-dot">Đang mở cho học sinh</span>', 'upcoming' => '<span class="badge b-amber b-dot">Mở lúc ' . e(vn_date($e['open_at'], true)) . '</span>', 'closed' => '<span class="badge b-dot">Đã đóng</span>'][$state], '<a class="btn btn-outline" href="' . e(url('exam_print', ['id' => $id])) . '" target="_blank" rel="noopener">' . icon('printer') . 'In đề / tải PDF</a>',
    crumbs(['Đề luyện & thi thử' => url('t_exams'), $e['title'] => null]));
?>
<div class="tabs">
  <a class="tab<?= $tab === 'setup' ? ' active' : '' ?>" href="<?= e($self) ?>"><?= icon('settings') ?>Đề & cài đặt</a>
  <?php if ($e['kind'] === 'contest'): ?><a class="tab<?= $tab === 'monitor' ? ' active' : '' ?>" href="<?= e(url_q($self) . 'tab=monitor') ?>"><?= icon('eye-scan') ?>Giám sát phòng thi</a><?php endif; ?>
  <a class="tab<?= $tab === 'results' ? ' active' : '' ?>" href="<?= e(url_q($self) . 'tab=results') ?>"><?= icon('chart') ?>Kết quả <span class="badge"><?= count($ranking) ?></span></a>
</div>

<?php if ($tab === 'setup'):
$picked = array_map('intval', array_column(rows('SELECT question_id FROM exam_questions WHERE exam_id = ? ORDER BY sort_order', [$id]), 'question_id'));
$pool = rows('SELECT q.id, q.type, q.content, q.topic, q.difficulty, q.set_id, q.options, q.answer FROM questions q WHERE ((q.subject_id <=> ?) AND (? IS NULL OR q.grade_id <=> ? OR q.grade_id IS NULL)) OR q.set_id IS NOT NULL ORDER BY q.topic, q.difficulty, q.id DESC LIMIT 1500', [$e['subject_id'], $e['grade_id'], $e['grade_id']]);
$missing = array_values(array_diff($picked, array_map('intval', array_column($pool, 'id'))));
if ($missing) $pool = array_merge($pool, rows('SELECT q.id, q.type, q.content, q.topic, q.difficulty, q.set_id, q.options, q.answer FROM questions q WHERE q.id IN (' . in_list($missing) . ')', $missing));
$order = array_flip($picked);
usort($pool, fn($a, $b) => [isset($order[$a['id']]) ? 0 : 1, $order[$a['id']] ?? 0] <=> [isset($order[$b['id']]) ? 0 : 1, $order[$b['id']] ?? 0]);
$qTypes = question_types();
$mix = ['easy' => 0, 'medium' => 0, 'hard' => 0];
$topics = [];
foreach ($pool as $pq) if (isset($order[$pq['id']])) { $mix[$pq['difficulty']]++; $topics[$pq['topic'] ?: 'Khác'] = ($topics[$pq['topic'] ?: 'Khác'] ?? 0) + 1; }
$subjects = rows('SELECT id, name FROM subjects ORDER BY sort_order, name');
$grades = rows('SELECT id, name FROM grades ORDER BY sort_order');
$dt = fn($v) => $v ? date('Y-m-d\TH:i', strtotime($v)) : '';
?>
<form method="post" class="grid g-main" novalidate data-upload-url="<?= e(url('t_upload_image')) ?>">
  <?= csrf_field() ?><input type="hidden" name="action" value="save">
  <div class="stack">
    <section class="card card-pad form" data-anim>
      <div class="field"><label for="title">Tên đề</label><input id="title" type="text" name="title" value="<?= e($e['title']) ?>" maxlength="160" required></div>
      <div class="field"><label for="description">Lời dặn / hướng dẫn cho học sinh</label><?= math_toolbar(false) ?><textarea id="description" name="description" data-math style="min-height:110px"><?= e($e['description']) ?></textarea></div>
    </section>
    <section class="card" data-anim data-qpicker>
      <div class="card-head"><div><h2 class="card-title">Câu hỏi trong đề · <span data-qcount><?= count($picked) ?></span> câu</h2>
        <span class="muted small">Dễ <?= $mix['easy'] ?> · Vừa <?= $mix['medium'] ?> · Khó <?= $mix['hard'] ?><?php if ($topics): ?> · <?= count($topics) ?> chủ đề<?php endif; ?>. Muốn mỗi lần làm ra đề khác nhau: chọn nhiều câu và đặt "Số câu mỗi lần làm".</span></div>
        <div class="row"><a class="btn btn-ghost btn-sm" href="<?= e(url('t_qimport')) ?>" target="_blank" rel="noopener"><?= icon('upload') ?>Nhập từ tệp</a><a class="btn btn-ai btn-sm" href="<?= e(url('t_aigen')) ?>" target="_blank" rel="noopener"><?= icon('sparkle') ?>AI soạn thêm câu</a></div></div>
      <?= qset_picker_tools($u, $pool) ?>
      <div class="qpick-tools">
        <div class="search-box grow"><?= icon('search') ?><input type="search" placeholder="Tìm theo nội dung hoặc chủ đề…" data-filter="qpool"></div>
        <div class="row qpick-random"><span class="small muted">Chọn ngẫu nhiên</span><input type="number" min="1" max="100" value="10" data-rand-n aria-label="Số câu">
          <select class="select-sm" data-rand-diff aria-label="Độ khó"><option value="">Mọi mức</option><option value="easy">Dễ</option><option value="medium">Vừa</option><option value="hard">Khó</option></select>
          <button type="button" class="btn btn-ghost btn-sm" data-rand-go><?= icon('shuffle') ?>Chọn</button><button type="button" class="btn btn-ghost btn-sm" data-rand-clear>Bỏ chọn hết</button></div>
      </div>
      <div class="qpool" id="qpool">
        <?php if (!$pool): ?><?= empty_state('database', 'Ngân hàng chưa có câu hỏi môn này', 'Soạn câu hỏi, nhập từ tệp Word/Moodle hoặc nhờ AI soạn rồi quay lại đây.') ?><?php endif; ?>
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
      <h2 class="card-title">Cài đặt đề</h2>
      <div class="field"><span class="label">Loại đề</span><div class="segmented sm"><label><input type="radio" name="kind" value="practice"<?= $e['kind'] === 'practice' ? ' checked' : '' ?>><span><?= icon('rotate') ?>Luyện đề</span></label><label><input type="radio" name="kind" value="exam"<?= $e['kind'] === 'exam' ? ' checked' : '' ?>><span><?= icon('clock') ?>Thi thử</span></label><label><input type="radio" name="kind" value="contest"<?= $e['kind'] === 'contest' ? ' checked' : '' ?>><span><?= icon('shield') ?>Phòng thi HSG</span></label></div></div>
      <?php if (exam_cats_on()): $myCourses = rows('SELECT id, title FROM courses WHERE ' . ($u['role'] === 'admin' ? '1=1' : 'teacher_id = ' . (int)$u['id']) . ' ORDER BY title'); ?>
      <div class="field"><label for="ex-cat">Đưa vào kho đề của khóa học</label>
        <select id="ex-cat" name="cat"><option value="">Không — đề giao riêng cho lớp</option><?php foreach (EXAM_CATS as $c => $lbl): ?><option value="<?= e($c) ?>"<?= ($e['cat'] ?? '') === $c ? ' selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?></select>
        <select name="course_id" class="mt-1" aria-label="Khóa học"><option value="">— Chọn khóa học —</option><?php foreach ($myCourses as $mc): ?><option value="<?= (int)$mc['id'] ?>"<?= (int)($e['course_id'] ?? 0) === (int)$mc['id'] ? ' selected' : '' ?>><?= e($mc['title']) ?></option><?php endforeach; ?></select>
        <label class="check mt-1"><input type="checkbox" name="free" value="1"<?= !empty($e['free']) ? ' checked' : '' ?>> Cho làm thử miễn phí (không cần mua khóa)</label>
        <span class="hint">Đề trong kho đề hiện ở trang khóa học và mục Luyện đề, xếp theo loại: thường xuyên, giữa kì, cuối kì, đề thi. Khóa có thu phí thì học sinh phải đăng ký mới làm được (trừ đề làm thử).</span></div>
      <?php endif; ?>
      <div class="contest-opts" data-show-for="kind:contest">
        <div class="field"><label for="max_violations">Số lần rời trang tối đa</label><input id="max_violations" type="number" name="max_violations" min="0" max="50" value="<?= (int)$e['max_violations'] ?>" style="max-width:120px"><span class="hint">Vượt quá thì bài tự nộp. 0 = chỉ ghi nhận, không tự nộp.</span></div>
        <label class="switch"><input type="checkbox" name="require_fullscreen" value="1"<?= $e['require_fullscreen'] ? ' checked' : '' ?>><span class="track"></span><span><b>Bắt buộc toàn màn hình</b><br><span class="small muted">Thoát toàn màn hình tính là một lần rời trang.</span></span></label>
        <label class="switch"><input type="checkbox" name="block_copy" value="1"<?= $e['block_copy'] ? ' checked' : '' ?>><span class="track"></span><span><b>Chặn sao chép / dán</b><br><span class="small muted">Không cho copy đề, không dán code từ ngoài vào.</span></span></label>
      </div>
      <div class="form-row">
        <div class="field"><label for="subject_id">Môn</label><select id="subject_id" name="subject_id"><?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"<?= (int)$e['subject_id'] === (int)$s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="grade_id">Khối</label><select id="grade_id" name="grade_id"><option value="">Mọi khối</option><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"<?= (int)$e['grade_id'] === (int)$g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?></option><?php endforeach; ?></select></div>
      </div>
      <div class="form-row">
        <div class="field"><label for="time_limit_min">Thời gian (phút)</label><input id="time_limit_min" type="number" name="time_limit_min" min="0" max="300" value="<?= (int)$e['time_limit_min'] ?>"><span class="hint">0 = không giới hạn</span></div>
        <div class="field"><label for="draw_count">Số câu mỗi lần làm</label><input id="draw_count" type="number" name="draw_count" min="0" max="200" value="<?= (int)$e['draw_count'] ?>"><span class="hint">0 = làm tất cả câu đã chọn</span></div>
      </div>
      <div class="form-row">
        <div class="field"><label for="max_attempts">Số lượt được làm</label><input id="max_attempts" type="number" name="max_attempts" min="0" max="50" value="<?= (int)$e['max_attempts'] ?>"><span class="hint">0 = không giới hạn</span></div>
        <div class="field"><label for="show_answers">Đáp án & lời giải</label><select id="show_answers" name="show_answers"><?php foreach (['submit' => 'Xem ngay khi nộp', 'close' => 'Sau khi đóng đề', 'never' => 'Không công bố'] as $k => $lbl): ?><option value="<?= $k ?>"<?= $e['show_answers'] === $k ? ' selected' : '' ?>><?= $lbl ?></option><?php endforeach; ?></select></div>
      </div>
      <label class="switch"><input type="checkbox" name="shuffle" value="1"<?= $e['shuffle'] ? ' checked' : '' ?>><span class="track"></span><span><b>Trộn câu và phương án</b><br><span class="small muted">Mỗi học sinh một đề khác thứ tự, câu dễ trước.</span></span></label>
      <label class="switch"><input type="checkbox" name="weighted" value="1"<?= $e['weighted'] ? ' checked' : '' ?>><span class="track"></span><span><b>Câu khó nhiều điểm hơn</b><br><span class="small muted">Dễ 1 · Vừa 1,5 · Khó 2. Tắt: mọi câu bằng điểm.</span></span></label>
      <div class="sep"></div>
      <h3 class="card-title" style="font-size:15px">Thời gian mở đề</h3>
      <div class="form-row">
        <div class="field"><label for="open_at">Mở lúc</label><input id="open_at" type="datetime-local" name="open_at" value="<?= e($dt($e['open_at'])) ?>"></div>
        <div class="field"><label for="close_at">Đóng lúc</label><input id="close_at" type="datetime-local" name="close_at" value="<?= e($dt($e['close_at'])) ?>"></div>
      </div>
      <span class="hint" style="margin-top:-6px">Để trống = mở ngay / không hạn chót. Bài đang làm tự nộp khi tới giờ đóng.</span>
      <div class="sep"></div>
      <div class="field"><span class="label">Giao cho</span>
        <div class="segmented" data-aud><label><input type="radio" name="audience" value="grade"<?= $e['audience'] === 'grade' ? ' checked' : '' ?>><span><?= icon('layers') ?>Cả khối</span></label><label><input type="radio" name="audience" value="classes"<?= $e['audience'] === 'classes' ? ' checked' : '' ?>><span><?= icon('users') ?>Lớp chọn</span></label></div></div>
      <div class="class-picks" data-show-for="audience:classes">
        <?php if (!$myClasses): ?><p class="small muted">Bạn chưa có lớp nào.</p><?php endif; ?>
        <?php foreach ($myClasses as $c): ?><label class="check"><input type="checkbox" name="class_ids[]" value="<?= (int)$c['id'] ?>"<?= in_array((int)$c['id'], $assigned, true) ? ' checked' : '' ?>><span><?= e($c['name']) ?> <small class="muted"><?= (int)$c['n'] ?> HS</small></span></label><?php endforeach; ?>
      </div>
      <div class="field"><span class="label">Trạng thái</span><div class="segmented"><label><input type="radio" name="status" value="published"<?= $e['status'] === 'published' ? ' checked' : '' ?>><span><?= icon('check-circle') ?>Giao cho học sinh</span></label><label><input type="radio" name="status" value="draft"<?= $e['status'] === 'draft' ? ' checked' : '' ?>><span><?= icon('eye-off') ?>Nháp</span></label></div></div>
      <button class="btn btn-primary btn-block" type="submit"><?= icon('check') ?>Lưu đề</button>
    </section>
    <div class="card card-pad" data-anim><button class="btn btn-ghost btn-block" type="submit" form="del-exam" style="color:var(--red-600)"><?= icon('trash') ?>Xóa đề</button></div>
  </aside>
</form>
<form method="post" id="del-exam" data-confirm="Xóa đề <?= e($e['title']) ?> cùng toàn bộ bài làm?" data-danger hidden><?= csrf_field() ?><input type="hidden" name="action" value="delete"></form>
<?= math_dialogs() ?>

<?php elseif ($tab === 'monitor'):
$aud = $audience();
$qn = (int)$e['draw_count'] ?: (int)val('SELECT COUNT(*) FROM exam_questions WHERE exam_id = ?', [$id]);
$live = [];
foreach (rows('SELECT * FROM exam_attempts WHERE exam_id = ? ORDER BY id', [$id]) as $a) $live[(int)$a['user_id']] = $a;
$cnt = ['wait' => 0, 'doing' => 0, 'done' => 0, 'viol' => 0];
$rowsM = [];
foreach ($aud as $s) {
    $a = $live[(int)$s['id']] ?? null;
    $st = !$a ? 'wait' : ($a['submitted_at'] ? 'done' : 'doing');
    $cnt[$st]++;
    if ($a && (int)$a['violations']) $cnt['viol']++;
    $answered = $a ? count(json_decode((string)$a['answers'], true) ?: []) : 0;
    $online = $a && !$a['submitted_at'] && $a['last_seen'] && strtotime($a['last_seen']) > time() - 75;
    $rowsM[] = ['s' => $s, 'a' => $a, 'st' => $st, 'answered' => $answered, 'online' => $online];
}
usort($rowsM, fn($x, $y) => [['doing' => 0, 'wait' => 1, 'done' => 2][$x['st']], -(int)($x['a']['violations'] ?? 0), $x['s']['name']] <=> [['doing' => 0, 'wait' => 1, 'done' => 2][$y['st']], -(int)($y['a']['violations'] ?? 0), $y['s']['name']]);
$evLabel = ['tab' => 'Chuyển tab', 'blur' => 'Rời cửa sổ', 'fullscreen' => 'Thoát toàn màn hình', 'auto_submit' => 'Bị nộp tự động'];
?>
<?php if ($state === 'open'): ?><meta http-equiv="refresh" content="20"><?php endif; ?>
<div class="grid g-4">
  <div class="card stat" data-anim><span class="stat-ic"><?= icon('users') ?></span><div><div class="stat-label">Chưa vào phòng</div><div class="stat-value"><?= $cnt['wait'] ?></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic green"><?= icon('pen') ?></span><div><div class="stat-label">Đang làm bài</div><div class="stat-value"><?= $cnt['doing'] ?></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic amber"><?= icon('check-circle') ?></span><div><div class="stat-label">Đã nộp</div><div class="stat-value"><?= $cnt['done'] ?></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic red"><?= icon('shield') ?></span><div><div class="stat-label">Có rời trang</div><div class="stat-value"><?= $cnt['viol'] ?></div></div></div>
</div>
<section class="card mt-3" data-anim>
  <div class="card-head"><div><h2 class="card-title" style="margin:0">Theo dõi trực tiếp</h2><span class="small muted"><?= $state === 'open' ? 'Tự cập nhật mỗi 20 giây · ' : '' ?>Đóng phòng: <?= $e['close_at'] ? e(vn_date($e['close_at'], true)) : 'không giới hạn' ?> · rời trang tối đa <?= (int)$e['max_violations'] ?: 'không giới hạn' ?> lần</span></div><span class="live-dot<?= $state === 'open' ? ' on' : '' ?>"><?= $state === 'open' ? 'Đang diễn ra' : ($state === 'upcoming' ? 'Chưa mở' : 'Đã đóng') ?></span></div>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Thí sinh</th><th>Trạng thái</th><th class="text-center">Đã làm</th><th class="text-center">Rời trang</th><th>Nhật ký</th><th class="text-center">Điểm</th></tr></thead>
    <tbody>
    <?php foreach ($rowsM as $r): $a = $r['a']; $ev = $a ? (json_decode((string)$a['events'], true) ?: []) : []; ?>
      <tr class="<?= $a && (int)$a['violations'] ? 'viol' : '' ?>">
        <td><span class="person"><?= avatar($r['s'], 'sm') ?><span><b><?= e($r['s']['name']) ?></b><small><?= $a ? 'Vào lúc ' . e(date('H:i', strtotime($a['started_at']))) : '' ?></small></span></span></td>
        <td><?= ['wait' => '<span class="badge">Chưa vào</span>', 'doing' => '<span class="badge b-green b-dot">' . ($r['online'] ? 'Đang làm' : 'Đang làm · mất kết nối?') . '</span>', 'done' => '<span class="badge b-blue">' . icon('check') . 'Đã nộp ' . ($a ? e(date('H:i', strtotime($a['submitted_at']))) : '') . '</span>'][$r['st']] ?></td>
        <td class="text-center" style="min-width:110px"><?php if ($a): ?><b><?= $r['answered'] ?></b><span class="muted">/<?= $qn ?></span><div class="progress mt-1"><span style="--w:<?= $qn ? (int)round($r['answered'] * 100 / $qn) : 0 ?>%"></span></div><?php else: ?><span class="muted">—</span><?php endif; ?></td>
        <td class="text-center"><?= $a && (int)$a['violations'] ? '<span class="badge b-red">' . (int)$a['violations'] . ' lần</span>' : '<span class="muted">0</span>' ?></td>
        <td class="small muted"><?= $ev ? e(implode(' · ', array_map(fn($x) => ($x['t'] ?? '') . ' ' . ($evLabel[$x['type'] ?? ''] ?? ''), array_slice($ev, -3)))) : '' ?></td>
        <td class="text-center"><?= $a && $a['submitted_at'] ? '<a href="' . e(url('exam', ['attempt' => $a['id']])) . '" class="score-pill ' . score10_class((float)$a['percent'] / 10) . '">' . score10($a['percent']) . '</a>' : '<span class="muted">—</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$rowsM): ?><tr><td colspan="6" class="muted small">Chưa giao phòng thi cho học sinh nào.</td></tr><?php endif; ?>
    </tbody>
  </table></div>
</section>

<?php else:
$aud = $audience();
$doneIds = array_flip(array_map('intval', array_column($ranking, 'user_id')));
$notDone = array_values(array_filter($aud, fn($s) => !isset($doneIds[(int)$s['id']])));
$avg = $ranking ? array_sum(array_column($ranking, 'percent')) / count($ranking) : null;
$bands = ['8 – 10' => 0, '6,5 – 8' => 0, '5 – 6,5' => 0, 'Dưới 5' => 0];
foreach ($ranking as $r) { $s = $r['percent'] / 10; $bands[$s >= 8 ? '8 – 10' : ($s >= 6.5 ? '6,5 – 8' : ($s >= 5 ? '5 – 6,5' : 'Dưới 5'))]++; }
$bandCls = ['8 – 10' => 'sc-gioi', '6,5 – 8' => 'sc-kha', '5 – 6,5' => 'sc-tb', 'Dưới 5' => 'sc-yeu'];
$qstats = exam_question_stats($id);
$maxBand = max(1, max($bands));
?>
<div class="grid g-4">
  <div class="card stat" data-anim><span class="stat-ic"><?= icon('users') ?></span><div><div class="stat-label">Đã làm</div><div class="stat-value"><span data-count="<?= count($ranking) ?>">0</span><?= $aud ? '<small class="muted">/' . count($aud) . '</small>' : '' ?></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic amber"><?= icon('target') ?></span><div><div class="stat-label">Điểm trung bình</div><div class="stat-value"><?= $avg !== null ? score10($avg) : '—' ?></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic green"><?= icon('trophy') ?></span><div><div class="stat-label">Cao nhất</div><div class="stat-value"><?= $ranking ? score10($ranking[0]['percent']) : '—' ?></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic red"><?= icon('check-circle') ?></span><div><div class="stat-label">Đạt từ 5 điểm</div><div class="stat-value"><?= $ranking ? (int)round(($bands['8 – 10'] + $bands['6,5 – 8'] + $bands['5 – 6,5']) * 100 / count($ranking)) . '%' : '—' ?></div></div></div>
</div>

<?php if (!$ranking): ?>
  <div class="card mt-3"><?= empty_state('users', 'Chưa có học sinh nộp bài', $e['status'] === 'published' ? 'Học sinh thấy đề ở mục "Luyện đề & thi thử".' : 'Đề đang là nháp. Giao đề cho học sinh ở tab "Đề & cài đặt".') ?></div>
<?php else: ?>
<div class="grid g-main mt-3">
  <section class="card" data-anim>
    <div class="card-head"><h2 class="card-title" style="margin:0">Bảng điểm</h2><a class="btn btn-sm btn-outline" href="<?= e(url_q($self) . 'tab=results&export=csv') ?>"><?= icon('download') ?>Tải Excel (CSV)</a></div>
    <div class="table-wrap"><table class="table">
      <thead><tr><th class="text-center" style="width:52px">Hạng</th><th>Học sinh</th><th class="text-center">Điểm</th><th class="text-center">Thời gian</th><th class="text-center">Lượt</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($ranking as $r): $t = $tries[(int)$r['user_id']] ?? []; ?>
        <tr>
          <td class="text-center"><span class="rk<?= $r['rank'] <= 3 ? ' medal-' . $r['rank'] : '' ?>"><?= (int)$r['rank'] ?></span></td>
          <td><span class="person"><?= avatar($r, 'sm') ?><span><b><?= e($r['name']) ?></b><small><?= e($classOf[(int)$r['user_id']] ?? '') ?> · <?= e(vn_date($t['last_at'] ?? $r['submitted_at'], true)) ?></small></span></span></td>
          <td class="text-center"><b class="score-pill <?= score10_class((float)$r['percent'] / 10) ?>"><?= score10($r['percent']) ?></b><?php if (!empty($t['review'])): ?> <span class="badge b-amber" title="Có câu tự luận chờ chấm"><?= icon('pen') ?></span><?php endif; ?></td>
          <td class="text-center small nowrap" title="<?= e(exam_duration_label((int)$r['duration_sec'])) ?>"><?= sprintf('%d:%02d', intdiv((int)$r['duration_sec'], 60), (int)$r['duration_sec'] % 60) ?></td>
          <td class="text-center small"><?= (int)($t['n'] ?? 1) ?></td>
          <td class="text-right nowrap"><a class="btn btn-sm btn-icon btn-ghost" href="<?= e(url('exam', ['attempt' => $r['attempt_id']])) ?>" title="Xem bài làm tốt nhất"><?= icon('eye') ?></a>
            <button class="btn btn-sm btn-icon btn-ghost" type="submit" form="reset-<?= (int)$r['user_id'] ?>" title="Xóa bài làm, cho làm lại"><?= icon('rotate') ?></button></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php foreach ($ranking as $r): ?><form method="post" id="reset-<?= (int)$r['user_id'] ?>" data-confirm="Xóa mọi bài làm của <?= e($r['name']) ?> để em làm lại?" data-danger hidden><?= csrf_field() ?><input type="hidden" name="action" value="reset"><input type="hidden" name="sid" value="<?= (int)$r['user_id'] ?>"></form><?php endforeach; ?>
  </section>
  <aside class="stack">
    <section class="card card-pad" data-anim>
      <h2 class="card-title">Phổ điểm</h2>
      <div class="bands mt-2">
        <?php foreach ($bands as $k => $n): ?><div class="band"><span class="small"><?= $k ?></span><div class="progress lg <?= $bandCls[$k] ?>"><span style="--w:<?= (int)round($n * 100 / $maxBand) ?>%"></span></div><b><?= $n ?></b></div><?php endforeach; ?>
      </div>
    </section>
    <?php if ($notDone): ?>
      <section class="card" data-anim>
        <div class="card-head"><h2 class="card-title" style="margin:0">Chưa làm · <?= count($notDone) ?></h2></div>
        <div class="card-body chips-wrap"><?php foreach (array_slice($notDone, 0, 40) as $s): ?><span class="person-chip"><?= avatar($s, 'sm') ?><?= e($s['name']) ?></span><?php endforeach; ?><?= count($notDone) > 40 ? '<span class="small muted">và ' . (count($notDone) - 40) . ' em khác</span>' : '' ?></div>
      </section>
    <?php endif; ?>
  </aside>
</div>

<section class="card mt-3" data-anim>
  <div class="card-head"><div><h2 class="card-title" style="margin:0">Phân tích từng câu</h2><span class="small muted">Sắp theo tỉ lệ làm đúng, câu khó nhất với học sinh ở trên. Nên giảng lại các câu dưới 50%.</span></div></div>
  <div class="list">
    <?php foreach ($qstats as $i => $s): $q = $s['q']; ?>
      <div class="list-item qstat">
        <span class="qstat-pct <?= $s['pct'] >= 80 ? 'sc-gioi' : ($s['pct'] >= 65 ? 'sc-kha' : ($s['pct'] >= 50 ? 'sc-tb' : 'sc-yeu')) ?>"><b><?= $s['pct'] ?>%</b><small>đúng</small></span>
        <span class="meta"><span class="qstat-text"><?= rich_text(mb_strimwidth(preg_replace('/\[\[graph.*?\]\]/su', '(đồ thị)', $q['content']), 0, 200, '…'), true) ?></span>
          <small class="row" style="gap:6px;margin-top:4px"><?= difficulty_badge($q['difficulty']) ?><?php if ($q['topic']): ?><span class="badge b-blue"><?= e($q['topic']) ?></span><?php endif; ?><span class="muted"><?= $s['n'] ?> lượt làm</span></small></span>
        <a class="btn btn-sm btn-ghost btn-icon" href="<?= e(url('t_question', ['id' => $q['id']])) ?>" title="Sửa câu hỏi"><?= icon('edit') ?></a>
      </div>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>
<?php endif; ?>
<?php app_end();
