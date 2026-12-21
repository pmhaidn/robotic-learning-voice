<?php
/** Quản trị: báo cáo học tập toàn trung tâm + chất lượng câu hỏi */
$u = require_role('admin');
$tot = row("SELECT
    (SELECT COUNT(DISTINCT user_id) FROM study_days WHERE day >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)) active7,
    (SELECT COUNT(*) FROM users WHERE role = 'student') students,
    (SELECT COUNT(*) FROM learn_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)) answers7,
    (SELECT AVG(score) FROM learn_events WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)) rate7,
    (SELECT AVG(mastery) FROM skill_mastery) avg_mastery,
    (SELECT COUNT(*) FROM skill_mastery WHERE due_at IS NOT NULL AND due_at <= NOW()) due");
$courses = rows("SELECT co.id, co.title, s.name subject_name, s.icon subject_icon, s.color subject_color, g.name grade_name,
        (SELECT COUNT(DISTINCT x.uid) FROM (SELECT en.user_id uid, en.course_id cid FROM enrollments en UNION SELECT cs.student_id, cc.course_id FROM class_courses cc JOIN class_students cs ON cs.class_id = cc.class_id) x WHERE x.cid = co.id) learners,
        (SELECT COUNT(DISTINCT le.user_id) FROM learn_events le JOIN lesson_questions lq ON lq.question_id = le.question_id JOIN lessons l ON l.id = lq.lesson_id JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = co.id AND le.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)) active7,
        (SELECT AVG(sm.mastery) FROM skill_mastery sm WHERE sm.skill_id IN (SELECT q.skill_id FROM lesson_questions lq JOIN questions q ON q.id = lq.question_id JOIN lessons l ON l.id = lq.lesson_id JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = co.id)) avg_m
     FROM courses co LEFT JOIN subjects s ON s.id = co.subject_id LEFT JOIN grades g ON g.id = co.grade_id
    WHERE co.status = 'published' ORDER BY learners DESC, active7 DESC, s.sort_order, g.sort_order LIMIT 300");
