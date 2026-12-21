<?php
/**
 * Luyện chủ điểm / phiên ôn luyện tự chọn (kiểu "Tạo phiên ôn luyện"):
 * học sinh chọn môn-khối, các chủ điểm, độ khó, mức độ nhận thức, số câu → hệ thống bốc câu phù hợp.
 * Nguồn câu: câu trong các khóa em đang học + câu trong các đề em đã nộp (đề cho xem đáp án ngay).
 */
declare(strict_types=1);

const DRILL_AUTO_TYPES = "'single','multiple','truefalse','short'";

/** Kho câu học sinh được luyện; mỗi phần tử có best = điểm cao nhất em từng đạt ở câu đó (null = chưa làm) */
function drill_pool(int $uid): array
{
    static $cache = [];
    if (isset($cache[$uid])) return $cache[$uid];
    $sql = 'SELECT p.id, p.subject_id, p.grade_id, p.skill_id, p.topic, p.difficulty, p.cog_level, p.type FROM (' . practice_pool_sql() . "
            UNION SELECT q.* FROM questions q JOIN exam_questions eq ON eq.question_id = q.id
                   JOIN exams ex ON ex.id = eq.exam_id AND ex.status = 'published' AND ex.show_answers = 'submit'
                  WHERE q.type IN (" . DRILL_AUTO_TYPES . ")
                    AND EXISTS (SELECT 1 FROM exam_attempts ea WHERE ea.exam_id = ex.id AND ea.user_id = ? AND ea.submitted_at IS NOT NULL)) p";
    $rows = rows($sql, [$uid, $uid, $uid]);
    $fix = 0;
    foreach ($rows as &$r) {
        if (!$r['skill_id'] && $fix < 400) { $fix++; $full = row('SELECT * FROM questions WHERE id = ?', [$r['id']]); $r['skill_id'] = $full ? skill_id_for($full) : null; }
        $r['id'] = (int)$r['id'];
        $r['skill_id'] = $r['skill_id'] ? (int)$r['skill_id'] : null;
    }
    unset($r);
    $best = [];
    foreach (rows('SELECT question_id, MAX(score) b FROM learn_events WHERE user_id = ? GROUP BY question_id', [$uid]) as $b) $best[(int)$b['question_id']] = (float)$b['b'];
    foreach ($rows as &$r) $r['best'] = $best[$r['id']] ?? null;
    unset($r);
    return $cache[$uid] = $rows;
}

function drill_scope_key($subject, $grade): string
{
    return (int)$subject . '-' . (int)$grade;
}

/** Các "chương trình" (môn + khối) em có câu để luyện: [key => [label, n, subject_id, grade_id]] */
function drill_scopes(int $uid): array
{
    $out = [];
    foreach (drill_pool($uid) as $r) {
        $k = drill_scope_key($r['subject_id'], $r['grade_id']);
        if (!isset($out[$k])) $out[$k] = ['key' => $k, 'subject_id' => (int)$r['subject_id'], 'grade_id' => (int)$r['grade_id'], 'n' => 0, 'label' => ''];
        $out[$k]['n']++;
    }
    if (!$out) return [];
    $subj = []; foreach (rows('SELECT id, name, color, icon FROM subjects') as $s) $subj[(int)$s['id']] = $s;
    $grd = []; foreach (rows('SELECT id, name FROM grades') as $g) $grd[(int)$g['id']] = $g['name'];
    foreach ($out as &$o) {
        $o['label'] = trim(($subj[$o['subject_id']]['name'] ?? 'Môn khác') . ($o['grade_id'] ? ' · ' . ($grd[$o['grade_id']] ?? '') : ''));
        $o['color'] = $subj[$o['subject_id']]['color'] ?? null; $o['icon'] = $subj[$o['subject_id']]['icon'] ?? null;
    }
    unset($o);
    uasort($out, fn($a, $b) => strcmp($a['label'], $b['label']));
    return $out;
}

/** Chuẩn hóa bộ lọc từ biểu mẫu / URL */
function drill_input(array $in): array
{
    $pick = fn($v, array $ok) => array_values(array_intersect(array_map('strval', (array)$v), $ok));
    $n = (int)($in['n'] ?? 10);
    return [
        'scope' => preg_match('/^\d+-\d+$/', (string)($in['scope'] ?? '')) ? (string)$in['scope'] : '',
        'skills' => array_values(array_unique(array_filter(array_map('intval', (array)($in['skills'] ?? []))))),
        'diff' => $pick($in['diff'] ?? [], ['easy', 'medium', 'hard']),
        'cog' => $pick($in['cog'] ?? [], ['nb', 'th', 'vd', 'vdc', 'none']),
        'fresh' => !empty($in['fresh']),
        'n' => in_array($n, [5, 10, 15, 20, 30, 40, 50], true) ? $n : 10,
        'mode' => ($in['mode'] ?? '') === 'random' ? 'random' : 'adaptive',
    ];
}

