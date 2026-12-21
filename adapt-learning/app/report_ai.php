<?php
/**
 * Phân tích báo cáo học tập cá nhân: biểu đồ + lời phân tích từng mục, điểm mạnh, cần cải thiện, khuyến nghị, lời khích lệ, nhận xét chung.
 * - Có nguồn AI (Quản trị → Cài đặt → Nguồn AI, ví dụ khóa Gemini): AI viết dựa trên số liệu thật của em, lưu đệm để lần sau không gọi lại.
 * - Chưa có AI, AI bận, hoặc xuất cả lớp: hệ thống tự viết theo quy tắc từ cùng bộ số liệu.
 */
declare(strict_types=1);

const SR_LV = ['nb' => 'Nhận biết', 'th' => 'Thông hiểu', 'vd' => 'Vận dụng', 'vdc' => 'Vận dụng cao'];

/** Thời gian học và số ngày học theo từng tuần (tối đa 12 tuần gần nhất có hoạt động) */
function sr_weeks(int $sid, array $cdata): array
{
    $ids = [];
    foreach ($cdata as $c) foreach ($c['lessons'] as $l) $ids[] = (int)$l['id'];
    $w = [];
    if ($ids) foreach (rows('SELECT YEARWEEK(COALESCE(completed_at, last_view_at), 3) wk, MIN(DATE(COALESCE(completed_at, last_view_at))) d, SUM(seconds) s FROM lesson_progress WHERE user_id = ? AND lesson_id IN (' . in_list($ids) . ') AND COALESCE(completed_at, last_view_at) IS NOT NULL GROUP BY wk', array_merge([$sid], $ids)) as $r) $w[$r['wk']] = ['d' => $r['d'], 'sec' => (int)$r['s'], 'days' => 0, 'tests' => 0];
    foreach (rows('SELECT YEARWEEK(day, 3) wk, MIN(day) d, COUNT(*) n FROM study_days WHERE user_id = ? GROUP BY wk', [$sid]) as $r) { $w[$r['wk']] ??= ['d' => $r['d'], 'sec' => 0, 'days' => 0, 'tests' => 0]; $w[$r['wk']]['days'] = (int)$r['n']; }
    foreach (rows('SELECT YEARWEEK(submitted_at, 3) wk, MIN(DATE(submitted_at)) d, COUNT(*) n FROM quiz_attempts WHERE user_id = ? AND submitted_at IS NOT NULL GROUP BY wk', [$sid]) as $r) { $w[$r['wk']] ??= ['d' => $r['d'], 'sec' => 0, 'days' => 0, 'tests' => 0]; $w[$r['wk']]['tests'] = (int)$r['n']; }
    ksort($w);
    return array_slice(array_values($w), -12);
}

/** Bộ số liệu gọn của em (dùng cho cả AI lẫn quy tắc) */
function sr_brief(array $d, array $L, array $weeks): array
{
    $tot = array_sum(array_column($d['cdata'], 'total')); $dn = array_sum(array_column($d['cdata'], 'done'));
    $lv = [];
    foreach ($L['sum'] as $k => [$a, $n]) if ($n) $lv[$k] = ['ten' => SR_LV[$k], 'dung' => $a, 'tong' => $n, 'pct' => (int)round($a * 100 / $n)];
    $tests = [];
    foreach ($L['tests'] as $t) $tests[] = ['bai' => $t['title'], 'loai' => $t['kind'] === 'placement' ? 'đầu vào' : 'chương', 'ngay' => $t['at'] ? date('d/m', strtotime($t['at'])) : null, 'diem' => $t['score'],
        'muc' => array_map(fn($x) => $x[1] ? $x[0] . '/' . $x[1] : '-', $t['lv'])];
    $bh = [];
    foreach (BEHAVIORS as $k => [, $name]) { $b = $d['bh'][$k] ?? null; if ($b) $bh[] = ['ten' => $name, 'so_lieu' => $b['value'], 'diem' => $b['score'], 'muc' => $b['level'][0] ?? '']; }
    $dims = [];
    foreach ($d['model']['dims'] as $dm) $dims[] = ['ten' => $dm['name'], 'diem' => $dm['score'], 'muc' => $dm['level'] ?? '', 'nhan_dinh' => $dm['summary'] ?? ''];
    $lvName = ['yeu' => 'Yếu', 'tb' => 'Trung bình', 'kha' => 'Khá', 'gioi' => 'Giỏi'][$d['class']['level_tag'] ?? ''] ?? null;
    return [
        'ten' => $d['st']['name'], 'lop' => $d['class']['name'] ?? 'Tự học', 'lop_cap_do' => $lvName,
        'khoa' => implode('; ', array_map(fn($c) => $c['course']['title'], $d['cdata'])),
        'hoan_thanh' => ['bai' => $dn, 'tong' => $tot, 'pct' => $tot ? (int)round($dn * 100 / $tot) : 0],
        'thoi_gian_phut' => (int)round(array_sum(array_column($d['cdata'], 'seconds')) / 60),
        'diem_tong_hop' => $d['cr']['total'] ?? null,
        'ky_nang_dat' => array_sum(array_column($d['cdata'], 'outcome_ok')) . '/' . array_sum(array_column($d['cdata'], 'outcome_of')),
        'muc_nhan_thuc' => $lv, 'bai_kiem_tra' => $tests,
        'tuan' => array_map(fn($w) => ['tu' => date('d/m', strtotime($w['d'])), 'phut' => (int)round($w['sec'] / 60), 'ngay_hoc' => $w['days'], 'bai_kt' => $w['tests']], $weeks),
        'hanh_vi' => $bh, 'mo_hinh' => $dims, 'nhu_cau' => array_map(fn($n) => $n['title'], array_slice($d['needs'], 0, 5)),
    ];
}

