<?php
/** Giáo viên: chi tiết lớp — học sinh, tiến độ, khóa học được giao, cài đặt */
$u = require_role('teacher', 'admin');
$isAdmin = $u['role'] === 'admin';
$id = input_int('id');
$c = row("SELECT cl.*, s.name subject_name, s.color subject_color, s.icon subject_icon, g.name grade_name, t.name teacher_name
            FROM classes cl LEFT JOIN subjects s ON s.id = cl.subject_id LEFT JOIN grades g ON g.id = cl.grade_id LEFT JOIN users t ON t.id = cl.teacher_id
           WHERE cl.id = ?", [$id]);
if (!$c || !can_manage_class($u, $c)) { http_response_code(404); render_error(404, 'Lớp không tồn tại hoặc bạn không phụ trách lớp này.'); return; }
$self = url('t_class', ['id' => $id]);

if (is_post()) {
    verify_csrf();
    $action = input('action');
    switch ($action) {
        case 'add_student':
            $emails = preg_split('/[\s,;]+/', mb_strtolower(input('emails')), -1, PREG_SPLIT_NO_EMPTY);
            $added = 0; $missing = [];
            foreach ($emails as $em) {
                $st = row("SELECT id FROM users WHERE email = ? AND role = 'student'", [$em]);
                if (!$st) { $missing[] = $em; continue; }
                $added += q('INSERT IGNORE INTO class_students (class_id, student_id) VALUES (?, ?)', [$id, $st['id']])->rowCount();
                notify([$st['id']], 'Bạn đã được thêm vào lớp ' . $c['name'], 'Giáo viên vừa thêm bạn vào lớp.', url('class', ['id' => $id]), 'class');
            }
            if ($added) flash('success', "Đã thêm $added học sinh vào lớp.");
            if ($missing) flash('error', 'Không tìm thấy tài khoản học sinh: ' . implode(', ', array_slice($missing, 0, 5)) . (count($missing) > 5 ? '…' : ''));
            if (!$added && !$missing) flash('info', 'Các học sinh này đã ở trong lớp.');
            break;
        case 'move_student':
            $to = $c['level_tag'] && $c['subject_id'] ? row("SELECT * FROM classes WHERE id = ? AND status = 'active' AND subject_id = ? AND level_tag IS NOT NULL", [input_int('to_class'), $c['subject_id']]) : null;
            $sid = input_int('student_id');
            if ($to && val('SELECT 1 FROM class_students WHERE class_id = ? AND student_id = ?', [$id, $sid])) {
                class_move($sid, $to, (int)$u['id'], 'Thầy cô chuyển em từ lớp ' . $c['name'] . ' sang lớp ' . $to['name'] . '.');
                flash('success', 'Đã chuyển sang lớp ' . $to['name'] . '.');
            } else flash('error', 'Không chuyển được.');
            break;
        case 'remove_student':
            q('DELETE FROM class_students WHERE class_id = ? AND student_id = ?', [$id, input_int('student_id')]);
            flash('success', 'Đã xóa học sinh khỏi lớp.');
            break;
        case 'assign':
            $courseId = input_int('course_id');
            $co = row('SELECT * FROM courses WHERE id = ?', [$courseId]);
            if ($co && can_manage_course($u, $co)) {
                if (q('INSERT IGNORE INTO class_courses (class_id, course_id) VALUES (?, ?)', [$id, $courseId])->rowCount() && $co['status'] === 'published') {
                    $sids = array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$id]), 'student_id');
                    notify($sids, 'Khóa học mới: ' . $co['title'], 'Đã được giao cho lớp ' . $c['name'] . '.', url('course', ['id' => $courseId]), 'lesson');
                }
                flash('success', 'Đã giao khóa học "' . $co['title'] . '" cho lớp.');
            }
            break;
        case 'unassign':
            q('DELETE FROM class_courses WHERE class_id = ? AND course_id = ?', [$id, input_int('course_id')]);
            flash('success', 'Đã bỏ khóa học khỏi lớp. Tiến độ của học sinh vẫn được giữ.');
            break;
        case 'new_code':
            q('UPDATE classes SET join_code = ? WHERE id = ?', [unique_code('classes', 'join_code', 6), $id]);
            flash('success', 'Đã tạo mã lớp mới. Mã cũ không dùng được nữa.');
            break;
        case 'update':
            $name = input('name');
            if (mb_strlen($name) < 2) { flash('error', 'Tên lớp quá ngắn.'); break; }
            $data = ['name' => $name, 'subject_id' => input_int('subject_id') ?: null, 'grade_id' => input_int('grade_id') ?: null,
                     'description' => mb_substr(input('description'), 0, 500) ?: null, 'is_hsg' => isset($_POST['is_hsg']) ? 1 : 0,
                     'level_tag' => in_array(input('level_tag'), ['gioi', 'kha', 'tb', 'yeu'], true) ? input('level_tag') : null];
            if ($isAdmin) $data['teacher_id'] = input_int('teacher_id') ?: null;
            update('classes', $data, 'id = ?', [$id]);
            flash('success', 'Đã lưu thông tin lớp.');
            break;
        case 'archive':
            q("UPDATE classes SET status = IF(status = 'active', 'archived', 'active') WHERE id = ?", [$id]);
            flash('success', $c['status'] === 'active' ? 'Đã lưu trữ lớp. Học sinh sẽ không thấy lớp này nữa.' : 'Đã mở lại lớp.');
            break;
        case 'delete':
            q('DELETE FROM classes WHERE id = ?', [$id]);
            flash('success', 'Đã xóa lớp ' . $c['name'] . '.');
            redirect(url($isAdmin ? 'a_classes' : 't_classes'));
    }
    redirect($self . '#' . (in_array($action, ['assign', 'unassign'], true) ? 'courses' : ($action === 'update' ? 'settings' : 'students')));
}

