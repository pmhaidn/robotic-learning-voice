<?php
/**
 * Thời gian khóa học và giấy chứng nhận hoàn thành.
 * - Mỗi khóa học có ngày bắt đầu – kết thúc: trước ngày bắt đầu chưa mở, sau ngày kết thúc khóa đóng (không học, không làm bài kiểm tra mới).
 * - Hết hạn (hoặc giáo viên bấm "Kết thúc khóa"), hệ thống chốt điểm và cấp giấy chứng nhận cho học viên đạt tiêu chí:
 *   tiến độ ≥ ngưỡng (mặc định 80%) và điểm tổng kết ≥ ngưỡng (mặc định 5,0).
 * - Điểm tổng kết = bài kiểm tra trong khóa 30% · đề thi 40% · bài tập 30% (phần nào khóa không có thì chia lại trọng số);
 *   bài kiểm tra, đề, bài tập được giao mà không làm tính 0 điểm.
 * - Xếp loại: Xuất sắc ≥ 9 · Giỏi ≥ 8 · Khá ≥ 6,5 · Trung bình ≥ 5.
 * - Mỗi giấy có mã riêng, ai cũng tra được tại trang xác thực (quét mã QR in trên giấy).
 */
declare(strict_types=1);

const CERT_RANKS = [[9.0, 'Xuất sắc', 'gold'], [8.0, 'Giỏi', 'gold'], [6.5, 'Khá', 'silver'], [5.0, 'Trung bình', 'bronze']];

/**
 * Bậc giấy khen (Toán Thích Ứng): mỗi bậc một màu, một kiểu giấy riêng.
 * key => [điểm từ, xếp loại, tên giấy, dòng phụ, chữ trên ruy băng, huy chương, số sao]
 */
const CERT_TIERS = [
    'dacbiet' => [9.5, 'Xuất sắc đặc biệt', 'Bằng khen', 'Thành tích học tập xuất sắc đặc biệt', 'XUẤT SẮC ĐẶC BIỆT', 'gold', 3],
    'xuatsac' => [9.0, 'Xuất sắc', 'Giấy khen', 'Thành tích học tập xuất sắc', 'XẾP LOẠI: XUẤT SẮC', 'gold', 3],
    'gioi2'   => [8.5, 'Giỏi', 'Giấy khen', 'Thành tích học tập giỏi', 'XẾP LOẠI: GIỎI ★★', 'ruby', 2],
    'gioi1'   => [8.0, 'Giỏi', 'Giấy khen', 'Thành tích học tập giỏi', 'XẾP LOẠI: GIỎI ★', 'coral', 1],
    'kha'     => [6.5, 'Khá', 'Giấy chứng nhận', 'Hoàn thành khóa học', 'XẾP LOẠI: KHÁ', 'silver', 0],
    'tb'      => [5.0, 'Trung bình', 'Giấy chứng nhận', 'Hoàn thành khóa học', 'XẾP LOẠI: TRUNG BÌNH', 'bronze', 0],
    'nolu'    => [0.0, 'Ghi nhận nỗ lực', 'Giấy ghi nhận', 'Tinh thần nỗ lực học tập', 'GHI NHẬN NỖ LỰC', 'violet', 0],
];

/** Màu hoa văn góc, biểu trưng (ánh kim) của từng bậc: tối → sáng → vừa → sáng → tối */
const CERT_METAL = [
    'dacbiet' => ['#a8781c', '#fff4c2', '#e2b444', '#fff8dc', '#b8862b'],
    'xuatsac' => ['#9a7020', '#f7df8f', '#d4af37', '#fff3c4', '#9a7020'],
    'gioi2'   => ['#8f0a1c', '#ff9aa6', '#d6203a', '#ffd1d7', '#8f0a1c'],
    'gioi1'   => ['#9a3204', '#ffb98a', '#f0641e', '#ffe0c8', '#9a3204'],
    'kha'     => ['#4a5568', '#e9edf3', '#8a96a8', '#ffffff', '#4a5568'],
    'tb'      => ['#6b3d1e', '#f0c08d', '#b0703c', '#ffe4c4', '#6b3d1e'],
    'nolu'    => ['#4a1fb3', '#d0bfff', '#845ef7', '#f3edff', '#4a1fb3'],
];

/** Bậc giấy theo điểm tổng kết (null = khóa không có bài chấm điểm → bậc Khá "Hoàn thành") */
function cert_tier_of(?float $score): string
{
    if ($score === null) return 'kha';
    foreach (CERT_TIERS as $k => $t) if ($score >= $t[0] - 0.0001) return $k;
    return 'nolu';
}

/** Bậc của một giấy đã cấp (giấy cũ chưa lưu bậc thì suy từ điểm / xếp loại) */
function cert_tier(array $c): string
{
    if (!empty($c['tier']) && isset(CERT_TIERS[$c['tier']])) return $c['tier'];
    if ($c['rank_label'] === 'Ghi nhận nỗ lực') return 'nolu';
    return cert_tier_of((float)$c['score']);
}

