<?php
/** Học sinh: luyện đề & thi thử — đề thầy cô giao (đang mở, sắp mở, đã đóng) + đề tự luyện em tự tạo cho mọi môn */
$u = require_role('student');
$uid = (int)$u['id'];

/* Đếm câu sẵn có cho bộ tạo đề tự luyện */
if (input('selfcount')) {
    $c = selfexam_counts(input_int('subject_id'), input_int('grade_id'));
    $n = in_array(input_int('n'), SELFEXAM_SIZES, true) ? input_int('n') : 20;
    json_out(['ok' => true, 'total' => $c['total'], 'topics' => $c['topics'], 'ready' => $c['total'] >= 5 ? min($n, $c['total']) : 0, 'mins' => selfexam_minutes($n), 'cog' => array_intersect_key($c, SELFEXAM_MATRIX)]);
}

/* Tạo đề tự luyện rồi vào làm ngay */
if (is_post() && input('action') === 'self') {
    verify_csrf();
    [$eid, $err] = selfexam_create($u, selfexam_input($u));
    if ($err) { flash('error', $err); redirect(url('exams', ['subject' => input_int('subject_id')]) . '#self'); }
    $ex = row('SELECT * FROM exams WHERE id = ?', [$eid]);
    redirect(url('exam', ['attempt' => exam_start($ex, $uid)]));
}

$all = exams_for_student($u);
$myGrade = (int)($u['grade_id'] ?? 0);
// Đề đúng khối của em lên trước, đề "mọi khối" xếp sau
usort($all, fn($a, $b) => [(int)$a['grade_id'] === $myGrade && $myGrade ? 0 : 1, -strtotime($a['created_at'])] <=> [(int)$b['grade_id'] === $myGrade && $myGrade ? 0 : 1, -strtotime($b['created_at'])]);

// Tab môn: các môn em đang học + môn có đề được giao
$subjects = [];
foreach (selfexam_subjects($uid) as $sid => $s) $subjects[$sid] = ['name' => $s['name'], 'n' => 0];
foreach ($all as $e) if ($e['subject_id']) { $subjects[(int)$e['subject_id']] ??= ['name' => $e['subject_name'], 'n' => 0]; $subjects[(int)$e['subject_id']]['n']++; }
$sf = input_int('subject');
if ($sf && !isset($subjects[$sf])) $sf = 0;
if ($sf) $all = array_values(array_filter($all, fn($e) => (int)$e['subject_id'] === $sf));
// Kho đề theo khóa học (đề có loại: thường xuyên, giữa kì, cuối kì, đề thi) tách riêng với đề thầy cô giao
$bank = []; $teach = [];
foreach ($all as $e) { if (!empty($e['cat']) && isset(EXAM_CATS[$e['cat']])) $bank[] = $e; else $teach[] = $e; }
$cf = isset(EXAM_CATS[input('cat')]) ? input('cat') : '';
$bankCnt = array_fill_keys(array_keys(EXAM_CATS), 0);
foreach ($bank as $e) $bankCnt[$e['cat']]++;
$bankGrade = $bank ? (string)$bank[0]['grade_name'] : '';
$bankShow = $cf ? array_values(array_filter($bank, fn($e) => $e['cat'] === $cf)) : $bank;
$bankBy = [];
foreach (array_keys(EXAM_CATS) as $c) foreach ($bankShow as $e) if ($e['cat'] === $c) $bankBy[$c][] = $e;
foreach ($bankBy as &$lst) usort($lst, fn($a, $b) => (int)$a['id'] <=> (int)$b['id']);
unset($lst);
$groups = ['open' => [], 'upcoming' => [], 'closed' => []];
foreach ($teach as $e) $groups[exam_state($e)][] = $e;
$taken = (int)val('SELECT COUNT(*) FROM exam_attempts WHERE user_id = ? AND submitted_at IS NOT NULL', [$uid]);
$avg = val('SELECT AVG(best) FROM (SELECT MAX(percent) best FROM exam_attempts WHERE user_id = ? AND submitted_at IS NOT NULL GROUP BY exam_id) t', [$uid]);
$me = xp_my_rank($u);

