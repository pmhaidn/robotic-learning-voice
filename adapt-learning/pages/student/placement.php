<?php
/** Học sinh: bài test đầu vào — danh sách, làm bài, kết quả xếp loại, gợi ý lớp */
$u = require_role('student');
$uid = (int)$u['id'];

if (is_post()) {
    verify_csrf();
    $action = input('action');
    if ($action === 'start') {
        $t = row("SELECT * FROM placement_tests WHERE id = ? AND status = 'published'", [input_int('test')]);
        if (!$t) { flash('error', 'Bài test không tồn tại.'); redirect(url('placement')); }
        // Khóa học đang bán có phí: phải mua trước khi làm bài test xếp lớp
        foreach (adaptive_courses_for($u) as $ac) if (!empty($ac['buy']) && (int)($ac['test']['id'] ?? 0) === (int)$t['id']) {
            flash('info', 'Em cần mua khóa học "' . $ac['title'] . '" trước, sau đó làm bài kiểm tra đầu vào để được xếp lớp.');
            redirect(url('checkout', ['course' => $ac['id']]));
        }
        $done = row('SELECT id FROM placement_attempts WHERE test_id = ? AND user_id = ? AND submitted_at IS NOT NULL', [$t['id'], $uid]);
        if ($done) redirect(url('placement', ['attempt' => $done['id']]));
        $open = row('SELECT id FROM placement_attempts WHERE test_id = ? AND user_id = ? AND submitted_at IS NULL', [$t['id'], $uid]);
        $aid = $open ? (int)$open['id'] : placement_start($t, $uid);
        redirect(url('placement', ['attempt' => $aid]));
    }
    $att = row('SELECT * FROM placement_attempts WHERE id = ? AND user_id = ?', [input_int('attempt'), $uid]);
    if (!$att) json_out(['ok' => false, 'error' => 'Không tìm thấy bài làm.'], 404);
    if ($action === 'join') {
        $t = row('SELECT * FROM placement_tests WHERE id = ?', [$att['test_id']]);
        $ok = array_filter(placement_suggest_classes($t, $att['level'], $uid), fn($c) => (int)$c['id'] === input_int('class'));
        if ($ok) {
            $c = reset($ok);
            q('INSERT IGNORE INTO class_students (class_id, student_id) VALUES (?, ?)', [$c['id'], $uid]);
            if ($c['teacher_id']) notify([(int)$c['teacher_id']], $u['name'] . ' đã vào lớp ' . $c['name'], 'Theo gợi ý sau bài test đầu vào (' . lv_label($att['level']) . ' · ' . $att['percent'] . '%).', url('t_class', ['id' => $c['id']]), 'class');
            flash('success', 'Bạn đã vào lớp ' . $c['name'] . '. Chúc bạn học tốt!');
            redirect(url('class', ['id' => $c['id']]));
        }
        flash('error', 'Không vào được lớp này.');
        redirect(url('placement', ['attempt' => $att['id']]));
    }
    if ($action === 'ai_comment') {
        if (!$att['submitted_at']) json_out(['ok' => false, 'error' => 'Bài chưa nộp.']);
        if (!ai_ready()) json_out(['ok' => false, 'error' => ai_off_message($u)]);
        try { $txt = $att['ai_comment'] ?: placement_ai_comment($att); json_out(['ok' => true, 'html' => ai_render($txt)]); }
        catch (RuntimeException $e) { json_out(['ok' => false, 'error' => $e->getMessage()]); }
    }
    // Lưu / nộp bài
    $layout = json_decode($att['layout'], true) ?: [];
    $valid = array_flip(array_column($layout, 'q'));
    $late = $att['deadline_at'] && time() > strtotime($att['deadline_at']) + 30;
    if (!$att['submitted_at'] && !$late) {
        $merged = json_decode((string)$att['answers'], true) ?: [];
        foreach ((array)json_decode((string)($_POST['answers'] ?? '{}'), true) as $qid => $v) {
            if (!isset($valid[(int)$qid])) continue;
            $merged[(int)$qid] = is_array($v) ? array_values(array_map('intval', array_slice($v, 0, 10))) : mb_substr((string)$v, 0, 30000);
        }
        foreach ((array)($_POST['cleared'] ?? []) as $k) unset($merged[(int)$k]);
        q('UPDATE placement_attempts SET answers = ? WHERE id = ? AND submitted_at IS NULL', [json_encode($merged, JSON_UNESCAPED_UNICODE), $att['id']]);
    }
    if ($action === 'save') json_out(['ok' => !$att['submitted_at'] && !$late, 'saved' => date('H:i:s'), 'expired' => $late]);
    // Phải làm đủ mọi câu mới được nộp (câu chưa học thì chọn "Em chưa biết"); hết giờ thì hệ thống tự nộp, câu trống tính sai
    if (!$att['submitted_at'] && (!$att['deadline_at'] || strtotime($att['deadline_at']) - time() > 20)) {
        $now = json_decode((string)val('SELECT answers FROM placement_attempts WHERE id = ?', [$att['id']]), true) ?: [];
        $miss = 0;
        foreach (array_keys($valid) as $qid) { $v = $now[$qid] ?? null; if ($v === null || $v === '' || $v === []) $miss++; }
        if ($miss) { flash('error', "Em còn $miss câu chưa làm. Làm hết mới nộp được — câu nào chưa học thì chọn \"Em chưa biết làm\"."); redirect(url('placement', ['attempt' => $att['id']])); }
    }
    $res = placement_submit((int)$att['id']);
    $_SESSION['placement_celebrate'] = (int)$att['id'];
    try {
        $tt = (string)val('SELECT title FROM placement_tests WHERE id = ?', [$att['test_id']]);
        mail_parents_result($uid, $tt . ' (xếp loại ' . lv_label($res['level'] ?? null) . ')', (int)($res['percent'] ?? 0), in_array($res['level'] ?? '', ['gioi', 'kha'], true), url('p_child', ['id' => $uid]));
    } catch (Throwable $e) { log_error($e); }
    redirect(url('placement', ['attempt' => $att['id']]));
}

