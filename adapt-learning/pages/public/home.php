<?php
/** Trang chủ (giao diện tím – chàm, ảnh thật, kính mờ) */
$user = current_user();
$uid = $user ? (int)$user['id'] : null;
$featured = store_on() ? store_courses('1=1', [], 'co.featured DESC, n_students DESC, co.id DESC', 3) : [];
$stats = [
    'lessons'   => (int)val("SELECT COUNT(*) FROM lessons WHERE status = 'published'"),
    'questions' => (int)val('SELECT COUNT(*) FROM questions'),
    'chapters'  => (int)val("SELECT COUNT(*) FROM chapters ch JOIN courses co ON co.id = ch.course_id WHERE co.status = 'published' AND co.listed = 1"),
    'learners'  => (int)val("SELECT COUNT(*) FROM users WHERE role = 'student' AND status = 'active'"),
];
$mix = function_exists('lv_mix') ? lv_mix() : [];
$img = fn(string $n) => 'assets/img/home/' . $n . '.webp?v=' . APP_VERSION;
$start = $user ? url('dashboard') : url('register');
$firstCourse = $featured[0] ?? null;
$courseUrl = $firstCourse ? url('c', ['id' => $firstCourse['id']]) : url('catalog');
/** Sóng nhiều lớp, chuyển động nhẹ: $fill = màu phần được tô (dưới, hoặc trên nếu $flip) */
$wave = function (string $cls, string $fill, bool $flip = false, string $tint = '#8BD7FA'): string {
    $p = [
        ['M0 60 C 240 0, 520 10, 760 50 S 1220 110, 1440 40 L1440 120 L0 120 Z', 'M0 44 C 260 20, 500 -4, 760 40 S 1200 96, 1440 58 L1440 120 L0 120 Z', $tint, '.28', '13s'],
        ['M0 78 C 220 30, 540 40, 780 74 S 1240 116, 1440 66 L1440 120 L0 120 Z', 'M0 70 C 260 46, 520 22, 780 64 S 1220 104, 1440 80 L1440 120 L0 120 Z', $tint, '.45', '10s'],
        ['M0 94 C 260 60, 520 64, 760 92 S 1220 124, 1440 88 L1440 120 L0 120 Z', 'M0 88 C 280 70, 540 52, 780 86 S 1200 116, 1440 96 L1440 120 L0 120 Z', $fill, '1', '15s'],
    ];
    $h = '<svg class="v-wave ' . $cls . ($flip ? ' flip' : '') . '" viewBox="0 0 1440 120" preserveAspectRatio="none" aria-hidden="true">';
    foreach ($p as [$a, $b, $f, $o, $d]) {
        $h .= '<path d="' . $a . '" fill="' . $f . '" opacity="' . $o . '"><animate attributeName="d" dur="' . $d . '" repeatCount="indefinite" calcMode="spline" keyTimes="0;.5;1" keySplines=".45 0 .55 1;.45 0 .55 1" values="' . $a . ';' . $b . ';' . $a . '"/></path>';
    }
    return $h . '</svg>';
};
public_start('Học Toán vừa sức – tiến bộ hơn mỗi ngày', 'home vhome');
site_header('home');
?>
<main>
  <!-- ============ HERO ============ -->
  <section class="v-hero">
    <div class="v-aurora" aria-hidden="true"><i class="a1"></i><i class="a2"></i><i class="a3"></i><i class="a4"></i></div>
    <div class="v-grid" aria-hidden="true"></div>
    <span class="v-blob b1" aria-hidden="true"></span>
    <span class="v-sym s1" aria-hidden="true">π</span><span class="v-sym s2" aria-hidden="true">√x</span><span class="v-sym s3" aria-hidden="true">x²</span><span class="v-sym s4" aria-hidden="true">∑</span><span class="v-sym s5" aria-hidden="true">△</span>
    <?= $wave('hero-wave', '#F8FBFF') ?>
    <div class="wrap v-hero-grid">
      <div class="v-hero-text">
        <span class="v-pill" data-anim="down"><?= icon('sparkle') ?>Học tập thích ứng · <span class="v-pill-x">Chương trình </span>GDPT 2018</span>
        <h1 data-anim><span class="nw">Học Toán vừa sức,</span><br><span class="v-mark"><span class="v-grad">tiến bộ mỗi ngày</span><svg viewBox="0 0 400 24" preserveAspectRatio="none" aria-hidden="true"><defs><linearGradient id="vmk" x1="0" x2="1"><stop offset="0" stop-color="#2563EB"/><stop offset=".6" stop-color="#14B8A6"/><stop offset="1" stop-color="#F97316"/></linearGradient></defs><path d="M4 16 C 90 4, 220 2, 396 12" stroke="url(#vmk)" stroke-width="7" fill="none" stroke-linecap="round"/></svg></span></h1>
        <p class="v-lead" data-anim>Làm bài kiểm tra đầu vào, hệ thống xếp em vào lớp Yếu, Trung bình, Khá hoặc Giỏi. Bài học và đề luyện đúng trình độ, luôn đi từ dễ đến khó; tiến bộ là tự lên lớp.</p>
        <div class="v-actions" data-anim>
          <a class="btn v-btn-grad btn-lg" href="<?= e($start) ?>"><?= $user ? 'Vào trang học' : 'Bắt đầu học miễn phí' ?><?= icon('arrow-right') ?></a>
          <a class="btn v-btn-line btn-lg" href="<?= e($courseUrl) ?>"><?= icon('play') ?>Xem khóa học</a>
        </div>
        <ul class="v-trust" data-anim>
          <li><?= icon('check-circle') ?>Học miễn phí</li>
          <li><?= icon('check-circle') ?>Đăng nhập bằng Google</li>
          <li><?= icon('check-circle') ?>Giấy khen có mã QR</li>
        </ul>
      </div>
      <div class="v-hero-art" data-anim="right">
        <div class="v-photo"><img src="<?= e($img('hero')) ?>" alt="Máy tính hiển thị đồ thị và hình học Toán" width="892" height="572" fetchpriority="high"></div>
        <div class="v-float f1"><span class="v-fic g1"><?= icon('target') ?></span><div><b>Bài test đầu vào</b><small>20 câu · tự xếp lớp</small></div></div>
        <div class="v-float f2"><span class="v-fic g2"><?= icon('activity') ?></span><div><b>Lớp Khá → Giỏi</b><small>3 bài liền từ 85%</small></div></div>
        <div class="v-float f3"><span class="v-fic g3"><?= icon('bot') ?></span><div><b>Thầy AI</b><small>Gợi ý từng bước</small></div></div>
      </div>
    </div>
  </section>

  <!-- ============ SỐ LIỆU ============ -->
  <section class="wrap v-stats-wrap" aria-label="Số liệu khóa học">
    <div class="v-stats" data-anim="up">
      <?php $big = $stats['learners'] >= 50;
      foreach ([
          ['book-open', $stats['lessons'], 'Bài học', 'g1'],
          ['clipboard', $stats['questions'], 'Câu hỏi phân 4 mức', 'g2'],
          ['layers', 4, 'Lớp cấp độ thích ứng', 'g3'],
          [$big ? 'users' : 'list', $big ? $stats['learners'] : $stats['chapters'], $big ? 'Học sinh đang học' : 'Chương theo SGK', 'g4'],
      ] as [$ic, $n, $t, $g]): ?>
        <div class="v-stat"><span class="v-fic <?= $g ?>"><?= icon($ic) ?></span><div><b data-count="<?= (int)$n ?>"><?= (int)$n ?></b><span><?= e($t) ?></span></div></div>
      <?php endforeach; ?>
    </div>
  </section>

  <!-- ============ TẠI SAO ============ -->
  <section class="section v-why" id="gioi-thieu">
    <div class="wrap">
      <div class="v-head" data-anim><span class="v-pill"><?= icon('star') ?>Vì sao chọn chúng mình</span><h2>Tại sao chọn <span class="v-grad">Toán Thích Ứng?</span></h2><p>Mỗi em một lộ trình riêng: không quá dễ để chán, không quá khó để nản.</p></div>
      <div class="v-feat-grid">
        <?php foreach ([
            ['target', 'Xếp lớp tự động', 'Bài test đầu vào 20 câu xếp em vào lớp Yếu, Trung bình, Khá hoặc Giỏi ngay khi nộp bài.', 'g1'],
            ['layers', 'Đề vừa sức', 'Đề luyện rút câu theo ma trận Nhận biết – Thông hiểu – Vận dụng – Vận dụng cao của từng lớp.', 'g2'],
            ['bot', 'Thầy AI kèm 1–1', 'Gợi ý khi em làm sai, giảng lại theo cách khác, trả lời thắc mắc ngay trong bài.', 'g3'],
            ['medal', 'Giấy khen có mã QR', 'Hoàn thành khóa nhận giấy khen nhiều hạng màu, in A4, xác thực bằng mã QR.', 'g4'],
        ] as $i => [$ic, $t, $d, $g]): ?>
          <div class="v-feat" data-anim="up" style="--d:<?= $i * .08 ?>s"><span class="v-fic lg <?= $g ?>"><?= icon($ic) ?></span><h3><?= e($t) ?></h3><p><?= e($d) ?></p></div>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <!-- ============ KHÓA HỌC ============ -->
  <section class="section v-courses" id="khoa-hoc">
    <div class="wrap">
      <div class="v-head row-head" data-anim>
        <div><span class="v-pill"><?= icon('book-open') ?>Khóa học nổi bật</span><h2>Học theo <span class="v-grad">mạch kiến thức</span></h2></div>
        <a class="btn v-btn-line" href="<?= e(url('catalog')) ?>">Tất cả khóa học<?= icon('arrow-right') ?></a>
      </div>
      <div class="v-topic-grid">
        <?php foreach ([
            ['daiso', 'Đại số & Giải tích', 'Toán 9: hệ phương trình, căn thức, phương trình bậc hai. Toán 12: đạo hàm, khảo sát hàm số, nguyên hàm – tích phân.', ['Định lí Viète', 'Cực trị', 'Tích phân'], 'g1'],
            ['hinhhoc', 'Hình học', 'Toán 9: hệ thức lượng, đường tròn, hình khối. Toán 12: vectơ, tọa độ, mặt phẳng, đường thẳng, mặt cầu trong không gian.', ['Góc nội tiếp', 'Tọa độ Oxyz', 'Mặt cầu'], 'g2'],
            ['thongke', 'Thống kê & Xác suất', 'Toán 9: tần số, biểu đồ, xác suất. Toán 12: phương sai, độ lệch chuẩn, xác suất có điều kiện, công thức Bayes.', ['Biểu đồ', 'Độ lệch chuẩn', 'Bayes'], 'g3'],
        ] as $i => [$im, $t, $d, $tags, $g]): ?>
          <a class="v-topic" href="<?= e(url('catalog')) ?>" data-anim="up" style="--d:<?= $i * .1 ?>s">
            <div class="v-topic-img"><img src="<?= e($img($im)) ?>" alt="" width="892" height="765" loading="lazy"><span class="v-tag <?= $g ?>">Toán 9 · 12</span></div>
            <div class="v-topic-body">
              <h3><?= e($t) ?></h3><p><?= e($d) ?></p>
              <div class="v-chips"><?php foreach ($tags as $x): ?><span><?= e($x) ?></span><?php endforeach; ?></div>
              <span class="v-more">Vào học<?= icon('arrow-right') ?></span>
            </div>
          </a>
        <?php endforeach; ?>
      </div>
      <?php foreach ($featured as $co): $mine = $uid && enrollment($uid, (int)$co['id']); ?>
        <div class="v-course" data-anim="up">
          <div class="v-course-img"><img src="<?= e(course_cover_src($co) ?: $img('online')) ?>" alt="" loading="lazy"></div>
          <div class="v-course-body">
            <div class="v-chips"><span class="on"><?= e($co['subject_name'] ?? 'Toán') ?></span><?php if (!empty($co['grade_name'])): ?><span><?= e($co['grade_name']) ?></span><?php endif; ?><span><?= (int)$co['n_lessons'] ?> bài học</span></div>
            <h3><?= e($co['title']) ?></h3>
            <p><?= e(mb_strimwidth(trim(strip_tags((string)$co['description'])), 0, 230, '…')) ?></p>
            <div class="v-course-foot">
              <?= $mine ? '<span class="badge b-green">' . icon('check') . 'Đã ghi danh</span>' : price_html($co) ?>
              <a class="btn v-btn-grad" href="<?= e(url('c', ['id' => $co['id']])) ?>"><?= $mine ? 'Vào học' : 'Xem khóa học' ?><?= icon('arrow-right') ?></a>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </section>

  <!-- ============ GIỚI THIỆU ============ -->
  <section class="section v-about">
    <div class="wrap v-about-grid">
      <div class="v-about-art" data-anim="left">
        <div class="v-photo"><img src="<?= e($img('class')) ?>" alt="Học sinh cùng học Toán" width="892" height="765" loading="lazy"></div>
        <div class="v-float f4"><span class="v-fic g4"><?= icon('heart') ?></span><div><b>Phụ huynh theo dõi</b><small>Tiến độ, điểm số của con</small></div></div>
      </div>
      <div data-anim="right">
        <span class="v-pill"><?= icon('compass') ?>Cách hệ thống thích ứng</span>
        <h2>Lớp học Toán nơi <span class="v-grad">mỗi em một lộ trình</span></h2>
        <p class="v-sub">Cùng bài học theo chương trình 2018, nhưng đề kiểm tra và bài luyện của mỗi lớp khác nhau, luôn sắp từ dễ đến khó.</p>
        <ul class="v-checks">
          <li><?= icon('check') ?><div><b>Kiểm tra đầu vào</b> làm đủ các câu, biết ngay mình đúng bao nhiêu.</div></li>
          <li><?= icon('check') ?><div><b>Luyện tập hằng tuần</b> theo chương đang học và chương còn yếu.</div></li>
          <li><?= icon('check') ?><div><b>Lên lớp</b> khi đạt 3 bài liền từ 85%; xuống lớp củng cố khi 3 bài dưới 40%.</div></li>
          <li><?= icon('check') ?><div><b>Giáo viên</b> thêm câu hỏi, hệ thống tự phân mức và tự giao bài.</div></li>
        </ul>
        <a class="btn v-btn-grad btn-lg" href="<?= e($start) ?>"><?= $user ? 'Vào trang học' : 'Tạo tài khoản' ?><?= icon('arrow-right') ?></a>
      </div>
    </div>
  </section>

  <!-- ============ DẢI CẤP ĐỘ ============ -->
  <section class="v-band" id="cap-do">
    <?= $wave('top', '#F8FBFF', true, '#93C5FD') ?>
    <div class="v-band-in">
      <div class="wrap">
        <div class="v-head light" data-anim><h2>Bốn lớp cấp độ, đề vừa sức từng em</h2><p>Tỉ lệ câu hỏi theo mức nhận thức trong mỗi đề luyện tập</p></div>
        <div class="v-lv-grid">
          <?php $i = 0; foreach (['yeu' => ['Lớp Yếu', 'Củng cố nền tảng'], 'tb' => ['Lớp Trung bình', 'Hiểu chắc bài'], 'kha' => ['Lớp Khá', 'Vận dụng tốt'], 'gioi' => ['Lớp Giỏi', 'Bứt phá, ôn thi']] as $k => [$t, $s]): $m = $mix[$k] ?? []; ?>
            <div class="v-lv" data-anim="up" style="--d:<?= $i++ * .08 ?>s">
              <b><?= e($t) ?></b><small><?= e($s) ?></small>
              <div class="v-bar" aria-hidden="true"><?php foreach (['nb', 'th', 'vd', 'vdc'] as $c): ?><i class="c-<?= $c ?>" style="width:<?= (int)($m[$c] ?? 0) ?>%"></i><?php endforeach; ?></div>
              <ul><?php foreach (['nb' => 'Nhận biết', 'th' => 'Thông hiểu', 'vd' => 'Vận dụng', 'vdc' => 'Vận dụng cao'] as $c => $n): ?><li><span class="c-<?= $c ?>"></span><?= $n ?><b><?= (int)($m[$c] ?? 0) ?>%</b></li><?php endforeach; ?></ul>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?= $wave('bot', '#F8FBFF', false, '#93C5FD') ?>
  </section>

  <!-- ============ CÁCH HỌC ============ -->
  <?= $wave('soft-in', '#ECF4FF', false, '#D3E6FD') ?>
  <section class="section v-steps-sec" id="cach-hoc">
    <div class="wrap">
      <div class="v-head" data-anim><span class="v-pill"><?= icon('zap') ?>Bắt đầu thế nào</span><h2>Bốn bước để <span class="v-grad">vào học</span></h2></div>
      <div class="v-steps">
        <?php foreach ([
            ['user-plus', 'Đăng ký', 'Tạo tài khoản bằng email hoặc Google chỉ trong vài giây.'],
            ['compass', 'Chọn khóa học', 'Trang đầu tiên hiện ngay khóa học để em chọn.'],
            ['clipboard', 'Làm bài test', 'Làm đủ 20 câu, hệ thống chấm và xếp lớp cho em.'],
            ['chart', 'Học & tiến bộ', 'Học bài, luyện đề hằng tuần, theo dõi điểm và lên lớp.'],
        ] as $i => [$ic, $t, $d]): ?>
          <div class="v-step" data-anim="up" style="--d:<?= $i * .1 ?>s"><span class="v-num"><?= $i + 1 ?></span><span class="v-fic lg g<?= $i + 1 ?>"><?= icon($ic) ?></span><h3><?= e($t) ?></h3><p><?= e($d) ?></p></div>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <?= $wave('soft-out', '#ECF4FF', true, '#D3E6FD') ?>

  <!-- ============ CTA ============ -->
  <section class="wrap v-cta-wrap" data-anim="zoom">
    <div class="v-cta">
      <div class="v-grid on-dark" aria-hidden="true"></div>
      <svg class="v-cta-wave" viewBox="0 0 1200 300" preserveAspectRatio="none" aria-hidden="true"><path d="M0 230 C 260 150, 460 300, 700 210 S 1050 80, 1200 130 L1200 300 L0 300 Z" fill="#fff" opacity=".08"/><path d="M0 270 C 300 200, 520 320, 760 250 S 1080 150, 1200 190 L1200 300 L0 300 Z" fill="#fff" opacity=".08"/></svg>
      <div class="v-cta-text"><h2>Sẵn sàng học Toán theo cách của em?</h2><p>Tạo tài khoản miễn phí, làm bài kiểm tra đầu vào và bắt đầu bài học đầu tiên ngay hôm nay.</p></div>
      <div class="v-cta-btns">
        <a class="btn v-btn-white btn-lg" href="<?= e($start) ?>"><?= $user ? 'Vào trang học' : 'Đăng ký miễn phí' ?><?= icon('arrow-right') ?></a>
        <?php if (!$user): ?><a class="btn v-btn-ghost btn-lg" href="<?= e(url('login')) ?>">Đăng nhập</a><?php endif; ?>
      </div>
    </div>
  </section>
</main>
<?php site_footer(); echo advisor_widget(); public_end(); ?>
