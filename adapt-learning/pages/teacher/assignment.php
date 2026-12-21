<?php
/** Giáo viên: soạn bài tập về nhà, xem bài nộp của cả lớp, chấm điểm (AI gợi ý), trả bài yêu cầu làm lại */
$u = require_role('teacher', 'admin');
$a = row('SELECT a.*, cl.name class_name, cl.teacher_id class_teacher, cl.subject_id class_subject, s.name subject_name FROM assignments a JOIN classes cl ON cl.id = a.class_id LEFT JOIN subjects s ON s.id = cl.subject_id WHERE a.id = ?', [input_int('id')]);
if (!$a || !hw_teacher_owns($a, $u)) { http_response_code(404); render_error(404, 'Bài tập không tồn tại hoặc bạn không có quyền.'); return; }
$id = (int)$a['id'];
$self = url('t_assignment', ['id' => $id]);
$students = rows('SELECT us.id, us.name, us.avatar_color, us.email FROM class_students cs JOIN users us ON us.id = cs.student_id WHERE cs.class_id = ? ORDER BY us.name', [$a['class_id']]);
$subs = [];
foreach (rows('SELECT * FROM assignment_submissions WHERE assignment_id = ?', [$id]) as $s) $subs[(int)$s['student_id']] = $s;

if (is_post()) {
    verify_csrf();
    $action = input('action');
    if ($action === 'save') {
        $tfiles = hw_files($a['files']);
        $keep = array_map('intval', (array)($_POST['keep'] ?? []));
        $kept = []; $drop = [];
        foreach ($tfiles as $i => $f) { if (in_array($i, $keep, true)) $kept[] = $f; else $drop[] = $f; }
        try { foreach (hw_uploaded_files() as $f) { if (count($kept) >= 10) break; $kept[] = hw_store_file($f); } }
        catch (RuntimeException $ex) { flash('error', $ex->getMessage()); redirect(url_q($self) . 'tab=edit'); }
        foreach ($drop as $f) hw_delete_file($f);
        $myClasses = array_map('intval', array_column(rows("SELECT id FROM classes WHERE status = 'active'" . ($u['role'] === 'admin' ? '' : ' AND teacher_id = ' . (int)$u['id'])), 'id'));
        $cid = in_array(input_int('class_id'), $myClasses, true) ? input_int('class_id') : (int)$a['class_id'];
        $status = input('status') === 'published' ? 'published' : 'draft';
        $pcfg = isset($_POST['p_on']) ? hw_practice_cfg_from_input($_POST, $u['role'] === 'admin' ? null : (int)$u['id']) : null;
        if ($pcfg && !$pcfg['topics']) { if ($status === 'published') flash('error', 'Chọn ít nhất một chủ đề cho phần luyện tập.'); $status = 'draft'; }
        elseif ($pcfg && !($nq = count(hw_practice_pool($pcfg)))) { flash('error', 'Ngân hàng chưa có câu chấm tự động khớp lựa chọn luyện tập.'); $status = 'draft'; }
        elseif ($pcfg && $nq < $pcfg['n']) flash('info', "Ngân hàng chỉ có $nq câu khớp lựa chọn, mỗi lượt học sinh sẽ làm $nq câu.");
        if ($status === 'published' && !$pcfg && trim((string)($_POST['instructions'] ?? '')) === '' && !$kept) { flash('error', 'Hãy viết đề bài hoặc đính kèm tài liệu trước khi giao.'); $status = 'draft'; }
        update('assignments', ['title' => mb_substr(input('title'), 0, 160) ?: $a['title'], 'class_id' => $cid, 'instructions' => (string)($_POST['instructions'] ?? ''), 'rubric' => mb_substr((string)($_POST['rubric'] ?? ''), 0, 5000),
            'files' => json_encode($kept, JSON_UNESCAPED_UNICODE), 'submit_type' => in_array(input('submit_type'), ['both', 'file', 'text'], true) ? input('submit_type') : 'both',
            'due_at' => input('due_at') ? date('Y-m-d H:i:s', strtotime(input('due_at'))) : null, 'allow_late' => isset($_POST['allow_late']) ? 1 : 0,
            'max_score' => max(1, min(100, (float)str_replace(',', '.', input('max_score', '10')))), 'status' => $status, 'ai_check' => isset($_POST['ai_check']) ? 1 : 0,
            'practice_cfg' => $pcfg ? json_encode($pcfg, JSON_UNESCAPED_UNICODE) : null], 'id = ?', [$id]);
        if ($status === 'published' && $a['status'] !== 'published') {
            $sids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$cid]), 'student_id'));
            $due = input('due_at') ? ' Hạn nộp ' . vn_date(date('Y-m-d H:i:s', strtotime(input('due_at'))), true) . '.' : '';
            notify($sids, 'Bài tập mới: ' . (input('title') ?: $a['title']), 'Lớp ' . $a['class_name'] . '.' . $due, url('assignment', ['id' => $id]), 'info');
            flash('success', 'Đã giao bài cho ' . count($sids) . ' học sinh và gửi thông báo.');
            redirect($self);
        }
        flash('success', 'Đã lưu bài tập' . ($status === 'draft' ? ' (nháp, học sinh chưa thấy).' : '.'));
        redirect(url_q($self) . 'tab=edit');
    }
    if ($action === 'ai_review') {
        $sub = row('SELECT * FROM assignment_submissions WHERE id = ? AND assignment_id = ?', [input_int('sub'), $id]);
        if (!$sub) json_out(['ok' => false, 'error' => 'Không tìm thấy bài nộp.'], 404);
        if (!ai_ready()) json_out(['ok' => false, 'error' => ai_off_message($u)]);
        try {
            $r = hw_ai_review($a, $sub);
            q('UPDATE assignment_submissions SET ai_feedback = ?, ai_marks = ? WHERE id = ?', [json_encode(['score' => $r['score'], 'feedback' => $r['feedback'], 'readable' => $r['readable']], JSON_UNESCAPED_UNICODE), json_encode($r + ['shared' => 0], JSON_UNESCAPED_UNICODE), $sub['id']]);
            json_out(['ok' => true, 'score' => $r['score'], 'feedback' => $r['feedback'], 'readable' => $r['readable'], 'marks' => count($r['marks']), 'reload' => (bool)$r['marks']]);
        } catch (RuntimeException $ex) { json_out(['ok' => false, 'error' => $ex->getMessage()]); }
    }
    if ($action === 'grade') {
        $sub = row('SELECT * FROM assignment_submissions WHERE id = ? AND assignment_id = ?', [input_int('sub'), $id]);
        if (!$sub) { flash('error', 'Không tìm thấy bài nộp.'); redirect($self); }
        $mode = input('mode') === 'returned' ? 'returned' : 'graded';
        $score = input('score') === '' ? null : round(max(0, min((float)$a['max_score'], (float)str_replace(',', '.', input('score')))) * 4) / 4;
        if ($mode === 'graded' && $score === null) { flash('error', 'Hãy nhập điểm.'); redirect(url_q($self) . 'sub=' . $sub['student_id']); }
        update('assignment_submissions', ['status' => $mode, 'score' => $mode === 'graded' ? $score : null, 'feedback' => mb_substr(input('feedback'), 0, 5000), 'graded_by' => $u['id'], 'graded_at' => date('Y-m-d H:i:s')], 'id = ?', [$sub['id']]);
        if ($am = json_decode((string)$sub['ai_marks'], true)) {
            $keep = array_map('intval', (array)($_POST['ann_keep'] ?? []));
            $am['hide'] = array_values(array_diff(array_keys((array)$am['marks']), $keep));
            $am['shared'] = $am['share_pref'] = isset($_POST['share_marks']) ? 1 : 0;
            q('UPDATE assignment_submissions SET ai_marks = ? WHERE id = ?', [json_encode($am, JSON_UNESCAPED_UNICODE), $sub['id']]);
        }
        $link = url('assignment', ['id' => $id]);
        notify([(int)$sub['student_id']], $mode === 'graded' ? 'Bài tập đã được chấm: ' . hw_score($score) . '/' . hw_score($a['max_score']) : 'Thầy cô yêu cầu em làm lại bài', $a['title'], $link, $mode === 'graded' ? 'success' : 'info');
        if ($mode === 'graded') {
            $pids = array_map('intval', array_column(rows('SELECT parent_id FROM parent_links WHERE student_id = ?', [$sub['student_id']]), 'parent_id'));
            $name = (string)val('SELECT name FROM users WHERE id = ?', [$sub['student_id']]);
            if ($pids) notify($pids, $name . ' được ' . hw_score($score) . '/' . hw_score($a['max_score']) . ' điểm bài tập', $a['title'], url('p_child', ['id' => $sub['student_id']]), 'success');
        }
        // Chuyển sang bài tiếp theo đang chờ chấm
        $next = row("SELECT s.student_id FROM assignment_submissions s JOIN users us ON us.id = s.student_id WHERE s.assignment_id = ? AND s.status = 'submitted' AND s.id <> ? ORDER BY us.name LIMIT 1", [$id, $sub['id']]);
        flash('success', ($mode === 'graded' ? 'Đã lưu điểm.' : 'Đã trả bài, học sinh sẽ làm lại.') . ($next ? ' Chuyển sang bài tiếp theo.' : ' Đã chấm hết bài nộp.'));
        redirect($next ? url_q($self) . 'sub=' . $next['student_id'] : $self);
    }
    if ($action === 'remind') {
        $miss = array_values(array_filter(array_map('intval', array_column($students, 'id')), fn($sid) => !isset($subs[$sid])));
        notify($miss, '⏰ Nhắc nộp bài: ' . $a['title'], $a['due_at'] ? 'Hạn nộp ' . vn_date($a['due_at'], true) . '.' : 'Thầy cô đang chờ bài của em.', url('assignment', ['id' => $id]), 'info');
        foreach ($miss as $sid) mail_user($sid, 'Nhắc nộp bài tập: ' . $a['title'], 'Thầy cô đang chờ bài của em', '<p>Em chưa nộp bài <b>' . e($a['title']) . '</b>' . ($a['due_at'] ? ' (hạn ' . e(vn_date($a['due_at'], true)) . ')' : '') . '.</p>', 'Nộp bài', url('assignment', ['id' => $id]));
        flash('success', 'Đã nhắc ' . count($miss) . ' học sinh chưa nộp.');
        redirect($self);
    }
    if ($action === 'delete') {
        foreach (rows('SELECT files FROM assignment_submissions WHERE assignment_id = ?', [$id]) as $s) foreach (hw_files($s['files']) as $f) hw_delete_file($f);
        foreach (hw_files($a['files']) as $f) hw_delete_file($f);
        q('DELETE FROM assignments WHERE id = ?', [$id]);
        q("DELETE FROM xp_events WHERE kind = 'hw' AND ref_id = ?", [$id]);
        flash('success', 'Đã xóa bài tập.');
        redirect(url('t_assignments'));
    }
    redirect($self);
}

