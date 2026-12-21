<?php
/**
 * Phiếu A – sinh viên tự đánh giá đặc điểm học tập và nhu cầu học thích ứng (bộ công cụ của đề tài luận án).
 * Ba đợt: T0 đầu học phần (thông tin nền, A1, A2, A4), T1 giữa học phần (A3, A5, A6), T2 cuối học phần (A7, A8, câu hỏi mở).
 * Hệ thống chấm từng thang đo (trung bình 1–5, mục đảo được đổi chiều, "Không áp dụng" không tính),
 * rồi đưa ra cảnh báo thích ứng kèm gợi ý cho sinh viên và giảng viên; cảnh báo đi vào bộ máy ra quyết định thích ứng.
 */
declare(strict_types=1);

const SV_WAVES = [
    'T0' => ['Đợt 1 · Đầu học phần', ['bg', 'A1', 'A2', 'A4'], 'Thông tin nền, đặc điểm nhận thức, cách học ưa thích, động lực học tập'],
    'T1' => ['Đợt 2 · Giữa học phần', ['A3', 'A5', 'A6'], 'Tham gia và tương tác, tự điều chỉnh học tập, cảm xúc học tập'],
    'T2' => ['Đợt 3 · Cuối học phần', ['A7', 'A8', 'open'], 'Nhu cầu thích ứng, quyền kiểm soát, kỳ vọng và ý định sử dụng'],
];
const SV_SECTIONS = [
    'A1' => 'A1. Đặc điểm nhận thức: kiến thức đầu vào, tư duy và xử lý thông tin',
    'A2' => 'A2. Lựa chọn học liệu và cách học ưa thích',
    'A3' => 'A3. Đặc điểm hành vi: mức độ tham gia và tương tác trên hệ thống học tập',
    'A4' => 'A4. Động lực học tập: động cơ, giá trị nhiệm vụ, tự hiệu quả và tính chủ động',
    'A5' => 'A5. Động lực học tập: tự điều chỉnh học tập trực tuyến',
    'A6' => 'A6. Cảm xúc học tập',
    'A7' => 'A7. Nhu cầu thích ứng và quyền kiểm soát',
    'A8' => 'A8. Kỳ vọng và ý định sử dụng học thích ứng',
];
const SV_SCALES = [
    'agree' => ['Hoàn toàn không đồng ý', 'Không đồng ý', 'Phân vân', 'Đồng ý', 'Hoàn toàn đồng ý'],
    'freq'  => ['Không bao giờ', 'Hiếm khi', 'Thỉnh thoảng', 'Thường xuyên', 'Rất thường xuyên'],
    'need'  => ['Hoàn toàn không cần thiết', 'Không cần thiết', 'Phân vân', 'Cần thiết', 'Rất cần thiết'],
];
/** Thang đo: mã => [tên, nhóm (chiều của mô hình người học), chiều tốt là cao (true) hay thấp (false)] */
const SV_CONSTRUCTS = [
    'KTDV' => ['Kiến thức đầu vào', 'cognitive', true], 'TD' => ['Tư duy', 'cognitive', true], 'XLTT' => ['Xử lý thông tin', 'cognitive', true],
    'DDNT' => ['Đặc điểm nhận thức (chung)', 'cognitive', true],
    'DDHV' => ['Đặc điểm hành vi (tự báo cáo)', 'behavior', true],
    'DCNT' => ['Động cơ nội tại', 'motivation', true], 'DCBN' => ['Động cơ bên ngoài', 'motivation', true], 'GTNV' => ['Giá trị nhiệm vụ', 'motivation', true],
    'THQ' => ['Tự hiệu quả', 'motivation', true], 'CD' => ['Tính chủ động', 'motivation', true],
    'DMT' => ['Đặt mục tiêu', 'motivation', true], 'CTMT' => ['Cấu trúc môi trường học', 'motivation', true], 'CLNV' => ['Chiến lược nhiệm vụ', 'motivation', true],
    'QLTG' => ['Quản lý thời gian', 'motivation', true], 'TKHT' => ['Tìm kiếm hỗ trợ', 'motivation', true], 'TDG' => ['Tự đánh giá', 'motivation', true],
    'TDC' => ['Tự điều chỉnh học tập (chung)', 'motivation', true],
    'CXTC' => ['Cảm xúc tích cực', 'emotion', true], 'CXTIC' => ['Cảm xúc tiêu cực', 'emotion', false], 'CXXH' => ['Cảm giác cô đơn khi học trực tuyến', 'emotion', false],
    'NCDC' => ['Nhu cầu điều chỉnh học tập', 'needs', true], 'NCHT' => ['Nhu cầu hỗ trợ học tập', 'needs', true], 'MBKS' => ['Minh bạch và quyền kiểm soát', 'needs', true],
    'KVHQ' => ['Kỳ vọng hiệu quả', 'accept', true], 'KVNL' => ['Kỳ vọng nỗ lực', 'accept', true], 'AHXH' => ['Ảnh hưởng xã hội', 'accept', true],
    'DKTL' => ['Điều kiện thuận lợi', 'accept', true], 'YDSD' => ['Ý định sử dụng', 'accept', true], 'SSCS' => ['Sẵn lòng chia sẻ dữ liệu', 'accept', true],
];
const SV_GROUPS = ['cognitive' => 'Đặc điểm nhận thức', 'behavior' => 'Đặc điểm hành vi', 'motivation' => 'Động lực học tập', 'emotion' => 'Cảm xúc học tập',
    'needs' => 'Nhu cầu học thích ứng', 'accept' => 'Kỳ vọng và ý định sử dụng'];

