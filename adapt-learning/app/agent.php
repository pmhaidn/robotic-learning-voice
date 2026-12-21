<?php
/**
 * Trợ lý AI điều hành (giáo viên, quản trị): hiểu yêu cầu bằng lời, tra cứu dữ liệu, đề xuất thao tác.
 * Mọi thao tác thay đổi dữ liệu đều hiện thẻ xác nhận — chỉ chạy khi người dùng bấm "Làm luôn".
 */
declare(strict_types=1);

final class AgentError extends RuntimeException {}

/* ---------------- Tìm lớp / khóa học / học viên theo tên ---------------- */
function agent_classes(array $u): array
{
    return rows("SELECT cl.id, cl.name, cl.join_code, cl.subject_id, cl.grade_id, cl.teacher_id, s.name subject_name, g.name grade_name, (SELECT COUNT(*) FROM class_students cs WHERE cs.class_id = cl.id) n
                   FROM classes cl LEFT JOIN subjects s ON s.id = cl.subject_id LEFT JOIN grades g ON g.id = cl.grade_id
                  WHERE cl.status = 'active'" . ($u['role'] === 'admin' ? '' : ' AND cl.teacher_id = ' . (int)$u['id']) . ' ORDER BY cl.name');
}

function agent_norm(string $s): string
{
    $s = mb_strtolower(trim($s));
    $s = preg_replace('/^(lớp|khóa học|khoá học|khóa|khoá)\s+/u', '', $s);
    return preg_replace('/\s+/u', ' ', $s);
}

/** Chọn 1 mục khớp nhất theo id hoặc tên */
function agent_pick(array $items, $ref, string $label, string $field = 'name'): array
{
    if (is_numeric($ref)) foreach ($items as $x) if ((int)$x['id'] === (int)$ref) return $x;
    $r = agent_norm((string)$ref);
    if ($r === '') throw new AgentError("Bạn muốn chọn $label nào?");
    $hits = [];
    foreach ($items as $x) {
        $n = agent_norm((string)$x[$field]);
        if ($n === $r || (isset($x['join_code']) && mb_strtolower($x['join_code']) === $r)) return $x;
        if (str_contains($n, $r) || str_contains($r, $n)) $hits[] = $x;
    }
    if (count($hits) === 1) return $hits[0];
    if (!$hits) throw new AgentError("Không tìm thấy $label \"$ref\". Có: " . implode(', ', array_slice(array_column($items, $field), 0, 12)));
    throw new AgentError("Có nhiều $label khớp \"$ref\": " . implode(', ', array_slice(array_column($hits, $field), 0, 8)) . '. Bạn nói rõ hơn giúp mình.');
}

function agent_class(array $u, $ref): array { return agent_pick(agent_classes($u), $ref, 'lớp'); }

function agent_courses(array $u): array
{
    return rows("SELECT co.id, co.title, co.status, co.listed, co.price, co.sale_price, co.subject_id, co.grade_id, co.teacher_id,
                        (SELECT COUNT(*) FROM enrollments en WHERE en.course_id = co.id) learners,
                        (SELECT COUNT(*) FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = co.id AND l.status = 'published') lessons
                   FROM courses co" . ($u['role'] === 'admin' ? '' : ' WHERE co.teacher_id = ' . (int)$u['id']) . ' ORDER BY co.id DESC');
}

function agent_course(array $u, $ref): array { return agent_pick(agent_courses($u), $ref, 'khóa học', 'title'); }

function agent_date($v, string $default = ''): ?string
{
    $v = trim((string)$v);
    if ($v === '') return $default !== '' ? $default : null;
    $t = strtotime($v);
    if (!$t) throw new AgentError("Không hiểu ngày \"$v\".");
    return date('Y-m-d H:i:s', strlen($v) <= 10 ? strtotime(date('Y-m-d 23:59:00', $t)) : $t);
}

function agent_admin(array $u): void { if ($u['role'] !== 'admin') throw new AgentError('Việc này chỉ quản trị viên làm được.'); }

/* ---------------- Danh sách công cụ ---------------- */
/** Tìm tài khoản theo email (chính xác) hoặc họ tên (không trùng) — dùng cho khóa / xóa tài khoản */
/** Thông báo chuông + email (học sinh bật nhận email) — email đi ngay sau khi trả trang, không cần mở web chờ */
function agent_notify(array $ids, string $title, string $body = '', string $link = '', string $kind = 'info'): int
{
    notify($ids, $title, $body, $link, $kind);
    $m = 0;
    foreach (array_unique(array_map('intval', $ids)) as $id) {
        if (mail_user($id, $title, $title, $body !== '' ? '<p>' . nl2br(e($body)) . '</p>' : '', 'Xem chi tiết', $link ?: url('notifications'))) $m++;
    }
    return $m;
}

function agent_users(array $refs, array $u): array
{
    $out = [];
    foreach (array_slice($refs, 0, 30) as $ref) {
        $ref = trim((string)(is_array($ref) ? ($ref['email'] ?? $ref['name'] ?? '') : $ref));
        if ($ref === '') continue;
        if (filter_var($ref, FILTER_VALIDATE_EMAIL)) $m = rows('SELECT * FROM users WHERE email = ?', [mb_strtolower($ref)]);
        else {
            $m = rows('SELECT * FROM users WHERE name = ?', [$ref]);
            if (!$m) $m = rows('SELECT * FROM users WHERE name LIKE ? LIMIT 6', ['%' . $ref . '%']);
        }
        if (!$m) throw new AgentError('Không tìm thấy tài khoản "' . $ref . '". Cho mình email chính xác nhé.');
        if (count($m) > 1) throw new AgentError('Có ' . count($m) . ' tài khoản khớp "' . $ref . '": ' . implode(', ', array_map(fn($x) => $x['name'] . ' (' . $x['email'] . ', ' . role_label($x['role']) . ')', array_slice($m, 0, 5))) . '. Bạn muốn người nào? Cho mình email.');
        if ((int)$m[0]['id'] === (int)$u['id']) throw new AgentError('Không thể làm việc này với chính tài khoản của bạn.');
        $out[(int)$m[0]['id']] = $m[0];
    }
    if (!$out) throw new AgentError('Bạn muốn làm với tài khoản nào? Cho mình email hoặc họ tên.');
    return array_values($out);
}

/** Môn học theo tên ("Toán", "tin") */
function agent_subject($ref): ?int
{
    $r = agent_norm((string)$ref); if ($r === '') return null;
    $r = preg_replace('/^môn\s+/u', '', $r);
    foreach (rows('SELECT id, name FROM subjects') as $x) if (agent_norm($x['name']) === $r) return (int)$x['id'];
    foreach (rows('SELECT id, name FROM subjects') as $x) if (str_contains(agent_norm($x['name']), $r) || str_contains($r, agent_norm($x['name']))) return (int)$x['id'];
    throw new AgentError('Không có môn "' . $ref . '". Các môn: ' . implode(', ', array_column(rows('SELECT name FROM subjects ORDER BY id'), 'name')) . '.');
}

/** Khối lớp ("12", "Lớp 12") */
function agent_grade($ref): ?int
{
    $n = preg_replace('/\D/', '', (string)$ref);
    if ($n === '') return null;
    return (int)(val('SELECT id FROM grades WHERE name = ?', ['Lớp ' . (int)$n]) ?: 0) ?: null;
}

/** Giáo viên phụ trách: quản trị chọn theo tên/email, giáo viên là chính mình */
function agent_teacher(array $u, $ref): ?int
{
    if ($u['role'] !== 'admin') return (int)$u['id'];
    $ref = trim((string)$ref);
    if ($ref === '') return null;
    $m = filter_var($ref, FILTER_VALIDATE_EMAIL) ? rows("SELECT id, name, email FROM users WHERE role = 'teacher' AND email = ?", [mb_strtolower($ref)])
        : rows("SELECT id, name, email FROM users WHERE role = 'teacher' AND status = 'active' AND name LIKE ? LIMIT 6", ['%' . preg_replace('/^(thầy|cô|thay|co)\s+/iu', '', $ref) . '%']);
    if (!$m) throw new AgentError('Không tìm thấy giáo viên "' . $ref . '". Tạo tài khoản giáo viên trước, hoặc để trống để quản trị phụ trách.');
    if (count($m) > 1) throw new AgentError('Có nhiều giáo viên khớp "' . $ref . '": ' . implode(', ', array_map(fn($x) => $x['name'] . ' (' . $x['email'] . ')', $m)) . '. Chọn ai?');
    return (int)$m[0]['id'];
}

/** Thứ trong tuần → số 1 (Thứ Hai) … 7 (Chủ nhật). Nhận [4], ["thứ 5"], ["T5"], ["CN"], ["thứ năm"] */
function agent_days($v): array
{
    $words = ['hai' => 1, 'ba' => 2, 'tư' => 3, 'tu' => 3, 'năm' => 4, 'nam' => 4, 'sáu' => 5, 'sau' => 5, 'bảy' => 6, 'bay' => 6];
    $out = [];
    foreach ((array)$v as $d) {
        $t = mb_strtolower(trim((string)$d));
        if (is_int($d) || ctype_digit($t)) { $n = (int)$t; if ($n >= 1 && $n <= 7) $out[] = $n; continue; }
        if (preg_match('/^(cn|chủ nhật|chu nhat|sun)/u', $t)) { $out[] = 7; continue; }
        if (preg_match('/(\d)/', $t, $m) && (int)$m[1] >= 2 && (int)$m[1] <= 7) { $out[] = (int)$m[1] - 1; continue; }
        foreach ($words as $w => $n) if (preg_match('/(thứ|thu)\s+' . $w . '$/u', $t)) { $out[] = $n; break; }
    }
    return array_values(array_unique($out));
}

/** Giờ "14:00", "14h", "14h30", "2:30 pm" → "HH:MM" */
function agent_time($v): string
{
    $t = mb_strtolower(trim((string)$v));
    if (!preg_match('/(\d{1,2})(?:\s*(?::|h|giờ|g)\s*(\d{1,2})?)?/u', $t, $m)) throw new AgentError('Học lúc mấy giờ? (ví dụ 14:00)');
    $h = (int)$m[1]; $mi = (int)($m[2] ?? 0);
    if (preg_match('/rưỡi|ruoi/u', $t)) $mi = 30;
    if (preg_match('/(pm|chiều|chieu|tối|toi|đêm)/u', $t) && $h < 12) $h += 12;
    if (preg_match('/(trưa|trua)/u', $t) && $h < 11) $h += 12;
    if ($h > 23 || $mi > 59) throw new AgentError('Giờ "' . $v . '" không hợp lệ.');
    return sprintf('%02d:%02d', $h, $mi);
}

function agent_tools(): array
{
    return [
        /* ---- Tra cứu (tự chạy) ---- */
        'overview' => ['Tổng quan hôm nay', false, '{}', 'Số học viên, khóa học, lớp, người học hôm nay, đơn chờ, doanh thu hôm nay.', function (array $a, array $u) {
            $today = date('Y-m-d');
            $r = ['hoc_vien' => (int)val("SELECT COUNT(*) FROM users WHERE role = 'student' AND status = 'active'"), 'hoc_vien_moi_7_ngay' => (int)val("SELECT COUNT(*) FROM users WHERE role = 'student' AND created_at >= ?", [date('Y-m-d', strtotime('-6 days'))]),
                'nguoi_hoc_hom_nay' => (int)val('SELECT COUNT(DISTINCT user_id) FROM study_days WHERE day = ?', [$today]),
                'khoa_hoc_cong_khai' => (int)val("SELECT COUNT(*) FROM courses WHERE listed = 1 AND status = 'published'"), 'lop' => count(agent_classes($u)),
                'bai_cho_duyet_ai' => (int)val("SELECT COUNT(*) FROM lessons WHERE ai_review = 'pending'")];
            if ($u['role'] === 'admin') { $r['don_cho_thanh_toan'] = (int)val("SELECT COUNT(*) FROM orders WHERE status = 'pending' AND amount > 0"); $r['doanh_thu_hom_nay'] = revenue_between($today, date('Y-m-d', strtotime('+1 day'))); $r['dang_ban_khoa_hoc'] = sell_on(); }
            return $r;
        }],
        'list_classes' => ['Danh sách lớp', false, '{}', 'Các lớp (tên, môn, khối, sĩ số, mã lớp).', fn(array $a, array $u) => array_map(fn($c) => ['id' => $c['id'], 'ten' => $c['name'], 'mon' => $c['subject_name'], 'khoi' => $c['grade_name'], 'si_so' => (int)$c['n'], 'ma_lop' => $c['join_code']], agent_classes($u))],
        'list_courses' => ['Danh sách khóa học', false, '{}', 'Các khóa học (trạng thái, công khai, giá, số học viên, số bài).', fn(array $a, array $u) => array_map(fn($c) => ['id' => $c['id'], 'ten' => $c['title'], 'trang_thai' => $c['status'], 'cong_khai' => (bool)$c['listed'], 'gia' => (int)$c['price'], 'gia_km' => $c['sale_price'], 'hoc_vien' => (int)$c['learners'], 'so_bai' => (int)$c['lessons']], agent_courses($u))],
        'open_page' => ['Mở trang', false, '{"page":"course|class|levels|board|assignments|learner|classes|courses|questions|placements|schedule|care|survey|results|exams","name":"tên khóa / lớp / môn / học sinh (nếu cần)"}', 'MỞ một trang trên web cho người dùng xem (tự chuyển trang). Dùng khi người dùng nói "mở", "cho xem", "vào trang", "đưa mình tới". course = khóa học (bài giảng); class = một lớp; levels = 4 lớp cấp độ Giỏi/Khá/TB/Yếu của một học phần (name = tên môn hoặc tên lớp); board = bảng tin lớp để đăng bài; assignments = bài tập (name = lớp nếu có); learner = hồ sơ một học sinh.', function (array $a, array $u) {
            $pg = strtolower(trim((string)($a['page'] ?? ''))); $name = trim((string)($a['name'] ?? ''));
            $simple = ['classes' => ['t_classes', 'Lớp học'], 'courses' => ['t_courses', 'Khóa học'], 'questions' => ['t_questions', 'Ngân hàng câu hỏi'], 'placements' => ['t_placements', 'Test đầu vào'],
                       'schedule' => ['schedule', 'Lịch dạy trực tuyến'], 'care' => ['care', 'Tình hình học sinh'], 'survey' => ['t_survey', 'Phiếu tự đánh giá'], 'results' => ['t_results', 'Kết quả'], 'exams' => ['t_exams', 'Đề luyện & thi thử'], 'dashboard' => ['dashboard', 'Tổng quan']];
            if ($pg === 'course') {
                try { $c = agent_course($u, $name); return ['link' => url('t_course', ['id' => $c['id']]), 'ten' => $c['title']]; }
                catch (AgentError $e) {
                    $own = array_column(agent_classes($u), 'id');
                    $all = rows('SELECT DISTINCT co.id, co.title FROM courses co' . ($own && $u['role'] !== 'admin' ? ' JOIN class_courses cc ON cc.course_id = co.id AND cc.class_id IN (' . implode(',', array_map('intval', $own)) . ')' : '') . ' ORDER BY co.id DESC');
                    $c = agent_pick($all, $name, 'khóa học', 'title');
                    return ['link' => url('c', ['id' => $c['id']]), 'ten' => $c['title']];
                }
            }
            if ($pg === 'class' || $pg === 'board') { $c = agent_class($u, $name); return ['link' => ($pg === 'class' ? url('t_class', ['id' => $c['id']]) : url('board', ['class' => $c['id']])), 'ten' => ($pg === 'board' ? 'Bảng tin · ' : '') . $c['name']]; }
            if ($pg === 'assignments') { $c = $name !== '' ? agent_class($u, $name) : null; return ['link' => url('t_assignments', $c ? ['class' => $c['id']] : []), 'ten' => 'Bài tập' . ($c ? ' · ' . $c['name'] : '')]; }
            if ($pg === 'levels') {
                $lv = array_values(array_filter(agent_classes($u), fn($c) => $c['subject_id'] && val('SELECT level_tag FROM classes WHERE id = ?', [$c['id']])));
                if (!$lv) throw new AgentError('Chưa có học phần nào chia lớp cấp độ (cần mở bài test đầu vào cho môn đó).');
                $sid = null;
                if ($name !== '') { try { $sid = (int)agent_class($u, $name)['subject_id']; } catch (AgentError $e) { $sid = agent_subject($name); } }
                $sid = $sid ?: (int)$lv[0]['subject_id'];
                return ['link' => url('t_levels', ['subject' => $sid]), 'ten' => 'Lớp cấp độ · ' . (val('SELECT name FROM subjects WHERE id = ?', [$sid]) ?: '')];
            }
            if ($pg === 'learner') {
                $ids = array_map('intval', array_column(agent_classes($u), 'id'));
                $st = rows("SELECT DISTINCT us.id, us.name, us.email FROM users us" . ($u['role'] === 'admin' ? " WHERE us.role = 'student'" : ' JOIN class_students cs ON cs.student_id = us.id AND cs.class_id IN (' . ($ids ? implode(',', $ids) : '0') . ')') . ' ORDER BY us.name');
                $s = agent_pick($st, $name, 'học sinh');
                return ['link' => url('learner', ['id' => $s['id']]), 'ten' => $s['name']];
            }
            if (isset($simple[$pg])) return ['link' => url($simple[$pg][0]), 'ten' => $simple[$pg][1]];
            throw new AgentError('Mình chưa biết mở trang "' . $pg . '".');
        }],
        'class_report' => ['Báo cáo lớp', false, '{"class":"tên lớp"}', 'Tiến độ từng học sinh trong lớp, ai lâu không học.', function (array $a, array $u) {
            $c = agent_class($u, $a['class'] ?? '');
            $out = [];
            foreach (rows("SELECT us.id, us.name, (SELECT MAX(day) FROM study_days sd WHERE sd.user_id = us.id) last_day FROM class_students cs JOIN users us ON us.id = cs.student_id WHERE cs.class_id = ? ORDER BY us.name", [$c['id']]) as $s) {
                $p = class_progress((int)$c['id'], (int)$s['id']);
                $out[] = ['ten' => $s['name'], 'tien_do' => $p['pct'] . '%', 'hoc_lan_cuoi' => $s['last_day'] ?: 'chưa học', 'lau_khong_hoc' => !$s['last_day'] || strtotime($s['last_day']) < strtotime('-7 days')];
            }
            return ['lop' => $c['name'], 'hoc_sinh' => $out];
        }],
        'homework_status' => ['Tình hình nộp bài tập', false, '{"class":"tên lớp (không bắt buộc)"}', 'Bài tập đang mở, ai chưa nộp.', function (array $a, array $u) {
            $cls = !empty($a['class']) ? [agent_class($u, $a['class'])] : agent_classes($u);
            $out = [];
            foreach ($cls as $c) foreach (rows("SELECT id, title, due_at FROM assignments WHERE class_id = ? AND status = 'published' AND (due_at IS NULL OR due_at >= NOW() - INTERVAL 7 DAY) ORDER BY due_at", [$c['id']]) as $as) {
                $miss = array_column(rows('SELECT us.name FROM class_students cs JOIN users us ON us.id = cs.student_id WHERE cs.class_id = ? AND NOT EXISTS (SELECT 1 FROM assignment_submissions sb WHERE sb.assignment_id = ? AND sb.student_id = cs.student_id) ORDER BY us.name', [$c['id'], $as['id']]), 'name');
                $out[] = ['lop' => $c['name'], 'bai' => $as['title'], 'han' => $as['due_at'], 'chua_nop' => $miss];
            }
            return $out ?: 'Không có bài tập nào đang mở.';
        }],
        'find_student' => ['Tìm học viên', false, '{"q":"tên hoặc email"}', 'Thông tin học viên: khóa học, tiến độ, lần học cuối.', function (array $a, array $u) {
            $q = '%' . trim((string)($a['q'] ?? '')) . '%';
            $scope = $u['role'] === 'admin' ? '' : ' AND (us.id IN (SELECT cs.student_id FROM class_students cs JOIN classes cl ON cl.id = cs.class_id WHERE cl.teacher_id = ' . (int)$u['id'] . ') OR us.id IN (SELECT en.user_id FROM enrollments en JOIN courses co ON co.id = en.course_id WHERE co.teacher_id = ' . (int)$u['id'] . '))';
            $out = [];
            foreach (rows("SELECT us.id, us.name, us.email, us.created_at FROM users us WHERE us.role = 'student' AND (us.name LIKE ? OR us.email LIKE ?)$scope LIMIT 5", [$q, $q]) as $s) {
                $cs = [];
                foreach (rows('SELECT co.id, co.title FROM courses co WHERE co.id IN (SELECT x.course_id FROM ' . student_courses_sql() . ' x)', [$s['id'], $s['id']]) as $co) $cs[] = $co['title'] . ' (' . course_progress((int)$co['id'], (int)$s['id'])['pct'] . '%)';
                $out[] = ['ten' => $s['name'], 'email' => $s['email'], 'ngay_dang_ky' => substr($s['created_at'], 0, 10), 'khoa_hoc' => $cs, 'hoc_lan_cuoi' => val('SELECT MAX(day) FROM study_days WHERE user_id = ?', [$s['id']]) ?: 'chưa học', 'chuoi_ngay' => streak((int)$s['id'])];
            }
            return $out ?: 'Không tìm thấy học viên.';
        }],
        'ai_learning_stats' => ['Thống kê học cùng thầy AI', false, '{"course":"tên khóa (không bắt buộc)"}', 'Số lượt học cùng thầy AI, bài/ý học viên hay sai.', function (array $a, array $u) {
            $ids = !empty($a['course']) ? [(int)agent_course($u, $a['course'])['id']] : array_map('intval', array_column(agent_courses($u), 'id'));
            if (!$ids) return 'Chưa có khóa học.';
            $out = [];
            foreach (rows("SELECT l.id, l.title, l.ai_script FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id IN (" . in_list($ids) . ") AND l.ai_script IS NOT NULL", $ids) as $l) {
                $st = aic_lesson_stats((int)$l['id']);
                if (!$st['learners']) continue;
                $sc = json_decode($l['ai_script'], true);
                $hard = [];
                foreach ($st['steps'] as $k => $r) if ((int)$r['n'] >= 2) $hard[] = ($sc['steps'][$k]['title'] ?? 'Ý ' . ($k + 1)) . ': ' . (int)round($r['first_wrong'] * 100 / $r['n']) . '% sai lần đầu';
                $out[] = ['bai' => $l['title'], 'nguoi_hoc' => $st['learners'], 'hoc_xong' => $st['done'], 'cac_y' => $hard];
            }
            return $out ?: 'Chưa có học viên học cùng thầy AI.';
        }],
        'revenue' => ['Doanh thu', false, '{"days":30}', '(Quản trị) Doanh thu N ngày, số đơn, khóa bán chạy.', function (array $a, array $u) {
            agent_admin($u);
            $d = max(1, min(366, (int)($a['days'] ?? 30)));
            $from = date('Y-m-d', strtotime('-' . ($d - 1) . ' days'));
            return ['so_ngay' => $d, 'doanh_thu' => revenue_between($from, date('Y-m-d', strtotime('+1 day'))), 'so_don_da_tra' => (int)val("SELECT COUNT(*) FROM orders WHERE status = 'paid' AND paid_at >= ?", [$from]),
                'don_cho' => (int)val("SELECT COUNT(*) FROM orders WHERE status = 'pending' AND amount > 0"), 'dang_ban' => sell_on(),
                'ban_chay' => rows("SELECT co.title, COUNT(*) don, SUM(COALESCE(o.paid_amount, o.amount)) tien FROM orders o JOIN courses co ON co.id = o.course_id WHERE o.status = 'paid' AND o.paid_at >= ? GROUP BY co.id ORDER BY tien DESC LIMIT 5", [$from])];
        }],
        'pending_orders' => ['Đơn chờ thanh toán', false, '{}', '(Quản trị) Đơn đang chờ thanh toán.', function (array $a, array $u) {
            agent_admin($u);
            return rows("SELECT o.code ma_don, us.name hoc_vien, co.title khoa_hoc, o.amount so_tien, o.note ghi_chu, o.created_at FROM orders o JOIN users us ON us.id = o.user_id JOIN courses co ON co.id = o.course_id WHERE o.status = 'pending' AND o.amount > 0 ORDER BY o.id DESC LIMIT 20") ?: 'Không có đơn chờ.';
        }],

        /* ---- Thao tác (cần xác nhận) ---- */
        'post_board' => ['Đăng bảng tin lớp', true, '{"class":"tên lớp","body":"nội dung (Markdown)","kind":"announce|post","pin":false}', 'Đăng thông báo / bài viết lên bảng tin lớp, báo cho học sinh và phụ huynh.', [
            'prep' => function (array $a, array $u) {
                $c = agent_class($u, $a['class'] ?? '');
                $body = trim((string)($a['body'] ?? '')); if (!empty($a['title']) && !str_contains($body, (string)$a['title'])) $body = '**' . trim((string)$a['title']) . "**\n\n" . $body;
                if ($body === '') throw new AgentError('Nội dung thông báo đang trống.');
                return [['class_id' => (int)$c['id'], 'body' => mb_substr($body, 0, 5000), 'kind' => ($a['kind'] ?? 'announce') === 'post' ? 'post' : 'announce', 'pin' => !empty($a['pin'])], 'Đăng ' . (($a['kind'] ?? 'announce') === 'post' ? 'bài viết' : 'thông báo') . ' lên bảng tin lớp **' . $c['name'] . '** (' . (int)$c['n'] . ' học sinh' . (($a['kind'] ?? 'announce') !== 'post' ? ' + phụ huynh' : '') . ' nhận thông báo):', $body];
            },
            'run' => function (array $p, array $u) {
                $c = row('SELECT * FROM classes WHERE id = ?', [$p['class_id']]);
                $pid = insert('class_posts', ['class_id' => $c['id'], 'author_id' => $u['id'], 'kind' => $p['kind'], 'body' => $p['body'], 'pinned' => $p['pin'] ? 1 : 0]);
                $to = board_audience((int)$c['id'], $p['kind'] !== 'post');
                notify($to, ($p['kind'] === 'announce' ? '📢 Thông báo lớp ' : 'Bài mới trong lớp ') . $c['name'], board_excerpt($p['body'], 100), url('board', ['class' => $c['id']]) . '#post-' . $pid, 'class');
                return ['Đã đăng lên bảng tin lớp ' . $c['name'] . ', ' . count($to) . ' người nhận thông báo.', url('board', ['class' => $c['id']])];
            }]],
        'notify_students' => ['Gửi thông báo cho học viên', true, '{"class":"tên lớp","course":"hoặc tên khóa","title":"...","body":"..."}', 'Gửi thông báo (chuông trên web + email) cho học viên của một lớp hoặc một khóa học.', [
            'prep' => function (array $a, array $u) {
                if (!empty($a['class'])) { $c = agent_class($u, $a['class']); $ids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$c['id']]), 'student_id')); $to = 'lớp ' . $c['name']; }
                elseif (!empty($a['course'])) { $c = agent_course($u, $a['course']); $ids = course_student_ids((int)$c['id']); $to = 'khóa ' . $c['title']; }
                else throw new AgentError('Gửi cho lớp nào hoặc khóa học nào?');
                $title = trim((string)($a['title'] ?? '')) ?: 'Thông báo từ ' . site_name();
                if (!$ids) throw new AgentError("Chưa có học viên nào trong $to.");
                return [['ids' => $ids, 'title' => mb_substr($title, 0, 150), 'body' => mb_substr(trim((string)($a['body'] ?? '')), 0, 500)], 'Gửi thông báo tới **' . count($ids) . " học viên** của $to:", "**$title**\n\n" . ($a['body'] ?? '')];
            },
            'run' => function (array $p, array $u) { $m = agent_notify($p['ids'], $p['title'], $p['body'], url('notifications'), 'info'); return ['Đã gửi thông báo tới ' . count($p['ids']) . ' học viên (chuông thông báo trên web' . ($m ? ' + email tới ' . $m . ' em' : '') . ').', null]; }]],
        'remind_homework' => ['Nhắc nộp bài tập', true, '{"class":"tên lớp (không bắt buộc)"}', 'Nhắc những học sinh chưa nộp các bài tập đang mở.', [
            'prep' => function (array $a, array $u) {
                $cls = !empty($a['class']) ? [agent_class($u, $a['class'])] : agent_classes($u);
                $list = []; $lines = [];
                foreach ($cls as $c) foreach (rows("SELECT id, title, due_at FROM assignments WHERE class_id = ? AND status = 'published' AND (due_at IS NULL OR due_at >= NOW()) ", [$c['id']]) as $as) {
                    $miss = rows('SELECT us.id, us.name FROM class_students cs JOIN users us ON us.id = cs.student_id WHERE cs.class_id = ? AND NOT EXISTS (SELECT 1 FROM assignment_submissions sb WHERE sb.assignment_id = ? AND sb.student_id = cs.student_id)', [$c['id'], $as['id']]);
                    if (!$miss) continue;
                    $list[] = ['aid' => (int)$as['id'], 'title' => $as['title'], 'due' => $as['due_at'], 'ids' => array_map('intval', array_column($miss, 'id'))];
                    $lines[] = '- **' . $as['title'] . '** (' . $c['name'] . ', ' . hw_due_label($as['due_at']) . '): ' . implode(', ', array_slice(array_column($miss, 'name'), 0, 12)) . (count($miss) > 12 ? '…' : '');
                }
                if (!$list) throw new AgentError('Tất cả học sinh đã nộp bài tập đang mở. Không cần nhắc.');
                return [['list' => $list], 'Nhắc các em **chưa nộp** bài tập:', implode("\n", $lines)];
            },
            'run' => function (array $p, array $u) {
                $n = 0;
                foreach ($p['list'] as $x) { agent_notify($x['ids'], 'Nhắc nộp bài: ' . $x['title'], hw_due_label($x['due']) . '. Em nhớ nộp bài nhé!', url('assignment', ['id' => $x['aid']]), 'warn'); $n += count($x['ids']); }
                return ["Đã nhắc $n lượt học sinh.", null];
            }]],
        'create_exam' => ['Tạo đề luyện', true, '{"class":"tên lớp","topic":"chủ đề (không bắt buộc)","count":10,"due":"YYYY-MM-DD","kind":"practice|exam","minutes":30,"title":"..."}', 'Tạo đề luyện / thi thử từ ngân hàng câu hỏi (đúng môn, khối của lớp), giao cho lớp, có hạn.', [
            'prep' => function (array $a, array $u) {
                $c = agent_class($u, $a['class'] ?? '');
                $n = max(3, min(50, (int)($a['count'] ?? 10)));
                $topic = trim((string)($a['topic'] ?? ''));
                $where = 'subject_id <=> ? AND (grade_id <=> ? OR grade_id IS NULL)'; $par = [$c['subject_id'], $c['grade_id']];
                if ($topic !== '') { $where .= ' AND (topic LIKE ? OR content LIKE ?)'; $par[] = "%$topic%"; $par[] = "%$topic%"; }
                $have = (int)val("SELECT COUNT(*) FROM questions WHERE $where", $par);
                if ($have < $n) throw new AgentError("Ngân hàng chỉ có $have câu " . ($topic !== '' ? "về \"$topic\" " : '') . "cho môn/khối của lớp {$c['name']}, chưa đủ $n câu. Bạn giảm số câu, đổi chủ đề, hoặc vào Ngân hàng câu hỏi → AI soạn câu hỏi trước nhé.");
                $kind = ($a['kind'] ?? 'practice') === 'exam' ? 'exam' : 'practice';
                $due = agent_date($a['due'] ?? '');
                $title = trim((string)($a['title'] ?? '')) ?: ($kind === 'exam' ? 'Thi thử' : 'Đề luyện') . ($topic !== '' ? ': ' . $topic : '') . ' · ' . $c['name'];
                $min = max(5, min(180, (int)($a['minutes'] ?? ($kind === 'exam' ? 45 : max(10, $n * 2)))));
                return [['class_id' => (int)$c['id'], 'where' => $where, 'par' => $par, 'n' => $n, 'kind' => $kind, 'due' => $due, 'title' => mb_substr($title, 0, 160), 'min' => $min, 'subject_id' => $c['subject_id'], 'grade_id' => $c['grade_id']],
                    'Tạo **' . ($kind === 'exam' ? 'đề thi thử' : 'đề luyện') . '** và giao cho lớp **' . $c['name'] . '**:', "- Tên: $title\n- $n câu" . ($topic !== '' ? " về \"$topic\"" : '') . " (lấy ngẫu nhiên từ $have câu trong ngân hàng)\n- Làm trong $min phút" . ($due ? "\n- Hạn: " . vn_date($due, true) : '') . ($kind === 'exam' ? "\n- Chỉ làm 1 lần, đáp án công bố khi đóng đề" : "\n- Làm lại thoải mái, xem đáp án ngay khi nộp")];
            },
            'run' => function (array $p, array $u) {
                $exam = $p['kind'] === 'exam';
                $id = insert('exams', ['title' => $p['title'], 'kind' => $p['kind'], 'subject_id' => $p['subject_id'], 'grade_id' => $p['grade_id'], 'owner_id' => $u['id'], 'status' => 'published', 'audience' => 'classes',
                    'time_limit_min' => $p['min'], 'max_attempts' => $exam ? 1 : 0, 'show_answers' => $exam ? 'close' : 'submit', 'close_at' => $p['due'], 'description' => 'Đề do trợ lý AI tạo theo yêu cầu của giáo viên.']);
                foreach (array_column(rows("SELECT id FROM questions WHERE {$p['where']} ORDER BY RAND() LIMIT " . (int)$p['n'], $p['par']), 'id') as $i => $qid) q('INSERT INTO exam_questions (exam_id, question_id, sort_order) VALUES (?, ?, ?)', [$id, $qid, $i + 1]);
                q('INSERT INTO exam_classes (exam_id, class_id) VALUES (?, ?)', [$id, $p['class_id']]);
                $sids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$p['class_id']]), 'student_id'));
                agent_notify($sids, ($exam ? 'Đề thi thử mới: ' : 'Đề luyện mới: ') . $p['title'], $p['due'] ? 'Hạn ' . vn_date($p['due'], true) : 'Vào làm ngay nhé!', url('exam', ['id' => $id]), 'info');
                return ['Đã tạo đề "' . $p['title'] . '" và báo cho ' . count($sids) . ' học sinh.', url('t_exam', ['id' => $id])];
            }]],
        'list_schedule' => ['Xem lịch học trực tuyến', false, '{"class":"tên lớp (không bắt buộc)","days":14}', 'Các buổi học trực tuyến sắp tới (giờ, lớp, tên buổi, trạng thái).', function (array $a, array $u) {
            $cids = array_map('intval', array_column(agent_classes($u), 'id'));
            if (!empty($a['class'])) $cids = [(int)agent_class($u, $a['class'])['id']];
            if (!$cids) return ['buoi_hoc' => [], 'ghi_chu' => 'Chưa có lớp nào.'];
            $days = max(1, min(60, (int)($a['days'] ?? 14)));
            return ['buoi_hoc' => array_map(fn($r) => ['luc' => date('H:i d/m/Y', strtotime($r['starts_at'])), 'thu' => LIVE_WEEKDAYS[(int)date('N', strtotime($r['starts_at']))], 'lop' => $r['cname'], 'ten' => $r['title'], 'phut' => (int)$r['duration_min'], 'trang_thai' => $r['status']],
                rows("SELECT ls.starts_at, ls.title, ls.duration_min, ls.status, c.name cname FROM live_sessions ls JOIN classes c ON c.id = ls.class_id WHERE ls.class_id IN (" . in_list($cids) . ") AND ls.starts_at >= NOW() - INTERVAL 2 HOUR AND ls.starts_at <= NOW() + INTERVAL $days DAY ORDER BY ls.starts_at LIMIT 60", $cids))];
        }],
        'care_report' => ['Tình hình học sinh', false, '{"class":"tên lớp (không bắt buộc)"}', 'Em nào cần quan tâm (cảm xúc tự nhận biết, nghỉ học, quá hạn, vắng), lý do và gợi ý.', function (array $a, array $u) {
            $cid = !empty($a['class']) ? (int)agent_class($u, $a['class'])['id'] : 0;
            $b = care_board($u, $cid);
            return ['tong' => $b['sum'], 'cam_xuc' => array_filter($b['states']), 'can_quan_tam' => array_map(fn($r) => ['ten' => $r['user']['name'], 'lop' => implode(', ', $r['classes']), 'muc' => CARE_LEVELS[$r['level']][0], 'ly_do' => $r['why'], 'goi_y' => $r['tip'], 'da_quan_tam' => $r['cared']], array_slice(array_values(array_filter($b['rows'], fn($r) => $r['level'] !== 'green')), 0, 15))];
        }],
        'create_class' => ['Tạo lớp học', true, '{"name":"Toán 12 trực tuyến","subject":"Toán","grade":"12","teacher":"(quản trị) tên/email giáo viên","description":"...","students":["email hoặc họ tên học sinh đã có tài khoản"]}', 'Tạo lớp mới (lớp nhóm, hoặc lớp 1 học sinh để kèm 1-1), có thể thêm luôn học sinh đã có tài khoản.', [
            'prep' => function (array $a, array $u) {
                $name = trim((string)($a['name'] ?? '')); if (mb_strlen($name) < 2) throw new AgentError('Lớp tên là gì?');
                if (val("SELECT 1 FROM classes WHERE name = ? AND status = 'active'", [$name])) throw new AgentError('Đã có lớp "' . $name . '" rồi. Đặt tên khác, hoặc dùng luôn lớp đó.');
                $sub = agent_subject($a['subject'] ?? ''); $gr = agent_grade($a['grade'] ?? '');
                $tid = agent_teacher($u, $a['teacher'] ?? '');
                $st = !empty($a['students']) ? agent_users((array)$a['students'], $u) : [];
                foreach ($st as $x) if ($x['role'] !== 'student') throw new AgentError($x['name'] . ' không phải tài khoản học sinh.');
                $tn = $tid ? val('SELECT name FROM users WHERE id = ?', [$tid]) : 'chưa phân công';
                return [['name' => mb_substr($name, 0, 120), 'subject_id' => $sub, 'grade_id' => $gr, 'teacher_id' => $tid, 'desc' => mb_substr((string)($a['description'] ?? ''), 0, 500), 'sids' => array_map('intval', array_column($st, 'id'))],
                    'Tạo lớp **' . $name . '**:', '- Môn: ' . ($sub ? val('SELECT name FROM subjects WHERE id = ?', [$sub]) : '—') . ' · Khối: ' . ($gr ? val('SELECT name FROM grades WHERE id = ?', [$gr]) : '—') . "\n- Giáo viên: " . $tn
                    . ($st ? "\n- Thêm " . count($st) . ' học sinh: ' . implode(', ', array_column($st, 'name')) : "\n- Chưa có học sinh (các em tự vào bằng mã lớp, hoặc nhờ mình thêm)")];
            },
            'run' => function (array $p, array $u) {
                $id = insert('classes', ['name' => $p['name'], 'subject_id' => $p['subject_id'], 'grade_id' => $p['grade_id'], 'teacher_id' => $p['teacher_id'], 'join_code' => unique_code('classes', 'join_code', 6), 'description' => $p['desc'] ?: null]);
                foreach ($p['sids'] as $sid) q('INSERT IGNORE INTO class_students (class_id, student_id) VALUES (?, ?)', [$id, $sid]);
                if ($p['sids']) notify($p['sids'], 'Em được thêm vào lớp ' . $p['name'], 'Vào mục Lớp của tôi để xem.', url('classes'), 'class');
                if ($p['teacher_id'] && (int)$p['teacher_id'] !== (int)$u['id']) notify([(int)$p['teacher_id']], 'Bạn được phân công lớp ' . $p['name'], 'Quản trị viên vừa tạo lớp và giao cho bạn.', url('t_class', ['id' => $id]), 'class');
                return ['Đã tạo lớp "' . $p['name'] . '" · mã lớp ' . val('SELECT join_code FROM classes WHERE id = ?', [$id]) . ($p['sids'] ? ' · đã thêm ' . count($p['sids']) . ' học sinh' : ''), url('t_class', ['id' => $id])];
            }]],
        'add_students' => ['Thêm học sinh vào lớp', true, '{"class":"tên lớp","students":["email hoặc họ tên học sinh"]}', 'Thêm học sinh ĐÃ CÓ tài khoản vào lớp. Học sinh chưa có tài khoản thì dùng create_accounts (kèm class).', [
            'prep' => function (array $a, array $u) {
                $c = agent_class($u, $a['class'] ?? '');
                $st = agent_users((array)($a['students'] ?? []), $u);
                foreach ($st as $x) if ($x['role'] !== 'student') throw new AgentError($x['name'] . ' không phải tài khoản học sinh.');
                return [['class_id' => (int)$c['id'], 'name' => $c['name'], 'sids' => array_map('intval', array_column($st, 'id'))], 'Thêm ' . count($st) . ' học sinh vào lớp **' . $c['name'] . '**:', implode("\n", array_map(fn($x) => '- ' . $x['name'] . ' · ' . $x['email'], $st))];
            },
            'run' => function (array $p, array $u) {
                $new = [];
                foreach ($p['sids'] as $sid) if (q('INSERT IGNORE INTO class_students (class_id, student_id) VALUES (?, ?)', [$p['class_id'], $sid])->rowCount()) $new[] = $sid;
                if ($new) agent_notify($new, 'Em được thêm vào lớp ' . $p['name'], 'Vào mục Lớp của tôi để xem.', url('classes'), 'class');
                $had = count($p['sids']) - count($new); $cl = preg_match('/^lớp\s/iu', $p['name']) ? $p['name'] : 'lớp ' . $p['name'];
                return [($new ? 'Đã thêm ' . count($new) . ' học sinh vào ' . $cl . '.' : '') . ($had ? ($new ? ' ' : '') . ($had === 1 && count($p['sids']) === 1 ? 'Học sinh này' : $had . ' học sinh') . ' đã có trong ' . $cl . ' từ trước, không cần thêm.' : ''), url('t_class', ['id' => $p['class_id'], 'tab' => 'students'])];
            }]],
        'schedule_live' => ['Xếp lịch học trực tuyến', true, '{"class":"tên lớp có sẵn","new_class":{"name":"Toán 12 trực tuyến","subject":"Toán","grade":"12","teacher":"(quản trị) tên/email GV"},"title":"tên buổi học","date":"YYYY-MM-DD (ngày bắt đầu / ngày học)","time":"HH:MM","duration":90,"days":[4],"weeks":1}', 'Mở lớp / xếp buổi học video trực tuyến trong web và TỰ GỬI thông báo + email cho học sinh, phụ huynh. days: 1=Thứ Hai … 4=Thứ Năm … 7=Chủ nhật; bỏ trống days = 1 buổi lẻ đúng ngày date. weeks = số tuần lặp. Lớp chưa có thì truyền new_class để tạo luôn.', [
            'prep' => function (array $a, array $u) {
                $new = null; $c = null;
                if (!empty($a['class'])) { try { $c = agent_class($u, $a['class']); } catch (AgentError $e) { if (empty($a['new_class'])) throw $e; } }
                if (!$c) {
                    $nc = (array)($a['new_class'] ?? []);
                    if (!$nc) throw new AgentError('Xếp lịch cho lớp nào? (hoặc nói "tạo lớp mới …")');
                    $name = trim((string)($nc['name'] ?? $a['class'] ?? '')); if (mb_strlen($name) < 2) throw new AgentError('Lớp mới tên là gì?');
                    $ex = row("SELECT id, name, teacher_id, join_code FROM classes WHERE name = ? AND status = 'active'", [$name]);
                    if ($ex) $c = $ex + ['n' => (int)val('SELECT COUNT(*) FROM class_students WHERE class_id = ?', [$ex['id']])];
                    else $new = ['name' => mb_substr($name, 0, 120), 'subject_id' => agent_subject($nc['subject'] ?? ''), 'grade_id' => agent_grade($nc['grade'] ?? ''), 'teacher_id' => agent_teacher($u, $nc['teacher'] ?? '')];
                }
                $time = agent_time($a['time'] ?? '');
                $days = agent_days($a['days'] ?? []);
                $from = trim((string)($a['date'] ?? ''));
                $ft = $from !== '' ? strtotime($from) : false;
                if ($from !== '' && !$ft) throw new AgentError('Không hiểu ngày "' . $from . '".');
                if (!$ft) { $ft = strtotime('today'); if ($days) { while (!in_array((int)date('N', $ft), $days, true)) $ft = strtotime('+1 day', $ft); } }
                if (!$days && strtotime(date('Y-m-d', $ft) . ' ' . $time) < time()) throw new AgentError('Giờ học ' . $time . ' ngày ' . date('d/m/Y', $ft) . ' đã qua rồi.');
                $dur = max(15, min(240, (int)($a['duration'] ?? 90)));
                $weeks = $days ? max(1, min(26, (int)($a['weeks'] ?? 1))) : 1;
                $cname = $c['name'] ?? $new['name'];
                $title = trim((string)($a['title'] ?? '')) ?: 'Buổi học ' . $cname;
                $when = $days ? implode(', ', array_map(fn($d) => LIVE_WEEKDAYS[$d], $days)) . ' lúc ' . $time . ', từ ' . date('d/m/Y', $ft) . ($weeks > 1 ? ', lặp ' . $weeks . ' tuần' : '') : LIVE_WEEKDAYS[(int)date('N', $ft)] . ' ' . date('d/m/Y', $ft) . ' lúc ' . $time;
                $nst = $c ? (int)($c['n'] ?? 0) : 0;
                return [['class_id' => $c ? (int)$c['id'] : 0, 'new' => $new, 'title' => mb_substr($title, 0, 160), 'time' => $time, 'days' => $days, 'from' => date('Y-m-d', $ft), 'duration' => $dur, 'weeks' => $weeks],
                    ($new ? 'Tạo lớp mới **' . $cname . '** và x' : 'X') . 'ếp lịch học trực tuyến:', "- Buổi: $title\n- Thời gian: $when, mỗi buổi $dur phút\n- Học ngay trong web (phòng video), tự điểm danh"
                    . ($nst ? "\n- Gửi thông báo + email cho $nst học sinh và phụ huynh" : "\n- ⚠️ Lớp **chưa có học sinh**: tạo xong mình gửi mã lớp để các em tham gia, hoặc nhờ mình thêm học sinh")];
            },
            'run' => function (array $p, array $u) {
                if ($p['class_id']) $cls = row('SELECT id, name, teacher_id, join_code FROM classes WHERE id = ?', [$p['class_id']]);
                else {
                    $n = $p['new'];
                    $id = insert('classes', ['name' => $n['name'], 'subject_id' => $n['subject_id'], 'grade_id' => $n['grade_id'], 'teacher_id' => $n['teacher_id'], 'join_code' => unique_code('classes', 'join_code', 6), 'description' => 'Lớp học trực tuyến']);
                    if ($n['teacher_id'] && (int)$n['teacher_id'] !== (int)$u['id']) notify([(int)$n['teacher_id']], 'Bạn được phân công lớp ' . $n['name'], 'Lớp học trực tuyến mới, đã có lịch học.', url('t_class', ['id' => $id]), 'class');
                    $cls = row('SELECT id, name, teacher_id, join_code FROM classes WHERE id = ?', [$id]);
                }
                $cnt = live_create_series($u, $cls, ['title' => $p['title'], 'time' => $p['time'], 'days' => $p['days'], 'from' => $p['from'], 'duration' => $p['duration'], 'weeks' => $p['weeks']]);
                $nst = (int)val('SELECT COUNT(*) FROM class_students WHERE class_id = ?', [$cls['id']]);
                return ['Đã xếp ' . $cnt . ' buổi học trực tuyến cho lớp ' . $cls['name'] . ($nst ? ' và gửi thông báo + email cho ' . $nst . ' học sinh.' : '. Lớp chưa có học sinh: gửi mã lớp **' . $cls['join_code'] . '** để các em tham gia (các em sẽ thấy lịch ngay khi vào lớp).'), url('schedule')];
            }]],
        'cancel_live' => ['Hủy buổi học trực tuyến', true, '{"class":"tên lớp","date":"YYYY-MM-DD","time":"HH:MM (nếu ngày đó có nhiều buổi)","reason":"lý do","all":false}', 'Hủy một buổi (hoặc all=true: buổi đó và các buổi sau cùng lịch), báo học sinh + phụ huynh.', [
            'prep' => function (array $a, array $u) {
                $c = agent_class($u, $a['class'] ?? '');
                $d = strtotime((string)($a['date'] ?? '')); if (!$d) throw new AgentError('Hủy buổi ngày nào?');
                $par = [$c['id'], date('Y-m-d', $d)]; $w = '';
                if (!empty($a['time'])) { $w = ' AND TIME_FORMAT(starts_at, "%H:%i") = ?'; $par[] = agent_time($a['time']); }
                $ss = rows("SELECT * FROM live_sessions WHERE class_id = ? AND DATE(starts_at) = ? AND status = 'scheduled'$w ORDER BY starts_at", $par);
                if (!$ss) throw new AgentError('Lớp ' . $c['name'] . ' không có buổi học nào ngày ' . date('d/m/Y', $d) . ' để hủy.');
                if (count($ss) > 1) throw new AgentError('Ngày đó có ' . count($ss) . ' buổi (' . implode(', ', array_map(fn($x) => date('H:i', strtotime($x['starts_at'])), $ss)) . '). Hủy buổi mấy giờ?');
                $s = $ss[0]; $all = !empty($a['all']) && $s['series'];
                $n = $all ? (int)val("SELECT COUNT(*) FROM live_sessions WHERE series = ? AND status = 'scheduled' AND starts_at >= ?", [$s['series'], $s['starts_at']]) : 1;
                return [['id' => (int)$s['id'], 'all' => (bool)$all, 'reason' => mb_substr((string)($a['reason'] ?? ''), 0, 300)], 'Hủy ' . ($all ? $n . ' buổi (từ buổi này về sau)' : 'buổi học') . ' của lớp **' . $c['name'] . '**:',
                    '- ' . $s['title'] . ' · ' . date('H:i d/m/Y', strtotime($s['starts_at'])) . (!empty($a['reason']) ? "\n- Lý do: " . $a['reason'] : '') . "\n- Học sinh, phụ huynh nhận thông báo + email"];
            },
            'run' => function (array $p, array $u) {
                $s = live_session($p['id']); if (!$s) throw new AgentError('Không tìm thấy buổi học.');
                $n = $p['all'] ? q("UPDATE live_sessions SET status = 'cancelled' WHERE status = 'scheduled' AND series = ? AND starts_at >= ?", [$s['series'], $s['starts_at']])->rowCount()
                               : q("UPDATE live_sessions SET status = 'cancelled' WHERE status = 'scheduled' AND id = ?", [$s['id']])->rowCount();
                $sids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$s['class_id']]), 'student_id'));
                agent_notify($sids, 'Hủy buổi học: ' . $s['title'], live_time_label($s) . ($p['reason'] ? ' · ' . $p['reason'] : ''), url('schedule'), 'info');
                if ($n) live_mail_class((int)$s['class_id'], 'Hủy buổi học: ' . $s['title'], 'Buổi học trực tuyến bị hủy', '<p>Buổi học <b>' . e($s['title']) . '</b> lúc ' . e(live_time_label($s)) . ($n > 1 ? ' và ' . ($n - 1) . ' buổi sau' : '') . ' của lớp ' . e($s['class_name']) . ' <b>đã bị hủy</b>.</p>' . ($p['reason'] ? '<p>Lý do: ' . e($p['reason']) . '</p>' : '') . '<p>Thầy cô sẽ báo lịch học bù (nếu có).</p>', url('schedule'), true, true);
                return ['Đã hủy ' . $n . ' buổi và báo cho học sinh, phụ huynh.', url('schedule')];
            }]],
        'assign_course' => ['Gắn khóa học cho lớp', true, '{"class":"tên lớp","course":"tên khóa học"}', 'Gắn khóa học (bài giảng, bài kiểm tra) cho lớp để học sinh học trong lớp.', [
            'prep' => function (array $a, array $u) {
                $c = agent_class($u, $a['class'] ?? '');
                $co = agent_pick(rows("SELECT id, title FROM courses WHERE status = 'published'" . ($u['role'] === 'admin' ? '' : ' AND (teacher_id = ' . (int)$u['id'] . ' OR listed = 1)')), $a['course'] ?? '', 'khóa học', 'title');
                if (val('SELECT 1 FROM class_courses WHERE class_id = ? AND course_id = ?', [$c['id'], $co['id']])) throw new AgentError('Lớp ' . $c['name'] . ' đã có khóa "' . $co['title'] . '" rồi.');
                return [['class_id' => (int)$c['id'], 'course_id' => (int)$co['id'], 'cname' => $c['name'], 'title' => $co['title']], 'Gắn khóa học cho lớp **' . $c['name'] . '**:', '- ' . $co['title'] . "\n- Báo cho học sinh trong lớp"];
            },
            'run' => function (array $p, array $u) {
                q('INSERT IGNORE INTO class_courses (class_id, course_id) VALUES (?, ?)', [$p['class_id'], $p['course_id']]);
                $sids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$p['class_id']]), 'student_id'));
                agent_notify($sids, 'Khóa học mới cho lớp ' . $p['cname'], $p['title'], url('classes'), 'info');
                return ['Đã gắn khóa "' . $p['title'] . '" cho lớp ' . $p['cname'] . ' và báo ' . count($sids) . ' học sinh.', url('t_class', ['id' => $p['class_id']])];
            }]],
        'reschedule_live' => ['Dời buổi học trực tuyến', true, '{"class":"tên lớp","date":"YYYY-MM-DD (buổi cũ)","time":"HH:MM (nếu ngày đó nhiều buổi)","new_date":"YYYY-MM-DD","new_time":"HH:MM","duration":90}', 'Đổi ngày / giờ / thời lượng một buổi học trực tuyến, báo học sinh + phụ huynh.', [
            'prep' => function (array $a, array $u) {
                $c = agent_class($u, $a['class'] ?? '');
                $d = strtotime((string)($a['date'] ?? '')); if (!$d) throw new AgentError('Dời buổi ngày nào?');
                $par = [$c['id'], date('Y-m-d', $d)]; $w = '';
                if (!empty($a['time'])) { $w = ' AND TIME_FORMAT(starts_at, "%H:%i") = ?'; $par[] = agent_time($a['time']); }
                $ss = rows("SELECT * FROM live_sessions WHERE class_id = ? AND DATE(starts_at) = ? AND status = 'scheduled'$w ORDER BY starts_at", $par);
                if (!$ss) throw new AgentError('Lớp ' . $c['name'] . ' không có buổi học nào ngày ' . date('d/m/Y', $d) . '.');
                if (count($ss) > 1) throw new AgentError('Ngày đó có ' . count($ss) . ' buổi. Dời buổi mấy giờ?');
                $s = $ss[0];
                $nd = !empty($a['new_date']) ? strtotime((string)$a['new_date']) : strtotime(date('Y-m-d', strtotime($s['starts_at'])));
                if (!$nd) throw new AgentError('Dời sang ngày nào?');
                $nt = !empty($a['new_time']) ? agent_time($a['new_time']) : date('H:i', strtotime($s['starts_at']));
                $at = date('Y-m-d', $nd) . ' ' . $nt . ':00';
                if (strtotime($at) < time()) throw new AgentError('Thời gian mới đã qua rồi.');
                $dur = max(15, min(240, (int)($a['duration'] ?? $s['duration_min'])));
                return [['id' => (int)$s['id'], 'at' => $at, 'dur' => $dur], 'Dời buổi học lớp **' . $c['name'] . '**:', '- ' . $s['title'] . "\n- Từ " . date('H:i d/m/Y', strtotime($s['starts_at'])) . ' → **' . date('H:i d/m/Y', strtotime($at)) . "** ($dur phút)\n- Báo học sinh, phụ huynh"];
            },
            'run' => function (array $p, array $u) {
                $old = live_session($p['id']); if (!$old) throw new AgentError('Không tìm thấy buổi học.');
                q('UPDATE live_sessions SET starts_at = ?, duration_min = ?, reminded = 0 WHERE id = ?', [$p['at'], $p['dur'], $p['id']]);
                $s = live_session($p['id']);
                $sids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$s['class_id']]), 'student_id'));
                agent_notify($sids, 'Đổi giờ học: ' . $s['title'], live_time_label($s), url('live', ['id' => $s['id']]), 'info');
                live_mail_class((int)$s['class_id'], 'Đổi giờ học: ' . $s['title'], 'Buổi học trực tuyến được dời giờ', '<p>Buổi <b>' . e($s['title']) . '</b> của lớp ' . e($s['class_name']) . ' được dời từ ' . e(live_time_label($old)) . ' sang <b>' . e(live_time_label($s)) . '</b>.</p>', url('live', ['id' => $s['id']]), true, true);
                return ['Đã dời buổi học sang ' . live_time_label($s) . ' và báo ' . count($sids) . ' học sinh.', url('live', ['id' => $s['id']])];
            }]],
        'remove_students' => ['Cho học sinh rời lớp', true, '{"class":"tên lớp","students":["email hoặc họ tên"]}', 'Xóa học sinh khỏi lớp (tài khoản và bài làm vẫn giữ).', [
            'prep' => function (array $a, array $u) {
                $c = agent_class($u, $a['class'] ?? '');
                $st = agent_users((array)($a['students'] ?? []), $u);
                $in = array_filter($st, fn($x) => val('SELECT 1 FROM class_students WHERE class_id = ? AND student_id = ?', [$c['id'], $x['id']]));
                if (!$in) throw new AgentError('Các em này không có trong lớp ' . $c['name'] . '.');
                return [['class_id' => (int)$c['id'], 'name' => $c['name'], 'sids' => array_map('intval', array_column($in, 'id'))], 'Cho ' . count($in) . ' học sinh rời lớp **' . $c['name'] . '** (tài khoản, bài làm vẫn giữ):', implode("\n", array_map(fn($x) => '- ' . $x['name'] . ' · ' . $x['email'], $in))];
            },
            'run' => function (array $p, array $u) {
                $n = 0;
                foreach ($p['sids'] as $sid) $n += q('DELETE FROM class_students WHERE class_id = ? AND student_id = ?', [$p['class_id'], $sid])->rowCount();
                return ['Đã cho ' . $n . ' học sinh rời lớp ' . $p['name'] . '.', url('t_class', ['id' => $p['class_id'], 'tab' => 'students'])];
            }]],
        'care_note' => ['Ghi nhận đã quan tâm học sinh', true, '{"student":"email hoặc họ tên","kind":"talk|message|parent|meet|support|other","note":"ghi chú"}', 'Ghi vào sổ quan tâm: đã hỏi han, nhắn tin, liên hệ phụ huynh, gặp riêng, giao bài hỗ trợ.', [
            'prep' => function (array $a, array $u) {
                $x = agent_users([(string)($a['student'] ?? '')], $u)[0];
                if ($x['role'] !== 'student' || !learner_can_view($u, (int)$x['id'])) throw new AgentError('Bạn không phụ trách học sinh ' . $x['name'] . '.');
                $k = isset(CARE_KINDS[$a['kind'] ?? '']) ? $a['kind'] : 'talk';
                return [['sid' => (int)$x['id'], 'kind' => $k, 'note' => mb_substr((string)($a['note'] ?? ''), 0, 600)], 'Ghi vào sổ quan tâm của **' . $x['name'] . '**:', '- ' . CARE_KINDS[$k][0] . (!empty($a['note']) ? "\n- Ghi chú: " . $a['note'] : '')];
            },
            'run' => function (array $p, array $u) {
                if (!care_note_save($u, $p['sid'], $p['kind'], $p['note'])) throw new AgentError('Không ghi được.');
                return ['Đã ghi vào sổ quan tâm.', url('care') . '#s' . $p['sid']];
            }]],
        'send_password_email' => ['Gửi email đặt lại mật khẩu', true, '{"accounts":["email hoặc họ tên"]}', '(Quản trị) Gửi email để người dùng tự đặt lại mật khẩu (quên mật khẩu, chưa nhận thư mời). Không bao giờ đọc hay đặt mật khẩu hộ.', [
            'prep' => function (array $a, array $u) {
                agent_admin($u);
                if (!mail_ready()) throw new AgentError('Email đang tắt. Bật trong Cài đặt → Email & nhắc học trước nhé.');
                $list = agent_users((array)($a['accounts'] ?? []), $u);
                return [['ids' => array_column($list, 'id')], 'Gửi email đặt mật khẩu cho ' . count($list) . ' người:', implode("\n", array_map(fn($x) => '- ' . $x['name'] . ' · ' . $x['email'], $list))];
            },
            'run' => function (array $p, array $u) {
                agent_admin($u);
                $ok = 0; $fail = [];
                foreach ($p['ids'] as $id) { $e = (string)val('SELECT email FROM users WHERE id = ?', [(int)$id]); if (send_account_mail((int)$id)) $ok++; else $fail[] = $e . ': ' . rtrim(mail_last_error($e) ?: 'lỗi không rõ', '. '); }
                return ['Đã gửi xong ' . $ok . ' email (xem cả thư mục Spam).' . ($fail ? ' ⚠️ Chưa gửi được: ' . implode('; ', $fail) : ''), url('a_users')];
            }]],
        'create_questions' => ['Soạn câu hỏi vào ngân hàng', true, '{"subject":"Toán","grade":"6","topic":"chủ đề","class":"(không bắt buộc) tên lớp để giao luôn thành đề luyện","exam_title":"...","due":"YYYY-MM-DD","questions":[{"type":"single|multiple|truefalse|short|essay","content":"nội dung (Markdown, công thức $...$)","options":["A","B","C","D"],"correct":[0],"true":true,"accepted":["đáp án điền"],"rubric":"tiêu chí chấm tự luận","explanation":"lời giải","difficulty":"easy|medium|hard","cog":"nb|th|vd|vdc"}]}', 'Trợ lý TỰ SOẠN câu hỏi (trắc nghiệm 1 đáp án / nhiều đáp án / đúng-sai / điền đáp án / tự luận) đưa vào ngân hàng; có class thì giao luôn thành đề luyện cho lớp. Câu lập trình Python dùng create_code_exercise.', [
            'prep' => function (array $a, array $u) {
                $sub = agent_subject($a['subject'] ?? ''); $gr = agent_grade($a['grade'] ?? '');
                $c = !empty($a['class']) ? agent_class($u, $a['class']) : null;
                if ($c) { $sub = $sub ?: ($c['subject_id'] ? (int)$c['subject_id'] : null); $gr = $gr ?: ($c['grade_id'] ? (int)$c['grade_id'] : null); }
                $topic = mb_substr(trim((string)($a['topic'] ?? '')), 0, 120);
                $qs = []; $md = '';
                foreach (array_slice((array)($a['questions'] ?? []), 0, 40) as $i => $x) {
                    if (!is_array($x)) continue;
                    $t = in_array($x['type'] ?? '', ['single', 'multiple', 'truefalse', 'short', 'essay'], true) ? $x['type'] : 'single';
                    $in = ['type' => $t, 'content' => (string)($x['content'] ?? ''), 'options' => (array)($x['options'] ?? []), 'correct' => (array)($x['correct'] ?? []), 'tf' => !empty($x['true']) ? '1' : '0',
                        'accepted' => implode("\n", (array)($x['accepted'] ?? [])), 'rubric' => (string)($x['rubric'] ?? ''), 'explanation' => (string)($x['explanation'] ?? ''), 'topic' => $topic,
                        'difficulty' => (string)($x['difficulty'] ?? 'medium'), 'cog_level' => (string)($x['cog'] ?? ''), 'subject_id' => $sub, 'grade_id' => $gr];
                    [$d, $err] = question_from_input($in);
                    if ($err) throw new AgentError('Câu ' . ($i + 1) . ': ' . implode(' ', $err));
                    $qs[] = $d;
                    $md .= "\n" . ($i + 1) . '. ' . mb_substr(strip_tags($d['content']), 0, 140) . ' _(' . (question_types()[$t][0] ?? $t) . ')_';
                }
                if (!$qs) throw new AgentError('Chưa có câu hỏi nào để thêm.');
                $title = trim((string)($a['exam_title'] ?? '')) ?: 'Đề luyện' . ($topic ? ': ' . $topic : '') . ($c ? ' · ' . $c['name'] : '');
                $due = $c ? agent_date($a['due'] ?? '') : null;
                return [['qs' => $qs, 'class_id' => $c ? (int)$c['id'] : 0, 'title' => mb_substr($title, 0, 160), 'due' => $due, 'sub' => $sub, 'gr' => $gr],
                    'Thêm **' . count($qs) . ' câu hỏi** vào ngân hàng' . ($c ? ' và giao thành đề luyện cho lớp **' . $c['name'] . '**' : '') . ':', ltrim($md) . ($c ? "\n\n- Đề: $title" . ($due ? ' · hạn ' . vn_date($due, true) : '') : '')];
            },
            'run' => function (array $p, array $u) {
                $ids = [];
                foreach ($p['qs'] as $d) $ids[] = insert('questions', $d + ['owner_id' => $u['id']]);
                if (!$p['class_id']) return ['Đã thêm ' . count($ids) . ' câu hỏi vào ngân hàng.', url('t_questions')];
                $id = insert('exams', ['title' => $p['title'], 'kind' => 'practice', 'subject_id' => $p['sub'], 'grade_id' => $p['gr'], 'owner_id' => $u['id'], 'status' => 'published', 'audience' => 'classes',
                    'time_limit_min' => max(10, count($ids) * 2), 'max_attempts' => 0, 'show_answers' => 'submit', 'close_at' => $p['due'], 'description' => 'Đề do trợ lý AI soạn theo yêu cầu của giáo viên.']);
                foreach ($ids as $i => $qid) q('INSERT INTO exam_questions (exam_id, question_id, sort_order) VALUES (?, ?, ?)', [$id, $qid, $i + 1]);
                q('INSERT INTO exam_classes (exam_id, class_id) VALUES (?, ?)', [$id, $p['class_id']]);
                $sids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$p['class_id']]), 'student_id'));
                agent_notify($sids, 'Đề luyện mới: ' . $p['title'], $p['due'] ? 'Hạn ' . vn_date($p['due'], true) : 'Vào làm ngay nhé!', url('exam', ['id' => $id]), 'info');
                return ['Đã thêm ' . count($ids) . ' câu và giao đề "' . $p['title'] . '" cho ' . count($sids) . ' học sinh.', url('t_exam', ['id' => $id])];
            }]],
        'create_code_exercise' => ['Tạo bài lập trình Python', true, '{"class":"tên lớp","title":"...","due":"YYYY-MM-DD","minutes":45,"problems":[{"content":"đề bài (Markdown, nói rõ dữ liệu vào mỗi dòng là gì, in ra gì)","starter":"code khởi đầu, ví dụ n = int(input())","solution":"lời giải mẫu Python 3","difficulty":1,"tests":[{"in":"dữ liệu vào, các dòng cách nhau \\n","out":"kết quả đúng in ra","hidden":false}]}]}', 'Tạo đề LẬP TRÌNH PYTHON chạy trực tiếp trên web (học sinh viết code trong trình soạn thảo, bấm chạy, hệ thống tự chấm theo test) và giao cho lớp. Mỗi bài 3–5 test: 2 test công khai làm ví dụ, còn lại ẩn (số 0, số âm, số lớn). Kết quả "out" phải đúng tuyệt đối với lời giải mẫu.', [
            'prep' => function (array $a, array $u) {
                $c = agent_class($u, $a['class'] ?? '');
                $probs = [];
                foreach (array_slice((array)($a['problems'] ?? []), 0, 10) as $pr) {
                    if (!is_array($pr) || trim((string)($pr['content'] ?? '')) === '') continue;
                    $tests = [];
                    foreach (array_slice((array)($pr['tests'] ?? []), 0, 12) as $t) {
                        if (!is_array($t)) continue;
                        $in = str_replace("\r\n", "\n", (string)($t['in'] ?? '')); $out = rtrim(str_replace("\r\n", "\n", (string)($t['out'] ?? '')));
                        if ($out === '' && trim($in) === '') continue;
                        $tests[] = ['in' => mb_substr($in, 0, 5000), 'out' => mb_substr($out, 0, 5000), 'hidden' => !empty($t['hidden']), 'pts' => 1];
                    }
                    if (!$tests) continue;
                    $probs[] = ['content' => mb_substr(trim((string)$pr['content']), 0, 4000), 'starter' => mb_substr((string)($pr['starter'] ?? ''), 0, 4000), 'solution' => mb_substr((string)($pr['solution'] ?? ''), 0, 8000),
                        'difficulty' => ['easy', 'medium', 'hard'][max(1, min(3, (int)($pr['difficulty'] ?? 1))) - 1], 'tests' => $tests];
                }
                if (!$probs) throw new AgentError('Cần ít nhất 1 bài có đề và test (dữ liệu vào, kết quả đúng).');
                $title = trim((string)($a['title'] ?? '')) ?: 'Luyện lập trình Python · ' . $c['name'];
                $due = agent_date($a['due'] ?? '');
                $min = max(10, min(180, (int)($a['minutes'] ?? 15 * count($probs))));
                $md = '';
                foreach ($probs as $i => $pr) {
                    $md .= "\n**Bài " . ($i + 1) . ".** " . $pr['content'] . "\n";
                    foreach ($pr['tests'] as $k => $t) $md .= '- Test ' . ($k + 1) . ($t['hidden'] ? ' (ẩn)' : '') . ': vào `' . str_replace("\n", ' ⏎ ', $t['in']) . '` → ra `' . str_replace("\n", ' ⏎ ', $t['out']) . "`\n";
                }
                return [['class_id' => (int)$c['id'], 'subject_id' => $c['subject_id'], 'grade_id' => $c['grade_id'], 'title' => mb_substr($title, 0, 160), 'due' => $due, 'min' => $min, 'probs' => $probs],
                    'Tạo **đề lập trình Python** (' . count($probs) . ' bài, chấm tự động) và giao cho lớp **' . $c['name'] . '**:', "- Tên: $title\n- Làm trong $min phút, làm lại thoải mái" . ($due ? "\n- Hạn: " . vn_date($due, true) : '') . "\n" . $md];
            },
            'run' => function (array $p, array $u) {
                $tin = (int)(val("SELECT id FROM subjects WHERE name = 'Tin học'") ?: 0);
                $id = insert('exams', ['title' => $p['title'], 'kind' => 'practice', 'subject_id' => $p['subject_id'] ?: ($tin ?: null), 'grade_id' => $p['grade_id'], 'owner_id' => $u['id'], 'status' => 'published', 'audience' => 'classes',
                    'time_limit_min' => $p['min'], 'max_attempts' => 0, 'show_answers' => 'submit', 'close_at' => $p['due'], 'description' => 'Bài lập trình Python: viết code, bấm Chạy thử để kiểm tra, nộp bài để chấm tất cả test.']);
                foreach ($p['probs'] as $i => $pr) {
                    $qid = insert('questions', ['owner_id' => $u['id'], 'subject_id' => $p['subject_id'] ?: ($tin ?: null), 'grade_id' => $p['grade_id'], 'topic' => 'Lập trình Python', 'difficulty' => $pr['difficulty'], 'type' => 'code',
                        'content' => $pr['content'], 'options' => json_encode(['lang' => 'python', 'starter' => $pr['starter'], 'time_ms' => 2000, 'tests' => $pr['tests']], JSON_UNESCAPED_UNICODE),
                        'answer' => json_encode($pr['solution'], JSON_UNESCAPED_UNICODE), 'explanation' => '']);
                    q('INSERT INTO exam_questions (exam_id, question_id, sort_order) VALUES (?, ?, ?)', [$id, $qid, $i + 1]);
                }
                q('INSERT INTO exam_classes (exam_id, class_id) VALUES (?, ?)', [$id, $p['class_id']]);
                $sids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$p['class_id']]), 'student_id'));
                agent_notify($sids, 'Bài lập trình mới: ' . $p['title'], $p['due'] ? 'Hạn ' . vn_date($p['due'], true) : 'Vào viết code ngay nhé!', url('exam', ['id' => $id]), 'info');
                return ['Đã tạo đề lập trình "' . $p['title'] . '" (' . count($p['probs']) . ' bài) và báo cho ' . count($sids) . ' học sinh. Nên mở từng câu trong Ngân hàng câu hỏi, bấm "Sinh kết quả từ lời giải mẫu" để kiểm tra lại test.', url('t_exam', ['id' => $id])];
            }]],
        'create_assignment' => ['Giao bài tập về nhà', true, '{"class":"tên lớp","title":"...","instructions":"đề bài (Markdown)","due":"YYYY-MM-DD"}', 'Giao bài tập về nhà dạng tự do (học sinh nộp ảnh/bài viết, AI chấm gợi ý). Bài LẬP TRÌNH thì dùng create_code_exercise.', [
            'prep' => function (array $a, array $u) {
                $c = agent_class($u, $a['class'] ?? '');
                $t = trim((string)($a['title'] ?? '')); if ($t === '') throw new AgentError('Bài tập tên là gì?');
                $due = agent_date($a['due'] ?? '', date('Y-m-d 23:59:00', strtotime('+7 days')));
                return [['class_id' => (int)$c['id'], 'title' => mb_substr($t, 0, 160), 'ins' => mb_substr((string)($a['instructions'] ?? ''), 0, 8000), 'due' => $due], "Giao bài tập cho lớp **{$c['name']}**, hạn " . vn_date($due, true) . ':', "**$t**\n\n" . ($a['instructions'] ?? '')];
            },
            'run' => function (array $p, array $u) {
                $id = insert('assignments', ['class_id' => $p['class_id'], 'teacher_id' => $u['id'], 'title' => $p['title'], 'instructions' => $p['ins'], 'due_at' => $p['due']]);
                $sids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$p['class_id']]), 'student_id'));
                agent_notify($sids, 'Bài tập mới: ' . $p['title'], 'Hạn nộp ' . vn_date($p['due'], true), url('assignment', ['id' => $id]), 'info');
                return ['Đã giao bài tập cho ' . count($sids) . ' học sinh.', url('t_assignment', ['id' => $id])];
            }]],
        'set_course_price' => ['Đặt giá / công khai khóa học', true, '{"course":"tên khóa","price":299000,"sale_price":null,"listed":true}', 'Đặt học phí, giá khuyến mãi, bật/tắt hiện công khai cho một khóa học.', [
            'prep' => function (array $a, array $u) {
                $c = agent_course($u, $a['course'] ?? '');
                $d = [];
                if (array_key_exists('price', $a) && $a['price'] !== null) $d['price'] = max(0, (int)round((int)$a['price'] / 1000) * 1000);
                if (array_key_exists('sale_price', $a)) $d['sale_price'] = $a['sale_price'] ? (int)round((int)$a['sale_price'] / 1000) * 1000 : null;
                if (array_key_exists('listed', $a)) $d['listed'] = $a['listed'] ? 1 : 0;
                if (!$d) throw new AgentError('Bạn muốn đổi gì cho khóa học này (giá, giá khuyến mãi, công khai)?');
                $txt = [];
                if (isset($d['price'])) $txt[] = '- Học phí: ' . money($d['price']);
                if (array_key_exists('sale_price', $d)) $txt[] = '- Giá khuyến mãi: ' . ($d['sale_price'] ? money($d['sale_price']) : 'bỏ');
                if (isset($d['listed'])) $txt[] = '- ' . ($d['listed'] ? 'Hiện công khai' : 'Ẩn khỏi trang công khai');
                if (!sell_on() && !empty($d['price'])) $txt[] = '- (Trung tâm đang tắt bán khóa học nên học viên vẫn học miễn phí cho tới khi bật bán.)';
                return [['id' => (int)$c['id'], 'd' => $d], 'Cập nhật khóa **' . $c['title'] . '**:', implode("\n", $txt)];
            },
            'run' => function (array $p, array $u) { update('courses', $p['d'], 'id = ?', [$p['id']]); return ['Đã cập nhật khóa học.', url('c', ['id' => $p['id']])]; }]],
        'create_ai_course' => ['Cho AI soạn khóa học', true, '{"subject":"Toán","grade":"Lớp 9","scope":"year|hk1|hk2|topic","topic":"..."}', 'Bắt đầu cho Giáo viên AI soạn một khóa học theo SGK (sau đó giáo viên duyệt).', [
            'prep' => function (array $a, array $u) {
                $s = agent_pick(rows('SELECT id, name FROM subjects'), $a['subject'] ?? '', 'môn');
                $g = agent_pick(rows('SELECT id, name FROM grades'), preg_match('/\d+/', (string)($a['grade'] ?? ''), $m) ? 'Lớp ' . $m[0] : ($a['grade'] ?? ''), 'khối');
                $scope = array_key_exists($a['scope'] ?? '', aic_scopes()) ? $a['scope'] : (!empty($a['topic']) ? 'topic' : 'year');
                if (!ai_ready()) throw new AgentError(ai_off_message($u));
                return [['s' => (int)$s['id'], 'g' => (int)$g['id'], 'scope' => $scope, 'topic' => mb_substr((string)($a['topic'] ?? ''), 0, 200)], 'Cho Giáo viên AI soạn khóa học **' . $s['name'] . ' · ' . $g['name'] . '**:', '- Phạm vi: ' . aic_scopes()[$scope] . (!empty($a['topic']) ? ' — ' . $a['topic'] : '') . "\n- AI lập khung theo SGK, bạn duyệt khung rồi AI soạn từng bài"];
            },
            'run' => function (array $p, array $u) {
                $plan = ['series' => '', 'scope' => $p['scope'], 'topic' => $p['topic'], 'per_chapter' => 4, 'quiz' => true, 'level' => 'chuan', 'note' => ''];
                $name = val('SELECT name FROM subjects WHERE id = ?', [$p['s']]) . ' ' . preg_replace('/^Lớp\s*/u', '', (string)val('SELECT name FROM grades WHERE id = ?', [$p['g']]));
                $cid = insert('courses', ['title' => 'Khóa học AI · ' . $name, 'subject_id' => $p['s'], 'grade_id' => $p['g'], 'teacher_id' => $u['id'], 'status' => 'draft', 'sequential' => 1, 'ai_plan' => json_encode($plan, JSON_UNESCAPED_UNICODE), 'ai_status' => 'outline']);
                aic_enqueue('outline', $cid, null, (int)$u['id']);
                return ['Đã giao cho Giáo viên AI. Mở trang để theo dõi và duyệt khung.', url('t_aicourse', ['id' => $cid])];
            }]],
        'create_accounts' => ['Tạo tài khoản', true, '{"accounts":[{"name":"Họ tên","email":"email@...","role":"teacher|student|parent","grade":"Lớp 6 (học sinh, không bắt buộc)","class":"tên lớp để xếp học sinh vào (không bắt buộc)"}]}', '(Quản trị) Tạo tài khoản giáo viên / học sinh / phụ huynh (tối đa 30 người một lần). Hệ thống tự gửi email để người dùng TỰ ĐẶT MẬT KHẨU; trợ lý không bao giờ đặt hay hiển thị mật khẩu.', [
            'prep' => function (array $a, array $u) {
                agent_admin($u);
                $roles = ['teacher' => 'teacher', 'giáo viên' => 'teacher', 'giao vien' => 'teacher', 'student' => 'student', 'học sinh' => 'student', 'hoc sinh' => 'student', 'học viên' => 'student', 'parent' => 'parent', 'phụ huynh' => 'parent', 'phu huynh' => 'parent'];
                $list = []; $lines = []; $seen = [];
                foreach (array_slice((array)($a['accounts'] ?? []), 0, 30) as $x) {
                    if (!is_array($x)) continue;
                    $name = trim((string)($x['name'] ?? '')); $email = mb_strtolower(trim((string)($x['email'] ?? '')));
                    $role = $roles[mb_strtolower(trim((string)($x['role'] ?? 'teacher')))] ?? null;
                    if (mb_strlen($name) < 2) throw new AgentError('Thiếu họ tên cho tài khoản ' . ($email ?: 'mới') . '.');
                    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new AgentError('Email "' . $email . '" của ' . $name . ' chưa hợp lệ. Cho mình email đúng nhé.');
                    if (!$role) throw new AgentError('Tài khoản ' . $name . ' là giáo viên, học sinh hay phụ huynh?');
                    if (isset($seen[$email]) || val('SELECT 1 FROM users WHERE email = ?', [$email])) throw new AgentError('Email ' . $email . ' đã có tài khoản rồi.');
                    $seen[$email] = 1;
                    $gid = null; $cid = null; $cname = '';
                    if ($role === 'student') {
                        if (!empty($x['grade'])) $gid = (int)(val('SELECT id FROM grades WHERE name = ?', [trim((string)$x['grade'])]) ?: val('SELECT id FROM grades WHERE name = ?', ['Lớp ' . preg_replace('/\D/', '', (string)$x['grade'])]) ?: 0) ?: null;
                        if (!empty($x['class'])) { $c = agent_class($u, $x['class']); $cid = (int)$c['id']; $cname = $c['name']; $gid = $gid ?: ($c['grade_id'] ? (int)$c['grade_id'] : null); }
                    }
                    $list[] = ['name' => mb_substr($name, 0, 120), 'email' => $email, 'role' => $role, 'grade_id' => $gid, 'class_id' => $cid];
                    $lines[] = '- **' . $name . '** · ' . $email . ' · ' . role_label($role) . ($cname ? ' · vào lớp ' . $cname : '');
                }
                if (!$list) throw new AgentError('Cho mình họ tên, email và vai trò (giáo viên / học sinh / phụ huynh) của người cần tạo tài khoản nhé.');
                return [['list' => $list], 'Tạo **' . count($list) . ' tài khoản** và gửi email để từng người tự đặt mật khẩu:', implode("\n", $lines) . (mail_ready() ? '' : "\n\n⚠️ Email đang tắt: tạo xong bạn vào **Quản trị → Người dùng** bấm **Gửi email đặt mật khẩu** sau khi bật email.")];
            },
            'run' => function (array $p, array $u) {
                agent_admin($u);
                $made = 0; $mailed = 0; $fail = [];
                foreach ($p['list'] as $x) {
                    if (val('SELECT 1 FROM users WHERE email = ?', [$x['email']])) continue;
                    $nid = create_user(['name' => $x['name'], 'email' => $x['email'], 'password' => bin2hex(random_bytes(16)), 'role' => $x['role'], 'grade_id' => $x['grade_id']]);
                    if ($x['class_id']) q('INSERT IGNORE INTO class_students (class_id, student_id) VALUES (?, ?)', [$x['class_id'], $nid]);
                    notify([$nid], 'Chào mừng bạn đến với ' . site_name() . '!', 'Tài khoản ' . role_label($x['role']) . ' đã được trung tâm tạo cho bạn.', url('dashboard'), 'success');
                    if (mail_ready() && send_account_mail($nid)) $mailed++;
                    elseif (mail_ready()) $fail[] = $x['email'] . ': ' . rtrim(mail_last_error($x['email']) ?: 'lỗi không rõ', '. ');
                    $made++;
                }
                $msg = 'Đã tạo ' . $made . ' tài khoản';
                if (!mail_ready()) $msg .= '. Email đang TẮT nên chưa gửi thư: bật trong Cài đặt → Email, rồi vào Người dùng → Gửi email đặt mật khẩu.';
                else $msg .= ($mailed ? ', đã gửi xong ' . $mailed . ' email để tự đặt mật khẩu (hạn 7 ngày; nếu không thấy, xem thư mục Spam).' : '') . ($fail ? ' ⚠️ Chưa gửi được: ' . implode('; ', $fail) . '. Hệ thống sẽ tự thử lại vài lần.' : '');
                return [$msg, url('a_users')];
            }]],
        'lock_accounts' => ['Khóa / mở khóa tài khoản', true, '{"accounts":["email hoặc họ tên"],"unlock":false}', '(Quản trị) Khóa tài khoản (không đăng nhập được nhưng GIỮ NGUYÊN dữ liệu) hoặc mở khóa lại. An toàn hơn xóa.', [
            'prep' => function (array $a, array $u) {
                agent_admin($u);
                $list = agent_users((array)($a['accounts'] ?? []), $u);
                $un = !empty($a['unlock']);
                return [['ids' => array_column($list, 'id'), 'unlock' => $un], ($un ? 'Mở khóa ' : 'Khóa ') . count($list) . ' tài khoản' . ($un ? '' : ' (dữ liệu vẫn giữ nguyên, mở khóa lại được)') . ':',
                    implode("\n", array_map(fn($x) => '- **' . $x['name'] . '** · ' . $x['email'] . ' · ' . role_label($x['role']), $list))];
            },
            'run' => function (array $p, array $u) {
                agent_admin($u);
                $n = 0;
                foreach ($p['ids'] as $id) if ((int)$id !== (int)$u['id']) $n += q('UPDATE users SET status = ? WHERE id = ?', [$p['unlock'] ? 'active' : 'locked', (int)$id])->rowCount();
                return [($p['unlock'] ? 'Đã mở khóa ' : 'Đã khóa ') . $n . ' tài khoản.', url('a_users')];
            }]],
        'delete_accounts' => ['Xóa tài khoản', true, '{"accounts":["email hoặc họ tên"]}', '(Quản trị) XÓA VĨNH VIỄN tài khoản. Hệ thống sẽ hỏi lại người dùng "chắc chắn xóa không" trước khi xóa. Nếu người dùng chỉ muốn chặn đăng nhập thì gợi ý lock_accounts.', [
            'danger' => true,
            'prep' => function (array $a, array $u) {
                agent_admin($u);
                $list = agent_users((array)($a['accounts'] ?? []), $u);
                $admins = (int)val("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active'");
                $delAdmins = count(array_filter($list, fn($x) => $x['role'] === 'admin' && $x['status'] === 'active'));
                if ($delAdmins && $admins - $delAdmins < 1) throw new AgentError('Không thể xóa quản trị viên cuối cùng của hệ thống.');
                $lines = [];
                foreach ($list as $x) {
                    $id = (int)$x['id'];
                    $what = match ($x['role']) {
                        'student' => (function () use ($id) {
                            $att = (int)val('SELECT COUNT(*) FROM exam_attempts WHERE user_id = ?', [$id]) + (int)val('SELECT COUNT(*) FROM quiz_attempts WHERE user_id = ?', [$id]);
                            $cls = (int)val('SELECT COUNT(*) FROM class_students WHERE student_id = ?', [$id]);
                            return 'mất **toàn bộ** bài làm (' . $att . ' lượt), điểm, tiến độ, XP, hồ sơ người học; rời ' . $cls . ' lớp';
                        })(),
                        'teacher' => 'lớp (' . (int)val('SELECT COUNT(*) FROM classes WHERE teacher_id = ?', [$id]) . '), khóa học, đề, câu hỏi của thầy cô **vẫn giữ** nhưng không còn ai phụ trách',
                        'parent' => 'mất liên kết theo dõi con',
                        default => 'mất quyền quản trị',
                    };
                    $lines[] = '- **' . $x['name'] . '** · ' . $x['email'] . ' · ' . role_label($x['role']) . ': ' . $what;
                }
                return [['ids' => array_column($list, 'id')], '⚠️ **Xóa vĩnh viễn ' . count($list) . ' tài khoản** (không khôi phục được):',
                    implode("\n", $lines) . "\n\nNếu chỉ muốn chặn đăng nhập mà vẫn giữ dữ liệu, hãy nhờ mình **khóa tài khoản** thay vì xóa."];
            },
            'run' => function (array $p, array $u) {
                agent_admin($u);
                $n = 0; $names = [];
                foreach ($p['ids'] as $id) {
                    if ((int)$id === (int)$u['id']) continue;
                    $x = row('SELECT name, role, status FROM users WHERE id = ?', [(int)$id]);
                    if (!$x) continue;
                    if ($x['role'] === 'admin' && (int)val("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active' AND id <> ?", [(int)$id]) < 1) continue;
                    if (q('DELETE FROM users WHERE id = ?', [(int)$id])->rowCount()) { $n++; $names[] = $x['name']; }
                }
                return ['Đã xóa ' . $n . ' tài khoản' . ($names ? ': ' . implode(', ', $names) : '') . '.', url('a_users')];
            }]],
        'create_coupon' => ['Tạo mã giảm giá', true, '{"code":"KHAIGIANG","percent":20,"amount_off":0,"course":"(không bắt buộc)","days":14,"max_uses":0}', '(Quản trị) Tạo mã giảm giá.', [
            'prep' => function (array $a, array $u) {
                agent_admin($u);
                $code = strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', (string)($a['code'] ?? ''))) ?: 'GIAM' . random_int(100, 999);
                if (val('SELECT 1 FROM coupons WHERE code = ?', [$code])) throw new AgentError("Mã $code đã tồn tại.");
                $pct = max(0, min(100, (int)($a['percent'] ?? 0))); $amt = $pct ? 0 : max(0, (int)($a['amount_off'] ?? 0));
                if (!$pct && !$amt) throw new AgentError('Giảm bao nhiêu phần trăm hoặc bao nhiêu tiền?');
                $co = !empty($a['course']) ? agent_course($u, $a['course']) : null;
                $exp = !empty($a['days']) ? date('Y-m-d 23:59:59', strtotime('+' . (int)$a['days'] . ' days')) : null;
                return [['code' => $code, 'percent' => $pct, 'amount_off' => $amt, 'course_id' => $co['id'] ?? null, 'expires_at' => $exp, 'max_uses' => max(0, (int)($a['max_uses'] ?? 0))], "Tạo mã giảm giá **$code**:",
                    '- Giảm ' . ($pct ? "$pct%" : money($amt)) . "\n- Áp dụng: " . ($co['title'] ?? 'mọi khóa học') . "\n- Hạn: " . ($exp ? vn_date($exp) : 'không hạn') . ((int)($a['max_uses'] ?? 0) ? "\n- Tối đa " . (int)$a['max_uses'] . ' lượt' : '') . (!sell_on() ? "\n- (Lưu ý: trung tâm đang tắt bán khóa học)" : '')];
            },
            'run' => function (array $p, array $u) { insert('coupons', $p + ['note' => 'Tạo bởi trợ lý AI']); return ['Đã tạo mã ' . $p['code'] . '.', url('a_orders', ['tab' => 'coupons'])]; }]],
        'confirm_order' => ['Xác nhận đã nhận tiền', true, '{"code":"HLS123456"}', '(Quản trị) Xác nhận đơn đã thanh toán → mở khóa học cho học viên.', [
            'prep' => function (array $a, array $u) {
                agent_admin($u);
                $o = order_find((string)($a['code'] ?? ''));
                if (!$o) throw new AgentError('Không tìm thấy đơn ' . ($a['code'] ?? '') . '.');
                if ($o['status'] === 'paid') throw new AgentError('Đơn này đã thanh toán rồi.');
                $who = val('SELECT name FROM users WHERE id = ?', [$o['user_id']]); $ct = val('SELECT title FROM courses WHERE id = ?', [$o['course_id']]);
                return [['id' => (int)$o['id']], "Xác nhận đã nhận **" . money((int)$o['amount']) . "** cho đơn **{$o['code']}**:", "- Học viên: $who\n- Khóa học: $ct\n- Học viên được mở khóa học ngay"];
            },
            'run' => function (array $p, array $u) { $o = row('SELECT * FROM orders WHERE id = ?', [$p['id']]); order_mark_paid($o, (int)$u['id'], null, 'Xác nhận qua trợ lý AI · ' . $u['name']); return ['Đã xác nhận đơn ' . $o['code'] . ', học viên đã vào học được.', url('a_orders', ['tab' => 'orders'])]; }]],
        'enroll_student' => ['Ghi danh học viên', true, '{"email":"...","course":"tên khóa"}', '(Quản trị) Ghi danh / tặng khóa học cho học viên (không thu tiền).', [
            'prep' => function (array $a, array $u) {
                agent_admin($u);
                $s = row("SELECT id, name, email FROM users WHERE role = 'student' AND (email = ? OR name = ?)", [mb_strtolower(trim((string)($a['email'] ?? ''))), trim((string)($a['email'] ?? $a['name'] ?? ''))]);
                if (!$s) throw new AgentError('Không tìm thấy học viên ' . ($a['email'] ?? '') . '.');
                $c = agent_course($u, $a['course'] ?? '');
                return [['uid' => (int)$s['id'], 'cid' => (int)$c['id']], "Ghi danh **{$s['name']}** ({$s['email']}) vào khóa **{$c['title']}** (miễn phí).", ''];
            },
            'run' => function (array $p, array $u) { enroll($p['uid'], $p['cid'], 'admin'); notify([$p['uid']], 'Bạn được mở khóa học mới', 'Trung tâm đã ghi danh bạn vào khóa học.', url('course', ['id' => $p['cid']]), 'success'); return ['Đã ghi danh.', null]; }]],
        'toggle_selling' => ['Bật / tắt bán khóa học', true, '{"on":true}', '(Quản trị) Bật hoặc tắt chế độ bán khóa học có phí.', [
            'prep' => function (array $a, array $u) {
                agent_admin($u);
                $on = !empty($a['on']);
                $warn = $on && setting('bank_account') === '' ? "\n- Chưa nhập tài khoản ngân hàng nhận tiền — vào Bán hàng → Cài đặt thanh toán." : '';
                return [['on' => $on], $on ? '**Bật bán khóa học**: khóa có đặt giá phải thanh toán mới học được.' : '**Tắt bán khóa học**: mọi khóa học công khai đều ghi danh miễn phí.', ltrim($warn)];
            },
            'run' => function (array $p, array $u) { set_setting('sell_enabled', $p['on'] ? '1' : '0'); return [$p['on'] ? 'Đã bật bán khóa học.' : 'Đã tắt bán khóa học.', url('a_orders')]; }]],
    ];
}

