<?php
/** Tư vấn viên AI cho khách trên trang công khai: gợi ý khóa học phù hợp từ danh mục thật của trung tâm */
/** Đổi câu trả lời AI thành HTML, [[c:ID]] thành thẻ khóa học có thật */
$renderAns = function (string $ans): string {
    static $byId = null;
    if ($byId === null) { $byId = []; foreach (store_courses('1=1', [], 'co.id', 200) as $c) $byId[(int)$c['id']] = $c; }
    return preg_replace_callback('/\[\[c:(\d+)\]\]\s*/', function ($m) use ($byId) {
        $c = $byId[(int)$m[1]] ?? null;
        return $c ? '<a class="adv-course" href="' . e(url('c', ['id' => $c['id']])) . '">' . icon('book-open') . e($c['title']) . (is_uni() ? '' : ' · ' . e(money(course_price($c)))) . '</a> ' : '';
    }, ai_render($ans));
};
// Mở lại trang: trả về cuộc trò chuyện trước đó trong phiên
if (!is_post()) {
    $items = [];
    foreach ($_SESSION['advisor'] ?? [] as [$role, $text]) $items[] = ['me' => $role === 'user', 'html' => $role === 'user' ? nl2br(e($text)) : $renderAns($text)];
    json_out(['ok' => true, 'items' => $items]);
}
verify_csrf();
if (input('action') === 'clear') { unset($_SESSION['advisor']); json_out(['ok' => true]); }
if (!ai_ready() || setting('advisor_enabled', '1') !== '1') json_out(['ok' => false, 'error' => 'Tư vấn viên AI đang tạm nghỉ. Bạn xem danh mục khóa học hoặc liên hệ trung tâm nhé.']);
$user = current_user();
$q = trim(mb_substr((string)($_POST['q'] ?? ''), 0, 500));
if ($q === '') json_out(['ok' => false, 'error' => 'Bạn muốn hỏi gì?']);
$sid = session_id();
$ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
$day = date('Y-m-d');
if ((int)val('SELECT COUNT(*) FROM ai_advisor_log WHERE sid = ? AND created_at >= ?', [$sid, $day]) >= 25
    || (int)val('SELECT COUNT(*) FROM ai_advisor_log WHERE ip = ? AND created_at >= ?', [$ip, $day]) >= 60) {
    json_out(['ok' => false, 'error' => 'Bạn đã hỏi khá nhiều hôm nay. Hãy đăng ký miễn phí để học thử, hoặc liên hệ trung tâm' . (setting('contact_phone') ? ' qua ' . setting('contact_phone') : '') . ' nhé.']);
}

