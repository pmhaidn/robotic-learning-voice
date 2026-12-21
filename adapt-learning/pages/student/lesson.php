<?php
/** Trình xem bài học: video, slide, tài liệu, bài đọc, bài kiểm tra — tự ghi nhận tiến độ, mở khóa tuần tự */
$u = require_role('student', 'teacher', 'admin');
$id = input_int('id');
$l = row("SELECT l.*, ch.course_id, ch.title chapter_title, co.title course_title, co.teacher_id, co.status course_status, co.sequential,
                 s.name subject_name, s.color subject_color, s.icon subject_icon
            FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id
       LEFT JOIN subjects s ON s.id = co.subject_id WHERE l.id = ?", [$id]);
$isStudent = $u['role'] === 'student';
$allowed = $l && ($isStudent
    ? ($l['status'] === 'published' && $l['course_status'] === 'published' && student_can_view_course((int)$u['id'], (int)$l['course_id']))
    : can_manage_course($u, $l));
if (!$allowed && $l && $isStudent && $l['status'] === 'published' && $l['course_status'] === 'published' && (int)val('SELECT listed FROM courses WHERE id = ?', [$l['course_id']])) {
    if (is_ajax()) json_out(['ok' => false, 'error' => 'Hãy ghi danh khóa học để học bài này.'], 403);
    if ($l['is_preview'] && $l['type'] !== 'quiz') redirect(url('preview', ['id' => $id]));
    flash('info', 'Ghi danh khóa học để học bài này.');
    redirect(url('c', ['id' => $l['course_id']]));
}
if (!$allowed) {
    if (is_ajax()) json_out(['ok' => false, 'error' => 'Không có quyền.'], 403);
    http_response_code(404);
    render_error(404, 'Bài học không tồn tại hoặc bạn chưa được giao bài này.');
    return;
}
$courseId = (int)$l['course_id'];
$uid = (int)$u['id'];
// Khóa học chưa mở hoặc đã kết thúc: không học tiếp
if ($isStudent && ($gate = course_gate($courseId))) {
    if (is_ajax()) json_out(['ok' => false, 'error' => $gate], 403);
    flash('info', $gate);
    redirect(url('course', ['id' => $courseId]));
}

/* Mục lục theo thứ tự + trạng thái khóa */
$path = $isStudent ? course_path($courseId, $uid, (int)$l['sequential']) : null;
$seq = $isStudent ? $path['seq']
    : rows("SELECT l.id, l.title, l.type, l.chapter_id, l.duration_min, l.status, NULL completed_at, 0 percent, 0 locked FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id
             WHERE ch.course_id = ? ORDER BY ch.sort_order, ch.id, l.sort_order, l.id", [$courseId]);
$ids = array_map('intval', array_column($seq, 'id'));
$pos = array_search($id, $ids, true);
$me = $pos !== false ? $seq[$pos] : null;
$prev = $pos !== false && $pos > 0 ? $seq[$pos - 1] : null;
$next = $pos !== false && $pos < count($seq) - 1 ? $seq[$pos + 1] : null;

/* Ghi nhận tiến độ (gọi nền mỗi ~15 giây) */
/* Trợ lý AI của bài học */
if (is_post() && in_array(input('action'), ['tutor', 'tutor_clear'], true)) {
    verify_csrf();
    if ($l['type'] === 'quiz') json_out(['ok' => false, 'error' => 'Trợ lý AI tạm tắt ở bài kiểm tra.']);
    if ($isStudent && $me && $me['locked']) json_out(['ok' => false, 'error' => 'Bài học đang khóa.'], 403);
    if (input('action') === 'tutor_clear') {
        q('DELETE FROM ai_chats WHERE user_id = ? AND lesson_id = ?', [$uid, $id]);
        json_out(['ok' => true]);
    }
    if (!ai_ready()) json_out(['ok' => false, 'error' => ai_off_message($u)]);
    $msg = trim(mb_substr((string)($_POST['message'] ?? ''), 0, 1500));
    if ($msg === '') json_out(['ok' => false, 'error' => 'Bạn hãy nhập câu hỏi.']);
    $hist = array_reverse(rows('SELECT role, content FROM ai_chats WHERE user_id = ? AND lesson_id = ? ORDER BY id DESC LIMIT 12', [$uid, $id]));
    $grade = (string)val('SELECT g.name FROM courses co LEFT JOIN grades g ON g.id = co.grade_id WHERE co.id = ?', [$courseId]);
    $isUni = (bool)preg_match('/AI Agent|Trí tuệ nhân tạo|Giảng viên Đại học/iu', (string)($l['course_title'] ?? ''));
    $ctx = "BÀI HỌC: " . $l['title'] . " (" . lesson_type_label($l['type']) . ")\nKhóa học: " . $l['course_title'] . ' · ' . $l['chapter_title']
        . "\nMôn: " . ($l['subject_name'] ?: 'chưa rõ') . ($grade ? ' · ' . $grade : '') . "\n\nNỘI DUNG BÀI:\n" . (mb_substr(trim((string)$l['content']), 0, 5000) ?: '(bài chỉ có video/slide, không có văn bản)');
    $sys = ai_base_rules() . ($isUni
        ? "\nBạn là \"Trợ lý tập huấn AI\" — trợ lý chuyên môn lịch sự, thực chiến hỗ trợ Quý Thầy/Cô giảng viên đại học trong bài học dưới đây.\n"
          . "Nguyên tắc:\n- Xưng hô trang trọng (em – Thầy/Cô), trả lời súc tích (dưới 180 chữ), đi thẳng vào cách áp dụng thực tế.\n"
          . "- Bám sát nội dung bài học, công cụ thực hành (Gemini, NotebookLM, Zapier, Google Sheets, Manus AI) và Luật AI 134 / Thông tư 49/2026.\n"
          . "- Không bịa thông tin; nếu câu hỏi ngoài phạm vi bài, hướng dẫn ngắn gọn và gợi ý trao đổi thêm.\n\n"
        : "\nBạn là \"Trợ lý học tập\" — gia sư kiên nhẫn của học sinh" . ($grade ? ' ' . $grade : '') . " cho bài học dưới đây.\n"
          . "Nguyên tắc:\n- Trả lời ngắn gọn (thường dưới 150 chữ), dễ hiểu, có ví dụ gần gũi.\n"
          . "- Phương pháp gợi mở: khi học sinh nhờ giải bài tập, KHÔNG đưa ngay lời giải hoàn chỉnh. Hãy gợi ý bước đầu tiên và hỏi lại để học sinh tự làm; chỉ trình bày đầy đủ khi học sinh đã thử hoặc xin xem lời giải lần nữa.\n"
          . "- Bám sát nội dung bài học; câu hỏi ngoài lề việc học thì nhẹ nhàng đưa về bài.\n"
          . "- Nếu học sinh có dấu hiệu buồn bã, căng thẳng hay gặp chuyện không an toàn, hãy ân cần khuyên các em nói chuyện với thầy cô, cha mẹ hoặc người lớn tin cậy.\n"
          . "- Không thay học sinh làm bài kiểm tra; không bịa thông tin.\n\n") . $ctx;
    $turns = [];
    foreach ($hist as $h) $turns[] = ['role' => $h['role'], 'text' => $h['content']];
    $files = [];
    $fp = $l['file_path'] ? ROOT . '/' . $l['file_path'] : '';
    if (!$hist && $fp && strtolower(pathinfo($fp, PATHINFO_EXTENSION)) === 'pdf' && is_file($fp) && filesize($fp) <= 8 * 1024 * 1024) $files[] = ['mime' => 'application/pdf', 'path' => $fp];
    $turns[] = ['role' => 'user', 'text' => $msg, 'files' => $files];
    try {
        $r = ai_call('tutor', $sys, $turns, ['temperature' => 0.5, 'max_tokens' => 1200, 'fast' => true, 'timeout' => 45]);
        insert('ai_chats', ['user_id' => $uid, 'lesson_id' => $id, 'role' => 'user', 'content' => $msg]);
        insert('ai_chats', ['user_id' => $uid, 'lesson_id' => $id, 'role' => 'assistant', 'content' => $r['text']]);
        if ($isStudent) mark_study_day($uid);
        json_out(['ok' => true, 'html' => ai_render($r['text']), 'left' => ai_quota_left($u)]);
    } catch (RuntimeException $e) {
        json_out(['ok' => false, 'error' => $e->getMessage()]);
    }
}

if (is_post()) {
    verify_csrf();
    if (!$isStudent) json_out(['ok' => false, 'error' => 'Chế độ xem trước không lưu tiến độ.']);
    if ($me && $me['locked']) json_out(['ok' => false, 'error' => 'Bài học đang khóa.'], 403);
    if (input('action') !== 'progress' || $l['type'] === 'quiz') json_out(['ok' => false, 'error' => 'Yêu cầu không hợp lệ.'], 400);

    $lp = row('SELECT * FROM lesson_progress WHERE user_id = ? AND lesson_id = ?', [$uid, $id]);
    // Chống gửi khống: số giây cộng thêm không quá thời gian thật kể từ lần gửi trước (theo phiên, không bị lần tải lại trang làm lệch)
    $lastPost = (int)($_SESSION['lp_t'][$id] ?? 0);
    $elapsed = $lastPost ? time() - $lastPost : 40;
    $_SESSION['lp_t'][$id] = time();
    $sec = max(0, min(40, input_int('sec'), $elapsed + 5));
    $clientPct = max(0, min(100, input_int('pct')));
    $atEnd = input('end') === '1';
    $dur = input_int('dur');
    if ($l['type'] === 'video' && $dur > 0 && $dur < 36000 && (int)$l['media_seconds'] !== $dur) {
        q('UPDATE lessons SET media_seconds = ? WHERE id = ?', [$dur, $id]);
        $l['media_seconds'] = $dur;
    }
    $total = (int)($lp['seconds'] ?? 0) + $sec;
    if ($l['type'] === 'video' && input('mode') !== 'time') {
        // Độ phủ video do trình phát báo về; đối chiếu với thời gian xem thực tế để chống tua
        $len = (int)$l['media_seconds'];
        $plausible = $len > 0 ? (int)floor(min(100, ($total + 10) * 100 / ($len * 0.85))) : 100;
        $pct = min($clientPct, $plausible);
        $doneNow = $pct >= LESSON_DONE_PCT;
    } else {
        $req = required_seconds($l);
        $pct = (int)floor(min(100, $total * 100 / $req));
        // Học được 60% là hoàn thành, mở bài tiếp theo (không bắt cuộn tới cuối trang)
        $doneNow = $pct >= LESSON_DONE_PCT || ($atEnd && $total >= $req);
        // Xem hết video bài giảng (slide + lời giảng) là hoàn thành bài lý thuyết
        if (!$doneNow && input('lec') === '1' && $total >= 20 && lecture_data($l)) $doneNow = true;
    }
    $pct = $doneNow ? 100 : min(99, $pct);
    $wasDone = $lp && $lp['completed_at'];
    bump_progress($uid, $id, $pct, $sec);
    $just = false;
    if ($doneNow && !$wasDone) $just = complete_lesson($uid, $id);
    $p = course_progress($courseId, $uid);
    $resp = ['ok' => true, 'percent' => $wasDone ? 100 : $pct, 'completed' => $wasDone || $doneNow, 'just' => $just, 'progress' => $p];
    if ($just) {
        $resp['message'] = $p['pct'] >= 100 ? 'Xuất sắc! Bạn đã hoàn thành toàn bộ khóa học.' : ($next ? 'Hoàn thành bài học! Đã mở khóa bài tiếp theo.' : 'Hoàn thành bài học!');
        if ($next) $resp['unlock'] = (int)$next['id'];
    }
    json_out($resp);
}

/* Bài bị khóa: chỉ ra bài cần học trước */
if ($isStudent && $me && $me['locked']) {
    $blocker = $path['next'];
    $myCh = $path['chapters'][(int)$l['chapter_id']] ?? null;
    $curCh = null;
    foreach ($path['chapters'] as $c) if ($c['state'] === 'current') { $curCh = $c; break; }
    $skipNow = $curCh && !empty($curCh['skip']['need']) && ($curCh['skip']['left'] || $curCh['skip']['open']) ? $curCh['skip'] : null;
    $isUniCourse = (bool)preg_match('/AI Agent|Trí tuệ nhân tạo|Giảng viên Đại học/iu', (string)($l['course_title'] ?? ''));
    app_start($l['title'], 'learn');
    echo crumbs([$l['course_title'] => url('course', ['id' => $courseId]), $l['chapter_title'] => null]);
    ?>
    <div class="card locked-card" data-anim>
      <div class="lock-orb"><?= icon('lock') ?></div>
      <h1><?= e($l['title']) ?></h1>
      <p class="muted"><?= ($myCh['state'] ?? '') === 'locked'
          ? ($isUniCourse ? 'Chuyên đề này sẽ mở sau khi Thầy/Cô hoàn thành chuyên đề trước.' : 'Chương này mở khi em học xong chương trước' . ($path['mode'] === PATH_SKIP && isset(SKIP_NEED[$path['level'] ?? '']) ? ' hoặc thi vượt chương' : '') . '. Học chắc từng chương để không bị hổng kiến thức.')
          : ($isUniCourse ? 'Bài học này sẽ mở sau khi Thầy/Cô hoàn thành bài phía trước trong chuyên đề.' : 'Bài này mở khi em học xong bài phía trước trong chương.') ?></p>
      <?php if ($blocker): ?>
        <div class="blocker"><span class="type t-<?= e($blocker['type']) ?>"><?= icon(lesson_type_icon($blocker['type'])) ?></span><div class="grow"><small class="muted">Cần hoàn thành trước</small><b><?= e($blocker['title']) ?></b></div><?= (int)$blocker['percent'] ? '<span class="badge b-blue">' . (int)$blocker['percent'] . '%</span>' : '' ?></div>
        <a class="btn btn-primary btn-lg" href="<?= e(url('lesson', ['id' => $blocker['id']])) ?>"><?= icon('play-solid') ?>Học bài này ngay</a>
      <?php endif; ?>
      <?php if ($skipNow): ?><a class="btn btn-outline" href="<?= e($skipNow['open'] ? url('quiz', ['attempt' => $skipNow['open']]) : url('lesson', ['id' => $skipNow['lesson']])) ?>"><?= icon('zap') ?>Thi vượt chương (cần <?= (int)$skipNow['need'] ?>%)</a><?php endif; ?>
      <a class="btn btn-ghost" href="<?= e(url('course', ['id' => $courseId])) ?>">Xem lộ trình khóa học</a>
    </div>
    <?php
    app_end();
    return;
}

$lp = $isStudent ? row('SELECT * FROM lesson_progress WHERE user_id = ? AND lesson_id = ?', [$uid, $id]) : null;
if ($isStudent) {
    q('INSERT INTO lesson_progress (user_id, lesson_id, last_view_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE last_view_at = NOW()', [$uid, $id]);
    mark_study_day($uid);
}
$completed = $lp && $lp['completed_at'];
$percent = $completed ? 100 : (int)($lp['percent'] ?? 0);
$byChapter = [];
foreach ($seq as $x) $byChapter[$x['chapter_id']][] = $x;
$chapters = rows('SELECT * FROM chapters WHERE course_id = ? ORDER BY sort_order, id', [$courseId]);
$p = course_progress($courseId, $uid);

$file = $l['file_path'] && is_file(ROOT . '/' . $l['file_path']) ? $l['file_path'] : null;
$ext = $file ? strtolower(pathinfo($file, PATHINFO_EXTENSION)) : '';
$embed = embed_url($l['media_url']);
$isYoutube = $embed && str_contains($embed, 'youtube');
$nativeVideo = $l['type'] === 'video' && $file && in_array($ext, ['mp4', 'webm'], true);
$trackMode = $l['type'] === 'quiz' ? 'quiz' : ($nativeVideo ? 'video' : ($l['type'] === 'video' && $isYoutube ? 'youtube' : ($l['type'] === 'video' ? 'time' : 'read')));
$req = required_seconds($l);
$hint = [
    'video'   => 'Xem được ' . LESSON_DONE_PCT . '% video là hoàn thành và mở bài tiếp theo. Phần tua qua không được tính.',
    'youtube' => 'Xem được ' . LESSON_DONE_PCT . '% video là hoàn thành và mở bài tiếp theo. Phần tua qua không được tính.',
    'time'    => 'Học được ' . LESSON_DONE_PCT . '% là hoàn thành và mở bài tiếp theo.',
    'read'    => 'Học được ' . LESSON_DONE_PCT . '%' . (lecture_data($l) ? ' (hoặc xem hết video bài giảng)' : '') . ' là hoàn thành và mở bài tiếp theo.',
    'quiz'    => '',
][$trackMode];

if ($l['type'] === 'quiz') {
    $quiz = quiz_settings($id);
    $qcount = (int)val('SELECT COUNT(*) FROM lesson_questions WHERE lesson_id = ?', [$id]);
    $lvc = $isStudent ? lesson_level_class($id, $uid) : null;
    if ($lvc && $qcount) $qcount = count(level_quiz_filter(quiz_questions($id), $lvc['level_tag']));
    $attempts = $isStudent ? array_map('expire_if_needed', attempts_of($id, $uid)) : [];
    $done = array_values(array_filter($attempts, fn($a) => $a['submitted_at']));
    $openAtt = current(array_filter($attempts, fn($a) => !$a['submitted_at'])) ?: null;
    $best = $done ? max(array_map(fn($a) => (int)$a['percent'], $done)) : null;
    $left = $quiz['max_attempts'] ? max(0, (int)$quiz['max_attempts'] - count($done)) : null;
}

app_start($l['title'], $isStudent ? 'learn' : 't_courses');
echo crumbs([$l['course_title'] => url('course', ['id' => $courseId]), $l['chapter_title'] => null]);
?>
<div class="grid g-main"<?= $isStudent && $trackMode !== 'quiz' && !$completed ? ' data-track="' . $trackMode . '" data-track-url="' . e(url('lesson', ['id' => $id])) . '" data-required="' . $req . '" data-done-pct="' . LESSON_DONE_PCT . '" data-seconds="' . (int)($lp['seconds'] ?? 0) . '"' : '' ?>>
  <div class="stack">
    <div data-anim>
      <div class="row"><span class="badge b-blue"><?= icon(lesson_type_icon($l['type'])) ?><?= e(lesson_type_label($l['type'])) ?></span><?php if ($l['duration_min'] && $l['type'] !== 'quiz'): ?><span class="badge"><?= icon('clock') ?><?= (int)$l['duration_min'] ?> phút</span><?php endif; ?>
        <?php if (!$isStudent): ?><span class="badge b-amber"><?= icon('eye') ?>Xem trước</span><?php if ($l['status'] === 'draft'): ?><span class="badge">Nháp</span><?php endif; ?><?php endif; ?></div>
      <h1 style="font-size:26px;margin-top:10px"><?= e($l['title']) ?></h1>
    </div>
    <?php if ($l['type'] !== 'quiz' && lecture_data($l)): ?><?= lecture_block($l, preg_replace('/\s*[–-].*$/u', '', $l['course_title']), !$isStudent || (bool)$completed) ?>
    <?php elseif ($l['type'] !== 'quiz' && ($nSlides = lesson_slide_count($l['content']))): ?><div data-anim><?= slideshow_button('#lesson-notes', $l['title'], $l['course_title'] . ' · ' . $l['chapter_title'], $nSlides) ?></div><?php endif; ?>
    <?php if ($l['type'] !== 'quiz' && ($sc = aic_script($l)) && ($l['ai_review'] !== 'pending' || !$isStudent)): $ts = $isStudent ? row('SELECT step, state FROM ai_tutor_sessions WHERE user_id = ? AND lesson_id = ?', [$uid, $id]) : null; ?>
      <a class="card ai-teach-cta" href="<?= e(url('ai_learn', ['lesson' => $id])) ?>" data-anim>
        <img class="cta-robot" src="assets/img/art/robot.webp?v=<?= APP_VERSION ?>" alt="">
        <span class="grow"><b><?= $ts && $ts['state'] === 'done' ? 'Ôn lại cùng thầy AI' : ($ts ? 'Học tiếp cùng thầy AI (bước ' . min(count($sc['steps']), (int)$ts['step'] + 1) . '/' . count($sc['steps']) . ')' : 'Học cùng thầy AI') ?></b>
          <small>Thầy giảng từng ý, hỏi lại ngay để em chắc bài · <?= count($sc['steps']) ?> bước · khoảng <?= max(5, count($sc['steps']) * 3) ?> phút</small></span>
        <span class="btn btn-ai"><?= icon('play-solid') ?><?= $ts ? 'Tiếp tục' : 'Bắt đầu' ?></span>
      </a>
    <?php endif; ?>

    <?php /* ----- Khu vực trình chiếu ----- */ ?>
    <?php if ($l['type'] === 'video'): ?>
      <div class="player" data-anim>
        <?php if ($nativeVideo): ?>
          <video controls preload="metadata" playsinline data-track-video src="<?= e($file) ?>#t=0.5"></video>
        <?php elseif ($embed): ?>
          <div class="skeleton" style="position:absolute;inset:0"></div>
          <iframe<?= $isYoutube ? ' data-track-yt' : '' ?> src="<?= e($embed) ?>" title="<?= e($l['title']) ?>" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen loading="lazy"></iframe>
        <?php else: ?>
          <div class="player-empty"><span class="big-play"><?= icon('play-solid') ?></span><b style="color:#fff">Video đang được cập nhật</b><span class="small">Giáo viên chưa tải video cho bài này.</span></div>
        <?php endif; ?>
      </div>
    <?php elseif (in_array($l['type'], ['slide', 'document'], true)): ?>
      <?php if ($file && $ext === 'pdf'): ?>
        <div class="player doc skeleton" data-anim><iframe src="<?= e($file) ?>#view=FitH" title="<?= e($l['title']) ?>"></iframe></div>
      <?php elseif ($embed): ?>
        <div class="player skeleton" data-anim><iframe src="<?= e($embed) ?>" title="<?= e($l['title']) ?>" allowfullscreen loading="lazy"></iframe></div>
      <?php endif; ?>
      <?php if ($file): ?>
        <div class="card card-pad row" data-anim style="gap:16px">
          <span class="subject-tile" style="--c:<?= $l['type'] === 'slide' ? '#C2410C' : '#1C7C54' ?>"><?= icon($l['type'] === 'slide' ? 'presentation' : 'file') ?></span>
          <div class="grow" style="min-width:200px"><b class="ellipsis" style="display:block"><?= e($l['file_name'] ?: basename($file)) ?></b><span class="muted small"><?= strtoupper(e($ext)) ?> · <?= e(file_size_label($file)) ?><?= $ext !== 'pdf' ? ' · Tải về để mở bằng PowerPoint / Word' : '' ?></span></div>
          <a class="btn btn-outline" href="<?= e($file) ?>" download="<?= e($l['file_name'] ?: basename($file)) ?>"><?= icon('download') ?>Tải về</a>
        </div>
      <?php elseif (!$embed): ?>
        <div class="card"><?= empty_state('file', 'Tài liệu đang được cập nhật', 'Giáo viên chưa tải tệp cho bài này.') ?></div>
      <?php endif; ?>
    <?php elseif ($l['type'] === 'quiz'): ?>
      <section class="card quiz-intro" data-anim>
        <div class="quiz-intro-head">
          <span class="quiz-badge"><?= icon('quiz') ?></span>
          <?php $isSkip = $isStudent && !empty($me['skip']); $skipNeed = (int)($path['chapters'][(int)$l['chapter_id']]['skip']['need'] ?? 80); ?>
          <div class="grow"><h2><?= $isSkip ? 'Thi vượt chương · chấm điểm tự động' : 'Bài kiểm tra · chấm điểm tự động' ?></h2><p class="muted small"><?= $isSkip ? 'Đạt từ <b>' . $skipNeed . '%</b> là vượt chương, mở chương sau.' : 'Cần đạt từ <b>' . (int)$quiz['pass_percent'] . '%</b> để hoàn thành' . ($next ? ' và mở khóa bài tiếp theo' : '') . '.' ?></p>
            <?php if ($isSkip): ?><div class="skip-note mt-2"><?= icon('zap') ?><span>Em chưa học hết chương này nhưng được làm bài kiểm tra cuối chương. Đạt từ <b><?= $skipNeed ?>%</b> thì chương sau mở luôn; chưa đạt thì học tiếp từng bài. Chỉ có <?= SKIP_TRIES ?> lượt thi vượt.</span></div><?php endif; ?>
                        <?php if (!empty($lvc)): ?><p class="small mt-1"><?= level_badge($lvc['level_tag']) ?> Đề dành cho lớp <?= e(lv_label($lvc['level_tag'])) ?>: <?= e(lv_mix_text($lvc['level_tag'])) ?>, xếp từ dễ đến khó. Làm tốt <?= LV_FAST_N ?> bài liên tiếp (từ <?= LV_FAST_UP ?>%) là được lên lớp.</p><?php endif; ?></div>
          <?php if ($isStudent && $best !== null): ?>
            <div class="ring sm" data-ring="<?= $best ?>" style="--ring-color:<?= $best >= $quiz['pass_percent'] ? 'var(--green)' : 'var(--amber)' ?>"><svg viewBox="0 0 120 120"><circle class="track" cx="60" cy="60" r="50"/><circle class="bar" cx="60" cy="60" r="50"/></svg><div class="ring-label"><b><?= $best ?>%</b><small>cao nhất</small></div></div>
          <?php endif; ?>
        </div>
        <div class="quiz-facts">
          <div><?= icon('help') ?><b><?= $qcount ?></b><span>câu hỏi</span></div>
          <div><?= icon('timer') ?><b><?= $quiz['time_limit_min'] ? (int)$quiz['time_limit_min'] . ' phút' : 'Không giới hạn' ?></b><span>thời gian</span></div>
          <div><?= icon('target') ?><b><?= $isSkip ? $skipNeed : (int)$quiz['pass_percent'] ?>%</b><span><?= $isSkip ? 'điểm để vượt' : 'điểm đạt' ?></span></div>
          <div><?= icon('rotate') ?><b><?= $isSkip ? SKIP_TRIES . ' lượt' : ($quiz['max_attempts'] ? ($isStudent ? count($done) . '/' . (int)$quiz['max_attempts'] : (int)$quiz['max_attempts']) : 'Không giới hạn') ?></b><span><?= $isSkip ? 'thi vượt' : 'lượt làm' ?></span></div>
        </div>
        <?php if ($isStudent): ?>
          <div class="quiz-cta">
            <?php if (!$qcount): ?>
              <div class="alert alert-info"><?= icon('info') ?><span>Giáo viên đang soạn câu hỏi cho bài này.</span></div>
            <?php elseif ($openAtt): ?>
              <a class="btn btn-primary btn-lg" href="<?= e(url('quiz', ['attempt' => $openAtt['id']])) ?>"><?= icon('play-solid') ?>Tiếp tục làm bài</a>
              <span class="muted small">Bạn có một lượt đang làm dở<?= $openAtt['deadline_at'] ? ', hạn nộp ' . e(date('H:i', strtotime($openAtt['deadline_at']))) : '' ?>.</span>
            <?php elseif ($left === 0): ?>
              <div class="alert <?= $completed ? 'alert-ok' : 'alert-error' ?>"><?= icon($completed ? 'check-circle' : 'alert') ?><span><?= $completed ? 'Bạn đã hoàn thành bài kiểm tra.' : 'Bạn đã dùng hết lượt làm bài. Hãy liên hệ giáo viên để được làm thêm.' ?></span></div>
            <?php else: ?>
              <form method="post" action="<?= e(url('quiz')) ?>"<?= $quiz['time_limit_min'] ? ' data-confirm="Bài có thời gian ' . (int)$quiz['time_limit_min'] . ' phút và bắt đầu tính giờ ngay khi bấm. Bạn đã sẵn sàng?"' : '' ?>>
                <?= csrf_field() ?><input type="hidden" name="action" value="start"><input type="hidden" name="lesson" value="<?= $id ?>">
                <button class="btn btn-primary btn-lg" type="submit"><?= icon($isSkip ? 'zap' : ($done ? 'rotate' : 'play-solid')) ?><?= $isSkip ? 'Bắt đầu thi vượt' : ($done ? ($completed ? 'Làm lại để nâng điểm' : 'Làm lại') : 'Bắt đầu làm bài') ?></button>
              </form>
              <?php if ($left !== null): ?><span class="muted small">Còn <?= $left ?> lượt làm.</span><?php endif; ?>
            <?php endif; ?>
          </div>
          <?php if ($done): ?>
            <div class="table-wrap"><table class="table">
              <thead><tr><th>Lượt</th><th>Thời gian nộp</th><th>Điểm</th><th>Kết quả</th><th></th></tr></thead>
              <tbody>
              <?php foreach ($done as $i => $a): ?>
                <tr><td>#<?= count($done) - $i ?></td><td class="small muted"><?= e(vn_date($a['submitted_at'], true)) ?></td>
                  <td><b><?= rtrim(rtrim(number_format((float)$a['score'], 2, ',', ''), '0'), ',') ?>/<?= rtrim(rtrim(number_format((float)$a['max_score'], 2, ',', ''), '0'), ',') ?></b> <span class="muted small">· <?= (int)$a['percent'] ?>%</span></td>
                  <td><?= $a['passed'] ? '<span class="badge b-green">' . icon('check') . 'Đạt</span>' : '<span class="badge b-red">Chưa đạt</span>' ?></td>
                  <td class="text-right"><a class="btn btn-sm btn-ghost" href="<?= e(url('quiz', ['attempt' => $a['id']])) ?>">Xem bài<?= icon('chevron-right') ?></a></td></tr>
              <?php endforeach; ?>
              </tbody></table></div>
          <?php endif; ?>
        <?php else: ?>
          <div class="quiz-cta"><a class="btn btn-primary" href="<?= e(url('t_results', ['lesson' => $id])) ?>"><?= icon('chart') ?>Xem kết quả của học sinh</a><a class="btn btn-outline" href="<?= e(url('t_lesson', ['id' => $id])) ?>"><?= icon('edit') ?>Sửa câu hỏi & cài đặt</a></div>
        <?php endif; ?>
      </section>
    <?php endif; ?>

    <?php if (trim((string)$l['content']) !== ''): ?>
      <article class="card card-pad reading" id="lesson-notes" data-anim><?php if ($l['type'] !== 'text'): ?><h3 class="notes-h" style="margin-top:0"><?= $l['type'] === 'quiz' ? 'Hướng dẫn làm bài' : 'Ghi chú bài học' ?></h3><?php endif; ?><?= render_text($l['content']) ?></article>
    <?php elseif ($l['type'] === 'text'): ?>
      <div class="card"><?= empty_state('text', 'Bài đọc chưa có nội dung') ?></div>
    <?php endif; ?>

    <div class="card card-pad lesson-nav" data-anim data-end-marker>
      <?php if ($prev): ?><a class="btn btn-ghost" href="<?= e(url('lesson', ['id' => $prev['id']])) ?>"><?= icon('arrow-left') ?>Bài trước</a><?php else: ?><span></span><?php endif; ?>
      <div class="row">
        <?php if ($isStudent && $l['type'] !== 'quiz'): ?>
          <div class="auto-progress<?= $completed ? ' done' : '' ?>" data-auto-progress title="<?= e($hint) ?>">
            <span class="ap-ring" style="--p:<?= $percent ?>"><span><?= $completed ? icon('check') : '' ?></span></span>
            <span class="ap-text"><b data-ap-label><?= $completed ? 'Đã hoàn thành' : 'Đã học ' . $percent . '%' ?></b><small data-ap-hint><?= $completed ? 'Hệ thống đã ghi nhận' : e($hint) ?></small></span>
          </div>
        <?php elseif (!$isStudent): ?>
          <a class="btn btn-outline" href="<?= e(url('t_lesson', ['id' => $id])) ?>"><?= icon('edit') ?>Sửa bài này</a>
        <?php endif; ?>
        <?php if ($next): $nextLocked = $isStudent && !empty($next['locked']); ?>
          <a class="btn btn-dark<?= $nextLocked ? ' is-locked' : '' ?>" href="<?= e(url('lesson', ['id' => $next['id']])) ?>" data-next-btn<?= $nextLocked ? ' aria-disabled="true"' : '' ?>><?= $nextLocked ? icon('lock') : '' ?>Bài tiếp<?= icon('arrow-right') ?></a>
        <?php endif; ?>
      </div>
    </div>
    <?php $isUniCourse = (bool)preg_match('/AI Agent|Trí tuệ nhân tạo|Giảng viên Đại học/iu', (string)($l['course_title'] ?? '')); ?>
    <?php if ($isStudent && $l['type'] !== 'quiz'): ?><?= checkin_card('lesson', (int)$id, $isUniCourse ? 'Thầy/Cô đánh giá bài học này thế nào?' : 'Em thấy bài học này thế nào?') ?><?php endif; ?>
  </div>

  <aside class="stack" style="position:sticky;top:92px">
    <div class="card" data-anim>
      <div class="card-head" style="flex-direction:column;align-items:stretch;gap:10px">
        <div class="row" style="flex-wrap:nowrap"><?= subject_tile($l['subject_icon'], $l['subject_color'], 'sm') ?><b class="grow ellipsis"><?= e($l['course_title']) ?></b></div>
        <?php if ($isStudent): ?><div><div class="row-between small" style="margin-bottom:6px"><span class="muted">Tiến độ khóa học</span><b data-course-progress-label><?= $p['done'] ?>/<?= $p['total'] ?> bài · <?= $p['pct'] ?>%</b></div><div data-course-progress class="progress"><span style="--w:<?= $p['pct'] ?>%"></span></div></div><?php endif; ?>
      </div>
      <div style="max-height:60vh;overflow-y:auto">
        <?php foreach ($chapters as $ch): if (empty($byChapter[$ch['id']])) continue; ?>
          <div class="small muted" style="padding:12px 18px 4px;font-weight:600"><?= e($ch['title']) ?></div>
          <?php foreach ($byChapter[$ch['id']] as $x): $lk = $isStudent && $x['locked']; ?>
            <a class="lesson-row<?= (int)$x['id'] === $id ? ' current' : '' ?><?= $lk ? ' locked' : '' ?>" href="<?= e(url('lesson', ['id' => $x['id']])) ?>" data-lesson-row="<?= (int)$x['id'] ?>" style="padding:10px 18px">
              <span class="type t-<?= e($x['type']) ?>" style="width:30px;height:30px"><?= icon(lesson_type_icon($x['type'])) ?></span>
              <span class="title small"><?= e($x['title']) ?></span>
              <?php if ($isStudent): ?><?= $x['completed_at'] ? '<span class="done-ic">' . icon('check') . '</span>' : ($lk ? '<span class="lock-ic">' . icon('lock') . '</span>' : ((int)$x['percent'] > 0 ? '<span class="mini-ring" style="--p:' . (int)$x['percent'] . '"></span>' : '<span class="todo-ic"></span>')) ?><?php endif; ?>
            </a>
          <?php endforeach; ?>
        <?php endforeach; ?>
      </div>
    </div>
  </aside>
</div>
<?php if ($l['type'] !== 'quiz'): $chat = rows('SELECT role, content FROM ai_chats WHERE user_id = ? AND lesson_id = ? ORDER BY id DESC LIMIT 30', [$uid, $id]); $chat = array_reverse($chat); $aiOn = ai_ready(); ?>
<button type="button" class="tutor-fab" data-tutor-open aria-label="Hỏi trợ lý AI"><span class="ai-orb"><?= icon('sparkle') ?></span><span class="tutor-fab-text">Hỏi trợ lý AI</span></button>
<aside class="tutor" data-tutor data-url="<?= e(url('lesson', ['id' => $id])) ?>" aria-label="Trợ lý AI" hidden>
  <header class="tutor-head">
    <span class="ai-orb"><?= icon('sparkle') ?></span>
    <div class="grow"><b>Trợ lý học tập AI</b><small><?= e(mb_strimwidth($l['title'], 0, 46, '…')) ?></small></div>
    <button type="button" class="btn btn-sm btn-icon btn-ghost" data-tutor-clear title="Xóa cuộc trò chuyện" aria-label="Xóa cuộc trò chuyện"><?= icon('trash') ?></button>
    <button type="button" class="btn btn-sm btn-icon btn-ghost" data-tutor-close aria-label="Đóng"><?= icon('x') ?></button>
  </header>
  <div class="tutor-body" data-tutor-body>
    <div class="msg bot"><div class="bubble"><?= $aiOn ? 'Chào ' . e(first_name($u['name'])) . '! Mình là trợ lý AI của bài <b>' . e($l['title']) . '</b>. Bạn chưa hiểu chỗ nào, cứ hỏi nhé — mình sẽ gợi ý từng bước để bạn tự làm được.' : e(ai_off_message($u)) ?></div></div>
    <?php foreach ($chat as $c): ?>
      <div class="msg <?= $c['role'] === 'user' ? 'me' : 'bot' ?>"><div class="bubble"><?= $c['role'] === 'user' ? nl2br(e($c['content'])) : ai_render($c['content']) ?></div></div>
    <?php endforeach; ?>
  </div>
  <?php if ($aiOn): ?>
  <div class="tutor-suggest" data-tutor-suggest>
    <?php foreach (['Tóm tắt bài này giúp mình', 'Giải thích lại phần khó nhất', 'Cho mình 3 câu hỏi tự luyện', 'Cho một ví dụ thực tế'] as $sg): ?><button type="button" class="chip-btn" data-tutor-say><?= e($sg) ?></button><?php endforeach; ?>
  </div>
  <form class="tutor-input" data-tutor-form data-no-loading>
    <textarea name="message" rows="1" maxlength="1500" placeholder="Nhập câu hỏi… (Enter để gửi)" aria-label="Câu hỏi"></textarea>
    <button class="btn btn-ai btn-icon" type="submit" aria-label="Gửi"><?= icon('send') ?></button>
  </form>
  <?php endif; ?>
</aside>
<?php endif; ?>
<?php app_end();