function agent_tool_allowed(string $name, array $u): bool
{
    $adminOnly = ['revenue', 'pending_orders', 'create_coupon', 'create_accounts', 'lock_accounts', 'delete_accounts', 'send_password_email', 'confirm_order', 'enroll_student', 'toggle_selling'];
    return isset(agent_tools()[$name]) && ($u['role'] === 'admin' || !in_array($name, $adminOnly, true));
}

function agent_system(array $u): string
{
    $tools = [];
    foreach (agent_tools() as $n => [$label, $write, $args, $desc]) if (agent_tool_allowed($n, $u)) $tools[] = "- $n $args — $desc" . ($write ? ' [THAY ĐỔI DỮ LIỆU]' : '');
    $days = ['Chủ nhật', 'Thứ Hai', 'Thứ Ba', 'Thứ Tư', 'Thứ Năm', 'Thứ Sáu', 'Thứ Bảy'];
    $cls = array_column(agent_classes($u), 'name');
    return "Bạn là TRỢ LÝ ĐIỀU HÀNH của trung tâm học trực tuyến \"" . site_name() . "\", làm việc cho " . role_label($u['role']) . ' ' . $u['name'] . ".\n"
        . 'Hôm nay: ' . $days[(int)date('w')] . ', ' . date('Y-m-d') . ". Lớp hiện có: " . ($cls ? implode(', ', array_slice($cls, 0, 30)) : 'chưa có') . ".\n"
        . "Nhiệm vụ: hiểu yêu cầu tiếng Việt, dùng công cụ để tra cứu hoặc làm việc thay người dùng.\n"
        . "LUÔN trả về JSON: {\"say\":\"câu trả lời ngắn gọn bằng Markdown\",\"actions\":[{\"tool\":\"tên\",\"args\":{...}}]}.\n"
        . "Quy tắc:\n- Cần số liệu thì gọi công cụ tra cứu, đừng đoán. Sau khi có KẾT QUẢ CÔNG CỤ, trả lời dựa trên đó (actions có thể rỗng).\n"
        . "- Công cụ [THAY ĐỔI DỮ LIỆU] sẽ được hiện cho người dùng xác nhận trước khi chạy; trong \"say\" hãy nói ngắn gọn bạn định làm gì.\n"
        . "- Ngày tháng đổi sang dạng YYYY-MM-DD (\"thứ Sáu\" = thứ Sáu gần nhất sắp tới). Giờ dạng HH:MM 24 giờ (\"2 giờ chiều\" = 14:00). Thứ: 1=Thứ Hai, 2=Thứ Ba, 3=Thứ Tư, 4=Thứ Năm, 5=Thứ Sáu, 6=Thứ Bảy, 7=Chủ nhật.\n- Soạn nội dung thông báo / bài tập lịch sự, rõ ràng, phù hợp học sinh và phụ huynh.\n"
        . "- Hệ thống CÓ môi trường lập trình Python ngay trên web: câu hỏi loại \"Lập trình Python\" có trình soạn code tô màu, nút Chạy thử, Tự nhập dữ liệu, tự chấm theo từng test và giải thích lỗi bằng tiếng Việt. Khi được nhờ ra bài lập trình / bài code, hãy soạn đề kèm lời giải mẫu và test rồi dùng create_code_exercise (không giao dạng nộp ảnh). Giáo viên cũng tự tạo được: Ngân hàng câu hỏi → Thêm câu hỏi → Lập trình Python.\n"
        . "- Được nhờ XÓA thì vẫn gọi công cụ xóa (hệ thống tự hiện thẻ cảnh báo và hỏi lại \"chắc chắn không\" trước khi xóa); nói rõ dữ liệu nào sẽ mất và gợi ý khóa tài khoản nếu chỉ cần chặn đăng nhập. Được nhờ tạo tài khoản thì dùng create_accounts, không bao giờ tự đặt hay đọc mật khẩu.\n"
        . "- Một yêu cầu có thể cần NHIỀU công cụ: gọi nhiều actions cùng lúc (ví dụ \"mở lớp Toán 12 trực tuyến thứ 5 lúc 14h, báo học sinh\" → schedule_live với new_class; lịch học tự gửi thông báo + email, KHÔNG cần notify_students riêng).\n"
        . "- Đừng nói \"không làm được\" khi có công cụ gần đúng; chỉ thiếu vài thông tin thì tự điền giá trị hợp lý (thời lượng 90 phút, 1 tuần) và nêu rõ trong \"say\" để người dùng sửa trước khi bấm.\n"
        . "- Thiếu thông tin quan trọng (lớp nào, khóa nào) thì hỏi lại, actions rỗng.\n- Người dùng bảo \"mở\", \"mở lên\", \"cho xem\", \"vào trang\" một khóa học / lớp / trang nào thì gọi open_page (hệ thống tự chuyển trang), TUYỆT ĐỐI không dùng công cụ thay đổi dữ liệu (như gắn khóa vào lớp) để thay cho việc mở trang.\n- Việc không có công cụ thì hướng dẫn người dùng bấm ở đâu (menu → nút) để tự làm, đừng chỉ từ chối.\n\nCÔNG CỤ:\n" . implode("\n", $tools);
}

