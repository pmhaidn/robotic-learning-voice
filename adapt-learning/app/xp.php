<?php
/**
 * Điểm thi đua (XP) và bảng xếp hạng.
 * Học xong bài +10 · Đạt bài kiểm tra +20..30 · Làm đề +10..30 (tính lần tốt nhất) · Mỗi ngày học +5 (chuỗi ≥ 7 ngày +10) · Test đầu vào +10
 */
declare(strict_types=1);

function award_xp(int $uid, string $kind, int $ref, int $points): void
{
    try {
        q('INSERT INTO xp_events (user_id, kind, ref_id, points) VALUES (?, ?, ?, ?)
           ON DUPLICATE KEY UPDATE created_at = IF(VALUES(points) > points, NOW(), created_at), points = GREATEST(points, VALUES(points))', [$uid, $kind, $ref, $points]);
    } catch (PDOException $e) {
        // Bảng chưa được tạo (đang cài đặt) — bỏ qua
    }
}

function xp_rules(): array
{
    return [
        ['book-open', 'Học xong một bài', '+10'],
        ['check-circle', 'Đạt bài kiểm tra trong khóa học', '+20 đến +30'],
        ['clipboard', 'Làm một đề luyện / thi thử (tính lần cao nhất)', '+10 đến +30'],
        ['sliders', 'Làm đề tự luyện (tính lần cao nhất mỗi ngày)', '+5 đến +15'],
        ['heart', 'Chia sẻ cảm nhận sau bài học (không bắt buộc, 1 lần mỗi ngày)', '+2'],
        ['flame', 'Mỗi ngày có học', '+5 (chuỗi từ 7 ngày: +10)'],
        ['pen', 'Nộp bài tập về nhà đúng hạn', '+15'],
        ['target', 'Làm bài test đầu vào', '+10'],
    ];
}

/** Khoảng thời gian: week (từ thứ Hai), month, all */
function xp_period_start(string $period): ?string
{
    return match ($period) {
        'week' => date('Y-m-d 00:00:00', strtotime('monday this week')),
        'month' => date('Y-m-01 00:00:00'),
        default => null,
    };
}

function xp_period_label(string $period): string
{
    return ['week' => 'Tuần này', 'month' => 'Tháng này', 'all' => 'Từ trước đến nay'][$period] ?? $period;
}

/**
 * Bảng xếp hạng. $scope: ['class', id] | ['grade', id] | ['all', 0]
 * Trả về các học sinh có XP > 0 theo thứ tự, mỗi dòng có rank.
 */
function xp_leaderboard(array $scope, string $period, int $limit = 100): array
{
    [$type, $id] = $scope;
    $from = xp_period_start($period);
    $where = "u.role = 'student' AND u.status = 'active'";
    $params = [];
    if ($type === 'class') { $where .= ' AND u.id IN (SELECT student_id FROM class_students WHERE class_id = ?)'; $params[] = $id; }
    elseif ($type === 'grade') { $where .= ' AND u.grade_id = ?'; $params[] = $id; }
    $join = 'JOIN xp_events x ON x.user_id = u.id' . ($from ? ' AND x.created_at >= ?' : '');
    if ($from) array_unshift($params, $from);
    $rows = rows("SELECT u.id, u.name, u.avatar_color, u.grade_id, SUM(x.points) xp, COUNT(DISTINCT CASE WHEN x.kind = 'day' THEN x.ref_id END) days
                    FROM users u $join WHERE $where GROUP BY u.id, u.name, u.avatar_color, u.grade_id HAVING xp > 0
                   ORDER BY xp DESC, days DESC, u.name LIMIT " . (int)$limit, $params);
    $rank = 0; $prev = null;
    foreach ($rows as $i => &$r) {
        $r['xp'] = (int)$r['xp'];
        if ($r['xp'] !== $prev) { $rank = $i + 1; $prev = $r['xp']; }
        $r['rank'] = $rank;
    }
    return $rows;
}

function xp_total(int $uid, ?string $from = null): int
{
    return (int)val('SELECT COALESCE(SUM(points), 0) FROM xp_events WHERE user_id = ?' . ($from ? ' AND created_at >= ?' : ''), $from ? [$uid, $from] : [$uid]);
}

/** Cấp độ theo tổng XP: mỗi cấp cần nhiều XP hơn cấp trước */
function xp_level(int $xp): array
{
    $lv = 1; $need = 100; $base = 0;
    while ($xp >= $base + $need) { $base += $need; $lv++; $need = (int)round($need * 1.25); }
    return ['level' => $lv, 'into' => $xp - $base, 'need' => $need, 'pct' => (int)floor(($xp - $base) * 100 / $need)];
}

/** Hạng của học sinh trong lớp (lớp đầu tiên của em) tuần này */
function xp_my_rank(array $u, string $period = 'week'): ?array
{
    $cls = row("SELECT cl.id, cl.name FROM class_students cs JOIN classes cl ON cl.id = cs.class_id AND cl.status = 'active' WHERE cs.student_id = ? ORDER BY cs.joined_at DESC LIMIT 1", [$u['id']]);
    $scope = $cls ? ['class', (int)$cls['id']] : ($u['grade_id'] ? ['grade', (int)$u['grade_id']] : ['all', 0]);
    $board = xp_leaderboard($scope, $period, 500);
    foreach ($board as $r) if ((int)$r['id'] === (int)$u['id']) return ['rank' => $r['rank'], 'of' => count($board), 'xp' => $r['xp'], 'scope' => $cls ? $cls['name'] : 'khối', 'class_id' => $cls['id'] ?? null];
    return ['rank' => null, 'of' => count($board), 'xp' => 0, 'scope' => $cls ? $cls['name'] : 'khối', 'class_id' => $cls['id'] ?? null];
}