/** Định nghĩa phiếu (đọc một lần từ database/survey_a.json, giữ nguyên câu chữ của bộ công cụ) */
function sv_def(): array
{
    static $d = null;
    if ($d === null) {
        $d = json_decode((string)file_get_contents(ROOT . '/database/survey_a.json'), true) ?: [];
        foreach ($d['items'] as &$it) {
            // Thang đo tổng hợp của mục
            $it['cons'] = match ($it['sec']) { 'A1' => [$it['sub'], 'DDNT'], 'A5' => [$it['sub'], 'TDC'], 'A2' => [], default => [$it['sub']] };
        }
        unset($it);
    }
    return $d;
}

function sv_on(): bool { return is_uni() || setting('survey_on') === '1'; }

/** Các đợt đang mở (quản trị / giảng viên mở trong trang Phiếu tự đánh giá) */
function sv_open_waves(): array
{
    $v = setting('survey_waves', 'T0');
    return array_values(array_filter(explode(',', $v), fn($w) => isset(SV_WAVES[$w])));
}

function sv_items(string $wave): array
{
    $secs = SV_WAVES[$wave][1] ?? [];
    return array_values(array_filter(sv_def()['items'], fn($i) => in_array($i['sec'], $secs, true)));
}

function sv_get(int $uid, string $wave): ?array
{
    $r = row("SELECT * FROM survey_responses WHERE user_id = ? AND form = 'A' AND wave = ?", [$uid, $wave]);
    if ($r) { $r['answers'] = json_decode((string)$r['answers'], true) ?: []; $r['scores'] = json_decode((string)$r['scores'], true) ?: []; $r['alerts'] = json_decode((string)$r['alerts'], true) ?: []; }
    return $r ?: null;
}

/** Gộp câu trả lời đã nộp của các đợt (đợt sau ghi đè đợt trước nếu trùng mục) */
function sv_merged(int $uid): array
{
    $ans = []; $at = [];
    foreach (rows("SELECT wave, answers, submitted_at FROM survey_responses WHERE user_id = ? AND form = 'A' AND submitted_at IS NOT NULL ORDER BY wave", [$uid]) as $r) {
        $ans = (json_decode((string)$r['answers'], true) ?: []) + $ans;
        $at[$r['wave']] = $r['submitted_at'];
    }
    return [$ans, $at];
}