/** Lượt hội thoại gần đây cho mô hình */
function agent_turns(int $uid): array
{
    $turns = [];
    foreach (array_reverse(rows('SELECT role, body, actions, status FROM ai_agent_msgs WHERE user_id = ? ORDER BY id DESC LIMIT 14', [$uid])) as $m) {
        if ($m['role'] === 'tool') $turns[] = ['role' => 'user', 'text' => "KẾT QUẢ CÔNG CỤ:\n" . mb_substr($m['body'], 0, 6000)];
        elseif ($m['role'] === 'assistant') $turns[] = ['role' => 'assistant', 'text' => json_encode(['say' => $m['body'], 'actions' => []], JSON_UNESCAPED_UNICODE) . ($m['status'] === 'done' ? ' (người dùng đã xác nhận, đã làm xong)' : ($m['status'] === 'cancelled' ? ' (người dùng đã hủy)' : ''))];
        else $turns[] = ['role' => 'user', 'text' => $m['body']];
    }
    // Gộp các lượt cùng vai liên tiếp (Gemini yêu cầu xen kẽ)
    $out = [];
    foreach ($turns as $t) {
        if ($out && end($out)['role'] === $t['role']) $out[count($out) - 1]['text'] .= "\n\n" . $t['text'];
        else $out[] = $t;
    }
    if ($out && $out[0]['role'] !== 'user') array_shift($out);
    return $out;
}