/** Lời phân tích: AI nếu được phép và có nguồn AI, không thì quy tắc. Kết quả luôn cùng một dạng. */
function sr_analysis(array $d, array $L, array $weeks, bool $allowAi): array
{
    $b = sr_brief($d, $L, $weeks);
    $key = 'sr_ai:v1:' . $d['st']['id'] . ':' . md5(json_encode($b, JSON_UNESCAPED_UNICODE));
    if (function_exists('ai_ready') && ai_ready()) {
        $c = ai_cache_get($key);
        if ($c !== null && is_array($j = json_decode($c, true))) return $j + ['src' => 'ai'];
        if ($allowAi) {
            try {
                $sys = "Bạn là giáo viên Toán THCS giàu kinh nghiệm, viết phần phân tích cho BÁO CÁO KẾT QUẢ HỌC TẬP CÁ NHÂN gửi học sinh và phụ huynh."
                    . " Chỉ dựa trên số liệu được cung cấp, không bịa thêm số. Văn phong tiếng Việt chuẩn, ấm áp, cụ thể, gọi học sinh là \"em\"."
                    . " Mỗi đoạn phân tích phải nêu con số cụ thể, ý nghĩa của nó và việc nên làm tiếp. Không dùng markdown, không dùng LaTeX.";
                $ask = "Số liệu học tập (JSON):\n" . json_encode($b, JSON_UNESCAPED_UNICODE)
                    . "\n\nTrả về JSON đúng các khóa sau (mọi giá trị là chuỗi tiếng Việt, trừ các mảng):\n"
                    . '{"tong_hop":"phân tích kết quả tổng hợp, 4-5 câu","nhan_thuc":"phân tích 4 mức nhận thức và điểm các bài kiểm tra, xu hướng tiến bộ so với bài đầu vào, chương mạnh/yếu, 5-6 câu",'
                    . '"qua_trinh":"phân tích nhịp học theo tuần, thời gian, mức hoàn thành bài, 4-5 câu","hanh_vi":"phân tích 10 hành vi học tập: hành vi tốt, hành vi cần cải thiện, 4-5 câu",'
                    . '"mo_hinh":"phân tích mô hình người học 6 chiều, 3-4 câu","diem_manh":["3-4 điểm mạnh, mỗi ý 1 câu có số liệu"],"can_cai_thien":["3-4 điểm cần cải thiện, mỗi ý 1 câu có số liệu"],'
                    . '"khuyen_nghi":[{"viec":"việc cần làm ngắn gọn","cach":"cách làm cụ thể trong 2-4 tuần tới, 1-2 câu"}] (4-5 mục),'
                    . '"phu_huynh":"gợi ý cho phụ huynh đồng hành, 2-3 câu","khich_le":"lời nhắn động viên gửi em, chân thành, 3-4 câu","nhan_xet_chung":"nhận xét chung của giáo viên, 160-230 từ, 2 đoạn, tổng kết cả quá trình và định hướng"}';
                $r = ai_call('student_report', $sys, [['role' => 'user', 'text' => $ask]], ['json' => true, 'temperature' => 0.5, 'max_tokens' => 4000, 'timeout' => 50, 'no_quota' => true]);
                $j = ai_json($r['text']);
                $need = ['tong_hop', 'nhan_thuc', 'qua_trinh', 'hanh_vi', 'mo_hinh', 'diem_manh', 'can_cai_thien', 'khuyen_nghi', 'phu_huynh', 'khich_le', 'nhan_xet_chung'];
                if (count(array_intersect($need, array_keys($j))) === count($need)) {
                    ai_cache_put($key, json_encode($j, JSON_UNESCAPED_UNICODE));
                    return $j + ['src' => 'ai'];
                }
            } catch (Throwable $e) { log_error($e); }
        }
    }
    return sr_rules($b) + ['src' => 'rules'];
}