/** Câu thỏa phạm vi + chủ điểm (chưa xét độ khó / mức độ) */
function drill_base(int $uid, array $f): array
{
    $out = [];
    foreach (drill_pool($uid) as $r) {
        if ($f['scope'] !== '' && drill_scope_key($r['subject_id'], $r['grade_id']) !== $f['scope']) continue;
        if ($f['skills'] && !in_array($r['skill_id'], $f['skills'], true)) continue;
        $out[] = $r;
    }
    return $out;
}

function drill_match(array $r, array $f): bool
{
    if ($f['diff'] && !in_array($r['difficulty'], $f['diff'], true)) return false;
    if ($f['cog'] && !in_array($r['cog_level'] ?? 'none', $f['cog'], true)) return false;
    if ($f['fresh'] && $r['best'] !== null && $r['best'] >= 0.99) return false;
    return true;
}

/** Đếm cho biểu mẫu: tổng, đã đúng, sẵn sàng; số câu theo độ khó và mức độ nhận thức */
function drill_counts(int $uid, array $f): array
{
    $base = drill_base($uid, $f);
    $c = ['total' => count($base), 'right' => 0, 'done' => 0, 'ready' => 0,
          'diff' => ['easy' => 0, 'medium' => 0, 'hard' => 0], 'cog' => ['nb' => 0, 'th' => 0, 'vd' => 0, 'vdc' => 0, 'none' => 0]];
    foreach ($base as $r) {
        if ($r['best'] !== null) $c['done']++;
        if ($r['best'] !== null && $r['best'] >= 0.99) $c['right']++;
        $c['diff'][$r['difficulty']] = ($c['diff'][$r['difficulty']] ?? 0) + 1;
        $c['cog'][$r['cog_level'] ?? 'none']++;
        if (drill_match($r, $f)) $c['ready']++;
    }
    return $c;
}

/** Chủ điểm trong một phạm vi kèm số câu và mức thành thạo của em */
function drill_skills(int $uid, string $scope): array
{
    $out = [];
    foreach (drill_base($uid, ['scope' => $scope, 'skills' => []]) as $r) {
        if (!$r['skill_id']) continue;
        $s = &$out[$r['skill_id']];
        $s ??= ['id' => $r['skill_id'], 'n' => 0, 'done' => 0, 'right' => 0];
        $s['n']++;
        if ($r['best'] !== null) { $s['done']++; if ($r['best'] >= 0.99) $s['right']++; }
        unset($s);
    }
    if (!$out) return [];
    $ids = array_keys($out);
    foreach (rows('SELECT id, name FROM skills WHERE id IN (' . in_list($ids) . ')', $ids) as $s) $out[(int)$s['id']]['name'] = $s['name'];
    $m = user_mastery($uid, $ids);
    foreach ($out as $id => &$s) { $s['name'] ??= 'Chủ điểm'; $s['mastery'] = isset($m[$id]) ? (float)$m[$id]['mastery'] : null; }
    unset($s);
    uasort($out, fn($a, $b) => strcmp($a['name'], $b['name']));
    return $out;
}

/** Bốc câu cho một phiên. Thích ứng: ưu tiên câu chưa làm / làm sai, độ khó vừa sức theo từng chủ điểm. */
function drill_pick(int $uid, array $f): array
{
    $ready = array_values(array_filter(drill_base($uid, $f), fn($r) => drill_match($r, $f)));
    if (!$ready) return [];
    shuffle($ready);
    if ($f['mode'] === 'adaptive') {
        $sk = array_values(array_unique(array_filter(array_column($ready, 'skill_id'))));
        $m = $sk ? user_mastery($uid, $sk) : [];
        $rank = ['easy' => 0, 'medium' => 1, 'hard' => 2];
        foreach ($ready as &$r) {
            $target = target_difficulty(isset($m[$r['skill_id']]) ? (float)$m[$r['skill_id']]['mastery'] : null);
            $seen = $r['best'] === null ? 0 : ($r['best'] < 0.99 ? 1 : 3);
            $r['_k'] = $seen * 10 + abs($rank[$r['difficulty']] - $rank[$target]) + mt_rand(0, 9) / 10;
        }
        unset($r);
        usort($ready, fn($a, $b) => $a['_k'] <=> $b['_k']);
        $ready = array_slice($ready, 0, $f['n']);
        usort($ready, fn($a, $b) => $rank[$a['difficulty']] <=> $rank[$b['difficulty']]);
    } else {
        $ready = array_slice($ready, 0, $f['n']);
    }
    return array_map(fn($r) => (int)$r['id'], $ready);
}