$active = array_values(array_filter($courses, fn($c) => (int)$c['learners'] > 0));
$weakSkills = rows("SELECT s.id, s.name, g.name grade_name, sj.name subject_name, COUNT(*) n, AVG(sm.mastery) avg_m, SUM(sm.mastery < 0.5) n_weak
                      FROM skill_mastery sm JOIN skills s ON s.id = sm.skill_id LEFT JOIN grades g ON g.id = s.grade_id LEFT JOIN subjects sj ON sj.id = s.subject_id
                     GROUP BY s.id HAVING n >= 3 ORDER BY avg_m ASC LIMIT 10");
$qq = question_quality();

app_start('Báo cáo học tập', 'a_learning');
page_head('Báo cáo học tập', 'Toàn trung tâm · số liệu tự cập nhật từ bài kiểm tra, đề thi, test đầu vào và ôn tập thông minh');
?>
<div class="grid g-4">
  <div class="card stat" data-anim><span class="stat-ic green"><?= icon('users') ?></span><div><div class="stat-label">Học sinh học trong 7 ngày</div><div class="stat-value"><span data-count="<?= (int)$tot['active7'] ?>">0</span> <small>/ <?= num((int)$tot['students']) ?></small></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic"><?= icon('check-circle') ?></span><div><div class="stat-label">Câu đã làm 7 ngày · tỉ lệ đúng</div><div class="stat-value"><span data-count="<?= (int)$tot['answers7'] ?>">0</span> <small><?= $tot['rate7'] !== null ? (int)round($tot['rate7'] * 100) . '%' : '' ?></small></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic amber"><?= icon('activity') ?></span><div><div class="stat-label">Mức thành thạo trung bình</div><div class="stat-value"><?= $tot['avg_mastery'] !== null ? (int)round($tot['avg_mastery'] * 100) . '%' : '—' ?></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic red"><?= icon('refresh') ?></span><div><div class="stat-label">Lượt kỹ năng đến hạn ôn</div><div class="stat-value" data-count="<?= (int)$tot['due'] ?>">0</div></div></div>
</div>

<div class="grid g-main mt-3">
  <section class="card">
    <div class="card-head"><div><h2 style="margin:0">Theo khóa học</h2><small class="muted">Khóa có học sinh, sắp theo số người học</small></div></div>
    <?php if (!$active): ?><?= empty_state('chart', 'Chưa có học sinh ghi danh khóa học nào', 'Số liệu sẽ hiện khi học sinh bắt đầu học.') ?>
    <?php else: ?>
      <div class="table-wrap"><table class="table">
        <thead><tr><th>Khóa học</th><th class="text-right">Người học</th><th class="text-right">Học 7 ngày</th><th style="width:28%">Năng lực TB</th></tr></thead>
        <tbody><?php foreach ($active as $c): $m = $c['avg_m'] === null ? null : (float)$c['avg_m']; ?>
          <tr><td><span class="row" style="gap:10px;flex-wrap:nowrap"><?= subject_tile($c['subject_icon'], $c['subject_color'], 'sm') ?><a href="<?= e(url('t_course', ['id' => $c['id']])) ?>"><b><?= e($c['title']) ?></b></a></span></td>
            <td class="text-right"><?= num((int)$c['learners']) ?></td><td class="text-right"><?= num((int)$c['active7']) ?></td>
            <td><div class="row" style="flex-wrap:nowrap;gap:8px"><span class="grow"><?= mastery_bar($m) ?></span><b class="small"><?= $m === null ? '—' : (int)round($m * 100) . '%' ?></b></div></td></tr>
        <?php endforeach; ?></tbody>
      </table></div>
    <?php endif; ?>
  </section>
  <aside class="card">
    <div class="card-head"><div><h2 style="margin:0">Kỹ năng yếu nhất toàn trung tâm</h2><small class="muted">Gợi ý tăng cường bài giảng, bài tập</small></div></div>
    <?php if (!$weakSkills): ?><p class="card-body muted small">Chưa đủ dữ liệu (cần ít nhất 3 học sinh làm cùng một kỹ năng).</p>
    <?php else: ?><div class="list"><?php foreach ($weakSkills as $k): ?>
      <div class="list-item"><span class="meta"><b class="ellipsis"><?= e($k['name']) ?></b><small class="ellipsis"><?= e(trim(($k['subject_name'] ?? '') . ' ' . ($k['grade_name'] ?? ''))) ?> · <?= (int)$k['n_weak'] ?>/<?= (int)$k['n'] ?> em chưa vững</small></span><?= mastery_chip((float)$k['avg_m']) ?></div>
    <?php endforeach; ?></div><?php endif; ?>
  </aside>
</div>

<section class="card mt-3">
  <div class="card-head"><div><h2 style="margin:0">Câu hỏi cần xem lại</h2><small class="muted">Câu có từ 8 lượt trả lời mà gần như ai cũng sai (có thể quá khó hoặc đáp án bị nhầm), hoặc ai cũng đúng (quá dễ)</small></div></div>
  <?php if (!$qq): ?><?= empty_state('check-circle', 'Chưa phát hiện câu hỏi bất thường', 'Danh sách sẽ cập nhật khi có thêm lượt làm bài.') ?>
  <?php else: ?>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>Câu hỏi</th><th>Chủ đề</th><th class="text-right">Lượt làm</th><th class="text-right">Tỉ lệ đúng</th><th>Nhận định</th><th></th></tr></thead>
      <tbody><?php foreach ($qq as $x): $r = (float)$x['rate']; ?>
        <tr><td><span class="ellipsis" style="max-width:420px;display:inline-block"><?= e(mb_strimwidth(trim(strip_tags((string)$x['content'])), 0, 110, '…')) ?></span></td>
          <td class="small muted"><?= e($x['topic'] ?? '') ?></td><td class="text-right"><?= (int)$x['n'] ?></td><td class="text-right"><b><?= (int)round($r * 100) ?>%</b></td>
          <td><?= $r < 0.25 ? '<span class="badge b-red">Quá khó / kiểm tra đáp án</span>' : '<span class="badge b-amber">Quá dễ</span>' ?></td>
          <td class="text-right"><a class="btn btn-sm btn-ghost" href="<?= e(url('t_question', ['id' => $x['id']])) ?>"><?= icon('edit') ?>Sửa</a></td></tr>
      <?php endforeach; ?></tbody>
    </table></div>
  <?php endif; ?>
</section>
<?php app_end();