/* ---------------- Viết theo quy tắc (khi chưa có AI) ---------------- */

function sr_f(?float $v): string { return $v === null ? '—' : rtrim(rtrim(number_format($v, 1, ',', ''), '0'), ','); }

function sr_rules(array $b): array
{
    $name = $b['ten']; $first = trim((string)preg_replace('/^.*\s/u', '', $name)) ?: $name;
    $hp = $b['hoan_thanh']['pct']; $done = $b['hoan_thanh']['bai']; $tot = $b['hoan_thanh']['tong'];
    $min = $b['thoi_gian_phut']; $hours = $min >= 60 ? intdiv($min, 60) . ' giờ ' . ($min % 60 ? $min % 60 . ' phút' : '') : $min . ' phút';
    $score = $b['diem_tong_hop'] !== null ? (float)$b['diem_tong_hop'] : null;
    $lv = $b['muc_nhan_thuc'];
    $chap = array_values(array_filter($b['bai_kiem_tra'], fn($t) => $t['loai'] === 'chương' && $t['diem'] !== null));
    $pl = array_values(array_filter($b['bai_kiem_tra'], fn($t) => $t['loai'] === 'đầu vào'))[0] ?? null;
    $avg = $chap ? array_sum(array_column($chap, 'diem')) / count($chap) : null;
    $best = $chap ? array_reduce($chap, fn($c, $t) => !$c || $t['diem'] > $c['diem'] ? $t : $c) : null;
    $worst = $chap ? array_reduce($chap, fn($c, $t) => !$c || $t['diem'] < $c['diem'] ? $t : $c) : null;
    $half = intdiv(count($chap), 2);
    $early = $half ? array_sum(array_column(array_slice($chap, 0, $half), 'diem')) / $half : null;
    $late = $half ? array_sum(array_column(array_slice($chap, -$half), 'diem')) / $half : null;
    $weeks = $b['tuan']; $nw = count($weeks);
    $wMin = $nw ? (int)round(array_sum(array_column($weeks, 'phut')) / $nw) : 0;
    $wDays = $nw ? array_sum(array_column($weeks, 'ngay_hoc')) / $nw : 0;
    $last3 = array_slice($weeks, -3); $prev3 = array_slice($weeks, -6, 3);
    $l3 = $last3 ? array_sum(array_column($last3, 'ngay_hoc')) : 0; $p3 = $prev3 ? array_sum(array_column($prev3, 'ngay_hoc')) : 0;
    $bh = array_values(array_filter($b['hanh_vi'], fn($x) => $x['diem'] !== null));
    usort($bh, fn($a, $c) => $c['diem'] <=> $a['diem']);
    $bhGood = array_slice(array_filter($bh, fn($x) => $x['diem'] >= 60), 0, 3);
    $bhWeak = array_slice(array_reverse(array_filter($bh, fn($x) => $x['diem'] < 50)), 0, 3);
    $noData = array_column(array_filter($b['hanh_vi'], fn($x) => $x['diem'] === null), 'ten');
    $dims = array_values(array_filter($b['mo_hinh'], fn($x) => $x['diem'] !== null));
    usort($dims, fn($a, $c) => $c['diem'] <=> $a['diem']);
    $lvStrong = null; foreach ($lv as $k => $x) if ($lvStrong === null || $x['pct'] > $lv[$lvStrong]['pct']) $lvStrong = $k;
    $lvSorted = $lv; uasort($lvSorted, fn($a, $c) => $a['pct'] <=> $c['pct']);
    $lvWeak = $lvSorted ? array_key_first($lvSorted) : null;
    $rank = $score === null ? null : ($score >= 8 ? 'Giỏi' : ($score >= 6.5 ? 'Khá' : ($score >= 5 ? 'Trung bình' : 'Yếu')));

    // Kết quả tổng hợp
    $t1 = "Đến thời điểm báo cáo, em {$name} đã hoàn thành {$done}/{$tot} bài của khóa học ({$hp}%), với tổng thời gian học khoảng {$hours}.";
    $ord = ['Yếu' => 0, 'Trung bình' => 1, 'Khá' => 2, 'Giỏi' => 3];
    $cmp = $b['lop_cap_do'] && $rank ? $ord[$rank] <=> ($ord[$b['lop_cap_do']] ?? 0) : null;
    $t1 .= $score !== null ? " Điểm tổng hợp hiện đạt " . sr_f($score) . "/10, xếp loại {$rank}" . ($cmp === null ? '' : ($cmp === 0 ? ", đúng với mức lớp {$b['lop_cap_do']} em đang học" : ($cmp > 0 ? ", cao hơn mức lớp {$b['lop_cap_do']} em đang học — nếu giữ phong độ ở các bài tiếp theo, em sẽ được chuyển lên lớp cao hơn" : ", thấp hơn mức lớp {$b['lop_cap_do']} em đang học, em cần cố gắng để theo kịp lớp"))) . '.' : ' Hệ thống chưa đủ dữ liệu để tính điểm tổng hợp.';
    $t1 .= $hp >= 80 ? ' Tiến độ rất tốt, em gần như theo kịp toàn bộ chương trình.' : ($hp >= 50 ? ' Tiến độ ở mức khá; nếu duy trì nhịp hiện tại em sẽ kịp hoàn thành khóa học đúng hạn.' : ' Tiến độ còn chậm so với lịch của khóa, em cần tăng số buổi học mỗi tuần để không bị dồn bài cuối kỳ.');
    $t1 .= " Em đã đạt chuẩn {$b['ky_nang_dat']} kỹ năng đầu ra; các kỹ năng còn lại sẽ được hệ thống tiếp tục giao luyện tập.";

    // 4 mức nhận thức
    $parts = [];
    foreach ($lv as $k => $x) $parts[] = "{$x['ten']} {$x['pct']}% ({$x['dung']}/{$x['tong']} câu)";
    $t2 = $lv ? 'Trên các bài kiểm tra chương, tỉ lệ làm đúng của em lần lượt là: ' . implode(', ', $parts) . '.' : 'Em chưa làm bài kiểm tra chương nào nên chưa có số liệu theo mức nhận thức.';
    if ($lvWeak && $lvStrong && $lvWeak !== $lvStrong) $t2 .= " Em làm tốt nhất ở mức {$lv[$lvStrong]['ten']}" . ($lv[$lvStrong]['pct'] >= 80 ? ' (đã vững)' : ' nhưng vẫn chưa thật chắc') . "; mức {$lv[$lvWeak]['ten']} là chỗ em còn mất điểm nhiều nhất, đây là trọng tâm cần luyện trong thời gian tới.";
    if ($avg !== null) $t2 .= ' Điểm trung bình các bài kiểm tra chương là ' . sr_f(round($avg, 1)) . '/10' . ($best && $worst && $best['bai'] !== $worst['bai'] ? ", cao nhất ở chương \"{$best['bai']}\" (" . sr_f($best['diem']) . " điểm), thấp nhất ở chương \"{$worst['bai']}\" (" . sr_f($worst['diem']) . ' điểm).' : '.');
    if ($pl && $avg !== null) { $dlt = round($avg - (float)$pl['diem'], 1); $t2 .= ' So với bài kiểm tra đầu vào (' . sr_f($pl['diem']) . '/10), ' . ($dlt >= 0.5 ? 'kết quả hiện tại đã tăng ' . sr_f($dlt) . ' điểm, cho thấy em tiến bộ rõ.' : ($dlt <= -0.5 ? 'kết quả hiện tại thấp hơn ' . sr_f(-$dlt) . ' điểm, một phần vì kiến thức các chương sau khó hơn; em cần ôn lại kỹ phần nền tảng.' : 'kết quả vẫn ổn định ở mức tương đương.')); }
    if ($early !== null && $late !== null) $t2 .= $late - $early >= 0.5 ? ' Điểm các bài gần đây cao hơn các bài đầu khóa, xu hướng đang đi lên.' : ($early - $late >= 0.5 ? ' Điểm các bài gần đây thấp hơn đầu khóa, em cần chú ý các chương mới vì độ khó tăng dần.' : ' Điểm giữa các chương khá đều, em giữ được phong độ ổn định.');

    // Quá trình học theo tuần
    $t3 = $nw ? "Trong {$nw} tuần có hoạt động gần nhất, mỗi tuần em học trung bình khoảng {$wMin} phút và " . sr_f(round($wDays, 1)) . ' ngày.' : 'Chưa có đủ dữ liệu thời gian học theo tuần.';
    if ($nw) $t3 .= $wDays >= 3 ? ' Nhịp học đều đặn, đây là thói quen rất tốt để ghi nhớ lâu.' : ($wDays >= 2 ? ' Nhịp học ở mức chấp nhận được; tăng lên 3 – 4 buổi ngắn mỗi tuần sẽ giúp em nhớ bài tốt hơn là học dồn.' : ' Số buổi học mỗi tuần còn ít, em nên chia nhỏ thời gian để học đều hơn, mỗi buổi 20 – 30 phút.');
    if ($last3 && $prev3) $t3 .= $l3 > $p3 ? ' Ba tuần gần đây em học nhiều hơn ba tuần trước đó, động lực đang tăng.' : ($l3 < $p3 ? ' Ba tuần gần đây số ngày học giảm so với trước, em cần lấy lại nhịp học.' : ' Số ngày học ba tuần gần đây giữ ổn định so với trước.');
    $t3 .= $hp < 100 ? ' Các bài còn lại của khóa nên được hoàn thành theo đúng thứ tự chương để không hổng kiến thức nối tiếp.' : '';

    // 10 hành vi
    $t4 = $bhGood ? 'Những hành vi học tập em làm tốt: ' . implode('; ', array_map(fn($x) => mb_strtolower($x['ten']) . " ({$x['so_lieu']}, {$x['diem']}/100)", $bhGood)) . '.' : 'Hệ thống chưa ghi nhận hành vi học tập nào ở mức tốt.';
    if ($bhWeak) $t4 .= ' Các hành vi cần cải thiện: ' . implode('; ', array_map(fn($x) => mb_strtolower($x['ten']) . " ({$x['so_lieu']})", $bhWeak)) . '.';
    if ($noData) $t4 .= ' Một số hành vi chưa có dữ liệu (' . mb_strtolower(implode(', ', array_slice($noData, 0, 3))) . ') vì lớp chưa tổ chức hoạt động tương ứng.';
    $t4 .= ' Hành vi tự luyện tập, hỏi thầy AI khi vướng và tự đánh giá sau mỗi chương là ba thói quen giúp học Toán tiến bộ nhanh nhất.';

    // Mô hình người học
    $t5 = $dims ? 'Trong mô hình người học, chiều mạnh nhất của em là "' . mb_strtolower($dims[0]['ten']) . "\" ({$dims[0]['diem']} điểm, {$dims[0]['muc']})" . (count($dims) > 1 ? ', chiều cần quan tâm nhất là "' . mb_strtolower(end($dims)['ten']) . '" (' . end($dims)['diem'] . ' điểm): ' . mb_strtolower(rtrim(end($dims)['nhan_dinh'], '.')) . '.' : '.') : 'Mô hình người học chưa đủ dữ liệu.';
    $t5 .= ' Giáo viên dùng mô hình này để chọn mức đề, thời điểm nhắc học và hình thức hỗ trợ phù hợp riêng cho em.';

    // Điểm mạnh / cần cải thiện
    $strong = [];
    $sv = $lvStrong ? ($lv[$lvStrong]['pct'] >= 80 ? 'Nắm vững kiến thức' : ($lv[$lvStrong]['pct'] >= 60 ? 'Làm khá tốt các câu' : 'Làm tốt nhất các câu')) . " ở mức {$lv[$lvStrong]['ten']}" : '';
    if ($lvStrong) $strong[] = "{$sv} ({$lv[$lvStrong]['pct']}% câu đúng).";
    if ($best) $strong[] = "Làm tốt nhất chương \"{$best['bai']}\" với " . sr_f($best['diem']) . '/10.';
    if ($hp >= 50) $strong[] = "Hoàn thành {$hp}% khóa học, theo được lịch học của lớp.";
    foreach (array_slice($bhGood, 0, 2) as $x) $strong[] = "Tốt ở hành vi \"" . mb_strtolower($x['ten']) . "\" ({$x['so_lieu']}).";
    $weak = [];
    if ($lvWeak && ($lv[$lvWeak]['pct'] ?? 100) < 80) $weak[] = "Mức {$lv[$lvWeak]['ten']} mới đạt {$lv[$lvWeak]['pct']}%, cần luyện thêm dạng bài này.";
    if ($worst && $best && $worst['bai'] !== $best['bai'] && $worst['diem'] < 8) $weak[] = "Chương \"{$worst['bai']}\" điểm còn thấp (" . sr_f($worst['diem']) . '/10), nên ôn lại.';
    if ($hp < 80) $weak[] = 'Còn ' . ($tot - $done) . ' bài chưa hoàn thành trong khóa học.';
    foreach (array_slice($bhWeak, 0, 2) as $x) $weak[] = "Hành vi \"" . mb_strtolower($x['ten']) . "\" còn yếu ({$x['so_lieu']}).";

    // Khuyến nghị
    $rec = [];
    if ($lvWeak) $rec[] = ['viec' => "Luyện mức {$lv[$lvWeak]['ten']}", 'cach' => 'Mỗi tuần làm thêm 1 đề luyện tập của lớp, xem kỹ lời giải các câu sai và làm lại sau 2 ngày.'];
    if ($worst && $worst['diem'] < 8) $rec[] = ['viec' => "Ôn lại chương \"{$worst['bai']}\"", 'cach' => 'Đọc lại bài học, chép tóm tắt công thức ra vở, rồi làm lại bài kiểm tra chương để vượt mức 8 điểm.'];
    elseif ($avg !== null && $avg >= 8) $rec[] = ['viec' => 'Thử sức đề nâng cao', 'cach' => 'Mỗi tuần làm thêm 3 – 5 câu vận dụng cao hoặc đề ôn thi vào lớp 10, ghi lại cách giải hay vào sổ tay.'];
    $rec[] = ['viec' => 'Giữ nhịp học đều', 'cach' => 'Học 4 buổi mỗi tuần, mỗi buổi 25 – 30 phút, cố định giờ học buổi tối để tạo thói quen.'];
    $rec[] = ['viec' => 'Hỏi thầy AI khi vướng', 'cach' => 'Khi làm sai, bấm "Gợi ý" hoặc hỏi thầy AI giảng lại theo cách khác trước khi xem đáp án.'];
    if ($hp < 100) $rec[] = ['viec' => 'Hoàn thành các bài còn lại', 'cach' => 'Mỗi tuần hoàn thành ít nhất 2 bài mới theo thứ tự chương, làm bài kiểm tra ngay sau khi học xong chương.'];

    $ph = 'Phụ huynh có thể cùng em đặt lịch học cố định trong tuần, hỏi em tóm tắt lại bài vừa học và động viên khi em làm lại bài chưa đạt.'
        . ($lvWeak ? " Phần cần quan tâm nhất hiện nay là các câu ở mức {$lv[$lvWeak]['ten']}." : '');
    $kl = $score !== null && $score >= 8
        ? "{$first} ơi, kết quả của em thật đáng tự hào! Em đã chứng minh mình có thể chinh phục cả những câu khó. Hãy giữ sự chăm chỉ này và thử thách bản thân với các bài vận dụng cao nhé. Thầy cô tin em sẽ còn tiến xa hơn nữa!"
        : ($score !== null && $score >= 6.5
            ? "{$first} ơi, em đang tiến bộ từng ngày và đã làm rất tốt phần kiến thức cơ bản. Chỉ cần thêm một chút kiên trì với các bài vận dụng, em hoàn toàn có thể vươn lên lớp Giỏi. Cố lên em nhé, thầy cô luôn đồng hành cùng em!"
            : "{$first} ơi, mỗi bài em hoàn thành là một bước tiến, và thầy cô đã thấy sự cố gắng của em. Đừng ngại sai, vì mỗi lần sai là một lần em hiểu bài sâu hơn. Hãy học đều mỗi ngày một chút, em sẽ thấy Toán dễ hơn rất nhiều. Cố lên em nhé!");

    $nx = "Trong thời gian qua, em {$name} đã tham gia khóa học " . ($b['khoa'] ?: '') . " với tinh thần " . ($wDays >= 3 ? 'chăm chỉ và đều đặn' : ($wDays >= 2 ? 'khá nghiêm túc' : 'cố gắng nhưng chưa thật đều đặn')) . ". Em đã hoàn thành {$hp}% chương trình"
        . ($score !== null ? ', đạt điểm tổng hợp ' . sr_f($score) . "/10 (xếp loại {$rank})" : '') . ($lvStrong ? ', ' . mb_strtolower(mb_substr($sv, 0, 1)) . mb_substr($sv, 1) : '') . ($best ? " và làm tốt nhất ở chương \"{$best['bai']}\"" : '') . '. '
        . ($pl && $avg !== null && $avg - (float)$pl['diem'] >= 0.5 ? 'So với lúc bắt đầu khóa học, em đã tiến bộ rõ rệt về điểm số. ' : '')
        . 'Thầy cô ghi nhận sự cố gắng và ý thức học tập của em.' . "\n\n"
        . 'Trong giai đoạn tới, em cần ' . ($lvWeak ? "tập trung luyện các câu ở mức {$lv[$lvWeak]['ten']}, " : '') . ($worst && $worst['diem'] < 8 ? "ôn lại chương \"{$worst['bai']}\", " : '')
        . 'duy trì lịch học 3 – 4 buổi mỗi tuần và chủ động hỏi khi chưa hiểu. Hệ thống sẽ tiếp tục giao bài luyện tập vừa sức, xếp từ dễ đến khó; khi em làm tốt liên tiếp ba bài, em sẽ được chuyển lên lớp cao hơn. '
        . 'Mong gia đình tiếp tục đồng hành, nhắc nhở và động viên để em giữ vững nhịp học và đạt kết quả cao hơn ở cuối khóa.';

    return ['tong_hop' => $t1, 'nhan_thuc' => $t2, 'qua_trinh' => $t3, 'hanh_vi' => $t4, 'mo_hinh' => $t5,
        'diem_manh' => array_slice($strong, 0, 4), 'can_cai_thien' => array_slice($weak ?: ['Tiếp tục duy trì phong độ và thử sức với các câu vận dụng cao.'], 0, 4),
        'khuyen_nghi' => array_slice($rec, 0, 5), 'phu_huynh' => $ph, 'khich_le' => $kl, 'nhan_xet_chung' => $nx];
}