/** Xử lý một tin nhắn: gọi mô hình, chạy công cụ tra cứu, chuẩn bị thao tác cần xác nhận. Trả về các tin mới. */
function agent_handle(array $u, string $text): array
{
    $uid = (int)$u['id'];
    $new = [insert('ai_agent_msgs', ['user_id' => $uid, 'role' => 'user', 'body' => mb_substr($text, 0, 2000)])];
    $sys = agent_system($u);
    for ($round = 0; $round < 3; $round++) {
        $r = ai_call('agent', $sys, agent_turns($uid), ['json' => true, 'temperature' => 0.2, 'max_tokens' => 6000, 'user' => $u, 'fast' => true, 'timeout' => 60]);
        $j = ai_json($r['text']);
        $say = trim((string)($j['say'] ?? ''));
        $acts = array_values(array_filter((array)($j['actions'] ?? []), fn($a) => is_array($a) && !empty($a['tool'])));
        $reads = []; $writes = []; $errs = [];
        foreach ($acts as $a) {
            $name = (string)$a['tool'];
            if (!agent_tool_allowed($name, $u)) { $errs[] = isset(agent_tools()[$name]) ? 'Việc "' . agent_tools()[$name][0] . '" chỉ quản trị viên làm được.' : 'Mình chưa làm được việc này.'; continue; }
            $def = agent_tools()[$name];
            if ($def[1]) $writes[] = $a; else $reads[] = $a;
        }
        if ($reads && $round < 2) {
            $res = []; $open = [];
            foreach ($reads as $a) {
                $def = agent_tools()[$a['tool']];
                try { $out = ($def[4])((array)($a['args'] ?? []), $u); } catch (AgentError $e) { $out = 'LỖI: ' . $e->getMessage(); }
                if ($a['tool'] === 'open_page' && is_array($out) && !empty($out['link'])) { $open[] = $out; continue; }
                $res[] = ['cong_cu' => $a['tool'], 'nhan' => $def[0], 'ket_qua' => $out];
            }
            if ($open && !$res && !$writes) { // Chỉ mở trang: trả lời luôn và tự chuyển trang
                $new[] = insert('ai_agent_msgs', ['user_id' => $uid, 'role' => 'assistant', 'body' => $say !== '' ? $say : 'Mình mở trang **' . $open[0]['ten'] . '** cho bạn nhé.', 'actions' => json_encode(['links' => array_column($open, 'link'), 'names' => array_column($open, 'ten'), 'go' => 1], JSON_UNESCAPED_UNICODE), 'status' => 'none']);
                break;
            }
            foreach ($open as $o) $res[] = ['cong_cu' => 'open_page', 'nhan' => 'Mở trang', 'ket_qua' => $o];
            $new[] = insert('ai_agent_msgs', ['user_id' => $uid, 'role' => 'tool', 'body' => json_encode($res, JSON_UNESCAPED_UNICODE), 'actions' => json_encode(array_column($res, 'nhan'), JSON_UNESCAPED_UNICODE)]);
            if (!$writes) continue; // hỏi lại mô hình với kết quả
        }
        $prepared = [];
        foreach ($writes as $a) {
            $def = agent_tools()[$a['tool']];
            try { [$params, $head, $detail] = ($def[4]['prep'])((array)($a['args'] ?? []), $u); $prepared[] = ['tool' => $a['tool'], 'label' => $def[0], 'p' => $params, 'head' => $head, 'detail' => $detail, 'danger' => !empty($def[4]['danger'])]; }
            catch (AgentError $e) { $errs[] = $e->getMessage(); }
        }
        if ($errs) $say .= ($say !== '' ? "\n\n" : '') . '⚠️ ' . implode("\n\n⚠️ ", $errs);
        if ($say === '' && !$prepared) $say = 'Mình chưa hiểu ý bạn, bạn nói rõ hơn giúp mình nhé.';
        $new[] = insert('ai_agent_msgs', ['user_id' => $uid, 'role' => 'assistant', 'body' => $say ?: 'Bạn xác nhận giúp mình nhé:', 'actions' => $prepared ? json_encode($prepared, JSON_UNESCAPED_UNICODE) : null, 'status' => $prepared ? 'pending' : 'none']);
        break;
    }
    return $new;
}