$tab = input('tab') === 'edit' || $a['status'] === 'draft' && !input('tab') ? 'edit' : 'subs';
$sel = input_int('sub');
app_start($a['title'], 't_assignments');
page_head($a['title'], e($a['class_name']) . ' · ' . ($a['status'] === 'draft' ? '<span class="badge b-dot">Nháp</span>' : ($a['due_at'] ? 'Hạn nộp ' . e(vn_date($a['due_at'], true)) . ' · ' . e(hw_due_label($a['due_at'])) : 'Không có hạn nộp')), '',
    crumbs(['Bài tập về nhà' => url('t_assignments'), $a['title'] => null]));
?>
<div class="tabs">
  <a class="tab<?= $tab === 'subs' ? ' active' : '' ?>" href="<?= e(url_q($self) . 'tab=subs') ?>"><?= icon('pen') ?>Bài nộp <span class="badge"><?= count($subs) ?>/<?= count($students) ?></span></a>
  <a class="tab<?= $tab === 'edit' ? ' active' : '' ?>" href="<?= e(url_q($self) . 'tab=edit') ?>"><?= icon('settings') ?>Đề bài & cài đặt</a>
</div>

<?php if ($tab === 'edit'):
$tfiles = hw_files($a['files']);
$myClasses = rows("SELECT id, name FROM classes WHERE status = 'active'" . ($u['role'] === 'admin' ? '' : ' AND teacher_id = ' . (int)$u['id']) . ' ORDER BY name');
?>
<form method="post" enctype="multipart/form-data" class="grid g-main" novalidate data-upload-url="<?= e(url('t_upload_image')) ?>">
  <?= csrf_field() ?><input type="hidden" name="action" value="save">
  <div class="stack">
    <section class="card card-pad form" data-anim>
      <div class="field"><label for="title">Tên bài tập</label><input id="title" type="text" name="title" value="<?= e($a['title']) ?>" maxlength="160" required></div>
      <div class="field"><label for="instructions">Đề bài</label><?= math_toolbar() ?><textarea id="instructions" name="instructions" data-math style="min-height:220px" placeholder="Viết đề bài, gõ công thức bằng thanh công cụ, chèn đồ thị hoặc ảnh…"><?= e((string)$a['instructions']) ?></textarea>
        <div class="card-pad live-preview reading" data-live-preview="instructions" hidden></div></div>
      <div class="field"><label for="rubric">Đáp án / tiêu chí chấm <span class="muted">(chỉ giáo viên thấy, AI dùng để gợi ý điểm)</span></label><textarea id="rubric" name="rubric" style="min-height:110px" placeholder="VD: Bài 1 (4 điểm): lập hệ đúng 2đ, giải đúng 2đ…"><?= e((string)$a['rubric']) ?></textarea></div>
      <?php $pcRaw = json_decode((string)($a['practice_cfg'] ?? ''), true);
            $pc = (is_array($pcRaw) ? $pcRaw : []) + ['subject_id' => $a['class_subject'] ?? null, 'grade_id' => null, 'topics' => [], 'diff' => [], 'cog' => [], 'n' => 10];
            $psubjects = rows('SELECT id, name FROM subjects ORDER BY sort_order, name'); $pgrades = rows('SELECT id, name FROM grades ORDER BY sort_order');
            $ptopics = rows("SELECT q.topic, COUNT(*) n FROM questions q WHERE q.type IN ('single','multiple','truefalse','short') AND q.topic IS NOT NULL AND q.topic <> ''" . ($pc['subject_id'] ? ' AND q.subject_id = ' . (int)$pc['subject_id'] : '') . ($pc['grade_id'] ? ' AND q.grade_id = ' . (int)$pc['grade_id'] : '') . ' AND ' . hw_owner_sql($u['role'] === 'admin' ? null : (int)$u['id']) . ' GROUP BY q.topic ORDER BY q.topic LIMIT 300'); ?>
      <details class="hw-practice"<?= is_array($pcRaw) ? ' open' : '' ?>>
        <summary><label class="switch" onclick="event.stopPropagation()"><input type="checkbox" name="p_on" value="1"<?= is_array($pcRaw) ? ' checked' : '' ?> onchange="this.closest('details').open = this.checked"><span class="track"></span><span><b>Giao luyện chủ điểm từ ngân hàng câu hỏi</b><br><span class="small muted">Mỗi học sinh được bốc ngẫu nhiên câu theo chủ đề, làm và chấm tự động, lấy điểm cao nhất.</span></span></label></summary>
        <div class="form-row mt-2">
          <div class="field"><label for="p_subject">Môn</label><select id="p_subject" name="p_subject"><option value="">Mọi môn</option><?php foreach ($psubjects as $s): ?><option value="<?= (int)$s['id'] ?>"<?= (int)$pc['subject_id'] === (int)$s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="p_grade">Khối</label><select id="p_grade" name="p_grade"><option value="">Mọi khối</option><?php foreach ($pgrades as $g): ?><option value="<?= (int)$g['id'] ?>"<?= (int)$pc['grade_id'] === (int)$g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?></option><?php endforeach; ?></select></div>
          <div class="field" style="max-width:110px"><label for="p_n">Số câu</label><select id="p_n" name="p_n"><?php foreach ([5, 10, 15, 20, 30, 40, 50] as $n): ?><option<?= (int)$pc['n'] === $n ? ' selected' : '' ?>><?= $n ?></option><?php endforeach; ?></select></div>
        </div>
        <div class="field"><span class="label">Chủ đề <span class="muted">(đổi môn/khối rồi bấm Lưu để tải lại danh sách)</span></span>
          <?php if (!$ptopics): ?><div class="small muted">Chưa có câu hỏi chấm tự động có chủ đề cho môn/khối này.</div><?php endif; ?>
          <div class="drill-skills"><?php foreach ($ptopics as $t): ?><label class="drill-skill"><input type="checkbox" name="p_topics[]" value="<?= e($t['topic']) ?>"<?= in_array($t['topic'], $pc['topics'], true) ? ' checked' : '' ?>><span class="meta"><b><?= e($t['topic']) ?></b><small><?= (int)$t['n'] ?> câu</small></span></label><?php endforeach; ?></div></div>
        <div class="field"><span class="label">Độ khó</span><div class="chk-chips"><?php foreach (['easy', 'medium', 'hard'] as $d): ?><label><input type="checkbox" name="p_diff[]" value="<?= $d ?>"<?= in_array($d, $pc['diff'], true) ? ' checked' : '' ?>><span><?= e(difficulty_label($d)) ?></span></label><?php endforeach; ?></div></div>
        <div class="field"><span class="label">Mức độ nhận thức</span><div class="chk-chips"><?php foreach (cog_levels() + ['none' => 'Chưa phân loại'] as $k => $lbl): ?><label><input type="checkbox" name="p_cog[]" value="<?= $k ?>"<?= in_array($k, $pc['cog'], true) ? ' checked' : '' ?>><span><?= e($lbl) ?></span></label><?php endforeach; ?></div><span class="hint">Không chọn = lấy tất cả.</span></div>
      </details>
      <div class="field"><span class="label">Tài liệu kèm theo (phiếu bài tập, ảnh, PDF…)</span>
        <?php if ($tfiles): ?><div class="hw-files"><?php foreach ($tfiles as $i => $f): ?><label class="hw-file"><input type="checkbox" name="keep[]" value="<?= $i ?>" checked><?= icon(hw_is_image($f) ? 'image' : 'paperclip') ?><span><b><?= e($f['name']) ?></b><small><?= hw_size_label((int)$f['size']) ?> · bỏ chọn để xóa</small></span></label><?php endforeach; ?></div><?php endif; ?>
        <label class="dropzone" style="padding:22px"><input type="file" name="files[]" multiple accept="image/*,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.zip,.mp3,.m4a"><?= icon('upload') ?><b>Thêm tệp đính kèm</b><span class="small">Tối đa 10 tệp</span><div class="file-chosen"></div></label></div>
    </section>
  </div>
  <aside class="stack">
    <section class="card card-pad form" data-anim>
      <h2 class="card-title">Cài đặt</h2>
      <div class="field"><label for="class_id">Lớp</label><select id="class_id" name="class_id"><?php foreach ($myClasses as $c): ?><option value="<?= (int)$c['id'] ?>"<?= (int)$c['id'] === (int)$a['class_id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="due_at">Hạn nộp</label><input id="due_at" type="datetime-local" name="due_at" value="<?= $a['due_at'] ? e(date('Y-m-d\TH:i', strtotime($a['due_at']))) : '' ?>"><span class="hint">Để trống = không có hạn. Học sinh được nhắc trước hạn 24 giờ.</span></div>
      <label class="switch"><input type="checkbox" name="allow_late" value="1"<?= $a['allow_late'] ? ' checked' : '' ?>><span class="track"></span><span><b>Nhận bài nộp muộn</b><br><span class="small muted">Bài nộp sau hạn được đánh dấu "Nộp muộn".</span></span></label>
      <label class="switch mt-1"><input type="checkbox" name="ai_check" value="1"<?= (int)($a['ai_check'] ?? 1) ? ' checked' : '' ?>><span class="track"></span><span><b>AI chấm thử & khoanh lỗi ngay khi nộp</b><br><span class="small muted">Học sinh chụp bài viết tay, AI đọc chữ, khoanh chỗ sai trên ảnh và giải thích. Điểm chính thức vẫn do bạn chấm.</span></span></label>
      <div class="form-row">
        <div class="field"><label for="submit_type">Cách nộp</label><select id="submit_type" name="submit_type"><?php foreach (['both' => 'Ảnh / tệp hoặc gõ', 'file' => 'Chỉ ảnh / tệp', 'text' => 'Chỉ gõ trực tiếp'] as $k => $lbl): ?><option value="<?= $k ?>"<?= $a['submit_type'] === $k ? ' selected' : '' ?>><?= $lbl ?></option><?php endforeach; ?></select></div>
        <div class="field" style="max-width:120px"><label for="max_score">Thang điểm</label><input id="max_score" type="number" name="max_score" min="1" max="100" step="0.5" value="<?= e(hw_score($a['max_score'])) ?>"></div>
      </div>
      <div class="field"><span class="label">Trạng thái</span><div class="segmented"><label><input type="radio" name="status" value="published"<?= $a['status'] === 'published' ? ' checked' : '' ?>><span><?= icon('send') ?>Giao cho lớp</span></label><label><input type="radio" name="status" value="draft"<?= $a['status'] === 'draft' ? ' checked' : '' ?>><span><?= icon('eye-off') ?>Nháp</span></label></div></div>
      <button class="btn btn-primary btn-block" type="submit"><?= icon('check') ?>Lưu bài tập</button>
    </section>
    <div class="card card-pad" data-anim><button class="btn btn-ghost btn-block" type="submit" form="del-hw" style="color:var(--red-600)"><?= icon('trash') ?>Xóa bài tập</button></div>
  </aside>
</form>
<form method="post" id="del-hw" data-confirm="Xóa bài tập này cùng mọi bài nộp của học sinh?" data-danger hidden><?= csrf_field() ?><input type="hidden" name="action" value="delete"></form>
<?= math_dialogs() ?>

<?php else:
$cnt = ['submitted' => 0, 'graded' => 0, 'returned' => 0, 'missing' => 0, 'late' => 0];
foreach ($students as $s) { $x = $subs[(int)$s['id']] ?? null; if ($x) { $cnt[$x['status']]++; if ($x['is_late']) $cnt['late']++; } else $cnt['missing']++; }
$cur = $sel ? ($subs[$sel] ?? null) : null;
$curStudent = null;
foreach ($students as $s) if ((int)$s['id'] === $sel) $curStudent = $s;
?>
<div class="grid g-4">
  <div class="card stat" data-anim><span class="stat-ic green"><?= icon('check-circle') ?></span><div><div class="stat-label">Đã nộp</div><div class="stat-value"><?= count($subs) ?><small class="muted">/<?= count($students) ?></small></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic amber"><?= icon('pen') ?></span><div><div class="stat-label">Chờ chấm</div><div class="stat-value" data-count="<?= $cnt['submitted'] ?>">0</div></div></div>
  <div class="card stat" data-anim><span class="stat-ic"><?= icon('clock') ?></span><div><div class="stat-label">Nộp muộn</div><div class="stat-value" data-count="<?= $cnt['late'] ?>">0</div></div></div>
  <div class="card stat" data-anim><span class="stat-ic red"><?= icon('x') ?></span><div><div class="stat-label">Chưa nộp</div><div class="stat-value" data-count="<?= $cnt['missing'] ?>">0</div></div></div>
</div>

<div class="grid hw-grade-grid mt-3">
  <section class="card hw-roster" data-anim>
    <div class="card-head"><h2 class="card-title" style="margin:0">Học sinh</h2>
      <?php if ($cnt['missing'] && $a['status'] === 'published'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="remind"><button class="btn btn-sm btn-ghost" type="submit" title="Gửi thông báo nhắc các em chưa nộp"><?= icon('bell') ?>Nhắc <?= $cnt['missing'] ?> em</button></form><?php endif; ?></div>
    <div class="list">
      <?php foreach ($students as $s): $x = $subs[(int)$s['id']] ?? null; $st = hw_status($a, $x); ?>
        <a class="list-item<?= (int)$s['id'] === $sel ? ' active' : '' ?>" href="<?= e(url_q($self) . 'sub=' . $s['id']) ?>">
          <?= avatar($s, 'sm') ?><span class="meta"><b class="ellipsis"><?= e($s['name']) ?></b><small><?= $x ? e(vn_date($x['submitted_at'], true)) : 'Chưa nộp' ?></small></span>
          <?= $x && $x['status'] === 'graded' ? '<b class="score-pill ' . score10_class((float)$x['score'] * 10 / max(1, (float)$a['max_score'])) . '">' . hw_score($x['score']) . '</b>' : hw_status_badge($st, $x) ?>
        </a>
      <?php endforeach; ?>
      <?php if (!$students): ?><p class="card-body small muted">Lớp chưa có học sinh.</p><?php endif; ?>
    </div>
  </section>

  <section class="stack">
    <?php if (!$curStudent): ?>
      <div class="card"><?= empty_state('pen', 'Chọn một học sinh để xem và chấm bài', $cnt['submitted'] ? 'Có ' . $cnt['submitted'] . ' bài đang chờ chấm. Sau khi lưu điểm, hệ thống tự chuyển sang bài tiếp theo.' : 'Danh sách bên trái cho biết em nào đã nộp, nộp muộn hay chưa nộp.') ?></div>
      <details class="card card-pad" data-anim><summary><b>Xem đề bài</b></summary><div class="reading mt-2"><?= render_text((string)$a['instructions']) ?></div></details>
    <?php elseif (!$cur): ?>
      <div class="card"><?= empty_state('clock', e($curStudent['name']) . ' chưa nộp bài', $a['due_at'] ? hw_due_label($a['due_at']) . '.' : '') ?></div>
    <?php else: $files = hw_files($cur['files']); $ai = json_decode((string)$cur['ai_feedback'], true); $am = json_decode((string)$cur['ai_marks'], true); $amFresh = $am && ($am['sub_at'] ?? '') === $cur['submitted_at']; ?>
      <article class="card" data-anim>
        <div class="card-head"><div class="row" style="flex-wrap:nowrap"><?= avatar($curStudent) ?><div><b><?= e($curStudent['name']) ?></b><div class="small muted">Nộp <?= e(vn_date($cur['submitted_at'], true)) ?><?= (int)$cur['times'] > 1 ? ' · nộp ' . (int)$cur['times'] . ' lần' : '' ?></div></div></div><?= hw_status_badge($cur['status'], $cur, $a) ?></div>
        <div class="card-body">
          <?php if ($amFresh && $am['marks']): ?>
            <?= hw_marks_view($cur, $am) ?>
            <p class="small muted mt-1"><?= icon('info', 'ic-xs') ?> <?= !empty($am['self']) ? 'Học sinh đã nhờ AI chấm thử nên em ấy đang thấy các đánh dấu này.' : 'Học sinh chỉ thấy các đánh dấu sau khi bạn lưu điểm (nếu bật “Gửi phần AI khoanh lỗi”).' ?> Bỏ chọn “Gửi cho HS” ở mục nào AI đánh dấu chưa đúng.</p>
            <details class="mt-2"><summary class="small muted">Xem tất cả tệp bài làm (<?= count($files) ?>)</summary>
          <?php endif; ?>
          <?php if ($files): ?>
            <div class="hw-gallery big">
              <?php foreach ($files as $i => $f): $src = url('hw_file', ['sub' => $cur['id'], 'i' => $i]); ?>
                <?php if (hw_is_image($f)): ?><a class="hw-g" href="<?= e($src) ?>" target="_blank" rel="noopener"><img src="<?= e($src) ?>" alt="Ảnh bài làm <?= $i + 1 ?>" loading="lazy"><span class="hw-tname"><?= $i + 1 ?> · <?= e($f['name']) ?></span></a>
                <?php elseif (preg_match('/\.pdf$/i', $f['path'])): ?><div class="hw-pdf"><iframe src="<?= e($src) ?>" title="<?= e($f['name']) ?>" loading="lazy"></iframe><a class="small" href="<?= e($src) ?>" target="_blank" rel="noopener"><?= icon('paperclip', 'ic-xs') ?> <?= e($f['name']) ?></a></div>
                <?php elseif (preg_match('/\.(mp3|m4a)$/i', $f['path'])): ?><div class="hw-file"><?= icon('file') ?><span><b><?= e($f['name']) ?></b><audio controls preload="none" src="<?= e($src) ?>"></audio></span></div>
                <?php else: ?><a class="hw-file" href="<?= e(url('hw_file', ['sub' => $cur['id'], 'i' => $i, 'dl' => 1])) ?>"><?= icon('download') ?><span><b><?= e($f['name']) ?></b><small><?= hw_size_label((int)$f['size']) ?> · tải về</small></span></a><?php endif; ?>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
          <?php if ($amFresh && $am['marks']): ?></details><?php endif; ?>
          <?php if ($cur['text_answer']): ?><div class="reading hw-text<?= $files ? ' mt-2' : '' ?>"><?= rich_text($cur['text_answer']) ?></div><?php endif; ?>
        </div>
      </article>
      <form method="post" class="card card-pad form hw-mark" id="hw-grade" data-anim>
        <?= csrf_field() ?><input type="hidden" name="action" value="grade"><input type="hidden" name="sub" value="<?= (int)$cur['id'] ?>">
        <div class="row-between"><h2 class="card-title" style="margin:0">Chấm bài</h2>
          <?php if (ai_ready()): ?><button type="button" class="btn btn-ai btn-sm" data-hw-ai="<?= e($self) ?>" data-sub="<?= (int)$cur['id'] ?>"><?= icon('sparkle') ?>AI gợi ý điểm & nhận xét</button><?php endif; ?></div>
        <div class="form-row">
          <div class="field" style="max-width:150px"><label for="score">Điểm (/<?= hw_score($a['max_score']) ?>)</label><input id="score" type="number" name="score" min="0" max="<?= e((string)(float)$a['max_score']) ?>" step="0.25" value="<?= e($cur['score'] !== null ? (string)(float)$cur['score'] : (string)($ai['score'] ?? '')) ?>"></div>
          <div class="field grow"><span class="label">Điểm nhanh</span><div class="row" style="gap:6px"><?php foreach ([10, 9, 8, 7, 6, 5] as $v): $vv = round($v * (float)$a['max_score'] / 10, 2); ?><button type="button" class="chip-btn" onclick="this.form.score.value='<?= $vv ?>'"><?= hw_score($vv) ?></button><?php endforeach; ?></div></div>
        </div>
        <div class="field"><label for="feedback">Nhận xét cho học sinh</label><textarea id="feedback" name="feedback" style="min-height:130px" placeholder="Nhận xét cụ thể, chỉ ra lỗi sai và cách sửa…"><?= e((string)($cur['feedback'] ?? ($ai['feedback'] ?? ''))) ?></textarea></div>
        <?php if ($amFresh && $am['marks']): ?><label class="check"><input type="checkbox" name="share_marks" value="1"<?= !isset($am['share_pref']) || $am['share_pref'] ? ' checked' : '' ?>><span>Gửi phần <b>AI khoanh lỗi trên ảnh</b> cho học sinh xem cùng điểm</span></label><?php endif; ?>
        <?php if (trim((string)$a['rubric']) !== ''): ?><details class="small"><summary class="muted">Xem tiêu chí chấm</summary><div class="reading mt-1"><?= render_text((string)$a['rubric']) ?></div></details><?php endif; ?>
        <div class="row"><button class="btn btn-primary" type="submit" name="mode" value="graded"><?= icon('check') ?>Lưu điểm<?= $cnt['submitted'] > 1 || ($cnt['submitted'] === 1 && $cur['status'] !== 'submitted') ? ' & bài tiếp theo' : '' ?></button>
          <button class="btn btn-ghost" type="submit" name="mode" value="returned" formnovalidate><?= icon('refresh') ?>Trả bài, yêu cầu làm lại</button></div>
      </form>
    <?php endif; ?>
  </section>
</div>
<?php endif; ?>
<?php app_end();
