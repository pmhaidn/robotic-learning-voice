<?php
/**
 * Dạy trực tuyến: lịch buổi học theo lớp (lớp nhóm hoặc kèm 1-1), phòng học video nhúng ngay trong web (Jitsi),
 * điểm danh tự động theo thời gian có mặt, phiếu chuẩn bị cho giáo viên, nhật ký buổi học gửi phụ huynh.
 * Dịch vụ video: JaaS (Jitsi của 8x8, miễn phí 25 người dùng/tháng) hoặc máy chủ Jitsi riêng.
 */
declare(strict_types=1);

const LIVE_OPEN_BEFORE = 15;   // học sinh vào phòng trước giờ học (phút)
const LIVE_TEACHER_BEFORE = 60; // giáo viên vào trước (phút)
const LIVE_CLOSE_AFTER = 30;   // phòng còn mở sau giờ kết thúc (phút)
const LIVE_LATE_AFTER = 10;    // vào sau giờ bắt đầu quá số phút này tính là muộn
const LIVE_STATUS = ['present' => 'Có mặt', 'late' => 'Đi muộn', 'absent' => 'Vắng', 'excused' => 'Vắng có phép'];
const LIVE_WEEKDAYS = [1 => 'T2', 2 => 'T3', 3 => 'T4', 4 => 'T5', 5 => 'T6', 6 => 'T7', 7 => 'CN'];

/** Dịch vụ video đang dùng: 'jaas' | 'jitsi' | '' (chưa cấu hình) */
function live_provider(): string
{
    $p = setting('live_provider');
    if ($p === 'jaas' && setting('live_jaas_app') !== '' && setting('live_jaas_kid') !== '' && setting('live_jaas_key') !== '') return 'jaas';
    if ($p === 'jitsi' && setting('live_jitsi_domain') !== '') return 'jitsi';
    return '';
}