/* Xuất Excel đánh giá từng học viên */
if (input('export') === 'xlsx') {
    try { class_report_download($c, (string)($c['teacher_name'] ?? '')); }
    catch (Throwable $ex) { log_error($ex); flash('error', 'Chưa xuất được tệp Excel: ' . $ex->getMessage()); redirect($self); }
}

$students = rows("SELECT us.*, cs.joined_at, (SELECT MAX(day) FROM study_days sd WHERE sd.user_id = us.id) last_day
                    FROM class_students cs JOIN users us ON us.id = cs.student_id WHERE cs.class_id = ? ORDER BY us.name", [$id]);
$siblings = $c['level_tag'] && $c['subject_id'] ? rows("SELECT id, name, level_tag FROM classes WHERE status = 'active' AND subject_id = ? AND level_tag IS NOT NULL AND id <> ? AND (grade_id <=> ? OR grade_id IS NULL OR ? IS NULL) ORDER BY FIELD(level_tag,'gioi','kha','tb','yeu')", [$c['subject_id'], $id, $c['grade_id'], $c['grade_id']]) : [];
$moves = $c['level_tag'] ? rows("SELECT m.*, us.name student_name, f.name from_name, t.name to_name, b.name by_name FROM class_moves m JOIN users us ON us.id = m.user_id
                                  LEFT JOIN classes f ON f.id = m.from_class_id LEFT JOIN classes t ON t.id = m.to_class_id LEFT JOIN users b ON b.id = m.by_user_id
                                 WHERE m.to_class_id = ? OR m.from_class_id = ? ORDER BY m.id DESC LIMIT 30", [$id, $id]) : [];
$lvMap = [];
if ($c['subject_id']) foreach (rows('SELECT user_id, level, percent FROM student_levels WHERE subject_id = ?', [$c['subject_id']]) as $r) $lvMap[(int)$r['user_id']] = $r;
foreach ($students as &$s) { $s['prog'] = class_progress($id, (int)$s['id']); $s['lv'] = $lvMap[(int)$s['id']] ?? null; }
unset($s);
$courses = rows("SELECT co.*, (SELECT COUNT(*) FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = co.id AND l.status = 'published') n
                   FROM class_courses cc JOIN courses co ON co.id = cc.course_id WHERE cc.class_id = ? ORDER BY co.title", [$id]);
$assignable = rows('SELECT * FROM courses WHERE ' . ($isAdmin ? '1=1' : 'teacher_id = ?') . ' AND id NOT IN (SELECT course_id FROM class_courses WHERE class_id = ?) ORDER BY title',
    $isAdmin ? [$id] : [$u['id'], $id]);
$st = class_stats($id);
/* Sổ điểm: điểm cao nhất của từng học sinh ở mỗi bài kiểm tra */
$quizzes = rows("SELECT l.id, l.title, co.title course_title, lq.pass_percent FROM class_courses cc JOIN courses co ON co.id = cc.course_id
                   JOIN chapters ch ON ch.course_id = co.id JOIN lessons l ON l.chapter_id = ch.id AND l.type = 'quiz' AND l.status = 'published'
              LEFT JOIN lesson_quiz lq ON lq.lesson_id = l.id
                  WHERE cc.class_id = ? ORDER BY co.title, ch.sort_order, l.sort_order", [$id]);
$grade = [];
if ($quizzes && $students) {
    $qidList = array_map('intval', array_column($quizzes, 'id'));
    $sidList = array_map('intval', array_column($students, 'id'));
    foreach (rows('SELECT user_id, lesson_id, MAX(percent) best, MAX(passed) passed, COUNT(*) n FROM quiz_attempts WHERE submitted_at IS NOT NULL AND lesson_id IN (' . in_list($qidList) . ') AND user_id IN (' . in_list($sidList) . ') GROUP BY user_id, lesson_id', array_merge($qidList, $sidList)) as $r) {
        $grade[(int)$r['user_id']][(int)$r['lesson_id']] = $r;
    }
}
$subjects = rows('SELECT * FROM subjects ORDER BY sort_order, name');
$grades = rows('SELECT * FROM grades ORDER BY sort_order');
$teachers = $isAdmin ? rows("SELECT id, name FROM users WHERE role = 'teacher' ORDER BY name") : [];

app_start($c['name'], $isAdmin ? 'a_classes' : 't_classes');
page_head($c['name'], e(($c['subject_name'] ?? 'Chưa chọn môn') . ($c['grade_name'] ? ' · ' . $c['grade_name'] : '') . ($isAdmin ? ' · ' . ($c['teacher_name'] ?? 'Chưa phân công') : '')),
    '<a class="btn btn-outline" href="' . e(url('report', ['class' => $id, 'all' => 1])) . '" target="_blank" rel="noopener" title="Mỗi học sinh một báo cáo: tiến độ từng bài, điểm, mô hình người học 6 chiều, cảm xúc, phương án thích ứng, nhận xét · in hoặc lưu PDF">' . icon('file') . 'Báo cáo từng học sinh</a>'
    . '<a class="btn btn-outline" href="' . e(url('t_class', ['id' => $id, 'export' => 'xlsx'])) . '" title="Tải tệp Excel: điểm, tiến độ, chuyên cần, chủ điểm vững – cần ôn, xếp loại và nhận xét từng em">' . icon('download') . 'Xuất Excel đánh giá</a>'
    . '<div class="code-box"><span class="small muted">Mã lớp</span><code>' . e($c['join_code']) . '</code><button type="button" class="btn btn-sm btn-icon btn-ghost" data-copy="' . e($c['join_code']) . '" aria-label="Sao chép mã lớp">' . icon('copy') . '</button></div>',
    crumbs($c['level_tag'] && $c['subject_id']
        ? ['Lớp học' => url($isAdmin ? 'a_classes' : 't_classes'), trim(preg_split('/\s+[–-]\s+/u', $c['name'])[0]) => url('t_levels', ['subject' => $c['subject_id']]), 'Lớp ' . lv_label($c['level_tag']) => null]
        : ['Lớp học' => url($isAdmin ? 'a_classes' : 't_classes'), $c['name'] => null]));
?>
<?php if ($c['level_tag'] && $siblings): $all = $siblings; $all[] = ['id' => $id, 'name' => $c['name'], 'level_tag' => $c['level_tag']]; usort($all, fn($a, $b) => array_search($a['level_tag'], ['gioi', 'kha', 'tb', 'yeu']) <=> array_search($b['level_tag'], ['gioi', 'kha', 'tb', 'yeu'])); ?>
  <nav class="lv-switch mb-3" aria-label="Các lớp cấp độ cùng môn" data-anim>
    <a class="btn btn-sm btn-ghost" href="<?= e(url('t_levels', ['subject' => $c['subject_id']])) ?>" title="Xem cả 4 lớp cấp độ"><?= icon('layers') ?>Cả học phần</a>
    <?php foreach ($all as $x): $n = (int)val('SELECT COUNT(*) FROM class_students WHERE class_id = ?', [$x['id']]); ?>
      <a class="lv-sw lvb-<?= e($x['level_tag']) ?><?= (int)$x['id'] === $id ? ' on' : '' ?>" href="<?= e(url('t_class', ['id' => $x['id']])) ?>"<?= (int)$x['id'] === $id ? ' aria-current="page"' : '' ?>><b>Lớp <?= e(lv_label($x['level_tag'])) ?></b><small><?= $n ?> SV</small></a>
    <?php endforeach; ?>
    <a class="btn btn-sm btn-outline" href="<?= e(url('t_assignments', ['class' => $id, 'new' => 1])) ?>"><?= icon('pen') ?>Giao bài cho lớp này</a>
    <a class="btn btn-sm btn-outline" href="<?= e(url('board', ['class' => $id])) ?>"><?= icon('message') ?>Đăng bài lên bảng tin lớp</a>
  </nav>
<?php endif; ?>
<?php if ($c['status'] === 'archived'): ?><div class="alert alert-info" data-anim><?= icon('info') ?><span>Lớp đang được lưu trữ. Học sinh không thấy lớp này. Mở lại trong tab Cài đặt.</span></div><div class="mt-2"></div><?php endif; ?>
<div class="grid g-4">
  <div class="card stat" data-anim><span class="stat-ic"><?= icon('users') ?></span><div><div class="stat-label">Sĩ số</div><div class="stat-value" data-count="<?= $st['students'] ?>">0</div></div></div>
  <div class="card stat" data-anim><span class="stat-ic red"><?= icon('book-open') ?></span><div><div class="stat-label">Khóa học</div><div class="stat-value" data-count="<?= count($courses) ?>">0</div></div></div>
  <div class="card stat" data-anim><span class="stat-ic amber"><?= icon('play') ?></span><div><div class="stat-label">Bài giảng</div><div class="stat-value" data-count="<?= $st['lessons'] ?>">0</div></div></div>
  <div class="card stat" data-anim><span class="stat-ic green"><?= icon('target') ?></span><div><div class="stat-label">Tiến độ TB</div><div class="stat-value"><span data-count="<?= $st['avg'] ?>" data-suffix="%">0</span></div></div></div>
</div>

<div class="mt-3" data-tabs="remember">
  <div class="tabs" role="tablist">
    <button class="tab active" type="button" role="tab" data-tab="students"><?= icon('users') ?>Học sinh <span class="badge"><?= count($students) ?></span></button>
    <button class="tab" type="button" role="tab" data-tab="gradebook"><?= icon('quiz') ?>Sổ điểm <span class="badge"><?= count($quizzes) ?></span></button>
    <?php $mx = class_skill_matrix($id); $warns = class_warnings($id, $mx); ?>
    <button class="tab" type="button" role="tab" data-tab="mastery"><?= icon('activity') ?>Năng lực<?= $warns ? ' <span class="badge b-red">' . count($warns) . '</span>' : '' ?></button>
    <button class="tab" type="button" role="tab" data-tab="courses"><?= icon('book-open') ?>Khóa học <span class="badge"><?= count($courses) ?></span></button>
    <button class="tab" type="button" role="tab" data-tab="settings"><?= icon('settings') ?>Cài đặt</button>
    <a class="tab" href="<?= e(url('board', ['class' => $c['id']])) ?>"><?= icon('message') ?>Bảng tin</a>
    <a class="tab" href="<?= e(url('t_assignments', ['class' => $c['id']])) ?>"><?= icon('pen') ?>Bài tập</a>
    <a class="tab" href="<?= e(url('schedule', ['class' => $c['id']])) ?>#plan"><?= icon('monitor') ?>Lịch học trực tuyến</a>
  </div>

  <section id="students" class="tab-panel">
    <div class="row-between" style="margin-bottom:14px">
      <div class="search-box"><?= icon('search') ?><input type="search" placeholder="Tìm học sinh…" data-filter="st-table" aria-label="Tìm học sinh"></div>
      <button class="btn btn-primary" type="button" data-modal-open="add-st"><?= icon('user-plus') ?>Thêm học sinh</button>
    </div>
    <div class="card">
      <?php if (!$students): ?>
        <?= empty_state('users', 'Lớp chưa có học sinh', 'Gửi mã lớp ' . $c['join_code'] . ' cho học sinh, hoặc thêm bằng email.') ?>
      <?php else: ?>
        <div class="table-wrap"><table class="table" id="st-table">
          <thead><tr><th>Học sinh</th><th style="width:32%">Tiến độ</th><th>Học gần nhất</th><th>Vào lớp</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($students as $s): ?>
            <tr data-search="<?= e($s['name'] . ' ' . $s['email']) ?>">
              <td><span class="person"><?= avatar($s) ?><span><b><a href="<?= e(url('learner', ['id' => $s['id']])) ?>" title="Xem hồ sơ người học"><?= e($s['name']) ?></a> <?= $s['lv'] ? level_badge($s['lv']['level']) : '' ?></b><small><?= e($s['email']) ?></small></span></span></td>
              <td><div class="row" style="flex-wrap:nowrap"><div class="grow"><?= progress_bar($s['prog']['pct'], $s['prog']['pct'] >= 100 ? 'done' : '') ?></div><b class="small nowrap"><?= $s['prog']['done'] ?>/<?= $s['prog']['total'] ?></b></div></td>
              <td><?php if ($s['last_day']): $days = (int)((strtotime('today') - strtotime($s['last_day'])) / 86400); ?>
                <span class="badge <?= $days <= 1 ? 'b-green' : ($days <= 3 ? 'b-amber' : 'b-red') ?>"><?= $days === 0 ? 'Hôm nay' : ($days === 1 ? 'Hôm qua' : $days . ' ngày trước') ?></span>
              <?php else: ?><span class="badge">Chưa học</span><?php endif; ?></td>
              <td class="small muted"><?= e(vn_date($s['joined_at'])) ?></td>
              <td class="text-right nowrap"><a class="btn btn-sm btn-icon btn-ghost" href="<?= e(url('learner', ['id' => $s['id']])) ?>" title="Hồ sơ người học" aria-label="Hồ sơ người học của <?= e($s['name']) ?>"><?= icon('layers') ?></a><?php if ($siblings): ?><form method="post" class="move-form" style="display:inline-flex;gap:4px;vertical-align:middle"><?= csrf_field() ?><input type="hidden" name="action" value="move_student"><input type="hidden" name="student_id" value="<?= (int)$s['id'] ?>"><select name="to_class" class="select-sm" aria-label="Chuyển <?= e($s['name']) ?> sang lớp" onchange="this.form.requestSubmit()"><option value="">Chuyển lớp…</option><?php foreach ($siblings as $sb): ?><option value="<?= (int)$sb['id'] ?>">→ Lớp <?= e(lv_label($sb['level_tag'])) ?></option><?php endforeach; ?></select></form><?php endif; ?><form method="post" style="display:inline" data-confirm="Xóa <?= e($s['name']) ?> khỏi lớp?" data-danger><?= csrf_field() ?><input type="hidden" name="action" value="remove_student"><input type="hidden" name="student_id" value="<?= (int)$s['id'] ?>"><button class="btn btn-sm btn-icon btn-ghost" aria-label="Xóa khỏi lớp"><?= icon('x') ?></button></form></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php endif; ?>
    </div>
    <?php if ($c['level_tag']): ?>
      <div class="card mt-3">
        <div class="card-head"><div><h2 class="card-title" style="margin:0">Lịch sử chuyển lớp cấp độ</h2><small class="muted">Hệ thống tự xếp theo bài test đầu vào và điều chỉnh hằng tuần theo điểm kiểm tra; thầy cô có thể chuyển tay ở cột bên phải bảng trên.</small></div></div>
        <?php if (!$moves): ?><div class="card-body small muted">Chưa có lượt chuyển nào.</div><?php else: ?>
        <div class="table-wrap"><table class="table">
          <thead><tr><th>Thời gian</th><th>Sinh viên</th><th>Chuyển</th><th>Lý do</th><th>Người chuyển</th></tr></thead><tbody>
          <?php foreach ($moves as $m): ?>
            <tr><td class="small nowrap"><?= e(vn_date($m['created_at'], true)) ?></td><td><b><?= e($m['student_name']) ?></b></td>
              <td class="nowrap"><?= $m['from_level'] ? level_badge($m['from_level']) . ' → ' : '' ?><?= level_badge($m['to_level']) ?></td>
              <td class="small"><?= e($m['reason']) ?></td><td class="small"><?= $m['by_name'] ? e($m['by_name']) : '<span class="badge b-blue">Hệ thống</span>' ?></td></tr>
          <?php endforeach; ?></tbody></table></div><?php endif; ?>
      </div>
    <?php endif; ?>
  </section>

  <section id="gradebook" class="tab-panel" hidden>
    <div class="card">
      <?php if (!$quizzes): ?>
        <?= empty_state('quiz', 'Chưa có bài kiểm tra', 'Thêm bài kiểm tra vào các chương của khóa học để có điểm tự động.') ?>
      <?php elseif (!$students): ?>
        <?= empty_state('users', 'Lớp chưa có học sinh') ?>
      <?php else: ?>
        <div class="table-wrap"><table class="table gradebook">
          <thead><tr><th>Học sinh</th>
            <?php foreach ($quizzes as $qz): ?><th class="text-center"><a href="<?= e(url('t_results', ['lesson' => $qz['id'], 'class' => $id])) ?>" title="<?= e($qz['course_title'] . ' · ' . $qz['title']) ?>"><?= e(mb_strimwidth($qz['title'], 0, 26, '…')) ?></a></th><?php endforeach; ?>
            <th class="text-center">Trung bình</th></tr></thead>
          <tbody>
          <?php foreach ($students as $s): $vals = []; ?>
            <tr>
              <td><span class="person"><?= avatar($s, 'sm') ?><b><?= e($s['name']) ?></b></span></td>
              <?php foreach ($quizzes as $qz): $g = $grade[(int)$s['id']][(int)$qz['id']] ?? null; if ($g) $vals[] = (int)$g['best']; ?>
                <td class="text-center"><?php if ($g): ?><span class="score-chip <?= $g['passed'] ? 'ok' : 'bad' ?>" title="<?= (int)$g['n'] ?> lượt làm"><?= (int)$g['best'] ?>%</span><?php else: ?><span class="muted">—</span><?php endif; ?></td>
              <?php endforeach; ?>
              <td class="text-center"><b><?= $vals ? round(array_sum($vals) / count($vals)) . '%' : '—' ?></b></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
        <div class="card-body small muted" style="border-top:1px solid var(--line-2)">Điểm cao nhất trong các lượt làm. <span class="score-chip ok">xanh</span> đạt yêu cầu, <span class="score-chip bad">đỏ</span> chưa đạt. Bấm tên bài để xem chi tiết.</div>
      <?php endif; ?>
    </div>
  </section>

  <section id="mastery" class="tab-panel" hidden>
    <?php $reteach = array_values(array_filter($mx['skills'], fn($k) => $k['n_weak'] > 0 && $k['n_weak'] * 10 >= $k['n_data'] * 3)); usort($reteach, fn($a, $b) => $b['n_weak'] <=> $a['n_weak']); ?>
    <div class="grid g-2">
      <div class="card">
        <div class="card-head"><h2 style="margin:0"><?= icon('alert') ?> Cần chú ý</h2><span class="small muted">Cảnh báo sớm</span></div>
        <?php if (!$warns): ?><p class="card-body muted small">Chưa có em nào cần chú ý. Hệ thống theo dõi: nghỉ học từ 5 ngày, nhiều kỹ năng chưa vững, điểm kiểm tra gần đây dưới 50%.</p>
        <?php else: ?><div class="list"><?php foreach (array_slice($warns, 0, 8) as $w): ?>
          <a class="list-item" href="<?= e(url('learner', ['id' => $w['student']['id']])) ?>#needs" title="Xem hồ sơ & chọn phương án thích ứng"><?= avatar($w['student'], 'sm') ?><span class="meta grow"><b class="ellipsis"><?= e($w['student']['name']) ?></b><small class="warn-tags"><?php foreach ($w['why'] as [$ic, $t]): ?><span><?= icon($ic) ?><?= e($t) ?></span><?php endforeach; ?></small></span><span class="lm-link"><?= icon('sliders') ?>Phương án</span></a>
        <?php endforeach; ?></div><?php endif; ?>
      </div>
      <div class="card">
        <div class="card-head"><h2 style="margin:0"><?= icon('target') ?> Nên giảng lại</h2><span class="small muted">Kỹ năng nhiều em chưa vững</span></div>
        <?php if (!$reteach): ?><p class="card-body muted small">Chưa có kỹ năng nào nhiều em yếu<?= !$mx['cells'] ? ' (học sinh chưa làm bài kiểm tra nào)' : '' ?>.</p>
        <?php else: ?><div class="list"><?php foreach (array_slice($reteach, 0, 8) as $k): ?>
          <div class="list-item"><span class="meta"><b class="ellipsis"><?= e($k['name']) ?></b><small><?= $k['n_weak'] ?>/<?= $k['n_data'] ?> em dưới 50% · TB lớp <?= (int)round(($k['avg'] ?? 0) * 100) ?>%</small></span><?= mastery_chip($k['avg']) ?></div>
        <?php endforeach; ?></div><?php endif; ?>
      </div>
    </div>
    <?php $fb = class_feedback($id); ?>
    <div class="grid g-2 mt-3">
      <div class="card">
        <div class="card-head"><div><h2 style="margin:0"><?= icon('sliders') ?> Phương án thích ứng đã giao</h2><small class="muted">Theo dõi và đánh giá trước – sau (vòng phản hồi sư phạm)</small></div>
          <span class="small muted nowrap"><?= $fb['open'] ?> đang làm · <?= $fb['done'] ?> xong</span></div>
        <?php if (!$fb['actions']): ?><p class="card-body muted small">Chưa giao phương án nào. Bấm tên một em (hoặc mục “Cần chú ý”) để xem hồ sơ người học 6 chiều và chọn phương án.</p>
        <?php else: ?><div class="list adapt-list"><?php foreach ($fb['actions'] as $a): ?>
          <a class="list-item" href="<?= e(url('learner', ['id' => $a['student_id']])) ?>#adapt"><span class="br br-<?= e($a['branch']) ?> ic-only"><?= icon(ADAPT_BRANCHES[$a['branch']][1]) ?></span>
            <span class="meta grow"><b class="ellipsis"><?= e($a['student_name']) ?> · <?= e($a['title']) ?></b><span class="adapt-stat"><?= $a['status'] === 'open' ? '<span class="badge b-blue">Đang làm</span>' : ($a['status'] === 'done' ? '<span class="badge b-green">Xong</span>' : '<span class="badge b-ghost">Kết thúc</span>') ?><?= adapt_effect_html($a['effect']) ?></span></span></a>
        <?php endforeach; ?></div><?php endif; ?>
      </div>
      <div class="card">
        <div class="card-head"><div><h2 style="margin:0"><?= icon('heart') ?> Cảm xúc học tập của lớp</h2><small class="muted">Hệ thống tự nhận biết từ cách làm bài · 14 ngày</small></div></div>
        <div class="card-body">
          <div class="lm-moods af-moods"><?php foreach (AFFECT_STATES as $sk => [$emo, $lbl]): ?><span><i><?= $emo ?></i><b><?= (int)$fb['states'][$sk] ?></b><small><?= e($lbl) ?></small></span><?php endforeach; ?></div>
          <?php if ($fb['worried']): ?><p class="small mt-2" style="margin-bottom:6px"><b>Cần quan tâm:</b></p>
            <div class="chips-wrap"><?php foreach ($fb['worried'] as $w): ?><a class="badge b-amber" href="<?= e(url('learner', ['id' => $w['id']])) ?>#dim-emotion"><?= e($w['name']) ?> · <?= e(affect_label($w['state'])) ?></a><?php endforeach; ?></div>
          <?php elseif (!array_sum($fb['states'])): ?><p class="small muted mt-2" style="margin:10px 0 0">Chưa có bài làm để nhận biết. Hệ thống tự nhận biết cảm xúc từ cách các em làm bài (sai liên tiếp, làm quá nhanh, bỏ dở, nghỉ lâu…).</p><?php endif; ?>
        </div>
      </div>
    </div>
    <div class="card mt-3">
      <div class="card-head"><div><h2 style="margin:0">Bản đồ nhiệt năng lực</h2><small class="muted">Mỗi ô là mức thành thạo (%) của một em ở một kỹ năng · rê chuột để xem chi tiết</small></div>
        <div class="skm-legend small"><span class="skm-cell m1">&lt;40</span><span class="skm-cell m2">40–69</span><span class="skm-cell m3">70–89</span><span class="skm-cell m4">90+</span><span class="skm-cell m0">·</span> chưa làm</div></div>
      <?php if (!$mx['students'] || !$mx['skills']): ?>
        <?= empty_state('activity', 'Chưa đủ dữ liệu', !$mx['skills'] ? 'Giao cho lớp một khóa học có bài kiểm tra để theo dõi năng lực theo kỹ năng.' : 'Lớp chưa có học sinh.') ?>
      <?php else: ?>
        <div class="table-wrap skm-wrap"><table class="table skillmap">
          <thead><tr><th class="skm-name">Học sinh</th><?php foreach ($mx['skills'] as $k): ?><th class="skm-skill" title="<?= e($k['name']) ?>"><span><?= e(mb_strimwidth($k['name'], 0, 26, '…')) ?></span></th><?php endforeach; ?></tr></thead>
          <tbody>
            <?php foreach ($mx['students'] as $st): ?><tr><td class="skm-name"><a class="person" href="<?= e(url('learner', ['id' => $st['id']])) ?>" title="Hồ sơ người học"><?= avatar($st, 'sm') ?><b class="ellipsis"><?= e($st['name']) ?></b></a></td><?php foreach ($mx['skills'] as $sid => $k) echo heat_cell($mx['cells'][(int)$st['id']][$sid] ?? null); ?></tr><?php endforeach; ?>
            <tr class="skm-avg"><td class="skm-name"><b>Trung bình lớp</b></td><?php foreach ($mx['skills'] as $k) echo heat_cell($k['avg'] === null ? null : ['m' => $k['avg'], 'n' => $k['n_data']]); ?></tr>
          </tbody>
        </table></div>
      <?php endif; ?>
    </div>
  </section>

  <section id="courses" class="tab-panel" hidden>
    <div class="grid g-main">
      <div class="card">
        <div class="card-head"><h2>Khóa học được giao</h2></div>
        <?php if (!$courses): ?><?= empty_state('book-open', 'Chưa giao khóa học nào', 'Chọn khóa học bên phải để giao cho lớp.') ?><?php endif; ?>
        <div class="list">
          <?php foreach ($courses as $co): ?>
            <div class="list-item">
              <span class="subject-tile sm" style="--c:#1D3B9A"><?= icon('book-open') ?></span>
              <span class="meta"><b><?= e($co['title']) ?></b><small><?= (int)$co['n'] ?> bài đã đăng · <?= $co['status'] === 'published' ? 'Đã xuất bản' : 'Bản nháp (học sinh chưa thấy)' ?></small></span>
              <?php if (can_manage_course($u, $co)): ?><a class="btn btn-sm btn-ghost" href="<?= e(url('t_course', ['id' => $co['id']])) ?>"><?= icon('edit') ?>Soạn</a><?php else: ?><a class="btn btn-sm btn-ghost" href="<?= e(url('c', ['id' => $co['id']])) ?>"><?= icon('eye') ?>Xem</a><?php endif; ?>
              <form method="post" data-confirm="Bỏ khóa học này khỏi lớp?" data-danger><?= csrf_field() ?><input type="hidden" name="action" value="unassign"><input type="hidden" name="course_id" value="<?= (int)$co['id'] ?>"><button class="btn btn-sm btn-icon btn-ghost" aria-label="Bỏ khỏi lớp"><?= icon('x') ?></button></form>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
      <form method="post" class="card card-pad form">
        <?= csrf_field() ?><input type="hidden" name="action" value="assign">
        <h2 class="card-title">Giao thêm khóa học</h2>
        <?php if ($assignable): ?>
          <div class="field"><label for="course_id">Chọn khóa học</label><select id="course_id" name="course_id" required><?php foreach ($assignable as $a): ?><option value="<?= (int)$a['id'] ?>"><?= e($a['title']) ?><?= $a['status'] === 'draft' ? ' (nháp)' : '' ?></option><?php endforeach; ?></select></div>
          <button class="btn btn-primary btn-block" type="submit"><?= icon('plus') ?>Giao cho lớp</button>
        <?php else: ?>
          <p class="muted small">Không còn khóa học nào để giao.</p>
        <?php endif; ?>
        <a class="btn btn-outline btn-block" href="<?= e(url('t_courses')) ?>#new"><?= icon('book-open') ?>Tạo khóa học mới</a>
      </form>
    </div>
  </section>

  <section id="settings" class="tab-panel" hidden>
    <div class="grid g-main">
      <form method="post" class="card card-pad form">
        <?= csrf_field() ?><input type="hidden" name="action" value="update">
        <h2 class="card-title">Thông tin lớp</h2>
        <div class="field"><label for="s-name">Tên lớp</label><input id="s-name" type="text" name="name" value="<?= e($c['name']) ?>" required maxlength="120"></div>
        <div class="form-row">
          <div class="field"><label for="s-subject">Môn học</label><select id="s-subject" name="subject_id"><option value="">Chọn môn</option><?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"<?= $c['subject_id'] == $s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="s-grade">Khối</label><select id="s-grade" name="grade_id"><option value="">Chọn khối</option><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"<?= $c['grade_id'] == $g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?></option><?php endforeach; ?></select></div>
        </div>
        <?php if ($isAdmin): ?><div class="field"><label for="s-teacher">Giáo viên phụ trách</label><select id="s-teacher" name="teacher_id"><option value="">Chưa phân công</option><?php foreach ($teachers as $t): ?><option value="<?= (int)$t['id'] ?>"<?= $c['teacher_id'] == $t['id'] ? ' selected' : '' ?>><?= e($t['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <div class="field"><label for="s-desc">Mô tả</label><textarea id="s-desc" name="description" maxlength="500" style="min-height:90px"><?= e($c['description']) ?></textarea></div>
        <div class="field"><label for="s-level">Mức lớp (dùng để gợi ý lớp sau bài test đầu vào)</label><select id="s-level" name="level_tag"><option value="">Không phân mức</option><?php foreach (['gioi', 'kha', 'tb', 'yeu'] as $lv): ?><option value="<?= $lv ?>"<?= ($c['level_tag'] ?? '') === $lv ? ' selected' : '' ?>>Lớp <?= e(lv_label($lv)) ?></option><?php endforeach; ?></select></div>
        <label class="switch"><input type="checkbox" name="is_hsg" value="1"<?= $c['is_hsg'] ? ' checked' : '' ?>><span class="track"></span><span>Lớp bồi dưỡng học sinh giỏi</span></label>
        <div><button class="btn btn-primary" type="submit"><?= icon('check') ?>Lưu thay đổi</button></div>
      </form>
      <div class="stack">
        <div class="card card-pad">
          <h2 class="card-title">Mã tham gia</h2>
          <p class="muted small mt-1">Tạo mã mới nếu mã cũ bị lộ ra ngoài.</p>
          <form method="post" class="mt-2" data-confirm="Tạo mã lớp mới? Học sinh chưa vào lớp sẽ phải dùng mã mới."><?= csrf_field() ?><input type="hidden" name="action" value="new_code"><button class="btn btn-outline btn-block"><?= icon('refresh') ?>Tạo mã mới</button></form>
        </div>
        <div class="card card-pad">
          <h2 class="card-title">Vùng nguy hiểm</h2>
          <form method="post" class="mt-2"><?= csrf_field() ?><input type="hidden" name="action" value="archive"><button class="btn btn-outline btn-block"><?= icon($c['status'] === 'active' ? 'lock' : 'unlock') ?><?= $c['status'] === 'active' ? 'Lưu trữ lớp' : 'Mở lại lớp' ?></button></form>
          <form method="post" class="mt-1" data-confirm="Xóa vĩnh viễn lớp <?= e($c['name']) ?>? Danh sách học sinh của lớp sẽ bị xóa (tài khoản và tiến độ học vẫn giữ)." data-danger><?= csrf_field() ?><input type="hidden" name="action" value="delete"><button class="btn btn-danger btn-block"><?= icon('trash') ?>Xóa lớp</button></form>
        </div>
      </div>
    </div>
  </section>
</div>

<dialog class="modal" id="add-st" aria-labelledby="add-st-title">
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="add_student">
    <div class="modal-head"><h2 id="add-st-title">Thêm học sinh</h2><button type="button" class="btn btn-ghost btn-icon btn-sm" data-modal-close aria-label="Đóng"><?= icon('x') ?></button></div>
    <div class="modal-body form">
      <div class="alert alert-info"><?= icon('info') ?><span>Cách nhanh nhất: gửi mã <b><?= e($c['join_code']) ?></b> cho học sinh tự vào lớp. Hoặc nhập email các học sinh đã có tài khoản.</span></div>
      <div class="field"><label for="emails">Email học sinh</label><textarea id="emails" name="emails" required placeholder="mỗi dòng một email, hoặc cách nhau bởi dấu phẩy"></textarea></div>
    </div>
    <div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close>Hủy</button><button class="btn btn-primary" type="submit"><?= icon('user-plus') ?>Thêm vào lớp</button></div>
  </form>
</dialog>
<script>document.addEventListener('DOMContentLoaded', () => { const t = location.hash.slice(1); const b = t && document.querySelector('[data-tab="' + t + '"]'); if (b) b.click(); });</script>
<?php app_end();
