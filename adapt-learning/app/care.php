<?php
/**
 * Tình hình học sinh: tổng hợp cho giáo viên / quản lý biết em nào cần quan tâm, vì sao, nên làm gì.
 * Nguồn: cảm xúc tự nhận biết (affect.php), số ngày nghỉ học, bài tập quá hạn, vắng buổi học trực tuyến,
 * và sổ quan tâm (giáo viên ghi lại đã hỏi han, gọi phụ huynh…).
 */
declare(strict_types=1);

const CARE_LEVELS = [
    'red'   => ['Cần quan tâm ngay', 'b-red'],
    'amber' => ['Nên theo dõi', 'b-amber'],
    'green' => ['Ổn định', 'b-green'],
];
const CARE_KINDS = [
    'talk'    => ['Đã hỏi han, động viên em', 'message'],
    'message' => ['Đã nhắn tin cho em', 'send'],
    'parent'  => ['Đã liên hệ phụ huynh', 'users'],
    'meet'    => ['Đã gặp riêng / kèm thêm', 'user'],
    'support' => ['Đã giao bài hỗ trợ', 'target'],
    'other'   => ['Ghi chú khác', 'pen'],
];
const CARE_TIPS = [
    'frustrated' => 'Nhắn động viên riêng, giao vài câu dễ hơn để em lấy lại tự tin; tránh nhắc lỗi trước lớp.',
    'confused'   => 'Giảng lại phần em đang vướng, giao 3–5 câu cơ bản có gợi ý trước khi lên bài khó.',
    'bored'      => 'Đổi sang dạng bài ngắn, có thử thách hoặc thi đua; hỏi han xem em có chuyện gì không.',
    'tired'      => 'Gợi ý em học phiên ngắn 15–20 phút, tránh học khuya; trao đổi với phụ huynh về giờ nghỉ.',
    'idle'       => 'Nhắn hỏi thăm em hoặc gọi phụ huynh xem dạo này em bận việc gì.',
    'overdue'    => 'Nhắc em nộp bài và hỏi em vướng chỗ nào; có thể gia hạn thêm.',
    'absent'     => 'Liên hệ phụ huynh thống nhất lịch học, gửi lại nội dung buổi em vắng.',
    'never'      => 'Hướng dẫn em đăng nhập và làm bài đầu tiên cùng thầy cô.',
    'ok'         => 'Khen ngợi kịp thời để em giữ nhịp học.',
];

/** Lớp mà người dùng được xem: giáo viên = lớp mình dạy, quản trị = mọi lớp đang hoạt động */
function care_classes(array $u): array
{
    if ($u['role'] === 'admin') return array_column(rows("SELECT id, name FROM classes WHERE status = 'active' ORDER BY name"), 'name', 'id');
    return array_column(rows("SELECT id, name FROM classes WHERE teacher_id = ? AND status = 'active' ORDER BY name", [$u['id']]), 'name', 'id');
}

