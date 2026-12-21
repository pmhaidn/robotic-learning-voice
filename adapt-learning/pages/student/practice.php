<?php
/**
 * Luyện tập: (1) Ôn tập thông minh — hệ thống chọn kỹ năng cần ôn;
 * (2) Phiên ôn luyện tự chọn — em chọn chủ điểm, độ khó, mức độ nhận thức, số câu;
 * (3) Bài giáo viên giao dạng luyện chủ điểm — chấm tự động.
 * Mỗi câu: kiểm tra ngay, gợi ý / AI gợi ý, AI dịch, báo lỗi câu hỏi.
 */
$u = require_role('student');
$uid = (int)$u['id'];
$self = url('practice');
$S = &$_SESSION['practice'];

/* ---- Đếm câu cho biểu mẫu tạo phiên (yêu cầu nền) ---- */
if (isset($_GET['count'])) {
    json_out(['ok' => true] + drill_counts($uid, drill_input($_GET)));
}

$newSession = function (array $ids, array $meta) use ($uid, &$S) {
    $before = [];
    if ($ids) foreach (rows('SELECT DISTINCT skill_id FROM questions WHERE skill_id IS NOT NULL AND id IN (' . in_list($ids) . ')', $ids) as $r) {
        $sid = (int)$r['skill_id'];
        $before[$sid] = val('SELECT mastery FROM skill_mastery WHERE user_id = ? AND skill_id = ?', [$uid, $sid]);
    }
    $S = $meta + ['ids' => $ids, 'i' => 0, 'skill' => null, 'res' => [], 'before' => $before, 'checked' => null, 'done' => false,
                  'mode' => 'smart', 'title' => 'Ôn tập thông minh', 'started' => time(), 'qt' => time(), 'run' => 0];
};

/* ---- Bắt đầu các loại phiên ---- */
if (!is_post()) {
    if (($hw = input_int('hw'))) {
        $a = null;
        foreach (hw_for_student($uid) as $x) if ((int)$x['id'] === $hw) $a = $x;
        $cfg = $a ? hw_practice_cfg($a) : null;
        if (!$cfg) { flash('error', 'Không tìm thấy bài luyện tập này.'); redirect(url('assignments')); }
        if ($a['due_at'] && strtotime($a['due_at']) < time() && !(int)$a['allow_late']) { flash('error', 'Bài luyện tập đã hết hạn.'); redirect(url('assignment', ['id' => $hw])); }
        $pool = hw_practice_pool($cfg);
        // Bài theo cấp độ: rút câu theo ma trận của lớp, xếp dễ → khó
        $ids = practice_pick_ids($cfg, $pool);
        if (!$ids) { flash('error', 'Ngân hàng chưa có câu phù hợp với bài này, em báo giáo viên nhé.'); redirect(url('assignment', ['id' => $hw])); }
        $newSession($ids, ['mode' => 'hw', 'assign' => $hw, 'title' => $a['title']]);
        redirect($self);
    }
    if (isset($_GET['retry']) && ($S['mode'] ?? '') === 'drill' && !empty($S['cfg'])) {
        $cfg = $S['cfg'];
        $ids = drill_pick($uid, $cfg);
        if ($ids) { $newSession($ids, ['mode' => 'drill', 'cfg' => $cfg, 'title' => $S['title']]); redirect($self); }
        flash('info', 'Hết câu phù hợp trong lựa chọn này, em chọn chủ điểm khác nhé.');
        redirect(url('practice', ['build' => 1, 'scope' => $cfg['scope']]));
    }
    if (isset($_GET['skill']) || isset($_GET['new']) || (empty($S['ids']) && !isset($_GET['build']))) {
        $skill = input_int('skill') ?: null;
        $newSession(practice_pick($uid, $skill, input_int('n') ?: 6), ['skill' => $skill]);
        if ($skill && !$S['ids']) {
            // Chưa có câu trong "ôn tập thông minh" cho chủ điểm này → mở phiên luyện chủ điểm
            $f = drill_input(['skills' => [$skill], 'n' => 10]);
            if (($ids = drill_pick($uid, $f))) $newSession($ids, ['mode' => 'drill', 'cfg' => $f, 'title' => 'Luyện chủ điểm: ' . (string)val('SELECT name FROM skills WHERE id = ?', [$skill])]);
        }
        if (empty($S['ids'])) {
            // Chưa có câu để ôn (chưa học khóa nào có câu hỏi, hoặc đã ôn hết) → mở biểu mẫu tự chọn thay vì quay lại chính trang này (gây lặp vô hạn)
            $S = null;
            flash('info', $skill ? 'Chủ điểm này chưa có câu luyện phù hợp, em chọn chủ điểm khác nhé.' : 'Hiện chưa có câu nào đến lịch ôn. Em tự chọn chủ điểm để luyện nhé.');
            redirect(url('practice', ['build' => 1]));
        }
        redirect($self);
    }
}