/* ===== Làm bài / kết quả ===== */
if ($aid = input_int('attempt')) {
    $att = row('SELECT * FROM placement_attempts WHERE id = ? AND user_id = ?', [$aid, $uid]);
    if (!$att) { http_response_code(404); render_error(404, 'Không tìm thấy bài làm.'); return; }
    if (!$att['submitted_at'] && $att['deadline_at'] && strtotime($att['deadline_at']) + 5 < time()) $att = placement_submit((int)$att['id']);
    $t = row('SELECT pt.*, s.name subject_name, s.color subject_color, s.icon subject_icon, g.name grade_name FROM placement_tests pt LEFT JOIN subjects s ON s.id = pt.subject_id LEFT JOIN grades g ON g.id = pt.grade_id WHERE pt.id = ?', [$att['test_id']]);
    $layout = json_decode($att['layout'], true) ?: [];
    $answers = json_decode((string)$att['answers'], true) ?: [];
    $qs = [];
    $ids = array_column($layout, 'q');
    if ($ids) foreach (rows('SELECT * FROM questions WHERE id IN (' . in_list($ids) . ')', $ids) as $q) $qs[$q['id']] = $q;
    $layout = array_values(array_filter($layout, fn($it) => isset($qs[$it['q']])));

    if (!$att['submitted_at']) {
        $remain = $att['deadline_at'] ? max(0, strtotime($att['deadline_at']) - time()) : null;
        app_start($t['title'], 'placement');
        quiz_runner(['src' => 'placement', 'save_url' => url('placement'), 'attempt_id' => (int)$att['id'], 'remain' => $remain, 'title' => $t['title'], 'exit_url' => url('placement'),
            'layout' => $layout, 'qs' => $qs, 'answers' => $answers, 'dontknow' => true, 'require_all' => true,
            'note' => 'Bài test để biết năng lực hiện tại của em, <b>không tính vào điểm học tập</b>. Câu dễ ở trước, khó dần về sau. Em phải làm <b>đủ mọi câu</b> mới nộp được; câu nào chưa học thì chọn <b>"Em chưa biết làm"</b>, đừng đoán bừa để được xếp đúng lớp. Bài được lưu tự động.']);
        app_end();
        return;
    }

    $topics = json_decode((string)$att['topics'], true) ?: [];
    // Đếm số câu đúng, câu "chưa biết" — tổng và theo từng chủ đề
    $marksAll = json_decode((string)$att['marks'], true) ?: [];
    $nRight = 0; $nDk = 0; $tc = [];
    foreach ($layout as $it) {
        $q = $qs[$it['q']]; $g = $answers[$q['id']] ?? null;
        $ok = question_fraction($q, $g, $marksAll[$q['id']] ?? null) >= 0.999;
        $dk = is_array($g) ? in_array(-1, array_map('intval', $g), true) : ($g !== null && $g !== '' && (int)$g === -1);
        $nRight += $ok ? 1 : 0; $nDk += $dk ? 1 : 0;
        $tp = $q['topic'] ?: 'Khác';
        $tc[$tp] = [($tc[$tp][0] ?? 0) + ($ok ? 1 : 0), ($tc[$tp][1] ?? 0) + 1];
    }
    $placed = $t['subject_id'] ? student_level_class($uid, (int)$t['subject_id']) : null;
    $suggest = $placed ? [] : placement_suggest_classes($t, $att['level'], $uid);
    $celebrate = ($_SESSION['placement_celebrate'] ?? 0) === (int)$att['id'];
    unset($_SESSION['placement_celebrate']);
    $mine = rows("SELECT cl.id, cl.name FROM class_students cs JOIN classes cl ON cl.id = cs.class_id WHERE cs.student_id = ? AND cl.subject_id <=> ? AND cl.status = 'active'", [$uid, $t['subject_id']]);
    $lvText = ['gioi' => 'Em nắm rất chắc kiến thức. Hãy thử sức với các bài nâng cao và chuyên đề học sinh giỏi nhé!',
               'kha' => 'Em có nền tảng tốt. Ôn thêm các chủ đề còn yếu là em sẽ lên mức Giỏi.',
               'tb' => 'Em đã nắm được phần cơ bản. Hãy học chắc từng chủ đề theo lộ trình bên dưới.',
               'yeu' => 'Đừng lo, đây là điểm xuất phát. Thầy cô sẽ giúp em lấy lại kiến thức nền từng bước.'][$att['level']] ?? '';
    app_start('Kết quả · ' . $t['title'], 'placement');
    echo crumbs(['Kiểm tra đầu vào' => url('placement'), $t['title'] => null]);
    ?>
    <section class="card level-hero lv-bg-<?= e($att['level']) ?>" data-anim<?= $celebrate ? ' data-celebrate-level' : '' ?>>
      <div class="level-medal"><span class="lm-ring" style="--p:<?= (int)$att['percent'] ?>"><b><?= (int)$att['percent'] ?><small>%</small></b></span></div>
      <div class="grow">
        <span class="small muted"><?= e(($t['subject_name'] ?? '') . ($t['grade_name'] ? ' · ' . $t['grade_name'] : '')) ?> · nộp lúc <?= e(vn_date($att['submitted_at'], true)) ?></span>
        <h1>Năng lực của em: <span class="lv-text lv-<?= e($att['level']) ?>"><?= e(lv_label($att['level'])) ?></span></h1>
        <div class="place-score"><?= icon('check-circle') ?> Em làm đúng <b><?= $nRight ?>/<?= count($layout) ?></b> câu<?= $nDk ? ' <span class="dk">· ' . $nDk . ' câu chưa biết làm</span>' : '' ?></div>
        <p class="muted" style="margin:8px 0 0;max-width:640px"><?= e($lvText) ?></p>
        <div class="level-scale">
          <?php foreach (['yeu' => 0, 'tb' => (int)$t['th_tb'], 'kha' => (int)$t['th_kha'], 'gioi' => (int)$t['th_gioi']] as $k => $from): ?>
            <span class="lv-step lv-<?= $k ?><?= $att['level'] === $k ? ' on' : '' ?>"><b><?= e(lv_label($k)) ?></b><small>từ <?= $from ?>%</small></span>
          <?php endforeach; ?>
        </div>
      </div>
    </section>

    <div class="grid g-main mt-3">
      <div class="stack">
        <section class="card card-pad" data-anim>
          <h2 class="card-title">Kết quả theo chủ đề</h2>
          <div class="topic-bars mt-2">
            <?php foreach ($topics as $x): ?>
              <div class="tbar"><div class="row-between small"><b><?= e($x['topic']) ?></b><span><?= level_badge($x['level']) ?> <b><?= (int)$x['percent'] ?>%</b> <span class="muted">· đúng <?= (int)($tc[$x['topic']][0] ?? 0) ?>/<?= (int)($tc[$x['topic']][1] ?? $x['count']) ?> câu</span></span></div>
                <div class="progress lg lvbar lv-<?= e($x['level']) ?>"><span style="--w:<?= (int)$x['percent'] ?>%"></span></div></div>
            <?php endforeach; ?>
          </div>
        </section>
        <section class="card ai-card" data-anim data-ai-box>
          <div class="ai-card-head"><span class="ai-orb"><?= icon('sparkle') ?></span><div class="grow"><b>AI nhận xét năng lực & lộ trình học</b><span class="small muted"><?= ai_ready() || $att['ai_comment'] ? 'Dựa trên từng câu em làm đúng, sai.' : e(ai_off_message($u)) ?></span></div>
            <?php if (!$att['ai_comment'] && ai_ready()): ?><button type="button" class="btn btn-ai" data-ai-action="ai_comment" data-ai-url="<?= e(url('placement')) ?>" data-attempt="<?= (int)$att['id'] ?>"><?= icon('sparkle') ?>Xem nhận xét</button><?php endif; ?></div>
          <div class="ai-out" data-ai-out<?= $att['ai_comment'] ? '' : ' hidden' ?>><?= $att['ai_comment'] ? ai_render($att['ai_comment']) : '' ?></div>
        </section>
        <details class="card card-pad review-cta" data-anim><summary class="card-title" style="cursor:pointer"><?= icon('book-open') ?><span class="grow">Xem lại bài làm: đúng <?= $nRight ?>/<?= count($layout) ?> câu<small class="muted d-block" style="font-weight:500;font-size:13px">Bấm để xem từng câu đúng/sai, đáp án đúng và lời giải</small></span><?= icon('chevron-down') ?></summary>
          <div class="mt-2"><?php quiz_review(['layout' => $layout, 'qs' => $qs, 'answers' => $answers, 'marks' => json_decode((string)$att['marks'], true) ?: [], 'reveal' => true, 'attempt_id' => (int)$att['id'], 'ai_url' => null, 'mark_url' => null]); ?></div>
        </details>
      </div>
      <aside class="stack">
        <?php if ($placed): ?>
        <section class="card card-pad placed-card lv-bg-<?= e($placed['level_tag']) ?>" data-anim>
          <span class="small muted">Hệ thống đã xếp em vào lớp</span>
          <h2 style="margin:4px 0 6px"><?= e($placed['name']) ?></h2>
          <div class="row" style="gap:8px"><?= level_badge($placed['level_tag']) ?><span class="small muted">theo kết quả bài test</span></div>
          <p class="small muted" style="margin:10px 0 12px">Hệ thống tiếp tục theo dõi điểm các bài kiểm tra: em tiến bộ sẽ được lên lớp cao hơn. Mỗi ngày em sẽ nhận email nhắc việc học của lớp.</p>
          <?php $pcId = (int)val('SELECT course_id FROM class_courses WHERE class_id = ? ORDER BY course_id LIMIT 1', [$placed['id']]); ?>
          <?php if ($pcId): ?><a class="btn btn-primary btn-block btn-lg" href="<?= e(url('course', ['id' => $pcId])) ?>"><?= icon('play-solid') ?>Bắt đầu học ngay</a><?php endif; ?>
          <a class="btn <?= $pcId ? 'btn-outline mt-2' : 'btn-primary' ?> btn-block" href="<?= e(url('class', ['id' => $placed['id']])) ?>"><?= icon('arrow-right') ?>Vào lớp học</a>
        </section>
        <?php else: ?>
        <section class="card" data-anim>
          <div class="card-head"><h2 class="card-title" style="margin:0">Lớp phù hợp với em</h2></div>
          <?php if ($mine): ?><div class="card-body small muted" style="border-bottom:1px solid var(--line-2)">Em đang học: <?= e(implode(', ', array_column($mine, 'name'))) ?></div><?php endif; ?>
          <?php if (!$suggest): ?><div class="card-body small muted">Hiện chưa có lớp phù hợp đang mở. Thầy cô sẽ xếp lớp cho em.</div><?php endif; ?>
          <div class="list">
            <?php foreach ($suggest as $c): ?>
              <div class="list-item">
                <span class="meta"><b><?= e($c['name']) ?> <?= $c['fit'] === 'best' ? '<span class="badge b-green">Phù hợp nhất</span>' : '' ?></b><small><?= e($c['teacher_name'] ?? '') ?> · <?= (int)$c['n'] ?> học sinh<?= $c['level_tag'] ? ' · lớp ' . e(lv_label($c['level_tag'])) : '' ?></small></span>
                <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="join"><input type="hidden" name="attempt" value="<?= (int)$att['id'] ?>"><input type="hidden" name="class" value="<?= (int)$c['id'] ?>"><button class="btn btn-sm <?= $c['fit'] === 'best' ? 'btn-primary' : 'btn-outline' ?>">Vào lớp</button></form>
              </div>
            <?php endforeach; ?>
          </div>
        </section>
        <?php endif; ?>
      </aside>
    </div>
    <?php
    app_end();
    return;
}

