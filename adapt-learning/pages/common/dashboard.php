<?php
/* Trang tổng quan — cập nhật 19/11: khung chọn khóa học cho học sinh mới */
/** Trang tổng quan, nội dung khác nhau theo vai trò */
$u = require_login();
$uid = (int)$u['id'];

// Học sinh mới: trang Tổng quan hiện ngay các khóa để em chọn (khóa có bài kiểm tra đầu vào → tự xếp lớp), không chuyển trang nữa
$pickCourses = $u['role'] === 'student' && function_exists('adaptive_courses_for') ? adaptive_courses_for($u) : [];
if (!$pickCourses && $u['role'] === 'student' && empty($_SESSION['pl_auto']) && !val('SELECT 1 FROM placement_attempts WHERE user_id = ? AND submitted_at IS NOT NULL LIMIT 1', [$uid]) && placement_pending($u)) {
    $_SESSION['pl_auto'] = 1;
    flash('info', 'Chào mừng em! Làm bài kiểm tra đầu vào ngắn để hệ thống xếp em vào lớp đúng năng lực nhé.');
    redirect(url('placement'));
}
app_start('Tổng quan', 'dashboard');

/* =================== HỌC SINH =================== */
if ($u['role'] === 'student'):
    $classes = student_classes($uid);
    $myCourses = rows("SELECT co.id, co.title, s.name subject_name, s.color subject_color, s.icon subject_icon, t.name teacher_name
                         FROM courses co LEFT JOIN subjects s ON s.id = co.subject_id LEFT JOIN users t ON t.id = co.teacher_id
                        WHERE co.status = 'published' AND co.id IN (SELECT x.course_id FROM " . student_courses_sql() . " x)
                     ORDER BY (SELECT MAX(lp.last_view_at) FROM lesson_progress lp JOIN lessons l ON l.id = lp.lesson_id JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = co.id AND lp.user_id = ?) DESC, co.title", [$uid, $uid, $uid]);
    $doneCount = (int)val('SELECT COUNT(*) FROM lesson_progress WHERE user_id = ? AND completed_at IS NOT NULL', [$uid]);
    $pcts = [];
    foreach ($myCourses as &$c) { $c['prog'] = course_progress((int)$c['id'], $uid); $pcts[] = $c['prog']['pct']; }
    unset($c);
    $avg = $pcts ? (int)round(array_sum($pcts) / count($pcts)) : 0;
    $streak = streak($uid);
    $next = next_lesson_for($uid);
    $courseIds = array_map('intval', array_column($myCourses, 'id'));
    $newLessons = $courseIds ? rows(
        "SELECT l.id, l.title, l.type, l.created_at, co.title course_title, s.color subject_color
           FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id AND co.status = 'published'
      LEFT JOIN subjects s ON s.id = co.subject_id
          WHERE l.status = 'published' AND co.id IN (" . in_list($courseIds) . ")
          ORDER BY l.created_at DESC, l.id DESC LIMIT 5", $courseIds) : [];
    $grade = $u['grade_id'] ? val('SELECT name FROM grades WHERE id = ?', [$u['grade_id']]) : null;

    page_head(greeting() . ', ' . first_name($u['name']), e(vn_today()) . ($grade ? ' · ' . e($grade) : ''), store_on() ? '<a class="btn btn-outline" href="' . e(url('catalog')) . '">' . icon('compass') . 'Khám phá khóa học</a>' : '<a class="btn btn-outline" href="' . e(url('classes')) . '">' . icon('key') . 'Nhập mã lớp</a>');
    $pendingTests = placement_pending($u);
    $unplaced = array_values(array_filter($pickCourses, fn($c) => $c['state'] !== 'placed'));
    if ($unplaced) $pendingTests = [];   // đã có khung chọn khóa ở trên, không lặp lại thanh nhắc bài test
    ?>
    <?php if ($unplaced): $first = count($unplaced) === count($pickCourses); ?>
      <section class="cpick-wrap" data-anim>
        <div class="cpick-head">
          <span class="cpick-ic"><?= icon('target') ?></span>
          <div><h2><?= $first ? 'Chào em! Chọn khóa học để bắt đầu' : 'Khóa học khác của trường' ?></h2>
          <p><?= $first ? 'Em học lớp mấy thì chọn khóa lớp đó. Làm <b>bài kiểm tra đầu vào</b> khoảng 30 phút, hệ thống sẽ <b>tự xếp em vào lớp vừa sức</b> (Yếu, Trung bình, Khá, Giỏi) và giao bài phù hợp.' : 'Muốn học thêm khóa nào, em làm bài kiểm tra đầu vào của khóa đó để được xếp lớp.' ?></p></div>
        </div>
        <div class="cpick-grid"><?= adaptive_course_cards($first ? $pickCourses : $unplaced) ?></div>
      </section>
    <?php endif; ?>
    <?php if (sv_on() && ($svTodo = array_values(array_filter(sv_open_waves(), fn($w) => !(($r = sv_get($uid, $w)) && $r['submitted_at']))))): ?>
      <div class="card card-pad sv-banner mb-3" data-anim><span class="sv-banner-ic"><?= icon('clipboard') ?></span><div class="grow"><b>Phiếu tự đánh giá: <?= e(SV_WAVES[$svTodo[0]][0]) ?> đang mở</b><p class="small muted" style="margin:2px 0 0">Khoảng 10–15 phút. Hệ thống dùng câu trả lời để gợi ý cách học và cảnh báo sớm khi bạn gặp khó. Không ảnh hưởng điểm.</p></div>
        <a class="btn btn-primary" href="<?= e(url('survey', ['wave' => $svTodo[0]])) ?>"><?= icon('arrow-right') ?>Làm phiếu</a></div>
    <?php endif; ?>
    <?php if ($pendingTests): $pt = $pendingTests[0]; ?>
      <div class="banner placement-banner" data-anim>
        <span class="banner-ic"><?= icon('target') ?></span>
        <div class="grow"><b>Làm bài kiểm tra đầu vào: <?= e($pt['title']) ?></b><span>Khoảng <?= (int)$pt['time_limit_min'] ?> phút · biết ngay năng lực của em và được gợi ý lớp học phù hợp<?= count($pendingTests) > 1 ? ' · còn ' . (count($pendingTests) - 1) . ' bài khác' : '' ?>.</span></div>
        <a class="btn btn-red" href="<?= e(url('placement')) ?>"><?= icon('play-solid') ?>Làm ngay</a>
      </div>
      <div class="mt-2"></div>
    <?php endif; ?>
    <div class="grid g-4">
      <div class="card stat" data-anim><span class="stat-ic"><?= icon('book-open') ?></span><div><div class="stat-label">Khóa đang học</div><div class="stat-value" data-count="<?= count($myCourses) ?>">0</div></div></div>
      <div class="card stat" data-anim><span class="stat-ic green"><?= icon('check-circle') ?></span><div><div class="stat-label">Bài đã học xong</div><div class="stat-value" data-count="<?= $doneCount ?>">0</div></div></div>
      <div class="card stat" data-anim><span class="stat-ic"><?= icon('target') ?></span><div><div class="stat-label">Tiến độ trung bình</div><div class="stat-value"><span data-count="<?= $avg ?>" data-suffix="%">0</span></div></div></div>
      <div class="card stat" data-anim><span class="stat-ic amber"><?= icon('flame') ?></span><div><div class="stat-label">Chuỗi ngày học</div><div class="stat-value"><span data-count="<?= $streak ?>">0</span> <small>ngày</small></div></div></div>
    </div>

    <?php $missions = missions_for($uid); if ($missions): $mDone = count(array_filter($missions, fn($x) => $x['done'])); ?>
      <section class="card missions mt-3" data-anim>
        <div class="card-head"><div><h2 style="margin:0">Nhiệm vụ hôm nay</h2><small class="muted">Hệ thống chọn theo năng lực của em · xong hết được thưởng XP</small></div>
          <span class="pring sm" style="--p:<?= (int)round($mDone * 100 / count($missions)) ?>"><b><?= $mDone ?>/<?= count($missions) ?></b></span></div>
        <div class="mission-list">
          <?php foreach ($missions as $ms): ?>
            <a class="mission<?= $ms['done'] ? ' done' : '' ?>" href="<?= e($ms['url']) ?>">
              <span class="mi-ic"><?= icon($ms['done'] ? 'check' : $ms['icon']) ?></span>
              <span class="meta"><b class="ellipsis"><?= e($ms['title']) ?></b><small class="ellipsis"><?= e($ms['sub']) ?></small></span>
              <?= $ms['done'] ? '<span class="badge b-green">Xong</span>' : icon('chevron-right') ?>
            </a>
          <?php endforeach; ?>
        </div>
        <div class="card-foot small"><a href="<?= e(url('skills')) ?>"><b><?= icon('activity') ?> Xem bản đồ năng lực của em</b></a></div>
      </section>
    <?php elseif ($next): ?>
      <div class="banner dark mt-3" data-anim>
        <span class="banner-ic"><?= icon(lesson_type_icon($next['type'])) ?></span>
        <div class="grow"><b>Học tiếp: <?= e($next['title']) ?></b><p><?= e($next['course_title']) ?> · <?= e(lesson_type_label($next['type'])) ?></p></div>
        <a class="btn btn-red" href="<?= e(url('lesson', ['id' => $next['id']])) ?>">Vào học<?= icon('arrow-right') ?></a>
      </div>
    <?php elseif (!$myCourses && $unplaced): ?>
      <?php /* Học sinh mới: đã có khung chọn khóa học ở trên */ ?>
    <?php elseif (!$myCourses): ?>
      <div class="banner mt-3" data-anim>
        <span class="banner-ic"><?= icon('compass') ?></span>
        <div class="grow"><b>Chọn khóa học đầu tiên của bạn</b><p>Có nhiều khóa miễn phí, học cùng thầy AI từng bước. Nếu trung tâm đã xếp lớp, hãy nhập mã lớp.</p></div>
        <a class="btn btn-primary" href="<?= e(url('catalog')) ?>">Khám phá khóa học</a>
      </div>
    <?php else: ?>
      <div class="banner mt-3" data-anim>
        <span class="banner-ic"><?= icon('trophy') ?></span>
        <div class="grow"><b>Bạn đã học hết các bài hiện có</b><p>Tuyệt vời! Bài mới sẽ xuất hiện ở đây khi giáo viên đăng.</p></div>
      </div>
    <?php endif; ?>

    <div class="grid g-main mt-3">
      <section>
        <div class="row-between" style="margin-bottom:14px"><h2 style="font-size:19px">Khóa học của tôi</h2><a href="<?= e(url('learn')) ?>" class="small"><b>Xem tất cả</b></a></div>
        <?php if (!$myCourses): ?>
          <div class="card"><?= empty_state('book-open', 'Bạn chưa ghi danh khóa học nào', 'Chọn khóa học phù hợp, học thử bài đầu miễn phí.', '<a class="btn btn-primary" href="' . e(url('catalog')) . '">' . icon('compass') . 'Khám phá khóa học</a>') ?></div>
        <?php else: ?>
          <div class="grid g-2">
            <?php foreach (array_slice($myCourses, 0, 6) as $c): ?>
              <a class="card hover class-card" href="<?= e(url('course', ['id' => $c['id']])) ?>" data-anim>
                <div class="row" style="gap:14px;flex-wrap:nowrap"><?= subject_tile($c['subject_icon'], $c['subject_color']) ?><div class="grow"><h3 class="ellipsis"><?= e($c['title']) ?></h3><div class="sub ellipsis"><?= e($c['teacher_name'] ?? '') ?></div></div></div>
                <div class="foot"><div class="pct-row"><span><?= $c['prog']['done'] ?>/<?= $c['prog']['total'] ?> bài</span><b><?= $c['prog']['pct'] ?>%</b></div><?= progress_bar($c['prog']['pct'], $c['prog']['pct'] >= 100 ? 'done' : '') ?></div>
              </a>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <?php if ($classes): ?>
          <div class="row-between mt-3" style="margin-bottom:10px"><h2 style="font-size:17px">Lớp kèm của tôi</h2><a href="<?= e(url('classes')) ?>" class="small"><b>Xem tất cả</b></a></div>
          <div class="card list"><?php foreach (array_slice($classes, 0, 4) as $c): ?><a class="list-item" href="<?= e(url('class', ['id' => $c['id']])) ?>"><?= subject_tile($c['subject_icon'], $c['subject_color'], 'sm') ?><span class="meta"><b class="ellipsis"><?= e($c['name']) ?></b><small class="ellipsis"><?= e($c['teacher_name'] ?? '') ?></small></span><?= icon('chevron-right') ?></a><?php endforeach; ?></div>
        <?php endif; ?>
      </section>
      <aside class="stack">
        <?= live_upcoming_card($u) ?>
        <?php $sg = study_goal($uid); $gp = min(100, (int)round($sg['today'] * 100 / $sg['goal'])); ?>
        <section class="card card-pad goal-card" data-anim>
          <div class="row-between"><div><b style="font-size:16px"><?= icon('flame') ?> Chuỗi <?= $streak ?> ngày</b><div class="small muted">Mỗi ngày làm ít nhất <?= $sg['goal'] ?> câu để giữ chuỗi</div></div>
            <a class="btn btn-sm <?= $sg['today'] >= $sg['goal'] ? 'btn-ghost' : 'btn-primary' ?>" href="<?= e(url('practice', ['new' => 1])) ?>"><?= $sg['today'] >= $sg['goal'] ? icon('check') . 'Đạt' : icon('play-solid') . 'Luyện' ?></a></div>
          <div class="goal-row mt-2"><span><b><?= min($sg['today'], 999) ?>/<?= $sg['goal'] ?></b> câu hôm nay</span><div class="progress<?= $gp >= 100 ? ' done' : '' ?>"><span style="--w:<?= $gp ?>%"></span></div></div>
          <div class="week-dots mt-2"><?php foreach ($sg['week'] as $d): ?><div><span><?= $d['label'] ?></span><i class="<?= $d['on'] ? 'on' : '' ?><?= $d['today'] ? ' today' : '' ?>"></i></div><?php endforeach; ?></div>
          <div class="mini-stats mt-2"><div><b><?= $sg['best'] ?></b><small>chuỗi dài nhất</small></div><div><b><?= num($sg['q30']) ?></b><small>câu / 30 ngày</small></div><div><b><?= num($sg['minutes']) ?></b><small>phút học</small></div></div>
          <div class="small mt-2"><a href="<?= e(url('skills', ['tab' => 'progress'])) ?>"><b><?= icon('chart') ?> Xem tiến độ học tập</b></a></div>
        </section>
        <?php $me = xp_my_rank($u); $lv = xp_level(xp_total((int)$u['id']));
              $openExams = array_values(array_filter(exams_for_student($u), fn($x) => exam_state($x) === 'open' && !$x['my_n'])); ?>
        <a class="card card-pad me-card dash-rank-card" href="<?= e(url('leaderboard')) ?>" data-anim>
          <div class="dash-rank"><span class="xp-ic" style="background:rgba(255,255,255,.15);color:#FFD86B"><?= icon('trophy') ?></span>
            <div class="grow"><small>Hạng tuần · <?= e($me['scope']) ?></small><div style="font-size:22px;font-weight:800"><?= $me['rank'] ? '#' . $me['rank'] . ' <small>/ ' . $me['of'] . '</small>' : 'Chưa xếp hạng' ?></div></div>
            <div class="text-right"><b style="font-size:20px"><?= num($me['xp']) ?></b><br><small>XP tuần</small></div></div>
          <div class="progress mt-2"><span style="--w:<?= $lv['pct'] ?>%"></span></div><small>Cấp <?= $lv['level'] ?> · còn <?= num($lv['need'] - $lv['into']) ?> XP lên cấp <?= $lv['level'] + 1 ?></small>
        </a>
        <?php $hwDue = array_values(array_filter(hw_for_student((int)$u['id']), fn($x) => !$x['sub_id'] || $x['sub_status'] === 'returned')); ?>
        <?php if ($hwDue): ?>
          <div class="card" data-anim>
            <div class="card-head"><h2>Bài tập cần nộp</h2><a class="small" href="<?= e(url('assignments')) ?>"><b>Tất cả</b></a></div>
            <div class="list">
              <?php foreach (array_slice($hwDue, 0, 3) as $x): $late = $x['due_at'] && strtotime($x['due_at']) < time(); ?>
                <a class="list-item" href="<?= e(url('assignment', ['id' => $x['id']])) ?>"><?= subject_tile($x['subject_icon'], $x['subject_color'], 'sm') ?>
                  <span class="meta"><b class="ellipsis"><?= e($x['title']) ?></b><small class="ellipsis<?= $late ? ' text-red' : '' ?>"><?= $x['sub_status'] === 'returned' ? 'Cần làm lại · ' : '' ?><?= e(hw_due_label($x['due_at'])) ?></small></span><?= icon('chevron-right') ?></a>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endif; ?>
        <?php if ($openExams): ?>
          <div class="card" data-anim>
            <div class="card-head"><h2>Đề đang chờ em</h2><a class="small" href="<?= e(url('exams')) ?>"><b>Tất cả</b></a></div>
            <div class="list">
              <?php foreach (array_slice($openExams, 0, 3) as $x): ?>
                <a class="list-item" href="<?= e(url('exam', ['id' => $x['id']])) ?>">
                  <?= subject_tile($x['subject_icon'], $x['subject_color'], 'sm') ?>
                  <span class="meta"><b class="ellipsis"><?= e($x['title']) ?></b><small class="ellipsis"><?= e(exam_kind_label($x['kind'])) ?> · <?= (int)$x['time_limit_min'] ? (int)$x['time_limit_min'] . ' phút' : 'không giới hạn giờ' ?><?= $x['close_at'] ? ' · hạn ' . e(vn_date($x['close_at'], true)) : '' ?></small></span><?= icon('chevron-right') ?>
                </a>
              <?php endforeach; ?>
            </div>
          </div>
        <?php endif; ?>
        <div class="card" data-anim>
          <div class="card-head"><h2>Bài giảng mới</h2></div>
          <?php if (!$newLessons): ?><p class="card-body muted small">Chưa có bài giảng nào.</p><?php endif; ?>
          <div class="list">
            <?php foreach ($newLessons as $l): ?>
              <a class="list-item" href="<?= e(url('lesson', ['id' => $l['id']])) ?>">
                <span class="dot-mark" style="--c:<?= e($l['subject_color'] ?: '#1D3B9A') ?>"></span>
                <span class="meta"><b class="ellipsis"><?= e($l['title']) ?></b><small class="ellipsis"><?= e($l['course_title']) ?> · <?= e(time_ago($l['created_at'])) ?></small></span>
              </a>
            <?php endforeach; ?>
          </div>
        </div>
        <?php include __DIR__ . '/_notif_card.php'; ?>
      </aside>
    </div>
<?php
/* =================== GIÁO VIÊN =================== */
elseif ($u['role'] === 'teacher'):
    $classes = rows("SELECT cl.*, s.name subject_name, s.color subject_color, s.icon subject_icon FROM classes cl LEFT JOIN subjects s ON s.id = cl.subject_id WHERE cl.teacher_id = ? AND cl.status = 'active' ORDER BY cl.created_at DESC", [$uid]);
    $studentCount = (int)val("SELECT COUNT(DISTINCT cs.student_id) FROM class_students cs JOIN classes cl ON cl.id = cs.class_id WHERE cl.teacher_id = ? AND cl.status = 'active'", [$uid]);
    $courseCount = (int)val('SELECT COUNT(*) FROM courses WHERE teacher_id = ?', [$uid]);
    $lessonCount = (int)val("SELECT COUNT(*) FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id WHERE co.teacher_id = ? AND l.status = 'published'", [$uid]);
    $activity = rows(
        "SELECT lp.completed_at, us.name, us.avatar_color, l.title, l.id lesson_id
           FROM lesson_progress lp JOIN users us ON us.id = lp.user_id JOIN lessons l ON l.id = lp.lesson_id
           JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id
          WHERE co.teacher_id = ? AND lp.completed_at IS NOT NULL ORDER BY lp.completed_at DESC LIMIT 7", [$uid]);

    page_head(greeting() . ', ' . $u['name'], e(vn_today()),
        '<a class="btn btn-outline" href="' . e(url('t_courses')) . '#new">' . icon('book-open') . 'Tạo khóa học</a><a class="btn btn-primary" href="' . e(url('t_classes')) . '#new">' . icon('plus') . 'Tạo lớp học</a>');
    ?>
    <div class="grid g-4">
      <div class="card stat" data-anim><span class="stat-ic"><?= icon('users') ?></span><div><div class="stat-label">Lớp đang dạy</div><div class="stat-value" data-count="<?= count($classes) ?>">0</div></div></div>
      <div class="card stat" data-anim><span class="stat-ic green"><?= icon('user') ?></span><div><div class="stat-label">Học sinh</div><div class="stat-value" data-count="<?= $studentCount ?>">0</div></div></div>
      <div class="card stat" data-anim><span class="stat-ic red"><?= icon('book-open') ?></span><div><div class="stat-label">Khóa học</div><div class="stat-value" data-count="<?= $courseCount ?>">0</div></div></div>
      <div class="card stat" data-anim><span class="stat-ic amber"><?= icon('play') ?></span><div><div class="stat-label">Bài giảng đã đăng</div><div class="stat-value" data-count="<?= $lessonCount ?>">0</div></div></div>
    </div>

    <div class="grid g-main mt-3">
      <section class="card" data-anim>
        <div class="card-head"><h2>Lớp của tôi</h2><a class="small" href="<?= e(url('t_classes')) ?>"><b>Quản lý lớp</b></a></div>
        <?php if (!$classes): ?>
          <?= empty_state('users', 'Chưa có lớp nào', 'Tạo lớp để nhận mã tham gia gửi cho học sinh.', '<a class="btn btn-primary" href="' . e(url('t_classes')) . '#new">' . icon('plus') . 'Tạo lớp học</a>') ?>
        <?php else: ?>
          <div class="table-wrap"><table class="table">
            <thead><tr><th>Lớp</th><th>Mã lớp</th><th>Sĩ số</th><th>Bài</th><th style="width:28%">Tiến độ trung bình</th></tr></thead>
            <tbody>
            <?php foreach ($classes as $c): $st = class_stats((int)$c['id']); ?>
              <tr>
                <td><a class="person" href="<?= e(url('t_class', ['id' => $c['id']])) ?>"><?= subject_tile($c['subject_icon'], $c['subject_color'], 'sm') ?><span><b><?= e($c['name']) ?></b><small><?= e($c['subject_name'] ?? '') ?></small></span></a></td>
                <td><code><?= e($c['join_code']) ?></code></td>
                <td><?= $st['students'] ?></td>
                <td><?= $st['lessons'] ?></td>
                <td><div class="row" style="flex-wrap:nowrap"><div class="grow"><?= progress_bar($st['avg']) ?></div><b class="small"><?= $st['avg'] ?>%</b></div></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
        <?php endif; ?>
      </section>
      <aside class="stack">
        <?= live_upcoming_card($u) ?>
        <?= care_dashboard_card($u) ?>
        <?php $hwTodo = rows("SELECT a.id, a.title, cl.name class_name, COUNT(x.id) n FROM assignments a JOIN classes cl ON cl.id = a.class_id JOIN assignment_submissions x ON x.assignment_id = a.id AND x.status = 'submitted'
                               WHERE (a.teacher_id = ? OR cl.teacher_id = ?) GROUP BY a.id, a.title, cl.name ORDER BY n DESC LIMIT 4", [$u['id'], $u['id']]); ?>
        <?php if ($hwTodo): ?>
          <div class="card" data-anim>
            <div class="card-head"><h2>Bài tập chờ chấm</h2><a class="small" href="<?= e(url('t_assignments')) ?>"><b>Tất cả</b></a></div>
            <div class="list"><?php foreach ($hwTodo as $h): ?><a class="list-item" href="<?= e(url('t_assignment', ['id' => $h['id']])) ?>"><span class="xp-ic"><?= icon('pen') ?></span><span class="meta"><b class="ellipsis"><?= e($h['title']) ?></b><small><?= e($h['class_name']) ?></small></span><span class="badge b-amber"><?= (int)$h['n'] ?> bài</span></a><?php endforeach; ?></div>
          </div>
        <?php endif; ?>
        <div class="card" data-anim>
          <div class="card-head"><h2>Hoạt động gần đây</h2></div>
          <?php if (!$activity): ?><p class="card-body muted small">Chưa có học sinh nào hoàn thành bài.</p><?php endif; ?>
          <div class="list">
            <?php foreach ($activity as $a): ?>
              <div class="list-item"><?= avatar($a, 'sm') ?><span class="meta"><b class="ellipsis"><?= e($a['name']) ?></b><small class="ellipsis">Đã học xong: <?= e($a['title']) ?></small></span><span class="small muted nowrap"><?= e(time_ago($a['completed_at'])) ?></span></div>
            <?php endforeach; ?>
          </div>
        </div>
        <?php include __DIR__ . '/_notif_card.php'; ?>
      </aside>
    </div>
<?php
/* =================== PHỤ HUYNH =================== */
elseif ($u['role'] === 'parent'):
    $children = rows("SELECT us.*, g.name grade_name FROM parent_links pl JOIN users us ON us.id = pl.student_id LEFT JOIN grades g ON g.id = us.grade_id WHERE pl.parent_id = ? ORDER BY us.name", [$uid]);
    page_head(greeting() . ', ' . $u['name'], 'Theo dõi việc học của con mỗi ngày.', '<a class="btn btn-primary" href="' . e(url('p_children')) . '">' . icon('plus') . 'Liên kết với con</a>');
    if (!$children): ?>
      <div class="card"><?= empty_state('heart', 'Chưa liên kết với tài khoản của con', 'Nhập mã liên kết in trong trang Hồ sơ của học sinh để bắt đầu theo dõi.', '<a class="btn btn-primary" href="' . e(url('p_children')) . '">' . icon('link') . 'Liên kết ngay</a>') ?></div>
    <?php else: ?>
      <?php if ($lc = live_upcoming_card($u)): ?><div class="mb-3"><?= $lc ?></div><?php endif; ?>
      <div class="grid g-2">
        <?php foreach ($children as $ch):
            $cls = student_classes((int)$ch['id']);
            $done = (int)val('SELECT COUNT(*) FROM lesson_progress WHERE user_id = ? AND completed_at IS NOT NULL', [$ch['id']]);
            $recent = rows('SELECT l.title, lp.completed_at FROM lesson_progress lp JOIN lessons l ON l.id = lp.lesson_id WHERE lp.user_id = ? AND lp.completed_at IS NOT NULL ORDER BY lp.completed_at DESC LIMIT 3', [$ch['id']]); ?>
          <div class="card" data-anim>
            <div class="card-head">
              <div class="person"><?= avatar($ch, 'lg') ?><span><b style="font-size:17px"><?= e($ch['name']) ?></b><small><?= e($ch['grade_name'] ?? 'Chưa chọn khối') ?> · <?= count($cls) ?> lớp</small></span></div>
              <a class="btn btn-sm btn-outline" href="<?= e(url('p_child', ['id' => $ch['id']])) ?>">Chi tiết</a>
            </div>
            <div class="card-body">
              <div class="grid g-2" style="gap:12px">
                <div class="stat" style="padding:0"><span class="stat-ic amber"><?= icon('flame') ?></span><div><div class="stat-label">Chuỗi ngày học</div><div class="stat-value"><span data-count="<?= streak((int)$ch['id']) ?>">0</span> <small>ngày</small></div></div></div>
                <div class="stat" style="padding:0"><span class="stat-ic green"><?= icon('check-circle') ?></span><div><div class="stat-label">Bài đã học</div><div class="stat-value" data-count="<?= $done ?>">0</div></div></div>
              </div>
              <div class="bars mt-3">
                <?php foreach ($cls as $c): $p = class_progress((int)$c['id'], (int)$ch['id']); ?>
                  <div class="bar-row"><span class="ellipsis"><?= e($c['name']) ?></span><?= progress_bar($p['pct'], $p['pct'] >= 100 ? 'done' : '') ?><b><?= $p['pct'] ?>%</b></div>
                <?php endforeach; ?>
                <?php if (!$cls): ?><p class="muted small">Con chưa tham gia lớp nào.</p><?php endif; ?>
              </div>
              <?php $pend = count(array_filter(hw_for_student((int)$ch['id']), fn($x) => !$x['sub_id'] || $x['sub_status'] === 'returned'));
                    $lastScore = row("SELECT a.percent, ex.title FROM exam_attempts a JOIN exams ex ON ex.id = a.exam_id WHERE a.user_id = ? AND a.submitted_at IS NOT NULL ORDER BY a.submitted_at DESC LIMIT 1", [$ch['id']]); ?>
              <div class="row mt-3" style="gap:8px">
                <?php if ($pend): ?><span class="badge b-red"><?= icon('pen') ?><?= $pend ?> bài tập chưa nộp</span><?php else: ?><span class="badge b-green"><?= icon('check') ?>Đã nộp đủ bài tập</span><?php endif; ?>
                <?php if ($lastScore): ?><span class="badge b-blue" title="<?= e($lastScore['title']) ?>"><?= icon('clipboard') ?>Đề gần nhất: <?= score10($lastScore['percent']) ?> điểm</span><?php endif; ?>
              </div>
              <?php if ($recent): ?>
                <div class="mt-3 small muted"><b style="color:var(--ink)">Vừa học xong:</b> <?= implode(' · ', array_map(fn($r) => e($r['title']) . ' (' . e(time_ago($r['completed_at'])) . ')', $recent)) ?></div>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
      <?php $kidClasses = array_values(array_unique(array_map('intval', array_column(rows('SELECT cs.class_id FROM parent_links pl JOIN class_students cs ON cs.student_id = pl.student_id WHERE pl.parent_id = ?', [$uid]), 'class_id'))));
            $posts = board_latest($kidClasses, 4); ?>
      <?php if ($posts): ?>
        <section class="card mt-3" data-anim>
          <div class="card-head"><h2>Bảng tin lớp của con</h2><a class="small" href="<?= e(url('board')) ?>"><b>Xem bảng tin</b></a></div>
          <div class="list">
            <?php foreach ($posts as $b): ?>
              <a class="list-item" href="<?= e(url('board', ['class' => $b['class_id']]) . '#post-' . $b['id']) ?>"><?= avatar(['name' => $b['author_name'] ?? '?', 'avatar_color' => $b['avatar_color']], 'sm') ?>
                <span class="meta"><b class="ellipsis"><span class="badge <?= $b['kind'] === 'announce' ? 'b-red' : ($b['kind'] === 'event' ? 'b-amber' : 'b-blue') ?>"><?= e(board_kind_label($b['kind'])) ?></span> <?= e(board_excerpt($b['body'], 110)) ?></b><small><?= e($b['class_name']) ?> · <?= e($b['author_name'] ?? '') ?> · <?= e(time_ago($b['created_at'])) ?></small></span><?= icon('chevron-right') ?></a>
            <?php endforeach; ?>
          </div>
        </section>
      <?php endif; ?>
    <?php endif;

/* =================== QUẢN TRỊ =================== */
else:
    $k = [
        'students' => (int)val("SELECT COUNT(*) FROM users WHERE role = 'student'"),
        'teachers' => (int)val("SELECT COUNT(*) FROM users WHERE role = 'teacher'"),
        'classes'  => (int)val("SELECT COUNT(*) FROM classes WHERE status = 'active'"),
        'lessons'  => (int)val("SELECT COUNT(*) FROM lessons WHERE status = 'published'"),
    ];
    $raw = [];
    foreach (rows('SELECT day, COUNT(*) n FROM study_days WHERE day >= CURDATE() - INTERVAL 29 DAY GROUP BY day') as $r) $raw[$r['day']] = (int)$r['n'];
    $vals = []; $labels = [];
    for ($i = 29; $i >= 0; $i--) {
        $d = date('Y-m-d', strtotime("-$i day"));
        $vals[] = $raw[$d] ?? 0;
        $labels[] = date('d/m', strtotime($d));
    }
    $newUsers = rows('SELECT * FROM users ORDER BY created_at DESC, id DESC LIMIT 6');
    $topClasses = rows("SELECT cl.*, s.name subject_name, s.color subject_color, s.icon subject_icon, t.name teacher_name, g.level,
                               (SELECT COUNT(*) FROM class_students cs WHERE cs.class_id = cl.id) n
                          FROM classes cl LEFT JOIN subjects s ON s.id = cl.subject_id LEFT JOIN users t ON t.id = cl.teacher_id LEFT JOIN grades g ON g.id = cl.grade_id
                         WHERE cl.status = 'active' ORDER BY n DESC, cl.id DESC LIMIT 6");
    page_head('Quản trị hệ thống', e(vn_today()), '<a class="btn btn-outline" href="' . e(url('a_import')) . '">' . icon('sheet') . 'Nhập từ Excel</a><a class="btn btn-primary" href="' . e(url('a_users')) . '#new">' . icon('user-plus') . 'Thêm người dùng</a>');
    ?>
    <div class="grid g-4">
      <div class="card stat" data-anim><span class="stat-ic"><?= icon('user') ?></span><div><div class="stat-label">Học sinh</div><div class="stat-value" data-count="<?= $k['students'] ?>">0</div></div></div>
      <div class="card stat" data-anim><span class="stat-ic red"><?= icon('users') ?></span><div><div class="stat-label">Giáo viên</div><div class="stat-value" data-count="<?= $k['teachers'] ?>">0</div></div></div>
      <div class="card stat" data-anim><span class="stat-ic green"><?= icon('school') ?></span><div><div class="stat-label">Lớp đang mở</div><div class="stat-value" data-count="<?= $k['classes'] ?>">0</div></div></div>
      <div class="card stat" data-anim><span class="stat-ic amber"><?= icon('play') ?></span><div><div class="stat-label">Bài giảng đã đăng</div><div class="stat-value" data-count="<?= $k['lessons'] ?>">0</div></div></div>
    </div>
    <div class="grid g-main mt-3">
      <div class="stack">
        <section class="card" data-anim>
          <div class="card-head"><h2>Học sinh hoạt động 30 ngày</h2><span class="badge b-blue">Hôm nay: <?= end($vals) ?></span></div>
          <div class="card-body"><?= line_chart($vals, $labels) ?></div>
        </section>
        <section class="card" data-anim>
          <div class="card-head"><h2>Lớp học</h2><a class="small" href="<?= e(url('a_classes')) ?>"><b>Xem tất cả</b></a></div>
          <div class="table-wrap"><table class="table">
            <thead><tr><th>Lớp</th><th>Cấp</th><th>Giáo viên</th><th>Sĩ số</th><th>Trạng thái</th></tr></thead>
            <tbody>
              <?php foreach ($topClasses as $c): ?>
                <tr><td><span class="person"><?= subject_tile($c['subject_icon'], $c['subject_color'], 'sm') ?><span><b><?= e($c['name']) ?></b><small><?= e($c['subject_name'] ?? '') ?></small></span></span></td>
                  <td><?= e($c['level'] ? level_label($c['level']) : '—') ?></td><td><?= e($c['teacher_name'] ?? '—') ?></td><td><?= (int)$c['n'] ?></td><td><span class="badge b-green b-dot">Đang học</span></td></tr>
              <?php endforeach; ?>
              <?php if (!$topClasses): ?><tr><td colspan="5" class="muted">Chưa có lớp nào.</td></tr><?php endif; ?>
            </tbody>
          </table></div>
        </section>
      </div>
      <aside class="stack">
        <?= care_dashboard_card($u) ?>
        <div class="card" data-anim>
          <div class="card-head"><h2>Người dùng mới</h2><a class="small" href="<?= e(url('a_users')) ?>"><b>Quản lý</b></a></div>
          <div class="list">
            <?php foreach ($newUsers as $nu): ?>
              <div class="list-item"><?= avatar($nu, 'sm') ?><span class="meta"><b class="ellipsis"><?= e($nu['name']) ?></b><small class="ellipsis"><?= e($nu['email']) ?></small></span><span class="badge <?= ['admin' => 'b-red', 'teacher' => 'b-blue', 'parent' => 'b-amber'][$nu['role']] ?? '' ?>"><?= e(role_label($nu['role'])) ?></span></div>
            <?php endforeach; ?>
          </div>
        </div>
        <div class="card card-pad" data-anim>
          <h2 class="card-title">Lối tắt</h2>
          <div class="stack mt-2" style="gap:10px">
            <a class="btn btn-outline btn-block" href="<?= e(url('a_catalog')) ?>"><?= icon('layers') ?>Khối & môn học</a>
            <a class="btn btn-outline btn-block" href="<?= e(url('a_settings')) ?>"><?= icon('settings') ?>Cài đặt hệ thống</a>
          </div>
        </div>
      </aside>
    </div>
<?php
endif;
app_end();