/* ---- Xử lý trả lời ---- */
if (is_post()) {
    verify_csrf();
    if (input('action') === 'build') {
        $f = drill_input($_POST);
        $ids = drill_pick($uid, $f);
        if (!$ids) { flash('error', 'Không có câu nào khớp lựa chọn. Em bỏ bớt điều kiện lọc nhé.'); redirect(url('practice', ['build' => 1, 'scope' => $f['scope']])); }
        $names = $f['skills'] ? array_column(rows('SELECT name FROM skills WHERE id IN (' . in_list($f['skills']) . ') LIMIT 3', $f['skills']), 'name') : [];
        $title = $names ? 'Luyện chủ điểm: ' . implode(', ', $names) . (count($f['skills']) > 3 ? '…' : '') : 'Phiên ôn luyện tự chọn';
        $newSession($ids, ['mode' => 'drill', 'cfg' => $f, 'title' => $title]);
        redirect($self);
    }
    $i = (int)($S['i'] ?? 0);
    $qid = (int)($S['ids'][$i] ?? 0);
    if (input('action') === 'check' && $qid && ($S['checked'] ?? null) !== $i) {
        $q = row('SELECT * FROM questions WHERE id = ?', [$qid]);
        $raw = $_POST['a'] ?? null;
        $given = match ($q['type']) {
            'multiple' => array_map('intval', (array)$raw),
            'short' => trim((string)$raw),
            default => ($raw === null || $raw === '') ? null : (int)$raw,
        };
        $f = question_fraction($q, $given, null);
        $sec = max(1, time() - (int)($S['qt'] ?? time()));
        mastery_record($uid, $q, $f, 'practice', null);
        $S['run'] = $f >= 0.99 ? (int)($S['run'] ?? 0) + 1 : 0;
        $S['res'][$i] = ['q' => $qid, 'f' => $f, 'given' => $given, 'sec' => $sec, 'run' => $S['run'], 'skill' => (int)($q['skill_id'] ?: skill_id_for($q))];
        $S['checked'] = $i;
        mark_study_day($uid);
    } elseif (input('action') === 'next') {
        $S['i'] = $i + 1;
        $S['checked'] = null;
        $S['qt'] = time();
        if ($S['i'] >= count($S['ids']) && !$S['done']) {
            $S['done'] = true;
            $S['ended'] = time();
            $per = [];
            foreach ($S['res'] as $r) if ($r['skill']) $per[$r['skill']][] = $r['f'];
            foreach ($per as $sid => $fs) mastery_schedule($uid, (int)$sid, array_sum($fs) / count($fs));
            if (count($S['res']) >= 3) award_xp($uid, 'practice', (int)date('Ymd'), 15);
            if (($S['mode'] ?? '') === 'hw' && !empty($S['assign'])) hw_practice_finish((int)$S['assign'], $uid, $S['res']);
        }
    }
    redirect($self);
}

/* ===================== GIAO DIỆN ===================== */