function live_b64u(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

/** Vé vào phòng JaaS (JWT ký RS256 bằng khóa riêng). Không gửi email người dùng ra ngoài. */
function live_jaas_jwt(array $u, bool $moderator, int $ttl): string
{
    $app = trim(setting('live_jaas_app'));
    $kid = trim(setting('live_jaas_kid'));
    if (!str_contains($kid, '/')) $kid = $app . '/' . $kid;
    $head = ['alg' => 'RS256', 'kid' => $kid, 'typ' => 'JWT'];
    $now = time();
    $body = ['aud' => 'jitsi', 'iss' => 'chat', 'sub' => $app, 'room' => '*', 'nbf' => $now - 30, 'exp' => $now + $ttl,
        'context' => ['user' => ['id' => 'u' . (int)$u['id'], 'name' => (string)$u['name'], 'avatar' => '', 'email' => '', 'moderator' => $moderator ? 'true' : 'false'],
            'features' => ['livestreaming' => false, 'recording' => false, 'transcription' => false, 'outbound-call' => false, 'sip-outbound-call' => false]]];
    $data = live_b64u(json_encode($head, JSON_UNESCAPED_SLASHES)) . '.' . live_b64u(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $key = openssl_pkey_get_private(setting('live_jaas_key'));
    if (!$key) throw new RuntimeException('Khóa riêng JaaS không hợp lệ. Vào Quản trị → Cài đặt → Phòng học trực tuyến để dán lại.');
    if (!openssl_sign($data, $sig, $key, OPENSSL_ALGO_SHA256)) throw new RuntimeException('Không ký được vé vào phòng học.');
    return $data . '.' . live_b64u($sig);
}

/** Tạo cặp khóa RSA cho JaaS ngay trên máy chủ. Trả về [khóa riêng PEM, khóa công khai PEM]. */
function live_keygen(): array
{
    $opts = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'digest_alg' => 'sha256'];
    $key = @openssl_pkey_new($opts);
    if (!$key) {
        // XAMPP trên Windows cần chỉ đường dẫn tệp cấu hình OpenSSL
        foreach ([getenv('OPENSSL_CONF') ?: '', dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf', 'C:/xampp/php/extras/ssl/openssl.cnf', 'C:/xampp/apache/conf/openssl.cnf'] as $cnf) {
            if ($cnf !== '' && is_file($cnf) && ($key = @openssl_pkey_new($opts + ['config' => $cnf]))) { $opts['config'] = $cnf; break; }
        }
    }
    if (!$key) throw new RuntimeException('Máy chủ chưa tạo được khóa (thiếu OpenSSL). Hãy dùng cách “Generate API key pair” trên JaaS rồi dán khóa riêng.');
    if (!openssl_pkey_export($key, $priv, null, isset($opts['config']) ? ['config' => $opts['config']] : [])) throw new RuntimeException('Không xuất được khóa riêng.');
    $pub = openssl_pkey_get_details($key)['key'] ?? '';
    if ($pub === '') throw new RuntimeException('Không lấy được khóa công khai.');
    return [$priv, $pub];
}

/** Chính sách quyền cho trang phòng học: cho phép máy chủ video dùng camera, micro, chia sẻ màn hình, toàn màn hình */
function live_permissions_policy(): string
{
    $o = ['self', '"https://8x8.vc"'];
    $d = preg_replace('~^https?://|/.*$~', '', trim(setting('live_jitsi_domain')));
    if ($d !== '' && preg_match('/^[a-z0-9.-]+(:\d+)?$/i', $d)) $o[] = '"https://' . $d . '"';
    $l = '(' . implode(' ', $o) . ')';
    return "camera=$l, microphone=$l, display-capture=$l, fullscreen=$l, autoplay=$l, geolocation=()";
}

/** Thông số để trang nhúng phòng học */
function live_embed(array $u, array $s, bool $moderator): array
{
    $prov = live_provider();
    $room = (is_uni() ? 'htu' : 'toantu') . preg_replace('/[^a-z0-9]/', '', strtolower((string)$s['room']));
    $ttl = max(3600, (strtotime($s['starts_at']) + (int)$s['duration_min'] * 60 + 3 * 3600) - time());
    if ($prov === 'jaas') {
        $app = trim(setting('live_jaas_app'));
        return ['domain' => '8x8.vc', 'script' => 'https://8x8.vc/' . rawurlencode($app) . '/external_api.js', 'room' => $app . '/' . $room, 'jwt' => live_jaas_jwt($u, $moderator, $ttl)];
    }
    if ($prov === 'jitsi') {
        $d = preg_replace('~^https?://|/.*$~', '', trim(setting('live_jitsi_domain')));
        return ['domain' => $d, 'script' => 'https://' . $d . '/external_api.js', 'room' => $room, 'jwt' => ''];
    }
    return [];
}

/* ---------- Quyền & dữ liệu ---------- */

/** Lớp của người dùng theo vai trò (để lọc lịch) */
function live_class_ids(array $u): array
{
    $uid = (int)$u['id'];
    $ids = match ($u['role']) {
        'student' => array_column(rows("SELECT cs.class_id FROM class_students cs JOIN classes c ON c.id = cs.class_id AND c.status = 'active' WHERE cs.student_id = ?", [$uid]), 'class_id'),
        'teacher' => array_column(rows("SELECT id FROM classes WHERE teacher_id = ? AND status = 'active'", [$uid]), 'id'),
        'parent' => array_column(rows("SELECT DISTINCT cs.class_id FROM parent_links pl JOIN class_students cs ON cs.student_id = pl.student_id JOIN classes c ON c.id = cs.class_id AND c.status = 'active' WHERE pl.parent_id = ?", [$uid]), 'class_id'),
        'admin' => array_column(rows("SELECT id FROM classes WHERE status = 'active'"), 'id'),
        default => [],
    };
    return array_map('intval', $ids);
}

function live_session(int $id): ?array
{
    return row('SELECT ls.*, c.name class_name, c.teacher_id class_teacher, s.color subject_color, s.icon subject_icon, s.name subject_name, t.name teacher_name,
                       (SELECT COUNT(*) FROM class_students x WHERE x.class_id = ls.class_id) n_students
                  FROM live_sessions ls JOIN classes c ON c.id = ls.class_id LEFT JOIN subjects s ON s.id = c.subject_id
                  LEFT JOIN users t ON t.id = COALESCE(ls.teacher_id, c.teacher_id) WHERE ls.id = ?', [$id]);
}

/** Giáo viên phụ trách buổi (hoặc quản trị) */
function live_is_host(array $u, array $s): bool
{
    return $u['role'] === 'admin' || ($u['role'] === 'teacher' && ((int)$s['class_teacher'] === (int)$u['id'] || (int)$s['teacher_id'] === (int)$u['id']));
}

function live_can_view(array $u, array $s): bool
{
    if (live_is_host($u, $s)) return true;
    return !empty($s['announced_at']) && in_array((int)$s['class_id'], live_class_ids($u), true);
}

/** Trạng thái thời gian của buổi: upcoming (chưa mở) | open (đã mở phòng) | ended | cancelled | done */
function live_state(array $s, bool $host = false): string
{
    if ($s['status'] === 'cancelled') return 'cancelled';
    if ($s['status'] === 'done') return 'done'; // giáo viên đã ghi nhật ký = buổi học kết thúc
    $start = strtotime($s['starts_at']); $end = $start + (int)$s['duration_min'] * 60;
    $now = time();
    if ($now > $end + LIVE_CLOSE_AFTER * 60) return $s['status'] === 'done' ? 'done' : 'ended';
    if ($now >= $start - ($host ? LIVE_TEACHER_BEFORE : LIVE_OPEN_BEFORE) * 60) return 'open';
    return 'upcoming';
}

function live_time_label(array $s): string
{
    $st = strtotime($s['starts_at']);
    return LIVE_WEEKDAYS[(int)date('N', $st)] . ', ' . date('d/m', $st) . ' · ' . date('H:i', $st) . '–' . date('H:i', $st + (int)$s['duration_min'] * 60);
}

/** Danh sách buổi học trong khoảng thời gian, theo quyền của người dùng */
function live_list(array $u, string $from, string $to, ?int $classId = null): array
{
    $ids = live_class_ids($u);
    if ($classId) $ids = array_values(array_intersect($ids, [$classId]));
    if (!$ids) return [];
    $rows = rows('SELECT ls.*, c.name class_name, c.teacher_id class_teacher, s.color subject_color, s.icon subject_icon, t.name teacher_name,
                         (SELECT COUNT(*) FROM class_students x WHERE x.class_id = ls.class_id) n_students
                    FROM live_sessions ls JOIN classes c ON c.id = ls.class_id LEFT JOIN subjects s ON s.id = c.subject_id
                    LEFT JOIN users t ON t.id = COALESCE(ls.teacher_id, c.teacher_id)
                   WHERE ls.class_id IN (' . in_list($ids) . ') AND ls.starts_at >= ? AND ls.starts_at < ?' . (in_array($u['role'], ['teacher', 'admin'], true) ? '' : ' AND ls.announced_at IS NOT NULL') . ' ORDER BY ls.starts_at', array_merge($ids, [$from, $to]));
    if ($u['role'] === 'student' && $rows) {
        $att = [];
        foreach (rows('SELECT * FROM live_attendance WHERE user_id = ? AND session_id IN (' . in_list(array_column($rows, 'id')) . ')', array_merge([$u['id']], array_column($rows, 'id'))) as $a) $att[(int)$a['session_id']] = $a;
        foreach ($rows as &$r) $r['me'] = $att[(int)$r['id']] ?? null;
        unset($r);
    }
    return $rows;
}

/**
 * Tạo lịch lặp lại theo tuần cho một lớp. Trả về số buổi đã tạo.
 * $announce = false: lưu nháp, học sinh chưa thấy và chưa được báo; giáo viên xem lại rồi bấm "Báo cho học sinh" (live_announce).
 */
function live_create_series(array $u, array $cls, array $in, bool $announce = true): int
{
    $days = array_values(array_filter(array_map('intval', (array)($in['days'] ?? [])), fn($d) => $d >= 1 && $d <= 7));
    $time = (string)($in['time'] ?? '');
    $dur = max(15, min(240, (int)($in['duration'] ?? 90)));
    $weeks = max(1, min(26, (int)($in['weeks'] ?? 1)));
    $from = strtotime((string)($in['from'] ?? '')) ?: strtotime('today');
    if (!preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/', $time)) throw new InvalidArgumentException('Giờ học không hợp lệ (dạng 19:30).');
    $title = trim((string)($in['title'] ?? '')) ?: 'Buổi học ' . $cls['name'];
    if (!$days) {
        // Buổi lẻ: đúng ngày bắt đầu
        $days = [(int)date('N', $from)]; $weeks = 1;
    }
    $series = $weeks > 1 || count($days) > 1 ? substr(bin2hex(random_bytes(8)), 0, 12) : null;
    $n = 0;
    for ($i = 0; $i < $weeks * 7; $i++) {
        $d = strtotime("+$i days", $from);
        if (!in_array((int)date('N', $d), $days, true)) continue;
        $at = date('Y-m-d', $d) . ' ' . $time . ':00';
        if (strtotime($at) < time() - 3600) continue;
        if (val("SELECT 1 FROM live_sessions WHERE class_id = ? AND starts_at = ? AND status <> 'cancelled'", [$cls['id'], $at])) continue;
        insert('live_sessions', ['class_id' => $cls['id'], 'teacher_id' => $u['role'] === 'teacher' ? $u['id'] : $cls['teacher_id'], 'title' => mb_substr($title, 0, 160),
            'starts_at' => $at, 'duration_min' => $dur, 'room' => substr(bin2hex(random_bytes(10)), 0, 16), 'series' => $series, 'announced_at' => $announce ? date('Y-m-d H:i:s') : null]);
        $n++;
    }
    if ($n && $announce) {
        $sids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$cls['id']]), 'student_id'));
        notify($sids, 'Lịch học trực tuyến mới: ' . $cls['name'], $n . ' buổi · ' . implode(', ', array_map(fn($d) => LIVE_WEEKDAYS[$d], $days)) . ' lúc ' . $time, url('schedule'), 'info');
        $first = row("SELECT starts_at FROM live_sessions WHERE class_id = ? AND status = 'scheduled' AND starts_at >= NOW() ORDER BY starts_at LIMIT 1", [$cls['id']]);
        live_mail_class((int)$cls['id'], 'Lịch học trực tuyến mới: ' . $cls['name'], 'Lịch học trực tuyến mới',
            '<p>Lớp <b>' . e($cls['name']) . '</b> có <b>' . $n . ' buổi</b> học trực tuyến: <b>' . e(implode(', ', array_map(fn($d) => LIVE_WEEKDAYS[$d], $days))) . '</b> lúc <b>' . e($time) . '</b>, mỗi buổi ' . $dur . ' phút.</p>'
            . ($first ? '<p>Buổi đầu tiên: <b>' . date('H:i', strtotime($first['starts_at'])) . ' ngày ' . date('d/m/Y', strtotime($first['starts_at'])) . '</b>.</p>' : '')
            . '<p>Đến giờ học, em vào web, bấm <b>Vào lớp</b> ở trang Tổng quan hoặc Lịch học trực tuyến. Phòng mở trước giờ học ' . LIVE_OPEN_BEFORE . ' phút.</p>', url('schedule'), true, true);
    }
    return $n;
}

/**
 * Gửi email cho cả lớp (học sinh bật nhận email) và tùy chọn cả phụ huynh.
 * $now = true: gửi ngay trong lượt này (việc gấp như "vào lớp ngay"), không chờ hàng đợi.
 */
function live_mail_class(int $classId, string $subject, string $title, string $html, string $link, bool $parents = false, bool $now = false, array $only = []): int
{
    if (!function_exists('mail_user') || !mail_ready()) return 0;
    $rows = rows('SELECT u.id, u.name FROM class_students cs JOIN users u ON u.id = cs.student_id WHERE cs.class_id = ?', [$classId]);
    $n = 0;
    foreach ($rows as $st) {
        if ($only && !in_array((int)$st['id'], $only, true)) continue;
        if (mail_user((int)$st['id'], $subject, $title, $html, 'Mở lịch / vào lớp', $link)) $n++;
        if ($parents) foreach (rows('SELECT parent_id FROM parent_links WHERE student_id = ?', [$st['id']]) as $p) {
            if (mail_user((int)$p['parent_id'], $subject . ' · ' . $st['name'], $title, '<p>Thông tin buổi học trực tuyến của <b>' . e($st['name']) . '</b>:</p>' . $html, 'Xem lịch học', $link)) $n++;
        }
    }
    // Gửi ngay sau khi trả trang cho người dùng (xem index.php), không bắt giáo viên chờ
    if ($now && $n) $GLOBALS['MAIL_FLUSH'] = (int)($GLOBALS['MAIL_FLUSH'] ?? 0) + $n;
    return $n;
}

/** Các buổi đã lưu nháp (chưa báo học sinh) sắp tới của những lớp người dùng phụ trách */
function live_drafts(array $u, ?int $classId = null): array
{
    $ids = live_class_ids($u);
    if ($classId) $ids = array_values(array_intersect($ids, [$classId]));
    if (!$ids || !in_array($u['role'], ['teacher', 'admin'], true)) return [];
    return rows("SELECT ls.*, c.name class_name FROM live_sessions ls JOIN classes c ON c.id = ls.class_id
                  WHERE ls.class_id IN (" . in_list($ids) . ") AND ls.announced_at IS NULL AND ls.status = 'scheduled' AND ls.starts_at > NOW() - INTERVAL 1 HOUR ORDER BY ls.class_id, ls.starts_at", $ids);
}

/** Báo cho học sinh các buổi nháp: một thông báo + một email cho mỗi lớp. Trả về số buổi đã báo. */
function live_announce(array $u, ?int $classId = null): int
{
    $byClass = [];
    foreach (live_drafts($u, $classId) as $s) $byClass[(int)$s['class_id']][] = $s;
    $total = 0;
    foreach ($byClass as $cid => $list) {
        q('UPDATE live_sessions SET announced_at = NOW() WHERE id IN (' . in_list(array_column($list, 'id')) . ')', array_column($list, 'id'));
        $name = $list[0]['class_name'];
        $days = array_values(array_unique(array_map(fn($x) => (int)date('N', strtotime($x['starts_at'])), $list)));
        sort($days);
        $times = array_values(array_unique(array_map(fn($x) => date('H:i', strtotime($x['starts_at'])), $list)));
        $n = count($list);
        $sids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$cid]), 'student_id'));
        notify($sids, 'Lịch học trực tuyến mới: ' . $name, $n . ' buổi · ' . implode(', ', array_map(fn($d) => LIVE_WEEKDAYS[$d], $days)) . ' lúc ' . implode(', ', $times), url('schedule'), 'info');
        $rowsH = '';
        foreach (array_slice($list, 0, 12) as $x) $rowsH .= '<li><b>' . LIVE_WEEKDAYS[(int)date('N', strtotime($x['starts_at']))] . ', ' . date('d/m/Y H:i', strtotime($x['starts_at'])) . '</b> · ' . e($x['title']) . ' (' . (int)$x['duration_min'] . ' phút)</li>';
        live_mail_class($cid, 'Lịch học trực tuyến mới: ' . $name, 'Lịch học trực tuyến mới',
            '<p>Lớp <b>' . e($name) . '</b> có <b>' . $n . ' buổi</b> học trực tuyến:</p><ul>' . $rowsH . '</ul>' . ($n > 12 ? '<p>… và ' . ($n - 12) . ' buổi khác, xem đủ trong mục Lịch học.</p>' : '')
            . '<p>Đến giờ học, em vào web, bấm <b>Vào lớp</b> ở trang Tổng quan hoặc Lịch học trực tuyến. Phòng mở trước giờ học ' . LIVE_OPEN_BEFORE . ' phút.</p>', url('schedule'), true, true);
        $total += $n;
    }
    return $total;
}

