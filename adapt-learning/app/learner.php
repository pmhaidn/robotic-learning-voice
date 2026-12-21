<?php
/**
 * Mô hình người học 6 chiều cho dạy học thích ứng:
 *   thông tin nền · đặc điểm nhận thức · đặc điểm hành vi · động lực học tập · cảm xúc học tập · năng lực hiện tại.
 * Vòng lặp 7 bước: thu thập dữ liệu → xây dựng mô hình → phân tích → xác định nhu cầu
 *   → thiết kế hoạt động (hệ thống đề xuất, giáo viên chọn & điều chỉnh) → theo dõi → đánh giá, rồi bắt đầu chu kỳ mới.
 */
declare(strict_types=1);

const LP_GOALS = ['grade' => 'Nâng điểm trên lớp', 'exam10' => 'Thi vào lớp 10', 'uni' => 'Thi tốt nghiệp, đại học', 'hsg' => 'Thi học sinh giỏi',
    'cert' => 'Lấy chứng chỉ (KET, IELTS…)', 'love' => 'Học vì thích, mở mang hiểu biết'];
const LP_PREFER = ['video' => 'Xem video bài giảng', 'read' => 'Đọc tài liệu, ghi chép', 'practice' => 'Làm nhiều bài tập', 'ai' => 'Hỏi – đáp với gia sư AI', 'mix' => 'Kết hợp nhiều cách'];
const LP_STUCK = ['self' => 'Tự xem lại bài, tìm cách khác', 'hint' => 'Xem gợi ý, lời giải', 'ask' => 'Hỏi thầy cô, bạn bè', 'ai' => 'Hỏi gia sư AI', 'skip' => 'Thường bỏ qua'];
const LP_PACE = ['slow' => 'Chậm mà chắc', 'normal' => 'Vừa phải', 'fast' => 'Nhanh, thích thử thách'];
const LP_MINUTES = [15, 30, 45, 60, 90];
const LP_MOTIVATION = [1 => 'Rất ngại học', 2 => 'Hơi ngại', 3 => 'Bình thường', 4 => 'Khá hứng thú', 5 => 'Rất hứng thú'];
const LC_MOODS = [4 => ['😄', 'Hứng thú'], 3 => ['🙂', 'Bình thường'], 2 => ['😕', 'Bối rối'], 1 => ['😩', 'Mệt, chán']];
const LC_DIFF = [1 => 'Dễ', 2 => 'Vừa sức', 3 => 'Khó'];
const ADAPT_BRANCHES = ['content' => ['Nội dung', 'book-open', 'Điều chỉnh nội dung, học liệu, mức độ và lộ trình'],
    'task' => ['Nhiệm vụ', 'target', 'Nhiệm vụ phù hợp độ khó, dạng thức, mức hỗ trợ'],
    'support' => ['Hỗ trợ', 'heart', 'Hỗ trợ, gợi ý, phản hồi và hướng dẫn kịp thời']];

/* ---------- Dữ liệu tự khai & phản hồi cảm xúc ---------- */

function learner_profile(int $uid): ?array
{
    return row('SELECT * FROM learner_profiles WHERE user_id = ?', [$uid]);
}

function learner_profile_save(int $uid, array $in): void
{
    $pick = fn(string $k, array $allowed) => isset($in[$k]) && is_string($in[$k]) && array_key_exists($in[$k], $allowed) ? $in[$k] : null;
    $min = (int)($in['daily_min'] ?? 0);
    $mot = (int)($in['motivation'] ?? 0);
    q('INSERT INTO learner_profiles (user_id, goal, daily_min, prefer, when_stuck, pace, motivation, note, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
       ON DUPLICATE KEY UPDATE goal = VALUES(goal), daily_min = VALUES(daily_min), prefer = VALUES(prefer), when_stuck = VALUES(when_stuck),
                               pace = VALUES(pace), motivation = VALUES(motivation), note = VALUES(note), updated_at = NOW()',
        [$uid, $pick('goal', LP_GOALS), in_array($min, LP_MINUTES, true) ? $min : null, $pick('prefer', LP_PREFER), $pick('when_stuck', LP_STUCK),
         $pick('pace', LP_PACE), $mot >= 1 && $mot <= 5 ? $mot : null, mb_substr(trim((string)($in['note'] ?? '')), 0, 300) ?: null]);
}

/** Lưu cảm nhận của học sinh sau một hoạt động (mỗi hoạt động một lần, gửi lại thì ghi đè) */
function checkin_save(int $uid, string $source, int $ref, int $mood, ?int $diff, string $note = ''): void
{
    if (!isset(LC_MOODS[$mood]) || !in_array($source, ['lesson', 'quiz', 'exam', 'practice', 'week', 'live'], true)) throw new InvalidArgumentException('Cảm nhận không hợp lệ.');
    $title = match ($source) {
        'lesson' => val('SELECT title FROM lessons WHERE id = ?', [$ref]),
        'quiz' => val('SELECT l.title FROM quiz_attempts a JOIN lessons l ON l.id = a.lesson_id WHERE a.id = ? AND a.user_id = ?', [$ref, $uid]),
        'exam' => val('SELECT ex.title FROM exam_attempts a JOIN exams ex ON ex.id = a.exam_id WHERE a.id = ? AND a.user_id = ?', [$ref, $uid]),
        'practice' => 'Phiên ôn luyện ' . date('d/m'),
        'live' => val('SELECT ls.title FROM live_sessions ls JOIN class_students cs ON cs.class_id = ls.class_id AND cs.student_id = ? WHERE ls.id = ?', [$uid, $ref]),
        default => 'Cả tuần học (từ ' . date('d/m', strtotime('monday this week')) . ')',
    };
    if ($title === null || $title === false) throw new InvalidArgumentException('Không tìm thấy hoạt động này.');
    award_xp($uid, 'checkin', (int)date('Ymd'), 2);
    q('INSERT INTO learner_checkins (user_id, source, ref_id, title, mood, difficulty, note) VALUES (?, ?, ?, ?, ?, ?, ?)
       ON DUPLICATE KEY UPDATE mood = VALUES(mood), difficulty = VALUES(difficulty), note = VALUES(note), created_at = NOW()',
        [$uid, $source, $ref, mb_substr((string)$title, 0, 160), $mood, $diff && isset(LC_DIFF[$diff]) ? $diff : null, mb_substr(trim($note), 0, 300) ?: null]);
}

/** Thẻ "Em thấy bài này thế nào?" — đặt ở cuối bài học, trang kết quả kiểm tra / đề thi, cuối phiên ôn luyện */
function checkin_card(string $source, int $ref, string $ask = 'Em thấy bài này thế nào?'): string
{
    $u = current_user();
    if (!$u || $u['role'] !== 'student') return '';
    $had = row('SELECT mood, difficulty FROM learner_checkins WHERE user_id = ? AND source = ? AND ref_id = ?', [$u['id'], $source, $ref]);
    $h = '<form class="card checkin" method="post" action="' . e(url('learner')) . '" data-checkin data-no-loading data-anim>' . csrf_field()
        . '<input type="hidden" name="action" value="checkin"><input type="hidden" name="source" value="' . e($source) . '"><input type="hidden" name="ref" value="' . $ref . '">'
        . '<div class="checkin-q"><div><b>' . e($ask) . '</b><small class="muted">Không bắt buộc · chạm một lần là xong, +2 XP mỗi ngày</small></div>'
        . ($had ? '' : '<button type="button" class="btn btn-sm btn-ghost" data-checkin-skip>Bỏ qua</button>') . '</div>'
        . '<div class="checkin-row" role="radiogroup" aria-label="Cảm xúc">';
    foreach (LC_MOODS as $k => [$emo, $lbl]) {
        $h .= '<label class="mood-opt"><input type="radio" name="mood" value="' . $k . '"' . ((int)($had['mood'] ?? 0) === $k ? ' checked' : '') . ' required><span><i>' . $emo . '</i>' . e($lbl) . '</span></label>';
    }
    $h .= '</div><div class="checkin-row sm"><span class="small muted">Độ khó:</span>';
    foreach (LC_DIFF as $k => $lbl) $h .= '<label class="chip-opt"><input type="radio" name="difficulty" value="' . $k . '"' . ((int)($had['difficulty'] ?? 0) === $k ? ' checked' : '') . '><span>' . e($lbl) . '</span></label>';
    $h .= '</div><p class="checkin-done small" data-checkin-done' . ($had ? '' : ' hidden') . '>' . icon('check-circle') . ' Cảm ơn em! Hệ thống cũng tự nhận biết qua cách em làm bài, lời chia sẻ giúp thầy cô hiểu em chính xác hơn.</p></form>';
    return $h;
}