/* ---- Biểu mẫu tạo phiên ôn luyện ---- */
if (isset($_GET['build'])) {
    $scopes = drill_scopes($uid);
    $pre = drill_input($_GET);
    $scope = $pre['scope'];
    if ($pre['skills'] && $scope === '') {
        $sk = row('SELECT subject_id, grade_id FROM skills WHERE id = ?', [$pre['skills'][0]]);
        if ($sk) $scope = drill_scope_key($sk['subject_id'], $sk['grade_id']);
    }
    if ($scope === '' || !isset($scopes[$scope])) {
        $last = row('SELECT q.subject_id, q.grade_id FROM learn_events le JOIN questions q ON q.id = le.question_id WHERE le.user_id = ? ORDER BY le.id DESC LIMIT 1', [$uid]);
        $k = $last ? drill_scope_key($last['subject_id'], $last['grade_id']) : '';
        if (!isset($scopes[$k])) { $k = ''; $max = -1; foreach ($scopes as $kk => $sc) if ($sc['n'] > $max) { $max = $sc['n']; $k = $kk; } }
        $scope = (string)$k;
    }
    $skills = $scope !== '' ? drill_skills($uid, $scope) : [];
    $f0 = ['scope' => $scope, 'skills' => array_values(array_intersect($pre['skills'], array_keys($skills)))] + $pre;
    $cnt = drill_counts($uid, $f0);
    app_start('Tạo phiên ôn luyện', 'practice');
    page_head('Tạo phiên ôn luyện', 'Tự chọn chủ điểm, độ khó, mức độ nhận thức và số câu · biết đúng sai ngay từng câu',
        '<a class="btn btn-outline" href="' . e(url('skills')) . '">' . icon('target') . 'Luyện chủ điểm</a>');
    if (!$scopes): ?>
      <div class="card"><?= empty_state('book-open', 'Chưa có câu hỏi để luyện', 'Khi em tham gia khóa học hoặc làm đề luyện tập, câu hỏi sẽ có ở đây để em luyện lại theo chủ điểm.', '<a class="btn btn-primary" href="' . e(url('learn')) . '">' . icon('book-open') . 'Vào khóa học</a>') ?></div>
    <?php app_end(); return; endif; ?>
    <div class="scope-chips" data-anim>
      <?php foreach ($scopes as $k => $sc): ?>
        <a class="scope-chip<?= $k === $scope ? ' on' : '' ?>" href="<?= e(url('practice', ['build' => 1, 'scope' => $k])) ?>"><?= e($sc['label']) ?> <small><?= (int)$sc['n'] ?></small></a>
      <?php endforeach; ?>
    </div>
    <form method="post" class="grid g-main mt-2 drill-form" data-drill-form data-count-url="<?= e(url('practice', ['count' => 1])) ?>">
      <?= csrf_field() ?><input type="hidden" name="action" value="build"><input type="hidden" name="scope" value="<?= e($scope) ?>">
      <section class="card card-pad" data-anim>
        <div class="row-between"><h2 class="card-title" style="margin:0"><?= icon('target') ?> Chủ điểm</h2>
          <span class="small"><a href="#" data-checkall="skills[]">Chọn tất cả</a> · <a href="#" data-checknone="skills[]">Bỏ chọn</a></span></div>
        <p class="small muted" style="margin:4px 0 10px">Không chọn chủ điểm nào = luyện tất cả.</p>
        <div class="drill-skills">
          <?php foreach ($skills as $s): ?>
            <label class="drill-skill">
              <input type="checkbox" name="skills[]" value="<?= (int)$s['id'] ?>"<?= in_array($s['id'], $f0['skills'], true) ? ' checked' : '' ?>>
              <span class="meta"><b><?= e($s['name']) ?></b><small><?= (int)$s['n'] ?> câu · đã đúng <?= (int)$s['right'] ?></small></span>
              <?= mastery_chip($s['mastery']) ?>
            </label>
          <?php endforeach; ?>
        </div>
      </section>
      <aside class="stack">
        <section class="card card-pad form" data-anim>
          <h2 class="card-title"><?= icon('sliders') ?> Tùy chọn</h2>
          <div class="field"><span class="label">Độ khó</span>
            <div class="chk-chips"><?php foreach (['easy', 'medium', 'hard'] as $d): ?><label><input type="checkbox" name="diff[]" value="<?= $d ?>"<?= in_array($d, $pre['diff'], true) ? ' checked' : '' ?>><span><?= e(difficulty_label($d)) ?> <small data-cd="<?= $d ?>"><?= (int)$cnt['diff'][$d] ?></small></span></label><?php endforeach; ?></div></div>
          <div class="field"><span class="label">Mức độ nhận thức</span>
            <div class="chk-chips"><?php foreach (cog_levels() + ['none' => 'Chưa phân loại'] as $k => $lbl): ?><label><input type="checkbox" name="cog[]" value="<?= $k ?>"<?= in_array($k, $pre['cog'], true) ? ' checked' : '' ?>><span><?= e($lbl) ?> <small data-cc="<?= $k ?>"><?= (int)$cnt['cog'][$k] ?></small></span></label><?php endforeach; ?></div></div>
          <div class="field"><span class="label">Số câu</span>
            <div class="segmented"><?php foreach ([5, 10, 20, 30] as $n): ?><label><input type="radio" name="n" value="<?= $n ?>"<?= $pre['n'] === $n ? ' checked' : '' ?>><span><?= $n ?></span></label><?php endforeach; ?></div></div>
          <div class="field"><span class="label">Cách chọn câu</span>
            <label class="radio-row"><input type="radio" name="mode" value="adaptive"<?= $pre['mode'] === 'adaptive' ? ' checked' : '' ?>> <span><b>Theo năng lực</b> <small class="muted">ưu tiên câu chưa làm, độ khó vừa sức</small></span></label>
            <label class="radio-row"><input type="radio" name="mode" value="random"<?= $pre['mode'] === 'random' ? ' checked' : '' ?>> <span><b>Ngẫu nhiên</b></span></label>
          </div>
          <label class="check-row"><input type="checkbox" name="fresh" value="1"<?= $pre['fresh'] ? ' checked' : '' ?>> Bỏ qua câu em đã làm đúng</label>
          <div class="drill-count mt-2">
            <div><b data-c="total"><?= (int)$cnt['total'] ?></b><small>câu trong chủ điểm</small></div>
            <div><b data-c="right"><?= (int)$cnt['right'] ?></b><small>đã làm đúng</small></div>
            <div class="hl"><b data-c="ready"><?= (int)$cnt['ready'] ?></b><small>sẵn sàng để luyện</small></div>
          </div>
          <button class="btn btn-primary btn-block btn-lg mt-2" type="submit" data-drill-go<?= $cnt['ready'] ? '' : ' disabled' ?>><?= icon('play-solid') ?>Luyện ngay</button>
        </section>
      </aside>
    </form>
    <?php app_end(); return;
}