/** Điểm từng thang đo: trung bình các mục đã trả lời (1–5), mục đảo đổi thành 6 − x, "Không áp dụng" (0) bỏ qua */
function sv_scores(array $ans): array
{
    $acc = [];
    foreach (sv_def()['items'] as $it) {
        if ($it['scale'] === 'abc') continue;
        $v = (int)($ans[$it['code']] ?? 0);
        if ($v < 1 || $v > 5) continue;
        if ($it['rev']) $v = 6 - $v;
        foreach ($it['cons'] as $c) $acc[$c][] = $v;
    }
    $out = [];
    foreach ($acc as $c => $vs) $out[$c] = round(array_sum($vs) / count($vs), 2);
    return $out;
}

/** Mức của một điểm thang đo theo chiều tốt */
function sv_band(float $v, bool $highGood = true): array
{
    $x = $highGood ? $v : 6 - $v;
    return $x >= 4 ? ['Tốt', 'good'] : ($x >= 3 ? ['Khá', 'ok'] : ($x >= 2.5 ? ['Cần chú ý', 'warn'] : ['Đáng lo', 'bad']));
}

/**
 * Cảnh báo thích ứng từ câu trả lời (đã gộp các đợt) + đối chiếu dữ liệu hệ thống ghi nhận (10 hành vi).
 * Mỗi cảnh báo: code, level (high/mid/info), dim, title, why, sv (gợi ý cho sinh viên), gv (gợi ý cho giảng viên), branch (content/task/support)
 */
