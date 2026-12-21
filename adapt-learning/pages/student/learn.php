<?php
/** Học sinh: tất cả khóa học từ các lớp đã tham gia */
$u = require_role('student');
$courses = rows("SELECT co.*, s.name subject_name, s.color subject_color, s.icon subject_icon, t.name teacher_name, en.expires_at
                   FROM courses co LEFT JOIN subjects s ON s.id = co.subject_id LEFT JOIN users t ON t.id = co.teacher_id
              LEFT JOIN enrollments en ON en.course_id = co.id AND en.user_id = ?
                  WHERE co.status = 'published' AND co.id IN (SELECT x.course_id FROM " . student_courses_sql() . " x)
               ORDER BY (SELECT MAX(lp.last_view_at) FROM lesson_progress lp JOIN lessons l ON l.id = lp.lesson_id JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = co.id AND lp.user_id = ?) DESC, co.title", [$u['id'], $u['id'], $u['id'], $u['id']]);
$suggest = store_on() ? store_courses('co.id NOT IN (SELECT x.course_id FROM ' . student_courses_sql() . ' x)' . ($u['grade_id'] ? ' AND (co.grade_id = ? OR co.grade_id IS NULL)' : ''), array_merge([$u['id'], $u['id']], $u['grade_id'] ? [$u['grade_id']] : []), 'co.featured DESC, n_students DESC', 3) : [];
app_start('Khóa học', 'learn');
page_head('Khóa học của tôi', 'Các khóa học bạn đã ghi danh và khóa học của lớp bạn tham gia.', store_on() ? '<a class="btn btn-primary" href="' . e(url('catalog')) . '">' . icon('compass') . 'Khám phá khóa học</a>' : '');
?>
<?php if (!$courses): ?>
  <div class="card"><?= empty_state('book-open', 'Bạn chưa ghi danh khóa học nào', 'Chọn một khóa học để bắt đầu — có nhiều khóa miễn phí.', '<a class="btn btn-primary" href="' . e(url('catalog')) . '">' . icon('compass') . 'Khám phá khóa học</a> <a class="btn btn-ghost" href="' . e(url('classes')) . '">' . icon('key') . 'Có mã lớp?</a>') ?></div>
<?php else: ?>
  <div class="filters" data-anim><div class="search-box"><?= icon('search') ?><input type="search" placeholder="Tìm khóa học…" data-filter="course-grid" aria-label="Tìm khóa học"></div></div>
  <div class="grid g-3" id="course-grid">
    <?php foreach ($courses as $co): $cp = course_progress((int)$co['id'], (int)$u['id']); ?>
      <a class="card hover class-card" href="<?= e(url('course', ['id' => $co['id']])) ?>" data-anim data-search="<?= e($co['title'] . ' ' . $co['subject_name'] . ' ' . $co['teacher_name']) ?>">
        <div class="row-between"><?= subject_tile($co['subject_icon'], $co['subject_color'], 'lg') ?><?= subject_badge($co) ?></div>
        <div><h3><?= e($co['title']) ?></h3><div class="sub"><?= e($co['teacher_name'] ?? '') ?><?= $co['expires_at'] ? ' · hạn đến ' . e(vn_date($co['expires_at'])) : '' ?></div><?php if ($co['ends_at']): ?><div class="mt-1"><?= course_window_badge($co) ?></div><?php endif; ?></div>
        <div class="foot"><div class="pct-row"><span><?= $cp['done'] ?>/<?= $cp['total'] ?> bài</span><b><?= $cp['pct'] ?>%</b></div><?= progress_bar($cp['pct'], $cp['pct'] >= 100 ? 'done' : '') ?></div>
      </a>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<?php if ($suggest): ?>
  <h2 class="mt-4" data-anim>Có thể bạn quan tâm</h2>
  <div class="grid g-3 shop-grid mt-2"><?php foreach ($suggest as $co) echo course_card($co, (int)$u['id']); ?></div>
<?php endif; ?>
<?php app_end();