/** Xếp loại theo điểm tổng kết thang 10; null = không có điểm (khóa không có bài chấm điểm) */
function cert_rank(?float $s): array
{
    if ($s === null) return ['Hoàn thành', 'gold'];
    foreach (CERT_RANKS as [$min, $label, $tone]) if ($s >= $min - 0.0001) return [$label, $tone];
    return ['Chưa đạt', 'none'];
}

function cert_tone(string $rank): string
{
    foreach (CERT_RANKS as [, $label, $tone]) if ($label === $rank) return $tone;
    return 'gold';
}

/* ---------------- Thời gian khóa học ---------------- */

/** Trạng thái thời gian: upcoming (chưa mở) · open (đang học) · ended (đã kết thúc) */
function course_window(array $co): string
{
    $now = time();
    if (!empty($co['starts_at']) && $now < strtotime($co['starts_at'])) return 'upcoming';
    if (!empty($co['ends_at']) && $now > strtotime($co['ends_at'])) return 'ended';
    return 'open';
}

/** "Ngày 18 tháng 11 năm 2026" */
function vn_date_long(?string $dt): string
{
    $t = $dt ? strtotime($dt) : time();
    return 'Ngày ' . date('d', $t) . ' tháng ' . date('m', $t) . ' năm ' . date('Y', $t);
}

function course_dates_text(array $co): string
{
    if (empty($co['starts_at']) && empty($co['ends_at'])) return 'Chưa đặt thời gian';
    return vn_date($co['starts_at'] ?? null) . ' – ' . vn_date($co['ends_at'] ?? null);
}

/** Thời gian mặc định cho khóa mới: bắt đầu hôm nay 7:00, kết thúc sau 15 tuần (một học kỳ) lúc 23:59 */
function course_default_term(int $weeks = 15): array
{
    return ['starts_at' => date('Y-m-d 07:00:00'), 'ends_at' => date('Y-m-d 23:59:00', strtotime('+' . $weeks . ' weeks'))];
}

/** Số ngày còn lại tới khi kết thúc (làm tròn lên); null nếu không có ngày kết thúc */
function course_days_left(array $co): ?int
{
    if (empty($co['ends_at'])) return null;
    return (int)ceil((strtotime($co['ends_at']) - time()) / 86400);
}

/** Nhãn trạng thái thời gian (dùng ở danh sách khóa học, đầu trang khóa học) */
function course_window_badge(array $co): string
{
    $w = course_window($co);
    if ($w === 'upcoming') return '<span class="badge b-blue">' . icon('clock') . 'Mở ngày ' . e(vn_date($co['starts_at'])) . '</span>';
    if ($w === 'ended') return '<span class="badge">' . icon('lock') . 'Đã kết thúc ' . e(vn_date($co['ends_at'])) . '</span>';
    $d = course_days_left($co);
    if ($d === null) return '';
    if ($d <= 7) return '<span class="badge b-amber">' . icon('clock') . ($d <= 1 ? 'Kết thúc hôm nay' : 'Còn ' . $d . ' ngày') . '</span>';
    return '<span class="badge b-green">' . icon('calendar') . 'Đến ' . e(vn_date($co['ends_at'])) . '</span>';
}

/** Học viên có bị chặn học khóa này không: trả câu thông báo, hoặc null nếu đang mở */
function course_gate(int $courseId): ?string
{
    $co = row('SELECT id, title, starts_at, ends_at FROM courses WHERE id = ?', [$courseId]);
    if (!$co) return null;
    $w = course_window($co);
    if ($w === 'upcoming') return 'Khóa học "' . $co['title'] . '" bắt đầu lúc ' . vn_date($co['starts_at'], true) . '. Em quay lại khi khóa học mở nhé.';
    if ($w === 'ended') return 'Khóa học "' . $co['title'] . '" đã kết thúc lúc ' . vn_date($co['ends_at'], true) . '. Bài học đã đóng; em xem kết quả và giấy chứng nhận ở trang khóa học.';
    return null;
}

/* ---------------- Đánh giá, cấp giấy ---------------- */