// Bộ tạo đề tự luyện
$selfSubjects = $subjects ? $subjects : array_column(rows('SELECT id, name FROM subjects ORDER BY sort_order, name'), null, 'id');
$selfSubject = $sf ?: (int)array_key_first($selfSubjects);
$grades = rows('SELECT id, name FROM grades ORDER BY sort_order');
$selfGrade = $myGrade ?: (int)val("SELECT co.grade_id FROM courses co WHERE co.grade_id IS NOT NULL AND co.id IN (SELECT x.course_id FROM " . student_courses_sql() . " x) LIMIT 1", [$uid, $uid]) ?: (int)($grades[0]['id'] ?? 0);
$selfCount = $selfSubject && $selfGrade ? selfexam_counts($selfSubject, $selfGrade) : ['total' => 0, 'topics' => 0, 'nb' => 0, 'th' => 0, 'vd' => 0, 'vdc' => 0];
$mySelf = selfexam_list($uid, $sf, 6);

$card = function (array $e) use ($uid): void {
    $state = exam_state($e);
    $left = exam_attempts_left($e, (int)$e['my_n']);
    $best = $e['my_best'] !== null ? (float)$e['my_best'] / 10 : null;
    $lock = exam_locked($e, $uid);
    ?>
    <article class="card exam-card st-<?= $state ?>" data-anim>
      <div class="exam-card-top">
        <?= subject_tile($e['subject_icon'], $e['subject_color']) ?>
        <div class="grow"><div class="row" style="gap:6px"><?php if (!empty($e['cat'])): ?><span class="badge b-amber"><?= e(exam_cat_label($e['cat'], $e['grade_name'])) ?></span><?php if (!empty($e['free'])): ?><span class="badge b-green">Làm thử miễn phí</span><?php elseif ($lock): ?><span class="badge"><?= icon('lock', 'ic-xs') ?>Cần đăng ký khóa</span><?php endif; ?><?php else: ?><?= exam_kind_badge($e['kind']) ?><?php endif; ?><?php if ($state === 'upcoming'): ?><span class="badge b-amber"><?= icon('calendar') ?>Mở <?= e(vn_date($e['open_at'], true)) ?></span><?php elseif ($state === 'closed'): ?><span class="badge">Đã đóng</span><?php endif; ?></div>
          <h3 class="exam-title"><a href="<?= e(url('exam', ['id' => $e['id']])) ?>"><?= e($e['title']) ?></a></h3>
          <div class="small muted"><?= e(($e['subject_name'] ?? '') . ($e['grade_name'] ? ' · ' . $e['grade_name'] : ' · Mọi khối')) ?></div></div>
        <?php if ($best !== null): ?><div class="exam-best <?= score10_class($best) ?>" title="Điểm cao nhất của em"><b><?= score10($e['my_best']) ?></b><small>điểm</small></div><?php endif; ?>
      </div>
      <div class="exam-facts small">
        <span><?= icon('help', 'ic-xs') ?><?= (int)$e['draw_count'] ?: (int)$e['qn'] ?> câu</span>
        <span><?= icon('timer', 'ic-xs') ?><?= (int)$e['time_limit_min'] ? (int)$e['time_limit_min'] . ' phút' : 'Không giới hạn' ?></span>
        <span><?= icon('rotate', 'ic-xs') ?><?= (int)$e['max_attempts'] ? 'Còn ' . $left . '/' . (int)$e['max_attempts'] . ' lượt' : 'Làm không giới hạn' ?></span>
        <span><?= icon('users', 'ic-xs') ?><?= (int)$e['takers'] ?> bạn đã làm</span>
        <?php if ($e['avg_pct'] !== null): ?><span><?= icon('chart', 'ic-xs') ?>Điểm TB <?= score10((int)round((float)$e['avg_pct'])) ?></span><?php endif; ?>
      </div>
      <?php if ($state === 'open' && $e['close_at']): ?><div class="small exam-deadline" data-countdown="<?= strtotime($e['close_at']) ?>"><?= icon('clock', 'ic-xs') ?>Đóng đề lúc <?= e(vn_date($e['close_at'], true)) ?></div><?php endif; ?>
      <div class="exam-card-foot">
        <?php if ($lock && !$e['my_open']): ?>
          <a class="btn btn-outline" href="<?= e(url('checkout', ['course' => $lock['id']])) ?>"><?= icon('lock') ?>Đăng ký khóa để làm</a>
          <a class="btn btn-ghost" href="<?= e(url('exam', ['id' => $e['id']])) ?>"><?= icon('eye') ?>Xem đề</a>
        <?php elseif ($state === 'open' && ($e['my_open'] || $left === null || $left > 0)): ?>
          <form method="post" action="<?= e(url('exam')) ?>"<?= $e['my_open'] ? '' : ' data-confirm="' . e(((int)$e['time_limit_min'] ? 'Đề tính giờ ' . (int)$e['time_limit_min'] . ' phút ngay khi bấm. ' : '') . 'Em đã sẵn sàng?') . '"' ?>><?= csrf_field() ?><input type="hidden" name="action" value="start"><input type="hidden" name="id" value="<?= (int)$e['id'] ?>">
            <button class="btn <?= $e['my_n'] ? 'btn-outline' : 'btn-primary' ?>" type="submit"><?= icon($e['my_open'] ? 'play-solid' : ($e['my_n'] ? 'rotate' : 'play-solid')) ?><?= $e['my_open'] ? 'Làm tiếp' : ($e['my_n'] ? 'Làm lại' : 'Bắt đầu làm') ?></button></form>
        <?php endif; ?>
        <?php if ($e['my_n']): ?><a class="btn btn-ghost" href="<?= e(url('exam', ['id' => $e['id']])) ?>"><?= icon('chart') ?>Kết quả & xếp hạng</a>
        <?php elseif ($state !== 'open'): ?><a class="btn btn-ghost" href="<?= e(url('exam', ['id' => $e['id']])) ?>"><?= icon('eye') ?>Xem đề</a><?php endif; ?>
      </div>
    </article>
    <?php
};

