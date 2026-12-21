<?php
/**
 * Loại hình hệ thống: phổ thông (mặc định) hoặc đại học (bản nhân bản cho đề tài luận án).
 * Bản đại học đổi cách gọi trên giao diện (học sinh → sinh viên, giáo viên → giảng viên…),
 * nhưng giữ nguyên nội dung bài học, câu hỏi do người soạn viết.
 */
declare(strict_types=1);

const UNI_PROJECT = 'Xây dựng và thử nghiệm mô hình dạy học thích ứng dựa trên mô hình hóa người học trong giáo dục đại học';

function is_uni(): bool
{
    static $v = null;
    if ($v === null) {
        $v = ($GLOBALS['CONFIG']['edition'] ?? '') === 'university'
            || (defined('ROOT') && is_file(ROOT . '/config/edition.txt') && trim((string)file_get_contents(ROOT . '/config/edition.txt')) === 'university');
        if (!$v) { try { $v = setting('edition') === 'university'; } catch (Throwable $e) { $v = false; } }
    }
    return $v;
}

/** Tên đề tài / dự án hiển thị trên bản đại học */
function uni_project(): string { return setting('uni_project', UNI_PROJECT); }

/** Bọc nội dung do người soạn viết để bộ đổi thuật ngữ bỏ qua */
function nt(string $html): string { return is_uni() && $html !== '' ? "\u{E020}" . $html . "\u{E021}" : $html; }