$courses = store_courses('1=1', [], 'co.featured DESC, n_students DESC', 80);
$lines = [];
foreach ($courses as $c) {
    $d = mb_strimwidth(trim(preg_replace('/\s+/', ' ', preg_replace('/[#*_>`$\[\]]/', '', (string)$c['description']))), 0, 160, '…');
    $lines[] = is_uni()
        ? '[[c:' . $c['id'] . ']] ' . $c['title'] . ' | ' . ($c['subject_name'] ?? '') . ' | ' . (int)$c['n_lessons'] . ' bài' . ($d ? ' | ' . $d : '')
        : '[[c:' . $c['id'] . ']] ' . $c['title'] . ' | ' . ($c['subject_name'] ?? '') . ' | ' . ($c['grade_name'] ?? 'mọi lớp') . ' | ' . money(course_price($c)) . ' | ' . (int)$c['n_lessons'] . ' bài' . ($d ? ' | ' . $d : '');
}
if (is_uni()) {
    $sys = ai_base_rules() . "\nBạn là trợ lý AI trên trang chủ của \"" . site_name() . "\", hệ thống thử nghiệm sư phạm của đề tài luận án \"" . uni_project() . "\". Người hỏi thường là sinh viên, giảng viên hoặc người quan tâm đến đề tài.\n"
        . "Thông tin bạn được dùng để trả lời:\n"
        . "- Hệ thống xây dựng mô hình người học 6 chiều (thông tin nền, đặc điểm nhận thức, hành vi học tập, động lực, cảm xúc học tập, năng lực hiện tại) từ dữ liệu học tập và Phiếu tự đánh giá, rồi đưa ra gợi ý, cảnh báo và phương án dạy học thích ứng; giảng viên là người quyết định cuối cùng.\n"
        . "- Phiếu tự đánh giá (Phiếu A) chia 3 đợt: đợt 1 đầu học phần (thông tin nền, đặc điểm nhận thức, cách học ưa thích, động lực học tập), đợt 2 giữa học phần (tham gia và tương tác, tự điều chỉnh học tập trực tuyến, cảm xúc học tập), đợt 3 cuối học phần (nhu cầu thích ứng, kỳ vọng và ý định sử dụng, câu hỏi mở). Mỗi đợt khoảng 10–15 phút, có thể lưu nháp; trả lời theo thang 1–5, không có đúng sai.\n"
        . "- Cảnh báo thích ứng có 3 mức (cần hỗ trợ ngay, cần chú ý, lưu ý), kèm gợi ý cho sinh viên và cho giảng viên theo 3 nhánh: nội dung, nhiệm vụ, hỗ trợ. Hệ thống tự ghi nhận 10 hành vi học tập (chuyên cần, xem bài giảng, làm bài, nộp bài, tương tác, kiên trì…).\n"
        . "- Bài kiểm tra đầu vào: 24 câu, 30 phút, 4 chủ đề, xếp mức Giỏi / Khá / Trung bình / Yếu.\n"
        . "- Đăng nhập: dùng tài khoản nhà trường cấp (email sinh viên) hoặc nút Tiếp tục với Google; quên mật khẩu thì bấm Quên mật khẩu ở trang đăng nhập.\n"
        . "- Dữ liệu chỉ dùng cho học tập và nghiên cứu; dữ liệu xuất cho nghiên cứu được mã hóa bí danh và chỉ ghép cho sinh viên đồng ý.\n"
        . "Quy tắc:\n- Khi nhắc tới một học phần trong danh sách dưới, CHỈ viết mã dạng [[c:ID]] thay cho tên (hệ thống tự hiện tên kèm liên kết).\n"
        . "- Không bịa thông tin ngoài những gì ở trên; câu hỏi về điểm số, tài khoản cụ thể, lịch học thì mời liên hệ giảng viên phụ trách học phần.\n"
        . "- Trả lời tối đa 120 chữ, giọng thân thiện, xưng \"mình\", gọi người hỏi là \"bạn\". Không hỏi hay lưu thông tin cá nhân nhạy cảm.\n\n"
        . "CÁC HỌC PHẦN TRÊN HỆ THỐNG (mã | tên | môn | số bài | mô tả):\n" . ($lines ? implode("\n", $lines) : '(chưa có học phần)');
} else
$sys = ai_base_rules() . "\nBạn là tư vấn viên tuyển sinh thân thiện của trung tâm học trực tuyến \"" . site_name() . "\". Nhiệm vụ: hỏi ngắn gọn để hiểu nhu cầu (lớp mấy, môn nào, mục tiêu), rồi gợi ý 1–3 khóa học PHÙ HỢP NHẤT trong danh mục dưới đây.\n"
    . "Quy tắc:\n- Chỉ gợi ý khóa có trong danh mục; khi nhắc tới một khóa học, CHỈ viết mã dạng [[c:ID]] thay cho tên khóa (hệ thống tự hiện tên kèm liên kết), sau đó giải thích vì sao phù hợp.\n"
    . "- Không bịa khóa học, giá, lịch học, cam kết đầu ra hay khuyến mãi không có trong danh mục.\n- Trả lời tối đa 120 chữ, giọng ấm áp, xưng \"mình\", gọi khách là \"bạn\".\n"
    . "- Cách học ở trung tâm: học online bất cứ lúc nào; mỗi bài có thể học cùng thầy AI giảng từng ý và hỏi lại; có bài kiểm tra chấm tự động; bài đầu thường được học thử miễn phí; đăng ký tài khoản miễn phí.\n"
    . (sell_on() ? "- Khóa có phí thanh toán bằng chuyển khoản quét mã QR, khóa mở ngay khi trung tâm nhận tiền.\n" : "- Hiện tất cả khóa học đều ghi danh miễn phí.\n")
    . (setting('contact_phone') ? '- Câu hỏi ngoài khả năng (lớp kèm trực tiếp, hoàn tiền…): mời liên hệ ' . setting('contact_phone') . ".\n" : '')
    . "- Không hỏi hay lưu thông tin cá nhân nhạy cảm.\n\nDANH MỤC KHÓA HỌC (mã | tên | môn | lớp | học phí | số bài | mô tả):\n" . ($lines ? implode("\n", $lines) : '(chưa có khóa học công khai)');
$hist = array_slice($_SESSION['advisor'] ?? [], -10);
$turns = [];
foreach ($hist as $h) $turns[] = ['role' => $h[0], 'text' => $h[1]];
$turns[] = ['role' => 'user', 'text' => $q];
try {
    $r = ai_call('advisor', $sys, $turns, ['temperature' => 0.5, 'max_tokens' => 900, 'user' => $user, 'timeout' => 40]);
} catch (RuntimeException $e) {
    json_out(['ok' => false, 'error' => 'Tư vấn viên đang bận, bạn thử lại sau ít phút nhé.']);
}
$ans = trim($r['text']);
$_SESSION['advisor'] = array_slice(array_merge($hist, [['user', $q], ['assistant', $ans]]), -20);
insert('ai_advisor_log', ['sid' => $sid, 'user_id' => $user['id'] ?? null, 'ip' => $ip, 'question' => $q, 'answer' => mb_substr($ans, 0, 4000)]);
json_out(['ok' => true, 'html' => $renderAns($ans)]);
