<?php
/** Làm bài kiểm tra (một câu mỗi màn hình, đếm giờ, tự lưu) và xem kết quả chấm tự động */
$u = require_role('student', 'teacher', 'admin');
$uid = (int)$u['id'];
$isStudent = $u['role'] === 'student';

/** Tải bài học + khóa học và kiểm tra quyền xem */
$loadLesson = function (int $lessonId) use ($u, $isStudent) {
    $l = row("SELECT l.*, ch.course_id, ch.title chapter_title, co.title course_title, co.teacher_id, co.status course_status, co.sequential
                FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id WHERE l.id = ? AND l.type = 'quiz'", [$lessonId]);
    if (!$l) return null;
    $ok = $isStudent
        ? ($l['status'] === 'published' && $l['course_status'] === 'published' && student_can_view_course((int)$u['id'], (int)$l['course_id']))
        : can_manage_course($u, $l);
    return $ok ? $l : null;
};
$deny = function (string $msg = 'Bài kiểm tra không tồn tại hoặc bạn không có quyền xem.') {
    if (is_ajax()) json_out(['ok' => false, 'error' => $msg], 403);
    http_response_code(404);
    render_error(404, $msg);
};

/* ---------- Thao tác ---------- */
if (is_post()) {
    verify_csrf();
    $action = input('action');

    /* AI và chấm tay: dùng cho lượt đã nộp, học sinh chủ bài hoặc giáo viên phụ trách */
    if (in_array($action, ['ai_explain', 'ai_review', 'mark', 'regrade'], true)) {
        $att = row('SELECT * FROM quiz_attempts WHERE id = ? AND submitted_at IS NOT NULL', [input_int('attempt')]);
        $l = $att ? $loadLesson((int)$att['lesson_id']) : null;
        if (!$att || !$l || ($isStudent && (int)$att['user_id'] !== $uid)) json_out(['ok' => false, 'error' => 'Không tìm thấy bài làm.'], 404);
        $set = quiz_settings((int)$l['id']);
        $anyPass = (bool)val('SELECT 1 FROM quiz_attempts WHERE lesson_id = ? AND user_id = ? AND passed = 1 LIMIT 1', [$l['id'], $att['user_id']]);
        $reveal = !$isStudent || $set['show_answers'] === 'always' || ($set['show_answers'] === 'after_pass' && $anyPass);
        $answers = json_decode((string)$att['answers'], true) ?: [];
        $marks = json_decode((string)$att['marks'], true) ?: [];
        $layout = json_decode($att['layout'], true) ?: [];
        $inAttempt = array_flip(array_map('intval', array_column($layout, 'q')));

        if ($action === 'mark' || $action === 'regrade') {
            if ($isStudent) { flash('error', 'Chỉ giáo viên mới chấm được.'); redirect(url('quiz', ['attempt' => $att['id']])); }
            $qid = input_int('qid');
            $q = isset($inAttempt[$qid]) ? row("SELECT * FROM questions WHERE id = ? AND type IN ('essay','code','speaking')", [$qid]) : null;
            if ($q) {
                try {
                    $marks[$qid] = $action === 'regrade' && q_open($q)
                        ? ai_grade_open($q, (string)($answers[$qid] ?? ''), (int)$att['user_id'])
                        : ['score' => round(max(0, min(10, (float)str_replace(',', '.', input('score')))) * 4) / 4, 'feedback' => mb_substr(input('feedback'), 0, 2000), 'by' => 'teacher', 'at' => date('Y-m-d H:i:s')] + (isset($marks[$qid]['marks']) ? ['marks' => $marks[$qid]['marks']] : []);
                    q('UPDATE quiz_attempts SET marks = ? WHERE id = ?', [json_encode($marks, JSON_UNESCAPED_UNICODE), $att['id']]);
                    $new = rescore_attempt((int)$att['id']);
                    notify([(int)$att['user_id']], 'Bài tự luận đã được chấm: ' . $l['title'], 'Điểm bài làm: ' . $new['percent'] . '%.', url('quiz', ['attempt' => $att['id']]), 'success');
                    flash('success', $action === 'regrade' ? 'AI đã chấm lại câu tự luận.' : 'Đã lưu điểm và nhận xét. Học sinh đã được thông báo.');
                } catch (RuntimeException $e) {
                    flash('error', $e->getMessage());
                }
            }
            redirect(url('quiz', ['attempt' => $att['id']]) . '#q' . $qid);
        }

        if (!ai_ready()) json_out(['ok' => false, 'error' => ai_off_message($u)]);
        $sub = (string)val('SELECT s.name FROM courses co LEFT JOIN subjects s ON s.id = co.subject_id WHERE co.id = ?', [$l['course_id']]);
        try {
            if ($action === 'ai_explain') {
                $qid = input_int('qid');
                $q = isset($inAttempt[$qid]) ? row('SELECT * FROM questions WHERE id = ?', [$qid]) : null;
                if (!$q) json_out(['ok' => false, 'error' => 'Không tìm thấy câu hỏi.'], 404);
                $given = $answers[$qid] ?? null;
                $key = 'explain:' . $qid . ':' . md5(json_encode([$given, $q['updated_at'] ?? '', $reveal]));
                $text = ai_cache_get($key);
                if ($text === null) {
                    $sys = ai_base_rules() . "\nBạn là gia sư môn " . ($sub ?: 'học') . ". Học sinh vừa làm sai (hoặc bỏ trống) một câu trong bài kiểm tra.\n"
                        . ($reveal
                            ? "Hãy: (1) chỉ ra vì sao lựa chọn của học sinh chưa đúng (lỗi sai thường gặp là gì), (2) giải chi tiết từng bước để ra đáp án đúng, (3) kết thúc bằng 1 mẹo ghi nhớ ngắn."
                            : "Giáo viên CHƯA cho xem đáp án. TUYỆT ĐỐI không nêu đáp án đúng hay phương án đúng. Chỉ chỉ ra hướng suy nghĩ chưa đúng của học sinh, gợi ý kiến thức cần nhớ và 1–2 câu hỏi gợi mở để học sinh tự tìm ra.")
                        . "\nNgắn gọn (tối đa khoảng 180 chữ), dùng gạch đầu dòng hoặc các bước đánh số.";
                    $r = ai_call('explain', $sys, [['role' => 'user', 'text' => ai_question_brief($q, $given, $reveal)]], ['temperature' => 0.3, 'max_tokens' => 1500]);
                    $text = $r['text'];
                    ai_cache_put($key, $text);
                }
                json_out(['ok' => true, 'html' => ai_render($text), 'left' => ai_quota_left($u)]);
            }
            // Nhận xét tổng thể bài làm
            $qs = [];
            foreach (rows('SELECT * FROM questions WHERE id IN (' . in_list(array_keys($inAttempt)) . ')', array_keys($inAttempt)) as $q) $qs[$q['id']] = $q;
            $topics = []; $wrong = [];
            foreach ($layout as $i => $it) {
                $q = $qs[$it['q']] ?? null; if (!$q) continue;
                $f = question_fraction($q, $answers[$it['q']] ?? null, $marks[$it['q']] ?? null);
                $t = $q['topic'] ?: 'Khác';
                $topics[$t][0] = ($topics[$t][0] ?? 0) + $f; $topics[$t][1] = ($topics[$t][1] ?? 0) + 1;
                if ($f < 1) $wrong[] = 'Câu ' . ($i + 1) . ' [' . difficulty_label($q['difficulty']) . ', chủ đề ' . $t . "]\n" . ai_question_brief($q, $answers[$it['q']] ?? null, $reveal)
                    . (isset($marks[$it['q']]['score']) ? 'Điểm tự luận: ' . $marks[$it['q']]['score'] . "/10\n" : '');
            }
            $key = 'review:' . $att['id'] . ':' . md5((string)$att['marks'] . $reveal);
            $text = ai_cache_get($key);
            if ($text === null) {
                $sum = "Bài: " . $l['title'] . " (môn " . ($sub ?: '?') . ")\nĐiểm: " . $att['percent'] . "% (cần " . $set['pass_percent'] . "% để đạt)\nKết quả theo chủ đề:\n";
                foreach ($topics as $t => [$ok, $n]) $sum .= "- $t: " . round($ok, 1) . "/$n\n";
                $sum .= "\nCác câu chưa đúng:\n" . (implode("\n", array_slice($wrong, 0, 12)) ?: '(không có)');
                $sys = ai_base_rules() . "\nViết nhận xét cá nhân cho học sinh sau bài kiểm tra, giọng khích lệ nhưng thẳng thắn. Gồm 3 phần có tiêu đề '## Nhận xét chung', '## Điểm mạnh', '## Cần ôn lại' (mỗi ý cụ thể theo chủ đề, kèm việc nên làm tiếp theo). Tối đa 200 chữ."
                    . ($reveal ? '' : ' Không được tiết lộ đáp án đúng của câu nào.');
                $r = ai_call('review', $sys, [['role' => 'user', 'text' => $sum]], ['temperature' => 0.5, 'max_tokens' => 1500]);
                $text = $r['text'];
                ai_cache_put($key, $text);
            }
            json_out(['ok' => true, 'html' => ai_render($text), 'left' => ai_quota_left($u)]);
        } catch (RuntimeException $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    if (!$isStudent) { $deny('Chỉ học sinh mới làm bài kiểm tra.'); return; }

    if ($action === 'start') {
        $l = $loadLesson(input_int('lesson'));
        if (!$l) { $deny(); return; }
        if ($gate = course_gate((int)$l['course_id'])) { flash('info', $gate); redirect(url('course', ['id' => $l['course_id']])); }
        $pit = path_item((int)$l['course_id'], (int)$l['id'], $uid);
        if ($pit && $pit['locked']) { flash('error', 'Bài kiểm tra đang khóa. Hãy hoàn thành các bài phía trước.'); redirect(url('lesson', ['id' => $l['id']])); }
        $open = expire_if_needed(open_attempt((int)$l['id'], $uid));
        if ($open && !$open['submitted_at']) redirect(url('quiz', ['attempt' => $open['id']]));
        $set = quiz_settings((int)$l['id']);
        $used = (int)val('SELECT COUNT(*) FROM quiz_attempts WHERE lesson_id = ? AND user_id = ? AND submitted_at IS NOT NULL', [$l['id'], $uid]);
        if ($set['max_attempts'] && $used >= $set['max_attempts']) { flash('error', 'Bạn đã dùng hết số lượt làm bài.'); redirect(url('lesson', ['id' => $l['id']])); }
        if (!(int)val('SELECT COUNT(*) FROM lesson_questions WHERE lesson_id = ?', [$l['id']])) { flash('error', 'Bài kiểm tra chưa có câu hỏi.'); redirect(url('lesson', ['id' => $l['id']])); }
        $aid = start_attempt((int)$l['id'], $uid, $set);
        // Thi vượt chương: ghi lại lượt để mở chương sau khi đạt, và trừ lượt vượt
        if ($pit && !empty($pit['skip']) && !empty($pit['chapter']['skip']['need'])) {
            insert('chapter_skips', ['user_id' => $uid, 'chapter_id' => (int)$pit['chapter_id'], 'lesson_id' => (int)$l['id'], 'attempt_id' => $aid,
                'level_tag' => $pit['chapter']['skip']['level'], 'need_pct' => (int)$pit['chapter']['skip']['need']]);
        }
        bump_progress($uid, (int)$l['id'], 0, 0);
        mark_study_day($uid);
        redirect(url('quiz', ['attempt' => $aid]));
    }

    $att = row('SELECT * FROM quiz_attempts WHERE id = ? AND user_id = ?', [input_int('attempt'), $uid]);
    if (!$att) { $deny(); return; }
    $layout = json_decode($att['layout'], true) ?: [];
    $valid = array_flip(array_column($layout, 'q'));
    $incoming = json_decode((string)($_POST['answers'] ?? '{}'), true);
    $clean = [];
    if (is_array($incoming)) {
        foreach ($incoming as $qid => $v) {
            if (!isset($valid[(int)$qid])) continue;
            if (is_array($v)) $clean[(int)$qid] = array_values(array_map('intval', array_slice($v, 0, 10)));
            elseif ($v !== null && $v !== '') $clean[(int)$qid] = mb_substr((string)$v, 0, 30000);
        }
    }
    $late = $att['deadline_at'] && time() > strtotime($att['deadline_at']) + 30;
    if (!$att['submitted_at'] && !$late) {
        $merged = (json_decode((string)$att['answers'], true) ?: []);
        foreach ($clean as $k => $v) $merged[$k] = $v;
        foreach ((array)($_POST['cleared'] ?? []) as $k) unset($merged[(int)$k]);
        q('UPDATE quiz_attempts SET answers = ? WHERE id = ? AND submitted_at IS NULL', [json_encode($merged, JSON_UNESCAPED_UNICODE), $att['id']]);
        $att['answers'] = json_encode($merged, JSON_UNESCAPED_UNICODE);
    }
    if ($action === 'save') {
        json_out(['ok' => !$att['submitted_at'] && !$late, 'saved' => date('H:i:s'), 'expired' => $late, 'error' => $att['submitted_at'] ? 'Bài đã được nộp.' : ($late ? 'Đã hết giờ làm bài.' : null)]);
    }
    if ($action === 'submit') {
        $was = (bool)val('SELECT completed_at FROM lesson_progress WHERE user_id = ? AND lesson_id = ?', [$uid, $att['lesson_id']]);
        $att = submit_attempt($att);
        $_SESSION['quiz_celebrate'] = $att['passed'] && !$was ? (int)$att['id'] : 0;
        $lt = (string)val('SELECT title FROM lessons WHERE id = ?', [$att['lesson_id']]);
        try { mail_parents_result($uid, $lt, (int)$att['percent'], (bool)$att['passed'], url('p_child', ['id' => $uid])); } catch (Throwable $e) { log_error($e); }
        redirect(url('quiz', ['attempt' => $att['id']]));
    }
    redirect(url('quiz', ['attempt' => $att['id']]));
}

/* ---------- Hiển thị ---------- */
$att = row('SELECT * FROM quiz_attempts WHERE id = ?', [input_int('attempt')]);
$l = $att ? $loadLesson((int)$att['lesson_id']) : null;
if (!$att || !$l || ($isStudent && (int)$att['user_id'] !== $uid)) { $deny(); return; }
$att = expire_if_needed($att);
$set = quiz_settings((int)$l['id']);
$layout = json_decode($att['layout'], true) ?: [];
$answers = json_decode((string)$att['answers'], true) ?: [];
$qids = array_column($layout, 'q');
$qs = [];
if ($qids) foreach (rows('SELECT * FROM questions WHERE id IN (' . in_list($qids) . ')', $qids) as $q) $qs[$q['id']] = $q;
$layout = array_values(array_filter($layout, fn($it) => isset($qs[$it['q']])));
$types = question_types();

/* ===== Đang làm bài ===== */
if (!$att['submitted_at'] && !$isStudent) {
    app_start($l['title'], 't_courses');
    echo '<div class="card">' . empty_state('timer', 'Học sinh đang làm bài này', 'Kết quả sẽ hiện ở đây sau khi học sinh nộp bài hoặc hết giờ.', '<a class="btn btn-outline" href="' . e(url('t_results', ['lesson' => $l['id']])) . '">Về bảng kết quả</a>') . '</div>';
    app_end();
    return;
}
if (!$att['submitted_at']) {
    $remain = $att['deadline_at'] ? max(0, strtotime($att['deadline_at']) - time()) : null;
    app_start($l['title'], 'learn');
    ?>
    <?php quiz_runner(['src' => 'quiz', 'require_all' => true, 'save_url' => url('quiz'), 'attempt_id' => (int)$att['id'], 'remain' => $remain, 'title' => $l['title'], 'exit_url' => url('lesson', ['id' => $l['id']]),
        'layout' => $layout, 'qs' => $qs, 'answers' => $answers, 'note' => 'Đạt từ <b>' . (int)$set['pass_percent'] . '%</b> để hoàn thành bài. Câu trả lời được lưu tự động, bạn có thể tắt máy và làm tiếp.']); ?>
    <?php
    app_end();
    return;
}

/* ===== Kết quả ===== */
$student = $isStudent ? $u : row('SELECT * FROM users WHERE id = ?', [$att['user_id']]);
$anyPass = (bool)val('SELECT 1 FROM quiz_attempts WHERE lesson_id = ? AND user_id = ? AND passed = 1 LIMIT 1', [$l['id'], $att['user_id']]);
$reveal = !$isStudent || $set['show_answers'] === 'always' || ($set['show_answers'] === 'after_pass' && $anyPass);
$used = (int)val('SELECT COUNT(*) FROM quiz_attempts WHERE lesson_id = ? AND user_id = ? AND submitted_at IS NOT NULL', [$l['id'], $att['user_id']]);
$canRetry = $isStudent && (!$set['max_attempts'] || $used < $set['max_attempts']);
$nth = (int)val('SELECT COUNT(*) FROM quiz_attempts WHERE lesson_id = ? AND user_id = ? AND id <= ? AND submitted_at IS NOT NULL', [$l['id'], $att['user_id'], $att['id']]);
$seconds = max(0, strtotime($att['submitted_at']) - strtotime($att['started_at']));
$marks = json_decode((string)$att['marks'], true) ?: [];
$correctN = 0;
foreach ($layout as $it) if (question_fraction($qs[$it['q']], $answers[$it['q']] ?? null, $marks[$it['q']] ?? null) >= (q_open($qs[$it['q']]) ? 0.5 : 0.999)) $correctN++;
$aiOn = ai_ready();
$next = null;
if ($att['passed']) {
    $seq = course_sequence((int)$l['course_id'], (int)$att['user_id']);
    $ids = array_map('intval', array_column($seq, 'id'));
    $pos = array_search((int)$l['id'], $ids, true);
    $next = $pos !== false && isset($seq[$pos + 1]) ? $seq[$pos + 1] : null;
}
// Lượt thi vượt chương: báo kết quả vượt, chỉ cho làm lại khi bài đã mở theo lộ trình
$skipRow = row('SELECT * FROM chapter_skips WHERE attempt_id = ?', [$att['id']]);
$skipOk = $skipRow && (int)$att['percent'] >= (int)$skipRow['need_pct'];
$skipLearn = null;
if ($skipRow && $isStudent) {
    $pth = course_path((int)$l['course_id'], $uid);
    foreach ($pth['seq'] as $x) if ((int)$x['id'] === (int)$l['id'] && $x['locked']) $canRetry = false;
    if (!$skipOk) $skipLearn = $pth['next'];
    if ($skipOk && !$next) { $ids = array_map('intval', array_column($pth['seq'], 'id')); $ps = array_search((int)$l['id'], $ids, true); $next = $ps !== false ? ($pth['seq'][$ps + 1] ?? null) : null; }
}
$celebrate = $isStudent && ($_SESSION['quiz_celebrate'] ?? 0) === (int)$att['id'];
unset($_SESSION['quiz_celebrate']);
$fmt = fn($x) => rtrim(rtrim(number_format((float)$x, 2, ',', ''), '0'), ',');

app_start('Kết quả · ' . $l['title'], $isStudent ? 'learn' : 't_courses');
echo crumbs($isStudent
    ? [$l['course_title'] => url('course', ['id' => $l['course_id']]), $l['title'] => url('lesson', ['id' => $l['id']]), 'Kết quả' => null]
    : ['Kết quả bài kiểm tra' => url('t_results', ['lesson' => $l['id']]), $student['name'] ?? '' => null]);
?>
<section class="card result-hero<?= $att['passed'] ? ' pass' : ' fail' ?>" data-anim<?= $celebrate ? ' data-celebrate' : '' ?>>
  <div class="ring lg" data-ring="<?= (int)$att['percent'] ?>" style="--ring-color:<?= $att['passed'] ? 'var(--green)' : 'var(--red)' ?>"><svg viewBox="0 0 120 120"><circle class="track" cx="60" cy="60" r="50"/><circle class="bar" cx="60" cy="60" r="50"/></svg><div class="ring-label"><b><?= (int)$att['percent'] ?>%</b><small><?= $fmt($att['score']) ?>/<?= $fmt($att['max_score']) ?> điểm</small></div></div>
  <div class="grow">
    <span class="badge <?= $att['passed'] ? 'b-green' : 'b-red' ?>"><?= icon($att['passed'] ? 'trophy' : 'target') ?><?= $att['passed'] ? 'Đạt yêu cầu' : 'Chưa đạt · cần ' . (int)$set['pass_percent'] . '%' ?></span>
    <h1><?= $att['passed'] ? ($att['percent'] >= 90 ? 'Xuất sắc!' : 'Làm tốt lắm!') : 'Cố lên, bạn sắp làm được rồi!' ?></h1>
    <p class="muted"><?= !$isStudent ? e($student['name'] ?? '') . ' · ' : '' ?><?= e($l['title']) ?> · Lượt <?= $nth ?><?= $set['max_attempts'] ? '/' . (int)$set['max_attempts'] : '' ?> · nộp lúc <?= e(vn_date($att['submitted_at'], true)) ?></p>
    <div class="result-stats">
      <div><b class="c-green"><?= $correctN ?></b><span>câu đúng / đạt</span></div>
      <div><b class="c-red"><?= count($layout) - $correctN ?></b><span>câu chưa đạt</span></div>
      <div><b><?= intdiv($seconds, 60) ?>:<?= sprintf('%02d', $seconds % 60) ?></b><span>thời gian làm</span></div>
    </div>
    <?php if ($skipRow): ?><div class="skip-note <?= $skipOk ? 'ok' : 'no' ?> mt-2"><?= icon($skipOk ? 'zap' : 'book-open') ?><span><?= $skipOk ? '<b>Vượt chương thành công!</b> Em đạt ' . (int)$att['percent'] . '% (cần ' . (int)$skipRow['need_pct'] . '%). Chương sau đã mở. Các bài của chương này vẫn mở để em ôn khi cần.' : '<b>Chưa vượt được chương.</b> Em đạt ' . (int)$att['percent'] . '%, cần ' . (int)$skipRow['need_pct'] . '%. Không sao, em học lần lượt các bài trong chương, nắm chắc rồi chương sau sẽ mở.' ?></span></div><?php endif; ?>
    <div class="row mt-2">
      <?php if ($isStudent): ?>
        <?php if ($skipLearn): ?><a class="btn btn-primary" href="<?= e(url('lesson', ['id' => $skipLearn['id']])) ?>"><?= icon('play-solid') ?>Vào học chương này</a><?php endif; ?>
        <?php if ($next && ($att['passed'] || $skipOk)): ?><a class="btn btn-primary" href="<?= e(url('lesson', ['id' => $next['id']])) ?>">Học bài tiếp theo<?= icon('arrow-right') ?></a><?php endif; ?>
        <?php if ($canRetry): ?>
          <form method="post" action="<?= e(url('quiz')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="start"><input type="hidden" name="lesson" value="<?= (int)$l['id'] ?>"><button class="btn <?= $att['passed'] ? 'btn-outline' : 'btn-primary' ?>" type="submit"><?= icon('rotate') ?>Làm lại</button></form>
        <?php endif; ?>
        <a class="btn btn-ghost" href="<?= e(url('lesson', ['id' => $l['id']])) ?>">Về bài học</a>
      <?php else: ?>
        <a class="btn btn-outline" href="<?= e(url('t_results', ['lesson' => $l['id']])) ?>"><?= icon('arrow-left') ?>Về bảng kết quả</a>
      <?php endif; ?>
    </div>
  </div>
</section>

<?php if ($isStudent): ?><div class="mt-3"><?= checkin_card('quiz', (int)$att['id'], 'Em thấy bài kiểm tra này thế nào?') ?></div><?php endif; ?>

<?php if ($att['needs_review']): ?>
  <div class="alert alert-info mt-3" data-anim><?= icon('timer') ?><span><b>Có câu tự luận đang chờ chấm.</b> <?= $isStudent ? 'Điểm sẽ được cập nhật khi giáo viên (hoặc AI) chấm xong, bạn sẽ nhận được thông báo.' : 'Kéo xuống câu tự luận để nhập điểm hoặc bấm "AI chấm".' ?></span></div>
<?php endif; ?>

<section class="card ai-card mt-3" data-anim data-ai-box>
  <div class="ai-card-head">
    <span class="ai-orb"><?= icon('sparkle') ?></span>
    <div class="grow"><b>Trợ lý AI nhận xét bài làm</b><span class="small muted"><?= $aiOn ? 'Phân tích điểm mạnh, phần cần ôn lại theo từng chủ đề.' : e(ai_off_message($u)) ?></span></div>
    <?php if ($aiOn): ?><button type="button" class="btn btn-ai" data-ai-action="ai_review" data-ai-url="<?= e(url('quiz')) ?>" data-attempt="<?= (int)$att['id'] ?>"><?= icon('sparkle') ?>Nhận xét bài làm</button><?php endif; ?>
  </div>
  <div class="ai-out" data-ai-out hidden></div>
</section>

<?= part_breakdown_html(part_breakdown($layout, $qs, $answers, $marks), $isStudent, cog_breakdown($layout, $qs, $answers, $marks), (float)$att['percent'] / 10) ?>

<?php if (!$reveal): ?>
  <div class="alert alert-info mt-3" data-anim><?= icon('info') ?><span><?= $set['show_answers'] === 'never' ? 'Giáo viên không cho xem đáp án của bài này. Bạn vẫn thấy câu nào đúng, câu nào sai.' : 'Đáp án và lời giải sẽ hiện khi bạn đạt từ ' . (int)$set['pass_percent'] . '% trở lên.' ?></span></div>
<?php endif; ?>

<?php quiz_review(['layout' => $layout, 'qs' => $qs, 'answers' => $answers, 'marks' => $marks, 'reveal' => $reveal, 'attempt_id' => (int)$att['id'],
    'ai_url' => $aiOn ? url('quiz') : null, 'mark_url' => $isStudent ? null : url('quiz')]); ?>
<?php app_end();
