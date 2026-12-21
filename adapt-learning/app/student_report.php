<?php
/**
 * Báo cáo học tập cá nhân (in / lưu PDF): một học sinh trong một lớp, sau khi học xong khóa học.
 * Bám theo mô hình dạy học thích ứng: mục tiêu – dữ liệu – mô hình người học – quyết định thích ứng – đánh giá, phản hồi.
 */
declare(strict_types=1);

const SR_KIND = ['video' => 'Video bài giảng', 'slide' => 'Bài giảng điện tử (slide)', 'document' => 'Tài liệu', 'text' => 'Bài đọc', 'quiz' => 'Bài kiểm tra'];

/** Gom dữ liệu báo cáo của 1 học sinh trong 1 lớp (lớp có thể null: lấy mọi khóa em đang học) */
function sr_data(int $sid, ?array $class, int $courseId = 0): array
{
    $st = row('SELECT u.*, g.name grade_name FROM users u LEFT JOIN grades g ON g.id = u.grade_id WHERE u.id = ?', [$sid]);
    if (!$st) throw new RuntimeException('Không tìm thấy học sinh.');
    // Khóa học
    if ($courseId) $courses = rows("SELECT * FROM courses WHERE id = ?", [$courseId]);
    elseif ($class) $courses = rows("SELECT co.* FROM class_courses cc JOIN courses co ON co.id = cc.course_id AND co.status = 'published' WHERE cc.class_id = ? ORDER BY co.title", [$class['id']]);
    else $courses = rows("SELECT co.* FROM courses co WHERE co.status = 'published' AND co.id IN (SELECT x.course_id FROM " . student_courses_sql() . ' x) ORDER BY co.title', [$sid, $sid]);
    $cdata = [];
    foreach ($courses as $co) {
        $ls = rows("SELECT l.id, l.title, l.type, l.file_path, l.media_url, l.duration_min, ch.title chapter, ch.sort_order cs, l.sort_order ls,
                           lp.percent, lp.seconds, lp.completed_at, lp.last_view_at
                      FROM chapters ch JOIN lessons l ON l.chapter_id = ch.id AND l.status = 'published'
                 LEFT JOIN lesson_progress lp ON lp.lesson_id = l.id AND lp.user_id = ?
                     WHERE ch.course_id = ? ORDER BY ch.sort_order, l.sort_order", [$sid, $co['id']]);
        $quiz = [];
        $qids = array_map('intval', array_column(array_filter($ls, fn($l) => $l['type'] === 'quiz'), 'id'));
        if ($qids) foreach (rows('SELECT lesson_id, MAX(percent) best, COUNT(*) n, MAX(passed) passed, MAX(submitted_at) last FROM quiz_attempts WHERE user_id = ? AND submitted_at IS NOT NULL AND lesson_id IN (' . in_list($qids) . ') GROUP BY lesson_id', array_merge([$sid], $qids)) as $r) $quiz[(int)$r['lesson_id']] = $r;
        $done = count(array_filter($ls, fn($l) => $l['completed_at'] || isset($quiz[(int)$l['id']])));
        $sk = course_skills((int)$co['id']);
        $um = $sk ? user_mastery($sid, array_keys($sk)) : [];
        $ok = count(array_filter($um, fn($r) => (float)$r['mastery'] >= 0.7));
        $first = val('SELECT MIN(COALESCE(lp.last_view_at, lp.completed_at)) FROM lesson_progress lp JOIN lessons l ON l.id = lp.lesson_id JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = ? AND lp.user_id = ?', [$co['id'], $sid]);
        $last = val('SELECT MAX(COALESCE(lp.completed_at, lp.last_view_at)) FROM lesson_progress lp JOIN lessons l ON l.id = lp.lesson_id JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = ? AND lp.user_id = ?', [$co['id'], $sid]);
        $cdata[] = ['course' => $co, 'lessons' => $ls, 'quiz' => $quiz, 'done' => $done, 'total' => count($ls), 'pct' => count($ls) ? (int)round($done * 100 / count($ls)) : 0,
            'seconds' => array_sum(array_map(fn($l) => (int)$l['seconds'], $ls)), 'skills' => $sk, 'mastery' => $um, 'outcome_ok' => $ok, 'outcome_of' => count($sk), 'first' => $first, 'last' => $last];
    }
    // Số liệu đánh giá theo lớp (điểm tổng hợp, xếp loại, nhận xét) dùng chung với tệp Excel
    $cr = null; $crAll = null;
    if ($class) {
        $crAll = class_report_data($class);
        foreach ($crAll['students'] as $r) if ((int)$r['id'] === $sid) { $cr = $r; break; }
    }
    $model = learner_model($sid);
    $needs = learner_needs($sid, $model);
    $acts = adapt_list($sid, 12);
    $live = row("SELECT COUNT(*) n, SUM(la.status IN ('present','late')) pres, SUM(la.status = 'late') late, SUM(la.status = 'absent') abs, SUM(la.seconds) sec
                   FROM live_attendance la JOIN live_sessions ls ON ls.id = la.session_id WHERE la.user_id = ?" . ($class ? ' AND ls.class_id = ' . (int)$class['id'] : '') . " AND ls.status = 'done'", [$sid]);
    $comments = rows("SELECT la.comment, ls.title, ls.starts_at FROM live_attendance la JOIN live_sessions ls ON ls.id = la.session_id WHERE la.user_id = ? AND la.comment IS NOT NULL AND la.comment <> ''" . ($class ? ' AND ls.class_id = ' . (int)$class['id'] : '') . ' ORDER BY ls.starts_at DESC LIMIT 4', [$sid]);
    $care = function_exists('care_notes') ? care_notes($sid, 4) : [];
    $teacher = $class && $class['teacher_id'] ? val('SELECT name FROM users WHERE id = ?', [$class['teacher_id']]) : null;
    $bh = behavior_profile($sid, $class ? (int)$class['id'] : null);
    return compact('st', 'class', 'cdata', 'cr', 'crAll', 'model', 'needs', 'acts', 'live', 'comments', 'care', 'teacher', 'bh');
}

/** Kết quả theo 4 mức nhận thức (Nhận biết – Thông hiểu – Vận dụng – Vận dụng cao): bài kiểm tra đầu vào + bài kiểm tra từng chương (lần làm gần nhất) */
function sr_levels(int $sid, array $cdata): array
{
    $tests = [];
    $grab = function (string $title, string $kind, ?string $at, array $layout, array $answers, array $marks) use (&$tests) {
        $ids = array_column($layout, 'q');
        if (!$ids) return;
        $qs = [];
        foreach (rows('SELECT * FROM questions WHERE id IN (' . in_list($ids) . ')', $ids) as $q) $qs[$q['id']] = $q;
        $lv = ['nb' => [0, 0], 'th' => [0, 0], 'vd' => [0, 0], 'vdc' => [0, 0]]; $sc = 0.0; $mx = 0.0;
        foreach ($layout as $it) {
            $q = $qs[$it['q']] ?? null; if (!$q) continue;
            $f = question_fraction($q, $answers[$q['id']] ?? null, $marks[$q['id']] ?? null);
            $c = function_exists('q_cog') ? q_cog($q) : ($q['cog_level'] ?: 'th');
            if (!isset($lv[$c])) $c = 'th';
            $lv[$c][0] += $f >= .999 ? 1 : 0; $lv[$c][1]++;
            $sc += $f * (float)($it['p'] ?? 1); $mx += (float)($it['p'] ?? 1);
        }
        $tests[] = ['title' => $title, 'kind' => $kind, 'at' => $at, 'lv' => $lv, 'score' => $mx > 0 ? round($sc * 10 / $mx, 1) : null, 'n' => count($layout)];
    };
    $pa = row('SELECT pa.*, pt.title FROM placement_attempts pa JOIN placement_tests pt ON pt.id = pa.test_id WHERE pa.user_id = ? AND pa.submitted_at IS NOT NULL ORDER BY pa.id LIMIT 1', [$sid]);
    if ($pa) $grab($pa['title'], 'placement', $pa['submitted_at'], json_decode((string)$pa['layout'], true) ?: [], json_decode((string)$pa['answers'], true) ?: [], json_decode((string)$pa['marks'], true) ?: []);
    foreach ($cdata as $c) foreach ($c['lessons'] as $l) {
        if ($l['type'] !== 'quiz') continue;
        $at = row('SELECT * FROM quiz_attempts WHERE lesson_id = ? AND user_id = ? AND submitted_at IS NOT NULL ORDER BY id DESC LIMIT 1', [$l['id'], $sid]);
        if ($at) $grab(preg_replace('/^Kiểm tra:\s*/u', '', $l['title']), 'chapter', $at['submitted_at'], json_decode((string)$at['layout'], true) ?: [], json_decode((string)$at['answers'], true) ?: [], json_decode((string)$at['marks'], true) ?: []);
    }
    $sum = ['nb' => [0, 0], 'th' => [0, 0], 'vd' => [0, 0], 'vdc' => [0, 0]];
    foreach ($tests as $t) if ($t['kind'] === 'chapter') foreach ($t['lv'] as $k => [$a, $n]) { $sum[$k][0] += $a; $sum[$k][1] += $n; }
    return ['tests' => $tests, 'sum' => $sum];
}

function sr_min(int $sec): string
{
    if ($sec < 60) return $sec ? 'dưới 1 phút' : '—';
    $m = (int)round($sec / 60);
    return $m >= 60 ? intdiv($m, 60) . ' giờ ' . ($m % 60 ? ($m % 60) . ' phút' : '') : $m . ' phút';
}

function sr_d(?string $dt, bool $time = false): string { return $dt ? date($time ? 'H:i d/m/Y' : 'd/m/Y', strtotime($dt)) : '—'; }

/** HTML một báo cáo (một trang A4 trở lên) */
function sr_html(array $d): string
{
    $st = $d['st']; $cr = $d['cr']; $m = $d['model'];
    $f1 = fn($v) => $v === null ? '—' : rtrim(rtrim(number_format((float)$v, 1, ',', ''), '0'), ',');
    $h = '<article class="sr">';
    $no = 0; $H = function (string $t) use (&$no) { return '<h2><span>' . (++$no) . '</span>' . $t . '</h2>'; };
    // Đầu báo cáo
    $h .= '<header class="sr-head"><img src="assets/img/logo-mail.png" alt="" class="sr-logo"><div class="sr-org"><b>' . e(setting('mail_org') ?: site_name()) . '</b><span>' . e(mail_brand()['address'] ?? '') . '</span><span>' . (trim((string)(mail_brand()['phone'] ?? '')) !== '' ? 'Hotline ' . e(mail_brand()['phone']) . ' · ' : '') . e(preg_replace('~^https?://|/$~', '', (string)(setting('site_url') ?: base_url()))) . '</span></div>'
        . '<div class="sr-no">Ngày xuất<br><b>' . date('d/m/Y') . '</b></div></header>';
    $h .= '<div class="sr-hero"><h1>BÁO CÁO KẾT QUẢ HỌC TẬP CÁ NHÂN</h1><p class="sr-sub">Theo mô hình dạy học thích ứng dựa trên mô hình hóa người học</p></div>';
    $courseTitles = implode('; ', array_map(fn($c) => $c['course']['title'], $d['cdata'])) ?: '—';
    $first = min(array_filter(array_column($d['cdata'], 'first')) ?: [null]);
    $last = max(array_filter(array_column($d['cdata'], 'last')) ?: [null]);
    $h .= '<table class="sr-info"><tr><th>Học sinh</th><td><b>' . e($st['name']) . '</b></td><th>Email</th><td>' . e($st['email']) . '</td></tr>'
        . '<tr><th>Lớp</th><td>' . e($d['class']['name'] ?? 'Tự học') . '</td><th>Giáo viên</th><td>' . e($d['teacher'] ?? '—') . '</td></tr>'
        . '<tr><th>Khóa học</th><td colspan="3">' . e($courseTitles) . '</td></tr>'
        . '<tr><th>Thời gian học</th><td>' . sr_d($first) . ' → ' . sr_d($last) . '</td><th>Khối</th><td>' . e($st['grade_name'] ?? '—') . '</td></tr></table>';

    $L = sr_levels((int)$st['id'], $d['cdata']);
    $W = sr_weeks((int)$st['id'], $d['cdata']);
    $A = sr_analysis($d, $L, $W, !empty($d['allow_ai']));
    $src = $A['src'];

    // 1. Kết quả tổng hợp
    $tot = array_sum(array_column($d['cdata'], 'total')); $dn = array_sum(array_column($d['cdata'], 'done'));
    $pct = $tot ? (int)round($dn * 100 / $tot) : 0;
    $sec = array_sum(array_column($d['cdata'], 'seconds'));
    $ook = array_sum(array_column($d['cdata'], 'outcome_ok')); $oof = array_sum(array_column($d['cdata'], 'outcome_of'));
    [$rank, $rk] = report_rank($cr['total'] ?? null);
    $days30 = (int)($cr['days'] ?? val('SELECT COUNT(*) FROM study_days WHERE user_id = ? AND day >= CURDATE() - INTERVAL 29 DAY', [$st['id']]));
    [$att, $ak] = report_attend($days30);
    $h .= $H('Kết quả tổng hợp') . '<div class="sr-stats">'
        . '<div><b>' . $pct . '%</b><small>hoàn thành khóa học<br>' . $dn . '/' . $tot . ' bài</small></div>'
        . '<div><b>' . e(sr_min($sec)) . '</b><small>thời gian học<br>trong khóa</small></div>'
        . '<div class="' . $rk . '"><b>' . ($cr && $cr['total'] !== null ? $f1($cr['total']) : '—') . '</b><small>điểm tổng hợp /10<br>' . e($rank) . '</small></div>'
        . (function () use ($d) { $a = $d['bh']['access']; [$l, $t] = $a['level']; $cls = ['good' => 'good', 'ok' => 'mid', 'warn' => 'mid', 'bad' => 'low'][$t] ?? '';
              return '<div class="' . $cls . '"><b>' . e(explode(' ', $a['value'])[0]) . '</b><small>ngày học ' . (str_contains($a['detail'], 'Tính từ') ? 'từ khi bắt đầu' : '/ 30 ngày') . '<br>Chuyên cần ' . e(mb_strtolower($l)) . '</small></div>'; })()
        . '<div><b>' . ($oof ? $ook . '/' . $oof : '—') . '</b><small>kỹ năng đạt chuẩn<br>đầu ra của khóa</small></div></div>';

    $h .= sr_box($A['tong_hop'], $src);

    // Kết quả theo 4 mức nhận thức
    if ($L['tests']) {
        $LN = ['nb' => 'Nhận biết', 'th' => 'Thông hiểu', 'vd' => 'Vận dụng', 'vdc' => 'Vận dụng cao'];
        $lvName = ['yeu' => 'Yếu', 'tb' => 'Trung bình', 'kha' => 'Khá', 'gioi' => 'Giỏi'][$d['class']['level_tag'] ?? ''] ?? null;
        $h .= $H('Kết quả theo 4 mức nhận thức') . '<p class="sr-note">Mỗi câu hỏi được phân mức Nhận biết – Thông hiểu – Vận dụng – Vận dụng cao. Số liệu tính trên các bài kiểm tra chương em đã làm' . ($lvName ? ' (đề của <b>lớp ' . e($lvName) . '</b>, câu xếp từ dễ đến khó)' : '') . '.</p><div class="sr-lv">';
        foreach ($L['sum'] as $k => [$a, $n]) {
            $p = $n ? (int)round($a * 100 / $n) : null;
            $h .= '<div class="lv-' . $k . '"><small>' . $LN[$k] . '</small><b>' . ($p === null ? '—' : $p . '%') . '</b><span class="sr-bar big"><i style="width:' . (int)$p . '%"></i></span><em>' . ($n ? 'đúng ' . $a . '/' . $n . ' câu' : 'chưa có câu ở mức này') . '</em></div>';
        }
        $h .= '</div><div class="sr-cbox"><div class="sr-ch-h"><b>Điểm các bài kiểm tra</b><span><i class="k-pl"></i>Đầu vào <i class="k-g"></i>Từ 8 điểm <i class="k-b"></i>5 – dưới 8 <i class="k-r"></i>Dưới 5 <i class="k-t"></i>Xu hướng</span></div>' . sr_chart_scores($L['tests']) . '</div>';
        $h .= '<table class="sr-t sr-lvt"><thead><tr><th>Bài kiểm tra</th><th class="c">Ngày làm</th><th class="c">Điểm</th>';
        foreach ($LN as $n) $h .= '<th class="c">' . $n . '</th>';
        $h .= '</tr></thead><tbody>';
        foreach ($L['tests'] as $t) {
            $h .= '<tr' . ($t['kind'] === 'placement' ? ' class="sr-pl"' : '') . '><td>' . ($t['kind'] === 'placement' ? '<b>' . e($t['title']) . '</b><br><small>' . $t['n'] . ' câu · xếp lớp đầu khóa</small>' : e($t['title']) . '<br><small>' . $t['n'] . ' câu</small>') . '</td><td class="c">' . sr_d($t['at']) . '</td>'
                . '<td class="c"><b class="' . ($t['score'] >= 8 ? 'g' : ($t['score'] >= 5 ? 'b' : 'r')) . '">' . $f1($t['score']) . '</b><small>/10</small></td>';
            foreach ($t['lv'] as $k => [$a, $n]) $h .= '<td class="c">' . ($n ? '<span class="sr-pill ' . ($a / $n >= .8 ? 'p-g' : ($a / $n >= .5 ? 'p-b' : 'p-r')) . '">' . $a . '/' . $n . '</span>' : '<span class="muted">–</span>') . '</td>';
            $h .= '</tr>';
        }
        $h .= '</tbody></table>' . sr_box($A['nhan_thuc'], $src);
    }

    // 2. Quá trình học từng bài
    $h .= $H('Quá trình học từng bài');
    if ($W) $h .= '<div class="sr-cbox"><div class="sr-ch-h"><b>Thời gian học mỗi tuần</b><span><i class="k-w"></i>Số phút học bài <i class="k-d"></i>Số ngày học trong tuần (trục phải)</span></div>' . sr_chart_weeks($W) . '</div>';
    $h .= sr_box($A['qua_trinh'], $src);
    foreach ($d['cdata'] as $c) {
        $h .= '<p class="sr-course"><b>' . e($c['course']['title']) . '</b> · ' . $c['done'] . '/' . $c['total'] . ' bài · ' . e(sr_min($c['seconds'])) . '</p>';
        $h .= '<table class="sr-t"><thead><tr><th>Bài học</th><th>Hình thức</th><th class="c">Mức hoàn thành</th><th class="c">Thời gian</th><th class="c">Ngày xong</th><th class="c">Kết quả</th></tr></thead><tbody>';
        $chap = null;
        foreach ($c['lessons'] as $l) {
            if ($l['chapter'] !== $chap) { $chap = $l['chapter']; $h .= '<tr class="sr-ch"><td colspan="6">' . e($chap) . '</td></tr>'; }
            $q = $c['quiz'][(int)$l['id']] ?? null;
            $kind = SR_KIND[$l['type']] ?? $l['type'];
            if ($l['type'] === 'video' && $l['file_path']) $kind = 'Video + bài giảng điện tử';
            if ($l['type'] === 'video' && str_contains((string)$l['media_url'], 'youtu')) $kind .= ' (YouTube)';
            $p = $l['type'] === 'quiz' ? ($q ? 100 : 0) : ($l['completed_at'] ? 100 : (int)$l['percent']);
            $res = $l['type'] === 'quiz' ? ($q ? '<b class="' . ($q['passed'] ? 'g' : 'r') . '">' . $f1((int)$q['best'] / 10) . '/10</b><br><small>' . (int)$q['n'] . ' lần làm</small>' : '<span class="muted">Chưa làm</span>') : ($l['completed_at'] ? '<span class="g">✓ Hoàn thành</span>' : ($p ? 'Đang học' : '<span class="muted">Chưa học</span>'));
            $h .= '<tr><td>' . e($l['title']) . '</td><td>' . e($kind) . '</td><td class="c"><span class="sr-bar"><i style="width:' . $p . '%"></i></span> ' . $p . '%</td><td class="c">' . e($l['type'] === 'quiz' ? '—' : sr_min((int)$l['seconds'])) . '</td><td class="c">' . sr_d($l['completed_at'] ?: ($q['last'] ?? null)) . '</td><td class="c">' . $res . '</td></tr>';
        }
        $h .= '</tbody></table>';
    }

    // 10 hành vi học tập
    $bhAvg = behavior_avg($d['bh']);
    $h .= $H('10 hành vi học tập') . '<p class="sr-note">Hệ thống tự đo từ dữ liệu 30 ngày gần nhất' . ($bhAvg !== null ? ' · điểm trung bình <b>' . $bhAvg . '/100</b> (' . e(mb_strtolower(bh_level($bhAvg)[0])) . ')' : '') . '</p>'
        . '<table class="sr-t sr-bh"><thead><tr><th class="c">#</th><th>Hành vi</th><th>Số liệu</th><th class="c">Mức độ</th><th>Chi tiết</th></tr></thead><tbody>';
    $i = 0;
    foreach (BEHAVIORS as $k => [$ic, $name]) {
        $b = $d['bh'][$k]; [$lbl, $tone] = $b['level'];
        $h .= '<tr><td class="c">' . (++$i) . '</td><td><b>' . $ic . ' ' . e($name) . '</b></td><td>' . e($b['value']) . '</td><td class="c"><span class="sr-bar ' . $tone . '"><i style="width:' . (int)($b['score'] ?? 0) . '%"></i></span> <b>' . ($b['score'] ?? '—') . '</b><br><small class="t-' . $tone . '">' . e($lbl) . '</small></td><td><small>' . e($b['detail']) . '</small></td></tr>';
    }
    $h .= '</tbody></table>';
    $h .= sr_box($A['hanh_vi'], $src);

    // 3. Đánh giá: bài kiểm tra, đề, bài tập
    if ($cr && ($d['crAll']['exams'] || $d['crAll']['hws'])) {
        $h .= $H('Đề luyện, đề thi và bài tập của lớp') . '<table class="sr-t"><thead><tr><th>Nội dung</th><th class="c">Loại</th><th class="c">Kết quả</th></tr></thead><tbody>';
        foreach ($d['crAll']['exams'] as $ex) { $b = $cr['exam_best'][(int)$ex['id']] ?? null; $h .= '<tr><td>' . e($ex['title']) . '</td><td class="c">' . ($ex['kind'] === 'exam' ? 'Đề thi' : 'Đề luyện') . '</td><td class="c">' . ($b === null ? '<span class="muted">Chưa làm</span>' : '<b>' . $f1($b / 10) . '/10</b>') . '</td></tr>'; }
        foreach ($d['crAll']['hws'] as $hw) { $s = $cr['sub'][(int)$hw['id']] ?? null; $h .= '<tr><td>' . e($hw['title']) . '</td><td class="c">Bài tập về nhà</td><td class="c">' . ($s ? ($s['score'] !== null ? '<b>' . $f1((float)$s['score']) . '/' . $f1((float)$hw['max_score']) . '</b>' : 'Đã nộp') . ($s['is_late'] ? ' · trễ' : '') : '<span class="r">Chưa nộp</span>') . '</td></tr>'; }
        $h .= '</tbody></table>';
    }

    // 4. Mô hình người học 6 chiều
    $h .= $H('Mô hình người học (6 chiều)') . '<div class="sr-model"><div class="sr-radar">' . learner_radar($m['dims']) . '</div><table class="sr-t"><thead><tr><th>Chiều</th><th class="c">Điểm</th><th>Nhận định</th></tr></thead><tbody>';
    foreach ($m['dims'] as $k => $dm) $h .= '<tr><td><b>' . e($dm['name']) . '</b></td><td class="c"><b>' . ($dm['score'] === null ? '—' : (int)$dm['score']) . '</b><br><small>' . e($dm['level'] ?? '') . '</small></td><td>' . e($dm['summary'] ?? '') . '</td></tr>';
    $h .= '</tbody></table></div>';
    $af = $m['dims']['emotion']['affect'] ?? null;
    if ($af) {
        $h .= '<p class="sr-emo"><b>Cảm xúc học tập 14 ngày</b> (hệ thống tự nhận biết từ cách làm bài): ';
        foreach ($af['days'] as [$day, $s]) $h .= '<span class="sr-d' . ($s ? ' ' . AFFECT_STATES[$s][2] : '') . '" title="' . e(date('d/m', strtotime($day))) . '">' . ($s ? AFFECT_STATES[$s][0] : '') . '</span>';
        $h .= '</p>';
        if ($af['evidence']) $h .= '<ul class="sr-ul">' . implode('', array_map(fn($e) => '<li>' . e((AFFECT_STATES[$e[0]][0] ?? '') . ' ' . $e[1]) . '</li>', array_slice($af['evidence'], 0, 3))) . '</ul>';
    }

    $h .= sr_box($A['mo_hinh'], $src);

    // Điểm mạnh – cần cải thiện – khuyến nghị
    $h .= $H('Điểm mạnh, điểm cần cải thiện và khuyến nghị') . '<div class="sr-2col"><div class="sr-good"><b>✔ Điểm mạnh</b><ul>' . implode('', array_map(fn($x) => '<li>' . e($x) . '</li>', (array)$A['diem_manh'])) . '</ul></div>'
        . '<div class="sr-weak"><b>➜ Cần cải thiện</b><ul>' . implode('', array_map(fn($x) => '<li>' . e($x) . '</li>', (array)$A['can_cai_thien'])) . '</ul></div></div>';
    $h .= '<table class="sr-t sr-rec"><thead><tr><th class="c">#</th><th>Việc em nên làm</th><th>Cách làm trong 2 – 4 tuần tới</th></tr></thead><tbody>';
    foreach (array_values((array)$A['khuyen_nghi']) as $i2 => $r) $h .= '<tr><td class="c"><span class="sr-num">' . ($i2 + 1) . '</span></td><td><b>' . e((string)($r['viec'] ?? '')) . '</b></td><td>' . e((string)($r['cach'] ?? '')) . '</td></tr>';
    $h .= '</tbody></table><div class="sr-ph"><b>👨‍👩‍👧 Gợi ý cho phụ huynh</b><p>' . e((string)$A['phu_huynh']) . '</p></div>';

    // 5. Quyết định thích ứng
    $h .= $H('Nhu cầu học tập và phương án thích ứng');
    if ($d['needs']) {
        $h .= '<table class="sr-t"><thead><tr><th>Nhu cầu hệ thống xác định</th><th>Căn cứ</th></tr></thead><tbody>';
        foreach (array_slice($d['needs'], 0, 5) as $n) $h .= '<tr><td><b>' . e($n['title']) . '</b></td><td>' . e(strip_tags((string)($n['why'] ?? ''))) . '</td></tr>';
        $h .= '</tbody></table>';
    } else $h .= '<p class="muted">Chưa phát hiện nhu cầu cần can thiệp.</p>';
    if ($d['acts']) {
        $br = ['content' => 'Nội dung', 'task' => 'Nhiệm vụ', 'support' => 'Hỗ trợ'];
        $h .= '<table class="sr-t"><thead><tr><th>Phương án giáo viên đã giao</th><th class="c">Nhánh</th><th class="c">Trạng thái</th><th>Hiệu quả trước – sau</th></tr></thead><tbody>';
        foreach ($d['acts'] as $a) {
            $e = strtotime($a['created_at']) < time() - 7 * 86400 || ($a['effect']['kind'] ?? '') === 'mastery' ? $a['effect'] : null;
            $eff = $e ? ($e['kind'] === 'mastery' ? 'Thành thạo ' . $e['before'] . '% → ' . $e['after'] . '%' : 'Ngày học/tuần ' . $e['before'] . ' → ' . $e['after']) . ' (' . (($e['after'] - $e['before']) > 0 ? '+' : '') . ($e['after'] - $e['before']) . ')' : 'Đang theo dõi (đánh giá sau 7 ngày)';
            $h .= '<tr><td>' . e($a['title']) . '</td><td class="c">' . e($br[$a['branch']] ?? $a['branch']) . '</td><td class="c">' . ($a['status'] === 'done' ? '<span class="g">Hoàn thành</span>' : 'Đang thực hiện') . '</td><td>' . e($eff) . '</td></tr>';
        }
        $h .= '</tbody></table>';
    }

    // 6. Học trực tuyến + nhận xét
    $lv = $d['live'];
    $h .= $H('Chuyên cần, học trực tuyến và nhận xét');
    $h .= '<p>Học trực tuyến: <b>' . (int)$lv['pres'] . '/' . (int)$lv['n'] . '</b> buổi có mặt' . ((int)$lv['late'] ? ' (' . (int)$lv['late'] . ' buổi đi muộn)' : '') . ((int)$lv['abs'] ? ', vắng ' . (int)$lv['abs'] . ' buổi' : '') . ((int)$lv['sec'] ? ', tổng ' . e(sr_min((int)$lv['sec'])) . ' trong phòng học' : '') . '. Tự học: <b>' . $days30 . ' ngày</b> trong 30 ngày qua.</p>';
    if ($d['comments']) $h .= '<ul class="sr-ul">' . implode('', array_map(fn($c) => '<li><i>' . e(sr_d($c['starts_at'])) . ' · ' . e($c['title']) . ':</i> ' . e($c['comment']) . '</li>', $d['comments'])) . '</ul>';
    $h .= '<div class="sr-comment"><b>Nhận xét chung</b>' . implode('', array_map(fn($p) => '<p>' . e($p) . '</p>', array_filter(array_map('trim', preg_split("/\n+/", (string)$A['nhan_xet_chung']))))) . '';
    if ($d['care']) $h .= '<p class="small"><b>Giáo viên đã quan tâm:</b> ' . e(implode('; ', array_map(fn($n) => (CARE_KINDS[$n['kind']][0] ?? 'Ghi chú') . ' (' . sr_d($n['created_at']) . ')' . ($n['note'] ? ': ' . $n['note'] : ''), $d['care']))) . '</p>';
    $h .= '</div>';
    $h .= '<div class="sr-kl"><span>💌</span><div><b>Lời nhắn gửi em</b><p>' . e((string)$A['khich_le']) . '</p></div></div>';
    $h .= '<div class="sr-sign"><div>Phụ huynh<br><small>(ký, ghi rõ họ tên)</small></div><div>Giáo viên<br><small>(ký, ghi rõ họ tên)</small><p>' . e($d['teacher'] ?? '') . '</p></div></div>';
    $h .= '<footer class="sr-foot">Báo cáo được hệ thống ' . e(site_name()) . ' tổng hợp tự động từ dữ liệu học tập thực tế của học sinh · ' . date('H:i d/m/Y') . '</footer>';
    return $h . '</article>';
}

/** CSS báo cáo (màn hình + in A4) */
function sr_css(): string
{
    return <<<'CSS'
*{box-sizing:border-box}body{margin:0;background:#E8EEF7;font-family:'Be Vietnam Pro',Segoe UI,Arial,sans-serif;color:#1E293B;font-size:12.3px;line-height:1.5;-webkit-print-color-adjust:exact;print-color-adjust:exact}
.sr-bar-top{position:sticky;top:0;z-index:5;display:flex;gap:10px;align-items:center;justify-content:center;padding:10px;background:#0F2A5C;color:#fff;font-size:14px}
.sr-bar-top a,.sr-bar-top button{font:600 14px inherit;font-family:inherit;padding:8px 16px;border-radius:999px;border:0;cursor:pointer;text-decoration:none}
.sr-bar-top button{background:linear-gradient(120deg,#2563EB,#0EA5E9 60%,#14B8A6);color:#fff}.sr-bar-top a{background:rgba(255,255,255,.12);color:#fff}
.sr{width:210mm;min-height:297mm;margin:16px auto;background:#fff;padding:12mm 14mm 12mm;box-shadow:0 6px 30px rgba(15,42,92,.14);position:relative}
.sr+.sr{page-break-before:always}
.sr::before{content:"";position:absolute;left:0;right:0;top:0;height:5px;background:linear-gradient(90deg,#2563EB,#0EA5E9 55%,#14B8A6 85%,#F97316)}
.sr-head{display:flex;align-items:center;gap:14px;padding-bottom:10px;border-bottom:1px solid #E2E8F0}
.sr-logo{height:42px}.sr-org{flex:1;display:flex;flex-direction:column;font-size:10.5px;color:#64748B}.sr-org b{font-size:13px;color:#0F2A5C}
.sr-no{text-align:right;font-size:10.5px;color:#64748B}.sr-no b{color:#0F2A5C;font-size:12.5px}
.sr-hero{margin:12px 0 12px;padding:14px 16px;border-radius:14px;color:#fff;text-align:center;background:radial-gradient(260px 120px at 95% 0%,rgba(249,115,22,.45),transparent 70%),radial-gradient(260px 140px at 0% 100%,rgba(45,212,191,.45),transparent 70%),linear-gradient(120deg,#1D4ED8 0%,#0369A1 55%,#0F766E 100%)}
h1{font-size:19px;letter-spacing:.6px;margin:0;color:#fff}.sr-sub{margin:3px 0 0;color:#DBEAFE;font-style:italic;font-size:11.5px}
h2{font-size:14px;color:#0F2A5C;margin:18px 0 8px;display:flex;align-items:center;gap:9px;page-break-after:avoid}
h2::after{content:"";flex:1;height:1px;background:linear-gradient(90deg,#CBD5E1,transparent)}
h2 span{display:inline-grid;place-items:center;width:24px;height:24px;border-radius:8px;background:linear-gradient(135deg,#2563EB,#0EA5E9);color:#fff;font-size:12px;box-shadow:0 3px 8px -3px rgba(37,99,235,.6)}
table{border-collapse:collapse;width:100%}
.sr-info{border-radius:12px;overflow:hidden;border:1px solid #E2E8F0;border-collapse:separate;border-spacing:0}
.sr-info th{width:15%;text-align:left;color:#64748B;font-weight:600;padding:6px 9px;background:#F1F5FB;border-bottom:1px solid #E2E8F0}.sr-info td{padding:6px 9px;border-bottom:1px solid #E2E8F0}
.sr-info tr:last-child th,.sr-info tr:last-child td{border-bottom:0}.sr-info td b{color:#0F2A5C;font-size:13.5px}
.sr-stats{display:grid;grid-template-columns:repeat(5,1fr);gap:8px}
.sr-stats div{border:1px solid #E2E8F0;border-radius:12px;padding:9px 6px 8px;text-align:center;background:#fff;border-top:3px solid #2563EB}
.sr-stats div:nth-child(2){border-top-color:#0EA5E9}.sr-stats div:nth-child(3){border-top-color:#F97316}.sr-stats div:nth-child(4){border-top-color:#14B8A6}.sr-stats div:nth-child(5){border-top-color:#8B5CF6}
.sr-stats b{display:block;font-size:20px;color:#0F2A5C;line-height:1.2}.sr-stats small{color:#64748B;font-size:10.3px;line-height:1.35;display:block;margin-top:2px}
.sr-stats .good b{color:#047857}.sr-stats .mid b{color:#B45309}.sr-stats .low b{color:#BE123C}
.sr-lv{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin-bottom:8px}
.sr-lv div{border-radius:12px;padding:9px 11px;background:#F8FAFC;border:1px solid #E2E8F0}
.sr-lv small{display:block;font-weight:700;color:#334155;font-size:11px;text-transform:uppercase;letter-spacing:.4px}
.sr-lv b{display:block;font-size:22px;line-height:1.15;margin:2px 0 4px}.sr-lv em{display:block;font-style:normal;font-size:10.5px;color:#64748B;margin-top:3px}
.lv-nb b{color:#0284C7}.lv-th b{color:#1D4ED8}.lv-vd b{color:#C2410C}.lv-vdc b{color:#B45309}
.lv-nb{border-left:4px solid #0EA5E9!important}.lv-th{border-left:4px solid #2563EB!important}.lv-vd{border-left:4px solid #F97316!important}.lv-vdc{border-left:4px solid #F59E0B!important}
.sr-bar.big{width:100%;height:7px}.lv-nb .sr-bar i{background:#0EA5E9}.lv-th .sr-bar i{background:#2563EB}.lv-vd .sr-bar i{background:#F97316}.lv-vdc .sr-bar i{background:#F59E0B}
.sr-pill{display:inline-block;min-width:38px;padding:1px 7px;border-radius:99px;font-weight:700;font-size:11px}.p-g{background:#DCFCE7;color:#047857}.p-b{background:#DBEAFE;color:#1D4ED8}.p-r{background:#FFE4E6;color:#BE123C}
.sr-lvt td{vertical-align:middle}.sr-pl td{background:#FFF7ED}
.sr-course{margin:6px 0 4px;color:#334155}
.sr-t{margin-bottom:6px;page-break-inside:auto}.sr-t tr{page-break-inside:avoid}
.sr-t th{background:#0F2A5C;color:#fff;font-weight:600;text-align:left;padding:6px 8px;font-size:11.2px}
.sr-t thead th:first-child{border-top-left-radius:8px}.sr-t thead th:last-child{border-top-right-radius:8px}
.sr-t td{border-bottom:1px solid #EEF2F7;padding:5px 8px;vertical-align:top}.sr-t tbody tr:nth-child(even) td{background:#FBFCFE}.sr-t .c{text-align:center;white-space:nowrap}
.sr-ch td{background:#EFF6FF!important;font-weight:700;color:#1D4ED8;font-size:11.3px}
.sr-bar{display:inline-block;width:46px;height:6px;border-radius:9px;background:#E2E8F0;vertical-align:middle;overflow:hidden}.sr-bar i{display:block;height:100%;background:linear-gradient(90deg,#10B981,#059669)}
.sr-note{margin:-2px 0 7px;color:#64748B}.sr-bh td{vertical-align:middle}.sr-bar.ok i{background:#2563EB}.sr-bar.warn i{background:#F59E0B}.sr-bar.bad i{background:#E11D48}.sr-bar.none i{background:#CBD5E1}
.t-good{color:#047857!important;font-weight:700}.t-ok{color:#1D4ED8!important;font-weight:700}.t-warn{color:#B45309!important;font-weight:700}.t-bad{color:#BE123C!important;font-weight:700}.t-none{color:#94A3B8!important}
.g{color:#047857;font-weight:700}.b{color:#1D4ED8;font-weight:700}.r{color:#BE123C;font-weight:700}.muted{color:#94A3B8}small{font-size:10.3px;color:#64748B}
.sr-model{display:grid;grid-template-columns:210px 1fr;gap:12px;align-items:start}
.sr-radar{padding:0 26px}.sr-radar svg{width:100%;height:auto;overflow:visible}.rd-grid{fill:none;stroke:#E2E8F0}.rd-axis{stroke:#E2E8F0}.rd-shape{fill:rgba(37,99,235,.16);stroke:#2563EB;stroke-width:2}.rd-dot{fill:#2563EB}.rd-lbl{font-size:12px;font-weight:700;fill:#0F2A5C}.rd-val{font-size:12px;fill:#EA580C;font-weight:700}
.sr-emo{margin:8px 0 2px}.sr-d{display:inline-grid;place-items:center;width:19px;height:19px;border-radius:6px;background:#F1F5F9;margin:0 1px;font-size:11px;vertical-align:middle}
.sr-d.good{background:#DCFCE7}.sr-d.ok{background:#DBEAFE}.sr-d.warn{background:#FEF3C7}.sr-d.bad{background:#FFE4E6}
.sr-ul{margin:4px 0;padding-left:18px}.sr-ul li{margin:2px 0}
.sr-comment{margin-top:8px;border:1px solid #BFDBFE;background:linear-gradient(135deg,#EFF6FF,#F0FDFA);border-radius:12px;padding:9px 13px}.sr-comment p{margin:4px 0}.sr-comment>b{color:#1D4ED8}
.sr-sign{display:grid;grid-template-columns:1fr 1fr;text-align:center;margin-top:18px;font-weight:700;page-break-inside:avoid;color:#0F2A5C}.sr-sign p{margin-top:46px;font-weight:600}
.sr-foot{margin-top:16px;border-top:1px solid #E2E8F0;padding-top:6px;font-size:9.8px;color:#94A3B8;text-align:center}
.sr-ana{margin:8px 0 4px;padding:10px 13px 9px;border-radius:12px;background:linear-gradient(135deg,#F0F7FF,#F5FFFC);border:1px solid #CFE3FB;border-left:4px solid #2563EB;page-break-inside:avoid}
.sr-ana-h{font-weight:800;color:#1D4ED8;font-size:12.3px;display:flex;align-items:baseline;gap:8px;flex-wrap:wrap}.sr-ana-h span{font-weight:500;color:#64748B;font-size:10px}
.sr-ana p{margin:4px 0 0;line-height:1.62;color:#1E293B;text-align:justify}
.sr-cbox{border:1px solid #E2E8F0;border-radius:12px;padding:8px 10px 2px;margin:8px 0;page-break-inside:avoid}
.sr-ch-h{display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;font-size:11.5px;color:#0F2A5C}.sr-ch-h span{font-size:10px;color:#64748B;display:flex;align-items:center;gap:4px;flex-wrap:wrap}
.sr-ch-h i{display:inline-block;width:10px;height:10px;border-radius:3px;margin-left:6px}.k-pl{background:#FDBA74}.k-g{background:#10B981}.k-b{background:#3B82F6}.k-r{background:#F43F5E}.k-t{height:2px!important;background:#0F2A5C}.k-w{background:#38BDF8}.k-d{background:#F97316;border-radius:50%!important}
.sr-chart{width:100%;height:auto;display:block}.sr-chart .gl{stroke:#E2E8F0}.sr-chart .g5{stroke:#FCA5A5;stroke-dasharray:4 3}.sr-chart .g8{stroke:#86EFAC;stroke-dasharray:4 3}
.sr-chart .ax{font-size:10px;fill:#94A3B8}.sr-chart .ax2{fill:#F97316}.sr-chart .vl{font-size:11px;font-weight:700;fill:#0F2A5C}.sr-chart .vl.sm{font-size:9.5px;fill:#0369A1}.sr-chart .lb{font-size:10px;fill:#334155;font-weight:600}.sr-chart .lb2{font-size:9px;fill:#94A3B8}
.b-pl{fill:#FDBA74}.b-g{fill:#10B981}.b-b{fill:#3B82F6}.b-r{fill:#F43F5E}.b-w{fill:#7DD3FC}.trend{fill:none;stroke:#0F2A5C;stroke-width:1.6;stroke-dasharray:3 3}.days{fill:none;stroke:#F97316;stroke-width:1.8}.dd{fill:#fff;stroke:#F97316;stroke-width:1.8}
.sr-2col{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:8px;page-break-inside:avoid}
.sr-2col>div{border-radius:12px;padding:9px 12px}.sr-2col b{font-size:12.3px}.sr-2col ul{margin:5px 0 0;padding-left:17px}.sr-2col li{margin:3px 0;line-height:1.5}
.sr-good{background:#ECFDF5;border:1px solid #A7F3D0}.sr-good b{color:#047857}.sr-weak{background:#FFF7ED;border:1px solid #FED7AA}.sr-weak b{color:#C2410C}
.sr-num{display:inline-grid;place-items:center;width:20px;height:20px;border-radius:50%;background:linear-gradient(135deg,#2563EB,#0EA5E9);color:#fff;font-weight:700;font-size:10.5px}.sr-rec td{vertical-align:middle}
.sr-ph{margin:6px 0 0;padding:8px 12px;border-radius:12px;background:#F8FAFC;border:1px dashed #CBD5E1;page-break-inside:avoid}.sr-ph p{margin:3px 0 0}.sr-ph b{color:#0F2A5C}
.sr-kl{display:flex;gap:12px;align-items:flex-start;margin-top:10px;padding:11px 14px;border-radius:14px;color:#fff;page-break-inside:avoid;background:radial-gradient(220px 110px at 100% 0%,rgba(249,115,22,.45),transparent 70%),linear-gradient(120deg,#1D4ED8,#0369A1 55%,#0F766E)}
.sr-kl span{font-size:24px;line-height:1}.sr-kl b{font-size:12.5px}.sr-kl p{margin:3px 0 0;line-height:1.6;color:#E0F2FE}
.sr-comment p{line-height:1.62;text-align:justify}
@page{size:A4;margin:12mm 0 12mm}
@media print{body{background:#fff}.sr-bar-top{display:none}.sr{margin:0;padding:0 14mm;box-shadow:none;width:auto;min-height:0}.sr::before{display:none}.sr-t thead{display:table-header-group}h2{break-after:avoid}}
CSS;
}
