<?php
/** Trang giới thiệu khóa học (công khai): mô tả, mục lục, học thử, giá, ghi danh / mua, đánh giá */
$user = current_user();
$uid = $user ? (int)$user['id'] : 0;
$id = input_int('id');
$co = row("SELECT co.*, s.name subject_name, s.color subject_color, s.icon subject_icon, g.name grade_name, IF(t.role = 'admin', NULL, t.name) teacher_name, t.avatar_color, t.bio teacher_bio, t.id tid
             FROM courses co LEFT JOIN subjects s ON s.id = co.subject_id LEFT JOIN grades g ON g.id = co.grade_id LEFT JOIN users t ON t.id = co.teacher_id WHERE co.id = ?", [$id]);
$canManage = $user && in_array($user['role'], ['teacher', 'admin'], true) && $co && can_manage_course($user, $co);
if (!$co || (!($co['listed'] && $co['status'] === 'published') && !$canManage)) {
    http_response_code(404); render_error(404, 'Khóa học không tồn tại hoặc chưa mở bán.'); return;
}
$self = url('c', ['id' => $id]);
$price = course_price($co);
$hasAccess = $user && $user['role'] === 'student' && student_can_view_course($uid, $id);
// Khách bấm ghi danh → đăng ký / đăng nhập xong quay lại đây thì ghi danh luôn
if (!is_post() && $user && (int)($_SESSION['enroll_after'] ?? 0) === $id) {
    unset($_SESSION['enroll_after']);
    if ($user['role'] === 'student' && !$hasAccess) {
        if ($price > 0) redirect(url('checkout', ['course' => $id]));
        enroll($uid, $id, 'free');
        flash('success', 'Đã ghi danh! Chúc bạn học tốt.');
        redirect(url('course', ['id' => $id]));
    }
}

if (is_post()) {
    verify_csrf();
    $action = input('action');
    if (!$user) { $_SESSION['after_login'] = '/' . $self; $_SESSION['enroll_after'] = $id; flash('info', 'Tạo tài khoản miễn phí (hoặc đăng nhập) để ghi danh khóa học.'); redirect(url('register')); }
    if ($action === 'enroll') {
        if ($user['role'] !== 'student') { flash('error', 'Chỉ tài khoản học viên mới ghi danh được. Giáo viên dùng nút "Xem trước".'); redirect($self); }
        if ($price > 0) redirect(url('checkout', ['course' => $id]));
        enroll($uid, $id, 'free');
        flash('success', 'Đã ghi danh! Chúc bạn học tốt.');
        redirect(url('course', ['id' => $id]));
    }
    if ($action === 'review' && $hasAccess) {
        $rating = max(1, min(5, input_int('rating')));
        $body = mb_substr(trim((string)($_POST['body'] ?? '')), 0, 1500);
        q('INSERT INTO course_reviews (course_id, user_id, rating, body) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE rating = VALUES(rating), body = VALUES(body), created_at = NOW()', [$id, $uid, $rating, $body]);
        flash('success', 'Cảm ơn bạn đã đánh giá khóa học!');
        redirect($self . '#danh-gia');
    }
    if ($action === 'hide_review' && $canManage) { q('UPDATE course_reviews SET hidden = 1 - hidden WHERE id = ? AND course_id = ?', [input_int('rid'), $id]); redirect($self . '#danh-gia'); }
    redirect($self);
}

$chapters = rows('SELECT * FROM chapters WHERE course_id = ? ORDER BY sort_order, id', [$id]);
$lessons = rows("SELECT l.id, l.chapter_id, l.title, l.type, l.duration_min, l.is_preview, (l.ai_script IS NOT NULL AND l.ai_review <> 'pending') ai, l.content LIKE '%## %' slides,
                         (SELECT COUNT(*) FROM lesson_questions lq WHERE lq.lesson_id = l.id) nq, (SELECT COUNT(*) FROM lesson_questions lq JOIN questions q ON q.id = lq.question_id WHERE lq.lesson_id = l.id AND q.type = 'essay') ness FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id
                  WHERE ch.course_id = ? AND l.status = 'published' ORDER BY ch.sort_order, ch.id, l.sort_order, l.id", [$id]);
$by = [];
foreach ($lessons as $l) $by[$l['chapter_id']][] = $l;
$nQuiz = count(array_filter($lessons, fn($l) => $l['type'] === 'quiz'));
$nAi = count(array_filter($lessons, fn($l) => $l['ai']));
$mins = array_sum(array_column($lessons, 'duration_min'));
$firstPreview = current(array_filter($lessons, fn($l) => $l['is_preview'])) ?: null;
$rating = course_rating($id);
$nStudents = (int)val('SELECT COUNT(*) FROM enrollments WHERE course_id = ?', [$id]);
$reviews = rows('SELECT r.*, u.name, u.avatar_color FROM course_reviews r JOIN users u ON u.id = r.user_id WHERE r.course_id = ?' . ($canManage ? '' : ' AND r.hidden = 0') . ' ORDER BY r.created_at DESC LIMIT 30', [$id]);
$myReview = $hasAccess ? row('SELECT * FROM course_reviews WHERE course_id = ? AND user_id = ?', [$id, $uid]) : null;
$pending = $user ? row("SELECT * FROM orders WHERE user_id = ? AND course_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1", [$uid, $id]) : null;
$related = store_courses('co.id <> ? AND (co.subject_id <=> ? OR co.grade_id <=> ?)', [$id, $co['subject_id'], $co['grade_id']], 'co.subject_id <=> ' . (int)$co['subject_id'] . ' DESC, n_students DESC', 3);
$outcomes = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string)$co['outcomes']))));
$desc = trim((string)$co['description']);
$short = mb_strimwidth(trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('/[#*_>`$\[\]]/', '', preg_split('/\R\s*\R|\R\s*[-*] /u', $desc)[0] ?? '')))), 0, 220, '…');

