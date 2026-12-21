<?php
/**
 * Gói học liệu soạn sẵn (database/content/*.json): mỗi tệp là một khóa học hoàn chỉnh
 * (chương, bài giảng video YouTube + ghi chú, bài kiểm tra cuối chương). Tự nạp một lần khi có tệp mới;
 * sau đó giáo viên chỉnh sửa thoải mái trong trình soạn khóa học.
 */
declare(strict_types=1);

function packs_dir(): string { return ROOT . '/database/content'; }

/** Gọi mỗi lần tải trang: chỉ làm việc khi danh sách tệp gói thay đổi */
function packs_check(): void
{
    $files = glob(packs_dir() . '/*.json') ?: [];
    $patches = glob(packs_dir() . '/patches/*.json') ?: [];
    if (!$files && !$patches) return;
    $sig = md5('v2|' . (is_uni() ? 'uni|' : '') . implode('|', array_map(fn($f) => basename($f) . ':' . filesize($f), array_merge($files, $patches))));
    if (setting('packs_sig') === $sig) return;
    $lock = @fopen(ROOT . '/storage/packs.lock', 'c');
    if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) return;
    @set_time_limit(300);
    try {
        foreach ($files as $f) {
            try { pack_install($f); } catch (Throwable $e) { log_error($e); }
            try { pack_sync($f); } catch (Throwable $e) { log_error($e); }
        }
        foreach ($patches as $f) {
            try { pack_patch($f); } catch (Throwable $e) { log_error($e); }
        }
        set_setting('packs_sig', $sig);
    } finally {
        if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    }
}

function pack_owner(): ?int
{
    return (int)(val("SELECT id FROM users WHERE role = 'admin' AND email NOT LIKE '%@demo.edtech.vn' ORDER BY id LIMIT 1")
        ?: val("SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")) ?: null;
}

