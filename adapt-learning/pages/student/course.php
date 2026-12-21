<?php
/** Mục lục khóa học (học sinh học; giáo viên/quản trị xem trước) */
$u = require_role('student', 'teacher', 'admin');
$id = input_int('id');
$co = row("SELECT co.*, s.name subject_name, s.color subject_color, s.icon subject_icon, t.name teacher_name, t.avatar_color, g.name grade_name
             FROM courses co LEFT JOIN subjects s ON s.id = co.subject_id LEFT JOIN users t ON t.id = co.teacher_id LEFT JOIN grades g ON g.id = co.grade_id
            WHERE co.id = ?", [$id]);
$isStudent = $u['role'] === 'student';
if ($co && $isStudent && $co['status'] === 'published' && $co['listed'] && !student_can_view_course((int)$u['id'], $id)) redirect(url('c', ['id' => $id]));
if (!$co || ($isStudent && ($co['status'] !== 'published' || !student_can_view_course((int)$u['id'], $id))) || (!$isStudent && !can_manage_course($u, $co))) {
    http_response_code(404);
    render_error(404, 'Khóa học không tồn tại hoặc bạn chưa được giao khóa học này.');
    return;
}
$chapters = rows('SELECT * FROM chapters WHERE course_id = ? ORDER BY sort_order, id', [$id]);
$lessons = rows("SELECT l.*, lp.completed_at FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id
                  LEFT JOIN lesson_progress lp ON lp.lesson_id = l.id AND lp.user_id = ?
                 WHERE ch.course_id = ? AND l.status = 'published' ORDER BY l.sort_order, l.id", [$u['id'], $id]);
$lockMap = [];
$path = $isStudent ? course_path($id, (int)$u['id'], (int)$co['sequential']) : null;
if ($path) foreach ($path['seq'] as $x) $lockMap[(int)$x['id']] = $x;
$byChapter = [];
foreach ($lessons as $l) {
    $l['locked'] = $lockMap[(int)$l['id']]['locked'] ?? false;
    $l['skip'] = $lockMap[(int)$l['id']]['skip'] ?? false;
    $l['percent'] = (int)($lockMap[(int)$l['id']]['percent'] ?? 0);
    $byChapter[$l['chapter_id']][] = $l;
}
$qCounts = [];
$qEss = [];
foreach (rows("SELECT lq.lesson_id, COUNT(*) n, SUM(q.type = 'essay') ess FROM lesson_questions lq JOIN questions q ON q.id = lq.question_id JOIN lessons l ON l.id = lq.lesson_id JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = ? GROUP BY lq.lesson_id", [$id]) as $r) { $qCounts[(int)$r['lesson_id']] = (int)$r['n']; $qEss[(int)$r['lesson_id']] = (int)$r['ess']; }
$bestScores = [];
if ($isStudent) foreach (rows('SELECT a.lesson_id, MAX(a.percent) best FROM quiz_attempts a JOIN lessons l ON l.id = a.lesson_id JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = ? AND a.user_id = ? AND a.submitted_at IS NOT NULL GROUP BY a.lesson_id', [$id, $u['id']]) as $r) $bestScores[(int)$r['lesson_id']] = (int)$r['best'];
$p = course_progress($id, (int)$u['id']);
$next = null;
if ($path) { if ($path['next']) foreach ($lessons as $l) if ((int)$l['id'] === (int)$path['next']['id']) $next = $l; }
else foreach ($chapters as $ch) foreach ($byChapter[$ch['id']] ?? [] as $l) if (!$next && !$l['completed_at']) $next = $l;
$totalMin = array_sum(array_column($lessons, 'duration_min'));
$win = course_window($co);
$ev = $isStudent && $co['cert_on'] ? cert_eval((int)$u['id'], $co) : null;
$myCert = $isStudent ? row('SELECT * FROM certificates WHERE user_id = ? AND course_id = ? AND revoked_at IS NULL', [$u['id'], $id]) : null;
if ($isStudent && $win !== 'open') $next = null;

app_start($co['title'], $isStudent ? 'learn' : 't_courses');
$crumbs = $isStudent ? crumbs(['Khóa học của tôi' => url('learn'), $co['title'] => null]) : crumbs(['Khóa học' => url('t_courses'), $co['title'] => url('t_course', ['id' => $id]), 'Xem trước' => null]);
?>
<?= $crumbs ?>
<section class="card course-hero" data-anim>
  <img class="course-hero-art" src="assets/img/art/books.webp?v=<?= APP_VERSION ?>" alt="" aria-hidden="true">
  <div class="card-body" style="padding:28px;display:flex;gap:22px;align-items:center;flex-wrap:wrap">
    <?= subject_tile($co['subject_icon'], $co['subject_color'], 'lg') ?>
    <div class="grow" style="min-width:240px">
      <div class="row"><?= subject_badge($co) ?><?php if ($co['grade_name']): ?><span class="badge"><?= e($co['grade_name']) ?></span><?php endif; ?><?php if (!$isStudent): ?><span class="badge b-amber"><?= icon('eye') ?>Chế độ xem trước</span><?php endif; ?></div>
      <h1 style="font-size:26px;margin-top:10px"><?= e($co['title']) ?></h1>
      <div class="muted mt-1"><?= e($co['teacher_name'] ?? '') ?> · <?= count($chapters) ?> chương · <?= count($lessons) ?> bài<?= $totalMin ? ' · khoảng ' . $totalMin . ' phút' : '' ?></div>
      <?php if ($co['starts_at'] || $co['ends_at']): ?><div class="course-term mt-1"><?= icon('calendar') ?><span>Thời gian học: <b><?= e(vn_date($co['starts_at'], true)) ?></b> → <b><?= e(vn_date($co['ends_at'], true)) ?></b></span><?= course_window_badge($co) ?></div><?php endif; ?>
    </div>
    <?php if ($next): ?><a class="btn btn-primary btn-lg" href="<?= e(url('lesson', ['id' => $next['id']])) ?>"><?= icon('play-solid') ?><?= $p['done'] ? 'Học tiếp' : 'Bắt đầu học' ?></a>
    <?php elseif ($myCert): ?><a class="btn btn-primary btn-lg" href="<?= e(cert_url($myCert)) ?>"><?= icon('medal') ?>Xem giấy chứng nhận</a>
    <?php elseif ($isStudent && $win === 'ended'): ?><span class="badge" style="height:36px;padding:0 16px;font-size:14px"><?= icon('lock') ?>Khóa học đã kết thúc</span>
    <?php elseif ($isStudent && $win === 'upcoming'): ?><span class="badge b-blue" style="height:36px;padding:0 16px;font-size:14px"><?= icon('clock') ?>Mở lúc <?= e(vn_date($co['starts_at'], true)) ?></span>
    <?php elseif ($lessons): ?><span class="badge b-green" style="height:36px;padding:0 16px;font-size:14px"><?= icon('trophy') ?>Đã hoàn thành khóa học</span><?php endif; ?>
  </div>
  <?php if ($isStudent): ?>
    <div style="padding:0 28px 24px"><div class="row-between small" style="margin-bottom:8px"><span class="muted">Tiến độ</span><b data-course-progress-label><?= $p['done'] ?>/<?= $p['total'] ?> bài · <?= $p['pct'] ?>%</b></div><?= progress_bar($p['pct'], 'lg') ?></div>
  <?php endif; ?>
</section>

<?php if ($isStudent && $win === 'upcoming'): ?><div class="alert alert-info mt-3" data-anim><?= icon('clock') ?><span>Khóa học <b>chưa mở</b>. Bài học mở lúc <b><?= e(vn_date($co['starts_at'], true)) ?></b> và kết thúc lúc <b><?= e(vn_date($co['ends_at'], true)) ?></b>.</span></div><?php endif; ?>
<?php if ($isStudent && $ev): ?>
<section class="card mt-3 cert-status <?= $myCert ? 'is-done' : ($win === 'ended' ? 'is-closed' : '') ?>" data-anim>
  <div class="cert-status-ic"><?= icon('medal') ?></div>
  <div class="grow">
    <?php if ($myCert): ?>
      <h2>Chúc mừng! Em đã nhận giấy chứng nhận</h2>
      <p class="muted">Xếp loại <b><?= e($myCert['rank_label']) ?></b><?= json_decode((string)$myCert['detail'], true)['has_score'] ?? true ? ' · điểm tổng kết <b>' . e(vn_score((float)$myCert['score'])) . '/10</b>' : '' ?> · mã <?= e($myCert['code']) ?></p>
    <?php elseif ($win === 'ended'): ?>
      <h2>Khóa học đã kết thúc<?= $ev['eligible'] ? '' : ' · em chưa đạt chứng nhận' ?></h2>
      <p class="muted"><?= $ev['eligible'] ? 'Em đủ điều kiện, giấy chứng nhận đang được cấp. Tải lại trang sau ít phút.' : e(implode(' · ', $ev['why'])) . '. Liên hệ giáo viên nếu cần hỗ trợ.' ?></p>
    <?php else: ?>
      <h2>Giấy chứng nhận khi hoàn thành</h2>
      <p class="muted">Hoàn thành trước <b><?= e(vn_date($co['ends_at'], true)) ?></b>: tiến độ từ <?= (int)$co['cert_min_progress'] ?>% và điểm tổng kết từ <?= e(vn_num((float)$co['cert_min_score'])) ?>.</p>
    <?php endif; ?>
    <?php if (!$myCert): ?><div class="cert-mini">
      <span class="<?= $ev['progress'] >= (int)$co['cert_min_progress'] ? 'ok' : '' ?>"><?= icon($ev['progress'] >= (int)$co['cert_min_progress'] ? 'check-circle' : 'clock') ?>Tiến độ <b><?= $ev['progress'] ?>%</b></span>
      <span class="<?= $ev['score'] === null || $ev['score'] >= (float)$co['cert_min_score'] ? 'ok' : '' ?>"><?= icon($ev['score'] === null || $ev['score'] >= (float)$co['cert_min_score'] ? 'check-circle' : 'clock') ?>Tổng kết<?= $win !== 'ended' && !$myCert ? ' (tạm tính)' : '' ?> <b><?= e(vn_num($ev['score'])) ?></b></span>
      <?php if ($ev['quiz'] !== null): ?><span>KT trong khóa <b><?= e(vn_num($ev['quiz'])) ?></b></span><?php endif; ?>
      <?php if ($ev['exam'] !== null): ?><span>Đề thi <b><?= e(vn_num($ev['exam'])) ?></b></span><?php endif; ?>
      <?php if ($ev['hw'] !== null): ?><span>Bài tập <b><?= e(vn_num($ev['hw'])) ?></b></span><?php endif; ?>
      <?php if ($ev['eligible']): ?><span class="ok"><?= icon('medal') ?>Dự kiến: <b><?= e($ev['rank']) ?></b></span><?php endif; ?>
    </div><?php endif; ?>
  </div>
  <?php if ($myCert): ?><a class="btn btn-primary" href="<?= e(cert_url($myCert)) ?>"><?= icon('download') ?>Xem &amp; tải</a><?php endif; ?>
</section>
<?php endif; ?>
<?php if ($isStudent && $path && $path['mode'] !== PATH_FREE && $lessons): $plv = $path['level']; $pneed = SKIP_NEED[$plv ?? ''] ?? null; ?>
<div class="path-rule mt-3" data-anim>
  <span class="path-rule-ic"><?= icon('map') ?></span>
  <div class="grow">
    <b>Học theo lộ trình</b>
    <p>Học xong bài trước mới mở bài sau, xong chương này mới mở chương sau. Bài đã học luôn mở để em ôn lại.</p>
    <?php if ($path['mode'] === PATH_SKIP): ?>
      <p class="path-rule-lv"><?= level_badge($plv) ?>
      <?php if ($pneed): ?>Em được <b>học vượt</b>: làm bài kiểm tra cuối chương đang học, đạt từ <b><?= $pneed ?>%</b> là mở chương sau (<?= SKIP_TRIES ?> lượt mỗi chương). Muốn tới chương xa thì vượt lần lượt từng chương.
      <?php elseif ($plv === 'yeu'): ?>Lớp Yếu học chắc từng bài, chưa học vượt. Lên lớp Trung bình là được học vượt.
      <?php else: ?>Làm bài test đầu vào để được xếp lớp. Từ lớp Trung bình trở lên được học vượt.<?php endif; ?></p>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>
<?php if ($co['description']): ?><div class="card card-pad mt-3 reading" data-anim style="font-size:15.5px"><?= render_text($co['description']) ?></div><?php endif; ?>

<?php if ($isStudent && ($cSkills = course_skills($id))): $mm = user_mastery((int)$u['id'], array_keys($cSkills)); $strong = count(array_filter($mm, fn($r) => (float)$r['mastery'] >= 0.7)); ?>
<section class="card mt-3 skill-map" data-anim>
  <div class="card-head"><div><h2 style="margin:0">Bản đồ năng lực của khóa</h2><small class="muted"><?= $strong ?>/<?= count($cSkills) ?> kỹ năng đã vững · cập nhật sau mỗi bài kiểm tra</small></div>
    <a class="btn btn-sm btn-outline" href="<?= e(url('skills')) ?>"><?= icon('activity') ?><span class="hide-sm">Chi tiết</span></a></div>
  <div class="skill-chips">
    <?php foreach ($cSkills as $sid => $s): $m = isset($mm[$sid]) ? (float)$mm[$sid]['mastery'] : null; [$lb, $cls] = mastery_level($m); ?>
      <a class="skill-chip <?= $cls ?>" href="<?= e(url('practice', ['skill' => $sid])) ?>" title="<?= e($lb) ?> · bấm để luyện"><span class="sc-name"><?= e($s['name']) ?></span><span class="sc-pct"><?= $m === null ? '—' : (int)round($m * 100) . '%' ?></span></a>
    <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<?php $bank = course_exam_bank($id, $isStudent ? (int)$u['id'] : null); $bankN = array_sum(array_map('count', $bank)); ?>
<?php if ($bankN): ?>
<nav class="course-tabs mt-3" aria-label="Mục của khóa học">
  <a href="#muc-hoc" class="active"><?= icon('book-open') ?>Mục học <span class="badge"><?= count($lessons) ?> bài</span></a>
  <?php foreach ($bank as $c => $lst): ?><a href="#de-<?= e($c) ?>"><?= icon(EXAM_CAT_ICONS[$c]) ?><?= e(exam_cat_label($c, $co['grade_name'])) ?> <span class="badge"><?= count($lst) ?></span></a><?php endforeach; ?>
</nav>
<?php endif; ?>

<div class="mt-3" id="muc-hoc">
  <?php if (!$lessons): ?><div class="card"><?= empty_state('book-open', 'Khóa học chưa có bài giảng', 'Giáo viên sẽ sớm đăng bài.') ?></div><?php endif; ?>
  <?php $n = 0; foreach ($chapters as $ch): if (empty($byChapter[$ch['id']])) continue; $n++; ?>
    <div class="chapter" data-anim>
      <?php $cst = $path['chapters'][(int)$ch['id']] ?? null; $cs = $cst['state'] ?? ''; ?>
      <div class="chapter-head<?= $cs ? ' cs-' . $cs : '' ?>"><span class="badge b-blue">Chương <?= $n ?></span><h3 class="grow"><?= e($ch['title']) ?></h3>
        <?php if ($cs === 'done'): ?><span class="badge b-green"><?= icon('check') ?>Đã xong</span>
        <?php elseif ($cs === 'skipped'): ?><span class="badge b-green"><?= icon('zap') ?>Đã vượt</span>
        <?php elseif ($cs === 'locked'): ?><span class="badge"><?= icon('lock') ?>Chưa mở</span>
        <?php elseif ($cs === 'current'): ?><span class="badge b-blue">Đang học · <?= (int)$cst['done'] ?>/<?= (int)$cst['total'] ?></span>
        <?php endif; ?><span class="count"><?= count($byChapter[$ch['id']]) ?> bài</span></div>
      <?php if ($cs === 'current' && !empty($cst['skip'])): $sk = $cst['skip']; ?>
        <div class="skip-box<?= $sk['need'] && ($sk['left'] || $sk['open']) ? '' : ' off' ?>">
          <span class="skip-ic"><?= icon('zap') ?></span>
          <div class="grow">
            <?php if ($sk['open']): ?><b>Em đang làm dở bài vượt chương</b><small>Làm tiếp và nộp bài. Đạt từ <?= (int)$sk['need'] ?>% là mở chương sau.</small>
            <?php elseif ($sk['need'] && $sk['left']): ?><b>Đã vững chương này? Học vượt!</b><small>Làm bài kiểm tra cuối chương, đạt từ <b><?= (int)$sk['need'] ?>%</b> là mở chương sau. Chỉ có <?= (int)$sk['left'] ?> lượt, không đạt thì học tiếp từng bài.</small>
            <?php elseif ($sk['best'] !== null): ?><b>Lượt vượt chương đã dùng: <?= (int)$sk['best'] ?>%</b><small>Chưa đạt <?= (int)$sk['need'] ?>%. Em học tiếp các bài trong chương nhé, xong chương là mở chương sau.</small>
            <?php elseif ($sk['level'] === 'yeu'): ?><b>Học chắc từng bài</b><small>Lớp Yếu chưa học vượt. Làm tốt các bài kiểm tra để lên lớp Trung bình, khi đó em được học vượt.</small>
            <?php else: ?><b>Học vượt</b><small>Làm bài test đầu vào để được xếp lớp. Từ lớp Trung bình trở lên được học vượt.</small><?php endif; ?>
          </div>
          <?php if ($sk['need'] && ($sk['left'] || $sk['open'])): ?><a class="btn btn-sm btn-primary" href="<?= e($sk['open'] ? url('quiz', ['attempt' => $sk['open']]) : url('lesson', ['id' => $sk['lesson']])) ?>"><?= icon($sk['open'] ? 'play-solid' : 'zap') ?><?= $sk['open'] ? 'Làm tiếp' : 'Thi vượt' ?></a><?php endif; ?>
        </div>
      <?php endif; ?>
      <?php foreach ($byChapter[$ch['id']] as $l): ?>
        <a class="lesson-row<?= $l['locked'] || ($isStudent && $win !== 'open') ? ' locked' : '' ?><?= $next && (int)$next['id'] === (int)$l['id'] ? ' up-next' : '' ?>" href="<?= e(url('lesson', ['id' => $l['id']])) ?>" data-lesson-row="<?= (int)$l['id'] ?>">
          <span class="type t-<?= e($l['type']) ?>"><?= icon(lesson_type_icon($l['type'])) ?></span>
          <span class="title"><?= e($l['title']) ?><?= quiz_chips($l + ['nq' => $qCounts[(int)$l['id']] ?? 0, 'ness' => $qEss[(int)$l['id']] ?? 0]) ?><small><?= e(lesson_type_label($l['type'])) ?><?= $l['type'] === 'quiz' ? ' · ' . ($qCounts[(int)$l['id']] ?? 0) . ' câu' : ($l['duration_min'] ? ' · ' . (int)$l['duration_min'] . ' phút' : '') ?><?= isset($bestScores[(int)$l['id']]) ? ' · điểm cao nhất ' . $bestScores[(int)$l['id']] . '%' : '' ?><?= !$l['completed_at'] && !$l['locked'] && $l['percent'] > 0 ? ' · đã học ' . $l['percent'] . '%' : '' ?></small></span>
          <?php if ($next && (int)$next['id'] === (int)$l['id'] && $isStudent): ?><span class="badge b-blue hide-sm">Học tiếp</span><?php endif; ?><?php if ($isStudent && $l['skip']): ?><span class="badge b-amber hide-sm"><?= icon('zap') ?>Thi vượt</span><?php endif; ?>
          <?php if ($isStudent): ?><?= $l['completed_at'] ? '<span class="done-ic">' . icon('check') . '</span>' : ($l['locked'] ? '<span class="lock-ic">' . icon('lock') . '</span>' : ($l['percent'] > 0 ? '<span class="mini-ring" style="--p:' . $l['percent'] . '"></span>' : '<span class="todo-ic"></span>')) ?><?php endif; ?>
        </a>
      <?php endforeach; ?>
    </div>
  <?php endforeach; ?>
</div>

<?php if ($bankN): ?>
<section class="mt-4" id="kho-de">
  <h2 class="section-title">Kho đề của khóa học <span class="badge"><?= $bankN ?> đề</span></h2>
  <p class="small muted" style="margin:-4px 0 6px">Đề bám sát chương trình: kiểm tra thường xuyên sau từng chương, giữa kì, cuối kì và đề thi. Chấm ngay, có lời giải từng câu, làm lại không giới hạn.</p>
  <?php foreach ($bank as $c => $lst): ?>
    <div class="chapter" id="de-<?= e($c) ?>" data-anim>
      <div class="chapter-head"><span class="badge b-amber"><?= icon(EXAM_CAT_ICONS[$c], 'ic-xs') ?></span><h3 class="grow"><?= e(exam_cat_label($c, $co['grade_name'])) ?></h3><span class="count"><?= count($lst) ?> đề</span></div>
      <?php foreach ($lst as $x): $lk = $isStudent ? exam_locked($x, (int)$u['id']) : null; ?>
        <a class="lesson-row<?= $lk ? ' locked' : '' ?>" href="<?= e(url('exam', ['id' => $x['id']])) ?>">
          <span class="type t-quiz"><?= icon('clipboard') ?></span>
          <span class="title"><?= e($x['title']) ?><small><?= (int)$x['qn'] ?> câu<?= (int)$x['time_limit_min'] ? ' · ' . (int)$x['time_limit_min'] . ' phút' : '' ?><?= isset($x['my_best']) && $x['my_best'] !== null ? ' · điểm cao nhất ' . score10($x['my_best']) : '' ?></small></span>
          <?php if (!empty($x['free'])): ?><span class="badge b-green hide-sm">Làm thử miễn phí</span><?php endif; ?>
          <?= $lk ? '<span class="lock-ic">' . icon('lock') . '</span>' : (isset($x['my_best']) && $x['my_best'] !== null ? '<span class="done-ic">' . icon('check') . '</span>' : '<span class="todo-ic"></span>') ?>
        </a>
      <?php endforeach; ?>
    </div>
  <?php endforeach; ?>
</section>
<?php endif; ?>
<?php app_end();
