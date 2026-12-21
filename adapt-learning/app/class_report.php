<?php
/**
 * Báo cáo đánh giá học viên của một lớp (xuất Excel cho giáo viên):
 * tiến độ học, điểm bài kiểm tra / đề thi / bài tập, chuyên cần, chủ điểm vững – cần ôn, xếp loại và nhận xét tự động.
 */
declare(strict_types=1);

/** Xếp loại theo điểm tổng hợp thang 10 */
function report_rank(?float $s10): array
{
    if ($s10 === null) return ['Chưa đủ dữ liệu', 'text'];
    if ($s10 >= 8) return ['Giỏi', 'good'];
    if ($s10 >= 6.5) return ['Khá', 'good'];
    if ($s10 >= 5) return ['Trung bình', 'mid'];
    return ['Yếu', 'low'];
}

function report_attend(int $days): array
{
    if ($days >= 12) return ['Tốt', 'good'];
    if ($days >= 6) return ['Khá', 'mid'];
    return ['Cần cố gắng', 'low'];
}

/** Gom toàn bộ số liệu đánh giá của lớp */
function class_report_data(array $c): array
{
    $cid = (int)$c['id'];
    $students = rows("SELECT us.id, us.name, us.email, cs.joined_at FROM class_students cs JOIN users us ON us.id = cs.student_id WHERE cs.class_id = ? ORDER BY us.name", [$cid]);
    $sids = array_map('intval', array_column($students, 'id'));
    $in = $sids ? in_list($sids) : '0';

    // Bài kiểm tra trong các khóa của lớp
    $quizzes = rows("SELECT l.id, l.title FROM class_courses cc JOIN courses co ON co.id = cc.course_id AND co.status = 'published'
                       JOIN chapters ch ON ch.course_id = co.id JOIN lessons l ON l.chapter_id = ch.id AND l.type = 'quiz' AND l.status = 'published'
                      WHERE cc.class_id = ? ORDER BY co.title, ch.sort_order, l.sort_order", [$cid]);
    $quizBest = [];
    if ($quizzes && $sids) {
        $qids = array_map('intval', array_column($quizzes, 'id'));
        foreach (rows('SELECT user_id, lesson_id, MAX(percent) best FROM quiz_attempts WHERE submitted_at IS NOT NULL AND lesson_id IN (' . in_list($qids) . ") AND user_id IN ($in) GROUP BY user_id, lesson_id", array_merge($qids, $sids)) as $r)
            $quizBest[(int)$r['user_id']][(int)$r['lesson_id']] = (int)$r['best'];
    }

    // Đề giao cho lớp, hoặc giao cả khối của lớp cùng môn
    $exams = rows("SELECT ex.id, ex.title, ex.kind FROM exams ex WHERE ex.status = 'published' AND ex.audience <> 'self'
                     AND (EXISTS (SELECT 1 FROM exam_classes ec WHERE ec.exam_id = ex.id AND ec.class_id = ?)
                          OR (ex.audience = 'grade' AND ex.subject_id <=> ? AND (ex.grade_id IS NULL OR ex.grade_id <=> ?)))
                   ORDER BY ex.created_at", [$cid, $c['subject_id'], $c['grade_id']]);
    $examBest = [];
    if ($exams && $sids) {
        $eids = array_map('intval', array_column($exams, 'id'));
        foreach (rows('SELECT user_id, exam_id, MAX(percent) best FROM exam_attempts WHERE submitted_at IS NOT NULL AND exam_id IN (' . in_list($eids) . ") AND user_id IN ($in) GROUP BY user_id, exam_id", array_merge($eids, $sids)) as $r)
            $examBest[(int)$r['user_id']][(int)$r['exam_id']] = (int)$r['best'];
    }
    // Đề em tự luyện cùng môn (chỉ đếm số đề, không tính vào điểm)
    $selfN = [];
    if ($sids && $c['subject_id']) foreach (rows("SELECT a.user_id, COUNT(DISTINCT a.exam_id) n FROM exam_attempts a JOIN exams ex ON ex.id = a.exam_id AND ex.audience = 'self' AND ex.subject_id = ?
                                                 WHERE a.submitted_at IS NOT NULL AND a.user_id IN ($in) GROUP BY a.user_id", array_merge([$c['subject_id']], $sids)) as $r) $selfN[(int)$r['user_id']] = (int)$r['n'];

    // Bài tập về nhà
    $hws = rows("SELECT id, title, due_at, max_score FROM assignments WHERE class_id = ? AND status = 'published' ORDER BY COALESCE(due_at, created_at)", [$cid]);
    $sub = [];
    if ($hws && $sids) {
        $hids = array_map('intval', array_column($hws, 'id'));
        foreach (rows('SELECT assignment_id, student_id, status, is_late, score FROM assignment_submissions WHERE assignment_id IN (' . in_list($hids) . ") AND student_id IN ($in)", array_merge($hids, $sids)) as $r)
            $sub[(int)$r['student_id']][(int)$r['assignment_id']] = $r;
    }

    // Chuyên cần 30 ngày, thời gian học trong khóa của lớp
    $days = []; $lastDay = [];
    if ($sids) {
        foreach (rows("SELECT user_id, COUNT(*) n FROM study_days WHERE day >= CURDATE() - INTERVAL 29 DAY AND user_id IN ($in) GROUP BY user_id", $sids) as $r) $days[(int)$r['user_id']] = (int)$r['n'];
        foreach (rows("SELECT user_id, MAX(day) d FROM study_days WHERE user_id IN ($in) GROUP BY user_id", $sids) as $r) $lastDay[(int)$r['user_id']] = $r['d'];
    }
    $mins = [];
    if ($sids) foreach (rows("SELECT lp.user_id, SUM(lp.seconds) s FROM lesson_progress lp JOIN lessons l ON l.id = lp.lesson_id JOIN chapters ch ON ch.id = l.chapter_id
                               JOIN class_courses cc ON cc.course_id = ch.course_id AND cc.class_id = ? WHERE lp.user_id IN ($in) GROUP BY lp.user_id", array_merge([$cid], $sids)) as $r) $mins[(int)$r['user_id']] = (int)round((int)$r['s'] / 60);

    // Thành thạo chủ điểm của môn lớp
    $skills = [];
    if ($sids) {
        $where = $c['subject_id'] ? ' AND sk.subject_id = ' . (int)$c['subject_id'] . ($c['grade_id'] ? ' AND (sk.grade_id IS NULL OR sk.grade_id = ' . (int)$c['grade_id'] . ')' : '') : '';
        foreach (rows("SELECT sm.user_id, sm.mastery, sm.n, sk.name FROM skill_mastery sm JOIN skills sk ON sk.id = sm.skill_id WHERE sm.user_id IN ($in) AND sm.n >= 1$where", $sids) as $r)
            $skills[(int)$r['user_id']][] = ['name' => $r['name'], 'm' => (float)$r['mastery']];
    }
    $levels = [];
    if ($sids && $c['subject_id']) foreach (rows("SELECT user_id, level FROM student_levels WHERE subject_id = ? AND user_id IN ($in)", array_merge([$c['subject_id']], $sids)) as $r) $levels[(int)$r['user_id']] = $r['level'];

    $out = [];
    foreach ($students as $s) {
        $id = (int)$s['id'];
        $prog = class_progress($cid, $id);
        $qb = $quizBest[$id] ?? [];
        $eb = $examBest[$id] ?? [];
        $hwDone = 0; $hwLate = 0; $hwMissing = 0; $hwScores = [];
        foreach ($hws as $h) {
            $r = $sub[$id][(int)$h['id']] ?? null;
            if ($r) {
                $hwDone++;
                if ($r['is_late']) $hwLate++;
                if ($r['score'] !== null && (float)$h['max_score'] > 0) $hwScores[] = (float)$r['score'] * 10 / (float)$h['max_score'];
            } elseif ($h['due_at'] && strtotime($h['due_at']) < time()) $hwMissing++;
        }
        $qAvg = $qb ? array_sum($qb) / count($qb) / 10 : null;
        $eAvg = $eb ? array_sum($eb) / count($eb) / 10 : null;
        $hAvg = $hwScores ? array_sum($hwScores) / count($hwScores) : null;
        // Điểm tổng hợp: KT trong khóa 30% · đề thi 40% · bài tập 30% (phần nào chưa có thì chia lại trọng số)
        $parts = array_filter([[$qAvg, 0.3], [$eAvg, 0.4], [$hAvg, 0.3]], fn($p) => $p[0] !== null);
        $w = array_sum(array_column($parts, 1));
        $total = $w > 0 ? round(array_sum(array_map(fn($p) => $p[0] * $p[1], $parts)) / $w, 2) : null;

        $sk = $skills[$id] ?? [];
        usort($sk, fn($a, $b) => $b['m'] <=> $a['m']);
        $strong = array_slice(array_values(array_filter($sk, fn($x) => $x['m'] >= 0.7)), 0, 3);
        $weak = array_slice(array_reverse(array_values(array_filter($sk, fn($x) => $x['m'] < 0.7))), 0, 3);
        $out[] = [
            'id' => $id, 'name' => $s['name'], 'email' => $s['email'], 'joined' => $s['joined_at'],
            'prog' => $prog, 'minutes' => $mins[$id] ?? 0, 'days' => $days[$id] ?? 0, 'last' => $lastDay[$id] ?? null,
            'quiz_n' => count($qb), 'quiz_avg' => $qAvg, 'exam_n' => count($eb), 'exam_avg' => $eAvg, 'self_n' => $selfN[$id] ?? 0,
            'hw_done' => $hwDone, 'hw_late' => $hwLate, 'hw_missing' => $hwMissing, 'hw_avg' => $hAvg,
            'total' => $total, 'strong' => array_column($strong, 'name'), 'weak' => array_column($weak, 'name'),
            'level' => $levels[$id] ?? null, 'quiz_best' => $qb, 'exam_best' => $eb, 'sub' => $sub[$id] ?? [],
        ];
    }
    foreach ($out as &$r) $r['comment'] = report_comment($r, count($quizzes), count($exams), count($hws));
    unset($r);
    return ['students' => $out, 'quizzes' => $quizzes, 'exams' => $exams, 'hws' => $hws];
}

/** Nhận xét tự động từ số liệu (giáo viên sửa thêm trong Excel nếu cần) */
function report_comment(array $r, int $nQuiz, int $nExam, int $nHw): string
{
    $f = fn(?float $v) => $v === null ? '' : rtrim(rtrim(number_format($v, 1, ',', ''), '0'), ',');
    [$rank] = report_rank($r['total']);
    $p = [];
    if ($r['total'] === null) $p[] = 'Chưa có bài được chấm điểm nên chưa xếp loại.';
    else $p[] = 'Học lực ' . mb_strtolower($rank) . ' (' . $f($r['total']) . '/10).';
    $done = [];
    if ($r['prog']['total']) $done[] = 'hoàn thành ' . $r['prog']['pct'] . '% bài học';
    if ($nQuiz) $done[] = 'làm ' . $r['quiz_n'] . '/' . $nQuiz . ' bài kiểm tra';
    if ($nExam) $done[] = $r['exam_n'] . '/' . $nExam . ' đề thi';
    if ($done) $p[] = 'Đã ' . implode(', ', $done) . '.';
    [$att] = report_attend($r['days']);
    $p[] = 'Chuyên cần ' . mb_strtolower($att) . ' (' . $r['days'] . ' ngày học trong 30 ngày qua).';
    if ($r['self_n']) $p[] = 'Chủ động tự luyện ' . $r['self_n'] . ' đề.';
    if ($r['strong']) $p[] = 'Nắm vững: ' . implode(', ', $r['strong']) . '.';
    if ($r['weak']) $p[] = 'Cần ôn thêm: ' . implode(', ', $r['weak']) . '.';
    if ($r['hw_missing']) $p[] = 'Còn ' . $r['hw_missing'] . ' bài tập quá hạn chưa nộp.';
    if ($r['hw_late']) $p[] = 'Có ' . $r['hw_late'] . ' bài nộp trễ.';
    // Đề xuất
    if ($r['total'] !== null && $r['total'] < 5) $p[] = 'Đề xuất: phụ đạo các chủ điểm yếu, theo dõi sát việc làm bài.';
    elseif ($r['days'] < 6 || $r['hw_missing']) $p[] = 'Đề xuất: nhắc em học đều mỗi ngày và nộp đủ bài tập.';
    elseif ($r['total'] !== null && $r['total'] >= 8) $p[] = 'Đề xuất: giao thêm bài nâng cao, có thể bồi dưỡng học sinh giỏi.';
    return implode(' ', $p);
}

/** Tạo và tải tệp Excel báo cáo lớp */
function class_report_download(array $c, string $teacherName = ''): void
{
    $d = class_report_data($c);
    $S = $d['students'];
    $f2 = fn(?float $v) => $v === null ? ['v' => '—', 's' => 'int'] : ['v' => round($v, 2), 's' => 'num'];
    $lvName = ['gioi' => 'Giỏi', 'kha' => 'Khá', 'tb' => 'Trung bình', 'yeu' => 'Yếu'];
    $meta = trim(($c['subject_name'] ?? '') . ($c['grade_name'] ? ' · ' . $c['grade_name'] : '') . ($teacherName ? ' · GV: ' . $teacherName : '') . ' · ' . count($S) . ' học viên · Xuất ngày ' . date('d/m/Y H:i'));

    /* Trang 1: Đánh giá tổng hợp */
    $head = ['STT', 'Họ và tên', 'Email', 'Tiến độ bài học', 'Thời gian học (phút)', 'Ngày học / 30 ngày', 'Chuyên cần', 'Học gần nhất',
        'Bài KT đã làm', 'Điểm TB bài KT', 'Đề thi đã làm', 'Điểm TB đề thi', 'Bài tập đã nộp', 'Nộp trễ', 'Quá hạn chưa nộp', 'Điểm TB bài tập', 'Đề tự luyện',
        'Điểm tổng hợp', 'Xếp loại', 'Trình độ đầu vào', 'Chủ điểm vững', 'Chủ điểm cần ôn', 'Nhận xét', 'Ghi chú của giáo viên'];
    $hd = fn(array $h) => array_map(fn($t) => ['v' => $t, 's' => 'head'], $h);
    $rows = [[['v' => 'BÁO CÁO ĐÁNH GIÁ HỌC VIÊN · ' . mb_strtoupper($c['name']), 's' => 'title']], [['v' => $meta, 's' => 'sub']], [], $hd($head)];
    $nQ = count($d['quizzes']); $nE = count($d['exams']); $nH = count($d['hws']);
    foreach ($S as $i => $r) {
        [$rank, $rs] = report_rank($r['total']);
        [$att, $as] = report_attend($r['days']);
        $rows[] = [$i + 1, ['v' => $r['name'], 's' => 'bold'], $r['email'],
            ['v' => $r['prog']['total'] ? $r['prog']['pct'] / 100 : '—', 's' => $r['prog']['total'] ? 'pct' : 'int'],
            $r['minutes'], $r['days'], ['v' => $att, 's' => $as], $r['last'] ? date('d/m/Y', strtotime($r['last'])) : 'Chưa học',
            $r['quiz_n'] . '/' . $nQ, $f2($r['quiz_avg']), $r['exam_n'] . '/' . $nE, $f2($r['exam_avg']),
            $r['hw_done'] . '/' . $nH, $r['hw_late'], ['v' => $r['hw_missing'], 's' => $r['hw_missing'] ? 'low' : 'int'], $f2($r['hw_avg']), $r['self_n'],
            $r['total'] === null ? ['v' => '—', 's' => 'int'] : ['v' => $r['total'], 's' => 'num'], ['v' => $rank, 's' => $rs],
            $lvName[$r['level'] ?? ''] ?? '—', implode(', ', $r['strong']) ?: '—', implode(', ', $r['weak']) ?: '—', $r['comment'], ''];
    }
    $last = count($rows);
    $cnt = ['Giỏi' => 0, 'Khá' => 0, 'Trung bình' => 0, 'Yếu' => 0, 'Chưa đủ dữ liệu' => 0];
    foreach ($S as $r) $cnt[report_rank($r['total'])[0]]++;
    $rows[] = [];
    $rows[] = [null, ['v' => 'Thống kê xếp loại', 's' => 'head'], ['v' => 'Số em', 's' => 'head'], ['v' => 'Tỉ lệ', 's' => 'head']];
    foreach ($cnt as $k => $v) $rows[] = [null, ['v' => $k, 's' => 'text'], ['v' => $v, 's' => 'int'], ['v' => count($S) ? round($v / count($S), 4) : 0, 's' => 'pct']];
    $rows[] = [];
    foreach ([
        'Cách tính: Điểm tổng hợp (thang 10) = bài kiểm tra trong khóa 30% + đề thi 40% + bài tập về nhà 30%, mỗi bài lấy lần làm cao nhất; phần nào em chưa có bài thì chia lại trọng số.',
        'Xếp loại: Giỏi ≥ 8 · Khá ≥ 6,5 · Trung bình ≥ 5 · Yếu < 5. Chuyên cần: Tốt ≥ 12 ngày học / 30 ngày · Khá 6–11 · Cần cố gắng < 6.',
        'Chủ điểm vững / cần ôn lấy từ mức thành thạo hệ thống tính sau mỗi câu em làm. Nhận xét được tạo tự động, thầy cô có thể sửa trực tiếp trong tệp.',
    ] as $t) $rows[] = [['v' => $t, 's' => 'sub']];
    $merge = ['A1:X1', 'A2:X2'];
    for ($r = $last + 9; $r <= count($rows); $r++) $merge[] = 'A' . $r . ':X' . $r;
    $sheets[] = ['name' => 'Đánh giá tổng hợp', 'rows' => $rows, 'freeze' => 4, 'freeze_cols' => 2, 'filter' => 'A4:X' . max(4, $last), 'merge' => $merge, 'heights' => [0 => 24, 3 => 46],
        'widths' => [5, 24, 26, 10, 10, 10, 12, 12, 9, 9, 9, 9, 9, 8, 9, 9, 8, 10, 12, 11, 30, 30, 70, 30]];

    /* Trang 2: Điểm chi tiết từng bài (thang 10) */
    $cols = [];
    foreach ($d['quizzes'] as $q) $cols[] = ['KT: ' . (preg_replace('/^(bài\s+)?kiểm\s+tra\s*[:\-–·]?\s*/iu', '', $q['title']) ?: $q['title']), 'q', (int)$q['id'], null];
    foreach ($d['exams'] as $e) $cols[] = [(['practice' => 'Luyện đề', 'exam' => 'Thi thử', 'contest' => 'Thi HSG'][$e['kind']] ?? 'Đề') . ': ' . $e['title'], 'e', (int)$e['id'], null];
    foreach ($d['hws'] as $h) $cols[] = ['BT: ' . (preg_replace('/^bài\s+tập\s*[:\-–·]?\s*/iu', '', $h['title']) ?: $h['title']), 'h', (int)$h['id'], $h];
    $rows2 = [[['v' => 'ĐIỂM CHI TIẾT TỪNG BÀI (THANG 10) · ' . mb_strtoupper($c['name']), 's' => 'title']], [['v' => '"—" = chưa làm · "Thiếu" = bài tập quá hạn chưa nộp · "Chờ chấm" = đã nộp, chưa có điểm. Mỗi bài lấy lần làm cao nhất.', 's' => 'sub']], [],
        $hd(array_merge(['STT', 'Họ và tên'], array_column($cols, 0), ['Điểm tổng hợp']))];
    foreach ($S as $i => $r) {
        $line = [$i + 1, ['v' => $r['name'], 's' => 'bold']];
        foreach ($cols as [$t, $k, $id, $h]) {
            if ($k === 'q') $v = $r['quiz_best'][$id] ?? null;
            elseif ($k === 'e') $v = $r['exam_best'][$id] ?? null;
            else {
                $sb = $r['sub'][$id] ?? null;
                if (!$sb) { $line[] = $h['due_at'] && strtotime($h['due_at']) < time() ? ['v' => 'Thiếu', 's' => 'low'] : ['v' => '—', 's' => 'int']; continue; }
                if ($sb['score'] === null) { $line[] = ['v' => 'Chờ chấm', 's' => 'int']; continue; }
                $v = (float)$h['max_score'] > 0 ? (float)$sb['score'] * 100 / (float)$h['max_score'] : null;
            }
            if ($v === null) { $line[] = ['v' => '—', 's' => 'int']; continue; }
            $s10 = round($v / 10, 2);
            $line[] = ['v' => $s10, 's' => $s10 >= 6.5 ? 'num' : ($s10 >= 5 ? 'num_mid' : 'num_low')];
        }
        $line[] = $r['total'] === null ? ['v' => '—', 's' => 'int'] : ['v' => $r['total'], 's' => 'num'];
        $rows2[] = $line;
    }
    $lastCol = xlsx_col(count($cols) + 2);
    $sheets[] = ['name' => 'Điểm chi tiết', 'rows' => $rows2, 'freeze' => 4, 'freeze_cols' => 2, 'filter' => 'A4:' . $lastCol . max(4, count($rows2)),
        'merge' => ['A1:' . $lastCol . '1', 'A2:' . $lastCol . '2'], 'heights' => [0 => 24, 2 => 4, 3 => 60], 'widths' => array_merge([5, 24], array_fill(0, count($cols), 14), [11])];

    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', vn_key_slug($c['name'])), '-') ?: 'lop';
    xlsx_download('danh-gia-hoc-vien-' . $slug . '-' . date('Ymd') . '.xlsx', $sheets);
}

/** Bỏ dấu tiếng Việt để đặt tên tệp */
function vn_key_slug(string $s): string
{
    $s = mb_strtolower($s);
    $map = ['a' => 'àáạảãâầấậẩẫăằắặẳẵ', 'e' => 'èéẹẻẽêềếệểễ', 'i' => 'ìíịỉĩ', 'o' => 'òóọỏõôồốộổỗơờớợởỡ', 'u' => 'ùúụủũưừứựửữ', 'y' => 'ỳýỵỷỹ', 'd' => 'đ'];
    foreach ($map as $to => $from) $s = str_replace(mb_str_split($from), $to, $s);
    return $s;
}
