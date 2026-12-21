<?php
/**
 * Tác vụ nền: gửi email trong hàng đợi, nhắc học hằng ngày (giữ chuỗi, quay lại học),
 * báo cáo tuần cho phụ huynh. Chạy qua cron.php (Task Scheduler của Windows)
 * hoặc tự chạy kèm lượt truy cập web, tối đa 5 phút một lần.
 */
declare(strict_types=1);

/** Trả trang cho người dùng rồi mới chạy tiếp việc nền (PHP-FPM hoặc LiteSpeed). Trả về true nếu làm được. */
function bg_finish_request(): bool
{
    static $done = null;
    if ($done !== null) return $done;
    if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); return $done = true; }
    if (function_exists('litespeed_finish_request')) { litespeed_finish_request(); return $done = true; }
    return $done = false;
}

function cron_tick(bool $force = false, bool $remindNow = false): array
{
    $now = time();
    // Chạy kèm lượt xem mà máy chủ không trả trang trước được: chỉ làm tối đa ~4 giây, phần còn lại để lượt sau
    $bg = $force || !empty($GLOBALS['CRON_BG']);
    $t0 = microtime(true);
    $left = fn(): bool => $bg || microtime(true) - $t0 < 4;
    if (!$force && $now - (int)setting('cron_last', '0') < 300) return ['skipped' => 'throttle'];
    $fh = @fopen(ROOT . '/storage/cron.lock', 'c');
    if ($fh && !flock($fh, LOCK_EX | LOCK_NB)) return ['skipped' => 'locked'];
    $log = [];
    try {
        set_setting('cron_last', (string)$now);
        // Nhắc giờ học trực tuyến trước tiên để email nhắc đi ngay trong lượt này
        if (function_exists('live_reminders')) {
            try { if ($n = live_reminders()) $log['live'] = $n; } catch (Throwable $e) { log_error($e); }
        }
        $log['mail'] = process_mail_queue($force ? 40 : ($bg ? 8 : 3));
        $hour = (int)(setting('remind_hour') ?: 19);
        if ($left() && setting('remind_enabled', '1') === '1' && ((int)date('G') >= $hour || $remindNow) && setting('remind_day') !== date('Y-m-d')) {
            set_setting('remind_day', date('Y-m-d'));
            $log['remind'] = send_daily_reminders();
        }
        if ($left() && setting('weekly_report', '1') === '1' && date('N') === '1' && (int)date('G') >= 7 && setting('weekly_day') !== date('Y-m-d')) {
            set_setting('weekly_day', date('Y-m-d'));
            $log['weekly'] = send_weekly_reports();
        }
        // Tự thiết lập lớp cấp độ (tạo lớp, giao khóa, xếp các em chưa có lớp): lần đầu chạy ngay, sau đó mỗi ngày một lần
        if ($left() && function_exists('level_autosetup') && setting('level_setup_day') !== date('Y-m-d')) {
            set_setting('level_setup_day', date('Y-m-d'));
            try { $s = level_autosetup(); if ($s['placed'] || $s['tests'] || !empty($s['practice'])) $log['levels'] = $s; } catch (Throwable $e) { log_error($e); }
        }
        if ($left() && setting('level_readjust', '1') === '1' && date('N') === '1' && (int)date('G') >= 6 && setting('readjust_day') !== date('Y-m-d') && function_exists('level_readjust')) {
            set_setting('readjust_day', date('Y-m-d'));
            try { $log['readjust'] = level_readjust(); } catch (Throwable $e) { log_error($e); }
        }
        if ($left() && function_exists('send_care_digests') && setting('care_digest', '1') === '1' && date('N') === '1' && (int)date('G') >= 7 && setting('care_day') !== date('Y-m-d')) {
            set_setting('care_day', date('Y-m-d'));
            $log['care'] = send_care_digests();
        }
        if ($left() && (int)date('G') >= 6 && (int)date('G') <= 21 && function_exists('hw_due_reminders')) {
            $n = hw_due_reminders();
            if ($n) $log['homework'] = $n;
        }
        // Câu hỏi chưa có mức nhận thức: tự phân loại dần (mỗi lượt 25 câu)
        if ($left() && function_exists('cog_classify_pending')) {
            try { if ($n = cog_classify_pending($bg ? 25 : 3)) $log['cog'] = $n; } catch (Throwable $e) { log_error($e); }
        }
        // Khóa học hết hạn: chốt điểm, cấp giấy chứng nhận; khóa sắp hết hạn: nhắc học viên chưa đạt
        if ($left() && function_exists('cert_auto_tick')) {
            try { if ($c = cert_auto_tick()) $log['certs'] = $c; } catch (Throwable $e) { log_error($e); }
        }
        if (($bg || microtime(true) - $t0 < 1.5) && function_exists('backup_auto_tick')) {
            try { if ($b = backup_auto_tick()) $log['backup'] = $b; } catch (Throwable $e) { log_error($e); $log['backup_error'] = $e->getMessage(); }
        }
        // Việc AI (soạn khóa học) còn dang dở khi giáo viên đã đóng trang: chỉ chạy khi gọi từ lịch hệ thống (cron.php)
        if ($force && function_exists('aic_work') && ai_ready()) {
            $t = microtime(true); $n = 0;
            while (microtime(true) - $t < 100 && $n < 4 && aic_work()) $n++;
            if ($n) $log['ai_jobs'] = $n;
        }
        if ((int)date('G') === 3 || $force) q("DELETE FROM mail_queue WHERE status = 'sent' AND sent_at < NOW() - INTERVAL 60 DAY");
    } catch (Throwable $e) {
        log_error($e);
        $log['error'] = $e->getMessage();
    } finally {
        if ($fh) { flock($fh, LOCK_UN); fclose($fh); }
    }
    return $log;
}