/** Danh sách học sinh kèm mức quan tâm, sắp xếp em cần quan tâm nhất lên đầu */
function care_board(array $u, int $classId = 0): array
{
    $classes = care_classes($u);
    $cids = $classId && isset($classes[$classId]) ? [$classId] : array_keys($classes);
    $members = [];
    if ($cids) {
        foreach (rows('SELECT cs.student_id, cs.class_id FROM class_students cs JOIN users u ON u.id = cs.student_id WHERE u.status = \'active\' AND cs.class_id IN (' . in_list($cids) . ')', $cids) as $r) {
            $members[(int)$r['student_id']][] = (int)$r['class_id'];
        }
    }
    if ($u['role'] === 'admin' && !$classId) {
        // học viên tự học, chưa vào lớp nào
        foreach (rows("SELECT id FROM users WHERE role = 'student' AND status = 'active' AND last_login_at >= NOW() - INTERVAL 60 DAY") as $r) $members[(int)$r['id']] ??= [];
    }
    $uids = array_keys($members);
    $out = ['rows' => [], 'classes' => $classes, 'sum' => array_fill_keys(array_keys(CARE_LEVELS), 0) + ['cared' => 0, 'total' => 0], 'states' => array_fill_keys(array_keys(AFFECT_STATES), 0)];
    if (!$uids) return $out;
    $in = in_list($uids);
    $users = [];
    foreach (rows("SELECT id, name, email, avatar_color, avatar_url FROM users WHERE id IN ($in)", $uids) as $r) $users[(int)$r['id']] = $r;
    $last = array_column(rows("SELECT user_id, MAX(day) d FROM study_days WHERE user_id IN ($in) GROUP BY user_id", $uids), 'd', 'user_id');
    $overdue = array_column(rows("SELECT cs.student_id sid, COUNT(*) n FROM assignments a JOIN class_students cs ON cs.class_id = a.class_id
                                   WHERE cs.student_id IN ($in) AND a.status = 'published' AND a.due_at < NOW() AND a.due_at >= NOW() - INTERVAL 30 DAY
                                     AND NOT EXISTS (SELECT 1 FROM assignment_submissions s WHERE s.assignment_id = a.id AND s.student_id = cs.student_id)
                                   GROUP BY cs.student_id", $uids), 'n', 'sid');
    $absent = array_column(rows("SELECT la.user_id, COUNT(*) n FROM live_attendance la JOIN live_sessions ls ON ls.id = la.session_id
                                  WHERE la.user_id IN ($in) AND la.status = 'absent' AND ls.starts_at >= NOW() - INTERVAL 30 DAY GROUP BY la.user_id", $uids), 'n', 'user_id');
    $notes = [];
    foreach (rows("SELECT n.*, a.name author FROM care_notes n LEFT JOIN users a ON a.id = n.author_id
                    WHERE n.student_id IN ($in) AND n.id IN (SELECT MAX(id) FROM care_notes WHERE student_id IN ($in) GROUP BY student_id)", array_merge($uids, $uids)) as $r) $notes[(int)$r['student_id']] = $r;

    foreach ($uids as $sid) {
        if (!isset($users[$sid])) continue;
        $af = affect_infer($sid);
        $pts = 0.0; $why = []; $issues = [];
        $idle = isset($last[$sid]) ? (int)floor((strtotime('today') - strtotime((string)$last[$sid])) / 86400) : null;
        $st = $af['state'];
        if ($st) $out['states'][$st]++;
        if ($st && $af['n'] > 0 && isset(['frustrated' => 1, 'confused' => 1, 'bored' => 1, 'tired' => 1][$st])) {
            $pts += ['frustrated' => 3, 'confused' => 2, 'bored' => 1.5, 'tired' => 1.5][$st];
            $ev = array_values(array_filter($af['evidence'], fn($e) => $e[0] === $st));
            $why[] = AFFECT_STATES[$st][0] . ' ' . AFFECT_STATES[$st][1] . ($ev ? ': ' . $ev[0][1] : '');
            if (count($ev) > 1) $why[] = $ev[1][1];
            $issues[$st] = $pts;
            if ($af['score'] !== null && $af['score'] < 35) $pts += 1;
        }
        if ($idle === null) {
            $pts += 1.5; $why[] = 'Chưa bắt đầu học trên hệ thống'; $issues['never'] = 1.5;
        } elseif ($idle >= 3) {
            $p = $idle >= 10 ? 3 : ($idle >= 5 ? 2 : 1);
            $pts += $p; $why[] = $idle . ' ngày chưa vào học'; $issues['idle'] = $p;
        }
        if ($n = (int)($overdue[$sid] ?? 0)) { $p = $n >= 2 ? 2 : 1; $pts += $p; $why[] = $n . ' bài tập quá hạn chưa nộp'; $issues['overdue'] = $p; }
        if ($n = (int)($absent[$sid] ?? 0)) { $p = $n >= 2 ? 2.5 : 1; $pts += $p; $why[] = 'Vắng ' . $n . ' buổi học trực tuyến (30 ngày)'; $issues['absent'] = $p; }
        $level = $pts >= 4 ? 'red' : ($pts >= 2 ? 'amber' : 'green');
        arsort($issues);
        $main = array_key_first($issues) ?? 'ok';
        $note = $notes[$sid] ?? null;
        $cared = $note && strtotime($note['created_at']) >= strtotime('-7 days');
        $out['sum'][$level]++; $out['sum']['total']++;
        if ($cared) $out['sum']['cared']++;
        $out['rows'][] = [
            'id' => $sid, 'user' => $users[$sid], 'classes' => array_values(array_intersect_key($classes, array_flip($members[$sid]))),
            'affect' => $af, 'state' => $st, 'idle' => $idle, 'overdue' => (int)($overdue[$sid] ?? 0), 'absent' => (int)($absent[$sid] ?? 0),
            'points' => $pts, 'level' => $level, 'why' => $why, 'main' => $main, 'tip' => CARE_TIPS[$main] ?? CARE_TIPS['ok'],
            'note' => $note, 'cared' => $cared,
        ];
    }
    $rank = ['red' => 0, 'amber' => 1, 'green' => 2];
    usort($out['rows'], fn($a, $b) => [$rank[$a['level']], $a['cared'] ? 1 : 0, -$a['points'], $a['user']['name']] <=> [$rank[$b['level']], $b['cared'] ? 1 : 0, -$b['points'], $b['user']['name']]);
    return $out;
}

/** Giáo viên / quản trị ghi lại đã quan tâm em */
function care_note_save(array $u, int $sid, string $kind, string $note): bool
{
    if (!in_array($u['role'], ['teacher', 'admin'], true) || !learner_can_view($u, $sid)) return false;
    if (!isset(CARE_KINDS[$kind])) $kind = 'other';
    $af = affect_infer($sid);
    insert('care_notes', ['student_id' => $sid, 'author_id' => $u['id'], 'kind' => $kind, 'note' => mb_substr(trim($note), 0, 600) ?: null, 'state' => $af['state']]);
    return true;
}

function care_notes(int $sid, int $limit = 8): array
{
    return rows('SELECT n.*, a.name author FROM care_notes n LEFT JOIN users a ON a.id = n.author_id WHERE n.student_id = ? ORDER BY n.id DESC LIMIT ' . (int)$limit, [$sid]);
}

/** Thẻ nhỏ trên trang Tổng quan của giáo viên / quản trị */
function care_dashboard_card(array $u): string
{
    if (!in_array($u['role'], ['teacher', 'admin'], true)) return '';
    $b = care_board($u);
    if (!$b['sum']['total']) return '';
    $top = array_slice(array_values(array_filter($b['rows'], fn($r) => $r['level'] !== 'green')), 0, 5);
    $h = '<div class="card care-mini"><div class="card-head"><div><h2 style="margin:0">' . icon('heart') . ' Học sinh cần quan tâm</h2><small class="muted">Hệ thống tự tổng hợp · 14 ngày gần nhất</small></div><a class="small nowrap" href="' . e(url('care')) . '"><b>Xem tất cả</b></a></div><div class="card-body">'
        . '<div class="care-sum">';
    foreach (CARE_LEVELS as $k => [$lbl]) $h .= '<a href="' . e(url('care', ['level' => $k])) . '" class="care-sum-' . $k . '"><b>' . (int)$b['sum'][$k] . '</b><small>' . e($lbl) . '</small></a>';
    $h .= '</div>';
    if (!$top) return $h . '<p class="muted small" style="margin:10px 0 0">' . icon('check-circle') . ' Các em đều ổn. Tuyệt vời!</p></div></div>';
    $h .= '<div class="list">';
    foreach ($top as $r) {
        $h .= '<a class="list-item" href="' . e(url('care')) . '#s' . $r['id'] . '">' . avatar($r['user'], 'sm') . '<span class="meta grow"><b class="ellipsis">' . e($r['user']['name']) . '</b><small class="ellipsis">' . e($r['why'][0] ?? '') . '</small></span>'
            . ($r['cared'] ? '<span class="badge b-ghost">' . icon('check') . 'Đã quan tâm</span>' : '<span class="badge ' . CARE_LEVELS[$r['level']][1] . '">' . e(CARE_LEVELS[$r['level']][0]) . '</span>') . '</a>';
    }
    return $h . '</div></div></div>';
}

/** Thư sáng thứ Hai cho giáo viên (lớp mình) và quản trị (toàn trung tâm) */
function send_care_digests(): array
{
    $sent = 0;
    $people = rows("SELECT DISTINCT u.* FROM users u JOIN classes c ON c.teacher_id = u.id AND c.status = 'active' WHERE u.role = 'teacher' AND u.status = 'active'");
    $people = array_merge($people, rows("SELECT * FROM users WHERE role = 'admin' AND status = 'active'"));
    foreach ($people as $p) {
        try {
            $b = care_board($p);
            if (!$b['sum']['total']) continue;
            $need = array_values(array_filter($b['rows'], fn($r) => $r['level'] !== 'green'));
            $isAdmin = $p['role'] === 'admin';
            $scope = $isAdmin ? 'toàn trung tâm' : (count($b['classes']) === 1 ? (preg_match('/^lớp\b/iu', (string)reset($b['classes'])) ? reset($b['classes']) : 'lớp ' . reset($b['classes'])) : count($b['classes']) . ' lớp của thầy cô');
            notify([(int)$p['id']], 'Tình hình học sinh tuần này', $b['sum']['red'] . ' em cần quan tâm ngay · ' . $b['sum']['amber'] . ' em nên theo dõi', url('care'), $b['sum']['red'] ? 'warn' : 'info');
            $html = '<p>Hệ thống đã tự tổng hợp tình hình học tập và cảm xúc của <b>' . $b['sum']['total'] . ' học sinh</b> (' . e($scope) . ') trong 14 ngày qua, dựa trên cách các em làm bài, số ngày học, bài tập và buổi học trực tuyến.</p>'
                . mail_h('Tổng quan', 1)
                . mail_stats([[$b['sum']['red'], 'cần quan tâm ngay', 'red'], [$b['sum']['amber'], 'nên theo dõi', 'amber'], [$b['sum']['green'], 'ổn định', 'green']]);
            $moods = [];
            foreach (AFFECT_STATES as $k => [$emo, $lbl]) if ($b['states'][$k]) $moods[] = $emo . ' ' . e($lbl) . ': <b>' . $b['states'][$k] . '</b>';
            if ($moods) $html .= '<p style="font-size:14px;color:#5D6575;margin:6px 0 0">Cảm xúc học tập: ' . implode(' &nbsp;·&nbsp; ', $moods) . '</p>';
            if ($need) {
                $html .= mail_h('Các em cần thầy cô quan tâm', 2);
                foreach (array_slice($need, 0, $isAdmin ? 12 : 10) as $r) {
                    $lines = array_slice($r['why'], 0, 3);
                    $lines[] = '💡 ' . $r['tip'];
                    if ($r['cared']) $lines[] = '✔ ' . (CARE_KINDS[$r['note']['kind']][0] ?? 'Đã quan tâm') . ' · ' . ($r['note']['author'] ?? '') . ', ' . time_ago($r['note']['created_at']);
                    $html .= mail_person($r['user']['name'] . ($r['classes'] ? ' · ' . implode(', ', $r['classes']) : ''), CARE_LEVELS[$r['level']][0], $r['level'], $lines, url('learner', ['id' => $r['id']]));
                }
                if (count($need) > 10) $html .= '<p style="font-size:14px;color:#5D6575">… và ' . (count($need) - 10) . ' em khác, xem đầy đủ trên web.</p>';
                $html .= mail_h('Gợi ý cho tuần này', 3)
                    . mail_checks(['Ưu tiên <b>hỏi han riêng</b> các em ở mức "Cần quan tâm ngay" trong 1–2 ngày đầu tuần', 'Sau khi quan tâm, bấm <b>"Ghi nhận đã quan tâm"</b> để cả trung tâm cùng nắm', 'Em nào nghỉ học lâu hoặc vắng buổi: <b>liên hệ phụ huynh</b> sớm']);
            } else {
                $html .= mail_note('Tất cả các em đều đang <b>ổn định</b>. Thầy cô hãy khen ngợi để các em giữ nhịp nhé!', '🎉', 'green');
            }
            $html .= mail_note('Cảm xúc được hệ thống <b>tự nhận biết</b> từ cách em làm bài (sai liên tiếp, bỏ dở, làm quá nhanh, học khuya…), không cần học sinh tự khai. Hãy coi đây là gợi ý để hỏi han, không phải kết luận.', 'ℹ️', 'blue');
            if (mail_user((int)$p['id'], '📋 Tình hình học sinh tuần này: ' . $b['sum']['red'] . ' em cần quan tâm', 'Tình hình học sinh ' . $scope, $html, 'Xem tình hình học sinh', url('care'),
                $b['sum']['red'] . ' em cần quan tâm ngay, ' . $b['sum']['amber'] . ' em nên theo dõi. Xem lý do và gợi ý cho từng em.')) $sent++;
        } catch (Throwable $e) { log_error($e); }
    }
    return ['care' => $sent];
}