/** Đổi thuật ngữ trên giao diện bản đại học (bỏ qua đoạn nằm giữa dấu nt) */
function uni_terms(string $s): string
{
    if ($s === '' || !is_uni()) return $s;
    $map = [
        'giáo viên chủ nhiệm' => 'giảng viên phụ trách', 'Giáo viên chủ nhiệm' => 'Giảng viên phụ trách',
        'HỌC SINH' => 'SINH VIÊN', 'Học sinh' => 'Sinh viên', 'học sinh' => 'sinh viên',
        'HỌC VIÊN' => 'SINH VIÊN', 'Học viên' => 'Sinh viên', 'học viên' => 'sinh viên',
        'GIÁO VIÊN' => 'GIẢNG VIÊN', 'Giáo viên' => 'Giảng viên', 'giáo viên' => 'giảng viên',
        'Khối lớp' => 'Năm học / Lớp', 'khối lớp' => 'năm học / lớp', 'Khối' => 'Năm học', 'Trung tâm' => 'Nhà trường', 'trung tâm' => 'nhà trường',
    ];
    static $brand = null;
    $brand ??= [
        'assets/img/logo.png' => 'assets/img/uni/logo.png', 'assets/img/logo-mail.png' => 'assets/img/uni/logo-mail.png',
        'assets/img/favicon.png' => 'assets/img/uni/favicon.png', 'assets/img/icon-180.png' => 'assets/img/uni/icon-180.png',
        'Đội ngũ EdTech' => 'Ban quản trị', 'EdTech Việt Nam' => site_name(), 'EDTECH VIỆT NAM' => mb_strtoupper(site_name()),
        'Học liệu số' => 'Học tập thích ứng', 'học liệu số' => 'học liệu điện tử',
        // Ví dụ, gợi ý nhập liệu mang ngữ cảnh phổ thông → ngữ cảnh học phần đại học
        '<td>Lớp 9</td>' => '<td>Năm 1</td>', ',"Lớp 9",' => ',"Năm 1",', ',Lớp 9,' => ',Năm 1,',
        'minhanh@truong.edu.vn' => '312030026999@ued.udn.vn', 'thuha@truong.edu.vn' => 'giangvien@ued.udn.vn',
        'VD: TOAN9A' => 'VD: CSLT26', 'VD: Toán 9A' => 'VD: Cơ sở lập trình – 26CCG', 'VD: Lớp 10' => 'VD: Năm 1',
        'VD: Toán 9 · Học kỳ 1' => 'VD: Cơ sở lập trình (Python)', 'VD: Thi thử giữa kỳ I · Toán 9' => 'VD: Kiểm tra giữa kỳ · Cơ sở lập trình',
        'VD: Bài 5 · Giải hệ phương trình bằng phương pháp thế' => 'VD: Bài 5 · Vòng lặp for và while',
        'VD: Học sinh lớp 9 ôn thi vào 10' => 'VD: Sinh viên năm 1 ngành Sư phạm Tin học',
        'Giải thành thạo hệ phương trình&#10;Tự tin làm đề thi vào 10' => 'Viết được chương trình Python có cấu trúc&#10;Vận dụng hàm, danh sách để giải bài toán',
        'Ví dụ: Toán 9, tiếng Anh, Python…' => 'Ví dụ: Python, cơ sở lập trình…',
        'Ưu tiên dạng đề thi vào lớp 10.' => 'Ưu tiên bài tập lập trình gắn với thực tế.',
        'VD: Toán 6 – Chữa bài & luyện đề' => 'VD: Cơ sở lập trình – Chữa bài thực hành',
    ];
    $map = $brand + $map;
    $map = uni_ai_terms(uni_learner_view()) + $map;
    if (!str_contains($s, "\u{E020}")) return strtr($s, $map);
    $out = '';
    foreach (preg_split("/(\u{E020}[\s\S]*?\u{E021})/u", $s, -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $part) {
        $out .= $i % 2 ? mb_substr($part, 1, mb_strlen($part) - 2) : strtr(str_replace(["\u{E020}", "\u{E021}"], '', $part), $map);
    }
    return $out;
}

/** Bản phổ thông (Toán Thích Ứng): thay tên thương hiệu cũ còn sót trong giao diện */
function brand_ob(string $buf): string
{
    foreach (headers_list() as $h) if (stripos($h, 'content-type:') === 0 && !preg_match('~text/|json|javascript~i', $h)) return $buf;
    static $brandOnly = null, $map = null;
    $brandOnly ??= ['Đội ngũ EdTech' => 'Ban quản trị', 'EdTech Việt Nam' => site_name(), 'EDTECH VIỆT NAM' => mb_strtoupper(site_name()), 'Học liệu số' => 'Toán Thích Ứng'];
    // Giữ nguyên thuật ngữ đại học (Giảng viên, sinh viên, học phần) trên trang khóa Bồi dưỡng Giảng viên AI
    if (preg_match('/AI\s*Agent|Trí tuệ nhân tạo|Giảng viên Đại học/iu', $buf)) {
        return strtr($buf, $brandOnly);
    }
    $map ??= $brandOnly + [
        // Phần mô hình lớp cấp độ viết cho bản đại học: đổi về cách gọi phổ thông
        'SINH VIÊN' => 'HỌC SINH', 'Sinh viên' => 'Học sinh', 'sinh viên' => 'học sinh', 'GIẢNG VIÊN' => 'GIÁO VIÊN', 'Giảng viên' => 'Giáo viên', 'giảng viên' => 'giáo viên',
        'HỌC PHẦN' => 'MÔN HỌC', 'Học phần' => 'Môn học', 'học phần' => 'môn học', '</b> SV</span>' => '</b> HS</span>', ' SV)' => ' HS)', '(SV ' => '(HS '];
    return strtr($buf, $map);
}

/** Bộ lọc đầu ra (ob_start): chỉ đổi trang HTML, JSON, văn bản; tệp nhị phân giữ nguyên */
function uni_ob(string $buf): string
{
    $html = true;
    foreach (headers_list() as $h) {
        if (stripos($h, 'content-type:') !== 0) continue;
        if (!preg_match('~text/|json|javascript~i', $h)) return $buf;
        $html = (bool)preg_match('~text/html~i', $h);
    }
    $buf = uni_terms($buf);
    return $html && uni_learner_view() ? uni_hide_ai_word($buf) : $buf;
}

/** Người đang xem là sinh viên hoặc khách: giao diện không nêu chữ “AI”, gọi theo chức năng (nhận xét, phân tích, trợ lý học tập…).
 *  Có thể đặt tạm (vd. khi soạn email gửi cho sinh viên) bằng uni_learner_view(true/false), trả lại bằng uni_learner_view(null, true). */
function uni_learner_view(?bool $set = null, bool $reset = false): bool
{
    static $forced = null;
    if ($reset) { $forced = null; return false; }
    if ($set !== null) { $forced = $set; return $set; }
    if ($forced !== null) return $forced;
    if (!is_uni() || !function_exists('current_user')) return false;
    if (PHP_SAPI !== 'cli' && ($_GET['p'] ?? '') === 'privacy') return false; // chính sách quyền riêng tư: nói rõ có dùng AI
    try { $u = current_user(); } catch (Throwable $e) { return false; }
    return !$u || $u['role'] === 'student';
}

/** Cách gọi các chức năng AI theo đúng việc chúng làm, dành cho sinh viên và khách (bản đại học) */
function uni_ai_terms(bool $learner = true): array
{
    // Khung kết quả nhận xét, phân tích: mọi vai trò đều gọi theo chức năng
    $all = [
        'AI nhận xét năng lực &amp; lộ trình học' => 'Nhận xét năng lực &amp; lộ trình học', 'AI nhận xét năng lực & lộ trình học' => 'Nhận xét năng lực & lộ trình học',
        'Trợ lý AI nhận xét bài làm' => 'Nhận xét – đánh giá bài làm', 'AI nhận xét' => 'Nhận xét – đánh giá', 'nhận xét AI' => 'nhận xét',
        'AI phân tích &amp; dự báo' => 'Phân tích &amp; dự báo', 'AI phân tích & dự báo' => 'Phân tích & dự báo',
        'AI đang phân tích' => 'Đang phân tích',
    ];
    if (!$learner) return $all;
    return $all + [
        'AI đang suy nghĩ' => 'Đang suy nghĩ', 'AI đang bận' => 'Hệ thống đang bận',
        'Trợ lý học tập AI' => 'Trợ lý học tập', 'Hỏi trợ lý AI' => 'Hỏi trợ lý học tập', 'Trợ lý AI' => 'Trợ lý học tập', 'trợ lý AI' => 'trợ lý học tập',
        'Tư vấn khóa học bằng AI' => 'Tư vấn học phần', 'Tư vấn viên AI' => 'Tư vấn viên', 'tư vấn viên AI' => 'tư vấn viên', 'Tư vấn AI' => 'Tư vấn',
        'THẦY AI' => 'TRỢ GIẢNG ẢO', 'Thầy AI' => 'Trợ giảng ảo', 'thầy AI' => 'trợ giảng ảo', 'Gia sư AI' => 'Trợ giảng ảo', 'gia sư AI' => 'trợ giảng ảo',
        'Giáo viên AI' => 'Trợ giảng ảo',
        'Tự luận (AI chấm)' => 'Tự luận (chấm tự động)', 'Nói (thu âm, AI chấm)' => 'Nói (thu âm, chấm tự động)', '(AI chấm)' => '(chấm tự động)',
        'Nhờ AI chấm thử &amp; khoanh lỗi' => 'Chấm thử &amp; khoanh lỗi', 'Nhờ AI chấm thử & khoanh lỗi' => 'Chấm thử & khoanh lỗi',
        'Bài này không dùng AI chấm thử.' => 'Bài này không dùng chấm thử.',
        'thầy cô và AI đã khoanh' => 'thầy cô và hệ thống đã khoanh', 'AI đã xem bài của em' => 'Hệ thống đã xem bài của em',
        'AI đang đọc bài của em' => 'Hệ thống đang đọc bài của em', 'AI đọc bài viết tay' => 'Hệ thống đọc bài viết tay',
        'Hỏi AI gợi ý' => 'Gợi ý cách làm', 'AI gợi ý hướng làm' => 'Gợi ý hướng làm', 'AI gợi ý cách làm' => 'Gợi ý cách làm', 'AI giải thích vì sao sai' => 'Giải thích vì sao sai', 'AI gợi ý' => 'Gợi ý chi tiết', 'AI giải thích câu sai' => 'giải thích câu sai', 'AI dịch' => 'Dịch',
        'giáo viên (hoặc AI)' => 'giảng viên (hoặc hệ thống)', 'nhờ gợi ý/AI' => 'nhờ gợi ý',
        'hết lượt AI hôm nay' => 'hết lượt hỏi hôm nay', 'Tính năng AI chưa được trung tâm bật.' => 'Chức năng này chưa được nhà trường bật.',
        'Tính năng AI' => 'Chức năng này', 'tính năng AI' => 'chức năng này',
    ];
}

/** Sinh viên, khách: chữ “AI” còn sót trong phần chữ hiển thị (không đụng thẻ, mã script, style) đổi thành “hệ thống” */
function uni_hide_ai_word(string $html): string
{
    if (!preg_match('/(?<![\p{L}\p{N}_\-.\/+=])AI(?![\p{L}\p{N}_\-\/+=])/u', $html)) return $html;
    $parts = preg_split('~(<script\b[\s\S]*?</script>|<style\b[\s\S]*?</style>|<textarea\b[\s\S]*?</textarea>|<[^>]*>)~i', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) return $html;
    foreach ($parts as $i => &$p) {
        if ($i % 2) {
            // thẻ: chỉ đổi trong các thuộc tính hiển thị
            if ($p !== '' && $p[1] !== '/' && stripos($p, '<script') !== 0 && stripos($p, '<style') !== 0 && stripos($p, '<textarea') !== 0) {
                $p = preg_replace_callback('/\b(title|placeholder|aria-label|alt|data-confirm)="([^"]*)"/u', fn($m) => $m[1] . '="' . uni_ai_word($m[2]) . '"', $p);
            }
            continue;
        }
        $p = uni_ai_word($p);
    }
    unset($p);
    return implode('', $parts);
}

function uni_ai_word(string $t): string
{
    return preg_replace_callback('/(?<![\p{L}\p{N}_\-.\/+=])AI(?![\p{L}\p{N}_\-\/+=])/u', function ($m) use ($t) {
        $before = rtrim(substr($t, 0, $m[0][1]));
        return ($before === '' || preg_match('/[.!?:•·–—(]$/u', $before)) ? 'Hệ thống' : 'hệ thống';
    }, $t, -1, $n, PREG_OFFSET_CAPTURE);
}

/** Khung bên phải trang đăng nhập / đăng ký của bản đại học: giữ hình minh họa, nội dung theo đề tài, không có tên doanh nghiệp */
function auth_side_uni(): string
{
    return '<aside class="auth-side"><img class="auth-art uni-art" src="assets/img/uni/side.webp?v=' . APP_VERSION . '" alt="" aria-hidden="true"><div class="inner">'
        . '<h2 data-anim>Học đúng sức mình, tiến bộ mỗi tuần</h2>'
        . '<p data-anim>Hệ thống thử nghiệm của đề tài “' . e(uni_project()) . '”: mỗi sinh viên có hồ sơ học tập riêng, nhận gợi ý và cảnh báo thích ứng kịp thời.</p>'
        . '<ul class="uni-points"><li>' . icon('clipboard') . 'Phiếu tự đánh giá 3 đợt trong học phần</li><li>' . icon('activity') . '10 hành vi học tập hệ thống tự ghi nhận</li><li>' . icon('alert') . 'Cảnh báo, gợi ý thích ứng cho từng sinh viên</li></ul>'
        . '</div></aside>';
}