// ===== Trang bán khóa học dạng landing page dài (học thử, lộ trình, học phí, hỏi đáp, thanh giá dính dưới) =====
$img = fn(string $n) => 'assets/img/home/' . $n . '.webp?v=' . APP_VERSION;
$isFacultyAi = (bool)preg_match('/AI\s*Agent|Trí tuệ nhân tạo|Bồi dưỡng Giảng viên|Bồi dưỡng Giáo viên/iu', ($co['title'] ?? '') . ' ' . ($co['subject_name'] ?? ''));
$g = preg_match('/(?:Toán|lớp)\s*(\d{1,2})/iu', $co['title'] . ' ' . ($co['grade_name'] ?? ''), $mm) ? (int)$mm[1] : null;
$gl = $g ? 'lớp ' . $g : ($isFacultyAi ? 'đại học' : 'THCS');
$examName = $g === 9 ? 'thi vào lớp 10' : ($g === 12 ? 'thi tốt nghiệp THPT' : '');
$isExam = $examName !== '';
$bank = course_exam_bank($id);
$bankN = array_sum(array_map('count', $bank));
$bankQ = $bankN ? (int)val("SELECT COUNT(*) FROM exam_questions eq JOIN exams ex ON ex.id = eq.exam_id WHERE ex.course_id = ? AND ex.status = 'published' AND ex.cat IS NOT NULL", [$id]) : 0;
$listP = sell_on() ? (int)($co['price'] ?? 0) : 0;
$save = $price > 0 && $listP > $price ? $listP - $price : 0;
$nQ = (int)val('SELECT COUNT(DISTINCT lq.question_id) FROM lesson_questions lq JOIN lessons l ON l.id = lq.lesson_id JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = ?', [$id]);
$hasPlacement = (bool)val("SELECT COUNT(*) FROM placement_tests WHERE status = 'published'");
$phone = trim((string)setting('contact_phone'));
$zalo = $phone ? 'https://zalo.me/' . preg_replace('/\D/', '', $phone) : null;
$durTxt = $mins ? ($mins >= 60 ? floor($mins / 60) . ' giờ' . ($mins % 60 ? ' ' . $mins % 60 . ' phút' : '') : $mins . ' phút') : null;
if (!$outcomes) $outcomes = [
    'Nắm chắc kiến thức trọng tâm Toán ' . ($g ?: '') . ' theo chương trình GDPT 2018, từ định nghĩa đến cách trình bày bài.',
    'Giải được các dạng bài từ Nhận biết, Thông hiểu đến Vận dụng và Vận dụng cao.',
    'Biết tự phát hiện chỗ hổng kiến thức nhờ báo cáo sau mỗi bài kiểm tra.',
    'Hình thành thói quen học đều mỗi ngày với lộ trình vừa sức.',
];
// CTA chính theo trạng thái người xem
$cta = function (string $cls = 'btn-lg') use ($hasAccess, $canManage, $price, $pending, $self, $id) {
    if ($hasAccess) return '<a class="btn lp-btn ' . $cls . '" href="' . e(url('course', ['id' => $id])) . '">' . icon('play-solid') . 'Vào học ngay</a>';
    if ($canManage) return '<a class="btn lp-btn ' . $cls . '" href="' . e(url('course', ['id' => $id])) . '">' . icon('eye') . 'Xem trước như học viên</a>';
    return '<form method="post" action="' . e($self) . '" class="lp-cta-form">' . csrf_field() . '<input type="hidden" name="action" value="enroll"><button class="btn lp-btn ' . $cls . '" type="submit">'
        . ($price > 0 ? icon('cart') . ($pending ? 'Tiếp tục thanh toán' : 'Đăng ký ngay') : icon('play-solid') . 'Đăng ký học miễn phí') . '</button></form>';
};
public_start($co['title'], 'store lpage');
site_header('catalog');
?>
<main class="lp">
  <!-- ===== HERO ===== -->
  <section class="lp-hero">
    <div class="v-aurora" aria-hidden="true"><i class="a1"></i><i class="a2"></i><i class="a4"></i></div>
    <div class="v-grid" aria-hidden="true"></div>
    <div class="wrap lp-hero-grid">
      <div>
        <nav class="small cp-crumbs"><a href="<?= e(url('catalog')) ?>">Khóa học</a> › <span><?= e($co['title']) ?></span></nav>
        <?php if (!$co['listed'] || $co['status'] !== 'published'): ?><span class="badge b-amber"><?= icon('eye') ?>Chưa mở bán · chỉ bạn thấy trang này</span><?php endif; ?>
        <span class="lp-kicker"><?= icon('sparkle') ?><?= $isFacultyAi ? 'Bồi dưỡng Giảng viên Đại học · Luật AI 134 & Thông tư 49/2026' : 'Học tập thích ứng · Toán ' . ($g ?: '') . ' · GDPT 2018' ?></span>
        <h1><?= e($co['title']) ?></h1>
        <p class="lp-quote"><?= $isFacultyAi ? '“AI Agent làm thay việc lặp lại, để giảng viên đại học dành trọn thời gian cho điều chỉ con người làm được.”' : '“Mỗi em một lộ trình riêng: làm bài test đầu vào, vào đúng lớp, luyện đề vừa sức và tiến bộ thấy rõ sau từng chương.”' ?></p>
        <ul class="lp-ticks">
          <?php if ($isFacultyAi): ?>
            <li><?= icon('check') ?>Trọn bộ 80 slide gốc 2 chuyên đề (AI Agent & Đánh giá thông minh) có giọng đọc tiếng Việt</li>
            <li><?= icon('check') ?>Thực hành cầm tay chỉ việc: Zapier Agents (40 SV), Manus AI, Kỹ năng Gemini, NotebookLM, Mistral Vibe</li>
            <li><?= icon('check') ?>Nộp sản phẩm thực hành (Prompt, Rubric, ảnh chụp) trực tiếp — AI chấm & phản hồi ngay</li>
          <?php else: ?>
            <li><?= icon('check') ?>Bài kiểm tra đầu vào xếp lớp Yếu – Trung bình – Khá – Giỏi</li>
            <li><?= icon('check') ?>Đề luyện tập theo 4 mức nhận thức, luôn đi từ dễ đến khó</li>
            <li><?= icon('check') ?>Thầy AI gợi ý từng bước, báo cáo học tập gửi phụ huynh</li>
          <?php endif; ?>
        </ul>
        <div class="lp-actions">
          <a class="btn lp-btn btn-lg" href="#hoc-phi"><?= icon('cart') ?><?= $hasAccess ? 'Vào học' : ($price > 0 ? 'Xem học phí & đăng ký' : 'Đăng ký học miễn phí') ?></a>
          <?php if ($firstPreview): ?><a class="btn lp-btn-line btn-lg" href="<?= e(url('preview', ['id' => $firstPreview['id']])) ?>"><?= icon('play') ?>Học thử miễn phí</a><?php endif; ?>
        </div>
        <div class="lp-facts">
          <?php if ($rating['n']): ?><span><?= stars($rating['avg']) ?> <b><?= $rating['avg'] ?></b> (<?= $rating['n'] ?> đánh giá)</span><?php endif; ?>
          <?php if ($nStudents >= 20): ?><span><?= icon('users') ?><?= num($nStudents) ?> học viên</span><?php endif; ?>
          <span><?= icon('monitor') ?>Học trên điện thoại & máy tính</span>
        </div>
      </div>
      <div class="lp-hero-art">
        <a class="lp-video" href="<?= e($firstPreview ? url('preview', ['id' => $firstPreview['id']]) : '#lo-trinh') ?>">
          <img src="<?= e($isFacultyAi && ($cov = course_cover_src($co)) ? $cov : $img('online')) ?>" alt="<?= e($co['title']) ?>" width="892" height="637" fetchpriority="high">
          <span class="lp-play"><?= icon('play-solid') ?></span>
          <span class="lp-video-cap"><?= $firstPreview ? 'Học thử: ' . e($firstPreview['title']) : 'Xem lộ trình khóa học' ?></span>
        </a>
        <div class="lp-float f1"><span class="v-fic g1"><?= icon('target') ?></span><div><b><?= $isFacultyAi ? 'Thực hành thật' : 'Test đầu vào' ?></b><small><?= $isFacultyAi ? 'AI chấm ngay theo Rubric' : 'Xếp lớp ngay khi nộp' ?></small></div></div>
        <div class="lp-float f2"><span class="v-fic g3"><?= icon('medal') ?></span><div><b><?= $isFacultyAi ? 'Chứng nhận QR' : 'Giấy khen QR' ?></b><small>Khi hoàn thành khóa</small></div></div>
      </div>
    </div>
  </section>

  <!-- ===== SỐ LIỆU THẬT CỦA KHÓA ===== -->
  <section class="wrap">
    <div class="lp-stats">
      <div><b><?= count($chapters) ?></b><span><?= $isFacultyAi ? 'chuyên đề trọng tâm' : 'chương theo SGK' ?></span></div>
      <div><b><?= count($lessons) ?></b><span><?= $isFacultyAi ? 'bài giảng & thực hành' : 'bài học & bài kiểm tra' ?></span></div>
      <div><b><?= ($nQ + $bankQ) ? num($nQ + $bankQ) : '—' ?></b><span><?= $isFacultyAi ? 'câu hỏi & bài thực hành' : 'câu hỏi chia 4 mức' ?></span></div>
      <div><b>4</b><span><?= $isFacultyAi ? 'bài thực hành AI chấm' : 'lớp cấp độ thích ứng' ?></span></div>
    </div>
  </section>

  <!-- ===== VÌ SAO NÊN HỌC NGAY ===== -->
  <section class="wrap lp-sec">
    <div class="lp-why">
      <div>
        <?php if ($isFacultyAi): ?>
          <span class="lp-kicker"><?= icon('zap') ?>Vì sao giảng viên đại học nên bắt đầu ngay</span>
          <h2>Tại sao Thầy/Cô nên làm chủ <span class="v-grad">AI Agent & Đánh giá thông minh</span> ngay hôm nay?</h2>
          <p>Lớp đông 60–120 sinh viên, nhiều học phần song song khiến khối lượng việc lặp lại (trả lời câu hỏi trùng lặp, nhắc hạn, chấm tự luận, tổng hợp bảng điểm) đang chiếm tới 60–70% quỹ thời gian của giảng viên đại học.</p>
          <p>Khóa bồi dưỡng này đi thẳng vào thực hành bằng các công cụ miễn phí, không cần lập trình — bám sát Luật Trí tuệ nhân tạo số 134/2025/QH15 và Thông tư 49/2026/TT-BGDĐT — giúp Thầy/Cô tự tạo trợ lý làm việc tự động, chuẩn hóa Rubric và bảo vệ liêm chính học thuật.</p>
        <?php else: ?>
          <span class="lp-kicker"><?= icon('zap') ?>Vì sao nên bắt đầu từ bây giờ</span>
          <h2>Tại sao em nên học <span class="v-grad">Toán <?= $g ?: '' ?> thích ứng</span> ngay hôm nay?</h2>
          <p>Trên lớp, cả lớp cùng làm một đề: bạn giỏi thấy chán, bạn còn yếu thấy nản, và những lỗ hổng nhỏ cứ thế tích lại qua từng chương. <?= $isExam ? 'Năm lớp ' . $g . ' lại là năm ôn ' . $examName . ', kiến thức các chương nối tiếp nhau rất chặt; hổng một chương là khó theo các chương sau.' : 'Kiến thức Toán nối tiếp nhau rất chặt; hổng một chương là khó theo các chương sau.' ?></p>
          <p>Khóa học này làm ngược lại: hệ thống kiểm tra trình độ của em trước, rồi giao đúng phần em cần, ở đúng mức em làm được, và nâng dần độ khó khi em tiến bộ.</p>
        <?php endif; ?>
      </div>
      <div class="lp-why-list">
        <?php foreach ($isFacultyAi ? [
            ['clock', 'Quá tải việc lặp lại & chấm hàng trăm bài tự luận', 'Tự động hóa nhắc hạn, theo dõi lớp 40+ sinh viên, gợi ý chấm & khoanh lỗi bài viết tay theo Rubric rõ ràng.'],
            ['layers', 'Đã biết dùng Chatbot nhưng chưa tạo được AI Agent', 'Thực hành cầm tay chỉ việc từng bước trên Zapier Agents, Manus AI, Kỹ năng Gemini, Gemini Notebook và Mistral Vibe.'],
            ['alert', 'Lo ngại ảo giác AI, lộ dữ liệu & gian lận học thuật', 'Nắm chắc khung pháp lý Việt Nam, phân quyền 3 tầng Con người duyệt và thiết kế đánh giá quá trình chống gian lận.'],
        ] : [
            ['alert', 'Học dàn trải, không biết mình yếu chỗ nào', 'Mỗi bài kiểm tra cho biết em đúng bao nhiêu câu ở từng mức Nhận biết – Thông hiểu – Vận dụng – Vận dụng cao.'],
            ['layers', 'Đề quá dễ hoặc quá khó', 'Đề của mỗi lớp cấp độ rút câu theo tỉ lệ riêng, sắp từ dễ đến khó.'],
            ['clock', 'Không có người kèm khi tự học', 'Thầy AI gợi ý từng bước khi em làm sai, giảng lại theo cách khác.'],
        ] as [$ic, $t, $d]): ?>
          <div class="lp-why-i"><span class="v-fic g2"><?= icon($ic) ?></span><div><b><?= e($t) ?></b><p><?= e($d) ?></p></div></div>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <!-- ===== PHÙ HỢP VỚI AI ===== -->
  <section class="lp-band">
    <div class="wrap lp-sec">
      <div class="lp-head"><span class="lp-kicker"><?= icon('users') ?>Đối tượng</span><h2>Khóa học phù hợp với ai?</h2><p><?= $isFacultyAi ? 'Khóa bồi dưỡng được thiết kế thực tiễn dành riêng cho đội ngũ giáo dục đại học:' : 'Khóa học rất phù hợp nếu em hoặc con của bạn đang gặp một trong những trường hợp sau:' ?></p></div>
      <div class="lp-who">
        <?php foreach ($isFacultyAi ? [
            'Giảng viên đại học muốn tự tạo Trợ giảng học phần & Agent theo dõi lớp không cần biết lập trình.',
            'Giảng viên dạy lớp đông muốn rút ngắn thời gian chấm tự luận, viết Rubric chuẩn và phản hồi cá nhân hóa.',
            'Cố vấn học tập, Trợ giảng cần công cụ cảnh báo sớm sinh viên vắng học, nộp thiếu bài, điểm giảm.',
            'Cán bộ quản lý đào tạo, Trưởng bộ môn muốn xây dựng quy tắc ứng xử AI theo Thông tư 49/2026/TT-BGDĐT.',
            'Nghiên cứu sinh, giảng viên nghiên cứu muốn dùng AI lập ma trận tổng quan tài liệu (Literature Matrix) bài bản.',
            'Người dạy muốn thực hành trực tiếp trên dữ liệu mẫu 40 sinh viên và được hệ thống chấm phản hồi ngay.',
        ] : [
            'Học sinh ' . $gl . ' bị hổng kiến thức lớp dưới, học trên lớp không theo kịp.',
            'Học sinh khá, giỏi muốn luyện thêm câu vận dụng, vận dụng cao' . ($isExam ? ' để ôn ' . $examName . '.' : '.'),
            'Em muốn tự học ở nhà nhưng cần lộ trình rõ ràng và người gợi ý khi vướng.',
            'Phụ huynh bận rộn, muốn biết con học đến đâu, mạnh yếu chỗ nào qua báo cáo.',
            'Em hay học dồn, cần nhịp học đều mỗi tuần với bài vừa sức.',
            'Em muốn có giấy khen ghi nhận nỗ lực khi hoàn thành khóa học.',
        ] as $i => $t): ?>
          <div class="lp-who-i"><span><?= icon('check') ?></span><p><?= e($t) ?></p></div>
        <?php endforeach; ?>
      </div>
      <?php if ($co['audience']): ?><p class="lp-note"><?= icon('info') ?><?= e($co['audience']) ?></p><?php endif; ?>
    </div>
  </section>

  <!-- ===== TRƯỚC – SAU ===== -->
  <section class="wrap lp-sec">
    <div class="lp-head"><span class="lp-kicker"><?= icon('activity') ?>Thay đổi sau khóa học</span><h2><?= $isFacultyAi ? 'Công việc giảng dạy thay đổi thế nào <span class="v-grad">sau khóa bồi dưỡng?</span>' : 'Em sẽ khác thế nào <span class="v-grad">sau khóa học?</span>' ?></h2></div>
    <div class="lp-ba">
      <?php foreach ($isFacultyAi ? [
          ['Theo dõi lớp', 'Dò thủ công bảng điểm 40–100 sinh viên, gửi từng email nhắc nhở mất hàng giờ.', 'Zapier Agent tự đọc Google Sheet mỗi sáng thứ Hai 7:00, phân loại nhắc/khen, ghi lịch sử và gửi báo cáo tuần.'],
          ['Chấm & Phản hồi', 'Chấm đến bài thứ 120 mệt mỏi, chỉ ghi điểm số chung chung, sinh viên không biết sửa gì.', 'Rubric tường minh + AI gợi ý điểm, khoanh lỗi trực tiếp bài viết tay, phản hồi 4 bước; giảng viên duyệt cuối.'],
          ['Soạn giảng & Đề', 'Mất nhiều ngày thiết kế đề cương chuẩn Bloom và ngân hàng câu hỏi phân hóa 4 mức.', 'Manus AI & Kỹ năng Gemini hỗ trợ phác thảo đề cương, Active Learning, ma trận 20 câu MCQ chỉ trong vài phút.'],
          ['Quản lý học vụ', 'Liên tục trả lời lặp lại các câu hỏi về quy chế đào tạo, lịch nộp bài, cải thiện điểm.', 'Gemini Notebook bám nguồn 100% văn bản quy chế, tự động trả lời sinh viên kèm số trích dẫn chính xác.'],
      ] : [
          ['Làm bài', 'Gặp câu lạ là bỏ trống, không biết bắt đầu từ đâu.', 'Biết nhận dạng bài và đi theo các bước giải đã luyện ở từng mức độ.'],
          ['Ôn tập', 'Ôn lại toàn bộ sách, mất thời gian mà không biết mình yếu gì.', 'Ôn đúng chương còn yếu nhờ báo cáo theo 4 mức nhận thức.'],
          ['Nhịp học', 'Học dồn trước ngày kiểm tra, dễ quên.', 'Học 3 – 4 buổi ngắn mỗi tuần, có bài luyện tập tự động giao hằng tuần.'],
          ['Phụ huynh', 'Không biết con học đến đâu.', 'Nhận báo cáo học tập cá nhân có biểu đồ, nhận xét và khuyến nghị cụ thể.'],
      ] as [$k, $b, $a]): ?>
        <div class="lp-ba-row"><b class="lp-ba-k"><?= e($k) ?></b><div class="lp-before"><small>Trước</small><p><?= e($b) ?></p></div><span class="lp-arrow"><?= icon('arrow-right') ?></span><div class="lp-after"><small>Sau</small><p><?= e($a) ?></p></div></div>
      <?php endforeach; ?>
    </div>
  </section>

  <!-- ===== KHÁC BIỆT ===== -->
  <section class="wrap lp-sec">
    <div class="lp-head"><span class="lp-kicker"><?= icon('star') ?>Điểm khác biệt</span><h2>Điểm khác biệt cốt lõi của khóa học</h2></div>
    <div class="lp-diff">
      <?php foreach ($isFacultyAi ? [
          ['target', 'g1', '100% không cần lập trình', 'Sử dụng toàn bộ công cụ miễn phí (Zapier Agents, Kỹ năng Gemini, Gemini Notebook, Mistral Vibe, Manus AI).'],
          ['layers', 'g2', 'Dữ liệu & hình chụp thực tế', 'Tặng kèm tệp Excel lớp 40 sinh viên, sổ tay Word/PDF và 109 slide/hình chụp từng bước thực hành thật.'],
          ['bot', 'g3', 'Thực hành có AI tự chấm ngay', 'Nộp Prompt, Rubric hoặc ảnh chụp màn hình sản phẩm trực tiếp trên web để AI chấm theo Rubric và góp ý chi tiết.'],
          ['chart', 'g4', 'Chuẩn pháp lý & học thuật', 'Cập nhật Luật AI 134/2025/QH15, Thông tư 49/2026/TT-BGDĐT và chuẩn mực liêm chính học thuật UNESCO.'],
      ] : [
          ['target', 'g1', 'Kiểm tra đầu vào, tự xếp lớp', 'Làm đủ ' . ($hasPlacement ? '20 câu' : 'các câu') . ', biết ngay đúng bao nhiêu câu và được xếp vào lớp Yếu, Trung bình, Khá hoặc Giỏi.'],
          ['layers', 'g2', 'Đề vừa sức theo 4 mức', 'Mỗi lớp có ma trận câu hỏi riêng. Làm tốt 3 bài liền từ 85% được lên lớp, chưa tốt thì củng cố.'],
          ['bot', 'g3', 'Thầy AI kèm từng bước', 'Không đưa đáp án ngay mà gợi ý, hỏi lại, giảng theo cách khác cho đến khi em hiểu.'],
          ['chart', 'g4', 'Báo cáo cho phụ huynh', 'Biểu đồ điểm, thời gian học, 10 hành vi học tập, điểm mạnh – yếu và khuyến nghị cho từng em.'],
      ] as [$ic, $gc, $t, $d]): ?>
        <div class="lp-diff-i"><span class="v-fic lg <?= $gc ?>"><?= icon($ic) ?></span><h3><?= e($t) ?></h3><p><?= e($d) ?></p></div>
      <?php endforeach; ?>
    </div>
  </section>

  <!-- ===== LỘ TRÌNH ===== -->
  <section class="lp-band" id="lo-trinh">
    <div class="wrap lp-sec">
      <div class="lp-head"><span class="lp-kicker"><?= icon('book-open') ?>Nội dung</span><h2>Lộ trình khóa học</h2>
        <p><b><?= count($chapters) ?> chương · <?= count($lessons) ?> bài</b><?= $durTxt ? ' · ' . $durTxt . ' học' : '' ?><?= $nQuiz ? ' · ' . $nQuiz . ' bài kiểm tra chấm tự động' : '' ?><?= $bankN ? ' · <a href="#kho-de">' . $bankN . ' đề trong kho đề</a>' : '' ?></p></div>
      <?php if ($firstPreview): ?><a class="lp-trial" href="<?= e(url('preview', ['id' => $firstPreview['id']])) ?>"><span class="lp-play sm"><?= icon('play-solid') ?></span><div><small>Học thử miễn phí</small><b><?= e($firstPreview['title']) ?></b></div><?= icon('arrow-right') ?></a><?php endif; ?>
      <div class="cp-curr lp-curr">
        <?php $n = 0; foreach ($chapters as $ch): if (empty($by[$ch['id']])) continue; $n++; ?>
          <details class="cp-ch"<?= $n <= 2 ? ' open' : '' ?>>
            <summary><span class="lp-chn"><?= $n ?></span><b class="grow"><?= e($ch['title']) ?></b><span class="small muted"><?= count($by[$ch['id']]) ?> bài</span><?= icon('chevron-down', 'chev') ?></summary>
            <?php foreach ($by[$ch['id']] as $l): ?>
              <div class="cp-ls">
                <span class="type t-<?= e($l['type']) ?>"><?= icon(lesson_type_icon($l['type'])) ?></span>
                <span class="grow"><?= e($l['title']) ?><?= quiz_chips($l) ?><?php if ($l['ai']): ?> <span class="ai-mini" title="Có thầy AI dạy từng bước"><?= icon('sparkle') ?>Thầy AI</span><?php endif; ?></span>
                <?php if ($l['is_preview'] && $l['type'] !== 'quiz'): ?><a class="badge b-green" href="<?= e(url('preview', ['id' => $l['id']])) ?>"><?= icon('play') ?>Học thử</a><?php endif; ?>
                <span class="small muted"><?= $l['type'] === 'quiz' ? 'Kiểm tra' : ($l['duration_min'] ? (int)$l['duration_min'] . ' phút' : '') ?></span>
              </div>
            <?php endforeach; ?>
          </details>
        <?php endforeach; ?>
        <?php if (!$lessons): ?><div class="card"><?= empty_state('book-open', 'Nội dung đang được cập nhật') ?></div><?php endif; ?>
      </div>
    </div>
  </section>

  <?php if ($bankN): ?>
  <!-- ===== KHO ĐỀ ===== -->
  <section class="wrap lp-sec" id="kho-de">
    <div class="lp-head"><span class="lp-kicker"><?= icon('clipboard') ?>Kho đề</span><h2>Kho đề theo chương trình học</h2>
      <p><b><?= $bankN ?> đề · <?= num($bankQ) ?> câu hỏi</b> chấm điểm ngay, có lời giải từng câu. Mỗi loại đề có một đề <b>làm thử miễn phí</b>.</p></div>
    <div class="lp-bank">
      <?php foreach ($bank as $c => $lst): $free = array_values(array_filter($lst, fn($x) => !empty($x['free']))); ?>
        <div class="lp-bank-i">
          <span class="v-fic g<?= ['tx' => 1, 'gk1' => 2, 'ck1' => 3, 'gk2' => 2, 'ck2' => 3, 'thi' => 1][$c] ?>"><?= icon(EXAM_CAT_ICONS[$c]) ?></span>
          <div class="grow"><b><?= e(exam_cat_label($c, $co['grade_name'])) ?></b><small><?= count($lst) ?> đề · <?= (int)array_sum(array_column($lst, 'qn')) ?> câu<?= (int)$lst[0]['time_limit_min'] ? ' · ' . (int)$lst[0]['time_limit_min'] . ' phút/đề' : '' ?></small>
            <?php if ($free): ?><a class="lp-bank-try" href="<?= e(url('exam', ['id' => $free[0]['id']])) ?>"><?= icon('play') ?>Làm thử: <?= e($free[0]['title']) ?></a><?php endif; ?></div>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <!-- ===== SAU KHÓA HỌC + QUYỀN LỢI ===== -->
  <section class="wrap lp-sec">
    <div class="lp-two">
      <div class="lp-out">
        <span class="lp-kicker"><?= icon('check-circle') ?>Kết quả</span>
        <h2><?= $isFacultyAi ? 'Sau khóa bồi dưỡng, Thầy/Cô sẽ' : 'Sau khóa học, em sẽ' ?></h2>
        <ul><?php foreach ($outcomes as $o): ?><li><?= icon('check') ?><span><?= e($o) ?></span></li><?php endforeach; ?></ul>
      </div>
      <div class="lp-perks">
        <span class="lp-kicker"><?= icon('heart') ?>Quyền lợi</span>
        <h2>Quyền lợi khi tham gia khóa học</h2>
        <div class="lp-perk-grid">
          <?php foreach ($isFacultyAi ? [
              ['monitor', 'Học linh hoạt mọi lúc', 'Video slide 16:9 có sẵn giọng đọc'],
              ['book-open', 'Tài liệu & dữ liệu mẫu', 'Excel 40 SV, sổ tay Word & PDF'],
              ['bot', 'AI chấm thực hành ngay', 'Chấm Prompt, Rubric & ảnh chụp'],
              ['clipboard', 'Kho đề & bài thu hoạch', 'Đánh giá theo từng chuyên đề'],
              ['target', 'Khảo sát năng lực đầu vào', 'Tự động xếp nhóm phù hợp'],
              ['medal', 'Chứng nhận có mã QR', 'In A4, xác thực trực tuyến'],
          ] : [
              ['monitor', 'Học online chủ động', 'Điện thoại, máy tính, mọi lúc'],
              ['target', 'Test đầu vào miễn phí', 'Biết trình độ, vào đúng lớp'],
              ['bot', 'Thầy AI 24/7', 'Gợi ý từng bước khi vướng'],
              ['clipboard', 'Luyện tập hằng tuần', 'Hệ thống tự giao bài vừa sức'],
              ['chart', 'Báo cáo phụ huynh', 'Biểu đồ, nhận xét, khuyến nghị'],
              ['medal', 'Giấy khen có mã QR', 'In A4, xác thực trực tuyến'],
          ] as [$ic, $t, $d]): ?>
            <div class="lp-perk"><?= icon($ic) ?><div><b><?= e($t) ?></b><small><?= e($d) ?></small></div></div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
  </section>

  <!-- ===== HỌC PHÍ ===== -->
  <section class="lp-price-sec" id="hoc-phi">
    <div class="wrap lp-sec">
      <div class="lp-head light"><h2><?= $isFacultyAi ? 'Đăng ký tham gia khóa bồi dưỡng' : 'Học phí trọn bộ khóa học' ?></h2><p><?= $isFacultyAi ? 'Một lần đăng ký, truy cập trọn bộ 4 chuyên đề, tài liệu thực hành và hệ thống AI chấm bài' : 'Một lần đăng ký, học trọn chương trình và mọi tính năng thích ứng' ?></p></div>
      <div class="lp-price-card">
        <div class="lp-price-l">
          <h3><?= e($co['title']) ?></h3>
          <ul class="lp-incl">
            <li><?= icon('book-open') ?><span>Trọn bộ <b><?= count($lessons) ?> bài</b> trong <?= count($chapters) ?> <?= $isFacultyAi ? 'chuyên đề' : 'chương' ?><?= $durTxt ? ' (' . $durTxt . ')' : '' ?></span></li>
            <?php if ($hasPlacement): ?><li><?= icon('target') ?><span><?= $isFacultyAi ? 'Bài khảo sát năng lực ứng dụng AI đầu vào' : 'Bài kiểm tra đầu vào và xếp lớp cấp độ' ?></span></li><?php endif; ?>
            <?php if ($nQuiz): ?><li><?= icon('clipboard') ?><span><b><?= $nQuiz ?></b> <?= $isFacultyAi ? 'bài luyện tập & thực hành nộp sản phẩm (AI chấm tự động)' : 'bài kiểm tra chương chấm tự động, kèm lời giải' ?></span></li><?php endif; ?>
            <?php if ($bankN): ?><li><?= icon('award') ?><span>Kho <b><?= $bankN ?></b> <?= $isFacultyAi ? 'đề đánh giá chuyên đề & bài thu hoạch cuối khóa' : 'đề: thường xuyên, giữa kì, cuối kì' . ($isExam ? ', luyện ' . e($examName) : '') ?></span></li><?php endif; ?>
            <li><?= icon('layers') ?><span><?= $isFacultyAi ? 'Tải sẵn dữ liệu mẫu lớp 40 SV, sổ tay Word/PDF & bộ Prompt chuẩn' : 'Bài luyện tập hằng tuần theo lớp cấp độ' ?></span></li>
            <li><?= icon('bot') ?><span><?= $isFacultyAi ? 'AI chấm tự luận & ảnh chụp màn hình sản phẩm theo Rubric thang 10' : 'Thầy AI gợi ý từng bước' . ($nAi ? ' ở ' . $nAi . ' bài' : '') ?></span></li>
            <li><?= icon('chart') ?><span><?= $isFacultyAi ? 'Thống kê tiến độ & báo cáo năng lực số cá nhân' : 'Báo cáo học tập cá nhân cho phụ huynh' ?></span></li>
            <li><?= icon('medal') ?><span><?= $isFacultyAi ? 'Chứng nhận hoàn thành có mã QR xác thực' : 'Giấy khen có mã QR khi hoàn thành' ?></span></li>
            <li><?= icon('clock') ?><span><?= (int)$co['access_days'] ? 'Học trong ' . (int)$co['access_days'] . ' ngày' : 'Học không giới hạn số lần xem lại' ?></span></li>
          </ul>
        </div>
        <div class="lp-price-r">
          <?php if ($hasAccess): ?>
            <span class="badge b-green"><?= icon('check') ?>Bạn đã ghi danh khóa học này</span>
          <?php else: ?>
            <small>Học phí</small>
            <?php if ($price > 0): ?>
              <?php if ($save): ?><s><?= money($listP) ?></s><?php endif; ?>
              <b class="lp-amount"><?= money($price) ?></b>
              <?php if ($save): ?><span class="lp-save">Tiết kiệm <?= money($save) ?></span><?php endif; ?>
            <?php else: ?>
              <b class="lp-amount">Miễn phí</b><span class="lp-save">Đăng ký là học được ngay</span>
            <?php endif; ?>
          <?php endif; ?>
          <?= $cta('btn-lg btn-block') ?>
          <?php if ($firstPreview && !$hasAccess): ?><a class="btn lp-btn-line btn-block" href="<?= e(url('preview', ['id' => $firstPreview['id']])) ?>"><?= icon('play') ?>Học thử trước</a><?php endif; ?>
          <p class="lp-pay"><?= $price > 0 ? icon('lock') . 'Thanh toán chuyển khoản VietQR, hệ thống tự mở khóa học khi nhận tiền.' : icon('lock') . 'Đăng nhập bằng Google hoặc email để bắt đầu.' ?></p>
          <?php if ($user && $user['role'] !== 'student' && !$canManage): ?><p class="small muted">Bạn đang dùng tài khoản <?= e(role_label($user['role'])) ?>. Học viên mới đăng ký được.</p><?php endif; ?>
          <?php if ($canManage): ?><a class="btn btn-outline btn-block btn-sm" href="<?= e(url('t_course', ['id' => $id])) ?>"><?= icon('edit') ?>Sửa khóa học & giá bán</a><?php endif; ?>
        </div>
      </div>
    </div>
  </section>

  <!-- ===== ĐÁNH GIÁ (chỉ đánh giá thật của học viên) ===== -->
  <?php if ($reviews || $hasAccess): ?>
  <section class="wrap lp-sec" id="danh-gia">
    <div class="lp-head"><span class="lp-kicker"><?= icon('star') ?>Đánh giá</span><h2>Đánh giá của học viên</h2><?php if ($rating['n']): ?><p><?= stars($rating['avg']) ?> <b><?= $rating['avg'] ?>/5</b> dựa trên <?= $rating['n'] ?> đánh giá</p><?php endif; ?></div>
    <?php if ($hasAccess): ?>
      <form method="post" class="card card-pad review-form" action="<?= e($self) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="review">
        <b><?= $myReview ? 'Sửa đánh giá của bạn' : 'Bạn thấy khóa học thế nào?' ?></b>
        <div class="star-input" role="radiogroup" aria-label="Số sao"><?php for ($i = 5; $i >= 1; $i--): ?><input type="radio" id="st<?= $i ?>" name="rating" value="<?= $i ?>"<?= (int)($myReview['rating'] ?? 5) === $i ? ' checked' : '' ?>><label for="st<?= $i ?>" title="<?= $i ?> sao">★</label><?php endfor; ?></div>
        <textarea name="body" rows="2" maxlength="1500" placeholder="Chia sẻ cảm nhận của bạn (không bắt buộc)"><?= e($myReview['body'] ?? '') ?></textarea>
        <div><button class="btn btn-primary btn-sm" type="submit">Gửi đánh giá</button></div>
      </form>
    <?php endif; ?>
    <div class="reviews lp-reviews mt-2">
      <?php foreach ($reviews as $r): ?>
        <div class="card card-pad review<?= $r['hidden'] ? ' is-hidden' : '' ?>">
          <div class="row"><?= avatar($r, 'sm') ?><b><?= e($r['name']) ?></b><?= stars((float)$r['rating']) ?><span class="small muted"><?= e(time_ago($r['created_at'])) ?></span>
            <?php if ($canManage): ?><form method="post" action="<?= e($self) ?>" class="ml-auto"><?= csrf_field() ?><input type="hidden" name="action" value="hide_review"><input type="hidden" name="rid" value="<?= (int)$r['id'] ?>"><button class="btn btn-ghost btn-xs" type="submit"><?= $r['hidden'] ? 'Hiện lại' : 'Ẩn' ?></button></form><?php endif; ?></div>
          <?php if ($r['body']): ?><p class="mt-1"><?= nl2br(e($r['body'])) ?></p><?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <!-- ===== GIÁO VIÊN ===== -->
  <?php if ($co['teacher_name']): ?>
  <section class="wrap lp-sec">
    <div class="lp-teacher">
      <?= avatar(['name' => $co['teacher_name'], 'avatar_color' => $co['avatar_color']], 'xl') ?>
      <div><span class="lp-kicker"><?= icon('user') ?>Giáo viên đồng hành</span><h2><?= e($co['teacher_name']) ?></h2><?php if (!empty($co['teacher_bio'])): ?><p><?= e($co['teacher_bio']) ?></p><?php endif; ?></div>
    </div>
  </section>
  <?php endif; ?>

  <!-- ===== HỎI ĐÁP ===== -->
  <section class="wrap lp-sec" id="hoi-dap">
    <div class="lp-head"><span class="lp-kicker"><?= icon('message') ?>Hỏi đáp</span><h2>Câu hỏi thường gặp</h2></div>
    <div class="lp-faq">
      <?php foreach ($isFacultyAi ? [
          ['Giảng viên không biết lập trình (khối Kinh tế, Xã hội, Y dược...) có học và làm được không?', 'Hoàn toàn được. 100% bài thực hành trong khóa (Zapier Agents, Kỹ năng Gemini, Gemini Notebook, Mistral Vibe, Manus AI) đều thao tác bằng mô tả tiếng Việt tự nhiên, không cần viết một dòng code nào.'],
          ['Các công cụ thực hành trong khóa có mất phí không?', 'Tất cả công cụ cốt lõi đều dùng tốt trên gói miễn phí (Zapier Free 400 lượt/tháng, Gemini, Gemini Notebook, Mistral Vibe Free). Chỉ cần tài khoản Google và trình duyệt Chrome.'],
          ['Thực hành nộp sản phẩm trên hệ thống hoạt động như thế nào?', 'Cuối mỗi chuyên đề có bài Thực hành nộp sản phẩm: Thầy/Cô gõ trực tiếp Prompt, Rubric hoặc tải ảnh chụp màn hình kết quả thực hành lên web. Hệ thống AI sẽ chấm ngay theo Rubric thang 10 điểm và góp ý chi tiết từng tiêu chí.'],
          ['Tệp dữ liệu mẫu lớp 40 sinh viên có làm phiền sinh viên thật khi chạy thử không?', 'Không. Tệp mẫu là 40 sinh viên giả và có hướng dẫn mẹo đổi sang định dạng tenban+sv01@gmail.com để toàn bộ email chạy thử đổ về đúng hộp thư của Thầy/Cô, an toàn tuyệt đối.'],
          ['Khóa học có cập nhật quy định pháp lý mới tại Việt Nam không?', 'Có. Nội dung bám sát Luật Trí tuệ nhân tạo số 134/2025/QH15 (hiệu lực 01/3/2026), Thông tư 49/2026/TT-BGDĐT (hiệu lực 15/8/2026) và Khung năng lực AI của UNESCO (2024).'],
          ['Hoàn thành khóa bồi dưỡng có giấy chứng nhận không?', 'Khi hoàn thành đủ tiến độ và đạt yêu cầu các bài thực hành, hệ thống tự động cấp chứng nhận hoàn thành có mã QR xác thực trực tuyến và hỗ trợ in A4.'],
      ] : [
          ['Em bị hổng kiến thức lớp dưới thì có học được không?', 'Được. Bài kiểm tra đầu vào sẽ xếp em vào lớp phù hợp; lớp Yếu có nhiều câu Nhận biết và Thông hiểu để củng cố nền trước, rồi mới tăng dần độ khó.'],
          ['Học trên thiết bị gì? Có cần cài phần mềm không?', 'Chỉ cần điện thoại hoặc máy tính có mạng và trình duyệt. Không cần cài thêm phần mềm, đăng nhập bằng Google hoặc email là học được.'],
          ['Một tuần nên học bao lâu?', 'Khuyến nghị 3 – 4 buổi mỗi tuần, mỗi buổi 25 – 30 phút. Hệ thống tự giao bài luyện tập hằng tuần và nhắc lịch học.'],
          ['Làm sao biết con học đến đâu?', 'Phụ huynh xem được tiến độ, điểm từng bài và nhận báo cáo học tập cá nhân có biểu đồ, phân tích theo 4 mức nhận thức và khuyến nghị cụ thể.'],
          ['Thanh toán thế nào?', $price > 0 ? 'Chuyển khoản bằng mã VietQR hiện ra sau khi bấm Đăng ký. Hệ thống tự xác nhận và mở khóa học khi nhận được tiền.' : 'Khóa học đang miễn phí: chỉ cần tạo tài khoản và bấm Đăng ký học.'],
          ['Có đề kiểm tra giữa kì, cuối kì để ôn không?', $bankN ? 'Có. Kho đề gồm đề đánh giá thường xuyên sau từng chương, đề giữa học kì I, cuối học kì I, giữa học kì II, cuối học kì II' . ($isExam ? ' và đề ' . $examName : ' và đề thi') . ', chấm điểm ngay và có lời giải chi tiết. Mỗi loại có một đề làm thử miễn phí.' : 'Mỗi chương có bài kiểm tra chấm tự động; thầy cô còn giao thêm đề luyện và đề thi thử theo lớp.'],
          ['Khi nào nhận giấy khen?', 'Khi hết thời gian khóa học, hệ thống chốt điểm và cấp giấy khen theo hạng (Xuất sắc, Giỏi, Khá…), có mã QR để xác thực và in A4.'],
      ] as $i => [$qq, $aa]): ?>
        <details class="lp-faq-i"<?= $i === 0 ? ' open' : '' ?>><summary><span><?= $i + 1 ?>.</span><?= e($qq) ?><?= icon('chevron-down', 'chev') ?></summary><p><?= e($aa) ?></p></details>
      <?php endforeach; ?>
    </div>
  </section>

  <!-- ===== TƯ VẤN ===== -->
  <section class="wrap lp-sec">
    <div class="lp-help">
      <div><h2><?= $isFacultyAi ? 'Thầy/Cô cần trao đổi thêm?' : 'Bạn cần tư vấn thêm?' ?></h2><p><?= $isFacultyAi ? 'Hỏi trực tiếp về nội dung chuyên đề, tài liệu thực hành hoặc triển khai tập huấn tại khoa, trường.' : 'Hỏi trực tiếp về lộ trình, học phí hoặc cách cho con bắt đầu.' ?> Bấm nút bên cạnh để nhắn tin<?= $phone ? ' hoặc gọi <b>' . e($phone) . '</b>' : '' ?>.</p>
        <?php if ($addr = trim((string)setting('mail_address'))): ?><p class="lp-addr"><?= icon('map') ?>Địa điểm: <a href="https://www.google.com/maps/search/?api=1&amp;query=<?= e(rawurlencode($addr)) ?>" target="_blank" rel="noopener"><?= e($addr) ?></a></p><?php endif; ?></div>
      <div class="lp-help-btns">
        <?php if ($zalo): ?><a class="btn lp-btn-white btn-lg" href="<?= e($zalo) ?>" target="_blank" rel="noopener"><?= icon('message') ?>Nhắn Zalo</a><a class="btn lp-btn-ghost btn-lg" href="tel:<?= e(preg_replace('/[^0-9+]/', '', $phone)) ?>"><?= icon('message') ?>Gọi ngay</a>
        <?php else: ?><button type="button" class="btn lp-btn-white btn-lg" onclick="var b=document.querySelector('.adv-fab'); if(b) b.click()"><?= icon('bot') ?>Hỏi tư vấn viên AI</button><?php endif; ?>
      </div>
    </div>
  </section>

  <?php if ($related): ?>
    <section class="wrap lp-sec">
      <h2>Khóa học liên quan</h2>
      <div class="grid g-3 shop-grid mt-2"><?php foreach ($related as $r) echo course_card($r, $uid ?: null); ?></div>
    </section>
  <?php endif; ?>

  <!-- ===== THANH GIÁ DÍNH DƯỚI ===== -->
  <?php if (!$canManage): ?>
  <div class="lp-sticky" data-lp-sticky>
    <div class="wrap lp-sticky-in">
      <div class="lp-sticky-p">
        <?php if ($hasAccess): ?><b>Bạn đã ghi danh</b><small><?= e($co['title']) ?></small>
        <?php elseif ($price > 0): ?><b><?= money($price) ?></b><?php if ($save): ?><span class="lp-save sm">Tiết kiệm <?= money($save) ?></span><?php endif; ?>
        <?php else: ?><b>Miễn phí</b><small><?= e($co['title']) ?></small><?php endif; ?>
      </div>
      <?= $cta('') ?>
    </div>
  </div>
  <?php endif; ?>
</main>
<script>
// Thanh giá dính dưới: hiện khi đã cuộn qua phần đầu, ẩn khi đang ở khối học phí
(function () {
  var bar = document.querySelector('[data-lp-sticky]'), hero = document.querySelector('.lp-hero'), price = document.getElementById('hoc-phi');
  if (!bar || !hero) return;
  function upd() {
    var past = hero.getBoundingClientRect().bottom < 0;
    var r = price ? price.getBoundingClientRect() : null;
    var atPrice = r && r.top < innerHeight && r.bottom > 0;
    bar.classList.toggle('on', past && !atPrice);
  }
  addEventListener('scroll', upd, { passive: true }); upd();
})();
</script>
<?php site_footer(); echo advisor_widget(); public_end();
