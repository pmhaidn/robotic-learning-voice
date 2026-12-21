<?php
/** Trang chủ bản đại học: cùng giao diện ấm (kem – đồng – xanh than) với web chính, nội dung theo đề tài, không mang thương hiệu doanh nghiệp */
$user = current_user();
$nStudents = (int)val("SELECT COUNT(*) FROM users WHERE role = 'student' AND status = 'active'");
$nCourses = (int)val("SELECT COUNT(*) FROM courses WHERE status = 'published'");
$nClasses = (int)val("SELECT COUNT(*) FROM classes WHERE status = 'active'");
$uid = $user ? (int)$user['id'] : null;
$courses = store_courses("co.status = 'published'", [], 'co.featured DESC, n_students DESC, co.id ASC', 6);
$img = fn(string $n) => 'assets/img/art/' . $n . '.webp?v=' . APP_VERSION;
/** Dải sóng trang trí (giống trang chủ web chính) */
$wave = function (string $cls, string $fill, bool $ribbon = true, bool $flip = false): string {
    $id = 'g' . substr(md5($cls . $fill . ($flip ? 'f' : '')), 0, 6);
    return '<svg class="wv ' . $cls . ($flip ? ' flip' : '') . '" viewBox="0 0 1440 140" preserveAspectRatio="none" aria-hidden="true"><defs><linearGradient id="' . $id . '" x1="0" x2="1"><stop offset="0" stop-color="#E9C6A3"/><stop offset=".5" stop-color="#C07A48"/><stop offset="1" stop-color="#8E5129"/></linearGradient></defs>'
        . ($ribbon ? '<path d="M0 70 C 240 10, 480 10, 720 60 S 1200 120, 1440 40 L1440 64 C 1200 140, 960 90, 720 82 S 240 34, 0 96 Z" fill="url(#' . $id . ')" opacity=".95"><animate attributeName="d" dur="11s" repeatCount="indefinite" calcMode="spline" keySplines=".45 0 .55 1;.45 0 .55 1" keyTimes="0;.5;1" values="M0 70 C 240 10, 480 10, 720 60 S 1200 120, 1440 40 L1440 64 C 1200 140, 960 90, 720 82 S 240 34, 0 96 Z;M0 58 C 260 22, 500 0, 720 50 S 1180 106, 1440 54 L1440 78 C 1180 128, 960 78, 720 72 S 260 46, 0 84 Z;M0 70 C 240 10, 480 10, 720 60 S 1200 120, 1440 40 L1440 64 C 1200 140, 960 90, 720 82 S 240 34, 0 96 Z"/></path>' : '')
        . '<path d="M0 100 C 240 50, 480 60, 720 96 S 1200 140, 1440 80 L1440 140 L0 140 Z" fill="' . $fill . '"><animate attributeName="d" dur="14s" repeatCount="indefinite" calcMode="spline" keySplines=".45 0 .55 1;.45 0 .55 1" keyTimes="0;.5;1" values="M0 100 C 240 50, 480 60, 720 96 S 1200 140, 1440 80 L1440 140 L0 140 Z;M0 92 C 260 62, 500 48, 720 88 S 1180 128, 1440 92 L1440 140 L0 140 Z;M0 100 C 240 50, 480 60, 720 96 S 1200 140, 1440 80 L1440 140 L0 140 Z"/></path></svg>';
};
public_start('Trang chủ', 'home warm');
site_header();
?>
<style>
.uh-proj{margin:14px 0 0;max-width:560px;font-size:14px;line-height:1.55;color:var(--muted);border-left:3px solid #C98552;padding:2px 0 2px 12px}
.uh-proj b{color:var(--ink)}
.w-board.uh-code b{font-family:'JetBrains Mono',Consolas,monospace;font-size:24px;font-weight:600;letter-spacing:0}
.w-subj.uh-dim{cursor:default}
#mo-hinh .w-split{grid-template-columns:minmax(0,1fr) 540px}
@media(max-width:1100px){#mo-hinh .w-split{grid-template-columns:minmax(0,1fr) 380px}}
@media(max-width:860px){#mo-hinh .w-split{grid-template-columns:minmax(0,1fr)}.w-books.uh-mock{max-width:440px;width:100%;margin-top:28px}}
@media(max-width:860px){.w-board.uh-code b{font-size:17px}}
@media(max-width:600px){.w-hero .uh-pill{height:auto;min-height:34px;padding:7px 14px;line-height:1.35;white-space:normal;font-size:13px}.w-hero h1{margin-top:22px}.uh-proj{font-size:13.5px}}
</style>
<div class="scroll-prog" aria-hidden="true"><span></span></div>
<main>
  <!-- ============ HERO ============ -->
  <section class="w-hero">
    <svg class="w-swoosh" viewBox="0 0 1440 640" preserveAspectRatio="none" aria-hidden="true">
      <defs><linearGradient id="sw1" x1="0" x2="1" y1="0" y2="1"><stop offset="0" stop-color="#E7C3A0"/><stop offset=".55" stop-color="#C98552"/><stop offset="1" stop-color="#8E5129"/></linearGradient>
        <linearGradient id="sw2" x1="0" x2="1"><stop offset="0" stop-color="#2E3448"/><stop offset="1" stop-color="#1B1F2C"/></linearGradient></defs>
      <path d="M760 0 C 980 140, 1000 330, 1180 420 C 1300 480, 1380 470, 1440 440 L1440 0 Z" fill="url(#sw2)" opacity=".96"/>
      <path d="M700 0 C 900 180, 940 380, 1120 470 C 1260 540, 1380 520, 1440 500 L1440 455 C 1370 490, 1280 500, 1170 440 C 1000 350, 960 160, 790 0 Z" fill="url(#sw1)"/>
    </svg>
    <?= $wave('wv-hero', '#F5F6F8') ?>
    <div class="wrap w-hero-grid">
      <div class="w-hero-text">
        <span class="w-pill uh-pill" data-anim="down"><?= icon('flask') ?>Thử nghiệm sư phạm · giáo dục đại học</span>
        <h1 data-anim="wipe">Dạy học thích ứng<br><span class="w-copper">cho từng sinh viên</span><svg class="w-underline" viewBox="0 0 320 16" aria-hidden="true"><path d="M4 11 C 90 3, 220 2, 316 9"/></svg></h1>
        <p class="lead" data-anim>Hệ thống xây dựng <b>mô hình người học</b> từ dữ liệu học tập và Phiếu tự đánh giá, rồi đưa ra gợi ý, cảnh báo và phương án dạy học thích ứng cho từng sinh viên. Giảng viên luôn là người quyết định cuối cùng.</p>
        <div class="w-actions" data-anim>
          <a class="btn btn-ink btn-lg" href="<?= e(url($user ? 'dashboard' : 'login')) ?>"><?= icon('arrow-right') ?><?= $user ? 'Vào trang học' : 'Đăng nhập để học' ?></a>
          <a class="btn btn-soft btn-lg" href="<?= $courses ? '#hoc-phan' : '#mo-hinh' ?>"><?= icon($courses ? 'book-open' : 'compass') ?><?= $courses ? 'Xem các học phần' : 'Tìm hiểu mô hình' ?></a>
        </div>
        <p class="uh-proj" data-anim>Đề tài: <b><?= e(uni_project()) ?></b></p>
        <div class="w-stats" data-anim>
          <div><b data-count="<?= max($nClasses, 1) ?>">0</b><span>Lớp học phần</span></div>
          <div><b data-count="<?= max($nCourses, 1) ?>">0</b><span>Học phần</span></div>
          <div><b data-count="<?= $nStudents ?>">0</b><span>Sinh viên tham gia</span></div>
        </div>
      </div>
      <div class="w-hero-art" aria-hidden="true" data-tilt-scene>
        <div class="w-board uh-code w-float" style="--r:-3deg" data-depth="28"><span>Python · Bài 4</span><b>sum(range(5))</b><i>= 10 · đạt 5/5 test ✓</i></div>
        <div class="w-score w-float" style="--r:3deg;animation-delay:-2s" data-depth="22"><small>Kiểm tra đầu vào</small><div class="ring" data-ring="78"><svg viewBox="0 0 120 120"><circle class="track" cx="60" cy="60" r="50"/><circle class="bar" cx="60" cy="60" r="50"/></svg><div class="ring-label"><b>7,8</b><small>/10</small></div></div><span class="badge b-green">Khá</span></div>
        <img class="w-hero-img" data-depth="10" src="<?= e($img('books')) ?>" alt="" width="752" height="769" fetchpriority="high">
        <div class="w-robot" data-depth="36"><div class="w-robot-in"><img src="<?= e($img('robot')) ?>" alt="" width="703" height="901" loading="lazy"><span class="w-bubble">Bạn tiến bộ rõ,<br>giữ nhịp này nhé!</span></div></div>
      </div>
    </div>
  </section>

  <!-- ============ 6 CHIỀU NGƯỜI HỌC ============ -->
  <section class="wrap w-subjects-wrap" aria-label="Sáu chiều của mô hình người học">
    <div class="w-subjects" data-anim="zoom" data-stagger>
      <?php foreach ([['user', 'Thông tin nền', '#2F6FDE'], ['lightbulb', 'Đặc điểm nhận thức', '#C9822B'], ['activity', 'Hành vi học tập', '#1C9A6B'], ['flame', 'Động lực học tập', '#D43F6A'], ['heart', 'Cảm xúc học tập', '#8B4FD8'], ['target', 'Năng lực hiện tại', '#1B8FB3']] as [$ic, $t, $c]): ?>
        <a class="w-subj" href="#mo-hinh" style="--c:<?= $c ?>"><?= icon($ic) ?><?= e($t) ?></a>
      <?php endforeach; ?>
    </div>
  </section>

  <?php if ($courses): ?>
  <!-- ============ HỌC PHẦN ============ -->
  <section id="hoc-phan" class="section w-tight">
    <div class="wrap">
      <div class="w-head-row" data-anim>
        <div><span class="w-pill"><?= icon('book-open') ?>Học phần trên hệ thống</span><h2 class="w-h2">Xem trước nội dung, <span class="w-copper">học thử miễn phí</span></h2></div>
        <a class="btn btn-soft" href="<?= e(url('catalog')) ?>">Tất cả học phần<?= icon('arrow-right') ?></a>
      </div>
      <div class="grid <?= count($courses) % 4 === 0 ? 'g-4' : 'g-3' ?> shop-grid"><?php foreach ($courses as $co) echo course_card($co, $uid); ?></div>
    </div>
  </section>
  <?php endif; ?>

  <!-- ============ MÔ HÌNH NGƯỜI HỌC + PHIẾU A ============ -->
  <section class="section w-levels" id="mo-hinh">
    <svg class="w-ribbons" viewBox="0 0 1440 700" preserveAspectRatio="none" aria-hidden="true"><path d="M-20 520 C 260 380, 520 640, 820 520 S 1300 300, 1460 380"/><path d="M-20 560 C 300 420, 560 680, 860 560 S 1320 350, 1460 430"/><path d="M-20 600 C 320 470, 600 720, 900 600 S 1340 400, 1460 480"/></svg>
    <div class="wrap">
      <div class="w-split">
        <div data-anim>
          <span class="w-pill"><?= icon('layers') ?>Mô hình người học 6 chiều</span>
          <h2 class="w-h2">Hiểu từng sinh viên qua<br><span class="w-copper">3 đợt tự đánh giá</span></h2>
          <p class="w-sub">Phiếu tự đánh giá (Phiếu A) kết hợp với dữ liệu học tập hệ thống tự ghi nhận (10 hành vi: chuyên cần, xem bài giảng, làm bài, nộp bài, tương tác, kiên trì…) để cập nhật liên tục mô hình người học của mỗi sinh viên.</p>
        </div>
        <img class="w-books uh-mock" src="assets/img/uni/hero.webp?v=<?= APP_VERSION ?>" alt="Giao diện Phiếu tự đánh giá và cảnh báo thích ứng" width="1416" height="960" loading="lazy" data-anim="right" data-parallax="-0.08">
      </div>
      <div class="w-level-grid">
        <?php foreach ([
            ['Đợt 1', 'Đầu học phần', 'clipboard', ['Thông tin nền (14 câu)', 'Đặc điểm nhận thức, cách học', 'Động lực học tập']],
            ['Đợt 2', 'Giữa học phần', 'activity', ['Tham gia và tương tác', 'Tự điều chỉnh học trực tuyến', 'Cảm xúc học tập']],
            ['Đợt 3', 'Cuối học phần', 'target', ['Nhu cầu thích ứng', 'Kỳ vọng, ý định sử dụng', 'Câu hỏi mở']],
        ] as [$t, $sub, $ic, $items]): ?>
          <a class="w-level" href="<?= e(url($user ? 'survey' : 'login')) ?>" data-anim="up" data-tilt>
            <span class="w-medal"><?= icon($ic) ?></span>
            <div><h3><?= e($t) ?></h3><small><?= e($sub) ?></small></div>
            <ul><?php foreach ($items as $it): ?><li><?= icon('check') ?><?= e($it) ?></li><?php endforeach; ?></ul>
          </a>
        <?php endforeach; ?>
        <a class="w-level hsg" href="<?= e(url($user ? 'dashboard' : 'login')) ?>" data-anim="left" data-tilt>
          <span class="w-medal"><?= icon('trophy') ?></span>
          <div><h3>Kiểm tra đầu vào</h3><small>Xếp mức từ đầu học phần</small></div>
          <ul><li><?= icon('check') ?>24 câu · 30 phút</li><li><?= icon('check') ?>4 chủ đề kiến thức nền</li><li><?= icon('check') ?>Giỏi / Khá / Trung bình / Yếu</li></ul>
        </a>
        <div class="w-plane" aria-hidden="true" data-anim="fade">
          <svg viewBox="0 0 260 120"><path class="w-dash" d="M6 100 C 60 20, 120 120, 170 60 S 230 30, 246 22"/><g class="w-pl"><path d="M-16 -9 L14 0 L-10 11 L-8 3 Z M-8 3 L-2 12 L0 2"/></g></svg>
          <span class="w-hand">Hiểu người học<br>để dạy đúng cách</span>
        </div>
      </div>
    </div>
  </section>

  <!-- ============ CHU TRÌNH (nền tối) ============ -->
  <section class="w-band" id="chu-trinh">
    <?= $wave('wv-top', '#F5F6F8', true, true) ?>
    <div class="wrap"><div class="w-dark" data-anim>
      <img class="w-dark-robot" data-parallax="0.12" src="<?= e($img('robot')) ?>" alt="" width="703" height="901" loading="lazy" aria-hidden="true">
      <div class="w-dark-head">
        <span class="w-pill dark"><?= icon('refresh') ?>Chu trình dạy học thích ứng</span>
        <h2>Từ dữ liệu đến phương án dạy học</h2>
        <p>Dữ liệu → mô hình người học → nhu cầu → phương án thích ứng theo ba nhánh (nội dung, nhiệm vụ, hỗ trợ) → thực hiện → đánh giá hiệu quả trước – sau.</p>
      </div>
      <div class="w-feat-grid">
        <?php foreach ([
            ['database', 'Thu thập dữ liệu', 'Bài làm, nhật ký học tập, 10 hành vi hệ thống tự ghi nhận và Phiếu tự đánh giá 3 đợt.'],
            ['user', 'Mô hình hóa người học', 'Cập nhật 6 chiều đặc điểm của từng sinh viên sau mỗi hoạt động học tập.'],
            ['lightbulb', 'Xác định nhu cầu', 'Phát hiện khó khăn, nguy cơ: hổng kiến thức nền, giảm động lực, học thiếu đều.'],
            ['alert', 'Cảnh báo thích ứng', 'Ba mức cảnh báo, kèm gợi ý riêng cho sinh viên và cho giảng viên.'],
            ['sliders', 'Phương án ba nhánh', 'Điều chỉnh nội dung, nhiệm vụ hoặc hình thức hỗ trợ; giảng viên chọn và giao.'],
            ['chart', 'Đánh giá hiệu quả', 'So sánh trước – sau, xuất dữ liệu đã mã hóa bí danh phục vụ phân tích của đề tài.'],
        ] as [$ic, $t, $d]): ?>
          <div class="w-feat" data-anim="zoom" data-tilt><span class="w-feat-ic"><?= icon($ic) ?></span><h3><?= e($t) ?></h3><p><?= e($d) ?></p></div>
        <?php endforeach; ?>
      </div>
    </div></div>
    <?= $wave('wv-bot', '#F5F6F8', true) ?>
  </section>

  <!-- ============ CẢNH BÁO THÍCH ỨNG ============ -->
  <section id="canh-bao" class="section">
    <div class="wrap w-ai-grid">
      <div data-anim="left">
        <span class="w-pill"><?= icon('bell') ?>Cảnh báo thích ứng</span>
        <h2 class="w-h2">Phát hiện sớm, <span class="w-copper">hỗ trợ kịp thời</span></h2>
        <p class="w-sub">Hệ thống đối chiếu điểm thang đo trong Phiếu tự đánh giá với hành vi học tập thực tế, rồi gợi ý đúng việc cần làm cho từng sinh viên.</p>
        <ul class="w-checks">
          <li><span><?= icon('check') ?></span><div><b>Ba mức cảnh báo:</b> cần hỗ trợ ngay, cần chú ý, lưu ý.</div></li>
          <li><span><?= icon('check') ?></span><div><b>Gợi ý hai phía:</b> sinh viên biết nên làm gì, giảng viên biết nên hỗ trợ thế nào.</div></li>
          <li><span><?= icon('check') ?></span><div><b>Đối chiếu tự đánh giá</b> với dữ liệu hệ thống ghi nhận để điều chỉnh cho sát.</div></li>
          <li><span><?= icon('check') ?></span><div><b>Giảng viên quyết định</b> phương án cuối cùng giao cho sinh viên.</div></li>
        </ul>
      </div>
      <div class="w-ai-art" data-anim="right">
        <img src="<?= e($img('laptop')) ?>" alt="" width="736" height="642" loading="lazy" aria-hidden="true" data-parallax="-0.06">
        <div class="w-chat card" aria-hidden="true" data-chat>
          <div class="tl-msg ai"><span class="ai-orb sm"><?= icon('sparkle') ?></span><div class="tl-bubble"><span class="tl-qtag">Cần chú ý</span><br>Tuần này bạn mới làm 1/4 bài thực hành. Thử chia thành 2 buổi, mỗi buổi 30 phút nhé?</div></div>
          <div class="tl-msg me"><div class="tl-bubble">Dạ, tối nay em làm tiếp bài 3 ạ.</div></div>
          <div class="tl-msg ai k-ok"><span class="ai-orb sm"><?= icon('sparkle') ?></span><div class="tl-bubble"><b>Tốt lắm!</b> Mình nhắc bạn lúc 20:00.</div></div>
        </div>
      </div>
    </div>
  </section>

  <!-- ============ 4 BƯỚC ============ -->
  <section id="cach-hoc" class="section w-tight w-soft">
    <?= $wave('wv-top', '#F5F6F8', false, true) ?>
    <div class="wrap">
      <div class="section-head" data-anim><span class="w-pill"><?= icon('target') ?>Bắt đầu thế nào</span><h2 class="w-h2">Bốn bước tham gia học phần</h2></div>
      <div class="w-steps" data-line>
        <?php foreach ([
            ['user', 'Đăng nhập', 'Dùng tài khoản nhà trường cấp hoặc đăng nhập bằng Google.'],
            ['clipboard', 'Kiểm tra đầu vào', 'Làm bài kiểm tra đầu vào và Phiếu tự đánh giá đợt 1.'],
            ['code', 'Học theo lộ trình', 'Bài giảng, bài lập trình chấm tự động ngay trên trình duyệt.'],
            ['chart', 'Nhận gợi ý', 'Xem kết quả, cảnh báo, gợi ý riêng và tiến bộ của bản thân.'],
        ] as $i => [$ic, $t, $d]): ?>
          <div class="w-step" data-anim="pop" style="--d:<?= $i * .15 ?>s"><span class="w-num"><?= $i + 1 ?></span><span class="w-step-ic"><?= icon($ic) ?></span><h3><?= e($t) ?></h3><p><?= e($d) ?></p></div>
        <?php endforeach; ?>
      </div>
    </div>
    <?= $wave('wv-bot', '#F5F6F8', true) ?>
  </section>

  <!-- ============ DÀNH CHO AI ============ -->
  <section id="vai-tro" class="section w-tight">
    <div class="wrap">
      <div class="section-head" data-anim><span class="w-pill"><?= icon('users') ?>Dành cho ai</span><h2 class="w-h2">Mỗi người một không gian riêng</h2></div>
      <div class="roles w-roles" data-tabs>
        <div class="role-tabs" role="tablist">
          <?php $roles = [
              ['r-sv', 'Sinh viên', 'Học và tự đánh giá', 'book-open', 'Học đúng sức mình', 'Bài giảng, bài lập trình chấm tự động, Phiếu tự đánh giá và gợi ý học tập dành riêng cho bạn.', ['Bài lập trình chấm ngay trên web', 'Lỗi giải thích bằng tiếng Việt', 'Phiếu tự đánh giá 3 đợt', 'Cảnh báo, gợi ý riêng', 'Học trên điện thoại, máy tính', 'Xem hồ sơ học tập của mình']],
              ['r-gv', 'Giảng viên', 'Theo dõi và hỗ trợ', 'school', 'Biết sinh viên cần gì', 'Theo dõi tình hình từng sinh viên, xem cảnh báo thích ứng, chọn và giao phương án hỗ trợ.', ['Hồ sơ người học 6 chiều', 'Cảnh báo phổ biến của lớp', 'Mở đợt Phiếu tự đánh giá', 'Giao phương án theo 3 nhánh', 'Báo cáo học tập từng sinh viên', 'Trợ lý AI làm việc vặt']],
              ['r-nc', 'Nghiên cứu', 'Dữ liệu cho đề tài', 'chart', 'Dữ liệu sẵn sàng phân tích', 'Xuất dữ liệu Phiếu A và dữ liệu học tập đã mã hóa bí danh, kèm từ điển mã, dùng trực tiếp cho phân tích.', ['Dữ liệu thô từng mục', 'Điểm thang đo', 'Ghép 10 hành vi học tập', 'Chỉ dùng dữ liệu sinh viên đồng ý']],
          ];
          foreach ($roles as $i => $r): ?>
            <button class="role-tab<?= $i ? '' : ' active' ?>" type="button" role="tab" data-tab="<?= $r[0] ?>" aria-selected="<?= $i ? 'false' : 'true' ?>">
              <span class="r-ic"><?= icon($r[3]) ?></span><span><b><?= e($r[1]) ?></b><small><?= e($r[2]) ?></small></span>
            </button>
          <?php endforeach; ?>
        </div>
        <div>
          <?php foreach ($roles as $i => $r): ?>
            <div class="card role-panel" id="<?= $r[0] ?>" role="tabpanel"<?= $i ? ' hidden' : '' ?>>
              <h3><?= e($r[4]) ?></h3><p><?= e($r[5]) ?></p>
              <ul><?php foreach ($r[6] as $it): ?><li><?= icon('check-circle') ?><?= e($it) ?></li><?php endforeach; ?></ul>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
  </section>

  <!-- ============ CTA ============ -->
  <section class="wrap" data-anim="zoom">
    <div class="w-cta" data-launch>
      <svg class="w-cta-wave" viewBox="0 0 1200 300" preserveAspectRatio="none" aria-hidden="true"><defs><linearGradient id="ctag" x1="0" x2="1"><stop offset="0" stop-color="#E9C6A3" stop-opacity="0"/><stop offset=".4" stop-color="#C98552"/><stop offset="1" stop-color="#8E5129"/></linearGradient></defs><path d="M0 250 C 260 170, 460 300, 700 220 S 1050 90, 1200 140 L1200 175 C 1050 130, 900 250, 700 262 S 260 220, 0 290 Z" fill="url(#ctag)"/><path d="M0 285 C 300 210, 520 320, 760 250 S 1080 140, 1200 180" fill="none" stroke="#E9C6A3" stroke-opacity=".5" stroke-width="2"/></svg>
      <div class="w-cta-text">
        <h2>Sẵn sàng vào học phần?</h2>
        <p>Đăng nhập bằng tài khoản nhà trường cấp hoặc tài khoản Google để bắt đầu.</p>
        <div class="row">
          <a class="btn btn-copper btn-lg" href="<?= e(url($user ? 'dashboard' : 'login')) ?>"><?= $user ? 'Vào trang học' : 'Đăng nhập' ?><?= icon('arrow-right') ?></a>
          <a class="btn btn-ghost-w btn-lg" href="#mo-hinh">Tìm hiểu mô hình</a>
        </div>
      </div>
      <div class="w-rocket-wrap"><img class="w-rocket" src="<?= e($img('rocket')) ?>" alt="" width="818" height="852" loading="lazy" aria-hidden="true"></div>
    </div>
  </section>
</main>
<?php site_footer(); echo advisor_widget(); public_end(); ?>