function sv_alerts(array $ans, array $sc, ?array $bh = null): array
{
    $A = [];
    $add = function (string $code, string $level, string $dim, string $title, string $why, string $sv, string $gv, string $branch) use (&$A) {
        $A[] = compact('code', 'level', 'dim', 'title', 'why', 'sv', 'gv', 'branch');
    };
    $f = fn(string $c) => isset($sc[$c]) ? number_format($sc[$c], 2, ',', '') . '/5' : '';
    $lo = fn(string $c, float $t = 3.0) => isset($sc[$c]) && $sc[$c] < $t;
    $hi = fn(string $c, float $t = 4.0) => isset($sc[$c]) && $sc[$c] >= $t;
    $lv = fn(string $c, bool $neg = false) => isset($sc[$c]) && ($neg ? $sc[$c] >= 4 : $sc[$c] < 2.5) ? 'high' : 'mid';

    // Thông tin nền
    $b = fn(int $n) => (int)($ans['bg' . $n] ?? 0);
    if ($b(9) && $b(9) <= 2) $add('net', 'mid', 'background', 'Kết nối Internet kém', 'Bạn tự đánh giá kết nối Internet khi học ở mức ' . mb_strtolower(sv_def()['bg'][8]['opts'][$b(9) - 1]) . '.',
        'Ưu tiên tải trước tài liệu, học bài đọc và làm bài lúc mạng ổn định; báo giảng viên nếu không vào được buổi học trực tuyến.', 'Ưu tiên học liệu nhẹ (bài đọc, slide), cho phép linh hoạt thời hạn khi sự cố mạng; gửi nhật ký buổi học trực tuyến.', 'content');
    if ($b(8) === 2) $add('phone', 'info', 'background', 'Học chủ yếu bằng điện thoại', 'Thiết bị chính để học trực tuyến là điện thoại.',
        'Bài lập trình nên làm trên máy tính khi có thể; với điện thoại, xoay ngang màn hình khi viết code.', 'Chia nhiệm vụ thành phần ngắn, tránh bài cần gõ nhiều trên điện thoại; hỗ trợ phòng máy nếu cần.', 'task');
    if ($b(12) === 4) $add('work', 'mid', 'background', 'Làm thêm trên 20 giờ mỗi tuần', 'Thời gian làm thêm lớn có thể ảnh hưởng tiến độ học.',
        'Lập lịch học cố định ngắn mỗi ngày (20–30 phút) thay vì dồn vào cuối tuần.', 'Cho phép tiến độ linh hoạt trong giới hạn học phần, chia mốc nhỏ và nhắc hạn sớm.', 'task');
    if ($b(13) === 4) $add('night', 'info', 'background', 'Thường học vào đêm khuya', 'Khung giờ học trực tuyến thường xuyên là đêm khuya.',
        'Thử dời một phần thời gian học lên buổi tối sớm để giữ sức khỏe và tập trung tốt hơn.', 'Lưu ý khi giao hạn nộp: tránh hạn lúc nửa đêm.', 'support');

    // Nhận thức
    if ($lo('KTDV')) $add('KTDV', $lv('KTDV'), 'cognitive', 'Thiếu kiến thức tiên quyết', 'Kiến thức đầu vào tự đánh giá ' . $f('KTDV') . '.',
        'Ôn lại kiến thức nền trước khi học chương mới; làm bài kiểm tra đầu vào để biết phần còn hổng.', 'Giao học liệu bổ trợ kiến thức nền và bài kiểm tra đầu vào; theo dõi sát các bài đầu.', 'content');
    if ($lo('TD') || $lo('XLTT')) $add('TDXL', isset($sc['TD'], $sc['XLTT']) && min($sc['TD'], $sc['XLTT']) < 2.5 ? 'high' : 'mid', 'cognitive', 'Khó phân tích, xử lý thông tin',
        'Tư duy ' . ($f('TD') ?: '—') . ' · xử lý thông tin ' . ($f('XLTT') ?: '—') . '.',
        'Chia bài toán thành bước nhỏ, tự vẽ sơ đồ hoặc lấy ví dụ cụ thể cho mỗi khái niệm mới.', 'Cung cấp ví dụ mẫu, sơ đồ tổng quan, hướng dẫn giải từng bước; tăng dần độ khó.', 'content');

    // Hành vi (tự báo cáo) và đối chiếu với nhật ký hệ thống
    if ($lo('DDHV')) $add('DDHV', $lv('DDHV'), 'behavior', 'Ít tham gia hoạt động học trên hệ thống', 'Tự báo cáo mức tham gia ' . $f('DDHV') . '.',
        'Đặt lịch vào học đều các ngày trong tuần, hoàn thành hết hoạt động đã bắt đầu.', 'Nhắc học, giao nhiệm vụ nhỏ có hạn gần, theo dõi số ngày học trên hệ thống.', 'task');
    if ($bh) {
        $pairs = ['A3.3' => ['access', 'học đều các ngày'], 'A3.4' => ['video', 'xem hết video'], 'A3.6' => ['interact', 'trao đổi, thảo luận'], 'A3.8' => ['homework', 'hoàn thành đúng hạn'], 'A3.5' => ['persist', 'ôn lại rồi làm lại bài']];
        $over = [];
        foreach ($pairs as $code => [$k, $lbl]) {
            $self = (int)($ans[$code] ?? 0); $log = $bh[$k]['score'] ?? null;
            if ($self >= 4 && $log !== null && $log < 50) $over[] = $lbl . ' (tự đánh giá ' . $self . '/5, hệ thống ghi nhận ' . $log . '/100)';
        }
        if ($over) $add('calib', 'mid', 'behavior', 'Tự đánh giá cao hơn dữ liệu hệ thống', implode('; ', $over) . '.',
            'Xem lại hồ sơ học tập của bạn để thấy đúng mức tham gia thực tế và điều chỉnh kế hoạch.', 'Trao đổi với sinh viên về chênh lệch giữa tự đánh giá và dữ liệu, cùng đặt mục tiêu cụ thể.', 'support');
    }

    // Động lực
    if ($lo('THQ')) $add('THQ', $lv('THQ'), 'motivation', 'Tự tin vào khả năng học còn thấp', 'Tự hiệu quả ' . $f('THQ') . '.',
        'Bắt đầu từ bài vừa sức, ghi lại những bài đã làm được để thấy tiến bộ của mình.', 'Giao nhiệm vụ vừa sức để tạo thành công sớm, phản hồi ghi nhận tiến bộ cụ thể.', 'support');
    if ($lo('DCNT') && $lo('GTNV')) $add('DCGT', 'mid', 'motivation', 'Chưa thấy ý nghĩa, hứng thú với học phần', 'Động cơ nội tại ' . $f('DCNT') . ' · giá trị nhiệm vụ ' . $f('GTNV') . '.',
        'Tìm hiểu học phần này giúp gì cho nghề nghiệp sau này của bạn; chọn một mục tiêu nhỏ bạn thực sự muốn đạt.', 'Liên hệ nội dung với nghề nghiệp, bài toán thực tế; cho lựa chọn nhiệm vụ theo sở thích.', 'content');
    if ($lo('CD')) $add('CD', $lv('CD'), 'motivation', 'Chưa chủ động trong học tập', 'Tính chủ động ' . $f('CD') . '.',
        'Xem trước bài học trước buổi học, tự tìm thêm một nguồn tham khảo cho mỗi chương.', 'Giao nhiệm vụ chuẩn bị trước buổi học, khuyến khích chia sẻ tài liệu tự tìm được.', 'task');
    if ($lo('QLTG') || (int)($ans['A5.12'] ?? 0) >= 4) $add('QLTG', $lv('QLTG'), 'motivation', 'Quản lý thời gian chưa tốt, hay để sát hạn', 'Quản lý thời gian ' . ($f('QLTG') ?: '—') . ((int)($ans['A5.12'] ?? 0) >= 4 ? ' · thường để đến sát hạn mới làm' : '') . '.',
        'Chia nhiệm vụ thành mốc nhỏ, đặt nhắc lịch trước hạn 2–3 ngày.', 'Chia bài lớn thành mốc nhỏ có hạn riêng, nhắc hạn sớm qua thông báo.', 'task');
    if ($lo('CTMT')) $add('CTMT', $lv('CTMT'), 'motivation', 'Dễ bị xao nhãng khi học trực tuyến', 'Cấu trúc môi trường học ' . $f('CTMT') . '.',
        'Tắt thông báo mạng xã hội khi học, chọn chỗ yên tĩnh và khung giờ bạn tập trung tốt nhất.', 'Nhắc kỹ thuật học tập trung (học 25 phút, nghỉ 5 phút), chia nội dung thành phần ngắn.', 'support');
    if ($lo('TKHT')) $add('TKHT', $lv('TKHT'), 'motivation', 'Ngại tìm kiếm hỗ trợ', 'Tìm kiếm hỗ trợ ' . $f('TKHT') . '.',
        'Khi bí quá 15 phút, hãy hỏi trợ lý AI, bạn cùng lớp hoặc nhắn giảng viên.', 'Chủ động liên hệ khi thấy sinh viên gặp khó; lập nhóm học tập hỗ trợ nhau.', 'support');
    if ($lo('TDG') || $lo('DMT')) $add('TDGM', 'mid', 'motivation', 'Ít đặt mục tiêu và tự kiểm tra mức hiểu', 'Đặt mục tiêu ' . ($f('DMT') ?: '—') . ' · tự đánh giá ' . ($f('TDG') ?: '—') . '.',
        'Đặt mục tiêu cho từng tuần; sau mỗi bài, chia sẻ cảm nhận và tự tóm tắt lại không nhìn tài liệu.', 'Cung cấp tiêu chí đánh giá rõ ràng, yêu cầu tự đánh giá sau mỗi nhiệm vụ.', 'task');

    // Cảm xúc
    if ($hi('CXTIC', 3.5)) $add('CXTIC', $lv('CXTIC', true), 'emotion', 'Thường lo lắng, căng thẳng khi học', 'Cảm xúc tiêu cực ' . $f('CXTIC') . '.',
        'Chia sẻ với giảng viên khi thấy quá tải; làm bài luyện tập không tính điểm trước bài kiểm tra.', 'Trò chuyện riêng, giảm áp lực điểm số bằng bài luyện tập, phản hồi động viên kịp thời.', 'support');
    if ($lo('CXTC', 2.5)) $add('CXTC', 'mid', 'emotion', 'Ít cảm xúc tích cực khi học', 'Cảm xúc tích cực ' . $f('CXTC') . '.',
        'Ghi nhận những điều mới bạn làm được mỗi tuần, thử học cùng bạn bè.', 'Tăng hoạt động tương tác, ghi nhận nỗ lực, đa dạng hình thức học liệu.', 'content');
    if ($hi('CXXH')) $add('CXXH', $lv('CXXH', true), 'emotion', 'Cảm thấy cô đơn khi học trực tuyến', 'Cảm giác cô đơn ' . $f('CXXH') . '.',
        'Tham gia bảng tin lớp, rủ bạn cùng làm bài, đặt câu hỏi trong nhóm.', 'Tổ chức hoạt động nhóm, ghép cặp học tập, khuyến khích thảo luận trên bảng tin lớp.', 'support');

    // Nhu cầu thích ứng
    if ($hi('NCHT')) $add('NCHT', 'info', 'needs', 'Có nhu cầu hỗ trợ cao', 'Nhu cầu hỗ trợ học tập ' . $f('NCHT') . '.',
        'Dùng nút Gợi ý khi làm bài, xem phản hồi ngay sau khi nộp và theo dõi cảnh báo của hệ thống.', 'Bật gợi ý, phản hồi tức thì và cảnh báo sớm; theo dõi sinh viên trong Tình hình sinh viên.', 'support');
    if ($hi('NCDC')) $add('NCDC', 'info', 'needs', 'Mong muốn nội dung, nhiệm vụ được điều chỉnh', 'Nhu cầu điều chỉnh ' . $f('NCDC') . '.',
        'Theo dõi lộ trình đề xuất trong Hồ sơ người học; bạn có thể đổi dạng học liệu hoặc thứ tự khi phù hợp.', 'Giao phương án thích ứng theo nhánh nội dung / nhiệm vụ trong Hồ sơ người học.', 'content');
    if ($hi('MBKS')) $add('MBKS', 'info', 'needs', 'Muốn minh bạch và được quyền kiểm soát', 'Minh bạch và kiểm soát ' . $f('MBKS') . '.',
        'Bạn xem được hồ sơ học tập, căn cứ của từng đề xuất và có thể từ chối đề xuất không bắt buộc.', 'Giải thích căn cứ khi giao phương án, cho phép sinh viên điều chỉnh đề xuất không bắt buộc.', 'support');
    // Chấp nhận hệ thống
    if ($lo('YDSD')) $add('YDSD', $lv('YDSD'), 'accept', 'Chưa sẵn sàng dùng học thích ứng', 'Ý định sử dụng ' . $f('YDSD') . '.',
        'Thử dùng một tuần các gợi ý của hệ thống rồi tự so sánh kết quả.', 'Giới thiệu lợi ích, hướng dẫn trực tiếp cách dùng; lắng nghe lo ngại của sinh viên.', 'support');
    if ($lo('DKTL')) $add('DKTL', $lv('DKTL'), 'accept', 'Thiếu điều kiện để học trực tuyến', 'Điều kiện thuận lợi ' . $f('DKTL') . '.',
        'Báo giảng viên nếu thiếu thiết bị hoặc kết nối để được hỗ trợ.', 'Hỗ trợ thiết bị, phòng máy, kênh hỗ trợ kỹ thuật; linh hoạt hình thức nộp bài.', 'support');

    $rank = ['high' => 0, 'mid' => 1, 'info' => 2];
    usort($A, fn($x, $y) => $rank[$x['level']] <=> $rank[$y['level']]);
    return $A;
}