/** Người dùng bấm "Làm luôn" */
function agent_confirm(array $u, int $msgId): array
{
    $m = row("SELECT * FROM ai_agent_msgs WHERE id = ? AND user_id = ? AND role = 'assistant'", [$msgId, $u['id']]);
    if (!$m || $m['status'] !== 'pending') throw new AgentError('Thao tác này đã được xử lý rồi.');
    if (!q("UPDATE ai_agent_msgs SET status = 'done' WHERE id = ? AND status = 'pending'", [$msgId])->rowCount()) throw new AgentError('Thao tác này đã được xử lý rồi.');
    $lines = []; $links = [];
    foreach ((array)json_decode((string)$m['actions'], true) as $a) {
        if (!agent_tool_allowed($a['tool'], $u)) continue;
        try { [$msg, $link] = (agent_tools()[$a['tool']][4]['run'])($a['p'], $u); $lines[] = '✅ ' . $msg; if ($link) $links[] = $link; }
        catch (Throwable $e) { if (!($e instanceof RuntimeException)) log_error($e); $lines[] = '❌ ' . $a['label'] . ': ' . $e->getMessage(); }
    }
    $id = insert('ai_agent_msgs', ['user_id' => $u['id'], 'role' => 'assistant', 'body' => implode("\n", $lines), 'actions' => $links ? json_encode(['links' => $links]) : null]);
    return [$id];
}