/* ---------------- Biểu đồ SVG (in sắc nét) ---------------- */

/** Cột điểm từng bài kiểm tra, có vạch 5 và 8 điểm */
function sr_chart_scores(array $tests): string
{
    $tests = array_values(array_filter($tests, fn($t) => $t['score'] !== null));
    if (!$tests) return '';
    $W = 680; $H = 190; $l = 34; $r = 10; $t = 14; $bt = 40; $n = count($tests);
    $cw = ($W - $l - $r) / $n; $bw = min(46, $cw * .58);
    $y = fn($v) => $t + ($H - $t - $bt) * (1 - $v / 10);
    $s = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" class="sr-chart" role="img" aria-label="Điểm các bài kiểm tra">';
    foreach ([0, 5, 8, 10] as $g) $s .= '<line x1="' . $l . '" x2="' . ($W - $r) . '" y1="' . $y($g) . '" y2="' . $y($g) . '" class="' . ($g === 5 ? 'g5' : ($g === 8 ? 'g8' : 'gl')) . '"/><text x="' . ($l - 6) . '" y="' . ($y($g) + 4) . '" class="ax" text-anchor="end">' . $g . '</text>';
    $pts = []; $ci = 0;
    foreach ($tests as $i => $tt) {
        $cx = $l + $cw * $i + $cw / 2; $v = (float)$tt['score']; $yy = $y($v);
        if ($tt['kind'] !== 'placement') $ci++;
        $cls = $tt['kind'] === 'placement' ? 'b-pl' : ($v >= 8 ? 'b-g' : ($v >= 5 ? 'b-b' : 'b-r'));
        $s .= '<rect x="' . round($cx - $bw / 2, 1) . '" y="' . round($yy, 1) . '" width="' . round($bw, 1) . '" height="' . round($y(0) - $yy, 1) . '" rx="5" class="' . $cls . '"/>';
        $s .= '<text x="' . round($cx, 1) . '" y="' . round($yy - 5, 1) . '" class="vl" text-anchor="middle">' . sr_f($v) . '</text>';
        $lab = $tt['kind'] === 'placement' ? 'Đầu vào' : 'Chương ' . $ci;
        $s .= '<text x="' . round($cx, 1) . '" y="' . ($H - $bt + 16) . '" class="lb" text-anchor="middle">' . e($lab) . '</text>';
        if ($tt['at']) $s .= '<text x="' . round($cx, 1) . '" y="' . ($H - $bt + 29) . '" class="lb2" text-anchor="middle">' . date('d/m', strtotime($tt['at'])) . '</text>';
        $pts[] = round($cx, 1) . ',' . round($yy, 1);
    }
    $cp = array_values(array_filter($pts, fn($k) => $tests[$k]['kind'] !== 'placement', ARRAY_FILTER_USE_KEY));
    if (count($cp) > 1) $s .= '<polyline points="' . implode(' ', $cp) . '" class="trend"/>';
    return $s . '</svg>';
}

