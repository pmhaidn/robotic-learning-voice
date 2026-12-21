<?php
/**
 * 10 hành vi học tập: đo từ dữ liệu hệ thống tự ghi lại (không cần học sinh tự khai).
 * Dùng trong hồ sơ người học, báo cáo cá nhân, tình hình lớp.
 */
declare(strict_types=1);

const BEHAVIORS = [
    'access'   => ['📅', 'Chuyên cần truy cập', 'Số ngày học, chuỗi ngày, giờ học'],
    'video'    => ['🎬', 'Xem video bài giảng', 'Số video xem hết, thời gian xem'],
    'slides'   => ['📑', 'Đọc bài giảng điện tử, tài liệu', 'Số bài giảng điện tử, slide, tài liệu đã mở'],
    'tests'    => ['📝', 'Làm bài kiểm tra, đề thi', 'Số bài đã làm trên số bài được giao, điểm'],
    'practice' => ['🎯', 'Tự giác luyện tập', 'Câu ôn luyện, đề tự tạo ngoài bài được giao'],
    'homework' => ['📤', 'Nộp bài tập về nhà', 'Nộp đúng hạn, trễ, chưa nộp'],
    'live'     => ['🎥', 'Tham gia học trực tuyến', 'Có mặt, đi muộn, thời gian trong phòng'],
    'interact' => ['💬', 'Tương tác, hỏi đáp', 'Bảng tin lớp, hỏi thầy AI, xin gợi ý'],
    'persist'  => ['💪', 'Kiên trì khi gặp khó', 'Làm lại bài chưa đạt, không bỏ dở giữa chừng'],
    'reflect'  => ['🪞', 'Tự đánh giá, phản hồi', 'Chia sẻ cảm nhận, phiếu “Về em”, báo lỗi câu hỏi'],
];

function bh_level(?int $s): array
{
    if ($s === null) return ['Chưa có dữ liệu', 'none'];
    if ($s >= 75) return ['Tốt', 'good'];
    if ($s >= 50) return ['Khá', 'ok'];
    if ($s >= 25) return ['Cần cải thiện', 'warn'];
    return ['Yếu', 'bad'];
}

/**
 * Đo 10 hành vi của một học sinh. $classId: giới hạn khóa học / bài tập / buổi học trong lớp đó.
 * Trả về [key => ['value' => số liệu chính, 'detail' => giải thích, 'score' => 0..100|null, 'level' => [nhãn, tone]]]
 */