/* ---------- Giao luyện chủ điểm (bài tập về nhà dạng luyện tập, chấm tự động) ---------- */

/** Cấu hình luyện tập của một bài tập: null nếu là bài tập thường */
function hw_practice_cfg(array $a): ?array
{
    $c = json_decode((string)($a['practice_cfg'] ?? ''), true);
    return is_array($c) && !empty($c['topics']) ? $c : null;
}

function hw_practice_cfg_from_input(array $in, ?int $owner = null): array
{
    $topics = array_values(array_unique(array_filter(array_map(fn($t) => mb_substr(trim((string)$t), 0, 120), (array)($in['p_topics'] ?? [])))));
    $f = drill_input(['diff' => $in['p_diff'] ?? [], 'cog' => $in['p_cog'] ?? [], 'n' => $in['p_n'] ?? 10]);
    return ['subject_id' => (int)($in['p_subject'] ?? 0) ?: null, 'grade_id' => (int)($in['p_grade'] ?? 0) ?: null, 'owner' => $owner,
            'topics' => array_slice($topics, 0, 30), 'diff' => $f['diff'], 'cog' => $f['cog'], 'n' => $f['n']];
}

/** Điều kiện "câu của giáo viên này hoặc của quản trị" (null = mọi câu) */
function hw_owner_sql(?int $owner): string
{
    return $owner ? '(q.owner_id = ' . $owner . " OR q.owner_id IN (SELECT id FROM users WHERE role = 'admin'))" : '1=1';
}

/** Câu thỏa cấu hình bài giao (lấy từ ngân hàng theo chủ đề giáo viên chọn) */
function hw_practice_pool(array $c): array
{
    if (empty($c['topics'])) return [];
    $w = ['q.type IN (' . DRILL_AUTO_TYPES . ')', 'q.topic IN (' . in_list($c['topics']) . ')', hw_owner_sql(isset($c['owner']) ? (int)$c['owner'] : null)];
    $p = $c['topics'];
    if (!empty($c['subject_id'])) { $w[] = 'q.subject_id = ?'; $p[] = $c['subject_id']; }
    if (!empty($c['grade_id'])) { $w[] = 'q.grade_id = ?'; $p[] = $c['grade_id']; }
    if ($c['diff']) { $w[] = 'q.difficulty IN (' . in_list($c['diff']) . ')'; $p = array_merge($p, $c['diff']); }
    $cog = array_values(array_diff($c['cog'], ['none']));
    if ($c['cog']) {
        $parts = [];
        if ($cog) { $parts[] = 'q.cog_level IN (' . in_list($cog) . ')'; $p = array_merge($p, $cog); }
        if (in_array('none', $c['cog'], true)) $parts[] = 'q.cog_level IS NULL';
        $w[] = '(' . implode(' OR ', $parts) . ')';
    }
    return array_map('intval', array_column(rows('SELECT q.id FROM questions q WHERE ' . implode(' AND ', $w), $p), 'id'));
}

function hw_practice_label(array $c): string
{
    $s = $c['n'] . ' câu · ' . implode(', ', array_slice($c['topics'], 0, 3)) . (count($c['topics']) > 3 ? '…' : '');
    if ($c['diff']) $s .= ' · ' . implode('/', array_map('difficulty_label', $c['diff']));
    if ($c['cog']) $s .= ' · ' . implode('/', array_map(fn($x) => $x === 'none' ? 'chưa phân loại' : cog_label($x), $c['cog']));
    return $s;
}