/** Xóa hẳn buổi học (hoặc buổi này và các buổi sau của lịch lặp). Buổi chưa học thì báo học sinh, phụ huynh. */
function live_delete(array $s, bool $all): int
{
    $list = $all && $s['series']
        ? rows('SELECT * FROM live_sessions WHERE series = ? AND starts_at >= ?', [$s['series'], $s['starts_at']])
        : [row('SELECT * FROM live_sessions WHERE id = ?', [$s['id']])];
    $list = array_values(array_filter($list));
    $upcoming = array_values(array_filter($list, fn($x) => $x['status'] === 'scheduled' && !empty($x['announced_at']) && strtotime($x['starts_at']) > time()));
    if ($upcoming) {
        $sids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$s['class_id']]), 'student_id'));
        $when = count($upcoming) === 1 ? live_time_label($upcoming[0]) : count($upcoming) . ' buổi từ ' . date('d/m', strtotime($upcoming[0]['starts_at']));
        notify($sids, 'Hủy buổi học: ' . $s['title'], $when . ' · ' . $s['class_name'], url('schedule'), 'info');
        live_mail_class((int)$s['class_id'], 'Hủy buổi học: ' . $s['title'], 'Buổi học trực tuyến bị hủy',
            '<p>' . (count($upcoming) === 1 ? 'Buổi học' : 'Các buổi học') . ' <b>' . e($s['title']) . '</b> (' . e($when) . ') của lớp ' . e($s['class_name']) . ' <b>đã bị hủy</b>.</p><p>Thầy cô sẽ báo lịch học bù (nếu có).</p>', url('schedule'), true, true);
    }
    foreach ($list as $x) q('DELETE FROM live_sessions WHERE id = ?', [$x['id']]);
    return count($list);
}

