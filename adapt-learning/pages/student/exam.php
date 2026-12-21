<?php
/** Làm đề luyện / thi thử, xem kết quả, xếp hạng đề. Giáo viên ra đề cũng xem và chấm bài ở đây. */
$u = require_login();
$uid = (int)$u['id'];
$isStudent = $u['role'] === 'student';
if (!in_array($u['role'], ['student', 'teacher', 'admin'], true)) { http_response_code(403); render_error(403, 'Trang này dành cho học sinh và giáo viên.'); return; }

$loadExam = fn(int $id) => row('SELECT ex.*, s.name subject_name, s.color subject_color, s.icon subject_icon, g.name grade_name FROM exams ex LEFT JOIN subjects s ON s.id = ex.subject_id LEFT JOIN grades g ON g.id = ex.grade_id WHERE ex.id = ?', [$id]);
$canManage = fn(array $e) => $u['role'] === 'admin' || ($u['role'] === 'teacher' && (int)$e['owner_id'] === $uid);
$canSee = fn(array $e) => $isStudent ? exam_visible_to($e, $u) : $canManage($e);

if (is_post()) {
    verify_csrf();
    $action = input('action');
    if ($action === 'start') {
        if (!$isStudent) { flash('error', 'Chỉ học sinh mới làm bài. Hãy dùng chức năng xem thử đề ở trang soạn đề.'); redirect(url('t_exams')); }
        $e = $loadExam(input_int('id'));
        if (!$e || !exam_visible_to($e, $u)) { flash('error', 'Đề không tồn tại hoặc em không được giao đề này.'); redirect(url('exams')); }
        if ($buy = exam_locked($e, $uid)) { flash('info', 'Đề này thuộc kho đề của khóa ' . $buy['title'] . '. Em đăng ký khóa học để làm toàn bộ kho đề nhé.'); redirect(url('checkout', ['course' => $buy['id']])); }
        $open = row('SELECT id FROM exam_attempts WHERE exam_id = ? AND user_id = ? AND submitted_at IS NULL ORDER BY id DESC LIMIT 1', [$e['id'], $uid]);
        if ($open) redirect(url('exam', ['attempt' => $open['id']]));
        $state = exam_state($e);
        if ($state !== 'open') { flash('error', $state === 'upcoming' ? 'Đề chưa mở. Em quay lại lúc ' . vn_date($e['open_at'], true) . ' nhé.' : 'Đề đã đóng.'); redirect(url('exam', ['id' => $e['id']])); }
        $used = (int)val('SELECT COUNT(*) FROM exam_attempts WHERE exam_id = ? AND user_id = ? AND submitted_at IS NOT NULL', [$e['id'], $uid]);
        if (exam_attempts_left($e, $used) === 0) { flash('error', 'Em đã dùng hết số lượt làm đề này.'); redirect(url('exam', ['id' => $e['id']])); }
        if (!val('SELECT 1 FROM exam_questions WHERE exam_id = ?', [$e['id']])) { flash('error', 'Đề chưa có câu hỏi.'); redirect(url('exams')); }
        redirect(url('exam', ['attempt' => exam_start($e, $uid)]));
    }

    $att = row('SELECT * FROM exam_attempts WHERE id = ?', [input_int('attempt')]);
    $e = $att ? $loadExam((int)$att['exam_id']) : null;
    $mine = $att && (int)$att['user_id'] === $uid;
    if (!$att || !$e || (!$mine && !$canManage($e))) json_out(['ok' => false, 'error' => 'Không tìm thấy bài làm.'], 404);

    if ($action === 'mark' || $action === 'regrade') {
        if (!$canManage($e)) { flash('error', 'Chỉ giáo viên ra đề mới chấm được.'); redirect(url('exam', ['attempt' => $att['id']])); }
        $qid = input_int('qid');
        $inAttempt = array_flip(array_map('intval', array_column(json_decode($att['layout'], true) ?: [], 'q')));
        $q = isset($inAttempt[$qid]) ? row("SELECT * FROM questions WHERE id = ? AND type IN ('essay','code','speaking')", [$qid]) : null;
        if ($q) {
            $answers = json_decode((string)$att['answers'], true) ?: [];
            $marks = json_decode((string)$att['marks'], true) ?: [];
            try {
                $marks[$qid] = $action === 'regrade' && q_open($q)
                    ? ai_grade_open($q, (string)($answers[$qid] ?? ''), (int)$att['user_id'])
                    : ['score' => round(max(0, min(10, (float)str_replace(',', '.', input('score')))) * 4) / 4, 'feedback' => mb_substr(input('feedback'), 0, 2000), 'by' => 'teacher', 'at' => date('Y-m-d H:i:s')] + (isset($marks[$qid]['marks']) ? ['marks' => $marks[$qid]['marks']] : []);
                q('UPDATE exam_attempts SET marks = ? WHERE id = ?', [json_encode($marks, JSON_UNESCAPED_UNICODE), $att['id']]);
                $new = exam_rescore((int)$att['id']);
                notify([(int)$att['user_id']], 'Bài tự luận đã được chấm: ' . $e['title'], 'Điểm của em: ' . score10($new['percent']) . '/10.', url('exam', ['attempt' => $att['id']]), 'success');
                flash('success', $action === 'regrade' ? 'AI đã chấm lại câu tự luận.' : 'Đã lưu điểm. Học sinh đã được thông báo.');
            } catch (RuntimeException $ex) { flash('error', $ex->getMessage()); }
        }
        redirect(url('exam', ['attempt' => $att['id']]) . '#q' . $qid);
    }

    if ($action === 'ai_explain') {
        if (!$att['submitted_at']) json_out(['ok' => false, 'error' => 'Bài chưa nộp.']);
        if (!ai_ready()) json_out(['ok' => false, 'error' => ai_off_message($u)]);
        $inAttempt = array_flip(array_map('intval', array_column(json_decode($att['layout'], true) ?: [], 'q')));
        $qid = input_int('qid');
        $q = isset($inAttempt[$qid]) ? row('SELECT * FROM questions WHERE id = ?', [$qid]) : null;
        if (!$q) json_out(['ok' => false, 'error' => 'Không tìm thấy câu hỏi.'], 404);
        $reveal = exam_reveal($e, $isStudent);
        $given = (json_decode((string)$att['answers'], true) ?: [])[$qid] ?? null;
        $key = 'explain:' . $qid . ':' . md5(json_encode([$given, $q['updated_at'] ?? '', $reveal]));
        try {
            $text = ai_cache_get($key);
            if ($text === null) {
                $sys = ai_base_rules() . "\nBạn là gia sư môn " . ($e['subject_name'] ?: 'học') . ". Học sinh vừa làm sai (hoặc bỏ trống) một câu trong đề luyện tập.\n"
                    . ($reveal
                        ? 'Hãy: (1) chỉ ra vì sao lựa chọn của học sinh chưa đúng (lỗi sai thường gặp là gì), (2) giải chi tiết từng bước để ra đáp án đúng, (3) kết thúc bằng 1 mẹo ghi nhớ ngắn.'
                        : 'Đề CHƯA công bố đáp án. TUYỆT ĐỐI không nêu đáp án đúng hay phương án đúng. Chỉ chỉ ra hướng suy nghĩ chưa đúng, gợi ý kiến thức cần nhớ và 1–2 câu hỏi gợi mở để học sinh tự tìm ra.')
                    . "\nNgắn gọn (tối đa khoảng 180 chữ), dùng gạch đầu dòng hoặc các bước đánh số.";
                $r = ai_call('explain', $sys, [['role' => 'user', 'text' => ai_question_brief($q, $given, $reveal)]], ['temperature' => 0.3, 'max_tokens' => 1500]);
                $text = $r['text'];
                ai_cache_put($key, $text);
            }
            json_out(['ok' => true, 'html' => ai_render($text), 'left' => ai_quota_left($u)]);
        } catch (RuntimeException $ex) { json_out(['ok' => false, 'error' => $ex->getMessage()]); }
    }

    if (!$mine) json_out(['ok' => false, 'error' => 'Không phải bài làm của bạn.'], 403);
    if ($action === 'ping') {
        if (!$att['submitted_at']) q('UPDATE exam_attempts SET last_seen = NOW() WHERE id = ?', [$att['id']]);
        json_out(['ok' => true]);
    }
    if ($action === 'violation') {
        if ($att['submitted_at']) json_out(['ok' => false]);
        $type = in_array(input('type'), ['tab', 'blur', 'fullscreen'], true) ? input('type') : 'tab';
        $ev = json_decode((string)$att['events'], true) ?: [];
        $ev[] = ['t' => date('H:i:s'), 'type' => $type];
        $count = (int)$att['violations'] + 1;
        $max = (int)$e['max_violations'];
        $submit = $max > 0 && $count > $max;
        if ($submit) $ev[] = ['t' => date('H:i:s'), 'type' => 'auto_submit'];
        q('UPDATE exam_attempts SET violations = ?, events = ?, last_seen = NOW() WHERE id = ?', [$count, json_encode(array_slice($ev, -120)), $att['id']]);
        if ($submit) {
            exam_submit((int)$att['id']);
            if ($e['owner_id']) notify([(int)$e['owner_id']], $u['name'] . ' bị nộp bài tự động', $e['title'] . ' · rời trang thi ' . $count . ' lần', url('t_exam', ['id' => $e['id'], 'tab' => 'monitor']), 'info');
        }
        json_out(['ok' => true, 'count' => $count, 'max' => $max, 'submit' => $submit]);
    }
    // Lưu / nộp bài
    $layout = json_decode($att['layout'], true) ?: [];
    $valid = array_flip(array_column($layout, 'q'));
    $late = $att['deadline_at'] && time() > strtotime($att['deadline_at']) + 30;
    if (!$att['submitted_at'] && !$late) {
        q('UPDATE exam_attempts SET last_seen = NOW() WHERE id = ?', [$att['id']]);
        $merged = json_decode((string)$att['answers'], true) ?: [];
        foreach ((array)json_decode((string)($_POST['answers'] ?? '{}'), true) as $qid => $v) {
            if (!isset($valid[(int)$qid])) continue;
            $merged[(int)$qid] = is_array($v) ? array_values(array_map('intval', array_slice($v, 0, 10))) : mb_substr((string)$v, 0, 30000);
        }
        foreach ((array)($_POST['cleared'] ?? []) as $k) unset($merged[(int)$k]);
        q('UPDATE exam_attempts SET answers = ? WHERE id = ? AND submitted_at IS NULL', [json_encode($merged, JSON_UNESCAPED_UNICODE), $att['id']]);
    }
    if ($action === 'save') json_out(['ok' => !$att['submitted_at'] && !$late, 'saved' => date('H:i:s'), 'expired' => $late]);
    $wasOpen = !$att['submitted_at'];
    $res = exam_submit((int)$att['id']);
    if ($wasOpen) {
        $_SESSION['exam_celebrate'] = (int)$att['id'];
        if ($e['kind'] === 'exam') {
            try { mail_parents_result($uid, $e['title'], (int)$res['percent'], $res['percent'] >= 50, url('p_child', ['id' => $uid])); } catch (Throwable $ex) { log_error($ex); }
            if ($e['owner_id']) notify([(int)$e['owner_id']], $u['name'] . ' đã nộp ' . $e['title'], 'Điểm: ' . score10($res['percent']) . '/10', url('t_exam', ['id' => $e['id'], 'tab' => 'results']), 'info');
        }
    }
    redirect(url('exam', ['attempt' => $att['id']]));
}

