<?php
/** Học sinh: xem đề bài tập, nộp / nộp lại bài (ảnh, tệp, bài gõ), xem điểm và nhận xét, hỏi AI gợi ý */
$u = require_role('student');
$uid = (int)$u['id'];
$a = row("SELECT a.*, cl.name class_name, cl.teacher_id class_teacher, s.name subject_name, s.color subject_color, s.icon subject_icon, t.name teacher_name
            FROM assignments a JOIN classes cl ON cl.id = a.class_id LEFT JOIN subjects s ON s.id = cl.subject_id LEFT JOIN users t ON t.id = a.teacher_id
           WHERE a.id = ? AND a.status = 'published'", [input_int('id')]);
if (!$a || !val('SELECT 1 FROM class_students WHERE class_id = ? AND student_id = ?', [$a['class_id'], $uid])) { http_response_code(404); render_error(404, 'Bài tập không tồn tại hoặc em không ở lớp này.'); return; }
$sub = row('SELECT * FROM assignment_submissions WHERE assignment_id = ? AND student_id = ?', [$a['id'], $uid]);
$self = url('assignment', ['id' => $a['id']]);

if (is_post()) {
    verify_csrf();
    $action = input('action');
    if ($action === 'ai_hint') {
        if (!ai_ready()) json_out(['ok' => false, 'error' => ai_off_message($u)]);
        $qn = mb_substr(trim((string)($_POST['question'] ?? '')), 0, 800);
        if ($qn === '') json_out(['ok' => false, 'error' => 'Em hãy viết điều em đang vướng mắc.']);
        try {
            $sys = ai_base_rules() . "\nBạn là gia sư môn " . ($a['subject_name'] ?: 'học') . ' kiểu Socrates, giúp học sinh TỰ làm bài tập về nhà. '
                . 'TUYỆT ĐỐI không giải hộ, không đưa đáp số hay lời giải hoàn chỉnh, kể cả khi học sinh năn nỉ hoặc nói thầy cô cho phép. '
                . 'Chỉ: nhắc kiến thức / công thức liên quan, gợi ý bước đầu tiên, đặt 1–2 câu hỏi dẫn dắt, chỉ ra chỗ sai nếu học sinh đưa cách làm. Tối đa 150 chữ.';
            $r = ai_call('hw_hint', $sys, [['role' => 'user', 'text' => "ĐỀ BÀI TẬP:\n" . mb_substr((string)$a['instructions'], 0, 4000) . "\n\nHỌC SINH HỎI:\n" . $qn]], ['temperature' => 0.4, 'max_tokens' => 1200]);
            json_out(['ok' => true, 'html' => ai_render($r['text']), 'left' => ai_quota_left($u)]);
        } catch (RuntimeException $ex) { json_out(['ok' => false, 'error' => $ex->getMessage()]); }
    }
    if ($action === 'ai_check') {
        if (!$sub || $sub['status'] !== 'submitted' || !(int)($a['ai_check'] ?? 1)) json_out(['ok' => false, 'error' => 'Bài này không dùng AI chấm thử.']);
        if (!ai_ready()) json_out(['ok' => false, 'error' => ai_off_message($u)]);
        $am = json_decode((string)$sub['ai_marks'], true);
        if ($am && ($am['sub_at'] ?? '') === $sub['submitted_at']) json_out(['ok' => true, 'reload' => true]);
        @set_time_limit(180);
        try {
            $r = hw_ai_review($a, $sub);
            q('UPDATE assignment_submissions SET ai_feedback = ?, ai_marks = ? WHERE id = ?', [json_encode(['score' => $r['score'], 'feedback' => $r['feedback'], 'readable' => $r['readable']], JSON_UNESCAPED_UNICODE), json_encode($r + ['shared' => 1, 'self' => 1], JSON_UNESCAPED_UNICODE), $sub['id']]);
            json_out(['ok' => true, 'reload' => true]);
        } catch (RuntimeException $ex) { json_out(['ok' => false, 'error' => $ex->getMessage()]); }
    }
    if ($action === 'submit') {
        if (!hw_can_submit($a, $sub)) { flash('error', $sub && $sub['status'] === 'graded' ? 'Bài đã được chấm, không nộp lại được.' : 'Đã quá hạn nộp bài.'); redirect($self); }
        $text = $a['submit_type'] !== 'file' ? mb_substr(trim((string)($_POST['text_answer'] ?? '')), 0, 60000) : '';
        $old = $sub ? hw_files($sub['files']) : [];
        $keep = array_map('intval', (array)($_POST['keep'] ?? []));
        $files = []; $drop = [];
        foreach ($old as $i => $f) { if (in_array($i, $keep, true)) $files[] = $f; else $drop[] = $f; }
        $new = $a['submit_type'] !== 'text' ? hw_uploaded_files() : [];
        if (count($files) + count($new) > hw_max_files()) { flash('error', 'Mỗi bài nộp tối đa ' . hw_max_files() . ' tệp.'); redirect($self); }
        $saved = [];
        try {
            foreach ($new as $f) $saved[] = hw_store_file($f);
        } catch (RuntimeException $ex) {
            foreach ($saved as $f) hw_delete_file($f);
            flash('error', $ex->getMessage());
            redirect($self);
        }
        $files = array_merge($files, $saved);
        if ($text === '' && !$files) { flash('error', $a['submit_type'] === 'text' ? 'Em chưa viết bài làm.' : 'Em chưa chọn ảnh / tệp bài làm hoặc viết bài.'); redirect($self); }
        $late = $a['due_at'] && strtotime($a['due_at']) < time() ? 1 : 0;
        $data = ['text_answer' => $text !== '' ? $text : null, 'files' => json_encode($files, JSON_UNESCAPED_UNICODE), 'status' => 'submitted', 'submitted_at' => date('Y-m-d H:i:s'), 'is_late' => $late];
        if ($sub) { update('assignment_submissions', $data + ['times' => (int)$sub['times'] + 1], 'id = ?', [$sub['id']]); }
        else { insert('assignment_submissions', $data + ['assignment_id' => $a['id'], 'student_id' => $uid]); }
        foreach ($drop as $f) hw_delete_file($f);
        mark_study_day($uid);
        if (!$late && !$sub) award_xp($uid, 'hw', (int)$a['id'], 15);
        $tid = (int)($a['teacher_id'] ?: $a['class_teacher']);
        if ($tid) notify([$tid], $u['name'] . ($sub ? ' đã nộp lại: ' : ' đã nộp: ') . $a['title'], $a['class_name'] . ($late ? ' · nộp muộn' : ''), url('t_assignment', ['id' => $a['id'], 'sub' => $uid]), 'info');
        $_SESSION['hw_done'] = (int)$a['id'];
        flash('success', $sub ? 'Đã nộp lại bài.' : 'Nộp bài thành công!' . (!$late ? ' +15 XP cho bài nộp đúng hạn.' : ''));
        redirect($self);
    }
    redirect($self);
}

$st = hw_status($a, $sub);
$am = $sub ? json_decode((string)$sub['ai_marks'], true) : null;
if ($am && ($am['sub_at'] ?? '') !== $sub['submitted_at']) $am = null;
$aiCheck = $sub && $sub['status'] === 'submitted' && !$am && (int)($a['ai_check'] ?? 1) && ai_ready() && ($sub['files'] !== '[]' || trim((string)$sub['text_answer']) !== '');
$files = $sub ? hw_files($sub['files']) : [];
$tfiles = hw_files($a['files']);
$canSubmit = hw_can_submit($a, $sub);
$over = $a['due_at'] && strtotime($a['due_at']) < time();
$celebrate = ($_SESSION['hw_done'] ?? 0) === (int)$a['id'];
unset($_SESSION['hw_done']);
app_start($a['title'], 'assignments');
echo crumbs(['Bài tập về nhà' => url('assignments'), $a['title'] => null]);
?>
<div class="grid g-main">
  <div class="stack">
    <section class="card card-pad" data-anim>
      <div class="row" style="flex-wrap:nowrap"><?= subject_tile($a['subject_icon'], $a['subject_color']) ?><div class="grow"><h1 class="hw-title"><?= e($a['title']) ?></h1><div class="small muted"><?= e($a['class_name']) ?> · <?= e($a['teacher_name'] ?? '') ?> · giao <?= e(time_ago($a['created_at'])) ?></div></div><?= hw_status_badge($st, $sub, $a) ?></div>
      <div class="hw-meta mt-2">
        <span class="<?= in_array($st, ['todo', 'late', 'returned'], true) && $a['due_at'] && strtotime($a['due_at']) - time() < 86400 ? 'urgent' : '' ?>"><?= icon('clock') ?><span><b><?= $a['due_at'] ? e(vn_date($a['due_at'], true)) : 'Không có hạn nộp' ?></b><small><?= $a['due_at'] ? e(hw_due_label($a['due_at'])) : '' ?></small></span></span>
        <span><?= icon('target') ?><span><b><?= hw_score($a['max_score']) ?> điểm</b><small>Điểm tối đa</small></span></span>
        <span><?= icon($a['submit_type'] === 'text' ? 'pen' : 'camera') ?><span><b><?= ['both' => 'Ảnh, tệp hoặc gõ', 'file' => 'Ảnh / tệp', 'text' => 'Gõ trực tiếp'][$a['submit_type']] ?></b><small>Cách nộp</small></span></span>
      </div>
      <div class="reading mt-3"><?= render_text((string)$a['instructions']) ?></div>
      <?php if ($tfiles): ?>
        <div class="hw-files mt-2"><?php foreach ($tfiles as $i => $f): ?><a class="hw-file" href="<?= e(url('hw_file', ['a' => $a['id'], 'i' => $i])) ?>" target="_blank" rel="noopener"><?= icon(hw_is_image($f) ? 'image' : 'paperclip') ?><span><b><?= e($f['name']) ?></b><small><?= hw_size_label((int)$f['size']) ?> · Tài liệu kèm theo</small></span></a><?php endforeach; ?></div>
      <?php endif; ?>
    </section>

    <?php if ($sub && in_array($sub['status'], ['graded', 'returned'], true)): ?>
      <section class="card hw-grade <?= $sub['status'] === 'returned' ? 'returned' : '' ?>" data-anim<?= $celebrate ? '' : '' ?>>
        <div class="hw-grade-score"><?php if ($sub['status'] === 'graded'): ?><b><?= hw_score($sub['score']) ?></b><small>/ <?= hw_score($a['max_score']) ?></small><?php else: ?><?= icon('refresh') ?><?php endif; ?></div>
        <div class="grow"><b><?= $sub['status'] === 'graded' ? 'Thầy cô đã chấm bài' : 'Thầy cô yêu cầu em làm lại' ?></b><small class="muted"> · <?= e(vn_date($sub['graded_at'], true)) ?></small>
          <?php if ($sub['feedback']): ?><div class="reading mt-1"><?= render_text($sub['feedback']) ?></div><?php endif; ?></div>
      </section>
    <?php endif; ?>

    <?php if ($am && !empty($am['shared'])): $graded = $sub['status'] === 'graded'; ?>
      <section class="card card-pad hw-aicheck" data-anim>
        <div class="row hw-aicheck-h">
          <span class="ai-orb"><?= icon('eye-scan') ?></span>
          <div class="grow"><b><?= $graded ? 'Những chỗ thầy cô và AI đã khoanh trên bài của em' : 'AI đã xem bài của em' ?></b><small class="muted"><?= $graded ? 'Bấm vào số trên ảnh để xem giải thích' : 'Điểm sơ bộ — điểm chính thức do thầy cô chấm. Em có thể sửa và nộp lại trước khi thầy cô chấm.' ?></small></div>
          <?php if (!$graded): ?><span class="hw-pre-score"><b><?= hw_score($am['score']) ?></b><small>/ <?= hw_score($a['max_score']) ?></small><em>sơ bộ</em></span><?php endif; ?>
        </div>
        <?php if (!$graded && trim((string)$am['feedback']) !== ''): ?><div class="reading mt-2 small"><?= ai_render((string)$am['feedback']) ?></div><?php endif; ?>
        <div class="mt-2"><?= hw_marks_view($sub, $am, true) ?></div>
      </section>
    <?php elseif ($aiCheck): ?>
      <section class="card card-pad hw-aicheck pending" data-anim data-hw-check="<?= e($self) ?>"<?= $celebrate ? ' data-auto' : '' ?>>
        <div class="row hw-aicheck-h"><span class="ai-orb"><?= icon('eye-scan') ?></span>
          <div class="grow"><b>Nhờ AI chấm thử & khoanh lỗi</b><small class="muted">AI đọc bài viết tay của em, khoanh từng chỗ sai ngay trên ảnh, giải thích và gợi ý cách sửa.</small></div>
          <button type="button" class="btn btn-ai" data-hw-check-go><?= icon('sparkle') ?>Chấm thử</button></div>
        <div class="hw-check-wait" hidden><span class="si-scan sm"><?= icon('text') ?><i></i></span><span><b>AI đang đọc bài của em…</b><small class="muted">Thường mất 20–60 giây</small></span></div>
      </section>
    <?php endif; ?>

    <?php if ($pcfg = hw_practice_cfg($a)): $canDo = !$over || (int)$a['allow_late']; ?>
      <section class="card card-pad" data-anim>
        <div class="row hw-aicheck-h"><span class="ai-orb"><?= icon('target') ?></span>
          <div class="grow"><b>Bài luyện tập chấm tự động</b><small class="muted"><?= e(hw_practice_label($pcfg)) ?> · biết đúng sai từng câu, làm nhiều lần lấy điểm cao nhất</small></div></div>
        <div class="row mt-2">
          <?php if ($canDo): ?><a class="btn btn-primary btn-lg" href="<?= e(url('practice', ['hw' => $a['id']])) ?>"><?= icon('play-solid') ?><?= $sub ? 'Làm lại để nâng điểm' : 'Bắt đầu làm bài' ?></a>
          <?php else: ?><span class="badge b-red">Đã hết hạn làm bài</span><?php endif; ?>
          <?php if ($sub): ?><span class="small muted">Đã làm <?= (int)$sub['times'] ?> lần · lần cuối <?= e(vn_date($sub['submitted_at'], true)) ?></span><?php endif; ?>
        </div>
      </section>
    <?php elseif ($canSubmit): ?>
      <form method="post" enctype="multipart/form-data" class="card card-pad form" data-hw-form data-anim>
        <?= csrf_field() ?><input type="hidden" name="action" value="submit">
        <div class="row-between"><h2 class="card-title" style="margin:0"><?= $sub ? 'Sửa / nộp lại bài' : 'Bài làm của em' ?></h2><?php if ($over): ?><span class="badge b-amber">Đã quá hạn · bài sẽ ghi là nộp muộn</span><?php endif; ?></div>
        <?php if ($a['submit_type'] !== 'text'): ?>
          <div class="hw-drop" data-hw-drop>
            <input type="file" name="files[]" multiple accept="image/*,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.zip,.mp3,.m4a,.mp4" data-hw-input id="hw-files" class="sr">
            <input type="file" accept="image/*" capture="environment" data-hw-camera id="hw-cam" class="sr">
            <?= icon('upload') ?><b>Kéo ảnh / tệp bài làm vào đây</b><span class="small muted">hoặc dán ảnh (Ctrl + V). Ảnh lớn được tự thu nhỏ cho nhanh. Tối đa <?= hw_max_files() ?> tệp.</span>
            <div class="row" style="justify-content:center"><label class="btn btn-outline btn-sm" for="hw-files"><?= icon('paperclip') ?>Chọn tệp</label><label class="btn btn-primary btn-sm" for="hw-cam"><?= icon('camera') ?>Chụp ảnh bài làm</label></div>
          </div>
          <div class="hw-thumbs" data-hw-list>
            <?php foreach ($files as $i => $f): ?>
              <label class="hw-thumb old"><input type="checkbox" name="keep[]" value="<?= $i ?>" checked hidden>
                <?php if (hw_is_image($f)): ?><img src="<?= e(url('hw_file', ['sub' => $sub['id'], 'i' => $i])) ?>" alt="" loading="lazy"><?php else: ?><span class="hw-ficon"><?= icon('file') ?></span><?php endif; ?>
                <span class="hw-tname"><?= e($f['name']) ?></span><button type="button" class="hw-x" data-hw-remove aria-label="Bỏ tệp này"><?= icon('x') ?></button></label>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <?php if ($a['submit_type'] !== 'file'): ?>
          <div class="field"><label for="text_answer"><?= $a['submit_type'] === 'text' ? 'Bài làm' : 'Hoặc gõ bài làm / ghi chú cho thầy cô' ?></label><?= math_toolbar(false) ?>
            <textarea id="text_answer" name="text_answer" data-math style="min-height:160px" placeholder="Viết bài làm của em… (gõ công thức bằng thanh công cụ phía trên)"><?= e((string)($sub['text_answer'] ?? '')) ?></textarea>
            <div class="card-pad live-preview reading" data-live-preview="text_answer" hidden></div></div>
        <?php endif; ?>
        <div class="row"><button class="btn btn-red btn-lg" type="submit"><?= icon('send') ?><?= $sub ? 'Nộp lại' : 'Nộp bài' ?></button>
          <?php if ($sub): ?><span class="small muted">Đã nộp <?= (int)$sub['times'] ?> lần · lần cuối <?= e(vn_date($sub['submitted_at'], true)) ?></span><?php endif; ?></div>
      </form>
      <?= math_dialogs() ?>
    <?php elseif ($sub && !$pcfg): ?>
      <section class="card card-pad" data-anim>
        <h2 class="card-title">Bài em đã nộp <small class="muted">· <?= e(vn_date($sub['submitted_at'], true)) ?></small></h2>
        <?php if ($files): ?><div class="hw-gallery"><?php foreach ($files as $i => $f): $src = url('hw_file', ['sub' => $sub['id'], 'i' => $i]); ?>
          <a class="hw-g" href="<?= e($src) ?>" target="_blank" rel="noopener"><?php if (hw_is_image($f)): ?><img src="<?= e($src) ?>" alt="Ảnh bài làm <?= $i + 1 ?>" loading="lazy"><?php else: ?><span class="hw-ficon"><?= icon('file') ?></span><?php endif; ?><span class="hw-tname"><?= e($f['name']) ?></span></a>
        <?php endforeach; ?></div><?php endif; ?>
        <?php if ($sub['text_answer']): ?><div class="reading hw-text mt-2"><?= rich_text($sub['text_answer']) ?></div><?php endif; ?>
      </section>
    <?php elseif (!$pcfg): ?>
      <div class="card"><?= empty_state('lock', 'Đã hết hạn nộp bài', 'Bài tập này không nhận bài nộp muộn. Em hãy liên hệ thầy cô nếu cần.') ?></div>
    <?php endif; ?>
  </div>

  <aside class="stack">
    <section class="card ai-card" data-anim data-ai-box>
      <div class="ai-card-head"><span class="ai-orb"><?= icon('sparkle') ?></span><div class="grow"><b>Hỏi AI gợi ý</b><span class="small muted"><?= ai_ready() ? 'AI gợi ý hướng làm, không giải hộ.' : e(ai_off_message($u)) ?></span></div></div>
      <?php if (ai_ready()): ?>
        <form class="ai-ask" data-hw-ask data-url="<?= e($self) ?>">
          <label class="sr" for="hw-q">Em đang vướng ở đâu?</label>
          <textarea id="hw-q" name="question" rows="3" maxlength="800" placeholder="VD: Bài 2 em không biết đặt ẩn thế nào…"></textarea>
          <button class="btn btn-ai btn-block" type="submit"><?= icon('sparkle') ?>Gợi ý cho em</button>
        </form>
        <div class="ai-out" data-ai-out hidden></div>
      <?php endif; ?>
    </section>
    <section class="card card-pad small muted" data-anim style="line-height:1.7">
      <b style="color:var(--ink)">Mẹo nộp bài đẹp</b><br>
      • Chụp thẳng, đủ sáng, mỗi trang một ảnh.<br>• Nộp được nhiều ảnh, sắp theo thứ tự trang.<br>• Trước khi thầy cô chấm, em có thể sửa và nộp lại.
    </section>
  </aside>
</div>
<?php app_end();