app_start($S['title'] ?? 'Ôn tập thông minh', 'practice');
$ids = $S['ids'] ?? [];
$i = (int)($S['i'] ?? 0);
$mode = $S['mode'] ?? 'smart';
?>
<div class="practice-wrap">
<?php if (!$ids): ?>
  <?php page_head('Ôn tập thông minh', 'Hệ thống chọn đúng phần em cần ôn, câu hỏi từ dễ đến khó theo năng lực của em',
        '<a class="btn btn-primary" href="' . e(url('practice', ['build' => 1])) . '">' . icon('sliders') . 'Tạo phiên ôn luyện</a>'); ?>
  <div class="card"><?= empty_state('check-circle', 'Hiện chưa có gì cần ôn',
      'Hệ thống sẽ nhắc em ôn đúng lúc, trước khi quên. Trong lúc chờ, em có thể tự tạo một phiên ôn luyện theo chủ điểm mình muốn.',
      '<a class="btn btn-primary" href="' . e(url('practice', ['build' => 1])) . '">' . icon('sliders') . 'Tạo phiên ôn luyện</a> <a class="btn btn-outline" href="' . e(url('skills')) . '">' . icon('target') . 'Luyện chủ điểm</a>') ?></div>
<?php elseif (!empty($S['done'])):
    $n = count($S['res']);
    $right = count(array_filter($S['res'], fn($r) => $r['f'] >= 0.99));
    $pct = $n ? (int)round($right * 100 / $n) : 0;
    $secs = max(0, (int)($S['ended'] ?? time()) - (int)($S['started'] ?? time()));
    $skillIds = array_values(array_unique(array_filter(array_column($S['res'], 'skill'))));
    $after = user_mastery($uid, $skillIds); ?>
  <section class="card practice-done" data-anim<?= $pct >= 80 ? ' data-confetti' : '' ?>>
    <div class="pd-score"><span class="pring" style="--p:<?= $pct ?>"><b><?= $right ?>/<?= $n ?></b></span>
      <div><h1><?= $right === $n ? 'Xuất sắc! Đúng hết rồi' : ($right * 2 >= $n ? 'Làm tốt lắm!' : 'Cố lên, mỗi lần ôn là một lần tiến bộ') ?></h1>
        <p class="muted"><?= e($S['title'] ?? '') ?> · <?= $secs >= 60 ? floor($secs / 60) . ' phút ' . ($secs % 60) . ' giây' : $secs . ' giây' ?><?= $mode === 'hw' ? ' · điểm đã gửi cho giáo viên' : '' ?></p></div></div>
    <?php if ($mode === 'hw' && ($sub = row('SELECT score FROM assignment_submissions WHERE assignment_id = ? AND student_id = ?', [(int)$S['assign'], $uid]))): ?>
      <div class="banner mt-2"><span class="banner-ic"><?= icon('check-circle') ?></span><div class="grow"><b>Điểm bài tập: <?= hw_score($sub['score']) ?></b><p>Hệ thống lấy điểm cao nhất trong các lần em làm.</p></div></div>
    <?php endif; ?>
    <div class="list mt-2">
      <?php foreach ($skillIds as $sid): $a = $after[$sid] ?? null; if (!$a) continue; $b = $S['before'][$sid] ?? null; $delta = $b === null ? null : (int)round(((float)$a['mastery'] - (float)$b) * 100); ?>
        <div class="list-item">
          <span class="meta"><b><?= e($a['name']) ?></b><small><?= $a['due_at'] ? 'Ôn lại: ' . e(vn_date($a['due_at'])) : '' ?></small></span>
          <span class="pd-bar"><?= mastery_bar((float)$a['mastery']) ?></span>
          <?= mastery_chip((float)$a['mastery']) ?>
          <?php if ($delta !== null && $delta !== 0): ?><span class="badge <?= $delta > 0 ? 'b-green' : 'b-red' ?>"><?= $delta > 0 ? '+' : '' ?><?= $delta ?>%</span><?php endif; ?>
          <a class="btn btn-sm btn-ghost" href="<?= e(url('practice', ['build' => 1, 'skills' => [$sid]])) ?>" title="Luyện riêng chủ điểm này"><?= icon('refresh') ?></a>
        </div>
      <?php endforeach; ?>
    </div>
    <div class="row mt-3">
      <?php if ($mode === 'drill'): ?>
        <a class="btn btn-primary" href="<?= e(url('practice', ['retry' => 1])) ?>"><?= icon('refresh') ?>Luyện tiếp lượt mới</a>
        <a class="btn btn-outline" href="<?= e(url('practice', ['build' => 1, 'scope' => $S['cfg']['scope'] ?? ''])) ?>"><?= icon('sliders') ?>Đổi lựa chọn</a>
      <?php elseif ($mode === 'hw'): ?>
        <a class="btn btn-primary" href="<?= e(url('practice', ['hw' => (int)$S['assign']])) ?>"><?= icon('refresh') ?>Làm lại để nâng điểm</a>
        <a class="btn btn-outline" href="<?= e(url('assignment', ['id' => (int)$S['assign']])) ?>"><?= icon('arrow-left') ?>Về bài tập</a>
      <?php else: ?>
        <a class="btn btn-primary" href="<?= e(url('practice', ['new' => 1])) ?>"><?= icon('refresh') ?>Ôn thêm lượt nữa</a>
        <a class="btn btn-outline" href="<?= e(url('practice', ['build' => 1])) ?>"><?= icon('sliders') ?>Tạo phiên ôn luyện</a>
      <?php endif; ?>
      <a class="btn btn-ghost" href="<?= e(url('skills')) ?>"><?= icon('target') ?>Năng lực của em</a>
    </div>
  </section>
  <div class="mt-3"><?= checkin_card('practice', (int)($S['started'] ?? 0), 'Em thấy phiên ôn luyện này thế nào?') ?></div>