/** Tóm tắt Phiếu A của một sinh viên: câu trả lời gộp, điểm thang đo, cảnh báo (có đối chiếu 10 hành vi) */
function sv_profile(int $uid): ?array
{
    [$ans, $at] = sv_merged($uid);
    if (!$at) return null;
    $sc = sv_scores($ans);
    $bh = function_exists('behavior_profile') ? behavior_profile($uid) : null;
    return ['answers' => $ans, 'scores' => $sc, 'alerts' => sv_alerts($ans, $sc, $bh), 'waves' => $at, 'prefs' => sv_prefs($ans)];
}

/** Cách học ưa thích (A2) dạng câu ngắn */
function sv_prefs(array $ans): array
{
    $out = [];
    foreach (sv_def()['items'] as $it) {
        if ($it['scale'] !== 'abc') continue;
        $v = $ans[$it['code']] ?? '';
        if ($v === 'a' || $v === 'b') $out[] = [$it['code'], $it['sub'], rtrim($it['text'], '…. ') . ' ' . $it['opts'][$v === 'a' ? 0 : 1]];
    }
    return $out;
}

/** Lưu (nháp hoặc nộp) một đợt */
function sv_save(int $uid, string $wave, array $in, bool $submit): array
{
    if (!isset(SV_WAVES[$wave])) throw new RuntimeException('Đợt khảo sát không hợp lệ.');
    $old = sv_get($uid, $wave);
    if ($old && $old['submitted_at'] && !in_array($wave, sv_open_waves(), true)) throw new RuntimeException('Đợt này đã đóng.');
    $ans = []; $missing = [];
    $secs = SV_WAVES[$wave][1];
    if (in_array('bg', $secs, true)) {
        foreach (sv_def()['bg'] as $q) {
            $k = 'bg' . $q['n'];
            if (!$q['opts']) { $ans[$k] = mb_substr(trim((string)($in[$k] ?? '')), 0, 200); continue; }
            $v = (int)($in[$k] ?? 0);
            if ($v >= 1 && $v <= count($q['opts'])) $ans[$k] = $v; else $missing[] = 'Câu ' . $q['n'];
        }
    }
    foreach (sv_items($wave) as $it) {
        $raw = (string)($in[$it['code']] ?? '');
        if ($it['scale'] === 'abc') { if (in_array($raw, ['a', 'b', 'c'], true)) $ans[$it['code']] = $raw; else $missing[] = $it['code']; continue; }
        $v = (int)$raw;
        if (($v >= 1 && $v <= 5) || ($v === 0 && $raw === '0' && $it['na'])) $ans[$it['code']] = $v; else $missing[] = $it['code'];
    }
    if (in_array('open', $secs, true)) foreach (sv_def()['open'] as $i => $q) $ans['open' . ($i + 1)] = mb_substr(trim((string)($in['open' . ($i + 1)] ?? '')), 0, 1500);
    if ($submit && $missing) return ['ok' => false, 'missing' => $missing];
    $consent = isset($ans['bg14']) ? ((int)$ans['bg14'] === 1 ? 1 : 0) : ($old['consent'] ?? null);
    $data = ['answers' => json_encode($ans, JSON_UNESCAPED_UNICODE), 'consent' => $consent, 'submitted_at' => $submit ? date('Y-m-d H:i:s') : ($old['submitted_at'] ?? null)];
    if ($old) update('survey_responses', $data, 'id = ?', [$old['id']]);
    else insert('survey_responses', $data + ['user_id' => $uid, 'form' => 'A', 'wave' => $wave]);
    if ($submit) {
        // Lưu điểm và cảnh báo của hồ sơ gộp để giảng viên xem nhanh, xuất dữ liệu
        $p = sv_profile($uid);
        q("UPDATE survey_responses SET scores = ?, alerts = ? WHERE user_id = ? AND form = 'A' AND wave = ?",
            [json_encode($p['scores'] ?? []), json_encode(array_map(fn($a) => [$a['code'], $a['level'], $a['title']], $p['alerts'] ?? []), JSON_UNESCAPED_UNICODE), $uid, $wave]);
        // Báo giảng viên các lớp khi có cảnh báo mức cao
        $high = array_filter($p['alerts'] ?? [], fn($a) => $a['level'] === 'high');
        if ($high) {
            $tids = array_map('intval', array_column(rows('SELECT DISTINCT c.teacher_id FROM class_students cs JOIN classes c ON c.id = cs.class_id WHERE cs.student_id = ? AND c.teacher_id IS NOT NULL', [$uid]), 'teacher_id'));
            $name = (string)val('SELECT name FROM users WHERE id = ?', [$uid]);
            if ($tids) notify($tids, 'Cảnh báo thích ứng: ' . $name, implode(' · ', array_map(fn($a) => $a['title'], array_slice(array_values($high), 0, 3))), url('learner', ['id' => $uid]) . '#phieuA', 'warn');
        }
    }
    return ['ok' => true, 'missing' => $missing];
}

