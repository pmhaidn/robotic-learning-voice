<?php
/** Học cùng thầy AI: giảng từng ý → hỏi kiểm tra → sai thì gợi ý, giảng lại cách khác và hỏi câu tương tự → đúng thì sang ý mới */
$u = require_role('student', 'teacher', 'admin');
$uid = (int)$u['id'];
$lid = input_int('lesson');
$l = row("SELECT l.*, ch.course_id, ch.title chapter_title, co.title course_title, co.teacher_id, co.status course_status, s.name subject_name
            FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id LEFT JOIN subjects s ON s.id = co.subject_id WHERE l.id = ?", [$lid]);
$isStudent = $u['role'] === 'student';
$allowed = $l && ($isStudent ? ($l['status'] === 'published' && $l['course_status'] === 'published' && student_can_view_course($uid, (int)$l['course_id']) && aic_can_teach($l) && !lesson_is_locked((int)$l['course_id'], $lid, $uid)) : can_manage_course($u, $l));
$script = $l ? aic_script($l) : null;
if (!$allowed || !$script) {
    if (is_ajax()) json_out(['ok' => false, 'error' => 'Bài này chưa có thầy AI dạy.'], 404);
    http_response_code(404); render_error(404, 'Bài này chưa có thầy AI dạy hoặc em chưa được mở bài.'); return;
}
if ($isStudent && ($gate = course_gate((int)$l['course_id']))) {
    if (is_ajax()) json_out(['ok' => false, 'error' => $gate], 403);
    flash('info', $gate); redirect(url('course', ['id' => $l['course_id']]));
}
$steps = $script['steps'];
$N = count($steps);
$self = url('ai_learn', ['lesson' => $lid]);

/** Một mục trong cuộc học: ai | me | ok | bad | hint | sum */
$item = fn(string $who, string $html, string $kind = '') => ['w' => $who, 'k' => $kind, 'h' => $html];
$explainItem = fn(int $i) => $item('ai', '<div class="tl-step">Ý ' . ($i + 1) . '/' . $N . ' · ' . e($steps[$i]['title']) . '</div>' . render_text($steps[$i]['explain']), 'explain');

$sess = row('SELECT * FROM ai_tutor_sessions WHERE user_id = ? AND lesson_id = ?', [$uid, $lid]);
$start = function () use ($uid, $lid, $l, $script, $item, $explainItem): array {
    q('DELETE FROM ai_tutor_sessions WHERE user_id = ? AND lesson_id = ?', [$uid, $lid]);
    $intro = $item('ai', '<p>Chào em! Hôm nay thầy cùng em học <b>' . e($l['title']) . '</b>.' . ($script['goal'] ? ' Mục tiêu: ' . e($script['goal']) : '') . '</p><p class="small muted">Thầy giảng từng ý, sau mỗi ý thầy hỏi em một câu. Chưa hiểu chỗ nào em cứ bấm "Hỏi thầy" nhé.</p>', 'intro');
    insert('ai_tutor_sessions', ['user_id' => $uid, 'lesson_id' => $lid, 'history' => json_encode([$intro, $explainItem(0)], JSON_UNESCAPED_UNICODE)]);
    return row('SELECT * FROM ai_tutor_sessions WHERE user_id = ? AND lesson_id = ?', [$uid, $lid]);
};
if (!$sess) $sess = $start();

/** Câu hỏi kiểm tra đang chờ (câu giảng lại của AI nếu có) */
$currentCheck = function (array $s) use ($steps): ?array {
    if ($s['state'] === 'done') return null;
    $alt = json_decode((string)$s['alt_check'], true);
    return $alt ?: ($steps[(int)$s['step']]['check'] ?? null);
};
$cardHtml = function (array $s) use ($currentCheck, $steps, $N, $l, $isStudent, $self): string {
    if ($s['state'] === 'done') {
        $next = $isStudent ? next_lesson_for_course((int)$l['course_id'], (int)$s['user_id']) : null;
        return '<div class="tl-card done"><b>Em đã học xong bài!</b><div class="row mt-2"><a class="btn btn-primary" href="' . e($next ? url('lesson', ['id' => $next]) : url('course', ['id' => $l['course_id']])) . '">' . icon('arrow-right') . ($next ? 'Bài tiếp theo' : 'Về khóa học') . '</a>'
            . '<a class="btn btn-ghost" href="' . e(url('lesson', ['id' => $l['id']])) . '">' . icon('book-open') . 'Xem lại bài đọc</a><button type="button" class="btn btn-ghost" data-tl="restart">' . icon('refresh') . 'Học lại từ đầu</button></div></div>';
    }
    $c = $currentCheck($s);
    if (!$c) return '<div class="tl-card"><button type="button" class="btn btn-primary btn-lg" data-tl="next">' . icon('check') . 'Em hiểu rồi, học tiếp</button><button type="button" class="btn btn-ghost" data-tl="again">' . icon('refresh') . 'Thầy giảng lại giúp em</button></div>';
    $h = '<div class="tl-card"><div class="tl-q"><span class="tl-qtag">' . (json_decode((string)$s['alt_check'], true) ? 'Câu tương tự' : 'Câu hỏi kiểm tra') . '</span>' . rich_text($c['question']) . '</div>';
    if ($c['type'] === 'single') {
        $h .= '<div class="tl-opts">';
        foreach ($c['options'] as $i => $o) $h .= '<button type="button" class="tl-opt" data-tl="answer" data-val="' . $i . '"><span class="choice-key">' . chr(65 + $i) . '</span><span>' . rich_text($o, true) . '</span></button>';
        $h .= '</div>';
    } else {
        $h .= '<form class="tl-short" data-tl-form data-no-loading><label class="sr" for="tl-ans">Câu trả lời</label><input id="tl-ans" type="text" name="value" autocomplete="off" placeholder="Nhập câu trả lời…" required><button class="btn btn-primary" type="submit">' . icon('send') . 'Trả lời</button></form>';
    }
    return $h . '<div class="tl-tools"><button type="button" class="btn btn-ghost btn-sm" data-tl="again">' . icon('refresh') . 'Em chưa hiểu, thầy giảng lại</button></div></div>';
};
$progress = fn(array $s) => $s['state'] === 'done' ? 100 : (int)round((int)$s['step'] * 100 / $N);

if (is_post()) {
    verify_csrf();
    $action = input('action');
    $s = $sess;
    $hist = json_decode((string)$s['history'], true) ?: [];
    $new = [];
    $log = function (bool $ok, bool $alt) use ($lid, $uid, $s) { insert('ai_step_log', ['lesson_id' => $lid, 'user_id' => $uid, 'step' => (int)$s['step'], 'correct' => $ok ? 1 : 0, 'alt' => $alt ? 1 : 0]); };
    $advance = function () use (&$s, &$new, $N, $steps, $item, $explainItem, $uid, $lid, $isStudent, $script) {
        $s['step'] = (int)$s['step'] + 1; $s['tries'] = 0; $s['alt_check'] = null;
        if ($s['step'] < $N) { $new[] = $explainItem($s['step']); return; }
        $s['state'] = 'done'; $s['finished_at'] = date('Y-m-d H:i:s');
        $first = (int)$s['first_ok']; $asked = count(array_filter($steps, fn($x) => !empty($x['check'])));
        $msg = $asked ? ($first >= $asked ? 'Tuyệt vời! Em trả lời đúng ngay <b>tất cả ' . $asked . '/' . $asked . '</b> câu.' : 'Em trả lời đúng ngay lần đầu <b>' . $first . '/' . $asked . '</b> câu. ' . ($first >= $asked * 0.6 ? 'Khá lắm!' : 'Em nên đọc lại bài và làm bài luyện tập nhé.')) : 'Em đã học hết các ý của bài.';
        $new[] = $item('ai', '<div class="tl-step">Tổng kết</div><p>' . $msg . '</p>' . ($script['summary'] ? render_text("**Ghi nhớ:**\n\n" . $script['summary']) : ''), 'sum');
        if ($isStudent) { complete_lesson($uid, $lid); award_xp($uid, 'ailearn', $lid, 5 + (int)$s['first_ok']); }
    };
    try {
        if ($action === 'restart') { $start(); json_out(['ok' => true, 'reload' => true]); }
        if ($s['state'] === 'done' && $action !== 'ask') json_out(['ok' => true, 'reload' => true]);
        $step = $steps[(int)$s['step']] ?? end($steps);
        if ($action === 'answer') {
            $c = $currentCheck($s);
            if (!$c) json_out(['ok' => false, 'error' => 'Không có câu hỏi.']);
            $isAlt = (bool)json_decode((string)$s['alt_check'], true);
            $val = (string)($_POST['value'] ?? '');
            $shown = $c['type'] === 'single' ? '<b>' . chr(65 + (int)$val) . '.</b> ' . rich_text($c['options'][(int)$val] ?? '', true) : e(mb_substr($val, 0, 200));
            $new[] = $item('me', $shown);
            $ok = aic_check_answer($c, $val);
            $log($ok, $isAlt);
            $rightText = $c['type'] === 'single' ? chr(65 + (int)$c['answer']) . '. ' . $c['options'][(int)$c['answer']] : implode(' hoặc ', (array)$c['answer']);
            if ($ok) {
                if (!$isAlt && (int)$s['tries'] === 0) $s['first_ok'] = (int)$s['first_ok'] + 1;
                $praise = ['Chính xác!', 'Đúng rồi, giỏi lắm!', 'Rất tốt!', 'Chuẩn luôn!', 'Tuyệt vời!'][random_int(0, 4)];
                $new[] = $item('ai', '<p><b>' . $praise . '</b> ' . ($c['why'] ? rich_text($c['why'], true) : '') . '</p>', 'ok');
                $advance();
            } else {
                $s['wrong'] = (int)$s['wrong'] + 1;
                $s['tries'] = (int)$s['tries'] + 1;
                if (!$isAlt && (int)$s['tries'] === 1) {
                    $new[] = $item('ai', '<p><b>Chưa đúng rồi.</b> ' . ($c['hint'] ? 'Gợi ý: ' . rich_text($c['hint'], true) : 'Em đọc kỹ lại câu hỏi và thử lần nữa nhé.') . '</p>', 'hint');
                } elseif (!$isAlt) {
                    $re = null;
                    if (ai_ready()) { try { $re = aic_reteach($l, $step, $c, $val, $u); } catch (Throwable $e) { $re = null; } }
                    if ($re && $re['reteach'] !== '' && $re['check']) {
                        $new[] = $item('ai', '<p class="small muted">Không sao, thầy giảng lại theo cách khác nhé:</p>' . render_text($re['reteach']), 'reteach');
                        $s['alt_check'] = json_encode($re['check'], JSON_UNESCAPED_UNICODE);
                        $s['tries'] = 0;
                    } else {
                        $new[] = $item('ai', '<p>Đáp án đúng là <b>' . rich_text($rightText, true) . '</b>. ' . ($c['why'] ? rich_text($c['why'], true) : '') . '</p><p class="small muted">Em ghi nhớ ý này rồi mình học tiếp nhé.</p>', 'bad');
                        $advance();
                    }
                } else {
                    $new[] = $item('ai', '<p>Đáp án đúng là <b>' . rich_text($rightText, true) . '</b>. ' . ($c['why'] ? rich_text($c['why'], true) : '') . '</p><p class="small muted">Ý này hơi khó, em xem lại phần bài đọc sau nhé. Mình học tiếp!</p>', 'bad');
                    $advance();
                }
            }
        } elseif ($action === 'next') {
            $advance();
        } elseif ($action === 'again' || $action === 'ask') {
            if (!ai_ready()) json_out(['ok' => false, 'error' => ai_off_message($u)]);
            $qtext = $action === 'again' ? 'Em chưa hiểu ý này. Thầy giảng lại dễ hiểu hơn, có ví dụ khác giúp em.' : trim((string)($_POST['question'] ?? ''));
            if ($qtext === '') json_out(['ok' => false, 'error' => 'Em muốn hỏi gì?']);
            $new[] = $item('me', $action === 'again' ? 'Em chưa hiểu, thầy giảng lại giúp em ạ.' : e(mb_substr($qtext, 0, 600)));
            $new[] = $item('ai', ai_render(aic_ask($l, $step, $qtext, $u)), 'chat');
        }
    } catch (RuntimeException $e) {
        json_out(['ok' => false, 'error' => $e->getMessage()]);
    }
    $hist = array_slice(array_merge($hist, $new), -160);
    q('UPDATE ai_tutor_sessions SET step = ?, tries = ?, alt_check = ?, history = ?, first_ok = ?, wrong = ?, state = ?, finished_at = ? WHERE id = ?',
        [$s['step'], $s['tries'], $s['alt_check'], json_encode($hist, JSON_UNESCAPED_UNICODE), $s['first_ok'], $s['wrong'], $s['state'], $s['finished_at'], $s['id']]);
    $html = '';
    foreach ($new as $it) $html .= aic_item_html($it);
    json_out(['ok' => true, 'html' => $html, 'card' => $cardHtml($s), 'progress' => $progress($s), 'step' => min($N, (int)$s['step'] + 1), 'done' => $s['state'] === 'done']);
}

$hist = json_decode((string)$sess['history'], true) ?: [];
app_start('Học cùng thầy AI · ' . $l['title'], $isStudent ? 'learn' : 't_courses');
echo crumbs([$l['course_title'] => url('course', ['id' => $l['course_id']]), $l['title'] => url('lesson', ['id' => $lid]), 'Học cùng thầy AI' => null]);
?>
<div class="tl-shell" data-tl-shell data-url="<?= e($self) ?>">
  <header class="tl-head card" data-anim>
    <img class="tl-robot" src="assets/img/art/robot.webp?v=<?= APP_VERSION ?>" alt="">
    <div class="grow"><b>Thầy AI · <?= e($l['title']) ?></b><div class="small muted"><?= e($l['subject_name'] ?? '') ?> · <?= $N ?> ý · hỏi lại sau mỗi ý</div>
      <div class="tl-dots" data-tl-dots><?php for ($i = 0; $i < $N; $i++): ?><span class="<?= $sess['state'] === 'done' || $i < (int)$sess['step'] ? 'done' : ($i === (int)$sess['step'] ? 'on' : '') ?>" title="<?= e($steps[$i]['title']) ?>"></span><?php endfor; ?></div></div>
    <a class="btn btn-ghost btn-sm" href="<?= e(url('lesson', ['id' => $lid])) ?>"><?= icon('book-open') ?><span class="hide-sm">Bài đọc</span></a>
  </header>
  <div class="tl-feed" data-tl-feed><?php foreach ($hist as $it) echo aic_item_html($it); ?></div>
  <div class="tl-card-wrap" data-tl-card><?= $cardHtml($sess) ?></div>
  <form class="tl-ask card" data-tl-ask data-no-loading>
    <label class="sr" for="tl-q">Hỏi thầy</label>
    <input id="tl-q" type="text" name="question" maxlength="600" placeholder="Hỏi thầy bất cứ điều gì về bài này…" autocomplete="off">
    <button class="btn btn-ai" type="submit"><?= icon('send') ?><span class="hide-sm">Hỏi thầy</span></button>
  </form>
</div>
<?php app_end();