/* ======================= Một lượt làm ======================= */
if ($aid = input_int('attempt')) {
    $att = row('SELECT a.*, us.name student_name FROM exam_attempts a JOIN users us ON us.id = a.user_id WHERE a.id = ?', [$aid]);
    $e = $att ? $loadExam((int)$att['exam_id']) : null;
    $mine = $att && (int)$att['user_id'] === $uid;
    if (!$att || !$e || (!$mine && !$canManage($e))) { http_response_code(404); render_error(404, 'Không tìm thấy bài làm.'); return; }
    $att = exam_expire_if_needed($att) + ['student_name' => $att['student_name']];
    $layout = json_decode($att['layout'], true) ?: [];
    $answers = json_decode((string)$att['answers'], true) ?: [];
    $qs = [];
    $ids = array_column($layout, 'q');
    if ($ids) foreach (rows('SELECT * FROM questions WHERE id IN (' . in_list($ids) . ')', $ids) as $q) $qs[$q['id']] = $q;
    $layout = array_values(array_filter($layout, fn($it) => isset($qs[$it['q']])));

    if (!$att['submitted_at']) {
        if (!$mine) { app_start($e['title'], 't_exams'); echo '<div class="card">' . empty_state('timer', 'Học sinh đang làm bài', 'Bài làm sẽ hiện ở đây sau khi nộp.') . '</div>'; app_end(); return; }
        $remain = $att['deadline_at'] ? max(0, strtotime($att['deadline_at']) - time()) : null;
        app_start($e['title'], 'exams');
        quiz_runner(['save_url' => url('exam'), 'attempt_id' => (int)$att['id'], 'remain' => $remain, 'title' => $e['title'], 'exit_url' => url('exams'),
            'layout' => $layout, 'qs' => $qs, 'answers' => $answers,
            'contest' => $e['kind'] === 'contest' ? ['max' => (int)$e['max_violations'], 'fullscreen' => (bool)$e['require_fullscreen'], 'block_copy' => (bool)$e['block_copy'], 'violations' => (int)$att['violations']] : null,
            'note' => ($e['kind'] === 'contest' ? '<b>Phòng thi:</b> không chuyển tab hay mở ứng dụng khác' . ((int)$e['max_violations'] ? ', quá ' . (int)$e['max_violations'] . ' lần bài sẽ tự nộp' : '') . '. ' : ($e['kind'] === 'exam' ? '<b>Thi thử:</b> làm nghiêm túc như thi thật. ' : '<b>Luyện đề:</b> nộp xong xem ngay lời giải, làm lại để cải thiện điểm. '))
                . 'Bài được lưu tự động' . ($remain !== null ? ' và tự nộp khi hết giờ' : '') . '.']);
        app_end();
        return;
    }

    $reveal = exam_reveal($e, $isStudent);
    $isSelf = $e['audience'] === 'self';
    $ranking = $isSelf ? [] : exam_ranking((int)$e['id']);
    $myRank = null;
    foreach ($ranking as $r) if ((int)$r['user_id'] === (int)$att['user_id']) { $myRank = $r; break; }
    $right = 0;
    $marks = json_decode((string)$att['marks'], true) ?: [];
    foreach ($layout as $it) if (question_fraction($qs[$it['q']], $answers[$it['q']] ?? null, $marks[$it['q']] ?? null) >= (q_open($qs[$it['q']]) ? 0.5 : 0.999)) $right++;
    $s10 = (float)$att['percent'] / 10;
    $history = rows('SELECT id, percent, submitted_at, duration_sec FROM exam_attempts WHERE exam_id = ? AND user_id = ? AND submitted_at IS NOT NULL ORDER BY id', [$e['id'], $att['user_id']]);
    $bestPrev = 0;
    foreach ($history as $h) if ((int)$h['id'] < (int)$att['id']) $bestPrev = max($bestPrev, (int)$h['percent']);
    $improved = $mine && count($history) > 1 && (int)$att['percent'] > $bestPrev;
    $celebrate = ($_SESSION['exam_celebrate'] ?? 0) === (int)$att['id'];
    unset($_SESSION['exam_celebrate']);
    $state = exam_state($e);
    $left = exam_attempts_left($e, count($history));
    $canRetry = $mine && $isStudent && $state === 'open' && ($left === null || $left > 0);
    $msg = $s10 < 5 && !$canRetry ? 'Chưa đạt. Em hãy ôn lại các chủ đề còn yếu' . ($reveal ? ' theo lời giải bên dưới' : ', đáp án sẽ có khi đóng đề') . ' nhé!' : ($s10 >= 9 ? 'Xuất sắc! Em làm gần như hoàn hảo.' : ($s10 >= 8 ? 'Rất tốt! Chỉ còn vài lỗi nhỏ.' : ($s10 >= 6.5 ? 'Khá tốt! Xem lại các câu sai để lên điểm Giỏi.' : ($s10 >= 5 ? 'Em đã đạt yêu cầu. Ôn lại các câu sai rồi làm lại nhé.' : 'Chưa đạt. Đừng nản, xem lời giải và thử lại nhé!'))));

    app_start('Kết quả · ' . $e['title'], $isStudent ? 'exams' : 't_exams');
    echo crumbs($isStudent ? ['Luyện đề & thi thử' => url('exams'), $e['title'] => url('exam', ['id' => $e['id']]), 'Kết quả' => null]
                           : ['Đề luyện & thi thử' => url('t_exams'), $e['title'] => url('t_exam', ['id' => $e['id'], 'tab' => 'results']), $att['student_name'] => null]);
    ?>
    <section class="card exam-hero" data-anim<?= $celebrate && $s10 >= 8 ? ' data-celebrate-level' : '' ?>>
      <div class="exam-score <?= score10_class($s10) ?>"><span class="lm-ring" style="--p:<?= (int)$att['percent'] ?>"><b><?= score10($att['percent']) ?><small>/10</small></b></span></div>
      <div class="grow">
        <span class="small muted"><?= exam_kind_badge($e['kind']) ?> <?= e(($e['subject_name'] ?? '') . ($e['grade_name'] ? ' · ' . $e['grade_name'] : '')) ?><?= !$mine ? ' · Bài của <b>' . e($att['student_name']) . '</b>' : '' ?></span>
        <h1><?= e($e['title']) ?></h1>
        <p class="muted" style="margin:4px 0 0"><?= $mine ? e($msg) : 'Nộp lúc ' . e(vn_date($att['submitted_at'], true)) ?></p>
        <?php if ($improved): ?><p class="improve"><?= icon('zap') ?>Tiến bộ! Cao hơn lần tốt nhất trước <b>+<?= score10((int)$att['percent'] - $bestPrev) ?> điểm</b></p><?php endif; ?>
        <div class="exam-kpis">
          <div><b><?= $right ?>/<?= count($layout) ?></b><small>câu đúng</small></div>
          <div><b><?= (int)$att['percent'] ?>%</b><small>tỉ lệ điểm</small></div>
          <div><b><?= e(exam_duration_label((int)$att['duration_sec'])) ?></b><small>thời gian làm</small></div>
          <?php if ($isSelf): ?><div><b><?= count($history) ?></b><small>lần làm</small></div>
          <?php else: ?><div><b><?= $myRank ? '#' . $myRank['rank'] : '—' ?><?= $ranking ? '<span class="muted">/' . count($ranking) . '</span>' : '' ?></b><small>xếp hạng đề</small></div><?php endif; ?>
        </div>
        <?php if ($e['kind'] === 'contest' && (int)$att['violations']): ?><div class="alert mt-2"><?= icon('shield') ?><span>Rời khỏi trang thi <b><?= (int)$att['violations'] ?> lần</b><?= str_contains((string)$att['events'], 'auto_submit') ? ' · bài đã bị <b>nộp tự động</b>' : '' ?>.</span></div><?php endif; ?>
        <?php if ($att['needs_review']): ?><div class="alert alert-info mt-2"><?= icon('timer') ?><span>Có câu tự luận đang chờ giáo viên chấm, điểm có thể thay đổi.</span></div><?php endif; ?>
        <div class="row mt-2">
          <?php if ($isSelf && $mine && $e['self_cfg']): $sc = json_decode($e['self_cfg'], true) ?: []; ?>
            <form method="post" action="<?= e(url('exams')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="self">
              <?php foreach (['subject_id', 'grade_id', 'n', 'minutes', 'focus'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= e((string)($sc[$k] ?? '')) ?>"><?php endforeach; ?>
              <button class="btn btn-primary" type="submit"><?= icon('sparkle') ?>Tạo đề mới tương tự</button></form>
          <?php endif; ?>
          <?php if ($canRetry): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="start"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>"><button class="btn <?= $isSelf ? 'btn-outline' : 'btn-primary' ?>" type="submit"><?= icon('rotate') ?>Làm lại<?= $isSelf ? ' đề này' : '' ?><?= $left !== null ? ' (còn ' . $left . ' lượt)' : '' ?></button></form><?php endif; ?>
          <a class="btn btn-ghost" href="<?= e($isStudent ? url('exams') : url('t_exam', ['id' => $e['id'], 'tab' => 'results'])) ?>"><?= icon('arrow-left') ?><?= $isStudent ? 'Về danh sách đề' : 'Về kết quả cả lớp' ?></a>
        </div>
      </div>
    </section>

    <div class="grid g-main mt-3">
      <div>
        <?= part_breakdown_html(part_breakdown($layout, $qs, $answers, $marks), $isStudent && $mine, cog_breakdown($layout, $qs, $answers, $marks), $s10) ?>
        <?php if ($reveal || !$isStudent): ?>
          <?php quiz_review(['layout' => $layout, 'qs' => $qs, 'answers' => $answers, 'marks' => $marks, 'reveal' => $reveal, 'attempt_id' => (int)$att['id'],
              'ai_url' => ai_ready() ? url('exam') : null, 'mark_url' => $canManage($e) ? url('exam') : null]); ?>
        <?php else: ?>
          <section class="card card-pad mt-3" data-anim><div class="row" style="flex-wrap:nowrap"><span class="stat-ic amber"><?= icon('eye-off') ?></span><div><b>Đáp án sẽ công bố sau khi đóng đề</b><div class="small muted"><?= $e['show_answers'] === 'never' ? 'Thầy cô không công bố đáp án cho đề này.' : ($e['close_at'] ? 'Đề đóng lúc ' . e(vn_date($e['close_at'], true)) . '. Khi đó em quay lại đây để xem lời giải từng câu.' : 'Thầy cô sẽ công bố đáp án sau.') ?></div></div></div></section>
        <?php endif; ?>
      </div>
      <aside class="stack">
        <?= $isStudent && $mine ? checkin_card('exam', (int)$att['id'], 'Em thấy đề này thế nào?') : '' ?>
        <?php if ($isSelf): ?>
        <section class="card card-pad" data-anim>
          <h2 class="card-title" style="margin:0 0 6px"><?= icon('sliders') ?> Đề tự luyện</h2>
          <p class="small muted" style="margin:0">Đề riêng của em, bốc từ ngân hàng câu hỏi theo ma trận mức độ. Không tính vào xếp hạng đề của lớp, nhưng điểm từng chủ điểm vẫn được cập nhật.</p>
          <a class="btn btn-ghost btn-sm mt-2" href="<?= e(url('exams', ['subject' => $e['subject_id']])) ?>#self"><?= icon('sliders') ?>Tạo đề khác</a>
        </section>
        <?php else: ?>
        <section class="card" data-anim>
          <div class="card-head"><h2 class="card-title" style="margin:0"><?= icon('trophy') ?> Xếp hạng đề này</h2><span class="small muted"><?= count($ranking) ?> bạn</span></div>
          <?= exam_rank_list(array_slice($ranking, 0, 10), (int)$att['user_id'], $myRank) ?>
        </section>
        <?php endif; ?>
        <?php if (count($history) > 1): ?>
          <section class="card" data-anim>
            <div class="card-head"><h2 class="card-title" style="margin:0">Các lần làm</h2></div>
            <div class="list">
              <?php foreach (array_reverse($history) as $i => $h): ?>
                <a class="list-item<?= (int)$h['id'] === (int)$att['id'] ? ' active' : '' ?>" href="<?= e(url('exam', ['attempt' => $h['id']])) ?>">
                  <span class="meta"><b>Lần <?= count($history) - $i ?></b><small><?= e(vn_date($h['submitted_at'], true)) ?> · <?= e(exam_duration_label((int)$h['duration_sec'])) ?></small></span>
                  <b class="score-pill <?= score10_class((float)$h['percent'] / 10) ?>"><?= score10($h['percent']) ?></b>
                </a>
              <?php endforeach; ?>
            </div>
            <div class="card-body"><div class="spark" aria-label="Điểm qua các lần làm"><?php foreach ($history as $h): ?><span style="--h:<?= max(4, (int)$h['percent']) ?>%" title="<?= score10($h['percent']) ?> điểm" class="<?= score10_class((float)$h['percent'] / 10) ?>"></span><?php endforeach; ?></div></div>
          </section>
        <?php endif; ?>
      </aside>
    </div>
    <?php app_end();
    return;
}

/* ======================= Trang giới thiệu đề ======================= */
$e = $loadExam(input_int('id'));
if (!$e || !$canSee($e)) { http_response_code(404); render_error(404, 'Đề không tồn tại hoặc bạn không được giao đề này.'); return; }
if (!$isStudent) redirect(url('t_exam', ['id' => $e['id']]));
$hist = rows('SELECT id, percent, submitted_at, duration_sec FROM exam_attempts WHERE exam_id = ? AND user_id = ? AND submitted_at IS NOT NULL ORDER BY id DESC', [$e['id'], $uid]);
$open = val('SELECT id FROM exam_attempts WHERE exam_id = ? AND user_id = ? AND submitted_at IS NULL ORDER BY id DESC LIMIT 1', [$e['id'], $uid]);
if ($hist && !$open) {
    // Đã làm: chuyển tới lần làm tốt nhất
    $best = $hist[0];
    foreach ($hist as $h) if ((int)$h['percent'] > (int)$best['percent']) $best = $h;
    redirect(url('exam', ['attempt' => $best['id']]));
}
$qn = (int)val('SELECT COUNT(*) FROM exam_questions WHERE exam_id = ?', [$e['id']]);
$state = exam_state($e);
$isSelf = $e['audience'] === 'self';
$ranking = $isSelf ? [] : exam_ranking((int)$e['id'], 10);
$est = row('SELECT COUNT(*) n, COUNT(DISTINCT user_id) u, AVG(percent) avg FROM exam_attempts WHERE exam_id = ? AND submitted_at IS NOT NULL', [$e['id']]);
$etopics = rows("SELECT COALESCE(NULLIF(TRIM(q.topic), ''), 'Khác') t, COUNT(*) n FROM exam_questions eq JOIN questions q ON q.id = eq.question_id WHERE eq.exam_id = ? GROUP BY t ORDER BY MIN(eq.sort_order)", [$e['id']]);
$ecog = rows('SELECT q.cog_level c, COUNT(*) n FROM exam_questions eq JOIN questions q ON q.id = eq.question_id WHERE eq.exam_id = ? AND q.cog_level IS NOT NULL GROUP BY q.cog_level', [$e['id']]);
app_start($e['title'], 'exams');
echo crumbs(['Luyện đề & thi thử' => url('exams'), $e['title'] => null]);
?>
<div class="grid g-main">
  <section class="card card-pad exam-intro" data-anim>
    <div class="row" style="flex-wrap:nowrap"><?= subject_tile($e['subject_icon'], $e['subject_color'], 'lg') ?><div class="grow"><?= exam_kind_badge($e['kind']) ?><?php if (!empty($e['cat'])): ?> <span class="badge b-amber"><?= e(exam_cat_label($e['cat'], $e['grade_name'])) ?></span><?php if (!empty($e['free'])): ?> <span class="badge b-green">Làm thử miễn phí</span><?php endif; ?><?php endif; ?><h1 style="margin:6px 0 2px"><?= e($e['title']) ?></h1><div class="muted small"><?= e(($e['subject_name'] ?? '') . ($e['grade_name'] ? ' · ' . $e['grade_name'] : '')) ?></div></div></div>
    <div class="exam-facts big mt-3">
      <span><?= icon('help') ?><b><?= (int)$e['draw_count'] ?: $qn ?></b> câu</span>
      <span><?= icon('timer') ?><b><?= (int)$e['time_limit_min'] ?: '∞' ?></b> phút</span>
      <span><?= icon('rotate') ?><?= (int)$e['max_attempts'] ? '<b>' . (int)$e['max_attempts'] . '</b> lượt' : 'Không giới hạn lượt' ?></span>
      <span><?= icon('eye') ?><?= ['submit' => 'Xem đáp án ngay khi nộp', 'close' => 'Đáp án công bố khi đóng đề', 'never' => 'Không công bố đáp án'][$e['show_answers']] ?></span>
    </div>
    <?php if ($e['open_at'] || $e['close_at']): ?><p class="small muted mt-2"><?= icon('calendar', 'ic-xs') ?> <?= $e['open_at'] ? 'Mở: <b>' . e(vn_date($e['open_at'], true)) . '</b>' : '' ?><?= $e['open_at'] && $e['close_at'] ? ' · ' : '' ?><?= $e['close_at'] ? 'Đóng: <b>' . e(vn_date($e['close_at'], true)) . '</b>' : '' ?></p><?php endif; ?>
    <?php if (!$isSelf): ?><div class="exam-info-grid mt-3">
      <div><b><?= num((int)$est['n']) ?></b><small>lượt làm</small></div>
      <div><b><?= num((int)$est['u']) ?></b><small>bạn đã làm</small></div>
      <div><b><?= $est['n'] ? score10((int)round((float)$est['avg'])) : '—' ?></b><small>điểm trung bình</small></div>
      <div><b><?= count($etopics) ?></b><small>chủ điểm</small></div>
    </div><?php endif; ?>
    <?php if ($e['description']): ?><div class="reading mt-2"><?= render_text($e['description']) ?></div><?php endif; ?>
    <?php if ($etopics): ?><div class="mt-3"><div class="small muted" style="margin-bottom:6px"><b>Kiến thức, kỹ năng cần vận dụng</b></div><div class="topic-tags"><?php foreach ($etopics as $t): ?><span class="badge b-blue"><?= e($t['t']) ?> · <?= (int)$t['n'] ?> câu</span><?php endforeach; ?></div></div><?php endif; ?>
    <?php if ($ecog): ?><div class="mt-2"><div class="small muted" style="margin-bottom:6px"><b>Ma trận mức độ</b></div><div class="topic-tags"><?php foreach ($ecog as $c): ?><?= str_replace('</span>', ' · ' . (int)$c['n'] . '</span>', cog_badge($c['c'])) ?><?php endforeach; ?></div></div><?php endif; ?>
    <div class="mt-3">
      <?php if ($open): ?><a class="btn btn-primary btn-lg" href="<?= e(url('exam', ['attempt' => $open])) ?>"><?= icon('play-solid') ?>Làm tiếp</a>
      <?php elseif ($state === 'open' && $isStudent && ($lockCo = exam_locked($e, $uid))): ?>
        <div class="alert alert-info"><?= icon('lock') ?><span>Đề thuộc <b>kho đề của khóa <?= e($lockCo['title']) ?></b>. Đăng ký khóa học để làm toàn bộ đề đánh giá thường xuyên, giữa kì, cuối kì và đề thi, có lời giải chi tiết.</span></div>
        <a class="btn btn-red btn-lg mt-2" href="<?= e(url('checkout', ['course' => $lockCo['id']])) ?>"><?= icon('cart') ?>Đăng ký khóa học · <?= e(money(course_price($lockCo))) ?></a>
      <?php elseif ($state === 'open'): ?>
        <form method="post"<?= ' data-confirm="' . e(((int)$e['time_limit_min'] ? 'Đề tính giờ ' . (int)$e['time_limit_min'] . ' phút ngay khi bấm. ' : '') . 'Em đã sẵn sàng?') . '"' ?>><?= csrf_field() ?><input type="hidden" name="action" value="start"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>"><button class="btn btn-primary btn-lg" type="submit"><?= icon('play-solid') ?>Bắt đầu làm bài</button></form>
      <?php elseif ($state === 'upcoming'): ?><div class="alert alert-info"><?= icon('calendar') ?><span>Đề mở lúc <b><?= e(vn_date($e['open_at'], true)) ?></b>. Em sẽ nhận được thông báo.</span></div>
      <?php else: ?><div class="alert"><?= icon('lock') ?><span>Đề đã đóng lúc <?= e(vn_date($e['close_at'], true)) ?>.</span></div><?php endif; ?>
    </div>
  </section>
  <aside class="stack">
    <?php if (!$isSelf): ?><section class="card" data-anim>
      <div class="card-head"><h2 class="card-title" style="margin:0"><?= icon('trophy') ?> Xếp hạng đề này</h2></div>
      <?= $ranking ? exam_rank_list($ranking, $uid, null) : empty_state('trophy', 'Chưa ai làm đề này', 'Hãy là người đầu tiên!') ?>
    </section><?php endif; ?>
  </aside>
</div>
<?php app_end();