/** Mã nghiên cứu (bí danh) ổn định cho một sinh viên, không lộ danh tính */
function sv_code(int $uid): string
{
    $salt = setting('survey_salt');
    if ($salt === '') { $salt = bin2hex(random_bytes(8)); set_setting('survey_salt', $salt); }
    return 'SV' . strtoupper(substr(hash('sha256', $salt . '|' . $uid), 0, 8));
}

/** Thanh mức 1–5 */
function sv_bar(?float $v, bool $highGood = true): string
{
    if ($v === null) return '<span class="muted small">Chưa có</span>';
    [$lbl, $tone] = sv_band($v, $highGood);
    return '<span class="sv-bar sv-' . $tone . '"><i style="width:' . (int)round(($v - 1) / 4 * 100) . '%"></i></span> <b>' . number_format($v, 2, ',', '') . '</b> <small class="sv-t-' . $tone . '">' . e($lbl) . '</small>';
}

/** Danh sách cảnh báo (dùng cho sinh viên: $who = 'sv', giảng viên: 'gv') */
function sv_alerts_html(array $alerts, string $who = 'sv'): string
{
    if (!$alerts) return '<p class="muted small" style="margin:0">' . icon('check-circle') . ' Chưa có cảnh báo nào. ' . ($who === 'sv' ? 'Bạn đang có nền tảng học tập tốt, cứ giữ nhịp nhé!' : 'Sinh viên chưa có dấu hiệu cần can thiệp từ phiếu tự đánh giá.') . '</p>';
    $lvl = ['high' => ['Cần hỗ trợ ngay', 'bad'], 'mid' => ['Cần chú ý', 'warn'], 'info' => ['Lưu ý', 'info']];
    $br = ['content' => 'Nội dung', 'task' => 'Nhiệm vụ', 'support' => 'Hỗ trợ'];
    $h = '<div class="sv-alerts">';
    foreach ($alerts as $i => $a) {
        if ($i === 6) $h .= '<details class="sv-more"><summary class="btn btn-sm btn-ghost">Xem thêm ' . (count($alerts) - 6) . ' gợi ý</summary><div class="sv-alerts">';
        [$l, $t] = $lvl[$a['level']];
        $h .= '<div class="sv-alert sv-al-' . $t . '"><div class="sv-al-top"><span class="badge sv-b-' . $t . '">' . e($l) . '</span><b>' . e($a['title']) . '</b><span class="sv-al-br">' . e($br[$a['branch']] ?? '') . '</span></div>'
            . '<p class="small muted">' . e($a['why']) . '</p><p class="sv-al-tip">' . icon('lightbulb') . '<span>' . e($who === 'sv' ? $a['sv'] : $a['gv']) . '</span></p></div>';
    }
    return $h . (count($alerts) > 6 ? '</div></details>' : '') . '</div>';
}

/** Bảng điểm thang đo theo nhóm */
function sv_scores_html(array $sc): string
{
    $h = '<div class="sv-groups">';
    foreach (SV_GROUPS as $g => $gname) {
        $rows = array_filter(SV_CONSTRUCTS, fn($c, $k) => $c[1] === $g && isset($sc[$k]), ARRAY_FILTER_USE_BOTH);
        if (!$rows) continue;
        $h .= '<div class="sv-group"><h3>' . e($gname) . '</h3><table class="sv-sc">';
        foreach ($rows as $k => [$name, , $good]) $h .= '<tr><td>' . e($name) . ($good ? '' : ' <small class="muted">(thấp là tốt)</small>') . '</td><td>' . sv_bar((float)$sc[$k], $good) . '</td></tr>';
        $h .= '</table></div>';
    }
    return $h . '</div>';
}