/* ---------- Truy cập ---------- */

/** Người đang xem có được xem hồ sơ người học của học sinh này không. Trả về lớp chung (giáo viên) hoặc true. */
function learner_can_view(array $u, int $sid): bool
{
    return match ($u['role']) {
        'student' => (int)$u['id'] === $sid,
        'admin' => true,
        'teacher' => (bool)learner_teacher_class($u, $sid)
            || (bool)val('SELECT 1 FROM enrollments e JOIN courses c ON c.id = e.course_id WHERE e.user_id = ? AND c.teacher_id = ? LIMIT 1', [$sid, $u['id']]),
        'parent' => (bool)val('SELECT 1 FROM parent_links WHERE parent_id = ? AND student_id = ?', [$u['id'], $sid]),
        default => false,
    };
}

function learner_teacher_class(array $u, int $sid): ?array
{
    if ($u['role'] === 'admin') return row("SELECT c.* FROM class_students cs JOIN classes c ON c.id = cs.class_id WHERE cs.student_id = ? ORDER BY c.status = 'active' DESC, c.id DESC LIMIT 1", [$sid]);
    return row("SELECT c.* FROM class_students cs JOIN classes c ON c.id = cs.class_id WHERE cs.student_id = ? AND c.teacher_id = ? ORDER BY c.status = 'active' DESC, c.id DESC LIMIT 1", [$sid, $u['id']]);
}

/* ---------- Mô hình người học ---------- */

function lm_level(?int $s): string
{
    if ($s === null) return 'Chưa đủ dữ liệu';
    return $s >= 80 ? 'Rất tốt' : ($s >= 65 ? 'Tốt' : ($s >= 50 ? 'Trung bình' : ($s >= 35 ? 'Cần chú ý' : 'Đáng lo')));
}

function lm_tone(?int $s): string
{
    if ($s === null) return 'm0';
    return $s >= 80 ? 'm4' : ($s >= 65 ? 'm3' : ($s >= 45 ? 'm2' : 'm1'));
}

/** Trung bình có trọng số, bỏ thành phần chưa có dữ liệu (null). null nếu không có thành phần nào. */
function lm_mix(array $parts): ?int
{
    $sum = 0.0; $w = 0.0;
    foreach ($parts as [$v, $wt]) if ($v !== null) { $sum += $v * $wt; $w += $wt; }
    return $w > 0 ? (int)round($sum / $w * 100) : null;
}

/** Mức nhận thức của một câu: theo cog_level, nếu thiếu thì suy từ độ khó */
function lm_cog_sql(): string
{
    return "COALESCE(q.cog_level, CASE q.difficulty WHEN 'easy' THEN 'nb' WHEN 'hard' THEN 'vd' ELSE 'th' END)";
}

/**
 * Xây dựng mô hình người học từ dữ liệu đa nguồn.
 * Trả về ['dims' => [key => [...]], 'raw' => số liệu thô để xác định nhu cầu, 'points' => số điểm dữ liệu]
 */