/** Nạp một gói. Trả về id khóa học (đã có thì bỏ qua) */
function pack_install(string $file): ?int
{
    $slug = basename($file, '.json');
    $key = 'pack:' . $slug;
    $done = (int)setting($key);
    if ($done && val('SELECT id FROM courses WHERE id = ?', [$done])) return $done;
    $p = json_decode((string)file_get_contents($file), true);
    if (!is_array($p) || empty($p['chapters'])) return null;
    // Gói dành cho bản đại học chỉ nạp ở bản đại học, gói phổ thông chỉ nạp ở bản phổ thông (hoặc "all" cho cả hai)
    $ed = (string)($p['edition'] ?? 'school');
    if ($ed !== 'all' && ($ed === 'university') !== is_uni()) return null;
    $subName = trim((string)($p['subject'] ?? 'Toán'));
    $subject = (int)val('SELECT id FROM subjects WHERE name = ?', [$subName]) ?: null;
    if (!$subject && $subName !== '') {
        $subject = (int)insert('subjects', [
            'name' => $subName, 'color' => '#0F8B8D', 'icon' => 'sparkle',
            'sort_order' => (int)val('SELECT COALESCE(MAX(sort_order), 0) FROM subjects') + 1
        ]) ?: null;
    }
    $grade = null;
    if (isset($p['grade']) && $p['grade'] !== null && $p['grade'] !== '') {
        $isNum = is_numeric($p['grade']);
        $gname = $isNum ? ('Lớp ' . (int)$p['grade']) : (string)$p['grade'];
        $grade = (int)val('SELECT id FROM grades WHERE name = ?', [$gname]) ?: null;
        if (!$grade) {
            $num = $isNum ? (int)$p['grade'] : 13;
            $grade = (int)insert('grades', [
                'name' => $gname,
                'level' => $isNum ? ($num <= 5 ? 'tieu_hoc' : ($num <= 9 ? 'thcs' : 'thpt')) : 'dai_hoc',
                'sort_order' => $num
            ]) ?: null;
        }
    }
    $owner = pack_owner();
    $db = db();
    $db->beginTransaction();
    try {
        $cid = insert('courses', [
            'title' => mb_substr((string)$p['title'], 0, 160), 'subject_id' => $subject, 'grade_id' => $grade, 'teacher_id' => $owner,
            'description' => (string)($p['description'] ?? ''), 'status' => 'published', 'sequential' => 1, 'listed' => 1, 'price' => max(0, (int)($p['price'] ?? 0)),
            'outcomes' => implode("\n", (array)($p['outcomes'] ?? [])) ?: null, 'audience' => (string)($p['audience'] ?? '') ?: null,
            'featured' => !empty($p['featured']) ? 1 : 0,
        ] + pack_term($p));
        // Đoạn văn / bài nghe dùng chung (luyện thi chứng chỉ)
        $pmap = [];
        foreach ((array)($p['passages'] ?? []) as $k => $pa) {
            if (!is_array($pa) || empty($pa['title'])) continue;
            $pmap[$k] = insert('passages', ['owner_id' => $owner, 'subject_id' => $subject, 'grade_id' => $grade, 'title' => mb_substr((string)$pa['title'], 0, 160),
                'kind' => ($pa['kind'] ?? 'text') === 'audio' ? 'audio' : 'text', 'content' => (string)($pa['content'] ?? '') ?: null, 'audio_url' => (string)($pa['audio'] ?? '') ?: null,
                'transcript' => (string)($pa['transcript'] ?? '') ?: null, 'play_limit' => (int)($pa['play_limit'] ?? 2)]);
        }
        $ch = 0; $first = true;
        foreach ($p['chapters'] as $c) {
            $chId = insert('chapters', ['course_id' => $cid, 'title' => mb_substr((string)$c['title'], 0, 160), 'sort_order' => ++$ch]);
            $ls = 0;
            foreach ((array)($c['lessons'] ?? []) as $l) {
                if (isset($l['quiz'])) {
                    // Bài luyện tập (bài kiểm tra) nằm giữa chương
                    $lid = insert('lessons', ['chapter_id' => $chId, 'title' => mb_substr((string)$l['title'], 0, 160), 'type' => 'quiz', 'content' => (string)($l['note'] ?? pack_quiz_note(false)),
                        'status' => 'published', 'sort_order' => ++$ls]);
                    insert('lesson_quiz', ['lesson_id' => $lid, 'pass_percent' => (int)($l['pass'] ?? 60), 'time_limit_min' => (int)($l['time_limit'] ?? 0), 'max_attempts' => 0,
                        'shuffle_questions' => 0, 'shuffle_options' => 0, 'show_answers' => 'always']);
                    $k = 0;
                    foreach ((array)$l['quiz'] as $q) {
                        $qid = pack_question((array)$q, $subject, $grade, $owner, $pmap, (string)$c['title']);
                        if ($qid) insert('lesson_questions', ['lesson_id' => $lid, 'question_id' => $qid, 'points' => (float)($q['points'] ?? (in_array($q['type'] ?? '', ['essay', 'speaking'], true) ? 2 : 1)), 'sort_order' => ++$k]);
                    }
                    if (!$k) q('DELETE FROM lessons WHERE id = ?', [$lid]);
                    continue;
                }
                $vid = (string)($l['video']['id'] ?? '');
                $hasVid = (bool)preg_match('/^[A-Za-z0-9_-]{11}$/', $vid);
                $content = trim((string)($l['content'] ?? ''));
                if ($hasVid && !empty($l['video']['channel'])) $content .= "\n\n---\n*Video bài giảng: " . str_replace(['*', '_'], '', (string)$l['video']['channel']) . ' (YouTube).*';
                $lid = insert('lessons', [
                    'chapter_id' => $chId, 'title' => mb_substr((string)$l['title'], 0, 160), 'type' => $hasVid ? 'video' : 'text',
                    'media_url' => $hasVid ? 'https://www.youtube.com/watch?v=' . $vid : null, 'content' => $content,
                    'duration_min' => max(0, min(300, (int)($l['minutes'] ?? 0))), 'status' => 'published', 'sort_order' => ++$ls,
                    'is_preview' => $first ? 1 : 0, 'ai_objectives' => mb_substr((string)($l['objectives'] ?? ''), 0, 2000) ?: null,
                    'lecture' => pack_lecture($l),
                ]);
                $first = false;
            }
            $qs = array_values(array_filter((array)($c['quiz'] ?? []), 'is_array'));
            if ($qs) {
                $lid = insert('lessons', ['chapter_id' => $chId, 'title' => mb_substr((string)($c['quiz_title'] ?? '') ?: 'Kiểm tra: ' . preg_replace('/^(Chương|Chủ đề)\s+[IVXLC\d]+[.:]?\s*/u', '', (string)$c['title']), 0, 160), 'type' => 'quiz',
                    'content' => pack_quiz_note(in_array('essay', array_column($qs, 'type'), true)), 'status' => 'published', 'sort_order' => ++$ls]);
                insert('lesson_quiz', ['lesson_id' => $lid, 'pass_percent' => 60, 'time_limit_min' => 0, 'max_attempts' => 0, 'shuffle_questions' => 0, 'shuffle_options' => 1, 'show_answers' => 'always']);
                $k = 0;
                foreach ($qs as $q) {
                    $in = ['type' => $q['type'] ?? 'single', 'content' => (string)($q['content'] ?? ''), 'explanation' => (string)($q['explanation'] ?? ''),
                        'difficulty' => in_array($q['difficulty'] ?? '', ['easy', 'medium', 'hard'], true) ? $q['difficulty'] : 'medium',
                        'topic' => preg_replace('/^(Chương|Chủ đề)\s+[IVXLC\d]+[.:]?\s*/u', '', (string)$c['title']), 'subject_id' => $subject, 'grade_id' => $grade,
                        'cog_level' => (string)($q['level'] ?? ''), 'hint' => (string)($q['hint'] ?? '')];
                    $a = $q['answer'] ?? null;
                    if (in_array($in['type'], ['single', 'multiple'], true)) { $in['options'] = (array)($q['options'] ?? []); $in['correct'] = array_map('intval', (array)$a); }
                    elseif ($in['type'] === 'truefalse') $in['tf'] = ($a === true || $a === 1 || $a === '1' || $a === 'true') ? '0' : '1'; // 0 = Đúng
                    elseif ($in['type'] === 'short') $in['accepted'] = implode("\n", array_map('strval', (array)$a));
                    else { $in['type'] = 'essay'; $in['rubric'] = (string)$a; }
                    [$data, $err] = question_from_input($in);
                    if ($err) continue;
                    $qid = insert('questions', $data + ['owner_id' => $owner] + pack_cog_extra($q, $data));
                    insert('lesson_questions', ['lesson_id' => $lid, 'question_id' => $qid, 'points' => $data['type'] === 'essay' ? 2 : 1, 'sort_order' => ++$k]);
                }
                if (!$k) { q('DELETE FROM lessons WHERE id = ?', [$lid]); }
            }
        }
        // Đề kèm theo: kho đề của khóa (thường xuyên, giữa kì, cuối kì, đề thi) hoặc đề thi thử luyện chứng chỉ
        foreach ((array)($p['exams'] ?? []) as $ex) pack_exam((array)$ex, $cid, $subject, $grade, $owner, $pmap);
        // Lớp học kèm theo (vd. lớp học phần đại học): tạo lớp với mã lớp cố định để nhập danh sách sinh viên theo mã lớp
        if (!empty($p['class']['name'])) {
            $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)($p['class']['code'] ?? '')));
            if ($code === '' || strlen($code) > 10 || val('SELECT 1 FROM classes WHERE join_code = ?', [$code])) $code = unique_code('classes', 'join_code', 6);
            $clsId = insert('classes', ['name' => mb_substr((string)$p['class']['name'], 0, 120), 'subject_id' => $subject, 'grade_id' => $grade, 'teacher_id' => $owner,
                'join_code' => $code, 'description' => mb_substr((string)($p['class']['description'] ?? ''), 0, 500) ?: null]);
            insert('class_courses', ['class_id' => $clsId, 'course_id' => $cid]);
        }
        // Bài kiểm tra đầu vào kèm theo: xếp mức Giỏi / Khá / Trung bình / Yếu theo chủ đề
        if (!empty($p['placement']['questions'])) {
            $pl = $p['placement'];
            $tid = insert('placement_tests', ['title' => mb_substr((string)$pl['title'], 0, 160), 'subject_id' => $subject, 'grade_id' => $grade, 'description' => (string)($pl['description'] ?? '') ?: null,
                'owner_id' => $owner, 'status' => 'published', 'time_limit_min' => (int)($pl['time_limit'] ?? 30), 'draw_count' => 0, 'auto_class' => !empty($pl['auto_class']) ? 1 : 0]);
            $k = 0;
            foreach ((array)$pl['questions'] as $q) {
                $qid = pack_question((array)$q, $subject, $grade, $owner, $pmap, (string)($q['topic'] ?? 'Đầu vào'));
                if ($qid) insert('placement_questions', ['test_id' => $tid, 'question_id' => $qid, 'sort_order' => ++$k]);
            }
            // Tự tạo sẵn 4 lớp Yếu / Trung bình / Khá / Giỏi và giao khóa học cho các lớp
            if (!empty($pl['auto_class']) && $owner && function_exists('level_ensure')) level_ensure(row('SELECT * FROM placement_tests WHERE id = ?', [$tid]));
        }
        set_setting($key, (string)$cid);
        if (!empty($p['rev'])) set_setting('packrev:' . $slug, (string)(int)$p['rev']);
        $db->commit();
        return $cid;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