/** Ghi điểm bài giao luyện tập khi học sinh làm xong phiên luyện */
function hw_practice_finish(int $assignmentId, int $uid, array $res): void
{
    $a = row('SELECT * FROM assignments WHERE id = ?', [$assignmentId]);
    if (!$a || !hw_practice_cfg($a) || !$res) return;
    $right = 0.0; foreach ($res as $r) $right += (float)$r['f'];
    $score = round($right / count($res) * (float)$a['max_score'], 2);
    $txt = 'Luyện tập tự động: đúng ' . rtrim(rtrim(number_format($right, 1, ',', ''), '0'), ',') . '/' . count($res) . ' câu.';
    $sub = row('SELECT * FROM assignment_submissions WHERE assignment_id = ? AND student_id = ?', [$assignmentId, $uid]);
    $late = $a['due_at'] && strtotime($a['due_at']) < time() ? 1 : 0;
    if ($sub) {
        if ($sub['score'] !== null && (float)$sub['score'] >= $score) {
            q('UPDATE assignment_submissions SET times = times + 1 WHERE id = ?', [$sub['id']]);
            return;
        }
        q("UPDATE assignment_submissions SET text_answer = ?, status = 'graded', score = ?, submitted_at = NOW(), is_late = ?, times = times + 1, graded_at = NOW(), feedback = ? WHERE id = ?",
            [$txt, $score, $late, 'Hệ thống chấm tự động (lấy điểm cao nhất các lần làm).', $sub['id']]);
    } else {
        insert('assignment_submissions', ['assignment_id' => $assignmentId, 'student_id' => $uid, 'text_answer' => $txt, 'status' => 'graded', 'score' => $score,
            'is_late' => $late, 'graded_at' => date('Y-m-d H:i:s'), 'feedback' => 'Hệ thống chấm tự động (lấy điểm cao nhất các lần làm).']);
    }
}

/* ---------- Báo lỗi câu hỏi ---------- */

function report_reasons(): array
{
    return ['answer' => 'Đáp án sai', 'content' => 'Đề bài sai / thiếu dữ kiện', 'unclear' => 'Câu hỏi khó hiểu, hiển thị lỗi', 'other' => 'Lý do khác'];
}

/** Hộp thoại báo lỗi dùng chung (một lần mỗi trang) */
function report_dialog(): string
{
    static $done = false;
    if ($done) return '';
    $done = true;
    $opts = '';
    foreach (report_reasons() as $k => $t) $opts .= '<label class="radio-row"><input type="radio" name="reason" value="' . $k . '"' . ($k === 'answer' ? ' checked' : '') . '> ' . e($t) . '</label>';
    return '<dialog class="modal" id="qreport-dlg" aria-labelledby="qr-title"><form method="dialog" data-qreport-form>
      <div class="modal-head"><h2 id="qr-title">Báo lỗi câu hỏi</h2></div>
      <div class="modal-body form"><p class="small muted" style="margin-top:0">Giáo viên sẽ xem và sửa. Cảm ơn em đã giúp ngân hàng câu hỏi chính xác hơn!</p>
      <div class="stack" style="gap:6px">' . $opts . '</div>
      <div class="field mt-2"><label for="qr-note">Mô tả thêm (không bắt buộc)</label><textarea id="qr-note" name="note" maxlength="500" style="min-height:70px" placeholder="VD: Em nghĩ đáp án đúng phải là B vì…"></textarea></div></div>
      <div class="modal-foot"><button class="btn btn-ghost" type="button" data-qreport-cancel>Hủy</button><button class="btn btn-primary" type="button" data-qreport-send>' . icon('send') . 'Gửi báo lỗi</button></div>
    </form></dialog>';
}

/** Thanh công cụ dưới câu hỏi: gợi ý, AI dịch, báo lỗi */
function qhelp_bar(array $q, string $source, bool $allowHint = true): string
{
    $id = (int)$q['id'];
    $h = '<div class="qhelp" data-qhelp="' . $id . '" data-src="' . e($source) . '">';
    if ($allowHint) {
        if (trim((string)($q['hint'] ?? '')) !== '') $h .= '<button type="button" class="btn btn-sm btn-ghost" data-qh="hint">' . icon('lightbulb') . 'Gợi ý</button>';
        elseif (ai_ready()) $h .= '<button type="button" class="btn btn-sm btn-ghost" data-qh="aihint">' . icon('sparkle') . 'AI gợi ý</button>';
    }
    if (ai_ready() && qhelp_is_foreign($q)) $h .= '<button type="button" class="btn btn-sm btn-ghost" data-qh="translate">' . icon('languages') . 'Dịch</button>';
    $h .= '<button type="button" class="btn btn-sm btn-ghost" data-qh="report">' . icon('message') . '<span class="hide-sm">Báo lỗi</span></button>';
    $h .= '<div class="qhelp-out" hidden></div></div>';
    return $h . report_dialog();
}