function learner_model(int $uid): array
{
    $st = row('SELECT u.*, g.name grade_name FROM users u LEFT JOIN grades g ON g.id = u.grade_id WHERE u.id = ?', [$uid]) ?: [];
    $pf = learner_profile($uid) ?: [];
    $raw = ['profile' => $pf];

    // 1. Thông tin nền
    $classes = student_classes($uid);
    $nCourses = (int)val('SELECT COUNT(*) FROM ' . student_courses_sql() . ' x', [$uid, $uid]);
    $levels = rows('SELECT sl.level, sl.percent, s.name FROM student_levels sl JOIN subjects s ON s.id = sl.subject_id WHERE sl.user_id = ? ORDER BY s.sort_order', [$uid]);
    $bg = [
        ['Khối lớp', $st['grade_name'] ?? 'Chưa chọn'],
        ['Lớp đang học', $classes ? implode(', ', array_map(fn($c) => $c['name'], array_slice($classes, 0, 3))) . (count($classes) > 3 ? '…' : '') : 'Chưa vào lớp nào'],
        ['Khóa học', $nCourses ? $nCourses . ' khóa' : 'Chưa có'],
        ['Trình độ đầu vào', $levels ? implode(' · ', array_map(fn($l) => $l['name'] . ': ' . lv_label($l['level']) . ' (' . (int)$l['percent'] . '%)', $levels)) : 'Chưa làm kiểm tra đầu vào'],
        ['Mục tiêu học tập', isset($pf['goal']) ? (LP_GOALS[$pf['goal']] ?? '—') : 'Chưa khai'],
        ['Thời gian học mỗi ngày', !empty($pf['daily_min']) ? $pf['daily_min'] . ' phút' : 'Chưa khai'],
    ];
    $known = count(array_filter([$st['grade_id'] ?? null, $classes, $levels, $pf['goal'] ?? null, $pf['daily_min'] ?? null, $pf['prefer'] ?? null]));
    $dims['background'] = ['name' => 'Thông tin nền', 'icon' => 'user', 'score' => null, 'level' => 'Đã biết ' . $known . '/6 mục',
        'summary' => $pf ? 'Hồ sơ đã được học sinh tự khai, cập nhật ' . time_ago($pf['updated_at']) . '.' : 'Học sinh chưa điền phiếu thông tin — một số đề xuất sẽ kém chính xác.', 'facts' => $bg];
    $raw['levels'] = $levels; $raw['classes'] = $classes;

    // 2. Đặc điểm nhận thức: tỉ lệ đúng theo mức nhận thức (90 ngày), tốc độ làm bài, cách học ưa thích
    $cog = [];
    foreach (rows('SELECT ' . lm_cog_sql() . ' lv, COUNT(*) n, AVG(le.score) r FROM learn_events le JOIN questions q ON q.id = le.question_id
                    WHERE le.user_id = ? AND le.created_at >= NOW() - INTERVAL 90 DAY GROUP BY lv', [$uid]) as $r) $cog[$r['lv']] = ['n' => (int)$r['n'], 'r' => (float)$r['r']];
    $bars = []; $parts = []; $reach = null;
    foreach (cog_levels() as $k => $lbl) {
        $c = $cog[$k] ?? null;
        $bars[] = [$lbl, $c ? (int)round($c['r'] * 100) : null, $c['n'] ?? 0];
        if ($c && $c['n'] >= 3) { $parts[] = [$c['r'], ['nb' => 1, 'th' => 1.5, 'vd' => 2, 'vdc' => 2.5][$k]]; if ($c['r'] >= 0.6) $reach = $lbl; }
    }
    $pace = row("SELECT SUM(LEAST(TIMESTAMPDIFF(SECOND, started_at, submitted_at), 5400)) s, SUM(JSON_LENGTH(layout)) n FROM (
                   SELECT started_at, submitted_at, layout FROM quiz_attempts WHERE user_id = ? AND submitted_at IS NOT NULL ORDER BY submitted_at DESC LIMIT 15) t", [$uid]);
    $secPerQ = $pace && (int)$pace['n'] > 0 ? (int)round((int)$pace['s'] / (int)$pace['n']) : null;
    $hints = (int)val("SELECT COUNT(*) FROM ai_logs WHERE user_id = ? AND feature IN ('hint','hw_hint','teach','tutor') AND created_at >= NOW() - INTERVAL 30 DAY", [$uid]);
    $cogScore = lm_mix($parts);
    $cogSum = $reach ? 'Đã vững đến mức ' . mb_strtolower($reach) : ($cog ? 'Chưa vững ở mức nhận biết' : 'Chưa có bài làm để phân tích');
    $weakLv = null;
    foreach (['vdc', 'vd', 'th', 'nb'] as $k) if (isset($cog[$k]) && $cog[$k]['n'] >= 4 && $cog[$k]['r'] < 0.5) $weakLv = $k;
    if ($weakLv) $cogSum .= '; còn hạn chế ở mức ' . mb_strtolower(cog_label($weakLv));
    $dims['cognitive'] = ['name' => 'Đặc điểm nhận thức', 'icon' => 'lightbulb', 'score' => $cogScore, 'level' => lm_level($cogScore), 'summary' => $cogSum . '.', 'bars' => $bars,
        'facts' => [
            ['Tốc độ làm bài', $secPerQ ? '~' . $secPerQ . ' giây/câu' . ($secPerQ < 20 ? ' (khá vội)' : ($secPerQ > 150 ? ' (khá chậm)' : '')) : 'Chưa đủ dữ liệu'],
            ['Cách học ưa thích', isset($pf['prefer']) ? (LP_PREFER[$pf['prefer']] ?? '—') : 'Chưa khai'],
            ['Nhịp học tự nhận', isset($pf['pace']) ? (LP_PACE[$pf['pace']] ?? '—') : 'Chưa khai'],
            ['Khi gặp bài khó', (isset($pf['when_stuck']) ? (LP_STUCK[$pf['when_stuck']] ?? '—') : 'Chưa khai') . ' · ' . $hints . ' lần nhờ gợi ý/AI trong 30 ngày'],
        ]];
    $raw['cog'] = $cog; $raw['weak_cog'] = $weakLv; $raw['sec_per_q'] = $secPerQ;

    // 3. Đặc điểm hành vi: đều đặn, thời lượng, đúng hạn, khung giờ học
    $days30 = (int)val('SELECT COUNT(*) FROM study_days WHERE user_id = ? AND day >= CURDATE() - INTERVAL 29 DAY', [$uid]);
    $lastDay = val('SELECT MAX(day) FROM study_days WHERE user_id = ?', [$uid]);
    $idle = $lastDay ? (int)floor((strtotime('today') - strtotime((string)$lastDay)) / 86400) : null;
    $min30 = (int)round(((int)val('SELECT COALESCE(SUM(seconds), 0) FROM lesson_progress WHERE user_id = ? AND last_view_at >= NOW() - INTERVAL 30 DAY', [$uid])
        + (int)val('SELECT COALESCE(SUM(LEAST(TIMESTAMPDIFF(SECOND, started_at, submitted_at), 10800)), 0) FROM quiz_attempts WHERE user_id = ? AND submitted_at >= NOW() - INTERVAL 30 DAY', [$uid])
        + (int)val('SELECT COALESCE(SUM(LEAST(duration_sec, 10800)), 0) FROM exam_attempts WHERE user_id = ? AND submitted_at >= NOW() - INTERVAL 30 DAY', [$uid])) / 60);
    // Thời gian ôn luyện: cộng khoảng cách giữa các câu liên tiếp trong cùng một phiên (nghỉ quá 10 phút coi là phiên mới)
    $prev = null;
    foreach (array_column(rows("SELECT UNIX_TIMESTAMP(created_at) t FROM learn_events WHERE user_id = ? AND source = 'practice' AND created_at >= NOW() - INTERVAL 30 DAY ORDER BY created_at", [$uid]), 't') as $t) {
        $t = (int)$t; $gap = $prev === null ? 600 : $t - $prev;
        $min30 += ($gap <= 600 ? $gap : 30) / 60; $prev = $t;
    }
    $min30 = (int)round($min30);
    $ansPerMin = (int)val('SELECT COUNT(*) FROM learn_events WHERE user_id = ? AND created_at >= NOW() - INTERVAL 30 DAY', [$uid]);
    $hw = hw_for_student($uid);
    $hwDone = count(array_filter($hw, fn($h) => $h['sub_id'] && !$h['is_late']));
    $hwLate = count(array_filter($hw, fn($h) => $h['sub_id'] && $h['is_late']));
    $hwMiss = count(array_filter($hw, fn($h) => !$h['sub_id'] && $h['due_at'] && strtotime($h['due_at']) < time()));
    // Nộp muộn tính nửa điểm; làm mượt khi mới có ít bài để một bài không kéo cả chiều xuống 0
    $hwN = $hwDone + $hwLate + $hwMiss;
    $hwRate = $hwN ? ($hwDone + 0.5 * $hwLate + 0.5) / ($hwN + 1) : null;
    $slots = ['Sáng' => 0, 'Trưa' => 0, 'Chiều' => 0, 'Tối' => 0, 'Khuya' => 0];
    foreach (rows('SELECT HOUR(created_at) h, COUNT(*) n FROM learn_events WHERE user_id = ? AND created_at >= NOW() - INTERVAL 30 DAY GROUP BY h', [$uid]) as $r) {
        $h = (int)$r['h'];
        $slots[$h >= 5 && $h < 11 ? 'Sáng' : ($h < 14 && $h >= 11 ? 'Trưa' : ($h >= 14 && $h < 18 ? 'Chiều' : ($h >= 18 && $h < 22 ? 'Tối' : 'Khuya')))] += (int)$r['n'];
    }
    $slotSum = array_sum($slots);
    arsort($slots);
    $topSlot = $slotSum ? array_key_first($slots) : null;
    $lateShare = $slotSum ? $slots['Khuya'] / $slotSum : 0;
    $goalMin = (int)($pf['daily_min'] ?? 0);
    [$liveOk, $liveN] = function_exists('live_attendance_rate') ? live_attendance_rate($uid, 30) : [0, 0];
    $liveRate = $liveN ? $liveOk / $liveN : null;
    $behScore = lm_mix([[min(1, $days30 / 15), 0.5], [$hwRate, 0.3], [$goalMin && $days30 ? min(1, ($min30 / max(1, $days30)) / $goalMin) : null, 0.2], [$liveRate, 0.4]]);
    if ($days30 === 0 && $hwRate === null) $behScore = $lastDay ? 0 : null;
    $dims['behavior'] = ['name' => 'Đặc điểm hành vi', 'icon' => 'calendar', 'score' => $behScore, 'level' => lm_level($behScore),
        'summary' => $lastDay ? ('Học ' . $days30 . '/30 ngày gần đây' . ($idle >= 3 ? ', đã ' . $idle . ' ngày chưa vào học' : '') . ($topSlot ? ', hay học buổi ' . mb_strtolower($topSlot) : '') . '.') : 'Chưa có buổi học nào.',
        'facts' => [
            ['Số ngày học (30 ngày)', $days30 . ' ngày' . ($lastDay ? ' · lần cuối ' . ($idle === 0 ? 'hôm nay' : $idle . ' ngày trước') : '')],
            ['Thời lượng (30 ngày)', $min30 . ' phút · ' . $ansPerMin . ' câu đã làm'],
            ['Bài tập về nhà', $hw ? $hwDone . ' đúng hạn · ' . $hwLate . ' muộn · ' . $hwMiss . ' quá hạn chưa nộp' : 'Chưa được giao'],
            ['Chuyên cần học trực tuyến', $liveN ? $liveOk . '/' . $liveN . ' buổi có mặt (30 ngày)' : 'Chưa có buổi học trực tuyến'],
            ['Khung giờ học nhiều nhất', $topSlot ? $topSlot . ($lateShare >= 0.3 ? ' · ' . (int)round($lateShare * 100) . '% học sau 22 giờ' : '') : '—'],
        ]];
    $raw += ['live_ok' => $liveOk, 'live_n' => $liveN, 'days30' => $days30, 'idle' => $idle, 'hw_miss' => $hwMiss, 'hw_late' => $hwLate, 'late_share' => $lateShare, 'min30' => $min30, 'last_day' => $lastDay];

    // 4. Động lực học tập: hoạt động tự chủ động, xu hướng điểm thưởng, chuỗi ngày, tự đánh giá
    $selfAns = (int)val("SELECT COUNT(*) FROM learn_events WHERE user_id = ? AND source = 'practice' AND created_at >= NOW() - INTERVAL 14 DAY", [$uid]);
    $selfExam = (int)val("SELECT COUNT(*) FROM exam_attempts a JOIN exams ex ON ex.id = a.exam_id AND ex.audience = 'self' WHERE a.user_id = ? AND a.started_at >= NOW() - INTERVAL 14 DAY", [$uid]);
    $tutor = (int)val('SELECT COUNT(*) FROM ai_tutor_sessions WHERE user_id = ? AND started_at >= NOW() - INTERVAL 14 DAY', [$uid]);
    $xp7 = (int)val('SELECT COALESCE(SUM(points), 0) FROM xp_events WHERE user_id = ? AND created_at >= NOW() - INTERVAL 7 DAY', [$uid]);
    $xpPrev = (int)val('SELECT COALESCE(SUM(points), 0) FROM xp_events WHERE user_id = ? AND created_at >= NOW() - INTERVAL 14 DAY AND created_at < NOW() - INTERVAL 7 DAY', [$uid]);
    $stk = streak($uid);
    $initiative = $selfAns + $selfExam * 8 + $tutor * 5;
    $trend = $xp7 + $xpPrev === 0 ? null : ($xpPrev === 0 ? 1.0 : min(1.0, $xp7 / $xpPrev));
    $motScore = lm_mix([[$initiative || $xp7 || $xpPrev ? min(1, $initiative / 40) : null, 0.35], [$trend, 0.25], [$xp7 || $xpPrev ? min(1, $stk / 7) : null, 0.15],
                        [isset($pf['motivation']) ? ((int)$pf['motivation'] - 1) / 4 : null, 0.25]]);
    $dims['motivation'] = ['name' => 'Động lực học tập', 'icon' => 'flame', 'score' => $motScore, 'level' => lm_level($motScore),
        'summary' => $trend === null ? 'Chưa có hoạt động để đánh giá động lực.' : ($xp7 >= $xpPrev ? 'Tuần này tích cực hơn hoặc bằng tuần trước' : 'Tuần này ít hoạt động hơn tuần trước (' . $xp7 . ' so với ' . $xpPrev . ' XP)') . ($initiative ? ', có tự giác ôn luyện ngoài giờ.' : ', chưa thấy tự ôn luyện thêm.'),
        'facts' => [
            ['Tự giác ôn luyện (14 ngày)', $selfAns . ' câu tự luyện · ' . $selfExam . ' đề tự tạo · ' . $tutor . ' buổi học cùng gia sư AI'],
            ['Điểm thưởng XP', $xp7 . ' XP tuần này · ' . $xpPrev . ' XP tuần trước'],
            ['Chuỗi ngày học', $stk . ' ngày liên tiếp'],
            ['Tự đánh giá hứng thú', isset($pf['motivation']) ? $pf['motivation'] . '/5 · ' . LP_MOTIVATION[(int)$pf['motivation']] : 'Chưa khai'],
        ]];
    $raw += ['initiative' => $initiative, 'xp7' => $xp7, 'xp_prev' => $xpPrev, 'streak' => $stk];

    // 5. Cảm xúc học tập: hệ thống tự nhận biết từ cách làm bài (chính), đối chiếu với lời em tự chia sẻ (phụ, không bắt buộc)
    $af = affect_infer($uid);
    $ck = rows('SELECT * FROM learner_checkins WHERE user_id = ? AND created_at >= NOW() - INTERVAL 30 DAY ORDER BY created_at DESC', [$uid]);
    $cnt = [4 => 0, 3 => 0, 2 => 0, 1 => 0]; $hard = 0; $nd = 0;
    foreach ($ck as $c) { $cnt[(int)$c['mood']]++; if ($c['difficulty'] !== null) { $nd++; if ((int)$c['difficulty'] === 3) $hard++; } }
    $avgMood = $ck ? array_sum(array_map(fn($c) => (int)$c['mood'], $ck)) / count($ck) : null;
    $recentNeg = count(array_filter(array_slice($ck, 0, 5), fn($c) => (int)$c['mood'] <= 2));
    $selfScore = $avgMood === null ? null : ($avgMood - 1) / 3 * 100;
    $emoScore = $af['score'] === null ? ($selfScore === null ? null : (int)round($selfScore)) : (int)round($selfScore === null ? $af['score'] : 0.75 * $af['score'] + 0.25 * $selfScore);
    $negTitles = array_values(array_unique(array_map(fn($c) => $c['title'], array_filter($ck, fn($c) => (int)$c['mood'] <= 2))));
    $afSum = $af['state'] ? 'Hệ thống nhận thấy gần đây em ' . mb_strtolower(AFFECT_STATES[$af['state']][1]) . ($af['evidence'] ? ' — dựa trên ' . count($af['evidence']) . ' dấu hiệu bên dưới' : '') . '.'
        : 'Chưa có bài làm để nhận biết cảm xúc.';
    $dims['emotion'] = ['name' => 'Cảm xúc học tập', 'icon' => 'heart', 'score' => $emoScore, 'level' => lm_level($emoScore),
        'summary' => $afSum . ($ck && $recentNeg >= 2 ? ' Em cũng tự chia sẻ hay bối rối, mệt (' . $recentNeg . '/5 lần gần nhất).' : ''),
        'affect' => $af, 'moods' => $ck ? $cnt : null,
        'facts' => [
            ['Tự nhận biết (14 ngày)', affect_label($af['state']) . ($af['n'] ? ' · từ ' . $af['n'] . ' câu đã làm' : '')],
            ['Em tự chia sẻ (30 ngày)', $ck ? count($ck) . ' lần · gần nhất ' . LC_MOODS[(int)$ck[0]['mood']][0] . ' ' . mb_strtolower(LC_MOODS[(int)$ck[0]['mood']][1]) : 'Chưa chia sẻ (không bắt buộc)'],
            ['Bối rối, mệt ở', $negTitles ? implode('; ', array_slice($negTitles, 0, 3)) : '—'],
        ]];
    $raw += ['affect' => $af, 'checkins' => $ck, 'recent_neg' => $recentNeg, 'hard_share' => $nd ? $hard / $nd : null, 'n_checkins' => count($ck)];

    // 6. Năng lực hiện tại: mức thành thạo kỹ năng, điểm gần đây, mức đạt chuẩn đầu ra từng khóa
    $ms = array_filter(user_mastery($uid), fn($r) => (int)$r['n'] >= 2);
    $avgM = $ms ? array_sum(array_map(fn($r) => (float)$r['mastery'], $ms)) / count($ms) : null;
    $nStrong = count(array_filter($ms, fn($r) => (float)$r['mastery'] >= 0.7));
    $nWeak = count(array_filter($ms, fn($r) => (float)$r['mastery'] < 0.5));
    $recent = array_map('intval', array_column(rows('(SELECT percent, submitted_at FROM quiz_attempts WHERE user_id = ? AND submitted_at IS NOT NULL)
                   UNION ALL (SELECT percent, submitted_at FROM exam_attempts WHERE user_id = ? AND submitted_at IS NOT NULL) ORDER BY submitted_at DESC LIMIT 10', [$uid, $uid]), 'percent'));
    $recentAvg = $recent ? array_sum($recent) / count($recent) : null;
    $abScore = lm_mix([[$avgM, 0.6], [$recentAvg !== null ? $recentAvg / 100 : null, 0.4]]);
    $outcomes = [];
    foreach (rows("SELECT co.id, co.title FROM courses co WHERE co.status = 'published' AND co.id IN (SELECT x.course_id FROM " . student_courses_sql() . ' x) ORDER BY co.title LIMIT 6', [$uid, $uid]) as $co) {
        $sk = course_skills((int)$co['id']);
        if (!$sk) continue;
        $um = user_mastery($uid, array_keys($sk));
        $ok = count(array_filter($um, fn($r) => (float)$r['mastery'] >= 0.7));
        $outcomes[] = ['title' => $co['title'], 'ok' => $ok, 'of' => count($sk), 'pct' => (int)round($ok * 100 / count($sk))];
    }
    $dims['ability'] = ['name' => 'Năng lực hiện tại', 'icon' => 'target', 'score' => $abScore, 'level' => lm_level($abScore),
        'summary' => $ms ? $nStrong . ' kỹ năng đã vững, ' . $nWeak . ' kỹ năng chưa vững trên ' . count($ms) . ' kỹ năng đã luyện.' : 'Chưa đủ bài làm để đánh giá năng lực.',
        'outcomes' => $outcomes,
        'facts' => [
            ['Mức thành thạo trung bình', $avgM !== null ? (int)round($avgM * 100) . '%' : '—'],
            ['Điểm 10 bài gần nhất', $recentAvg !== null ? number_format($recentAvg / 10, 1, ',', '') . '/10' : '—'],
            ['Kỹ năng vững / chưa vững', $nStrong . ' / ' . $nWeak],
        ]];
    $raw += ['avg_m' => $avgM, 'n_skills' => count($ms), 'n_weak' => $nWeak, 'recent_avg' => $recentAvg, 'outcomes' => $outcomes];

    $points = (int)val('SELECT COUNT(*) FROM learn_events WHERE user_id = ?', [$uid]) + count($ck) + ($pf ? 1 : 0) + (int)val('SELECT COUNT(*) FROM study_days WHERE user_id = ?', [$uid]);
    return ['dims' => $dims, 'raw' => $raw, 'points' => $points, 'student' => $st];
}

/* ---------- Bộ máy ra quyết định thích ứng: nhu cầu → phương án theo 3 nhánh ---------- */

/** Bài học (lý thuyết) nên xem lại cho một kỹ năng: bài không phải kiểm tra, cùng chương với câu hỏi của kỹ năng đó */
function lm_lesson_for_skill(int $uid, int $skillId): ?array
{
    $q = row("SELECT l.chapter_id, l.id quiz_id, l.title FROM questions q JOIN lesson_questions lq ON lq.question_id = q.id JOIN lessons l ON l.id = lq.lesson_id AND l.status = 'published'
               JOIN chapters ch ON ch.id = l.chapter_id WHERE q.skill_id = ? AND ch.course_id IN (SELECT x.course_id FROM " . student_courses_sql() . ' x)
              ORDER BY ch.sort_order, l.sort_order LIMIT 1', [$skillId, $uid, $uid]);
    if (!$q) return null;
    return row("SELECT id, title, type FROM lessons WHERE chapter_id = ? AND status = 'published' AND type <> 'quiz' ORDER BY sort_order, id LIMIT 1", [$q['chapter_id']])
        ?: ['id' => (int)$q['quiz_id'], 'title' => $q['title'], 'type' => 'quiz'];
}

/**
 * Xác định nhu cầu thích ứng từ mô hình. Mỗi nhu cầu có các phương án theo 3 nhánh (nội dung / nhiệm vụ / hỗ trợ).
 * Phương án: [branch, title, message, skill_id, lesson_id, target_n, url]
 */
function learner_needs(int $uid, array $model): array
{
    $raw = $model['raw']; $name = first_name((string)($model['student']['name'] ?? 'em'));
    $out = [];
    $add = function (string $code, string $dim, int $prio, string $title, string $why, array $opts) use (&$out) {
        $out[] = ['code' => $code, 'dim' => $dim, 'prio' => $prio, 'title' => $title, 'why' => $why, 'options' => array_values(array_filter($opts))];
    };
    $opt = fn(string $branch, string $title, string $msg = '', ?int $skill = null, ?int $lesson = null, ?int $n = null, string $url = '') =>
        ['branch' => $branch, 'title' => $title, 'message' => $msg, 'skill_id' => $skill, 'lesson_id' => $lesson, 'target_n' => $n, 'url' => $url];

    // Kỹ năng chưa vững (năng lực hiện tại)
    $weak = rows('SELECT sm.skill_id, sm.mastery, sm.n, s.name FROM skill_mastery sm JOIN skills s ON s.id = sm.skill_id
                   WHERE sm.user_id = ? AND sm.mastery < 0.5 AND sm.n >= 2 ORDER BY sm.mastery ASC LIMIT 2', [$uid]);
    foreach ($weak as $w) {
        $sid = (int)$w['skill_id']; $ls = lm_lesson_for_skill($uid, $sid);
        $add('weak:' . $sid, 'ability', 3, 'Chưa vững: ' . $w['name'], 'Mức thành thạo ' . (int)round($w['mastery'] * 100) . '% sau ' . (int)$w['n'] . ' câu đã làm.', [
            $ls ? $opt('content', 'Học lại bài “' . $ls['title'] . '”', 'Em xem lại bài “' . $ls['title'] . '” trước khi luyện tiếp phần ' . $w['name'] . ' nhé.', $sid, (int)$ls['id'], null, url('lesson', ['id' => $ls['id']])) : null,
            $opt('task', 'Luyện 10 câu “' . $w['name'] . '” từ dễ đến khó', 'Em luyện 10 câu phần ' . $w['name'] . ', hệ thống sẽ cho câu dễ trước rồi tăng dần.', $sid, null, 10, url('practice', ['skill' => $sid])),
            $opt('support', 'Nhắn hướng dẫn và gợi ý hỏi gia sư AI', 'Phần ' . $w['name'] . ' em còn sai nhiều. Khi làm, em bấm “Gợi ý” hoặc hỏi gia sư AI từng bước; chỗ nào chưa hiểu em nhắn thầy/cô nhé.', $sid),
        ]);
    }
    // Nhận thức: dừng ở mức thấp, chưa lên được mức vận dụng
    if ($raw['weak_cog'] && in_array($raw['weak_cog'], ['th', 'vd', 'vdc'], true)) {
        $lv = cog_label($raw['weak_cog']);
        $add('cog:' . $raw['weak_cog'], 'cognitive', 2, 'Còn hạn chế ở câu ' . mb_strtolower($lv), 'Tỉ lệ đúng câu ' . mb_strtolower($lv) . ' dưới 50% (' . (int)round($raw['cog'][$raw['weak_cog']]['r'] * 100) . '%).', [
            $opt('content', 'Xem lại ví dụ mẫu, lời giải chi tiết', 'Em đọc kỹ lời giải các câu ' . mb_strtolower($lv) . ' đã làm sai, chú ý cách lập luận từng bước.'),
            $opt('task', 'Tạo đề tự luyện 15 câu tập trung phần còn yếu', 'Em vào Luyện đề → Tự tạo đề luyện, chọn 15 câu, trọng tâm “phần em còn yếu”.', null, null, 15, url('exams') . '#self'),
            $opt('support', 'Hướng dẫn cách phân tích đề', 'Với câu ' . mb_strtolower($lv) . ', em gạch chân dữ kiện, xác định đề hỏi gì, rồi nhớ lại dạng bài tương tự đã học trước khi làm.'),
        ]);
    }
    // Hành vi: nghỉ học lâu
    if ($raw['idle'] !== null && $raw['idle'] >= 5 || ($raw['last_day'] === null && $raw['classes'])) {
        $add('idle', 'behavior', 3, $raw['idle'] !== null ? $raw['idle'] . ' ngày chưa vào học' : 'Chưa bắt đầu học', 'Nghỉ lâu dễ quên kiến thức, cần nhắc nhở và nhiệm vụ nhỏ để bắt nhịp lại.', [
            $opt('task', 'Nhiệm vụ nhỏ: ôn tập thông minh 5 câu', 'Em chỉ cần 5 phút: vào Ôn tập thông minh làm 5 câu để bắt nhịp lại nhé.', null, null, 5, url('practice', ['new' => 1])),
            $opt('support', 'Nhắn nhắc học (gửi cả phụ huynh)', 'Đã mấy ngày em chưa vào học. Em sắp xếp mỗi ngày 15 phút học đều đặn nhé, thầy/cô đang theo dõi tiến bộ của em.'),
        ]);
    }
    // Hành vi: vắng buổi học trực tuyến
    if ($raw['live_n'] - $raw['live_ok'] >= 2) {
        $add('live_absent', 'behavior', 3, 'Vắng ' . ($raw['live_n'] - $raw['live_ok']) . ' buổi học trực tuyến', 'Có mặt ' . $raw['live_ok'] . '/' . $raw['live_n'] . ' buổi trong 30 ngày.', [
            $opt('content', 'Gửi nhật ký và bài về nhà các buổi vắng', 'Em xem lại nhật ký các buổi đã vắng trong Lịch học, làm bài về nhà và hỏi thầy/cô chỗ chưa hiểu nhé.', null, null, null, url('schedule')),
            $opt('support', 'Nhắn hỏi lý do, báo phụ huynh', 'Mấy buổi gần đây em vắng học trực tuyến. Em có gặp khó khăn gì về giờ học hay thiết bị không? Nhắn thầy/cô để sắp xếp nhé.'),
        ]);
    }
    // Hành vi: bài tập quá hạn
    if ($raw['hw_miss'] >= 1) {
        $add('hw', 'behavior', 2, $raw['hw_miss'] . ' bài tập quá hạn chưa nộp', 'Ảnh hưởng điểm thành phần và việc nắm bài.', [
            $opt('support', 'Nhắc nộp bài, hỏi khó khăn', 'Em còn ' . $raw['hw_miss'] . ' bài tập chưa nộp. Nếu gặp khó ở đâu em nhắn thầy/cô để được hướng dẫn nhé.', null, null, null, url('assignments')),
        ]);
    }
    // Hành vi: học khuya
    if ($raw['late_share'] >= 0.3) {
        $add('late', 'behavior', 1, 'Hay học sau 22 giờ', (int)round($raw['late_share'] * 100) . '% số câu làm sau 22 giờ — ảnh hưởng sức khỏe và hiệu quả ghi nhớ.', [
            $opt('support', 'Gợi ý sắp xếp giờ học hợp lý', 'Em thử chuyển giờ học lên buổi chiều hoặc đầu buổi tối, ngủ đủ giấc sẽ nhớ bài lâu hơn.'),
        ]);
    }
    // Động lực giảm
    $mot = $model['dims']['motivation']['score'];
    if ($mot !== null && $mot < 40 || ($raw['xp_prev'] >= 30 && $raw['xp7'] < $raw['xp_prev'] / 2)) {
        $add('motivation', 'motivation', 2, 'Động lực học tập đang giảm', $raw['xp_prev'] ? 'Tuần này ' . $raw['xp7'] . ' XP so với ' . $raw['xp_prev'] . ' XP tuần trước.' : 'Ít hoạt động tự giác.', [
            $opt('task', 'Mục tiêu nhỏ dễ đạt: 5 câu mỗi ngày trong 1 tuần', 'Thử thách tuần này: mỗi ngày 5 câu ôn tập thông minh. Giữ chuỗi 7 ngày em sẽ nhận thêm XP.', null, null, 35, url('practice', ['new' => 1])),
            $opt('content', 'Gợi ý học cùng gia sư AI (học từng bước, có hỏi đáp)', 'Em thử học bài tiếp theo cùng gia sư AI, vừa học vừa trả lời nên đỡ chán hơn.', null, null, null, url('ai_learn')),
            $opt('support', 'Lời động viên, ghi nhận cố gắng', 'Thầy/cô thấy em đã cố gắng ở những bài trước. Mình đặt mục tiêu nhỏ mỗi ngày thôi, đều đặn là sẽ tiến bộ!'),
        ]);
    }
    // Cảm xúc tiêu cực
    $af = $raw['affect'];
    $afNeg = $af['state'] && in_array($af['state'], ['confused', 'frustrated', 'bored', 'tired'], true) ? $af['state'] : null;
    if ($afNeg === 'bored') {
        $add('bored', 'emotion', 2, 'Có dấu hiệu chán, làm cho xong', implode('; ', array_map(fn($x) => $x[1], array_filter($af['evidence'], fn($x) => $x[0] === 'bored'))) . '.', [
            $opt('content', 'Đổi cách học: học cùng gia sư AI (vừa học vừa hỏi đáp)', 'Thử học bài tiếp theo cùng gia sư AI nhé, có hỏi – đáp nên đỡ chán hơn.', null, null, null, url('ai_learn')),
            $opt('task', 'Thử thách ngắn 5 câu, chậm mà chắc', 'Thử thách hôm nay: 5 câu thôi, đọc kỹ từng câu rồi mới chọn. Đúng cả 5 câu là đạt!', null, null, 5, url('practice', ['new' => 1])),
            $opt('support', 'Nhắn hỏi thăm, nhắc làm chậm lại', 'Thầy/cô thấy em làm khá nhanh nên dễ sai. Mình chậm lại một chút, đọc kỹ đề nhé — em làm được mà!'),
        ]);
    }
    if ($afNeg === 'tired') {
        $add('tired', 'emotion', 2, 'Có dấu hiệu mệt', implode('; ', array_map(fn($x) => $x[1], array_filter($af['evidence'], fn($x) => $x[0] === 'tired'))) . '.', [
            $opt('support', 'Gợi ý chia nhỏ phiên học, nghỉ giải lao', 'Em học thành các phiên ngắn 20–25 phút, nghỉ 5 phút giữa các phiên và tránh học quá khuya nhé.'),
        ]);
    }
    if ($afNeg === 'confused' || $afNeg === 'frustrated' || $raw['recent_neg'] >= 2 || ($raw['hard_share'] !== null && $raw['hard_share'] >= 0.6 && $raw['n_checkins'] >= 3)) {
        $why = $afNeg ? implode('; ', array_map(fn($x) => $x[1], array_filter($af['evidence'], fn($x) => in_array($x[0], ['confused', 'frustrated'], true)))) : '';
        $add('emotion', 'emotion', 3, $afNeg === 'frustrated' ? 'Có dấu hiệu nản' : 'Hay bối rối, thấy bài quá khó', ($why !== '' ? $why : $raw['recent_neg'] . '/5 lần tự chia sẻ gần nhất là bối rối hoặc mệt') . '.', [
            $opt('content', 'Hạ mức độ: quay lại câu nhận biết, thông hiểu', 'Mình lùi lại một bước: em luyện các câu cơ bản trước cho chắc rồi mới làm câu khó nhé.', null, null, null, url('practice', ['build' => 1])),
            $opt('support', 'Hỏi thăm, động viên, hẹn hướng dẫn riêng', 'Thầy/cô thấy dạo này em hơi vất vả với bài. Em cứ nhắn chỗ nào chưa hiểu, mình cùng gỡ từng phần nhé.'),
        ]);
    }
    // Giỏi: cần nâng cao
    if ($raw['avg_m'] !== null && $raw['avg_m'] >= 0.85 && $raw['n_skills'] >= 4 && ($raw['recent_avg'] ?? 0) >= 80) {
        $add('advanced', 'ability', 1, 'Đã vững — nên nâng độ khó', 'Mức thành thạo trung bình ' . (int)round($raw['avg_m'] * 100) . '%, điểm gần đây ' . number_format($raw['recent_avg'] / 10, 1, ',', '') . '/10.', [
            $opt('task', 'Tạo đề tự luyện 30 câu có câu vận dụng cao', 'Em thử sức với đề tự luyện 30 câu, có cả câu vận dụng cao.', null, null, 30, url('exams') . '#self'),
            $opt('content', 'Gợi ý lớp/khóa nâng cao, ôn thi học sinh giỏi', 'Em đã nắm chắc kiến thức cơ bản, thầy/cô gợi ý em học thêm phần nâng cao.', null, null, null, url('catalog')),
        ]);
    }
    // Ôn tập đến hạn
    $due = review_skills($uid, 5);
    if (count($due) >= 3) {
        $add('review', 'ability', 1, count($due) . ' kỹ năng đến lịch ôn tập', 'Ôn đúng lúc giúp nhớ lâu (lịch ôn ngắt quãng).', [
            $opt('task', 'Ôn tập thông minh ~5 phút', 'Em có ' . count($due) . ' kỹ năng đến hạn ôn, vào Ôn tập thông minh làm một lượt nhé.', null, null, 6, url('practice', ['new' => 1])),
        ]);
    }
    // Chưa có dữ liệu nền
    if (!$raw['profile']) {
        $add('profile', 'background', 1, 'Chưa điền phiếu thông tin người học', 'Thiếu mục tiêu, thời gian học, cách học ưa thích nên đề xuất chưa sát.', [
            $opt('support', 'Nhắc em điền phiếu thông tin (1 phút)', 'Em dành 1 phút điền phiếu “Về em” trong Hồ sơ người học để hệ thống gợi ý bài vừa sức hơn nhé.', null, null, null, url('learner') . '#survey'),
        ]);
    }
    if (!$raw['levels'] && $raw['classes']) {
        $add('placement', 'background', 1, 'Chưa làm kiểm tra đầu vào', 'Chưa có mốc trình độ ban đầu để so sánh tiến bộ.', [
            $opt('task', 'Làm bài kiểm tra đầu vào', 'Em làm bài kiểm tra đầu vào để hệ thống biết em đang ở mức nào nhé.', null, null, null, url('placement')),
        ]);
    }
    // Cảnh báo thích ứng từ Phiếu tự đánh giá (Phiếu A) của sinh viên
    if (function_exists('sv_on') && sv_on() && ($sp = sv_profile($uid))) {
        $dm = ['background' => 'background', 'cognitive' => 'cognitive', 'behavior' => 'behavior', 'motivation' => 'motivation', 'emotion' => 'emotion', 'needs' => 'background', 'accept' => 'background'];
        foreach ($sp['alerts'] as $a) {
            if ($a['level'] === 'info') continue;
            $t = preg_split('/[;.]\s/u', $a['gv'])[0];
            $add('sv:' . $a['code'], $dm[$a['dim']] ?? 'background', $a['level'] === 'high' ? 3 : 2, 'Tự đánh giá: ' . $a['title'], $a['why'] . ' (Phiếu tự đánh giá)', [
                $opt($a['branch'], rtrim($t, '.'), $a['sv']),
            ]);
        }
    }
    usort($out, fn($a, $b) => $b['prio'] <=> $a['prio']);
    return $out;
}

/* ---------- Phương án giáo viên đã giao: theo dõi & đánh giá ---------- */

/** Tự đánh dấu hoàn thành các phương án đã có bằng chứng (đã luyện đủ câu, đã học xong bài) */
function adapt_refresh(int $sid): void
{
    foreach (rows("SELECT * FROM adapt_actions WHERE student_id = ? AND status = 'open'", [$sid]) as $a) {
        $done = false;
        if ($a['branch'] === 'task' && $a['target_n']) {
            $n = (int)val('SELECT COUNT(*) FROM learn_events WHERE user_id = ? AND created_at >= ?' . ($a['skill_id'] ? ' AND skill_id = ' . (int)$a['skill_id'] : ''), [$sid, $a['created_at']]);
            $done = $n >= (int)$a['target_n'];
        } elseif ($a['branch'] === 'content' && $a['lesson_id']) {
            $done = (bool)val('SELECT 1 FROM lesson_progress WHERE user_id = ? AND lesson_id = ? AND completed_at >= ?', [$sid, $a['lesson_id'], $a['created_at']])
                 || (bool)val('SELECT 1 FROM quiz_attempts WHERE user_id = ? AND lesson_id = ? AND submitted_at >= ?', [$sid, $a['lesson_id'], $a['created_at']]);
        }
        if ($done) q("UPDATE adapt_actions SET status = 'done', done_at = NOW() WHERE id = ?", [$a['id']]);
    }
}

/** Danh sách phương án kèm tiến độ và hiệu quả (so sánh trước/sau) */
function adapt_list(int $sid, int $limit = 20, ?string $status = null): array
{
    $rows = rows('SELECT aa.*, t.name teacher_name, s.name skill_name, sm.mastery m_now, l.title lesson_title FROM adapt_actions aa
                   LEFT JOIN users t ON t.id = aa.teacher_id LEFT JOIN skills s ON s.id = aa.skill_id
                   LEFT JOIN skill_mastery sm ON sm.user_id = aa.student_id AND sm.skill_id = aa.skill_id LEFT JOIN lessons l ON l.id = aa.lesson_id
                  WHERE aa.student_id = ?' . ($status ? ' AND aa.status = ' . db()->quote($status) : '') . ' ORDER BY aa.status = \'open\' DESC, aa.created_at DESC LIMIT ' . (int)$limit, [$sid]);
    foreach ($rows as &$a) {
        $a['progress'] = null;
        if ($a['branch'] === 'task' && $a['target_n']) {
            $n = (int)val('SELECT COUNT(*) FROM learn_events WHERE user_id = ? AND created_at >= ?' . ($a['skill_id'] ? ' AND skill_id = ' . (int)$a['skill_id'] : ''), [$sid, $a['created_at']]);
            $a['progress'] = [min($n, (int)$a['target_n']), (int)$a['target_n']];
        }
        $a['effect'] = null;
        $since = $a['skill_id'] ? (int)val('SELECT COUNT(*) FROM learn_events WHERE user_id = ? AND skill_id = ? AND created_at >= ?', [$sid, $a['skill_id'], $a['created_at']]) : 0;
        if ($a['skill_id'] && $a['m_before'] !== null && $a['m_now'] !== null && $since > 0) {
            $a['effect'] = ['kind' => 'mastery', 'before' => (int)round((float)$a['m_before'] * 100), 'after' => (int)round((float)$a['m_now'] * 100)];
        } elseif (!$a['skill_id'] && strtotime($a['created_at']) < time() - 86400) {
            $before = (int)val('SELECT COUNT(*) FROM study_days WHERE user_id = ? AND day >= DATE(?) - INTERVAL 7 DAY AND day < DATE(?)', [$sid, $a['created_at'], $a['created_at']]);
            $after = (int)val('SELECT COUNT(*) FROM study_days WHERE user_id = ? AND day >= DATE(?) AND day < DATE(?) + INTERVAL 7 DAY', [$sid, $a['created_at'], $a['created_at']]);
            $a['effect'] = ['kind' => 'days', 'before' => $before, 'after' => $after];
        }
    }
    unset($a);
    return $rows;
}

function adapt_effect_html(?array $e): string
{
    if (!$e) return '<span class="muted small">Đang theo dõi</span>';
    $d = $e['after'] - $e['before'];
    $cls = $d > 0 ? 'up' : ($d < 0 ? 'down' : 'flat');
    $txt = $e['kind'] === 'mastery' ? 'Thành thạo ' . $e['before'] . '% → ' . $e['after'] . '%' : 'Ngày học/tuần ' . $e['before'] . ' → ' . $e['after'];
    return '<span class="effect ' . $cls . '">' . e($txt) . ' <b>' . ($d > 0 ? '+' : '') . $d . ($e['kind'] === 'mastery' ? '' : '') . '</b></span>';
}

/** Giáo viên giao một phương án cho học sinh */
function adapt_assign(array $teacher, int $sid, ?int $classId, array $in): int
{
    $branch = (string)($in['branch'] ?? '');
    if (!isset(ADAPT_BRANCHES[$branch])) throw new InvalidArgumentException('Chọn nhánh phương án.');
    $title = trim((string)($in['title'] ?? ''));
    if ($title === '') throw new InvalidArgumentException('Nhập tên phương án.');
    $skill = (int)($in['skill_id'] ?? 0) ?: null;
    $lesson = (int)($in['lesson_id'] ?? 0) ?: null;
    $n = (int)($in['target_n'] ?? 0) ?: null;
    $msg = trim((string)($in['message'] ?? ''));
    $mBefore = $skill ? val('SELECT mastery FROM skill_mastery WHERE user_id = ? AND skill_id = ?', [$sid, $skill]) : null;
    $id = insert('adapt_actions', ['student_id' => $sid, 'teacher_id' => $teacher['id'], 'class_id' => $classId, 'branch' => $branch,
        'need' => mb_substr((string)($in['need'] ?? 'custom'), 0, 40), 'title' => mb_substr($title, 0, 200), 'message' => mb_substr($msg, 0, 600) ?: null,
        'skill_id' => $skill, 'lesson_id' => $lesson, 'target_n' => $n, 'm_before' => $mBefore]);
    $link = trim((string)($in['url'] ?? ''));
    if ($link === '' || str_contains($link, '://') || str_starts_with($link, '/') || !preg_match('~^(index\.php\?p=)?[a-z_]+([?#]|$)~', $link)) $link = url('learner') . '#adapt';
    $who = $teacher['role'] === 'admin' ? 'Trung tâm' : (preg_match('/^(thầy|cô)\s/iu', (string)$teacher['name']) ? $teacher['name'] : 'Thầy/cô ' . $teacher['name']);
    notify([$sid], $who . ' giao riêng cho em: ' . $title, $msg, $link, 'info');
    if (!empty($in['to_parent'])) {
        $parents = array_map('intval', array_column(rows('SELECT parent_id FROM parent_links WHERE student_id = ?', [$sid]), 'parent_id'));
        if ($parents) notify($parents, $who . ' gửi phương án hỗ trợ cho con: ' . $title, $msg, url('learner', ['id' => $sid]), 'info');
    }
    return (int)$id;
}

/** Phương án thầy cô giao riêng còn mở — hiện trong "Nhiệm vụ hôm nay" của học sinh */
function adapt_missions(int $sid): array
{
    adapt_refresh($sid);
    $out = [];
    foreach (rows("SELECT * FROM adapt_actions WHERE student_id = ? AND status = 'open' ORDER BY created_at DESC LIMIT 2", [$sid]) as $a) {
        $url = $a['branch'] === 'task' && $a['skill_id'] ? url('practice', ['skill' => $a['skill_id']]) : ($a['lesson_id'] ? url('lesson', ['id' => $a['lesson_id']]) : url('learner') . '#adapt');
        $out[] = ['key' => 'adapt' . $a['id'], 'icon' => ADAPT_BRANCHES[$a['branch']][1], 'title' => 'Thầy cô giao: ' . $a['title'], 'sub' => ADAPT_BRANCHES[$a['branch']][0] . ' · ' . ($a['message'] ? mb_strimwidth($a['message'], 0, 80, '…') : 'giao ' . time_ago($a['created_at'])), 'url' => $url, 'done' => false];
    }
    return $out;
}

/* ---------- Hiển thị ---------- */

/** Biểu đồ mạng nhện 5 chiều có số đo (thông tin nền không có điểm) */
function learner_radar(array $dims): string
{
    $keys = ['cognitive', 'behavior', 'motivation', 'emotion', 'ability'];
    $short = ['cognitive' => 'Nhận thức', 'behavior' => 'Hành vi', 'motivation' => 'Động lực', 'emotion' => 'Cảm xúc', 'ability' => 'Năng lực'];
    $cx = 160; $cy = 150; $R = 100; $n = count($keys);
    $pt = function (int $i, float $r) use ($cx, $cy, $n) { $a = -M_PI / 2 + 2 * M_PI * $i / $n; return [$cx + $r * cos($a), $cy + $r * sin($a)]; };
    $s = '<svg class="radar" viewBox="0 0 320 300" role="img" aria-label="Biểu đồ mô hình người học">';
    foreach ([0.25, 0.5, 0.75, 1] as $f) {
        $p = []; for ($i = 0; $i < $n; $i++) { [$x, $y] = $pt($i, $R * $f); $p[] = round($x, 1) . ',' . round($y, 1); }
        $s .= '<polygon class="rd-grid" points="' . implode(' ', $p) . '"/>';
    }
    $poly = [];
    foreach ($keys as $i => $k) {
        [$x, $y] = $pt($i, $R); $s .= '<line class="rd-axis" x1="' . $cx . '" y1="' . $cy . '" x2="' . round($x, 1) . '" y2="' . round($y, 1) . '"/>';
        $v = $dims[$k]['score'];
        [$px, $py] = $pt($i, $R * max(0.04, ($v ?? 0) / 100)); $poly[] = round($px, 1) . ',' . round($py, 1);
        [$lx, $ly] = $pt($i, $R + 26);
        $anchor = abs($lx - $cx) < 8 ? 'middle' : ($lx > $cx ? 'start' : 'end');
        $s .= '<text class="rd-lbl" x="' . round($lx, 1) . '" y="' . round($ly, 1) . '" text-anchor="' . $anchor . '">' . e($short[$k]) . '</text>'
            . '<text class="rd-val" x="' . round($lx, 1) . '" y="' . round($ly + 15, 1) . '" text-anchor="' . $anchor . '">' . ($v === null ? '—' : $v) . '</text>';
    }
    $s .= '<polygon class="rd-shape" points="' . implode(' ', $poly) . '"/>';
    foreach ($poly as $p) { [$x, $y] = explode(',', $p); $s .= '<circle class="rd-dot" cx="' . $x . '" cy="' . $y . '" r="3.5"/>'; }
    return $s . '</svg>';
}

/** Vòng lặp 7 bước của mô hình, kèm số liệu thực của học sinh ở từng bước */
function learner_cycle(array $model, array $needs, array $actions): array
{
    $measured = count(array_filter($model['dims'], fn($d) => $d['score'] !== null)) + 1;
    $open = count(array_filter($actions, fn($a) => $a['status'] === 'open'));
    $done = count(array_filter($actions, fn($a) => $a['status'] === 'done'));
    $eff = array_filter(array_map(fn($a) => $a['effect'] ? $a['effect']['after'] - $a['effect']['before'] : null, $actions), fn($x) => $x !== null);
    $up = count(array_filter($eff, fn($x) => $x > 0));
    return [
        ['Thu thập dữ liệu', num($model['points']) . ' điểm dữ liệu', 'database'],
        ['Xây dựng mô hình', $measured . '/6 chiều có dữ liệu', 'layers'],
        ['Phân tích người học', 'Tự động sau mỗi câu làm', 'activity'],
        ['Xác định nhu cầu', count($needs) . ' nhu cầu', 'flag'],
        ['Thiết kế hoạt động', count($actions) . ' phương án đã giao', 'sliders'],
        ['Theo dõi, cập nhật', $open . ' đang làm · ' . $done . ' xong', 'eye'],
        ['Đánh giá, tối ưu', $eff ? $up . '/' . count($eff) . ' phương án có tiến bộ' : 'Chưa đủ dữ liệu', 'chart'],
    ];
}

/** Bản tóm tắt mô hình dạng văn bản (dùng cho AI phân tích) */
function learner_brief(array $model, array $needs): string
{
    $t = 'Học sinh: ' . ($model['student']['name'] ?? '') . "\n";
    foreach ($model['dims'] as $d) {
        $t .= '## ' . $d['name'] . ($d['score'] !== null ? ' — ' . $d['score'] . '/100 (' . $d['level'] . ')' : '') . "\n" . $d['summary'] . "\n";
        foreach ($d['facts'] as [$k, $v]) $t .= '- ' . $k . ': ' . $v . "\n";
        foreach ($d['bars'] ?? [] as [$k, $v, $n]) $t .= '- Câu ' . mb_strtolower($k) . ': ' . ($v === null ? 'chưa làm' : $v . '% đúng (' . $n . ' câu)') . "\n";
        foreach ($d['outcomes'] ?? [] as $o) $t .= '- Chuẩn đầu ra khóa ' . $o['title'] . ': đạt ' . $o['ok'] . '/' . $o['of'] . ' chủ điểm' . "\n";
    }
    $t .= "\n## Nhu cầu hệ thống xác định\n";
    foreach ($needs as $n) $t .= '- ' . $n['title'] . ' (' . $n['why'] . ")\n";
    return $t;
}

function learner_ai(array $model, array $needs, string $audience, array $viewer): string
{
    $who = ['student' => "gửi trực tiếp cho học sinh (xưng 'em'), giọng khích lệ", 'teacher' => 'gửi cho giáo viên chủ nhiệm, giọng chuyên môn sư phạm, ngắn gọn',
            'parent' => 'gửi cho phụ huynh, dễ hiểu, gợi ý cách phụ huynh hỗ trợ con ở nhà', 'admin' => 'gửi cho cán bộ quản lý trung tâm, ngắn gọn'][$audience] ?? 'ngắn gọn';
    $sys = ai_base_rules() . "\nBạn là chuyên gia dạy học thích ứng dựa trên mô hình hóa người học. Dựa vào mô hình người học 6 chiều (thông tin nền, đặc điểm nhận thức, hành vi, động lực, cảm xúc, năng lực hiện tại), viết bản phân tích " . $who . ".\n"
        . "Gồm đúng 3 phần: '## Nhận định' (3–4 câu, nêu mối liên hệ giữa các chiều, ví dụ cảm xúc tiêu cực ảnh hưởng động lực), '## Dự báo' (nếu giữ nhịp hiện tại 2–4 tuần tới sẽ thế nào, nêu rủi ro), '## Đề xuất ưu tiên' (3 việc cụ thể, mỗi việc một dòng, ghi rõ nhánh Nội dung / Nhiệm vụ / Hỗ trợ). Chỉ dùng số liệu được cung cấp, không bịa. Tối đa 230 chữ.";
    $brief = learner_brief($model, $needs);
    $key = 'learner:' . ($model['student']['id'] ?? 0) . ':' . $audience . ':' . md5($brief);
    if ($c = ai_cache_get($key)) return $c;
    $r = ai_call('learner', $sys, [['role' => 'user', 'text' => $brief]], ['temperature' => 0.4, 'max_tokens' => 1600, 'user' => $viewer]);
    ai_cache_put($key, $r['text']);
    return $r['text'];
}

/** Phản hồi cho giáo viên ở cấp lớp: phương án đã giao + cảm xúc học tập của lớp */
function class_feedback(int $classId): array
{
    $uids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$classId]), 'student_id'));
    $out = ['actions' => [], 'open' => 0, 'done' => 0, 'states' => array_fill_keys(array_keys(AFFECT_STATES), 0), 'worried' => []];
    if (!$uids) return $out;
    $in = in_list($uids);
    foreach (rows('SELECT status, COUNT(*) n FROM adapt_actions WHERE class_id = ? GROUP BY status', [$classId]) as $r) $out[$r['status']] = (int)$r['n'];
    foreach (array_unique(array_map('intval', array_column(rows("SELECT student_id FROM adapt_actions WHERE class_id = ? AND status = 'open'", [$classId]), 'student_id'))) as $s) adapt_refresh($s);
    foreach (rows('SELECT aa.id, aa.student_id, u.name student_name FROM adapt_actions aa JOIN users u ON u.id = aa.student_id WHERE aa.class_id = ? ORDER BY aa.created_at DESC LIMIT 6', [$classId]) as $r) {
        foreach (adapt_list((int)$r['student_id'], 30) as $a) if ((int)$a['id'] === (int)$r['id']) { $out['actions'][] = $a + ['student_name' => $r['student_name']]; break; }
    }
    $names = array_column(rows('SELECT id, name FROM users WHERE id IN (' . $in . ')', $uids), 'name', 'id');
    foreach ($uids as $sid) {
        $af = affect_infer($sid);
        if (!$af['state']) continue;
        $out['states'][$af['state']]++;
        if (in_array($af['state'], ['confused', 'frustrated', 'bored', 'tired'], true)) $out['worried'][] = ['id' => $sid, 'name' => $names[$sid] ?? '', 'state' => $af['state']];
    }
    return $out;
}