/** Tạo một đề từ gói nội dung. Có "cat" thì đưa vào kho đề của khóa học. Trả về id đề (0 nếu bỏ qua) */
function pack_exam(array $ex, int $courseId, ?int $subject, ?int $grade, ?int $owner, array $pmap = []): int
{
    if (empty($ex['questions']) || trim((string)($ex['title'] ?? '')) === '') return 0;
    $cat = (string)($ex['cat'] ?? '');
    $data = ['title' => mb_substr((string)$ex['title'], 0, 160), 'description' => (string)($ex['description'] ?? '') ?: null,
        'kind' => in_array($ex['kind'] ?? '', ['practice', 'exam'], true) ? $ex['kind'] : 'exam', 'subject_id' => $subject, 'grade_id' => $grade, 'owner_id' => $owner,
        'status' => 'published', 'audience' => 'grade', 'time_limit_min' => (int)($ex['time_limit'] ?? 0), 'draw_count' => 0, 'shuffle' => !empty($ex['shuffle']) ? 1 : 0, 'weighted' => 0,
        'max_attempts' => 0, 'show_answers' => 'submit'];
    if ($cat !== '' && function_exists('exam_cats_on') && exam_cats_on() && isset(EXAM_CATS[$cat])) $data += ['cat' => $cat, 'course_id' => $courseId, 'free' => !empty($ex['free']) ? 1 : 0];
    $eid = insert('exams', $data);
    $k = 0;
    foreach ((array)$ex['questions'] as $q) {
        $qid = pack_question((array)$q, $subject, $grade, $owner, $pmap, (string)($q['topic'] ?? $ex['title']));
        if ($qid) insert('exam_questions', ['exam_id' => $eid, 'question_id' => $qid, 'sort_order' => ++$k]);
    }
    if (!$k) { q('DELETE FROM exams WHERE id = ?', [$eid]); return 0; }
    return $eid;
}