/** Câu hỏi viết bằng tiếng nước ngoài (chủ yếu chữ Latin không dấu) → cho phép dịch */
function qhelp_is_foreign(array $q): bool
{
    $t = strip_tags((string)$q['content'] . ' ' . implode(' ', array_map('strval', q_options($q))));
    $t = preg_replace('/\$[^$]*\$|\[\[[^\]]*\]\]|https?:\S+/u', ' ', $t) ?? '';
    $letters = preg_match_all('/\p{L}/u', $t);
    if ($letters < 12) return false;
    $vn = preg_match_all('/[àáảãạăằắẳẵặâầấẩẫậèéẻẽẹêềếểễệìíỉĩịòóỏõọôồốổỗộơờớởỡợùúủũụưừứửữựỳýỷỹỵđ]/iu', $t);
    return $vn / $letters < 0.02;
}

/* ---------- Tiến độ học tập ---------- */

/** Số câu đã làm / đúng / sai theo chủ điểm: [skill_id => [n, r, w]] */
function skill_answer_stats(int $uid): array
{
    $out = [];
    foreach (rows('SELECT skill_id, COUNT(*) n, SUM(score >= 0.99) r, SUM(score < 0.5) w FROM learn_events WHERE user_id = ? AND skill_id IS NOT NULL GROUP BY skill_id', [$uid]) as $r)
        $out[(int)$r['skill_id']] = ['n' => (int)$r['n'], 'r' => (int)$r['r'], 'w' => (int)$r['w']];
    return $out;
}