app_start('Luyện đề & thi thử', 'exams');
page_head('Luyện đề & thi thử', 'Đề thầy cô giao và đề em tự tạo cho mọi môn · tính giờ, chấm ngay, xem lời giải, so tài cùng các bạn', '<a class="btn btn-outline" href="' . e(url('leaderboard')) . '">' . icon('trophy') . 'Bảng xếp hạng</a>');
?>
<div class="grid g-4">
  <div class="card stat" data-anim><span class="stat-ic"><?= icon('clipboard') ?></span><div><div class="stat-label">Lượt đã làm</div><div class="stat-value" data-count="<?= $taken ?>">0</div></div></div>
  <div class="card stat" data-anim><span class="stat-ic green"><?= icon('target') ?></span><div><div class="stat-label">Điểm TB (lần cao nhất)</div><div class="stat-value"><?= $avg !== null ? score10((float)$avg) : '—' ?></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic amber"><?= icon('zap') ?></span><div><div class="stat-label">Điểm thi đua tuần này</div><div class="stat-value"><span data-count="<?= (int)$me['xp'] ?>">0</span> <small class="muted">XP</small></div></div></div>
  <a class="card stat" href="<?= e(url('leaderboard')) ?>" data-anim><span class="stat-ic red"><?= icon('trophy') ?></span><div><div class="stat-label">Hạng tuần · <?= e($me['scope']) ?></div><div class="stat-value"><?= $me['rank'] ? '#' . $me['rank'] . ' <small class="muted">/ ' . $me['of'] . '</small>' : '—' ?></div></div></a>
</div>

<div class="lchips mt-3" role="tablist" aria-label="Chọn môn">
  <a class="lchip<?= !$sf ? ' active' : '' ?>" href="<?= e(url('exams')) ?>">Tất cả môn</a>
  <?php foreach ($subjects as $sid => $sx): ?><a class="lchip<?= $sf === $sid ? ' active' : '' ?>" href="<?= e(url('exams', ['subject' => $sid])) ?>"><?= e($sx['name']) ?><?php if ($sx['n']): ?> <span class="badge"><?= (int)$sx['n'] ?></span><?php endif; ?></a><?php endforeach; ?>
</div>