/**
 * Cập nhật khóa đã nạp lên bản gói mới hơn ("rev" trong tệp gói), KHÔNG xóa gì và giữ nguyên tiến độ học của học sinh:
 * - bài đọc trùng tên (hoặc tên cũ trong "was") được cập nhật nội dung tại chỗ, bài mới được thêm vào đúng vị trí;
 * - bài luyện tập giữa chương và bài kiểm tra cuối chương chỉ được thêm câu hỏi còn thiếu;
 * - bài giáo viên tự thêm được giữ lại, xếp sau các bài của gói (trước bài kiểm tra cuối chương).
 */
function pack_sync(string $file): void
{
    $slug = basename($file, '.json');
    $cid = (int)setting('pack:' . $slug);
    if (!$cid) return;
    $p = json_decode((string)file_get_contents($file), true);
    $rev = (int)($p['rev'] ?? 0);
    if (!$rev || !is_array($p) || empty($p['chapters']) || (int)setting('packrev:' . $slug) >= $rev) return;
    $ed = (string)($p['edition'] ?? 'school');
    if ($ed !== 'all' && ($ed === 'university') !== is_uni()) return;
    $co = row('SELECT id, subject_id, grade_id FROM courses WHERE id = ?', [$cid]);
    if (!$co) return;
    $subject = $co['subject_id'] ? (int)$co['subject_id'] : null;
    $grade = $co['grade_id'] ? (int)$co['grade_id'] : null;
    $owner = pack_owner();
    $db = db();
    $db->beginTransaction();
    try {
        if (!empty($p['description'])) q('UPDATE courses SET description = ?, outcomes = COALESCE(?, outcomes) WHERE id = ?',
            [(string)$p['description'], implode("\n", (array)($p['outcomes'] ?? [])) ?: null, $cid]);
        $chs = rows('SELECT id, title FROM chapters WHERE course_id = ? ORDER BY sort_order, id', [$cid]);
        $usedCh = [];
        $addQs = function (int $lid, array $qs, string $topic) use ($subject, $grade, $owner): int {
            $n = 0;
            foreach ($qs as $q) {
                if (!is_array($q) || trim((string)($q['content'] ?? '')) === '') continue;
                $have = rows('SELECT qq.content FROM lesson_questions lq JOIN questions qq ON qq.id = lq.question_id WHERE lq.lesson_id = ?', [$lid]);
                $norm = fn($t) => preg_replace('/\s+/u', ' ', trim((string)$t));
                if (in_array($norm($q['content']), array_map($norm, array_column($have, 'content')), true)) continue;
                $qid = pack_question($q, $subject, $grade, $owner, [], $topic);
                if (!$qid) continue;
                $ord = (int)val('SELECT COALESCE(MAX(sort_order), 0) FROM lesson_questions WHERE lesson_id = ?', [$lid]) + 1;
                insert('lesson_questions', ['lesson_id' => $lid, 'question_id' => $qid, 'points' => (float)($q['points'] ?? 1), 'sort_order' => $ord]);
                $n++;
            }
            return $n;
        };
        foreach ($p['chapters'] as $i => $c) {
            $title = mb_substr((string)$c['title'], 0, 160);
            $topic = chapter_topic($title);
            $chId = null;
            foreach ($chs as $x) if (!isset($usedCh[$x['id']]) && $x['title'] === $title) { $chId = (int)$x['id']; break; }
            if (!$chId) foreach ($chs as $x) if (!isset($usedCh[$x['id']]) && chapter_topic($x['title']) === $topic) { $chId = (int)$x['id']; break; }
            if (!$chId) {
                $chId = insert('chapters', ['course_id' => $cid, 'title' => $title,
                    'sort_order' => (int)val('SELECT COALESCE(MAX(sort_order), 0) FROM chapters WHERE course_id = ?', [$cid]) + 1]);
            }
            $usedCh[$chId] = true;
            $ex = rows('SELECT id, title, type FROM lessons WHERE chapter_id = ? ORDER BY sort_order, id', [$chId]);
            $used = []; $order = [];
            $find = function (array $names, bool $quiz) use ($ex, &$used) {
                foreach ($names as $nm) foreach ($ex as $x)
                    if (!isset($used[$x['id']]) && $x['title'] === $nm && (($x['type'] === 'quiz') === $quiz)) return (int)$x['id'];
                return null;
            };
            foreach ((array)($c['lessons'] ?? []) as $l) {
                $lt = mb_substr((string)$l['title'], 0, 160);
                if (isset($l['quiz'])) {
                    $lid = $find([$lt], true);
                    if (!$lid) {
                        $lid = insert('lessons', ['chapter_id' => $chId, 'title' => $lt, 'type' => 'quiz', 'content' => (string)($l['note'] ?? pack_quiz_note(false)), 'status' => 'published', 'sort_order' => 999]);
                        insert('lesson_quiz', ['lesson_id' => $lid, 'pass_percent' => (int)($l['pass'] ?? 60), 'time_limit_min' => (int)($l['time_limit'] ?? 0), 'max_attempts' => 0,
                            'shuffle_questions' => 0, 'shuffle_options' => 0, 'show_answers' => 'always']);
                    }
                    $addQs($lid, (array)$l['quiz'], $topic);
                    if (!val('SELECT 1 FROM lesson_questions WHERE lesson_id = ? LIMIT 1', [$lid])) { q('DELETE FROM lessons WHERE id = ?', [$lid]); continue; }
                } else {
                    $names = array_merge([$lt], array_map(fn($w) => mb_substr((string)$w, 0, 160), (array)($l['was'] ?? [])));
                    $lid = $find($names, false);
                    $data = ['title' => $lt, 'content' => trim((string)($l['content'] ?? '')), 'duration_min' => max(0, min(300, (int)($l['minutes'] ?? 0))),
                        'ai_objectives' => mb_substr((string)($l['objectives'] ?? ''), 0, 2000) ?: null, 'lecture' => pack_lecture($l)];
                    if ($lid) {
                        q('UPDATE lessons SET title = ?, content = ?, duration_min = ?, ai_objectives = ? WHERE id = ?', [$data['title'], $data['content'], $data['duration_min'], $data['ai_objectives'], $lid]);
                        if ($data['lecture'] !== null) q('UPDATE lessons SET lecture = ? WHERE id = ?', [$data['lecture'], $lid]);
                    } else {
                        $lid = insert('lessons', $data + ['chapter_id' => $chId, 'type' => 'text', 'status' => 'published', 'sort_order' => 999, 'is_preview' => 0]);
                    }
                }
                $used[$lid] = true;
                $order[] = $lid;
            }
            // Bài kiểm tra cuối chương: bài kiểm tra cuối cùng còn lại của chương (thêm câu còn thiếu), chưa có thì tạo mới
            $qs = array_values(array_filter((array)($c['quiz'] ?? []), 'is_array'));
            $final = null;
            if ($qs) {
                foreach (array_reverse($ex) as $x) if (!isset($used[$x['id']]) && $x['type'] === 'quiz') { $final = (int)$x['id']; break; }
                if (!$final) {
                    $final = insert('lessons', ['chapter_id' => $chId, 'title' => mb_substr('Kiểm tra: ' . $topic, 0, 160), 'type' => 'quiz', 'content' => pack_quiz_note(false), 'status' => 'published', 'sort_order' => 999]);
                    insert('lesson_quiz', ['lesson_id' => $final, 'pass_percent' => 60, 'time_limit_min' => 0, 'max_attempts' => 0, 'shuffle_questions' => 0, 'shuffle_options' => 1, 'show_answers' => 'always']);
                }
                $addQs($final, $qs, $topic);
                $used[$final] = true;
            }
            // Thứ tự: bài của gói → bài giáo viên tự thêm (hoặc dọn bài cũ trùng khi clean_sync) → bài kiểm tra cuối chương
            foreach ($ex as $x) if (!isset($used[$x['id']])) {
                if (!empty($p['clean_sync'])) q('DELETE FROM lessons WHERE id = ?', [(int)$x['id']]);
                else $order[] = (int)$x['id'];
            }
            if ($final) $order[] = $final;
            foreach ($order as $k => $lid) q('UPDATE lessons SET sort_order = ? WHERE id = ?', [$k + 1, $lid]);
        }
        if (!empty($p['clean_sync'])) {
            if (!empty($p['title'])) q('UPDATE courses SET title = ? WHERE id = ?', [mb_substr((string)$p['title'], 0, 160), $cid]);
            foreach ($chs as $x) if (!isset($usedCh[$x['id']])) q('DELETE FROM chapters WHERE id = ?', [(int)$x['id']]);
            foreach (array_keys($usedCh) as $k => $chId) q('UPDATE chapters SET sort_order = ? WHERE id = ?', [$k + 1, $chId]);
        }
        // Kho đề: thêm đề còn thiếu (so theo tên đề trong khóa), không đụng đề đã có và bài làm của học sinh
        if (!empty($p['exams']) && function_exists('exam_cats_on') && exam_cats_on()) {
            $have = array_flip(array_column(rows('SELECT title FROM exams WHERE course_id = ?', [$cid]), 'title'));
            foreach ((array)$p['exams'] as $ex) {
                $t = mb_substr((string)($ex['title'] ?? ''), 0, 160);
                if ($t === '' || isset($have[$t]) || empty($ex['cat'])) continue;
                pack_exam((array)$ex, $cid, $subject, $grade, $owner);
            }
        }
        // Bài kiểm tra đầu vào phân bổ học sinh (tự tạo 4 lớp Yếu / Trung bình / Khá / Giỏi nếu chưa có)
        if (!empty($p['placement']['questions'])) {
            $pl = $p['placement'];
            $ptTitle = mb_substr((string)$pl['title'], 0, 160);
            $hasPt = (int)val('SELECT id FROM placement_tests WHERE title = ? OR (subject_id = ? AND grade_id = ?) LIMIT 1', [$ptTitle, $subject, $grade]);
            if (!$hasPt) {
                $tid = insert('placement_tests', ['title' => $ptTitle, 'subject_id' => $subject, 'grade_id' => $grade, 'description' => (string)($pl['description'] ?? '') ?: null,
                    'owner_id' => $owner, 'status' => 'published', 'time_limit_min' => (int)($pl['time_limit'] ?? 30), 'draw_count' => 0, 'auto_class' => !empty($pl['auto_class']) ? 1 : 0]);
                $k = 0;
                foreach ((array)$pl['questions'] as $q) {
                    $qid = pack_question((array)$q, $subject, $grade, $owner, [], (string)($q['topic'] ?? 'Đầu vào'));
                    if ($qid) insert('placement_questions', ['test_id' => $tid, 'question_id' => $qid, 'sort_order' => ++$k]);
                }
                if (!empty($pl['auto_class']) && $owner && function_exists('level_ensure')) level_ensure(row('SELECT * FROM placement_tests WHERE id = ?', [$tid]));
            }
        }
        set_setting('packrev:' . $slug, (string)$rev);
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

/**
 * Bản vá cho các khóa đã nạp (chạy một lần): thêm câu hỏi (vd. tự luận) vào bài kiểm tra cuối chương.
 * Dạng tệp: {"id": "...", "packs": {"toan-01": [{"chapter": 0, "type": "essay", "content": "...", "answer": "...", "explanation": "..."}]}}
 */
function pack_patch(string $file): void
{
    $p = json_decode((string)file_get_contents($file), true);
    // Khóa 'patch2:' (bản cũ có lỗi đánh dấu đã vá khi khóa học chưa kịp nạp). Mỗi câu chỉ thêm nếu chưa có.
    if (!is_array($p) || empty($p['id']) || setting('patch2:' . $p['id']) !== '') return;
    $complete = true;
    $owner = pack_owner();
    $db = db();
    $db->beginTransaction();
    try {
        foreach ((array)($p['packs'] ?? []) as $slug => $items) {
            $cid = (int)setting('pack:' . $slug);
            if (!$cid || !($co = row('SELECT id, subject_id, grade_id FROM courses WHERE id = ?', [$cid]))) { $complete = false; continue; }
            $chs = array_column(rows('SELECT id FROM chapters WHERE course_id = ? ORDER BY sort_order, id', [$cid]), 'id');
            foreach ((array)$items as $q) {
                $chId = $chs[(int)($q['chapter'] ?? -1)] ?? null;
                if (!$chId) continue;
                $lid = (int)val("SELECT id FROM lessons WHERE chapter_id = ? AND type = 'quiz' ORDER BY sort_order DESC, id DESC LIMIT 1", [$chId]);
                if (!$lid) continue;
                $in = ['type' => in_array($q['type'] ?? 'essay', ['single', 'multiple', 'truefalse', 'short', 'essay'], true) ? ($q['type'] ?? 'essay') : 'essay',
                    'content' => (string)($q['content'] ?? ''), 'explanation' => (string)($q['explanation'] ?? ''), 'rubric' => (string)($q['answer'] ?? ''),
                    'difficulty' => in_array($q['difficulty'] ?? '', ['easy', 'medium', 'hard'], true) ? $q['difficulty'] : 'medium',
                    'topic' => (string)val('SELECT title FROM chapters WHERE id = ?', [$chId]), 'subject_id' => $co['subject_id'], 'grade_id' => $co['grade_id']];
                [$data, $err] = question_from_input($in);
                if ($err) continue;
                if (val('SELECT 1 FROM lesson_questions lq JOIN questions qq ON qq.id = lq.question_id WHERE lq.lesson_id = ? AND qq.content = ? LIMIT 1', [$lid, $data['content']])) continue;
                $qid = insert('questions', $data + ['owner_id' => $owner]);
                $ord = (int)val('SELECT COALESCE(MAX(sort_order), 0) FROM lesson_questions WHERE lesson_id = ?', [$lid]) + 1;
                insert('lesson_questions', ['lesson_id' => $lid, 'question_id' => $qid, 'points' => (float)($q['points'] ?? 2), 'sort_order' => $ord]);
                if ($data['type'] === 'essay') q('UPDATE lessons SET content = ? WHERE id = ?', [pack_quiz_note(true), $lid]);
            }
        }
        if ($complete) set_setting('patch2:' . $p['id'], date('Y-m-d H:i:s'));
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

/** Tạo một câu hỏi từ gói (mọi dạng, kể cả câu nói và câu thuộc đoạn văn / bài nghe). Trả về id hoặc null */
function pack_question(array $q, ?int $subject, ?int $grade, ?int $owner, array $pmap, string $defTopic): ?int
{
    $type = in_array($q['type'] ?? '', ['single', 'multiple', 'truefalse', 'short', 'essay', 'speaking', 'code'], true) ? $q['type'] : 'single';
    $in = ['type' => $type, 'content' => (string)($q['content'] ?? ''), 'explanation' => (string)($q['explanation'] ?? ''),
        'difficulty' => in_array($q['difficulty'] ?? '', ['easy', 'medium', 'hard'], true) ? $q['difficulty'] : 'medium',
        'topic' => (string)($q['topic'] ?? preg_replace('/^(Chương|Chủ đề)\s+[IVXLC\d]+[.:]?\s*/u', '', $defTopic)), 'subject_id' => $subject, 'grade_id' => $grade,
        'passage_id' => isset($q['passage']) ? ($pmap[$q['passage']] ?? null) : null,
        'cog_level' => (string)($q['level'] ?? ''), 'hint' => (string)($q['hint'] ?? '')];
    $a = $q['answer'] ?? null;
    if (in_array($type, ['single', 'multiple'], true)) { $in['options'] = (array)($q['options'] ?? []); $in['correct'] = array_map('intval', (array)$a); }
    elseif ($type === 'truefalse') $in['tf'] = ($a === true || $a === 1 || $a === '1' || $a === 'true') ? '0' : '1';
    elseif ($type === 'short') $in['accepted'] = implode("\n", array_map('strval', (array)$a));
    elseif ($type === 'code') {
        // Bài lập trình: starter, lời giải mẫu, các test {in, out, hidden, pts}
        $in['starter'] = (string)($q['starter'] ?? ''); $in['solution'] = (string)$a; $in['time_ms'] = (int)($q['time_ms'] ?? 2000);
        foreach ((array)($q['tests'] ?? []) as $t) { $in['test_in'][] = (string)($t['in'] ?? ''); $in['test_out'][] = (string)($t['out'] ?? ''); $in['test_hidden'][] = !empty($t['hidden']) ? 1 : 0; $in['test_pts'][] = (float)($t['pts'] ?? 1); }
    }
    else { $in['rubric'] = (string)$a; if ($type === 'speaking') { $in['max_sec'] = (int)($q['max_sec'] ?? 60); $in['speak_lang'] = (string)($q['lang'] ?? 'en-GB'); } }
    [$data, $err] = question_from_input($in);
    if ($err) return null;
    return insert('questions', $data + ['owner_id' => $owner] + pack_cog_extra($q, $data));
}

/** Cột phụ của câu hỏi trong gói: bài toán thực tiễn, mức nhận thức do người soạn gán (không cần AI phân loại lại) */
function pack_cog_extra(array $q, array $data): array
{
    $x = [];
    $x['real_life'] = !empty($q['real']) ? 1 : 0;
    if (!empty($data['cog_level'])) $x['cog_auto'] = 0;
    return $x;
}

/** Thời gian học của khóa trong gói: "term": {"weeks": 15} hoặc {"until": "school_year"} (hết 31/5 năm học hiện tại) */
function pack_term(array $p): array
{
    $t = $p['term'] ?? null;
    if (!is_array($t)) return [];
    if (($t['until'] ?? '') === 'school_year') {
        $y = (int)date('n') >= 6 ? (int)date('Y') + 1 : (int)date('Y');
        $end = $y . '-05-31 23:59:00';
        if (strtotime($end) - time() < 28 * 86400) $end = ($y + 1) . '-05-31 23:59:00';
    } else $end = date('Y-m-d 23:59:00', strtotime('+' . max(2, (int)($t['weeks'] ?? 15)) . ' weeks'));
    $x = ['starts_at' => date('Y-m-d 07:00:00'), 'ends_at' => $end, 'cert_on' => 1];
    if (isset($t['min_score'])) $x['cert_min_score'] = (float)$t['min_score'];
    if (isset($t['min_progress'])) $x['cert_min_progress'] = (int)$t['min_progress'];
    return $x;
}

function pack_quiz_note(bool $essay): string
{
    return $essay
        ? "Bài kiểm tra cuối chương gồm **trắc nghiệm** (chấm ngay) và **tự luận**.\n\n- Câu tự luận: em gõ bài làm, hoặc **viết ra giấy rồi chụp ảnh** gửi lên.\n- AI chấm theo hướng dẫn chấm, **khoanh chỗ sai ngay trên ảnh** và giải thích cách sửa.\n- Làm xong em xem được lời giải từng câu."
        : 'Bài kiểm tra cuối chương, chấm điểm tự động. Làm xong em xem được lời giải từng câu.';
}

/** Video bài giảng soạn sẵn của một bài trong gói nội dung (JSON) hoặc null */
function pack_lecture(array $l): ?string
{
    if (empty($l['lecture']['slides']) || !is_array($l['lecture']['slides']) || !column_exists('lessons', 'lecture')) return null;
    $out = ['slides' => array_values($l['lecture']['slides'])];
    if (isset($l['lecture']['photo'])) $out['photo'] = (string)$l['lecture']['photo'];
    if (isset($l['lecture']['theme'])) $out['theme'] = (string)$l['lecture']['theme'];
    return json_encode($out, JSON_UNESCAPED_UNICODE);
}