/** Mức thành thạo tại một thời điểm trong quá khứ (tính lại từ lịch sử trả lời, cùng công thức với mastery_record) */
function mastery_at(int $uid, string $before): array
{
    $m = []; $n = [];
    $ev = rows('SELECT le.skill_id, le.score, q.difficulty FROM learn_events le LEFT JOIN questions q ON q.id = le.question_id
                 WHERE le.user_id = ? AND le.skill_id IS NOT NULL AND le.created_at < ? ORDER BY le.id', [$uid, $before]);
    foreach ($ev as $e) {
        $sid = (int)$e['skill_id']; $f = (float)$e['score'];
        $cur = $m[$sid] ?? MASTERY_PRIOR; $c = $n[$sid] ?? 0;
        $k = max(0.15, 0.45 / (1 + 0.3 * $c));
        $d = (string)($e['difficulty'] ?? 'medium');
        $w = $f >= 0.5 ? (['easy' => 0.8, 'hard' => 1.25][$d] ?? 1.0) : (['easy' => 1.25, 'hard' => 0.8][$d] ?? 1.0);
        $m[$sid] = max(0.02, min(0.99, $cur + $k * $w * ($f - $cur)));
        $n[$sid] = $c + 1;
    }
    return $m;
}

/** Chủ điểm tiến bộ nhiều nhất trong 30 ngày: [[skill_id, name, before, now, delta]] */
function skills_progress(int $uid, int $limit = 6): array
{
    $now = user_mastery($uid);
    if (!$now) return [];
    $past = mastery_at($uid, date('Y-m-d H:i:s', strtotime('-30 days')));
    $out = [];
    foreach ($now as $sid => $r) {
        $b = $past[$sid] ?? null;
        $cur = (float)$r['mastery'];
        $delta = $cur - ($b ?? MASTERY_PRIOR);
        if ($delta < 0.02) continue;
        $out[] = ['skill_id' => $sid, 'name' => $r['name'], 'before' => $b, 'now' => $cur, 'delta' => $delta];
    }
    usort($out, fn($a, $b) => $b['delta'] <=> $a['delta']);
    return array_slice($out, 0, $limit);
}

/** Số câu đã làm mỗi ngày trong N ngày gần nhất: ['Y-m-d' => [n, r]] */
function daily_answers(int $uid, int $days = 30): array
{
    $out = [];
    for ($i = $days - 1; $i >= 0; $i--) $out[date('Y-m-d', strtotime("-$i days"))] = ['n' => 0, 'r' => 0];
    foreach (rows('SELECT DATE(created_at) d, COUNT(*) n, SUM(score >= 0.99) r FROM learn_events WHERE user_id = ? AND created_at >= CURDATE() - INTERVAL ? DAY GROUP BY DATE(created_at)', [$uid, $days - 1]) as $r)
        if (isset($out[$r['d']])) $out[$r['d']] = ['n' => (int)$r['n'], 'r' => (int)$r['r']];
    return $out;
}

/** Hoạt động làm bài 7 ngày gần nhất (đề, bài kiểm tra trong khóa, luyện tập theo ngày) */
function recent_activity(int $uid, int $days = 7): array
{
    $from = date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));
    $out = [];
    foreach (rows("SELECT ea.id, ea.exam_id, ea.submitted_at t, ea.score, ea.max_score, ea.percent, e.title FROM exam_attempts ea JOIN exams e ON e.id = ea.exam_id
                    WHERE ea.user_id = ? AND ea.submitted_at >= ? ORDER BY ea.submitted_at DESC LIMIT 30", [$uid, $from]) as $r)
        $out[] = ['kind' => 'Đề thi', 'icon' => 'clipboard', 'title' => $r['title'], 't' => $r['t'], 'score' => score10($r['percent']), 'url' => url('exam', ['attempt' => $r['id']])];
    foreach (rows("SELECT qa.id, qa.lesson_id, qa.submitted_at t, qa.percent, l.title FROM quiz_attempts qa JOIN lessons l ON l.id = qa.lesson_id
                    WHERE qa.user_id = ? AND qa.submitted_at >= ? ORDER BY qa.submitted_at DESC LIMIT 30", [$uid, $from]) as $r)
        $out[] = ['kind' => 'Bài kiểm tra', 'icon' => 'quiz', 'title' => $r['title'], 't' => $r['t'], 'score' => score10($r['percent']), 'url' => url('quiz', ['id' => $r['lesson_id']])];
    foreach (rows("SELECT DATE(created_at) d, MAX(created_at) t, COUNT(*) n, SUM(score >= 0.99) r FROM learn_events WHERE user_id = ? AND source = 'practice' AND created_at >= ? GROUP BY DATE(created_at)", [$uid, $from]) as $r)
        $out[] = ['kind' => 'Luyện tập', 'icon' => 'refresh', 'title' => 'Luyện tập ' . (int)$r['n'] . ' câu', 't' => $r['t'], 'score' => (int)$r['r'] . '/' . (int)$r['n'] . ' đúng', 'url' => url('practice', ['build' => 1])];
    usort($out, fn($a, $b) => strcmp($b['t'], $a['t']));
    return $out;
}

/** Mục tiêu mỗi ngày (số câu), số câu hôm nay, 7 ngày trong tuần, chuỗi dài nhất, tổng thời gian học (phút) */
function study_goal(int $uid): array
{
    $goal = max(1, (int)(setting('daily_goal') ?: 5));
    $today = (int)val('SELECT COUNT(*) FROM learn_events WHERE user_id = ? AND created_at >= CURDATE()', [$uid]);
    $mon = date('Y-m-d', strtotime('monday this week'));
    $days = array_flip(array_column(rows('SELECT day FROM study_days WHERE user_id = ? AND day >= ?', [$uid, $mon]), 'day'));
    $week = [];
    foreach (['T2', 'T3', 'T4', 'T5', 'T6', 'T7', 'CN'] as $i => $lbl) { $d = date('Y-m-d', strtotime("$mon +$i days")); $week[] = ['label' => $lbl, 'on' => isset($days[$d]), 'today' => $d === date('Y-m-d')]; }
    $all = array_column(rows('SELECT day FROM study_days WHERE user_id = ? ORDER BY day', [$uid]), 'day');
    $best = 0; $run = 0; $prev = null;
    foreach ($all as $d) { $run = ($prev && strtotime($d) - strtotime($prev) === 86400) ? $run + 1 : 1; $best = max($best, $run); $prev = $d; }
    $sec = (int)val('SELECT COALESCE(SUM(seconds), 0) FROM lesson_progress WHERE user_id = ?', [$uid])
         + (int)val('SELECT COALESCE(SUM(LEAST(TIMESTAMPDIFF(SECOND, started_at, submitted_at), 10800)), 0) FROM quiz_attempts WHERE user_id = ? AND submitted_at IS NOT NULL', [$uid])
         + (int)val('SELECT COALESCE(SUM(LEAST(duration_sec, 10800)), 0) FROM exam_attempts WHERE user_id = ? AND submitted_at IS NOT NULL', [$uid]);
    $q30 = (int)val('SELECT COUNT(*) FROM learn_events WHERE user_id = ? AND created_at >= CURDATE() - INTERVAL 29 DAY', [$uid]);
    return ['goal' => $goal, 'today' => $today, 'week' => $week, 'best' => $best, 'minutes' => (int)round($sec / 60), 'q30' => $q30];
}