/** Học viên của khóa: qua lớp được giao (kèm lớp) hoặc tự ghi danh */
function cert_course_students(int $courseId): array
{
    $out = [];
    foreach (rows("SELECT u.id, u.name, MAX(cl.id) class_id FROM class_courses cc JOIN classes cl ON cl.id = cc.class_id AND cl.status = 'active'
                     JOIN class_students cs ON cs.class_id = cl.id JOIN users u ON u.id = cs.student_id AND u.role = 'student'
                    WHERE cc.course_id = ? GROUP BY u.id, u.name", [$courseId]) as $r) $out[(int)$r['id']] = $r;
    foreach (rows("SELECT u.id, u.name, NULL class_id FROM enrollments en JOIN users u ON u.id = en.user_id AND u.role = 'student' WHERE en.course_id = ?", [$courseId]) as $r)
        $out[(int)$r['id']] ??= $r;
    uasort($out, fn($a, $b) => strcmp(vn_sort_key($a['name']), vn_sort_key($b['name'])));
    return $out;
}

/** Khóa sắp xếp theo tên (chữ cuối của họ tên) */
function vn_sort_key(string $name): string
{
    $p = preg_split('/\s+/u', trim($name));
    return mb_strtolower(end($p) . ' ' . $name);
}

/**
 * Đánh giá một học viên trong một khóa: tiến độ, điểm từng phần, điểm tổng kết, xếp loại, đủ điều kiện hay chưa (kèm lý do).
 */
function cert_eval(int $uid, array $co): array
{
    $cid = (int)$co['id'];
    $ls = rows("SELECT l.id, l.type, lp.completed_at FROM chapters ch JOIN lessons l ON l.chapter_id = ch.id AND l.status = 'published'
                 LEFT JOIN lesson_progress lp ON lp.lesson_id = l.id AND lp.user_id = ? WHERE ch.course_id = ?", [$uid, $cid]);
    $qids = array_map('intval', array_column(array_filter($ls, fn($l) => $l['type'] === 'quiz'), 'id'));
    $best = [];
    if ($qids) foreach (rows('SELECT lesson_id, MAX(percent) b FROM quiz_attempts WHERE user_id = ? AND submitted_at IS NOT NULL AND lesson_id IN (' . in_list($qids) . ') GROUP BY lesson_id', array_merge([$uid], $qids)) as $r) $best[(int)$r['lesson_id']] = (int)$r['b'];
    $done = count(array_filter($ls, fn($l) => $l['completed_at'] || isset($best[(int)$l['id']])));
    $total = count($ls);
    $progress = $total ? (int)round($done * 100 / $total) : 0;
    $qAvg = $qids ? array_sum(array_map(fn($q) => $best[$q] ?? 0, $qids)) / count($qids) / 10 : null;

    // Lớp của học viên có khóa này (lớp hiện tại) và mọi lớp được giao khóa (kể cả lớp cấp độ em từng học)
    $myCls = array_map('intval', array_column(rows('SELECT cs.class_id FROM class_students cs JOIN class_courses cc ON cc.class_id = cs.class_id WHERE cs.student_id = ? AND cc.course_id = ?', [$uid, $cid]), 'class_id'));
    $allCls = array_map('intval', array_column(rows('SELECT class_id FROM class_courses WHERE course_id = ?', [$cid]), 'class_id'));

    // Đề thi giao cho lớp: không làm tính 0
    $eAvg = null; $examN = 0;
    if ($allCls) {
        $eids = $myCls ? array_map('intval', array_column(rows("SELECT DISTINCT ec.exam_id FROM exam_classes ec JOIN exams ex ON ex.id = ec.exam_id AND ex.status = 'published' WHERE ec.class_id IN (" . in_list($myCls) . ')', $myCls), 'exam_id')) : [];
        $eb = [];
        foreach (rows('SELECT a.exam_id, MAX(a.percent) b FROM exam_attempts a JOIN exam_classes ec ON ec.exam_id = a.exam_id AND ec.class_id IN (' . in_list($allCls) . ')
                        WHERE a.user_id = ? AND a.submitted_at IS NOT NULL GROUP BY a.exam_id', array_merge($allCls, [$uid])) as $r) $eb[(int)$r['exam_id']] = (int)$r['b'];
        $eids = array_values(array_unique(array_merge($eids, array_keys($eb))));
        if ($eids) { $examN = count($eids); $eAvg = array_sum(array_map(fn($x) => $eb[$x] ?? 0, $eids)) / $examN / 10; }
    }

    // Bài tập: đã chấm tính theo điểm; chưa nộp mà đã quá hạn (hoặc khóa đã kết thúc) tính 0; đã nộp chờ chấm thì chưa tính
    $hAvg = null; $hwN = 0; $hwPending = 0;
    if ($allCls) {
        $closed = course_window($co) === 'ended';
        $hws = rows("SELECT a.id, a.due_at, a.max_score, s.score, s.id sub_id FROM assignments a
                       LEFT JOIN assignment_submissions s ON s.assignment_id = a.id AND s.student_id = ?
                      WHERE a.status = 'published' AND a.class_id IN (" . in_list($allCls) . ')
                        AND (a.class_id IN (' . ($myCls ? in_list($myCls) : '0') . ') OR s.id IS NOT NULL)', array_merge([$uid], $allCls, $myCls));
        $sc = [];
        foreach ($hws as $h) {
            $max = (float)$h['max_score'] ?: 10;
            if ($h['sub_id'] && $h['score'] !== null) $sc[] = (float)$h['score'] * 10 / $max;
            elseif ($h['sub_id']) $hwPending++;
            elseif ($closed || ($h['due_at'] && strtotime($h['due_at']) < time())) $sc[] = 0.0;
        }
        if ($sc) { $hwN = count($sc); $hAvg = array_sum($sc) / $hwN; }
    }

    $parts = array_filter([[$qAvg, 0.3], [$eAvg, 0.4], [$hAvg, 0.3]], fn($p) => $p[0] !== null);
    $w = array_sum(array_column($parts, 1));
    $score = $w > 0 ? round(array_sum(array_map(fn($p) => $p[0] * $p[1], $parts)) / $w, 2) : null;
    [$rank, $tone] = cert_rank($score);

    $minP = (int)($co['cert_min_progress'] ?? 80);
    $minS = (float)($co['cert_min_score'] ?? 5);
    $why = [];
    if ($progress < $minP) $why[] = 'Tiến độ ' . $progress . '% (cần từ ' . $minP . '%)';
    $tier = cert_tier_of($score);
    $partic = !empty($co['cert_participation']);
    if ($score !== null && $score < $minS) {
        // Chưa đạt điểm nhưng học đủ tiến độ: nhận giấy ghi nhận nỗ lực (nếu khóa bật)
        if ($partic && $progress >= $minP) $tier = 'nolu';
        else $why[] = 'Điểm tổng kết ' . vn_num($score) . ' (cần từ ' . vn_num($minS) . ')';
    } elseif ($tier === 'nolu') $tier = 'tb';
    $rank = $score === null ? 'Hoàn thành' : CERT_TIERS[$tier][1];
    $tone = CERT_TIERS[$tier][5];
    return [
        'progress' => $progress, 'done' => $done, 'total' => $total,
        'quiz' => $qAvg, 'quiz_n' => count($qids), 'exam' => $eAvg, 'exam_n' => $examN, 'hw' => $hAvg, 'hw_n' => $hwN, 'hw_pending' => $hwPending,
        'score' => $score, 'rank' => $why ? 'Chưa đạt' : $rank, 'tone' => $why ? 'none' : $tone, 'tier' => $why ? null : $tier, 'eligible' => !$why, 'why' => $why,
    ];
}

function vn_num(?float $x, int $dec = 1): string
{
    return $x === null ? '—' : str_replace('.', ',', (string)round($x, $dec));
}

/** Điểm tổng kết 2 chữ số thập phân, dấu phẩy: 8,64 */
function vn_score(?float $x): string
{
    return $x === null ? '—' : number_format($x, 2, ',', '');
}

function cert_new_code(): string
{
    $abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    do {
        $c = 'CN' . date('y') . '-';
        for ($i = 0; $i < 6; $i++) $c .= $abc[random_int(0, strlen($abc) - 1)];
    } while (val('SELECT 1 FROM certificates WHERE code = ?', [$c]));
    return $c;
}

/** Cấp giấy cho một học viên (nếu đủ điều kiện và chưa có). Trả về giấy đã cấp hoặc null */
function cert_issue(int $uid, array $co, ?int $by = null, ?array $ev = null, ?int $classId = null): ?array
{
    $have = row('SELECT * FROM certificates WHERE user_id = ? AND course_id = ? AND revoked_at IS NULL', [$uid, $co['id']]);
    if ($have) return $have;
    $ev ??= cert_eval($uid, $co);
    if (!$ev['eligible']) return null;
    $name = (string)val('SELECT name FROM users WHERE id = ?', [$uid]);
    $teacher = $co['teacher_id'] ? (string)val("SELECT name FROM users WHERE id = ? AND role = 'teacher'", [$co['teacher_id']]) : '';
    $issuedAt = course_window($co) === 'ended' && !empty($co['ends_at']) ? $co['ends_at'] : date('Y-m-d H:i:s');
    if (strtotime($issuedAt) > time()) $issuedAt = date('Y-m-d H:i:s');
    // Giấy cũ đã thu hồi: xóa để cấp giấy mới (ràng buộc mỗi học viên một giấy cho một khóa)
    q('DELETE FROM certificates WHERE user_id = ? AND course_id = ? AND revoked_at IS NOT NULL', [$uid, $co['id']]);
    $id = insert('certificates', [
        'code' => cert_new_code(), 'user_id' => $uid, 'course_id' => $co['id'], 'class_id' => $classId,
        'student_name' => $name, 'course_title' => $co['title'], 'teacher_name' => $teacher ?: null,
        'starts_at' => $co['starts_at'] ?: null, 'ends_at' => $co['ends_at'] ?: null,
        'score' => $ev['score'] ?? 0, 'rank_label' => $ev['rank'], 'progress' => $ev['progress'],
        'tier' => $ev['tier'] ?? cert_tier_of($ev['score']), 'top_pct' => cert_top_pct($uid, $co, $ev['score']),
        'detail' => json_encode(['quiz' => $ev['quiz'], 'exam' => $ev['exam'], 'hw' => $ev['hw'], 'has_score' => $ev['score'] !== null], JSON_UNESCAPED_UNICODE),
        'issued_at' => $issuedAt, 'issued_by' => $by,
    ]);
    $c = row('SELECT * FROM certificates WHERE id = ?', [$id]);
    $title = '🎓 Em được cấp giấy chứng nhận: ' . $co['title'];
    notify([$uid], $title, 'Xếp loại ' . $ev['rank'] . ($ev['score'] !== null ? ' · điểm tổng kết ' . vn_num($ev['score']) : '') . '. Bấm để xem, tải và in giấy chứng nhận.', url('cert', ['code' => $c['code']]), 'class');
    try {
        mail_user($uid, $title, 'Chúc mừng em đã hoàn thành khóa học!',
            '<p>Em đã hoàn thành khóa học <b>' . e($co['title']) . '</b> với xếp loại <b>' . e($ev['rank']) . '</b>'
            . ($ev['score'] !== null ? ' (điểm tổng kết <b>' . e(vn_num($ev['score'])) . '/10</b>)' : '') . '.</p>'
            . '<p>Mã giấy chứng nhận: <b>' . e($c['code']) . '</b>. Em có thể tải, in hoặc gửi đường liên kết để người khác xác thực.</p>',
            'Xem giấy chứng nhận', abs_url(url('cert', ['code' => $c['code']])));
    } catch (Throwable $e) { log_error($e); }
    return $c;
}

/** Em thuộc nhóm top bao nhiêu % của khóa (chỉ ghi khi từ 8 điểm và thuộc top 20%; khóa ít hơn 5 em thì không xếp) */
function cert_top_pct(int $uid, array $co, ?float $score): ?int
{
    if ($score === null || $score < 8) return null;
    static $cache = [];
    $cid = (int)$co['id'];
    if (!isset($cache[$cid])) {
        $cache[$cid] = [];
        foreach (cert_course_students($cid) as $s) { $e = cert_eval((int)$s['id'], $co); if ($e['score'] !== null) $cache[$cid][(int)$s['id']] = $e['score']; }
    }
    $all = $cache[$cid];
    if (count($all) < 5) return null;
    $better = count(array_filter($all, fn($x) => $x > $score + 0.0001));
    $pct = (int)ceil(($better + 1) * 100 / count($all));
    foreach ([1, 3, 5, 10, 20] as $b) if ($pct <= $b) return $b;
    return null;
}

/** Chốt khóa: cấp giấy cho mọi học viên đủ điều kiện, báo kết quả cho em chưa đạt */
function cert_issue_course(array $co, ?int $by = null): array
{
    $stat = ['issued' => 0, 'had' => 0, 'not' => 0];
    foreach (cert_course_students((int)$co['id']) as $s) {
        $uid = (int)$s['id'];
        if (val('SELECT 1 FROM certificates WHERE user_id = ? AND course_id = ? AND revoked_at IS NULL', [$uid, $co['id']])) { $stat['had']++; continue; }
        $ev = cert_eval($uid, $co);
        if ($ev['eligible']) { cert_issue($uid, $co, $by, $ev, $s['class_id'] ? (int)$s['class_id'] : null); $stat['issued']++; continue; }
        $stat['not']++;
        notify([$uid], 'Khóa học "' . $co['title'] . '" đã kết thúc', 'Em chưa đủ điều kiện nhận giấy chứng nhận: ' . implode('; ', $ev['why']) . '. Liên hệ giáo viên nếu cần hỗ trợ.', url('course', ['id' => $co['id']]), 'class');
    }
    q('UPDATE courses SET certs_issued_at = NOW() WHERE id = ?', [$co['id']]);
    return $stat;
}

/**
 * Chạy nền (cron): khóa đã hết hạn mà chưa chốt → chốt và cấp giấy; khóa còn 3 ngày → nhắc học viên chưa đủ tiến độ một lần.
 */
function cert_auto_tick(): array
{
    $log = [];
    foreach (rows("SELECT * FROM courses WHERE status = 'published' AND ends_at IS NOT NULL AND ends_at < NOW() AND certs_issued_at IS NULL") as $co) {
        if ((int)$co['cert_on']) $log[$co['id']] = cert_issue_course($co);
        else q('UPDATE courses SET certs_issued_at = NOW() WHERE id = ?', [$co['id']]);
    }
    foreach (rows("SELECT * FROM courses WHERE status = 'published' AND cert_on = 1 AND ends_at BETWEEN NOW() AND NOW() + INTERVAL 3 DAY") as $co) {
        $key = 'cert_warn_' . $co['id'] . '_' . date('Ymd', strtotime($co['ends_at']));
        if (setting($key) === '1') continue;
        set_setting($key, '1');
        $n = 0;
        foreach (cert_course_students((int)$co['id']) as $s) {
            $ev = cert_eval((int)$s['id'], $co);
            if ($ev['eligible']) continue;
            notify([(int)$s['id']], '⏰ Khóa học "' . $co['title'] . '" kết thúc ' . vn_date($co['ends_at'], true),
                'Em còn chưa đạt: ' . implode('; ', $ev['why']) . '. Hoàn thành trước hạn để nhận giấy chứng nhận nhé!', url('course', ['id' => $co['id']]), 'class');
            $n++;
        }
        if ($n) $log['warn_' . $co['id']] = $n;
    }
    return $log;
}

function cert_url(array $c, bool $abs = false): string
{
    $u = url('cert', ['code' => $c['code']]);
    return $abs ? abs_url($u) : $u;
}

/* ---------------- Giấy chứng nhận (HTML + SVG, in A4 ngang) ---------------- */

/** Vòng nguyệt quế + quyển sách mở (huy hiệu đầu giấy, hình nền mờ) */
function cert_svg_emblem(string $gid = 'cg'): string
{
    $cx = 60; $cy = 60; $r = 42;
    $pt = fn(float $deg, float $rr) => [$cx + cos(deg2rad($deg)) * $rr, $cy - sin(deg2rad($deg)) * $rr];
    $leaves = '';
    // Hai cành nguyệt quế mọc từ đáy vòng lên hai bên, lá so le trong – ngoài
    foreach ([[258, 128, -1], [282, 412, 1]] as [$from, $to, $dir]) {
        $n = 10;
        for ($i = 0; $i < $n; $i++) {
            $t = $from + ($to - $from) * $i / ($n - 1);
            [$x0, $y0] = $pt($t, $r);
            [$x1, $y1] = $pt($t + ($to > $from ? 4 : -4), $r);
            $a = rad2deg(atan2($x1 - $x0, -($y1 - $y0)));
            foreach ([1, -1] as $k => $side) {
                if ($i === $n - 1 && $side < 0) continue;
                [$x, $y] = $pt($t + ($k ? 3 : 0) * ($to > $from ? 1 : -1), $r + $side * 5.2);
                $rx = 3.1 - $i * 0.08; $ry = 7.6 - $i * 0.22;
                $leaves .= sprintf('<ellipse cx="%.1f" cy="%.1f" rx="%.1f" ry="%.1f" transform="rotate(%.1f %.1f %.1f)"/>', $x, $y, $rx, $ry, $a + $side * $dir * -28, $x, $y);
            }
        }
        // thân cành
        $d = '';
        for ($i = 0; $i <= 12; $i++) { [$x, $y] = $pt($from + ($to - $from) * $i / 12, $r); $d .= ($i ? 'L' : 'M') . sprintf('%.1f %.1f', $x, $y); }
        $leaves .= '<path d="' . $d . '" fill="none" stroke="url(#' . $gid . ')" stroke-width="1.3"/>';
    }
    return '<svg viewBox="0 0 120 120" aria-hidden="true"><g fill="url(#' . $gid . ')">' . $leaves . '</g>'
        . '<path d="M52 104q8-6 16 0M60 101l-7 10M60 101l7 10" stroke="url(#' . $gid . ')" stroke-width="2" fill="none" stroke-linecap="round"/>'
        . '<g transform="translate(60 61)" fill="url(#' . $gid . ')"><path d="M-2 -15c-8-5-18-6-25-4v29c7-2 17-1 25 4z"/><path d="M2 -15c8-5 18-6 25-4v29c-7-2-17-1-25 4z"/>'
        . '<path d="M-22 -12v20M-16 -13v20M-10 -13v20M10 -13v20M16 -13v20M22 -12v20" stroke="#fff" stroke-opacity=".35" stroke-width=".8"/>'
        . '<path d="M0 -24l2.2 4.6 5 .7-3.6 3.5.9 5-4.5-2.4-4.5 2.4.9-5-3.6-3.5 5-.7z"/></g></svg>';
}

/** Họa tiết góc: mặt trống đồng (ngôi sao nhiều cánh, vòng tròn đồng tâm) ôm bông sen */
function cert_svg_corner(string $gid = 'cg'): string
{
    // Góc hoa văn mảnh kiểu giấy khen cổ điển: hai đường viền chữ L, cuộn lá, hạt thoi
    $g = 'url(#' . $gid . ')';
    return '<svg viewBox="0 0 120 120" aria-hidden="true"><g fill="none" stroke="' . $g . '" stroke-linecap="round">'
        . '<path d="M8 112V22Q8 8 22 8h90" stroke-width="2.4"/>'
        . '<path d="M16 112V30Q16 16 30 16h82" stroke-width=".9"/>'
        . '<path d="M16 64c10-2 16-9 16-20 0-9-6-14-12-12s-6 10 0 11 9-4 8-9" stroke-width="1.5"/>'
        . '<path d="M64 16c-2 10-9 16-20 16-9 0-14-6-12-12s10-6 11 0-4 9-9 8" stroke-width="1.5"/>'
        . '<path d="M30 30c8 4 14 10 18 18" stroke-width="1.1"/>'
        . '<path d="M24 84c4-6 4-12 0-18M84 24c-6 4-12 4-18 0" stroke-width="1"/></g>'
        . '<g fill="' . $g . '"><path d="M30 30l7-2-2 7z"/><path d="M48 48c6-2 10 0 12 4-4 2-9 1-12-4z"/><path d="M48 48c-2 6 0 10 4 12 2-4 1-9-4-12z"/>'
        . '<rect x="4.5" y="4.5" width="7" height="7" transform="rotate(45 8 8)"/><circle cx="16" cy="92" r="2"/><circle cx="92" cy="16" r="2"/><circle cx="16" cy="102" r="1.3"/><circle cx="102" cy="16" r="1.3"/></g></svg>';
}

/** Huy chương (vàng / bạc / đồng) có ruy băng */
function cert_svg_medal(string $tone, int $stars = 1, bool $laurel = false): string
{
    $pal = ['gold' => ['#7a5313', '#f8e08e', '#c99a2e', '#fff6cf'], 'silver' => ['#5b6470', '#f1f4f8', '#9aa4b2', '#ffffff'], 'bronze' => ['#6b3d1e', '#f0c08d', '#b0703c', '#ffe4c4'], 'green' => ['#14532d', '#bbf7d0', '#22a05a', '#ecfdf5'],
        'ruby' => ['#6d0714', '#ffb3bd', '#d6203a', '#ffe1e5'], 'coral' => ['#7a2a06', '#ffc9a8', '#ef6a2a', '#ffe8d9'], 'violet' => ['#2f1a7a', '#dccdff', '#7c4dff', '#f3edff']][$tone] ?? ['#7a5313', '#f8e08e', '#c99a2e', '#fff6cf'];
    $rib = ['gold' => ['#9d1b2c', '#5e0d18'], 'silver' => ['#2b4a86', '#13244a'], 'bronze' => ['#8a5a2b', '#4d2b14'], 'green' => ['#1f7a4a', '#0f3d26'],
        'ruby' => ['#e2b444', '#8a6416'], 'coral' => ['#c2410c', '#6b2105'], 'violet' => ['#f06595', '#a61e4d']][$tone] ?? ['#9d1b2c', '#5e0d18'];
    [$dk, $lt, $md, $hi] = $pal;
    $saw = '';
    for ($i = 0; $i < 48; $i++) {
        $r = $i % 2 ? 41 : 45;
        $a = M_PI * $i / 24;
        $saw .= sprintf('%s%.1f %.1f ', $i ? 'L' : 'M', 60 + cos($a) * $r, 52 + sin($a) * $r);
    }
    $star = '';
    for ($i = 0; $i < 10; $i++) {
        $r = $i % 2 ? 7.5 : 17;
        $a = M_PI * $i / 5 - M_PI / 2;
        $star .= sprintf('%s%.1f %.1f ', $i ? 'L' : 'M', 60 + cos($a) * $r, 53 + sin($a) * $r);
    }
    return '<svg viewBox="0 0 120 150" aria-hidden="true"><defs>'
        . '<linearGradient id="md-' . $tone . '" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="' . $lt . '"/><stop offset=".45" stop-color="' . $md . '"/><stop offset=".7" stop-color="' . $hi . '"/><stop offset="1" stop-color="' . $dk . '"/></linearGradient>'
        . '<linearGradient id="rb-' . $tone . '" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="' . $rib[0] . '"/><stop offset="1" stop-color="' . $rib[1] . '"/></linearGradient></defs>'
        . ($laurel ? cert_svg_laurel_ring($md, $dk) : '')
        . '<path d="M38 80 22 140l17-9 12 15 13-58z" fill="url(#rb-' . $tone . ')"/><path d="M82 80l16 60-17-9-12 15-13-58z" fill="url(#rb-' . $tone . ')"/>'
        . '<path d="' . $saw . 'Z" fill="url(#md-' . $tone . ')" stroke="' . $dk . '" stroke-width=".8"/>'
        . '<circle cx="60" cy="52" r="34" fill="none" stroke="' . $dk . '" stroke-opacity=".55" stroke-width="1.2"/><circle cx="60" cy="52" r="30" fill="url(#md-' . $tone . ')" stroke="' . $hi . '" stroke-opacity=".8"/>'
        . ($stars <= 1 ? '<path d="' . $star . 'Z" fill="' . $dk . '" fill-opacity=".72"/>' : cert_svg_stars($stars, $dk))
        . ($tone === 'green' ? '' : '') . '</svg>';
}

/** Nhiều ngôi sao nhỏ trên mặt huy chương (2–3 sao) */
function cert_svg_stars(int $n, string $color): string
{
    $out = '';
    $xs = $n === 2 ? [50, 70] : [44, 60, 76];
    $ys = $n === 2 ? [53, 53] : [57, 47, 57];
    foreach ($xs as $i => $cx) {
        $d = '';
        for ($k = 0; $k < 10; $k++) { $r = $k % 2 ? 4.2 : 9.5; $a = M_PI * $k / 5 - M_PI / 2; $d .= sprintf('%s%.1f %.1f ', $k ? 'L' : 'M', $cx + cos($a) * $r, $ys[$i] + sin($a) * $r); }
        $out .= '<path d="' . $d . 'Z" fill="' . $color . '" fill-opacity=".75"/>';
    }
    return $out;
}

/** Vòng nguyệt quế ôm quanh huy chương (Bằng khen) */
function cert_svg_laurel_ring(string $c1, string $c2): string
{
    $g = '';
    foreach ([-1, 1] as $side) for ($i = 0; $i < 8; $i++) {
        $deg = 250 - $i * 17; if ($side > 0) $deg = 290 + $i * 17;
        $x = 60 + cos(deg2rad($deg)) * 54; $y = 52 - sin(deg2rad($deg)) * 54;
        $g .= sprintf('<ellipse cx="%.1f" cy="%.1f" rx="3.6" ry="8" transform="rotate(%.1f %.1f %.1f)"/>', $x, $y, -$deg + 90 + $side * 20, $x, $y);
    }
    return '<g fill="' . $c1 . '" stroke="' . $c2 . '" stroke-width=".5" opacity=".95">' . $g . '</g>';
}

/** Giấy chứng nhận hoàn chỉnh (HTML). $verifyUrl: đường dẫn tuyệt đối in kèm mã QR */
function cert_html(array $c, string $verifyUrl): string
{
    $tier = cert_tier($c);
    [, , $docTitle, $docSub, $ribbon, $tone, $stars] = CERT_TIERS[$tier];
    $d = json_decode((string)$c['detail'], true) ?: [];
    $hasScore = $d['has_score'] ?? true;
    if (!$hasScore) { $ribbon = 'HOÀN THÀNH'; $docTitle = 'Giấy chứng nhận'; $docSub = 'Hoàn thành khóa học'; }
    $period = ($c['starts_at'] ? vn_date($c['starts_at']) . ' – ' : '') . ($c['ends_at'] ? vn_date($c['ends_at']) : '');
    $rank = $ribbon;
    $verb = in_array($tier, ['dacbiet', 'xuatsac', 'gioi2', 'gioi1'], true) ? 'Khen tặng học sinh' : ($tier === 'nolu' ? 'Ghi nhận sự cố gắng của học sinh' : 'Trân trọng chứng nhận học sinh');
    $deed = $tier === 'nolu' ? 'đã kiên trì tham gia khóa học' : (in_array($tier, ['dacbiet', 'xuatsac', 'gioi2', 'gioi1'], true) ? 'đã đạt thành tích cao trong khóa học' : 'đã hoàn thành khóa học');
    $site = mb_strtoupper(site_name());
    $sig = trim((string)$c['teacher_name']);
    $sigShort = $sig !== '' ? implode(' ', array_slice(preg_split('/\s+/u', $sig), -2)) : '';
    $metal = CERT_METAL[$tier] ?? CERT_METAL['xuatsac'];
    $gid = 'cg-' . $tier . '-' . substr(md5((string)$c['code']), 0, 6);
    ob_start(); ?>
<div class="cert cert-<?= e($tone) ?> tier-<?= e($tier) ?>" role="img" aria-label="<?= e($docTitle . ' khóa học ' . $c['course_title'] . ' của ' . $c['student_name'] . ', ' . $c['rank_label']) ?>">
  <svg width="0" height="0" style="position:absolute" aria-hidden="true"><defs>
    <linearGradient id="<?= $gid ?>" x1="0" y1="0" x2="1" y2="1"><?php foreach ([0, .3, .55, .8, 1] as $i => $o): ?><stop offset="<?= $o ?>" stop-color="<?= $metal[$i] ?>"/><?php endforeach; ?></linearGradient>
  </defs></svg>
  <div class="cert-frame">
    <div class="cert-paper">
      <div class="cert-line l1"></div><div class="cert-line l2"></div>
      <div class="cert-corner tl"><?= cert_svg_corner($gid) ?></div><div class="cert-corner tr"><?= cert_svg_corner($gid) ?></div>
      <div class="cert-corner bl"><?= cert_svg_corner($gid) ?></div><div class="cert-corner br"><?= cert_svg_corner($gid) ?></div>
      <div class="cert-watermark"><?= cert_svg_emblem($gid) ?></div>

      <div class="cert-body">
        <div class="cert-emblem"><?= cert_svg_emblem($gid) ?></div>
        <div class="cert-site"><?= nt(e($site)) ?></div>
        <h1 class="cert-title"><?= e($docTitle) ?></h1>
        <div class="cert-sub"><?= e($docSub) ?></div>
        <div class="cert-to"><?= e($verb) ?></div>
        <div class="cert-name"><?= nt(e($c['student_name'])) ?></div>
        <div class="cert-rule"><span></span><i></i><span></span></div>
        <p class="cert-text"><?= e($deed) ?> <b><?= nt(e($c['course_title'])) ?></b></p>
        <div class="cert-stats">
          <?php if ($hasScore): ?><div><small>Điểm tổng kết</small><b><?= e(vn_score((float)$c['score'])) ?><i>/10</i></b></div><?php endif; ?>
          <div><small>Tiến độ học</small><b><?= (int)$c['progress'] ?><i>%</i></b></div>
          <?php if ($period): ?><div class="wide"><small>Thời gian học</small><b><?= e($period) ?></b></div><?php endif; ?>
        </div>
        <div class="cert-ribbon"><span><?= e($rank) ?></span></div>
        <?php if (!empty($c['top_pct'])): ?><div class="cert-top">TOP <?= (int)$c['top_pct'] ?>% KHÓA HỌC</div><?php endif; ?>
      </div>

      <div class="cert-foot">
        <div class="cert-sign">
          <div class="cert-date"><?= e(vn_date_long($c['issued_at'])) ?></div>
          <div class="cert-role">Giáo viên phụ trách</div>
          <div class="cert-sig"><?= nt(e($sigShort)) ?></div>
          <div class="cert-signame"><?= nt(e($sig ?: ' ')) ?></div>
        </div>
        <div class="cert-verify">
          <div class="cert-qr" data-qr="<?= e($verifyUrl) ?>"></div>
          <div class="cert-code">Mã số: <b><?= e($c['code']) ?></b></div>
          <div class="cert-vurl">Xác thực: quét mã QR</div>
        </div>
        <div class="cert-medal"><?= cert_svg_medal($tone, max(1, $stars), $tier === 'dacbiet') ?></div>
      </div>
    </div>
  </div>
</div>
<?php
    return (string)ob_get_clean();
}