function behavior_profile(int $sid, ?int $classId = null, int $days = 30): array
{
    $clamp = fn($v) => $v === null ? null : (int)max(0, min(100, round($v)));
    $out = [];
    // Khóa học của học sinh (trong lớp, hoặc tất cả)
    $cids = $classId ? array_map('intval', array_column(rows("SELECT course_id FROM class_courses WHERE class_id = ?", [$classId]), 'course_id'))
                     : array_map('intval', array_column(rows('SELECT x.course_id FROM ' . student_courses_sql() . ' x', [$sid, $sid]), 'course_id'));
    $ls = $cids ? rows("SELECT l.id, l.type, l.file_path, lp.percent, lp.seconds, lp.completed_at FROM chapters ch JOIN lessons l ON l.chapter_id = ch.id AND l.status = 'published'
                         LEFT JOIN lesson_progress lp ON lp.lesson_id = l.id AND lp.user_id = ? WHERE ch.course_id IN (" . in_list($cids) . ')', array_merge([$sid], $cids)) : [];
    $classes = $classId ? [$classId] : array_map('intval', array_column(rows('SELECT class_id FROM class_students WHERE student_id = ?', [$sid]), 'class_id'));

    // 1. Chuyên cần truy cập
    // Học sinh mới bắt đầu (chưa đủ 30 ngày) thì tính trên số ngày từ buổi học đầu tiên, tối thiểu 7 ngày
    $firstDay = val('SELECT MIN(day) FROM study_days WHERE user_id = ?', [$sid]);
    $win = $firstDay ? max(7, min($days, (int)floor((strtotime('today') - strtotime((string)$firstDay)) / 86400) + 1)) : $days;
    $d30 = (int)val("SELECT COUNT(*) FROM study_days WHERE user_id = ? AND day >= CURDATE() - INTERVAL $win DAY", [$sid]);
    $dAll = array_column(rows('SELECT day FROM study_days WHERE user_id = ? ORDER BY day DESC LIMIT 60', [$sid]), 'day');
    $streak = 0; $exp = strtotime('today');
    foreach ($dAll as $d) { $t = strtotime($d); if ($t === $exp || ($streak === 0 && $t === strtotime('yesterday'))) { $streak++; $exp = strtotime('-1 day', $t); } else break; }
    $hrs = rows("SELECT HOUR(created_at) h, COUNT(*) n FROM learn_events WHERE user_id = ? AND created_at >= NOW() - INTERVAL $days DAY GROUP BY h", [$sid]);
    $nEv = array_sum(array_column($hrs, 'n')); $late = array_sum(array_map(fn($r) => ((int)$r['h'] >= 22 || (int)$r['h'] < 5) ? (int)$r['n'] : 0, $hrs));
    $lateShare = $nEv ? $late / $nEv : 0;
    $out['access'] = ['value' => $d30 . '/' . $win . ' ngày', 'detail' => ($win < $days ? 'Tính từ ngày bắt đầu học · ' : '') . 'Chuỗi ' . $streak . ' ngày liên tiếp' . ($nEv ? ' · ' . (int)round($lateShare * 100) . '% câu làm sau 22 giờ' : ''),
        'score' => $dAll ? $clamp(min(100, $d30 * 100 / max(4, $win * 0.7)) * (1 - $lateShare * 0.35)) : null];

    // 2. Xem video bài giảng
    $vid = array_filter($ls, fn($l) => $l['type'] === 'video');
    $vDone = count(array_filter($vid, fn($l) => $l['completed_at'])); $vSeen = count(array_filter($vid, fn($l) => $l['percent'] !== null && (int)$l['percent'] > 0));
    $vSec = array_sum(array_map(fn($l) => (int)$l['seconds'], $vid));
    $out['video'] = ['value' => $vid ? $vDone . '/' . count($vid) . ' video xem hết' : '—', 'detail' => $vid ? 'Đã mở ' . $vSeen . ' video · ' . sr_min_text($vSec) . ' xem' : 'Khóa học chưa có video',
        'score' => $vid ? $clamp($vDone * 100 / count($vid)) : null];

    // 3. Bài giảng điện tử, tài liệu (slide, tài liệu, bài đọc, slide kèm video)
    $doc = array_filter($ls, fn($l) => in_array($l['type'], ['slide', 'document', 'text'], true) || ($l['type'] === 'video' && $l['file_path']));
    $dOpen = count(array_filter($doc, fn($l) => $l['percent'] !== null && ((int)$l['percent'] > 0 || $l['completed_at'])));
    $dSec = array_sum(array_map(fn($l) => $l['type'] !== 'video' ? (int)$l['seconds'] : 0, $doc));
    $out['slides'] = ['value' => $doc ? $dOpen . '/' . count($doc) . ' bài đã mở' : '—', 'detail' => $doc ? 'Bài giảng điện tử, slide, tài liệu' . ($dSec ? ' · ' . sr_min_text($dSec) . ' đọc' : '') : 'Khóa học chưa có bài giảng điện tử',
        'score' => $doc ? $clamp($dOpen * 100 / count($doc)) : null];

    // 4. Làm bài kiểm tra, đề thi được giao
    $qz = array_values(array_filter($ls, fn($l) => $l['type'] === 'quiz'));
    $qids = array_map('intval', array_column($qz, 'id'));
    $qBest = $qids ? rows('SELECT lesson_id, MAX(percent) b FROM quiz_attempts WHERE user_id = ? AND submitted_at IS NOT NULL AND lesson_id IN (' . in_list($qids) . ') GROUP BY lesson_id', array_merge([$sid], $qids)) : [];
    $exams = $classes ? array_map('intval', array_column(rows('SELECT DISTINCT exam_id FROM exam_classes ec JOIN exams ex ON ex.id = ec.exam_id AND ex.status = \'published\' WHERE ec.class_id IN (' . in_list($classes) . ')', $classes), 'exam_id')) : [];
    $eBest = $exams ? rows('SELECT exam_id, MAX(percent) b FROM exam_attempts WHERE user_id = ? AND submitted_at IS NOT NULL AND exam_id IN (' . in_list($exams) . ') GROUP BY exam_id', array_merge([$sid], $exams)) : [];
    $nT = count($qids) + count($exams); $nD = count($qBest) + count($eBest);
    $avg = $nD ? (array_sum(array_column($qBest, 'b')) + array_sum(array_column($eBest, 'b'))) / $nD : null;
    $out['tests'] = ['value' => $nT ? $nD . '/' . $nT . ' bài' : '—', 'detail' => $avg !== null ? 'Điểm trung bình ' . number_format($avg / 10, 1, ',', '') . '/10' : ($nT ? 'Chưa làm bài nào' : 'Chưa được giao bài kiểm tra'),
        'score' => $nT ? $clamp(($nD / $nT) * 55 + ($avg ?? 0) * 0.45) : null];

    // 5. Tự giác luyện tập (ngoài bài được giao)
    $pr = row("SELECT COUNT(*) n, COUNT(DISTINCT DATE(created_at)) d FROM learn_events WHERE user_id = ? AND source = 'practice' AND created_at >= NOW() - INTERVAL $days DAY", [$sid]);
    $self = (int)val("SELECT COUNT(DISTINCT a.exam_id) FROM exam_attempts a JOIN exams ex ON ex.id = a.exam_id AND ex.audience = 'self' WHERE a.user_id = ? AND a.submitted_at IS NOT NULL AND a.submitted_at >= NOW() - INTERVAL $days DAY", [$sid]);
    $out['practice'] = ['value' => (int)$pr['n'] . ' câu · ' . $self . ' đề tự tạo', 'detail' => 'Ôn luyện ' . (int)$pr['d'] . ' ngày trong ' . $days . ' ngày',
        'score' => $clamp((int)$pr['n'] * 1.5 + $self * 15 + (int)$pr['d'] * 6)];

    // 6. Nộp bài tập về nhà
    $hw = $classes ? rows("SELECT a.id, a.due_at, s.submitted_at, s.is_late FROM assignments a LEFT JOIN assignment_submissions s ON s.assignment_id = a.id AND s.student_id = ?
                           WHERE a.class_id IN (" . in_list($classes) . ") AND a.status = 'published' AND (a.due_at IS NULL OR a.due_at < NOW() OR s.submitted_at IS NOT NULL)", array_merge([$sid], $classes)) : [];
    $hOn = count(array_filter($hw, fn($h) => $h['submitted_at'] && !$h['is_late'])); $hLate = count(array_filter($hw, fn($h) => $h['submitted_at'] && $h['is_late'])); $hMiss = count($hw) - $hOn - $hLate;
    $out['homework'] = ['value' => $hw ? ($hOn + $hLate) . '/' . count($hw) . ' bài đã nộp' : '—', 'detail' => $hw ? $hOn . ' đúng hạn · ' . $hLate . ' trễ · ' . $hMiss . ' chưa nộp' : 'Chưa có bài tập về nhà',
        'score' => $hw ? $clamp(($hOn + $hLate * 0.5) * 100 / count($hw)) : null];

    // 7. Học trực tuyến
    $lv = $classes ? row("SELECT COUNT(*) n, SUM(la.status IN ('present','late')) p, SUM(la.status = 'late') l, SUM(la.seconds) s FROM live_sessions ls
                          LEFT JOIN live_attendance la ON la.session_id = ls.id AND la.user_id = ? WHERE ls.class_id IN (" . in_list($classes) . ") AND ls.status = 'done'", array_merge([$sid], $classes)) : null;
    $ln = (int)($lv['n'] ?? 0);
    $out['live'] = ['value' => $ln ? (int)$lv['p'] . '/' . $ln . ' buổi có mặt' : '—', 'detail' => $ln ? ((int)$lv['l'] ? (int)$lv['l'] . ' buổi đi muộn · ' : 'Đúng giờ · ') . sr_min_text((int)$lv['s']) . ' trong phòng học' : 'Chưa có buổi học trực tuyến',
        'score' => $ln ? $clamp(((int)$lv['p'] - (int)$lv['l'] * 0.3) * 100 / $ln) : null];

    // 8. Tương tác, hỏi đáp
    $posts = (int)val("SELECT COUNT(*) FROM class_posts WHERE author_id = ? AND created_at >= NOW() - INTERVAL $days DAY", [$sid])
           + (int)val("SELECT COUNT(*) FROM class_post_comments WHERE user_id = ? AND created_at >= NOW() - INTERVAL $days DAY", [$sid]);
    $react = (int)val('SELECT COUNT(*) FROM class_post_reactions WHERE user_id = ?', [$sid]);
    $ai = (int)val("SELECT COUNT(*) FROM ai_chats WHERE user_id = ? AND role = 'user' AND created_at >= NOW() - INTERVAL $days DAY", [$sid])
        + (int)val("SELECT COUNT(*) FROM ai_tutor_sessions WHERE user_id = ? AND started_at >= NOW() - INTERVAL $days DAY", [$sid])
        + (int)val("SELECT COUNT(*) FROM ai_logs WHERE user_id = ? AND feature IN ('hint','hw_hint','explain','teach') AND created_at >= NOW() - INTERVAL $days DAY", [$sid]);
    $out['interact'] = ['value' => ($posts + $react + $ai) . ' lượt', 'detail' => $posts . ' bài đăng, bình luận · ' . $react . ' lượt thả cảm xúc · ' . $ai . ' lần hỏi thầy AI, xin gợi ý',
        'score' => $clamp($posts * 15 + $react * 4 + $ai * 10)];

    // 9. Kiên trì khi gặp khó
    $failed = rows("SELECT lesson_id, MIN(submitted_at) f FROM quiz_attempts WHERE user_id = ? AND submitted_at IS NOT NULL AND passed = 0 GROUP BY lesson_id", [$sid]);
    $retried = 0;
    foreach ($failed as $f) if (val('SELECT 1 FROM quiz_attempts WHERE user_id = ? AND lesson_id = ? AND started_at > ? LIMIT 1', [$sid, $f['lesson_id'], $f['f']])) $retried++;
    $aband = (int)val("SELECT COUNT(*) FROM quiz_attempts WHERE user_id = ? AND submitted_at IS NULL AND started_at < NOW() - INTERVAL 2 HOUR AND started_at >= NOW() - INTERVAL $days DAY", [$sid])
           + (int)val("SELECT COUNT(*) FROM exam_attempts WHERE user_id = ? AND submitted_at IS NULL AND started_at < NOW() - INTERVAL 3 HOUR AND started_at >= NOW() - INTERVAL $days DAY", [$sid]);
    $hard = count($failed) + $aband;
    $out['persist'] = ['value' => $failed ? $retried . '/' . count($failed) . ' bài làm lại' : ($aband ? '—' : 'Chưa gặp bài khó'),
        'detail' => ($failed ? 'Làm lại ' . $retried . ' trong ' . count($failed) . ' bài chưa đạt' : 'Chưa có bài chưa đạt') . ' · bỏ dở ' . $aband . ' bài',
        'score' => $hard ? $clamp(($failed ? $retried * 80 / count($failed) + 20 : 60) - $aband * 15) : null];

    // 10. Tự đánh giá, phản hồi
    $ck = (int)val("SELECT COUNT(*) FROM learner_checkins WHERE user_id = ? AND created_at >= NOW() - INTERVAL $days DAY", [$sid]);
    $pf = (bool)val('SELECT 1 FROM learner_profiles WHERE user_id = ? AND goal IS NOT NULL', [$sid]);
    $rp = (int)val('SELECT COUNT(*) FROM question_reports WHERE user_id = ?', [$sid]);
    $out['reflect'] = ['value' => $ck . ' lần chia sẻ', 'detail' => ($pf ? 'Đã điền' : 'Chưa điền') . ' phiếu “Về em” · ' . $rp . ' lần báo lỗi câu hỏi',
        'score' => $clamp(($pf ? 40 : 0) + min(45, $ck * 15) + min(15, $rp * 8))];

    foreach ($out as $k => &$b) $b['level'] = bh_level($b['score']);
    unset($b);
    return $out;
}

/** Điểm trung bình của các hành vi có dữ liệu */
function behavior_avg(array $bh): ?int
{
    $s = array_filter(array_column($bh, 'score'), fn($v) => $v !== null);
    return $s ? (int)round(array_sum($s) / count($s)) : null;
}

function sr_min_text(int $sec): string
{
    if ($sec < 60) return $sec ? 'dưới 1 phút' : '0 phút';
    $m = (int)round($sec / 60);
    return $m >= 60 ? intdiv($m, 60) . ' giờ' . ($m % 60 ? ' ' . ($m % 60) . ' phút' : '') : $m . ' phút';
}

/** Lưới 10 hành vi cho trang hồ sơ người học */
function behavior_grid_html(array $bh): string
{
    $h = '<div class="bh-grid">';
    foreach (BEHAVIORS as $k => [$ic, $name, $hint]) {
        $b = $bh[$k]; [$lbl, $tone] = $b['level'];
        $h .= '<div class="bh-item bh-' . $tone . '" title="' . e($hint) . '"><div class="bh-top"><span class="bh-ic">' . $ic . '</span><b>' . e($name) . '</b><span class="bh-sc">' . ($b['score'] === null ? '—' : $b['score']) . '</span></div>'
            . '<div class="bh-bar"><i style="width:' . (int)($b['score'] ?? 0) . '%"></i></div>'
            . '<div class="bh-val">' . e($b['value']) . ' <span class="bh-lv">' . e($lbl) . '</span></div><small>' . e($b['detail']) . '</small></div>';
    }
    return $h . '</div>';
}

/** Nhãn ngắn cho biểu đồ 10 trục */
const BH_SHORT = ['access' => 'Chuyên cần', 'video' => 'Xem video', 'slides' => 'Bài giảng ĐT', 'tests' => 'Kiểm tra', 'practice' => 'Tự luyện',
    'homework' => 'Bài tập', 'live' => 'Học trực tuyến', 'interact' => 'Tương tác', 'persist' => 'Kiên trì', 'reflect' => 'Tự đánh giá'];

/** Nhận xét và gợi ý theo từng hành vi: [khi tốt / khá, khi cần cải thiện / yếu] */
const BH_ADVICE = [
    'access'   => ['Em học đều đặn, giữ được nhịp học tốt.', 'Em học chưa đều. Nên đặt lịch học cố định mỗi ngày 20–30 phút, phụ huynh nhắc em vào học đúng giờ.'],
    'video'    => ['Em xem video bài giảng đầy đủ, không tua bỏ.', 'Còn video chưa xem hết. Em nên xem trọn video, ghi chép ý chính trước khi làm bài kiểm tra.'],
    'slides'   => ['Em đọc đầy đủ bài giảng điện tử và tài liệu.', 'Còn bài giảng điện tử, tài liệu chưa mở. Em nên đọc lại để nắm kiến thức nền.'],
    'tests'    => ['Em hoàn thành các bài kiểm tra, kết quả tốt.', 'Còn bài kiểm tra chưa làm hoặc điểm chưa đạt. Em nên ôn lại phần sai rồi làm lại.'],
    'practice' => ['Em có ý thức tự ôn luyện ngoài bài được giao.', 'Em chưa tự ôn luyện. Nên dùng mục Ôn luyện hoặc tự tạo đề ôn 2–3 lần mỗi tuần.'],
    'homework' => ['Em nộp bài tập đầy đủ, đúng hạn.', 'Còn bài tập chưa nộp hoặc nộp trễ. Em cần theo dõi hạn nộp, phụ huynh nhắc em hoàn thành.'],
    'live'     => ['Em tham gia đầy đủ, đúng giờ các buổi học trực tuyến.', 'Em vắng hoặc vào muộn buổi học trực tuyến. Cần vào lớp đúng giờ, chuẩn bị thiết bị trước buổi học.'],
    'interact' => ['Em tích cực trao đổi, hỏi đáp trong quá trình học.', 'Em còn ít trao đổi. Khuyến khích em đặt câu hỏi trên bảng tin lớp hoặc hỏi thầy AI khi chưa hiểu bài.'],
    'persist'  => ['Gặp bài chưa đạt, em chủ động làm lại đến khi đạt.', 'Em còn bỏ dở hoặc chưa làm lại bài chưa đạt. Nên xem lời giải, hỏi giáo viên rồi làm lại.'],
    'reflect'  => ['Em thường xuyên tự đánh giá, chia sẻ cảm nhận sau bài học.', 'Em ít tự đánh giá. Khuyến khích em chia sẻ cảm nhận sau mỗi bài để giáo viên hỗ trợ kịp thời.'],
];

function bh_advice(string $k, array $b): string
{
    if ($b['score'] === null) return 'Chưa phát sinh trong thời gian báo cáo.';
    return BH_ADVICE[$k][$b['score'] >= 50 ? 0 : 1];
}

/** Biểu đồ mạng nhện 10 hành vi */
function bh_radar(array $bh): string
{
    $keys = array_keys(BEHAVIORS); $n = count($keys);
    $cx = 200; $cy = 165; $R = 105;
    $pt = function (int $i, float $r) use ($cx, $cy, $n) { $a = -M_PI / 2 + 2 * M_PI * $i / $n; return [$cx + $r * cos($a), $cy + $r * sin($a)]; };
    $s = '<svg class="radar bh-radar" viewBox="0 0 400 330" role="img" aria-label="Biểu đồ 10 hành vi học tập">';
    foreach ([0.25, 0.5, 0.75, 1] as $f) {
        $p = []; for ($i = 0; $i < $n; $i++) { [$x, $y] = $pt($i, $R * $f); $p[] = round($x, 1) . ',' . round($y, 1); }
        $s .= '<polygon class="rd-grid" points="' . implode(' ', $p) . '"/>';
    }
    $poly = [];
    foreach ($keys as $i => $k) {
        [$x, $y] = $pt($i, $R); $s .= '<line class="rd-axis" x1="' . $cx . '" y1="' . $cy . '" x2="' . round($x, 1) . '" y2="' . round($y, 1) . '"/>';
        $v = $bh[$k]['score'];
        [$px, $py] = $pt($i, $R * max(0.04, ($v ?? 0) / 100)); $poly[] = round($px, 1) . ',' . round($py, 1);
        [$lx, $ly] = $pt($i, $R + 16);
        $anchor = abs($lx - $cx) < 8 ? 'middle' : ($lx > $cx ? 'start' : 'end');
        $dy = $ly < $cy - 20 ? -12 : ($ly > $cy + 20 ? 6 : -4);
        $s .= '<text class="rd-lbl" x="' . round($lx, 1) . '" y="' . round($ly + $dy, 1) . '" text-anchor="' . $anchor . '">' . ($i + 1) . '. ' . e(BH_SHORT[$k]) . '</text>'
            . '<text class="rd-val" x="' . round($lx, 1) . '" y="' . round($ly + $dy + 14, 1) . '" text-anchor="' . $anchor . '">' . ($v === null ? '—' : $v) . '</text>';
    }
    $s .= '<polygon class="rd-shape" points="' . implode(' ', $poly) . '"/>';
    foreach ($poly as $p) { [$x, $y] = explode(',', $p); $s .= '<circle class="rd-dot" cx="' . $x . '" cy="' . $y . '" r="3"/>'; }
    return $s . '</svg>';
}