<?php if ($bank): ?>
<section class="mt-3" id="kho-de">
  <h2 class="section-title">Kho đề theo chương trình <span class="badge"><?= count($bank) ?> đề</span></h2>
  <p class="small muted" style="margin:-4px 0 10px">Đề soạn theo đúng chương trình sách giáo khoa: kiểm tra thường xuyên sau từng chương, giữa kì, cuối kì và đề thi. Chấm điểm ngay, có lời giải từng câu, làm lại không giới hạn.</p>
  <div class="lchips" role="tablist" aria-label="Loại đề">
    <a class="lchip<?= !$cf ? ' active' : '' ?>" href="<?= e(url('exams', array_filter(['subject' => $sf ?: null])) . '#kho-de') ?>">Tất cả <span class="badge"><?= count($bank) ?></span></a>
    <?php foreach (EXAM_CATS as $c => $lbl): if (!$bankCnt[$c]) continue; ?><a class="lchip<?= $cf === $c ? ' active' : '' ?>" href="<?= e(url('exams', array_filter(['subject' => $sf ?: null, 'cat' => $c])) . '#kho-de') ?>"><?= icon(EXAM_CAT_ICONS[$c], 'ic-xs') ?><?= e(exam_cat_label($c, $bankGrade)) ?> <span class="badge"><?= $bankCnt[$c] ?></span></a><?php endforeach; ?>
  </div>
  <?php foreach ($bankBy as $c => $lst): ?>
    <h3 class="exam-cat-title mt-3"><?= icon(EXAM_CAT_ICONS[$c]) ?><?= e(exam_cat_label($c, $lst[0]['grade_name'])) ?> <span class="badge"><?= count($lst) ?></span></h3>
    <div class="grid g-auto exam-grid"><?php foreach ($lst as $e) $card($e); ?></div>
  <?php endforeach; ?>
</section>
<?php endif; ?>

<section class="card selfexam mt-3" id="self" data-anim>
  <form method="post" class="selfexam-form" data-drill-form data-count-url="<?= e(url('exams', ['selfcount' => 1])) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="self">
    <div class="selfexam-head"><span class="stat-ic"><?= icon('sparkle') ?></span><div><h2 class="card-title" style="margin:0">Tự tạo đề luyện</h2>
      <small class="muted">Môn nào cũng có đề: hệ thống bốc câu từ ngân hàng đúng khối của em, chia đều chủ điểm và mức độ như đề kiểm tra thật · tính giờ · chấm ngay · phân tích điểm mạnh, điểm yếu</small></div></div>
    <div class="selfexam-grid">
      <div class="field"><label for="se-sub">Môn</label><select id="se-sub" name="subject_id"><?php foreach ($selfSubjects as $sid => $sx): ?><option value="<?= (int)$sid ?>"<?= (int)$sid === $selfSubject ? ' selected' : '' ?>><?= e($sx['name']) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="se-gr">Khối</label><select id="se-gr" name="grade_id"><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"<?= (int)$g['id'] === $selfGrade ? ' selected' : '' ?>><?= e($g['name']) ?><?= (int)$g['id'] === $myGrade ? ' (lớp em)' : '' ?></option><?php endforeach; ?></select></div>
      <div class="field"><span class="label">Số câu</span><div class="chk-chips"><?php foreach (SELFEXAM_SIZES as $n): ?><label><input type="radio" name="n" value="<?= $n ?>"<?= $n === 20 ? ' checked' : '' ?>><span><?= $n ?></span></label><?php endforeach; ?></div></div>
      <div class="field"><label for="se-min">Thời gian</label><select id="se-min" name="minutes"><option value="auto" data-mins-opt>Tự động (~<?= selfexam_minutes(20) ?> phút)</option><?php foreach ([15, 30, 45, 60, 90] as $m): ?><option value="<?= $m ?>"><?= $m ?> phút</option><?php endforeach; ?><option value="0">Không tính giờ</option></select></div>
      <div class="field selfexam-focus"><span class="label">Trọng tâm</span><div class="chk-chips">
        <label><input type="radio" name="focus" value="all" checked><span><?= icon('layers', 'ic-xs') ?>Phủ đều cả chương trình</span></label>
        <label><input type="radio" name="focus" value="weak"><span><?= icon('target', 'ic-xs') ?>Chủ điểm em còn yếu</span></label></div></div>
    </div>
    <div class="selfexam-foot">
      <span class="small muted">Ngân hàng có <b data-c="total"><?= (int)$selfCount['total'] ?></b> câu · <b data-c="topics"><?= (int)$selfCount['topics'] ?></b> chủ điểm
        · <?= cog_badge('nb') ?> <b data-cc="nb"><?= (int)$selfCount['nb'] ?></b> <?= cog_badge('th') ?> <b data-cc="th"><?= (int)$selfCount['th'] ?></b> <?= cog_badge('vd') ?> <b data-cc="vd"><?= (int)$selfCount['vd'] ?></b> <?= cog_badge('vdc') ?> <b data-cc="vdc"><?= (int)$selfCount['vdc'] ?></b></span>
      <button class="btn btn-primary" type="submit" data-drill-go<?= $selfCount['total'] >= 5 ? '' : ' disabled' ?>><?= icon('play-solid') ?>Tạo đề &amp; làm ngay</button>
    </div>
  </form>
  <?php if (!$mySelf): ?>
    <div class="selfexam-mine selfexam-how">
      <div class="small muted" style="margin-bottom:8px"><b>Đề được ra thế nào?</b></div>
      <ul class="how-list small">
        <li><?= icon('layers', 'ic-xs') ?><span>Câu hỏi lấy từ bài học và đề đã công khai của <b>đúng khối em chọn</b>, xoay vòng qua các chủ điểm để phủ rộng chương trình.</span></li>
        <li><?= icon('chart', 'ic-xs') ?><span>Ma trận như đề kiểm tra: <b>40%</b> Nhận biết · <b>30%</b> Thông hiểu · <b>20%</b> Vận dụng · <b>10%</b> Vận dụng cao.</span></li>
        <li><?= icon('target', 'ic-xs') ?><span>Ưu tiên câu em chưa làm hoặc từng làm sai. Chọn "Chủ điểm em còn yếu" để dồn vào phần còn hổng.</span></li>
        <li><?= icon('check-circle', 'ic-xs') ?><span>Nộp bài: có điểm ngay, lời giải từng câu, AI giải thích câu sai và gợi ý chủ điểm cần ôn.</span></li>
      </ul>
    </div>
  <?php else: ?>
    <div class="selfexam-mine">
      <div class="small muted" style="margin-bottom:6px"><b>Đề em đã tạo gần đây</b></div>
      <div class="list">
        <?php foreach ($mySelf as $x): ?>
          <a class="list-item" href="<?= e($x['my_open'] ? url('exam', ['attempt' => $x['my_open']]) : url('exam', ['id' => $x['id']])) ?>">
            <?= subject_tile($x['subject_icon'], $x['subject_color'], 'sm') ?>
            <span class="meta"><b class="ellipsis"><?= e($x['title']) ?></b><small><?= (int)$x['qn'] ?> câu · <?= (int)$x['time_limit_min'] ? (int)$x['time_limit_min'] . ' phút' : 'không tính giờ' ?> · <?= e(vn_date($x['created_at'], true)) ?></small></span>
            <?php if ($x['my_open']): ?><span class="badge b-amber">Đang làm</span><?php elseif ($x['my_best'] !== null): ?><b class="score-pill <?= score10_class((float)$x['my_best'] / 10) ?>"><?= score10($x['my_best']) ?></b><?php else: ?><span class="badge">Chưa làm</span><?php endif; ?>
          </a>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endif; ?>
