<?php
/** Xem, in và xác thực giấy chứng nhận (công khai theo mã số in trên giấy) */
$code = strtoupper(trim((string)($_GET['code'] ?? '')));
$c = $code !== '' ? row('SELECT c.*, co.status course_status FROM certificates c LEFT JOIN courses co ON co.id = c.course_id WHERE c.code = ?', [$code]) : null;
$me = current_user();
$mine = $c && $me && (int)$me['id'] === (int)$c['user_id'];
$verify = $c ? cert_url($c, true) : '';
$title = $c ? 'Giấy chứng nhận · ' . $c['student_name'] : 'Xác thực giấy chứng nhận';
?>
<!doctype html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title . ' · ' . site_name()) ?></title>
<?php if ($c): ?><meta property="og:title" content="<?= e('Giấy chứng nhận hoàn thành: ' . $c['course_title']) ?>"><meta property="og:description" content="<?= e($c['student_name'] . ' · Xếp loại ' . $c['rank_label'] . ' · Mã ' . $c['code']) ?>"><?php endif; ?>
<link rel="icon" type="image/png" href="assets/img/favicon.png">
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:wght@400;500;600;700;800&family=Dancing+Script:wght@600;700&display=swap">
<link rel="stylesheet" href="assets/css/app.css?v=<?= APP_VERSION ?>">
<link rel="stylesheet" href="assets/css/cert.css?v=<?= APP_VERSION ?>">
</head>
<body class="cert-page">
<?php if (!$c): ?>
  <main class="card card-pad" style="max-width:520px;margin:8vh auto 0;text-align:center">
    <img src="assets/img/logo.png" alt="<?= e(site_name()) ?>" style="height:46px;margin:0 auto 14px">
    <h1 style="font-size:22px">Xác thực giấy chứng nhận</h1>
    <?php if ($code !== ''): ?><div class="alert alert-error mt-2" style="text-align:left"><?= icon('alert') ?><span>Không tìm thấy giấy chứng nhận mã <b><?= e($code) ?></b>. Kiểm tra lại mã in ở cuối giấy.</span></div><?php endif; ?>
    <p class="muted mt-2">Nhập mã số in ở cuối giấy chứng nhận (VD: CN26-7K4Q9X) để kiểm tra giấy có do hệ thống cấp hay không.</p>
    <form method="get" class="row mt-2" style="gap:8px;flex-wrap:nowrap">
      <input type="hidden" name="p" value="cert">
      <input name="code" class="grow" value="<?= e($code) ?>" placeholder="Mã chứng nhận" aria-label="Mã chứng nhận" required style="text-transform:uppercase">
      <button class="btn btn-primary"><?= icon('search') ?>Xác thực</button>
    </form>
  </main>
<?php else: ?>
  <div class="cert-bar">
    <?php if ($c['revoked_at']): ?>
      <div class="bad"><?= icon('alert') ?><span><b>Giấy chứng nhận đã bị thu hồi</b> ngày <?= e(vn_date($c['revoked_at'])) ?>. Giấy này không còn giá trị.</span></div>
    <?php else: ?>
      <div class="ok"><?= icon('check-circle') ?><span><b>Giấy chứng nhận hợp lệ</b> · do <?= e(site_name()) ?> cấp <?= e(vn_date($c['issued_at'])) ?> · mã <?= e($c['code']) ?></span></div>
    <?php endif; ?>
    <div class="acts">
      <?php if ($me): ?><a class="btn btn-ghost" href="<?= e($me['role'] === 'student' ? url('certs') : url('dashboard')) ?>"><?= icon('arrow-left') ?>Về trang học</a><?php endif; ?>
      <button class="btn btn-outline" type="button" id="cert-copy"><?= icon('link') ?>Sao chép liên kết</button>
      <?php if (!$c['revoked_at']): ?><button class="btn btn-primary" type="button" onclick="window.print()"><?= icon('download') ?>In / Lưu PDF</button><?php endif; ?>
    </div>
  </div>
  <div class="cert-wrap" style="position:relative">
    <?= cert_html($c, $verify) ?>
    <?php if ($c['revoked_at']): ?><div class="cert-revoked"><span>ĐÃ THU HỒI</span></div><?php endif; ?>
  </div>
  <div class="cert-info">
    <div><small>Học viên</small><b><?= nt(e($c['student_name'])) ?></b></div>
    <div><small>Khóa học</small><b><?= nt(e($c['course_title'])) ?></b></div>
    <div><small>Xếp loại</small><b><?= e($c['rank_label']) ?></b></div>
    <?php $d = json_decode((string)$c['detail'], true) ?: []; if ($d['has_score'] ?? true): ?><div><small>Điểm tổng kết</small><b><?= e(vn_score((float)$c['score'])) ?>/10</b></div><?php endif; ?>
    <div><small>Thời gian học</small><b><?= e(($c['starts_at'] ? vn_date($c['starts_at']) . ' – ' : '') . vn_date($c['ends_at'])) ?></b></div>
    <div><small>Ngày cấp</small><b><?= e(vn_date($c['issued_at'])) ?></b></div>
  </div>
  <?php if ($mine && !$c['revoked_at']): ?><p class="no-print muted small" style="max-width:1120px;margin:14px auto 0;text-align:center">Mẹo: khi in, chọn khổ <b>A4 – Ngang</b>, lề <b>Không</b> và bật <b>In hình nền</b> để giấy hiện đủ màu. Chọn máy in “Lưu dưới dạng PDF” để có tệp PDF.</p><?php endif; ?>
  <script src="assets/vendor/qrcode/qrcode.js?v=<?= APP_VERSION ?>"></script>
  <script>
  document.querySelectorAll('[data-qr]').forEach(function (el) {
    try { var q = qrcode(0, 'M'); q.addData(el.getAttribute('data-qr')); q.make(); el.innerHTML = q.createSvgTag({cellSize: 4, margin: 0, scalable: true}); } catch (e) {}
  });
  var cp = document.getElementById('cert-copy');
  if (cp) cp.addEventListener('click', function () {
    var u = <?= json_encode($verify) ?>;
    (navigator.clipboard ? navigator.clipboard.writeText(u) : Promise.reject()).then(function () { cp.textContent = 'Đã sao chép'; }, function () { prompt('Liên kết xác thực:', u); });
  });
  </script>
<?php endif; ?>
</body>
</html>