/* ---------- Trong phòng học ---------- */

/** Ghi nhận có mặt (gọi mỗi ~30 giây khi đang ở trong phòng) */
function live_beat(array $s, int $uid, bool $host): void
{
    q('INSERT INTO live_attendance (session_id, user_id, first_join, last_seen, seconds) VALUES (?, ?, NOW(), NOW(), 0)
       ON DUPLICATE KEY UPDATE seconds = seconds + LEAST(GREATEST(TIMESTAMPDIFF(SECOND, COALESCE(last_seen, NOW()), NOW()), 0), 45),
                               first_join = COALESCE(first_join, NOW()), last_seen = NOW()', [$s['id'], $uid]);
    if ($host && !$s['started_at']) q('UPDATE live_sessions SET started_at = NOW() WHERE id = ? AND started_at IS NULL', [$s['id']]);
    if (!$host) mark_study_day($uid);
}

/** Ai đang trong phòng (tín hiệu trong 75 giây gần nhất) */
function live_online(int $sid): array
{
    return array_map('intval', array_column(rows('SELECT user_id FROM live_attendance WHERE session_id = ? AND last_seen >= NOW() - INTERVAL 75 SECOND', [$sid]), 'user_id'));
}

/** Phiếu chuẩn bị cho giáo viên: từng em đang yếu gì, cảm xúc gần đây, nghỉ học bao lâu, vắng buổi nào */
function live_brief(array $s): array
{
    $out = [];
    $att = [];
    foreach (rows('SELECT * FROM live_attendance WHERE session_id = ?', [$s['id']]) as $a) $att[(int)$a['user_id']] = $a;
    foreach (rows('SELECT u.id, u.name, u.avatar_color, u.avatar_url, u.email FROM class_students cs JOIN users u ON u.id = cs.student_id WHERE cs.class_id = ? ORDER BY u.name', [$s['class_id']]) as $st) {
        $uid = (int)$st['id'];
        $weak = row('SELECT s.name, sm.mastery FROM skill_mastery sm JOIN skills s ON s.id = sm.skill_id WHERE sm.user_id = ? AND sm.n >= 2 AND sm.mastery < 0.5 ORDER BY sm.mastery LIMIT 1', [$uid]);
        $af = affect_infer($uid, 14);
        $last = val('SELECT MAX(day) FROM study_days WHERE user_id = ?', [$uid]);
        $idle = $last ? (int)floor((strtotime('today') - strtotime((string)$last)) / 86400) : null;
        $absent = (int)val("SELECT COUNT(*) FROM live_attendance la JOIN live_sessions ls ON ls.id = la.session_id WHERE la.user_id = ? AND la.status IN ('absent') AND ls.starts_at >= NOW() - INTERVAL 30 DAY", [$uid]);
        $prevHw = val("SELECT COUNT(*) FROM assignments a LEFT JOIN assignment_submissions x ON x.assignment_id = a.id AND x.student_id = ?
                        WHERE a.class_id = ? AND a.status = 'published' AND a.due_at < NOW() AND x.id IS NULL", [$uid, $s['class_id']]);
        $tips = [];
        if ($weak) $tips[] = ['target', 'Yếu: ' . $weak['name'] . ' (' . (int)round($weak['mastery'] * 100) . '%)'];
        if (in_array($af['state'], ['confused', 'frustrated', 'bored', 'tired'], true)) $tips[] = ['heart', 'Dấu hiệu ' . mb_strtolower(AFFECT_STATES[$af['state']][1])];
        if ($idle !== null && $idle >= 4) $tips[] = ['clock', $idle . ' ngày chưa tự học'];
        if ($absent) $tips[] = ['alert', 'Vắng ' . $absent . ' buổi/30 ngày'];
        if ((int)$prevHw) $tips[] = ['pen', (int)$prevHw . ' bài tập chưa nộp'];
        $out[] = ['student' => $st, 'tips' => $tips, 'att' => $att[$uid] ?? null, 'affect' => $af['state']];
    }
    return $out;
}

/** Trạng thái điểm danh gợi ý từ thời gian có mặt */
function live_auto_status(array $s, ?array $att): string
{
    if (!$att || !$att['first_join']) return 'absent';
    if (strtotime($att['first_join']) > strtotime($s['starts_at']) + LIVE_LATE_AFTER * 60) return 'late';
    return 'present';
}

/** Lưu nhật ký buổi học + điểm danh; lần đầu thì gửi cho học sinh và phụ huynh */
function live_report_save(array $u, array $s, array $in): int
{
    $first = !$s['reported_at'];
    q("UPDATE live_sessions SET content = ?, homework = ?, note = ?, status = 'done', ended_at = COALESCE(ended_at, NOW()), reported_at = NOW() WHERE id = ?",
        [mb_substr(trim((string)($in['content'] ?? '')), 0, 4000) ?: null, mb_substr(trim((string)($in['homework'] ?? '')), 0, 2000) ?: null, mb_substr(trim((string)($in['note'] ?? '')), 0, 2000) ?: null, $s['id']]);
    $st = (array)($in['st'] ?? []); $cm = (array)($in['cm'] ?? []);
    $students = rows('SELECT u.id, u.name FROM class_students cs JOIN users u ON u.id = cs.student_id WHERE cs.class_id = ?', [$s['class_id']]);
    foreach ($students as $x) {
        $uid = (int)$x['id'];
        $status = isset($st[$uid]) && isset(LIVE_STATUS[$st[$uid]]) ? $st[$uid] : 'absent';
        $c = mb_substr(trim((string)($cm[$uid] ?? '')), 0, 600) ?: null;
        q('INSERT INTO live_attendance (session_id, user_id, status, comment) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE status = VALUES(status), comment = VALUES(comment)', [$s['id'], $uid, $status, $c]);
    }
    if (!$first && empty($in['resend'])) return 0;
    $s = live_session((int)$s['id']);
    $n = 0;
    foreach ($students as $x) {
        $uid = (int)$x['id'];
        $a = row('SELECT * FROM live_attendance WHERE session_id = ? AND user_id = ?', [$s['id'], $uid]);
        $stat = LIVE_STATUS[$a['status'] ?? 'absent'];
        notify([$uid], 'Nhật ký buổi học: ' . $s['title'], $stat . ($a['comment'] ? ' · ' . mb_strimwidth($a['comment'], 0, 120, '…') : '') . ($s['homework'] ? ' · Có bài về nhà' : ''), url('live', ['id' => $s['id']]), 'info');
        $sec = 0;
        $html = '<p>Thầy cô gửi phụ huynh nhật ký buổi học trực tuyến của <b>' . e($x['name']) . '</b>.</p>'
            . mail_rows([['Buổi học', e($s['title'])], ['Lớp', e($s['class_name'])], ['Thời gian', e(live_time_label($s))],
                ['Điểm danh', e($stat) . ($a && $a['seconds'] ? ' · ' . (int)round($a['seconds'] / 60) . ' phút' : ''), ($a['status'] ?? 'absent') === 'absent' ? 'red' : 'green']])
            . ($s['content'] ? mail_h('Nội dung đã học', ++$sec) . '<p>' . nl2br(e($s['content'])) . '</p>' : '')
            . ($a && $a['comment'] ? mail_h('Nhận xét của giáo viên', ++$sec) . mail_note(nl2br(e($a['comment'])), '💬', 'blue') : '')
            . ($s['homework'] ? mail_h('Bài về nhà', ++$sec) . mail_checks(array_map('e', array_values(array_filter(array_map('trim', preg_split('/\R/u', $s['homework']) ?: []))) ), '📌') : '');
        foreach (rows('SELECT parent_id FROM parent_links WHERE student_id = ?', [$uid]) as $p) {
            notify([(int)$p['parent_id']], 'Nhật ký buổi học của ' . $x['name'] . ': ' . $stat, $s['title'] . ($a['comment'] ? ' · ' . mb_strimwidth($a['comment'], 0, 100, '…') : ''), url('live', ['id' => $s['id']]), 'info');
            if (function_exists('mail_user')) mail_user((int)$p['parent_id'], 'Nhật ký buổi học của ' . $x['name'] . ' · ' . date('d/m', strtotime($s['starts_at'])), 'Nhật ký buổi học trực tuyến', $html, 'Xem chi tiết', url('live', ['id' => $s['id']]));
        }
        $n++;
    }
    return $n;
}

/* ---------- Thẻ "Buổi học sắp tới" & nhắc lịch ---------- */

function live_next(array $u, int $limit = 3): array
{
    $rows = live_list($u, date('Y-m-d H:i:s', time() - 3 * 3600), date('Y-m-d H:i:s', strtotime('+8 days')));
    $rows = array_values(array_filter($rows, fn($s) => $s['status'] === 'scheduled' && strtotime($s['starts_at']) + ((int)$s['duration_min'] + LIVE_CLOSE_AFTER) * 60 > time()));
    return array_slice($rows, 0, $limit);
}

function live_join_button(array $u, array $s, string $cls = 'btn-sm'): string
{
    $host = live_is_host($u, $s);
    $state = live_state($s, $host);
    if ($u['role'] === 'parent') return '<a class="btn ' . $cls . ' btn-outline" href="' . e(url('live', ['id' => $s['id']])) . '">Chi tiết</a>';
    if ($state === 'open') return '<a class="btn ' . $cls . ' btn-red live-go" href="' . e(url('live', ['id' => $s['id']])) . '">' . icon('play-solid') . 'Vào lớp</a>';
    return '<a class="btn ' . $cls . ' btn-ghost" href="' . e(url('live', ['id' => $s['id']])) . '">' . ($state === 'upcoming' ? icon('clock') . 'Chưa mở' : 'Chi tiết') . '</a>';
}

/** Thẻ trên trang Tổng quan */
function live_upcoming_card(array $u): string
{
    $list = live_next($u, 3);
    if (!$list) return '';
    $h = '<section class="card live-card" data-anim><div class="card-head"><div><h2 style="margin:0">' . icon('monitor') . ' Buổi học trực tuyến sắp tới</h2>'
        . '<small class="muted">Phòng mở trước giờ học ' . LIVE_OPEN_BEFORE . ' phút</small></div><a class="small" href="' . e(url('schedule')) . '"><b>Lịch học</b></a></div><div class="list">';
    foreach ($list as $s) {
        $soon = strtotime($s['starts_at']) - time();
        $h .= '<div class="list-item"><span class="live-date"><b>' . date('d', strtotime($s['starts_at'])) . '</b><small>' . LIVE_WEEKDAYS[(int)date('N', strtotime($s['starts_at']))] . '</small></span>'
            . '<span class="meta grow"><b class="ellipsis">' . e($s['title']) . '</b><small class="ellipsis">' . e(date('H:i', strtotime($s['starts_at']))) . ' · ' . e($s['class_name'])
            . ($soon > 0 && $soon < 86400 ? ' · còn ' . ($soon >= 3600 ? floor($soon / 3600) . ' giờ ' : '') . floor(($soon % 3600) / 60) . ' phút' : ($soon <= 0 ? ' · đang diễn ra' : '')) . '</small></span>'
            . live_join_button($u, $s) . '</div>';
    }
    return $h . '</div></section>';
}

/** Nhắc lịch: ~1 giờ trước (thông báo + email) và ~15 phút trước (thông báo) */
function live_reminders(): int
{
    $n = 0;
    foreach (rows("SELECT ls.*, c.name class_name, c.teacher_id class_teacher FROM live_sessions ls JOIN classes c ON c.id = ls.class_id AND c.status = 'active'
                    WHERE ls.status = 'scheduled' AND ls.announced_at IS NOT NULL AND ls.reminded < 2 AND ls.starts_at > NOW() AND ls.starts_at <= NOW() + INTERVAL 70 MINUTE") as $s) {
        $mins = (int)ceil((strtotime($s['starts_at']) - time()) / 60);
        $stage = $mins <= 20 ? 2 : 1;
        if ((int)$s['reminded'] >= $stage) continue;
        q('UPDATE live_sessions SET reminded = ? WHERE id = ?', [$stage, $s['id']]);
        $link = url('live', ['id' => $s['id']]);
        $sids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$s['class_id']]), 'student_id'));
        $title = ($stage === 2 ? 'Sắp vào học: ' : 'Còn khoảng 1 giờ nữa vào học: ') . $s['title'];
        $body = date('H:i', strtotime($s['starts_at'])) . ' · ' . $s['class_name'] . ' · bấm để vào phòng học';
        notify(array_merge($sids, [(int)($s['teacher_id'] ?: $s['class_teacher'])]), $title, $body, $link, 'info');
        live_mail_class((int)$s['class_id'], $title, 'Sắp đến giờ học trực tuyến',
            '<p>Buổi <b>' . e($s['title']) . '</b> (' . e($s['class_name']) . ') bắt đầu lúc <b>' . date('H:i', strtotime($s['starts_at'])) . '</b> hôm nay.</p>'
            . ($stage === 2 ? '<p><b>Phòng học đã mở</b>, em bấm nút bên dưới để vào lớp.</p>' : '<p>Em chuẩn bị tai nghe, micro, sách vở và vào phòng trước vài phút nhé.</p>'), $link, false, true);
        $n++;
    }
    return $n;
}

/** Chuyên cần buổi học trực tuyến trong N ngày: [đã có mặt, tổng số buổi đã điểm danh] */
function live_attendance_rate(int $uid, int $days = 30): array
{
    $r = row("SELECT SUM(la.status IN ('present','late')) ok, COUNT(*) n FROM live_attendance la JOIN live_sessions ls ON ls.id = la.session_id
               WHERE la.user_id = ? AND la.status IS NOT NULL AND la.status <> 'excused' AND ls.starts_at >= NOW() - INTERVAL ? DAY", [$uid, $days]);
    return [(int)($r['ok'] ?? 0), (int)($r['n'] ?? 0)];
}