</section>

<h2 class="section-title mt-4">Đề thầy cô giao · đang mở <span class="badge"><?= count($groups['open']) ?></span></h2>
<?php if (!$groups['open']): ?>
  <div class="card"><?= empty_state('clipboard', $sf ? 'Chưa có đề ' . ($subjects[$sf]['name'] ?? '') . ' nào đang mở' : 'Chưa có đề nào đang mở', 'Khi thầy cô giao đề luyện hoặc đề thi thử, đề sẽ hiện ở đây kèm thông báo. Trong lúc chờ, em tự tạo đề luyện ở trên nhé.') ?></div>
<?php else: ?>
  <div class="grid g-auto exam-grid"><?php foreach ($groups['open'] as $e) $card($e); ?></div>
<?php endif; ?>

<?php if ($groups['upcoming']): ?>
  <h2 class="section-title mt-4">Sắp mở <span class="badge"><?= count($groups['upcoming']) ?></span></h2>
  <div class="grid g-auto exam-grid"><?php foreach ($groups['upcoming'] as $e) $card($e); ?></div>
<?php endif; ?>

<?php if ($groups['closed']): ?>
  <h2 class="section-title mt-4">Đã đóng <span class="badge"><?= count($groups['closed']) ?></span></h2>
  <div class="grid g-auto exam-grid"><?php foreach ($groups['closed'] as $e) $card($e); ?></div>
<?php endif; ?>
<?php app_end();