<?php else:
    $qid = (int)$ids[min($i, count($ids) - 1)];
    $q = row('SELECT q.*, s.name skill_name FROM questions q LEFT JOIN skills s ON s.id = q.skill_id WHERE q.id = ?', [$qid]);
    if (!$q) { $S = null; redirect(url('practice', ['build' => 1])); }
    $opts = q_options($q);
    $checked = ($S['checked'] ?? null) === $i ? ($S['res'][$i] ?? null) : null;
    $m = $q['skill_id'] ? val('SELECT mastery FROM skill_mastery WHERE user_id = ? AND skill_id = ?', [$uid, $q['skill_id']]) : null;
    $exit = $mode === 'hw' ? url('assignment', ['id' => (int)$S['assign']]) : ($mode === 'drill' ? url('practice', ['build' => 1, 'scope' => $S['cfg']['scope'] ?? '']) : url('dashboard'));
    $rightSoFar = count(array_filter($S['res'], fn($r) => $r['f'] >= 0.99)); ?>
  <div class="practice-top">
    <a class="btn btn-ghost btn-sm" href="<?= e($exit) ?>"><?= icon('arrow-left') ?>Dừng</a>
    <div class="grow"><div class="small muted ellipsis"><?= e($S['title'] ?? '') ?> · Câu <?= $i + 1 ?>/<?= count($ids) ?> · đúng <?= $rightSoFar ?></div>
      <div class="progress mt-1"><span style="--w:<?= (int)round(($i + ($checked ? 1 : 0)) * 100 / count($ids)) ?>%"></span></div></div>
  </div>
  <section class="card practice-card" data-anim>
    <div class="row" style="gap:8px;margin-bottom:12px"><span class="badge b-blue"><?= icon('target') ?><?= e($q['skill_name'] ?: ($q['topic'] ?: 'Kỹ năng')) ?></span><?= mastery_chip($m === null ? null : (float)$m) ?><?= difficulty_badge($q['difficulty']) ?><?= cog_badge($q['cog_level'] ?? null) ?></div>
    <?php if (!empty($q['passage_id']) && ($pa = passage((int)$q['passage_id']))): ?><div style="margin-bottom:14px"><?= passage_html($pa, ['free' => true, 'review' => (bool)$checked, 'key' => 'pr']) ?></div><?php endif; ?>
    <div class="qcontent big"><?= rich_text($q['content']) ?></div>
    <form method="post" class="mt-2">
      <?= csrf_field() ?>
      <?php if ($q['type'] === 'short'): ?>
        <div class="field"><label class="sr" for="pa">Câu trả lời</label><input id="pa" class="short-input" type="text" name="a" value="<?= e($checked ? (string)$checked['given'] : '') ?>" placeholder="Nhập câu trả lời…" autocomplete="off" maxlength="300"<?= $checked ? ' readonly' : ' autofocus' ?>></div>
      <?php else: ?>
        <div class="choices">
          <?php $ans = q_answer($q); foreach ($opts as $k => $opt):
            $given = $checked['given'] ?? null;
            $sel = is_array($given) ? in_array($k, $given, true) : ($given !== null && (int)$given === $k);
            $isRight = is_array($ans) ? in_array($k, array_map('intval', $ans), true) : (int)$ans === $k;
            $cls = $checked ? ($isRight ? ' right' : ($sel ? ' wrong' : '')) : ''; ?>
            <label class="choice<?= $cls ?>">
              <input type="<?= $q['type'] === 'multiple' ? 'checkbox' : 'radio' ?>" name="a<?= $q['type'] === 'multiple' ? '[]' : '' ?>" value="<?= $k ?>"<?= $sel ? ' checked' : '' ?><?= $checked ? ' disabled' : '' ?>>
              <span class="choice-key"><?= $q['type'] === 'truefalse' ? icon($k ? 'x' : 'check') : chr(65 + $k) ?></span>
              <span class="choice-text"><?= rich_text($opt, true) ?></span>
            </label>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <?php if (!$checked): ?>
        <input type="hidden" name="action" value="check">
        <div class="row mt-2"><button class="btn btn-primary btn-lg" type="submit"><?= icon('check') ?>Kiểm tra</button><span class="small muted">Chọn đáp án rồi bấm Kiểm tra · biết đúng sai ngay</span></div>
      <?php else: $ok = $checked['f'] >= 0.99;
          $praise = !$ok ? 'Chưa đúng rồi' : (($checked['run'] ?? 0) >= 3 ? 'Đúng ' . (int)$checked['run'] . ' câu liên tiếp! Quá đỉnh!' : ((int)($checked['sec'] ?? 99) <= 25 ? 'Xuất sắc! Vừa nhanh vừa chính xác' : 'Chính xác!')); ?>
        <div class="practice-fb <?= $ok ? 'ok' : 'no' ?>"<?= $ok && (($checked['run'] ?? 0) >= 3 || (int)($checked['sec'] ?? 99) <= 25) ? ' data-confetti' : '' ?>>
          <b><?= icon($ok ? 'check-circle' : 'info') ?><?= e($praise) ?></b>
          <?php if (!$ok): ?><div>Đáp án đúng: <b><?= rich_text(answer_text($q), true) ?></b></div><?php endif; ?>
          <?php if (trim((string)$q['explanation']) !== ''): ?><div class="mt-1"><?= rich_text($q['explanation']) ?></div><?php endif; ?>
          <?php if (!$ok): ?><div class="small muted mt-1">Hệ thống sẽ nhắc em ôn lại phần này sớm hơn.</div><?php endif; ?>
          <?php if ($q['skill_id']): ?><div class="small mt-1">Chủ điểm liên quan: <a href="<?= e(url('practice', ['build' => 1, 'skills' => [(int)$q['skill_id']]])) ?>"><b><?= e($q['skill_name']) ?></b></a></div><?php endif; ?>
        </div>
        <input type="hidden" name="action" value="next">
        <div class="row mt-2"><button class="btn btn-primary btn-lg" type="submit" autofocus><?= $i + 1 < count($ids) ? 'Câu tiếp' : 'Xem kết quả' ?><?= icon('arrow-right') ?></button>
          <?php if (!$ok && ($rl = val("SELECT l2.id FROM lesson_questions lq JOIN lessons l ON l.id = lq.lesson_id JOIN lessons l2 ON l2.chapter_id = l.chapter_id AND l2.type <> 'quiz' AND l2.status = 'published' WHERE lq.question_id = ? ORDER BY l2.sort_order, l2.id LIMIT 1", [$qid]))): ?><a class="btn btn-outline" href="<?= e(url('lesson', ['id' => $rl])) ?>" target="_blank" rel="noopener"><?= icon('book-open') ?>Xem lại bài giảng</a><?php endif; ?></div>
      <?php endif; ?>
    </form>
    <?= qhelp_bar($q, 'practice', !$checked) ?>
  </section>
<?php endif; ?>
</div>
<?php app_end();