/** Hiển thị một tin trong khung trợ lý */
function agent_msg_html(array $m): string
{
    if ($m['role'] === 'user') return '<div class="tl-msg me"><div class="tl-bubble">' . nl2br(e($m['body'])) . '</div></div>';
    if ($m['role'] === 'tool') {
        $labels = (array)json_decode((string)$m['actions'], true);
        return '<div class="ag-tool">' . icon('search') . 'Đã xem: ' . e(implode(', ', $labels)) . '</div>';
    }
    $acts = $m['actions'] ? json_decode((string)$m['actions'], true) : null;
    $h = '<div class="tl-msg ai" data-ag-msg="' . (int)$m['id'] . '"><span class="ai-orb sm">' . icon('sparkle') . '</span><div class="tl-bubble">' . ai_render($m['body']);
    if (is_array($acts) && isset($acts['links'])) foreach ($acts['links'] as $i => $lk) $h .= '<a class="adv-course" href="' . e($lk) . '"' . (!empty($acts['go']) && !$i ? ' data-ag-go' : '') . '>' . icon('arrow-right') . (isset($acts['names'][$i]) ? 'Mở: ' . e($acts['names'][$i]) : 'Mở trang') . '</a>';
    if (is_array($acts) && !isset($acts['links']) && $acts) {
        $h .= '<div class="ag-card ' . e($m['status']) . '">';
        foreach ($acts as $a) $h .= '<div class="ag-act"><div class="ag-act-h">' . ai_render($a['head']) . '</div>' . ($a['detail'] !== '' ? '<div class="ag-act-d">' . ai_render($a['detail']) . '</div>' : '') . '</div>';
        $danger = (bool)array_filter($acts, fn($a) => !empty($a['danger']));
        if ($m['status'] === 'pending' && $danger) $h .= '<div class="row ag-btns"><button type="button" class="btn btn-red btn-sm" data-ag-yes="' . (int)$m['id'] . '" data-ag-danger="Bạn CHẮC CHẮN muốn xóa? Dữ liệu bị xóa vĩnh viễn, không khôi phục được.">' . icon('trash') . 'Xóa</button><button type="button" class="btn btn-ghost btn-sm" data-ag-no="' . (int)$m['id'] . '">Hủy</button></div>';
        elseif ($m['status'] === 'pending') $h .= '<div class="row ag-btns"><button type="button" class="btn btn-primary btn-sm" data-ag-yes="' . (int)$m['id'] . '">' . icon('check') . 'Làm luôn</button><button type="button" class="btn btn-ghost btn-sm" data-ag-no="' . (int)$m['id'] . '">Hủy</button></div>';
        else $h .= '<div class="small muted ag-st">' . ($m['status'] === 'done' ? icon('check-circle') . 'Đã làm' : 'Đã hủy') . '</div>';
        $h .= '</div>';
    }
    return $h . '</div></div>';
}
