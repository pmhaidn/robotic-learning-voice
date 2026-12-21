<?php
/** Học viên: giấy chứng nhận đã nhận và tình trạng xét chứng nhận của các khóa đang học */
$u = require_role('student');
$uid = (int)$u['id'];
$mine = rows('SELECT * FROM certificates WHERE user_id = ? ORDER BY issued_at DESC', [$uid]);
$have = array_flip(array_map('intval', array_column(array_filter($mine, fn($c) => !$c['revoked_at']), 'course_id')));
$courses = rows("SELECT co.* FROM courses co WHERE co.status = 'published' AND co.cert_on = 1 AND co.id IN (SELECT x.course_id FROM " . student_courses_sql() . ' x) ORDER BY co.ends_at IS NULL, co.ends_at', [$uid, $uid]);
$pending = [];
foreach ($courses as $co) if (!isset($have[(int)$co['id']])) $pending[] = ['co' => $co, 'ev' => cert_eval($uid, $co)];

app_start('Chứng nhận của tôi', 'certs');
page_head('Chứng nhận của tôi', 'Hoàn thành khóa học đúng hạn, đạt tiêu chí là em nhận giấy chứng nhận có mã xác thực, tải về hoặc in được.');
?>
<link rel="stylesheet" href="assets/css/cert.css?v=<?= APP_VERSION ?>">

<?php if (!$mine): ?>
  <div class="card cert-empty" data-anim>
    <?= empty_state('medal', 'Em chưa có giấy chứng nhận nào', 'Học hết bài, làm bài kiểm tra và bài tập đầy đủ trước ngày kết thúc khóa để nhận giấy chứng nhận nhé.') ?>
  </div>
<?php else: ?>
  <div class="grid g-2 cert-grid">
    <?php foreach ($mine as $c): ?>
      <div class="card cert-card" data-anim>
        <a class="cert-thumb" href="<?= e(cert_url($c)) ?>" aria-label="Xem giấy chứng nhận <?= e($c['course_title']) ?>" style="position:relative">
          <?= cert_html($c, cert_url($c, true)) ?>
          <?php if ($c['revoked_at']): ?><div class="cert-revoked"><span>ĐÃ THU HỒI</span></div><?php endif; ?>
        </a>
        <div class="cert-card-foot">
          <div><b><?= e($c['course_title']) ?></b><small class="muted">Cấp <?= e(vn_date($c['issued_at'])) ?> · mã <?= e($c['code']) ?></small></div>
          <?php if (!$c['revoked_at']): ?><a class="btn btn-sm btn-primary" href="<?= e(cert_url($c)) ?>"><?= icon('download') ?>Xem &amp; tải</a><?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<?php if ($pending): ?>
  <h2 class="mt-4" data-anim>Khóa đang xét chứng nhận</h2>
  <div class="grid g-2 mt-2">
    <?php foreach ($pending as ['co' => $co, 'ev' => $ev]): $win = course_window($co); ?>
      <a class="card card-pad hover cert-track" href="<?= e(url('course', ['id' => $co['id']])) ?>" data-anim>
        <div class="row-between"><b><?= e($co['title']) ?></b><?= course_window_badge($co) ?></div>
        <div class="small muted mt-1"><?= e(course_dates_text($co)) ?></div>
        <ul class="cert-checks mt-2">
          <li class="<?= $ev['progress'] >= (int)$co['cert_min_progress'] ? 'ok' : '' ?>"><?= icon($ev['progress'] >= (int)$co['cert_min_progress'] ? 'check-circle' : 'clock') ?>Tiến độ <b><?= $ev['progress'] ?>%</b> <span class="muted">/ cần <?= (int)$co['cert_min_progress'] ?>%</span></li>
          <li class="<?= $ev['score'] === null || $ev['score'] >= (float)$co['cert_min_score'] ? 'ok' : '' ?>"><?= icon($ev['score'] === null || $ev['score'] >= (float)$co['cert_min_score'] ? 'check-circle' : 'clock') ?>Điểm tổng kết <b><?= e(vn_num($ev['score'])) ?></b> <span class="muted">/ cần <?= e(vn_num((float)$co['cert_min_score'])) ?></span></li>
        </ul>
        <div class="small mt-1"><?php if ($ev['eligible']): ?><span class="badge b-green"><?= icon('medal') ?>Đủ điều kiện · dự kiến xếp loại <?= e($ev['rank']) ?></span><span class="muted"> · giấy được cấp khi khóa kết thúc</span>
          <?php elseif ($win === 'ended'): ?><span class="badge b-red">Khóa đã kết thúc · chưa đạt</span>
          <?php else: ?><span class="badge b-amber">Cố lên! Còn <?= max(0, (int)course_days_left($co)) ?> ngày</span><?php endif; ?></div>
      </a>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
<script src="assets/vendor/qrcode/qrcode.js?v=<?= APP_VERSION ?>"></script>
<script>document.querySelectorAll('[data-qr]').forEach(function (el) { try { var q = qrcode(0, 'M'); q.addData(el.getAttribute('data-qr')); q.make(); el.innerHTML = q.createSvgTag({cellSize: 4, margin: 0, scalable: true}); } catch (e) {} });</script>
<?php app_end();