/* ===== Danh sách ===== */
$pending = placement_pending($u);
$done = rows('SELECT pa.*, pt.title, s.name subject_name, s.color subject_color, s.icon subject_icon FROM placement_attempts pa JOIN placement_tests pt ON pt.id = pa.test_id LEFT JOIN subjects s ON s.id = pt.subject_id
               WHERE pa.user_id = ? AND pa.submitted_at IS NOT NULL ORDER BY pa.submitted_at DESC', [$uid]);
$levels = rows('SELECT sl.*, s.name subject_name, s.color subject_color, s.icon subject_icon FROM student_levels sl JOIN subjects s ON s.id = sl.subject_id WHERE sl.user_id = ? ORDER BY s.sort_order', [$uid]);
app_start('Kiểm tra đầu vào', 'placement');
page_head('Kiểm tra đầu vào', 'Làm bài test ngắn để biết năng lực từng môn và được gợi ý lớp học phù hợp');
?>
<?php if ($levels): ?>
  <div class="grid g-4" data-anim>
    <?php foreach ($levels as $lv): ?>
      <div class="card stat"><?= subject_tile($lv['subject_icon'], $lv['subject_color'], 'sm') ?><div><div class="stat-label"><?= e($lv['subject_name']) ?></div><div class="row" style="gap:8px;margin-top:4px"><?= level_badge($lv['level']) ?><b><?= (int)$lv['percent'] ?>%</b></div></div></div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<h2 class="section-title mt-3">Bài test dành cho em</h2>
<?php if (!$pending): ?>
  <div class="card"><?= empty_state('check-circle', 'Em đã làm hết các bài test đầu vào', 'Khi thầy cô mở bài test mới, bài sẽ hiện ở đây.') ?></div>
<?php else: ?>
  <div class="grid g-auto">
    <?php foreach ($pending as $t): $n = (int)val('SELECT COUNT(*) FROM placement_questions WHERE test_id = ?', [$t['id']]); $open = val('SELECT id FROM placement_attempts WHERE test_id = ? AND user_id = ? AND submitted_at IS NULL', [$t['id'], $uid]); ?>
      <article class="card card-pad placement-card" data-anim>
        <div class="row" style="flex-wrap:nowrap"><?= subject_tile($t['subject_icon'], $t['subject_color']) ?><div class="grow"><b style="font-size:16.5px"><?= e($t['title']) ?></b><div class="small muted"><?= e($t['subject_name'] ?? '') ?></div></div></div>
        <?php if ($t['description']): ?><div class="reading small mt-2"><?= render_text($t['description']) ?></div><?php endif; ?>
        <div class="row small muted mt-2" style="gap:14px"><span><?= icon('help', 'ic-xs') ?> <?= (int)$t['draw_count'] ?: $n ?> câu</span><span><?= icon('timer', 'ic-xs') ?> <?= (int)$t['time_limit_min'] ?: 'Không giới hạn' ?> phút</span><span><?= icon('target', 'ic-xs') ?> Làm 1 lần</span></div>
        <form method="post" class="mt-2"<?= $open ? '' : ' data-confirm="Bài test tính giờ ' . (int)$t['time_limit_min'] . ' phút ngay khi bấm. Em đã sẵn sàng?"' ?>><?= csrf_field() ?><input type="hidden" name="action" value="start"><input type="hidden" name="test" value="<?= (int)$t['id'] ?>">
          <button class="btn btn-primary btn-block" type="submit"><?= icon('play-solid') ?><?= $open ? 'Làm tiếp' : 'Bắt đầu làm bài' ?></button></form>
      </article>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<?php if ($done): ?>
  <h2 class="section-title mt-4">Bài đã làm</h2>
  <div class="card"><div class="list">
    <?php foreach ($done as $d): ?>
      <a class="list-item" href="<?= e(url('placement', ['attempt' => $d['id']])) ?>">
        <?= subject_tile($d['subject_icon'], $d['subject_color'], 'sm') ?>
        <span class="meta"><b><?= e($d['title']) ?></b><small><?= e(vn_date($d['submitted_at'], true)) ?></small></span>
        <?= level_badge($d['level']) ?><b class="small"><?= (int)$d['percent'] ?>%</b><?= icon('chevron-right') ?>
      </a>
    <?php endforeach; ?>
  </div></div>
<?php endif; ?>
<?php app_end();