/** Ghi nhận đã nhắc để không nhắc trùng trong ngày */
function reminder_once(int $uid, string $kind): bool
{
    return q('INSERT IGNORE INTO reminder_log (user_id, kind, ref_date) VALUES (?, ?, CURDATE())', [$uid, $kind])->rowCount() > 0;
}

/** Nhắc học kiểu Duolingo: giữ chuỗi ngày học, quay lại sau nhiều ngày, bài kiểm tra còn dang dở */
function send_daily_reminders(): array
{
    $stat = ['streak' => 0, 'comeback' => 0, 'quiz' => 0];
    $students = rows("SELECT u.id, u.name, (SELECT MAX(day) FROM study_days sd WHERE sd.user_id = u.id) last_day
                        FROM users u WHERE u.role = 'student' AND u.status = 'active'
                         AND EXISTS (SELECT 1 FROM class_students cs JOIN classes cl ON cl.id = cs.class_id AND cl.status = 'active' WHERE cs.student_id = u.id)");
    $today = date('Y-m-d');
    foreach ($students as $s) {
        $uid = (int)$s['id'];
        if ($s['last_day'] === $today) continue;
        $first = first_name($s['name']);
        $next = next_lesson_for($uid);
        $link = $next ? url('lesson', ['id' => $next['id']]) : url('learn');
        $lessonLine = $next ? '<p>Bài tiếp theo: <b>' . e($next['title']) . '</b> (' . e($next['course_title']) . ').</p>' : '';
        $st = streak($uid);
        if ($st >= 2 && $s['last_day'] === date('Y-m-d', strtotime('-1 day'))) {
            if (!reminder_once($uid, 'streak')) continue;
            notify([$uid], '🔥 Giữ chuỗi ' . $st . ' ngày học nhé!', 'Học một bài hôm nay để không mất chuỗi.', $link, 'streak');
            mail_user($uid, '🔥 ' . $first . ' ơi, giữ chuỗi ' . $st . ' ngày học nhé!', 'Chuỗi ' . $st . ' ngày học của em sắp bị ngắt!',
                '<p>Hôm nay em chưa học bài nào. Chỉ cần <b>học một bài</b> trước nửa đêm là chuỗi <b>' . $st . ' ngày</b> được giữ nguyên.</p>' . $lessonLine, 'Học ngay', $link);
            $stat['streak']++;
            continue;
        }
        $days = $s['last_day'] ? (int)((strtotime($today) - strtotime($s['last_day'])) / 86400) : 99;
        if (in_array($days, [3, 7, 14], true) || ($days === 99 && !val("SELECT 1 FROM reminder_log WHERE user_id = ? AND kind = 'comeback'", [$uid]))) {
            if (!reminder_once($uid, 'comeback')) continue;
            $txt = $days === 99 ? 'Em chưa bắt đầu học bài nào' : 'Đã ' . $days . ' ngày em chưa vào học';
            notify([$uid], $txt . '. Quay lại học thôi!', $next ? 'Bài tiếp theo: ' . $next['title'] : 'Vào khóa học để học tiếp.', $link, 'info');
            mail_user($uid, $txt . ' — quay lại học cùng ' . site_name() . ' nhé!', $txt . ', thầy cô và các bạn đang chờ em!',
                '<p>Mỗi ngày dành <b>15 phút</b> là đủ để không bị hổng kiến thức.</p>' . $lessonLine, 'Học tiếp', $link);
            $stat['comeback']++;
            continue;
        }
        // Bài kiểm tra đang làm dở
        $open = row('SELECT a.id, l.title FROM quiz_attempts a JOIN lessons l ON l.id = a.lesson_id WHERE a.user_id = ? AND a.submitted_at IS NULL AND (a.deadline_at IS NULL OR a.deadline_at > NOW()) ORDER BY a.id DESC LIMIT 1', [$uid]);
        if ($open && reminder_once($uid, 'quiz')) {
            notify([$uid], 'Em còn bài kiểm tra làm dở: ' . $open['title'], 'Câu trả lời đã được lưu, vào làm tiếp và nộp bài nhé.', url('quiz', ['attempt' => $open['id']]), 'info');
            $stat['quiz']++;
        }
        // Thư nhắc học hằng ngày theo lớp (mỗi em tối đa một thư mỗi ngày)
        if (setting('remind_daily_mail', '1') === '1' && class_daily_mail($uid, $s['name'], $next, $st)) $stat['daily'] = ($stat['daily'] ?? 0) + 1;
    }
    return $stat;
}

/** Thư nhắc học hằng ngày theo từng lớp em đang học: lớp, cấp độ, bài nên học, bài tập sắp hết hạn, lời khuyên theo cấp độ */
function class_daily_mail(int $uid, string $name, ?array $next, int $streak): bool
{
    $classes = rows("SELECT cl.id, cl.name, cl.level_tag FROM class_students cs JOIN classes cl ON cl.id = cs.class_id AND cl.status = 'active'
                      WHERE cs.student_id = ? ORDER BY (cl.level_tag IS NULL), cs.joined_at DESC LIMIT 4", [$uid]);
    if (!$classes || !reminder_once($uid, 'daily')) return false;
    $tips = ['gioi' => 'Thử sức một bài nâng cao hoặc giải thích lại bài cho bạn cùng lớp để hiểu sâu hơn.',
             'kha' => 'Ôn lại chủ đề còn sai nhiều nhất trong bài kiểm tra gần đây, rồi làm thêm 3–5 câu vận dụng.',
             'tb' => 'Học chắc từng bài: xem lại ví dụ mẫu, làm hết phần luyện tập trước khi sang bài mới.',
             'yeu' => 'Chỉ cần 15 phút: xem lại kiến thức nền, làm các câu dễ trước. Chỗ nào chưa hiểu, hỏi trợ lý học tập hoặc thầy cô.'];
    $body = '<p>Chào ' . e(first_name($name)) . ', hôm nay em chưa vào học. Đây là việc nên làm hôm nay:</p>';
    $sec = 0; $seen = [];
    foreach ($classes as $c) {
        $hw = rows("SELECT a.id, a.title, a.due_at FROM assignments a WHERE a.class_id = ? AND a.status = 'published' AND (a.due_at IS NULL OR a.due_at > NOW())
                     AND NOT EXISTS (SELECT 1 FROM assignment_submissions sb WHERE sb.assignment_id = a.id AND sb.student_id = ?) ORDER BY a.due_at IS NULL, a.due_at LIMIT 3", [$c['id'], $uid]);
        $lesson = row("SELECT l.id, l.title, co.title course_title FROM class_courses cc JOIN courses co ON co.id = cc.course_id AND co.status = 'published'
                        JOIN chapters ch ON ch.course_id = co.id JOIN lessons l ON l.chapter_id = ch.id AND l.status = 'published'
                       WHERE cc.class_id = ? AND NOT EXISTS (SELECT 1 FROM lesson_progress lp WHERE lp.lesson_id = l.id AND lp.user_id = ? AND lp.completed_at IS NOT NULL)
                       ORDER BY co.id, ch.sort_order, ch.id, l.sort_order, l.id LIMIT 1", [$c['id'], $uid]);
        $items = [];
        if ($lesson && isset($seen[$lesson['id']])) $lesson = null;
        if ($lesson) $seen[$lesson['id']] = true;
        if ($lesson) $items[] = 'Học bài <a href="' . e(url('lesson', ['id' => $lesson['id']])) . '"><b>' . e($lesson['title']) . '</b></a> <span style="color:#98A0AE">· ' . e($lesson['course_title']) . '</span>';
        foreach ($hw as $h) $items[] = 'Nộp bài tập <a href="' . e(url('assignment', ['id' => $h['id']])) . '"><b>' . e($h['title']) . '</b></a>' . ($h['due_at'] ? ' <span style="color:#C2410C">· hạn ' . e(vn_date($h['due_at'], true)) . '</span>' : '');
        if (!$items && !$c['level_tag']) continue;
        $lvName = $c['level_tag'] ? lv_label($c['level_tag']) : '';
        $body .= mail_h($c['name'] . ($lvName && mb_stripos($c['name'], $lvName) === false ? ' · lớp ' . $lvName : ''), ++$sec);
        if ($items) $body .= mail_checks($items);
        if ($c['level_tag'] && isset($tips[$c['level_tag']])) $body .= mail_note($tips[$c['level_tag']], '💡', 'blue');
    }
    if (!$sec) { if ($next) $body .= mail_checks(['Học bài <b>' . e($next['title']) . '</b> <span style="color:#98A0AE">· ' . e($next['course_title']) . '</span>']); else return false; }
    if ($streak >= 1) $body .= mail_note('Em đang có chuỗi <b>' . $streak . ' ngày</b> học. Học một bài hôm nay để giữ chuỗi nhé!', '🔥', 'amber');
    $link = $next ? url('lesson', ['id' => $next['id']]) : url('learn');
    notify([$uid], '📚 Việc học hôm nay', 'Thầy cô gửi em danh sách việc nên làm hôm nay theo lớp.', $link, 'info');
    return mail_user($uid, '📚 ' . first_name($name) . ' ơi, việc học hôm nay của em', 'Việc học hôm nay', $body, 'Vào học ngay', $link);
}

/** Báo cáo tuần gửi phụ huynh: số ngày học, bài đã học, điểm kiểm tra, năng lực */
function send_weekly_reports(): array
{
    $n = 0;
    foreach (rows("SELECT pl.parent_id, pl.student_id, p.name parent_name, s.name student_name FROM parent_links pl JOIN users p ON p.id = pl.parent_id AND p.status = 'active' JOIN users s ON s.id = pl.student_id") as $l) {
        $sid = (int)$l['student_id'];
        $days = (int)val('SELECT COUNT(*) FROM study_days WHERE user_id = ? AND day >= CURDATE() - INTERVAL 7 DAY', [$sid]);
        $lessons = rows('SELECT l.title, co.title course FROM lesson_progress lp JOIN lessons l ON l.id = lp.lesson_id JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id
                          WHERE lp.user_id = ? AND lp.completed_at >= NOW() - INTERVAL 7 DAY ORDER BY lp.completed_at', [$sid]);
        $quizzes = rows('SELECT l.title, MAX(a.percent) best, MAX(a.passed) passed FROM quiz_attempts a JOIN lessons l ON l.id = a.lesson_id
                          WHERE a.user_id = ? AND a.submitted_at >= NOW() - INTERVAL 7 DAY GROUP BY a.lesson_id, l.title', [$sid]);
        $avg = $quizzes ? (int)round(array_sum(array_column($quizzes, 'best')) / count($quizzes)) : null;
        $sec = 0;
        $body = '<p>Thầy cô gửi phụ huynh tóm tắt việc học tuần qua của <b>' . e($l['student_name']) . '</b>.</p>'
            . mail_h('Kết quả tuần này', ++$sec)
            . mail_stats([[$days . '/7', 'ngày học', $days >= 4 ? 'green' : ($days >= 2 ? 'amber' : 'red')], [count($lessons), 'bài đã học'], [count($quizzes), 'bài kiểm tra'], [$avg === null ? '—' : $avg . '%', 'điểm trung bình', $avg === null ? 'navy' : ($avg >= 70 ? 'green' : 'red')]]);
        if ($quizzes) $body .= mail_h('Điểm các bài kiểm tra', ++$sec) . mail_rows(array_map(fn($q) => [e($q['title']), (int)$q['best'] . '%', $q['passed'] ? 'green' : 'red'], array_slice($quizzes, 0, 10)));
        if ($lessons) $body .= mail_h('Bài con đã học', ++$sec) . mail_checks(array_map(fn($x) => e($x['title']) . ' <span style="color:#98A0AE">· ' . e($x['course']) . '</span>', array_slice($lessons, 0, 8)));
        if (function_exists('affect_infer')) {
            $af = affect_infer($sid);
            if ($af['state'] && $af['n'] > 0) {
                $mood = AFFECT_STATES[$af['state']];
                $tone = ['good' => 'green', 'ok' => 'blue', 'warn' => 'amber', 'bad' => 'red'][$mood[2]] ?? 'blue';
                $msg = ['engaged' => 'Con đang <b>hứng thú</b> với việc học: làm đúng nhiều, tự giác ôn luyện.', 'calm' => 'Con học khá <b>đều và ổn định</b>.',
                        'confused' => 'Con đang <b>vướng</b> ở một số phần, thầy cô sẽ giảng lại và giao bài vừa sức hơn.', 'frustrated' => 'Con có dấu hiệu <b>nản</b> (bỏ dở bài sau vài câu sai). Phụ huynh động viên con giúp thầy cô nhé.',
                        'bored' => 'Con làm bài <b>hơi vội</b> hoặc ít vào học. Phụ huynh hỏi han xem con có chuyện gì không nhé.', 'tired' => 'Con có vẻ <b>mệt</b> khi học lâu hoặc học khuya. Nên cho con học phiên ngắn và ngủ sớm.'][$af['state']] ?? '';
                if ($msg) $body .= mail_h('Tinh thần học tập', ++$sec) . mail_note($msg, $mood[0], $tone);
            }
        }
        $body .= $days < 3 ? mail_note('Con học hơi ít trong tuần này. Phụ huynh nhắc con dành <b>15–20 phút mỗi ngày</b> nhé.', '⚠️', 'amber')
                 : ($days < 5 ? mail_note('Con học khá đều. Cố gắng thêm <b>1–2 ngày</b> mỗi tuần để kiến thức chắc hơn nhé.', '💪', 'blue')
                              : mail_note('Con đang giữ nhịp học rất tốt. Phụ huynh hãy khen con nhé!', '🎉', 'green'));
        notify([(int)$l['parent_id']], 'Báo cáo tuần của ' . $l['student_name'], $days . '/7 ngày học · ' . count($lessons) . ' bài · ' . count($quizzes) . ' bài kiểm tra', url('p_child', ['id' => $sid]), 'info');
        mail_user((int)$l['parent_id'], 'Báo cáo học tập tuần của ' . $l['student_name'], 'Báo cáo tuần · ' . $l['student_name'], $body, 'Xem chi tiết', url('p_child', ['id' => $sid]));
        $n++;
    }
    return ['parents' => $n];
}

/** Báo điểm bài kiểm tra cho phụ huynh ngay khi học sinh nộp bài */
function mail_parents_result(int $studentId, string $title, int $percent, bool $passed, string $link): void
{
    if (setting('email_parents_results', '1') !== '1') return;
    $student = (string)val('SELECT name FROM users WHERE id = ?', [$studentId]);
    foreach (rows('SELECT parent_id FROM parent_links WHERE student_id = ?', [$studentId]) as $p) {
        notify([(int)$p['parent_id']], $student . ' vừa làm bài: ' . $title, 'Kết quả ' . $percent . '% · ' . ($passed ? 'Đạt' : 'Chưa đạt'), $link, $passed ? 'success' : 'info');
        mail_user((int)$p['parent_id'], 'Kết quả bài kiểm tra của ' . $student . ': ' . $percent . '%', $student . ' vừa hoàn thành bài kiểm tra',
            '<p>' . e($student) . ' vừa nộp bài <b>' . e($title) . '</b>.</p>'
            . mail_stats([[$percent . '%', 'điểm bài làm', $passed ? 'green' : 'red'], [$passed ? 'Đạt' : 'Chưa đạt', 'kết quả', $passed ? 'green' : 'red']])
            . ($passed ? mail_note('Con đã <b>đạt yêu cầu</b> của bài. Phụ huynh hãy khen con nhé!', '🎉', 'green')
                       : mail_note('Con <b>chưa đạt</b> yêu cầu. Con có thể ôn lại phần sai (hệ thống đã ghi lại) rồi làm lại bài.', '💡', 'amber')), 'Xem chi tiết bài làm', $link);
    }
}