/** Cột thời gian học mỗi tuần + chấm số ngày học */
function sr_chart_weeks(array $weeks): string
{
    if (!$weeks) return '';
    $W = 680; $H = 170; $l = 40; $r = 34; $t = 14; $bt = 30; $n = count($weeks);
    $max = max(60, max(array_map(fn($w) => (int)round($w['sec'] / 60), $weeks)));
    $max = (int)(ceil($max / 30) * 30);
    $cw = ($W - $l - $r) / $n; $bw = min(36, $cw * .55);
    $y = fn($v) => $t + ($H - $t - $bt) * (1 - $v / $max);
    $y7 = fn($v) => $t + ($H - $t - $bt) * (1 - $v / 7);
    $s = '<svg viewBox="0 0 ' . $W . ' ' . $H . '" class="sr-chart" role="img" aria-label="Thời gian học theo tuần">';
    foreach ([0, $max / 2, $max] as $g) $s .= '<line x1="' . $l . '" x2="' . ($W - $r) . '" y1="' . $y($g) . '" y2="' . $y($g) . '" class="gl"/><text x="' . ($l - 6) . '" y="' . ($y($g) + 4) . '" class="ax" text-anchor="end">' . (int)$g . '\'</text>';
    foreach ([0, 3.5, 7] as $g) $s .= '<text x="' . ($W - $r + 6) . '" y="' . ($y7($g) + 4) . '" class="ax ax2">' . sr_f($g) . 'n</text>';
    $pts = [];
    foreach ($weeks as $i => $w) {
        $cx = $l + $cw * $i + $cw / 2; $m = (int)round($w['sec'] / 60); $yy = $y($m);
        $s .= '<rect x="' . round($cx - $bw / 2, 1) . '" y="' . round($yy, 1) . '" width="' . round($bw, 1) . '" height="' . round($y(0) - $yy, 1) . '" rx="4" class="b-w"/>';
        if ($m) $s .= '<text x="' . round($cx, 1) . '" y="' . round($yy - 4, 1) . '" class="vl sm" text-anchor="middle">' . $m . '\'</text>';
        $s .= '<text x="' . round($cx, 1) . '" y="' . ($H - $bt + 15) . '" class="lb2" text-anchor="middle">' . date('d/m', strtotime($w['d'])) . '</text>';
        $pts[] = [round($cx, 1), round($y7($w['days']), 1)];
    }
    $s .= '<polyline points="' . implode(' ', array_map(fn($p) => $p[0] . ',' . $p[1], $pts)) . '" class="days"/>';
    foreach ($pts as $p) $s .= '<circle cx="' . $p[0] . '" cy="' . $p[1] . '" r="3.2" class="dd"/>';
    return $s . '</svg>';
}

/** Hộp phân tích dưới mỗi mục */
function sr_box(string $text, string $src, string $title = 'Phân tích'): string
{
    if (trim($text) === '') return '';
    $paras = array_filter(array_map('trim', preg_split("/\n\s*\n|\n/", $text)));
    return '<div class="sr-ana"><div class="sr-ana-h">' . ($src === 'ai' ? '✨ ' : '💡 ') . e($title) . '<span>' . ($src === 'ai' ? 'AI phân tích từ dữ liệu học tập' : 'Hệ thống tự phân tích từ dữ liệu học tập') . '</span></div>'
        . implode('', array_map(fn($p) => '<p>' . e($p) . '</p>', $paras)) . '</div>';
}
