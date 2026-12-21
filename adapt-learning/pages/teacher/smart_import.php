<?php
/**
 * Nhập đề thông minh: thả tệp Word / PDF / ảnh chụp đề → hệ thống tự tách câu hỏi, phương án, đáp án
 * → giáo viên duyệt nhanh (bấm chọn đáp án đúng, AI giải giúp câu thiếu) → lưu ngân hàng + tạo bài kiểm tra / đề cho lớp.
 */
$u = require_role('teacher', 'admin');
$isAdmin = $u['role'] === 'admin';
$self = url('t_smartimport');

/** Chuẩn hóa một câu trong bản nháp */
function si_item(array $it, int $i): array
{
    $type = in_array($it['type'] ?? '', ['single', 'multiple', 'truefalse', 'short', 'essay'], true) ? $it['type'] : 'single';
    $o = [
        'id' => (string)($it['id'] ?? ('q' . $i . bin2hex(random_bytes(3)))),
        'no' => (int)($it['no'] ?? $i + 1),
        'section' => (string)($it['section'] ?? ['single' => 'mc', 'multiple' => 'mc', 'truefalse' => 'tf', 'short' => 'short', 'essay' => 'essay'][$type]),
        'type' => $type,
        'content' => trim((string)($it['content'] ?? '')),
        'options' => array_values(array_map('strval', (array)($it['options'] ?? []))),
        'correct' => array_values(array_map('intval', (array)($it['correct'] ?? []))),
        'tf' => isset($it['tf']) && $it['tf'] !== null && $it['tf'] !== '' ? (int)$it['tf'] : null,
        'accepted' => array_values(array_filter(array_map('strval', (array)($it['accepted'] ?? [])), fn($x) => trim($x) !== '')),
        'rubric' => (string)($it['rubric'] ?? ''),
        'explanation' => (string)($it['explanation'] ?? ''),
        'difficulty' => in_array($it['difficulty'] ?? '', ['easy', 'medium', 'hard'], true) ? $it['difficulty'] : '',
        'points' => max(0, min(100, (float)($it['points'] ?? 1))) ?: 1,
        'source' => in_array($it['source'] ?? '', ['doc', 'key', 'ai', 'none', 'teacher'], true) ? $it['source'] : 'none',
        'conf' => (string)($it['conf'] ?? ''),
        'skip' => !empty($it['skip']),
        'part' => (string)($it['part'] ?? ''),
    ];
    return exam_item_warn($o) + ['warn' => ''];
}

function si_draft(int $id, array $u): ?array
{
    $d = row('SELECT * FROM qimport_drafts WHERE id = ?', [$id]);
    if (!$d || ((int)$d['user_id'] !== (int)$u['id'] && $u['role'] !== 'admin')) return null;
    $d['items'] = json_decode((string)$d['data'], true) ?: [];
    $d['meta'] = json_decode((string)$d['meta'], true) ?: [];
    return $d;
}

/** Khóa học / chương / lớp giáo viên được dùng */
function si_targets(array $u): array
{
    $own = $u['role'] === 'admin' ? '1=1' : 'co.teacher_id = ' . (int)$u['id'];
    $courses = rows("SELECT co.id, co.title FROM courses co WHERE $own ORDER BY co.id DESC LIMIT 200");
    $chapters = $courses ? rows('SELECT id, course_id, title FROM chapters WHERE course_id IN (' . in_list(array_column($courses, 'id')) . ') ORDER BY course_id, sort_order, id', array_column($courses, 'id')) : [];
    $classes = rows('SELECT id, name FROM classes WHERE ' . ($u['role'] === 'admin' ? '1=1' : 'teacher_id = ' . (int)$u['id']) . ' ORDER BY name LIMIT 200');
    return [$courses, $chapters, $classes];
}

if (is_post()) {
    verify_csrf();
    $act = input('action');

    /* ---------- 1. Đọc đề ---------- */
    if ($act === 'parse') {
        @set_time_limit(300);
        $meta = ['subject_id' => input_int('subject_id') ?: null, 'grade_id' => input_int('grade_id') ?: null, 'topic' => mb_substr(input('topic'), 0, 120), 'difficulty' => in_array(input('difficulty'), ['easy', 'medium', 'hard'], true) ? input('difficulty') : 'medium',
                 'course_id' => input_int('course_id') ?: null, 'chapter_id' => input_int('chapter_id') ?: null, 'class_id' => input_int('class_id') ?: null];
        $useAi = input('use_ai') === '1';
        $notes = [];
        $items = []; $title = '';
        try {
            $files = [];
            foreach ((array)($_FILES['files']['name'] ?? []) as $k => $n) if ($n !== '') $files[] = ['name' => $n, 'tmp' => $_FILES['files']['tmp_name'][$k], 'error' => $_FILES['files']['error'][$k], 'size' => $_FILES['files']['size'][$k]];
            $text = trim((string)($_POST['text'] ?? ''));
            if (!$files && $text === '') throw new RuntimeException('Hãy chọn tệp đề (Word, PDF, ảnh chụp) hoặc dán nội dung đề.');
            if ($files) {
                $docx = []; $media = [];
                foreach ($files as $f) {
                    if ($f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException($f['error'] === UPLOAD_ERR_INI_SIZE ? 'Tệp "' . $f['name'] . '" lớn hơn mức máy chủ cho phép.' : 'Tải tệp "' . $f['name'] . '" không thành công.');
                    if ($f['size'] > 25 * 1024 * 1024) throw new RuntimeException('Tệp "' . $f['name'] . '" lớn hơn 25 MB.');
                    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
                    if ($ext === 'doc') throw new RuntimeException('Tệp .doc (Word đời cũ) chưa đọc được. Mở bằng Word → Tệp → Lưu thành → chọn "Word (.docx)" hoặc "PDF" rồi tải lại nhé.');
                    if ($ext === 'docx') $docx[] = $f;
                    elseif (in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'heic'], true)) {
                        $mime = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'heic' => 'image/heic'][$ext];
                        if ($ext !== 'pdf' && $ext !== 'heic' && !@getimagesize($f['tmp'])) throw new RuntimeException('Tệp "' . $f['name'] . '" không phải ảnh hợp lệ.');
                        $media[] = ['mime' => $mime, 'path' => $f['tmp']];
                    } else throw new RuntimeException('Chưa hỗ trợ tệp "' . $f['name'] . '". Dùng Word (.docx), PDF hoặc ảnh (.jpg, .png).');
                }
                if ($docx && $media) throw new RuntimeException('Mỗi lần chỉ nhập một loại: hoặc tệp Word, hoặc PDF / ảnh chụp.');
                if (count($docx) > 1) throw new RuntimeException('Mỗi lần nhập một tệp Word thôi nhé.');
                if (count($media) > 10) throw new RuntimeException('Tối đa 10 ảnh / tệp PDF mỗi lần.');
                $title = $docx ? pathinfo($docx[0]['name'], PATHINFO_FILENAME) : pathinfo($files[0]['name'], PATHINFO_FILENAME);
                if ($docx) {
                    $d = docx_extract($docx[0]['tmp']);
                    $items = exam_parse_lines($d['lines']);
                    if ($d['mathtype']) $notes[] = 'Đề có ' . $d['mathtype'] . ' công thức MathType — loại này Word lưu dưới dạng ảnh nên hệ thống không đọc được chữ. Cách nhanh nhất: trong Word chọn Tệp → Lưu thành → PDF, rồi tải tệp PDF lên và bật "Nhờ AI đọc đề".';
                    $weak = !$items || count(array_filter($items, fn($x) => $x['warn'] !== '')) > count($items) * 0.6;
                    if (($useAi || ($weak && ai_ready())) && ai_ready()) {
                        $flat = implode("\n", array_map(fn($l) => str_replace([DX_MARK_ON, DX_MARK_OFF, DX_BOLD_ON, DX_BOLD_OFF], ['[[', ']]', '', ''], $l), $d['lines']));
                        $ai = exam_ai_extract([], $u, input('hint'), $flat);
                        if (count($ai['items']) >= max(1, count($items))) { $items = $ai['items']; $notes[] = 'AI đã sắp xếp lại đề vì tệp không theo mẫu chuẩn — hãy kiểm tra kỹ từng câu.'; $title = $ai['title'] ?: $title; }
                    }
                } else {
                    if (!ai_ready()) throw new RuntimeException('Đọc PDF / ảnh chụp cần bật AI (Quản trị → Cài đặt AI). Tệp Word (.docx) thì không cần AI.');
                    $ai = exam_ai_extract($media, $u, input('hint'));
                    $items = $ai['items'];
                    $title = $ai['title'] ?: $title;
                    $notes[] = 'Đề được AI đọc từ ' . (count($media) > 1 ? count($media) . ' trang' : 'tệp') . '. Hình vẽ trong đề (nếu có) được ghi là [Hình vẽ] — bấm "Ảnh" ở câu đó để chèn hình.';
                }
            } else {
                $lines = preg_split('/\r?\n/', $text);
                $items = exam_parse_lines($lines);
                $title = 'Đề dán ' . date('d/m H:i');
                if ((!$items || $useAi) && ai_ready()) { $ai = exam_ai_extract([], $u, input('hint'), $text); if ($ai['items']) { $items = $ai['items']; $title = $ai['title'] ?: $title; } }
            }
            if (!$items) throw new RuntimeException('Chưa nhận ra câu hỏi nào. Mỗi câu nên bắt đầu bằng "Câu 1", "Câu 2"… và các phương án "A. B. C. D." — xem tệp Word mẫu nhé.');
            $items = array_map('si_item', $items, array_keys($items));
            $meta['notes'] = $notes;
            $id = insert('qimport_drafts', ['user_id' => $u['id'], 'name' => mb_substr(input('name') ?: $title ?: 'Đề mới', 0, 200), 'meta' => json_encode($meta, JSON_UNESCAPED_UNICODE), 'data' => json_encode($items, JSON_UNESCAPED_UNICODE)]);
            q('DELETE FROM qimport_drafts WHERE user_id = ? AND updated_at < NOW() - INTERVAL 30 DAY', [$u['id']]);
            redirect(url('t_smartimport', ['draft' => $id]));
        } catch (Throwable $ex) {
            if (!($ex instanceof RuntimeException)) log_error($ex);
            flash('error', $ex instanceof RuntimeException ? $ex->getMessage() : 'Không đọc được tệp đề. Hãy thử lưu lại tệp bằng Word (.docx) hoặc PDF rồi tải lại.');
            redirect(url('t_smartimport', array_filter(['course' => $meta['course_id'], 'chapter' => $meta['chapter_id'], 'class' => $meta['class_id']])));
        }
    }

    $d = si_draft(input_int('draft'), $u);
    if (!$d) json_out(['ok' => false, 'error' => 'Không tìm thấy bản nháp.'], 404);
    $incoming = json_decode((string)($_POST['items'] ?? ''), true);
    $items = is_array($incoming) ? array_map('si_item', $incoming, array_keys($incoming)) : array_map('si_item', $d['items'], array_keys($d['items']));

    /* ---------- 2. Lưu nháp tự động ---------- */
    if ($act === 'save') {
        $meta = array_merge($d['meta'], array_intersect_key((array)json_decode((string)($_POST['meta'] ?? '{}'), true), array_flip(['subject_id', 'grade_id', 'topic', 'difficulty', 'dest', 'course_id', 'chapter_id', 'class_ids', 'title', 'minutes', 'exam_minutes', 'attempts', 'publish', 'shuffle', 'kind', 'close_at', 'pass'])));
        update('qimport_drafts', ['data' => json_encode($items, JSON_UNESCAPED_UNICODE), 'meta' => json_encode($meta, JSON_UNESCAPED_UNICODE), 'name' => mb_substr(trim(input('name')) ?: $d['name'], 0, 200)], 'id = ?', [$d['id']]);
        json_out(['ok' => true]);
    }

    /* ---------- 3. AI giải giúp các câu chưa có đáp án ---------- */
    if ($act === 'solve') {
        if (!ai_ready()) json_out(['ok' => false, 'error' => 'Chưa bật AI.']);
        @set_time_limit(240);
        $want = array_filter($items, fn($it) => !$it['skip'] && $it['type'] !== 'essay' && $it['warn'] !== '');
        if (input('ids') !== '') { $ids = explode(',', input('ids')); $want = array_filter($items, fn($it) => in_array($it['id'], $ids, true) && $it['type'] !== 'essay'); }
        if (!$want) json_out(['ok' => true, 'items' => $items, 'solved' => 0]);
        $want = array_slice($want, 0, 40, true);
        try { $ans = exam_ai_solve($want, $u); }
        catch (Throwable $ex) { json_out(['ok' => false, 'error' => $ex instanceof RuntimeException ? $ex->getMessage() : 'AI chưa giải được, thử lại sau nhé.']); }
        $n = 0;
        foreach ($want as $i => $it) {
            if (!isset($ans[$i])) continue;
            $a = $ans[$i]['answer'] ?? null;
            if ($a === null) continue;
            $x = $items[$i];
            if (in_array($x['type'], ['single', 'multiple'], true)) $x['correct'] = array_values(array_filter(array_map('intval', (array)$a), fn($k) => $k >= 0 && $k < count($x['options'])));
            elseif ($x['type'] === 'truefalse') $x['tf'] = is_bool($a) ? (int)$a : (int)in_array(mb_strtolower((string)$a), ['1', 'true', 'đúng', 'd'], true);
            elseif ($x['type'] === 'short') $x['accepted'] = array_values(array_map('strval', (array)$a));
            if (trim((string)($ans[$i]['explanation'] ?? '')) !== '' && trim($x['explanation']) === '') $x['explanation'] = trim((string)$ans[$i]['explanation']);
            $x['source'] = 'ai'; $x['conf'] = (string)($ans[$i]['confidence'] ?? '');
            $items[$i] = si_item($x, $i); $n++;
        }
        update('qimport_drafts', ['data' => json_encode($items, JSON_UNESCAPED_UNICODE)], 'id = ?', [$d['id']]);
        json_out(['ok' => true, 'items' => $items, 'solved' => $n]);
    }

    /* ---------- 4. Lưu vào ngân hàng (+ bài kiểm tra / đề cho lớp) ---------- */
    if ($act === 'commit') {
        $m = (array)json_decode((string)($_POST['meta'] ?? '{}'), true);
        $def = ['subject_id' => (int)($m['subject_id'] ?? 0) ?: null, 'grade_id' => (int)($m['grade_id'] ?? 0) ?: null, 'topic' => mb_substr(trim((string)($m['topic'] ?? '')), 0, 120), 'difficulty' => in_array($m['difficulty'] ?? '', ['easy', 'medium', 'hard'], true) ? $m['difficulty'] : 'medium'];
        $dest = in_array($m['dest'] ?? '', ['bank', 'lesson', 'exam'], true) ? $m['dest'] : 'bank';
        $use = array_filter($items, fn($it) => !$it['skip']);
        if (!$use) json_out(['ok' => false, 'error' => 'Chưa có câu nào được chọn để lưu.']);
        $errs = [];
        $rows = [];
        foreach ($use as $i => $it) {
            if ($it['warn'] !== '') { $errs[$it['id']] = $it['warn']; continue; }
            [$data, $e] = question_from_input(exam_item_to_input($it, $def));
            if ($e) { $errs[$it['id']] = implode(' ', $e); continue; }
            $rows[$i] = $data;
        }
        if ($errs) json_out(['ok' => false, 'error' => count($errs) . ' câu chưa xong — đã tô đỏ, xem và sửa giúp nhé (hoặc bấm "Bỏ qua" ở câu đó).', 'bad' => $errs]);
        // Kiểm tra đích đến
        $chapter = null; $classIds = [];
        if ($dest === 'lesson') {
            $chapter = row('SELECT ch.*, co.teacher_id, co.title course_title FROM chapters ch JOIN courses co ON co.id = ch.course_id WHERE ch.id = ?', [(int)($m['chapter_id'] ?? 0)]);
            if (!$chapter || (!$isAdmin && (int)$chapter['teacher_id'] !== (int)$u['id'])) json_out(['ok' => false, 'error' => 'Hãy chọn khóa học và chương để đặt bài kiểm tra.']);
        }
        if ($dest === 'exam') {
            $classIds = array_values(array_filter(array_map('intval', (array)($m['class_ids'] ?? []))));
            if ($classIds) $classIds = array_column(rows('SELECT id FROM classes WHERE id IN (' . in_list($classIds) . ')' . ($isAdmin ? '' : ' AND teacher_id = ' . (int)$u['id']), $classIds), 'id');
            if (!$classIds) json_out(['ok' => false, 'error' => 'Hãy chọn ít nhất một lớp để giao đề.']);
        }
        $db = db();
        $db->beginTransaction();
        try {
            $qids = [];
            foreach ($rows as $i => $data) {
                if ($items[$i]['difficulty']) $data['difficulty'] = $items[$i]['difficulty'];
                $qids[$i] = insert('questions', $data + ['owner_id' => $u['id']]);
            }
            $title = mb_substr(trim((string)($m['title'] ?? '')) ?: $d['name'], 0, 160);
            $go = url('t_questions', ['scope' => 'mine']);
            $msg = 'Đã lưu ' . count($qids) . ' câu vào ngân hàng.';
            if ($dest === 'lesson') {
                $order = (int)val('SELECT COALESCE(MAX(sort_order), 0) FROM lessons WHERE chapter_id = ?', [$chapter['id']]) + 1;
                $lid = insert('lessons', ['chapter_id' => $chapter['id'], 'title' => $title, 'type' => 'quiz', 'content' => trim((string)($m['intro'] ?? '')) ?: 'Làm bài rồi bấm Nộp bài để xem kết quả và lời giải.', 'status' => !empty($m['publish']) ? 'published' : 'draft', 'sort_order' => $order]);
                insert('lesson_quiz', ['lesson_id' => $lid, 'pass_percent' => max(0, min(100, (int)($m['pass'] ?? 60))), 'time_limit_min' => max(0, min(300, (int)($m['minutes'] ?? 0))), 'max_attempts' => max(0, min(20, (int)($m['attempts'] ?? 0))),
                    'shuffle_questions' => !empty($m['shuffle']) ? 1 : 0, 'shuffle_options' => !empty($m['shuffle']) ? 1 : 0, 'show_answers' => 'always']);
                $k = 0;
                foreach ($qids as $i => $qid) insert('lesson_questions', ['lesson_id' => $lid, 'question_id' => $qid, 'points' => $items[$i]['points'], 'sort_order' => ++$k]);
                $go = url('t_lesson', ['id' => $lid]);
                $msg .= ' Đã tạo bài kiểm tra "' . $title . '" trong chương ' . $chapter['title'] . (!empty($m['publish']) ? '.' : ' (bản nháp — bấm Xuất bản khi sẵn sàng).');
            } elseif ($dest === 'exam') {
                $kind = ($m['kind'] ?? 'practice') === 'exam' ? 'exam' : 'practice';
                $close = preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?$/', (string)($m['close_at'] ?? '')) ? str_replace('T', ' ', $m['close_at']) . (strlen($m['close_at']) === 10 ? ' 23:59:00' : ':00') : null;
                $eid = insert('exams', ['title' => $title, 'kind' => $kind, 'subject_id' => $def['subject_id'], 'grade_id' => $def['grade_id'], 'owner_id' => $u['id'], 'status' => 'published', 'audience' => 'classes',
                    'time_limit_min' => max(5, min(300, (int)($m['exam_minutes'] ?? 45))), 'shuffle' => !empty($m['shuffle']) ? 1 : 0, 'max_attempts' => $kind === 'exam' ? 1 : 0, 'show_answers' => $kind === 'exam' ? 'close' : 'submit', 'close_at' => $close,
                    'description' => 'Đề nhập từ tệp "' . $d['name'] . '".']);
                $k = 0;
                foreach ($qids as $qid) q('INSERT INTO exam_questions (exam_id, question_id, sort_order) VALUES (?, ?, ?)', [$eid, $qid, ++$k]);
                foreach ($classIds as $cid) q('INSERT INTO exam_classes (exam_id, class_id) VALUES (?, ?)', [$eid, $cid]);
                $sids = array_column(rows('SELECT DISTINCT student_id FROM class_students WHERE class_id IN (' . in_list($classIds) . ')', $classIds), 'student_id');
                if ($sids) notify($sids, ($kind === 'exam' ? 'Đề thi mới: ' : 'Đề luyện mới: ') . $title, $close ? 'Hạn ' . vn_date($close, true) : 'Vào làm ngay nhé!', url('exam', ['id' => $eid]), 'info');
                $go = url('t_exam', ['id' => $eid]);
                $msg .= ' Đã giao đề "' . $title . '" cho ' . count($classIds) . ' lớp' . ($sids ? ' và báo cho ' . count($sids) . ' học viên' : '') . '.';
            }
            q('DELETE FROM qimport_drafts WHERE id = ?', [$d['id']]);
            $db->commit();
            // Câu chưa ghi mức nhận thức: hệ thống tự phân loại
            $pend = array_map('intval', array_column(rows('SELECT id FROM questions WHERE cog_level IS NULL AND id IN (' . in_list(array_values($qids)) . ')', array_values($qids)), 'id'));
            if ($pend) { try { $n = cog_classify_pending(75, array_slice($pend, 0, 75)); if ($n) $msg .= ' Đã tự xếp ' . $n . ' câu theo mức nhận thức.'; } catch (Throwable $e) { log_error($e); } }
        } catch (Throwable $ex) {
            $db->rollBack();
            log_error($ex);
            json_out(['ok' => false, 'error' => 'Không lưu được, vui lòng thử lại.']);
        }
        flash('success', $msg);
        json_out(['ok' => true, 'redirect' => $go]);
    }

    if ($act === 'discard') {
        q('DELETE FROM qimport_drafts WHERE id = ?', [$d['id']]);
        flash('success', 'Đã xóa bản nháp.');
        json_out(['ok' => true, 'redirect' => $self]);
    }
    json_out(['ok' => false, 'error' => 'Yêu cầu không hợp lệ.'], 400);
}

$subjects = rows('SELECT id, name FROM subjects ORDER BY sort_order, name');
$grades = rows('SELECT id, name FROM grades ORDER BY sort_order');
[$courses, $chapters, $classes] = si_targets($u);
$draft = input_int('draft') ? si_draft(input_int('draft'), $u) : null;
if (input_int('draft') && !$draft) { flash('error', 'Bản nháp không còn nữa.'); redirect($self); }

/* ================= Màn hình duyệt đề ================= */
if ($draft) {
    $items = array_map('si_item', $draft['items'], array_keys($draft['items']));
    $meta = $draft['meta'] + ['subject_id' => null, 'grade_id' => null, 'topic' => '', 'difficulty' => 'medium', 'notes' => []];
    if (!$meta['subject_id']) $meta['subject_id'] = (int)val('SELECT subject_id FROM questions WHERE owner_id = ? ORDER BY id DESC LIMIT 1', [$u['id']]) ?: null;
    if (empty($meta['dest'])) $meta['dest'] = $meta['chapter_id'] || $meta['course_id'] ? 'lesson' : ($meta['class_id'] ? 'exam' : 'bank');
    $GLOBALS['PAGE_JS'][] = 'assets/js/smartimport.js';
    app_start('Duyệt đề: ' . $draft['name'], 't_smartimport');
    ?>
    <div class="si" data-si data-url="<?= e($self) ?>" data-draft="<?= (int)$draft['id'] ?>" data-ai="<?= ai_ready() ? 1 : 0 ?>" data-upload="<?= e(url('t_upload_image')) ?>">
      <?= crumbs(['Ngân hàng câu hỏi' => url('t_questions'), 'Nhập đề thông minh' => $self, 'Duyệt đề' => null]) ?>
      <header class="si-top card" data-anim>
        <div class="si-top-l">
          <span class="si-badge"><?= icon('text') ?></span>
          <div class="grow">
            <input class="si-name" type="text" value="<?= e($draft['name']) ?>" maxlength="160" aria-label="Tên đề" data-si-name>
            <div class="si-stats" data-si-stats></div>
          </div>
        </div>
        <div class="si-top-r">
          <div class="segmented si-filter" role="group" aria-label="Lọc câu"><label><input type="radio" name="si-f" value="all" checked><span>Tất cả</span></label><label><input type="radio" name="si-f" value="todo"><span>Cần xem <b data-si-todo>0</b></span></label></div>
          <?php if (ai_ready()): ?><button type="button" class="btn btn-ai" data-si-solve><?= icon('sparkle') ?>AI giải câu thiếu đáp án</button><?php endif; ?>
          <span class="si-saved muted small" data-si-saved>Đã lưu nháp</span>
        </div>
        <div class="si-prog"><i data-si-prog></i></div>
      </header>
      <?php foreach ($meta['notes'] as $n): ?><div class="alert alert-info mt-2" data-anim><?= icon('info') ?><span><?= e($n) ?></span></div><?php endforeach; ?>
      <div class="si-tip small muted mt-2" data-anim><?= icon('zap') ?>Mẹo: bấm vào phương án để đánh dấu <b>đáp án đúng</b> · chọn một câu rồi gõ phím <kbd>A</kbd>–<kbd>D</kbd> (hoặc <kbd>Đ</kbd>/<kbd>S</kbd>) để chọn nhanh, <kbd>↓</kbd><kbd>↑</kbd> để sang câu khác · bấm vào nội dung để sửa.</div>
      <div class="si-layout mt-2">
        <div class="si-list" data-si-list></div>
        <aside class="si-side">
          <section class="card card-pad form si-dest" data-anim>
            <h2 class="card-title"><?= icon('clipboard') ?>Lưu đề này</h2>
            <div class="grid g-2">
              <div class="field"><label for="si-sub">Môn</label><select id="si-sub" data-m="subject_id"><option value="">—</option><?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"<?= (int)$meta['subject_id'] === (int)$s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
              <div class="field"><label for="si-gr">Khối / lớp</label><select id="si-gr" data-m="grade_id"><option value="">—</option><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"<?= (int)$meta['grade_id'] === (int)$g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?></option><?php endforeach; ?></select></div>
            </div>
            <div class="grid g-2">
              <div class="field"><label for="si-tp">Chủ đề</label><input id="si-tp" type="text" data-m="topic" value="<?= e((string)$meta['topic']) ?>" maxlength="120" placeholder="VD: Hệ phương trình"></div>
              <div class="field"><label for="si-df">Độ khó chung</label><select id="si-df" data-m="difficulty"><?php foreach (['easy' => 'Dễ', 'medium' => 'Vừa', 'hard' => 'Khó'] as $k => $t): ?><option value="<?= $k ?>"<?= $meta['difficulty'] === $k ? ' selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select></div>
            </div>
            <div class="field"><span class="label">Sau khi lưu vào ngân hàng</span>
              <div class="si-dest-opts">
                <label class="si-opt"><input type="radio" name="si-dest" value="bank"<?= $meta['dest'] === 'bank' ? ' checked' : '' ?>><span><?= icon('database') ?><b>Chỉ lưu ngân hàng</b><small>Dùng lại cho đề sau</small></span></label>
                <label class="si-opt"><input type="radio" name="si-dest" value="lesson"<?= $meta['dest'] === 'lesson' ? ' checked' : '' ?><?= $courses ? '' : ' disabled' ?>><span><?= icon('book') ?><b>Bài kiểm tra trong khóa học</b><small><?= $courses ? 'Học viên làm ngay trong chương' : 'Bạn chưa có khóa học' ?></small></span></label>
                <label class="si-opt"><input type="radio" name="si-dest" value="exam"<?= $meta['dest'] === 'exam' ? ' checked' : '' ?><?= $classes ? '' : ' disabled' ?>><span><?= icon('clipboard') ?><b>Giao đề cho lớp</b><small><?= $classes ? 'Đề luyện hoặc thi thử, có hạn nộp' : 'Bạn chưa có lớp' ?></small></span></label>
              </div>
            </div>
            <div class="field"><label for="si-title">Tên bài kiểm tra / đề</label><input id="si-title" type="text" data-m="title" maxlength="160" value="<?= e((string)($meta['title'] ?? $draft['name'])) ?>"></div>
            <div data-dest-for="lesson">
              <div class="grid g-2">
                <div class="field"><label for="si-co">Khóa học</label><select id="si-co" data-m="course_id"><?php foreach ($courses as $c): ?><option value="<?= (int)$c['id'] ?>"<?= (int)($meta['course_id'] ?? 0) === (int)$c['id'] ? ' selected' : '' ?>><?= e($c['title']) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="si-ch">Chương</label><select id="si-ch" data-m="chapter_id"><?php foreach ($chapters as $ch): ?><option value="<?= (int)$ch['id'] ?>" data-course="<?= (int)$ch['course_id'] ?>"<?= (int)($meta['chapter_id'] ?? 0) === (int)$ch['id'] ? ' selected' : '' ?>><?= e($ch['title']) ?></option><?php endforeach; ?></select></div>
              </div>
              <div class="grid g-3">
                <div class="field"><label for="si-min">Thời gian (phút)</label><input id="si-min" type="number" min="0" max="300" data-m="minutes" value="<?= (int)($meta['minutes'] ?? 0) ?>"><span class="hint">0 = không giới hạn</span></div>
                <div class="field"><label for="si-pass">Đạt từ (%)</label><input id="si-pass" type="number" min="0" max="100" data-m="pass" value="<?= (int)($meta['pass'] ?? 60) ?>"></div>
                <div class="field"><label for="si-att">Số lần làm</label><input id="si-att" type="number" min="0" max="20" data-m="attempts" value="<?= (int)($meta['attempts'] ?? 0) ?>"><span class="hint">0 = không giới hạn</span></div>
              </div>
              <label class="check"><input type="checkbox" data-m="publish"<?= !empty($meta['publish']) ? ' checked' : '' ?>><span>Xuất bản ngay cho học viên</span></label>
            </div>
            <div data-dest-for="exam">
              <div class="field"><span class="label">Giao cho lớp</span><div class="si-classes"><?php foreach ($classes as $c): ?><label class="chip-check"><input type="checkbox" data-m-class value="<?= (int)$c['id'] ?>"<?= (int)($meta['class_id'] ?? 0) === (int)$c['id'] || in_array((int)$c['id'], array_map('intval', (array)($meta['class_ids'] ?? [])), true) ? ' checked' : '' ?>><span><?= e($c['name']) ?></span></label><?php endforeach; ?></div></div>
              <div class="grid g-3">
                <div class="field"><label for="si-kind">Loại đề</label><select id="si-kind" data-m="kind"><option value="practice">Đề luyện (làm lại được)</option><option value="exam"<?= ($meta['kind'] ?? '') === 'exam' ? ' selected' : '' ?>>Thi thử (1 lần)</option></select></div>
                <div class="field"><label for="si-emin">Thời gian (phút)</label><input id="si-emin" type="number" min="5" max="300" data-m="exam_minutes" value="<?= (int)($meta['exam_minutes'] ?? 45) ?>"></div>
                <div class="field"><label for="si-close">Hạn nộp</label><input id="si-close" type="datetime-local" data-m="close_at" value="<?= e((string)($meta['close_at'] ?? '')) ?>"></div>
              </div>
            </div>
            <label class="check"><input type="checkbox" data-m="shuffle"<?= !isset($meta['shuffle']) || !empty($meta['shuffle']) ? ' checked' : '' ?>><span>Đảo thứ tự câu và phương án mỗi lần làm</span></label>
            <div class="si-sum" data-si-sum></div>
            <button type="button" class="btn btn-primary btn-lg w-full" data-si-commit><?= icon('check-circle') ?><span>Lưu đề</span></button>
            <button type="button" class="btn btn-ghost btn-sm w-full mt-1" data-si-discard><?= icon('trash') ?>Bỏ bản nháp này</button>
          </section>
        </aside>
      </div>
      <script type="application/json" data-si-data><?= json_encode(['items' => $items], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
    </div>
    <?php
    $GLOBALS['NEED_MATH_DLG'] = false;
    app_end();
    return;
}

/* ================= Màn hình tải đề ================= */
$ctx = ['course_id' => input_int('course'), 'chapter_id' => input_int('chapter'), 'class_id' => input_int('class')];
if ($ctx['chapter_id'] && !$ctx['course_id']) $ctx['course_id'] = (int)val('SELECT course_id FROM chapters WHERE id = ?', [$ctx['chapter_id']]);
$ctxCourse = $ctx['course_id'] ? row('SELECT id, title, subject_id, grade_id FROM courses WHERE id = ?', [$ctx['course_id']]) : null;
$ctxClass = $ctx['class_id'] ? row('SELECT id, name, subject_id, grade_id FROM classes WHERE id = ?', [$ctx['class_id']]) : null;
$defSubject = (int)($ctxCourse['subject_id'] ?? $ctxClass['subject_id'] ?? 0) ?: (int)val('SELECT subject_id FROM questions WHERE owner_id = ? ORDER BY id DESC LIMIT 1', [$u['id']]);
$defGrade = (int)($ctxCourse['grade_id'] ?? $ctxClass['grade_id'] ?? 0);
$drafts = rows('SELECT id, name, data, updated_at FROM qimport_drafts WHERE user_id = ? ORDER BY updated_at DESC LIMIT 6', [$u['id']]);
$GLOBALS['PAGE_JS'][] = 'assets/js/smartimport.js';

app_start('Nhập đề thông minh', 't_smartimport');
page_head('Nhập đề thông minh', 'Thả tệp đề vào — hệ thống tự tách câu hỏi, phương án, đáp án và công thức Toán. Bạn chỉ cần xem lại rồi bấm Lưu.',
    '<a class="btn btn-outline" href="assets/templates/mau-de-thi.docx?v=' . APP_VERSION . '" download="Mau-de-thi.docx">' . icon('download') . 'Tải tệp Word mẫu</a>',
    crumbs(['Ngân hàng câu hỏi' => url('t_questions'), 'Nhập đề thông minh' => null]));
?>
<?php if ($ctxCourse || $ctxClass): ?><div class="alert alert-info" data-anim><?= icon('info') ?><span>Đề sau khi duyệt sẽ được <?= $ctxCourse ? 'đặt làm bài kiểm tra trong khóa <b>' . e($ctxCourse['title']) . '</b>' : 'giao cho lớp <b>' . e($ctxClass['name']) . '</b>' ?> (đổi được ở bước sau).</span></div><?php endif; ?>
<form method="post" enctype="multipart/form-data" class="si-up grid g-main" data-si-up novalidate>
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="parse">
  <?php foreach ($ctx as $k => $v) if ($v): ?><input type="hidden" name="<?= $k ?>" value="<?= (int)$v ?>"><?php endif; ?>
  <section class="card" data-anim>
    <div data-tabs><div class="tabs" style="padding:0 18px">
      <button type="button" class="tab active" data-tab="si-tab-file"><?= icon('upload') ?>Tải tệp đề</button>
      <button type="button" class="tab" data-tab="si-tab-paste"><?= icon('copy') ?>Dán nội dung</button>
    </div>
    <div class="card-body" id="si-tab-file">
      <label class="si-drop" data-si-drop>
        <input type="file" name="files[]" multiple accept=".docx,.pdf,.jpg,.jpeg,.png,.webp,.heic,.doc" aria-label="Chọn tệp đề" data-si-files>
        <span class="si-drop-art" aria-hidden="true"><i class="d1"><?= icon('text') ?><small>DOCX</small></i><i class="d2"><?= icon('file') ?><small>PDF</small></i><i class="d3"><?= icon('camera') ?><small>ẢNH</small></i></span>
        <b>Kéo thả tệp đề vào đây</b>
        <span class="muted">hoặc <u>bấm để chọn</u> · Word (.docx) · PDF · ảnh chụp đề (chọn được nhiều trang)</span>
        <div class="si-chosen" data-si-chosen></div>
      </label>
      <div class="si-ways">
        <div><span class="si-way-ic green"><?= icon('text') ?></span><b>Word (.docx)</b><small>Đọc ngay, giữ công thức Equation, hình ảnh, bảng. Đáp án gạch chân / tô màu / bảng đáp án đều nhận.</small></div>
        <div><span class="si-way-ic ai"><?= icon('sparkle') ?></span><b>PDF, ảnh chụp</b><small>AI đọc cả đề in, đề chụp bằng điện thoại, công thức MathType.</small></div>
        <div><span class="si-way-ic amber"><?= icon('check-circle') ?></span><b>Thiếu đáp án?</b><small>Bấm 1 nút để AI giải — câu do AI giải được gắn nhãn để bạn kiểm tra lại.</small></div>
      </div>
    </div>
    <div class="card-body" id="si-tab-paste" hidden>
      <div class="field"><label for="si-text">Dán đề (copy từ Word, web…)</label>
        <textarea id="si-text" name="text" class="no-math" rows="14" placeholder="Câu 1: Nghiệm của phương trình $x^2-5x+6=0$ là&#10;A. x = 2; x = 3   *B. x = -2; x = -3&#10;C. x = 1; x = 6   D. Vô nghiệm&#10;&#10;Câu 2: …&#10;&#10;Đáp án: 1A 2C 3B …"></textarea>
        <span class="hint">Đánh dấu đáp án bằng dấu <b>*</b> trước chữ cái, dòng <b>Đáp án: B</b>, hoặc bảng đáp án cuối đề <b>1A 2C 3B…</b></span></div>
    </div></div>
    <div class="card-body si-up-foot">
      <label class="check"><input type="checkbox" name="use_ai" value="1"<?= ai_ready() ? '' : ' disabled' ?> data-si-ai><span><b>Nhờ AI đọc đề</b> <small class="muted">— bắt buộc với PDF / ảnh; với Word chỉ cần khi đề trình bày lạ hoặc dùng MathType<?= ai_ready() ? '' : ' (chưa bật AI)' ?></small></span></label>
      <details class="si-more"><summary>Ghi chú thêm cho AI (không bắt buộc)</summary><input type="text" name="hint" maxlength="300" placeholder="VD: Đề có 2 mã, chỉ lấy mã 101; đáp án in đậm là đáp án đúng"></details>
      <button class="btn btn-primary btn-lg" type="submit" data-si-go><?= icon('zap') ?>Nhận dạng đề</button>
    </div>
  </section>
  <aside class="stack">
    <section class="card card-pad form" data-anim>
      <h2 class="card-title">Thông tin chung</h2>
      <div class="grid g-2">
        <div class="field"><label for="subject_id">Môn</label><select id="subject_id" name="subject_id"><option value="">—</option><?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"<?= $defSubject === (int)$s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="grade_id">Khối</label><select id="grade_id" name="grade_id"><option value="">—</option><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"<?= $defGrade === (int)$g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?></option><?php endforeach; ?></select></div>
      </div>
      <div class="field"><label for="topic">Chủ đề</label><input id="topic" type="text" name="topic" maxlength="120" placeholder="VD: Hệ phương trình bậc nhất"></div>
      <div class="field"><label for="difficulty">Độ khó chung</label><select id="difficulty" name="difficulty"><option value="medium">Vừa</option><option value="easy">Dễ</option><option value="hard">Khó</option></select></div>
    </section>
    <section class="card card-pad si-guide" data-anim>
      <h2 class="card-title"><?= icon('info') ?>Cách đánh dấu đáp án trong Word</h2>
      <ol class="si-rules">
        <li><b>Trắc nghiệm</b>: <u class="si-u">gạch chân</u> hoặc <span class="si-red">tô màu</span> phương án đúng, hoặc thêm dấu <code>*</code> trước chữ cái (<code>*C.</code>), hoặc dòng <code>Đáp án: C</code></li>
        <li><b>Bảng đáp án cuối đề</b>: <code>1A 2C 3B…</code> hoặc bảng 2 hàng số câu / đáp án</li>
        <li><b>Đúng / Sai</b>: các ý <code>a) b) c) d)</code> ghi <code>(Đ)</code> / <code>(S)</code>, hoặc <code>Đáp án: Đ S Đ S</code></li>
        <li><b>Trả lời ngắn</b>: dòng <code>Đáp án: 12</code> (nhiều cách viết: <code>0,5 | 1/2</code>)</li>
        <li><b>Tự luận</b>: dòng <code>Hướng dẫn chấm:</code> — AI dùng để chấm bài</li>
        <li><b>Công thức</b>: dùng <i>Insert → Equation</i> của Word là đọc chuẩn nhất</li>
      </ol>
      <a class="btn btn-outline w-full" href="assets/templates/mau-de-thi.docx?v=<?= APP_VERSION ?>" download="Mau-de-thi.docx"><?= icon('download') ?>Tải tệp Word mẫu</a>
    </section>
    <?php if ($drafts): ?>
    <section class="card card-pad" data-anim>
      <h2 class="card-title">Đề đang duyệt dở</h2>
      <ul class="si-drafts">
        <?php foreach ($drafts as $dr): $n = count(json_decode($dr['data'], true) ?: []); ?>
          <li><a href="<?= e(url('t_smartimport', ['draft' => $dr['id']])) ?>"><?= icon('text') ?><span class="grow"><b><?= e($dr['name']) ?></b><small class="muted"><?= $n ?> câu · <?= e(vn_date($dr['updated_at'], true)) ?></small></span><?= icon('chevron-right') ?></a></li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endif; ?>
  </aside>
</form>
<div class="si-wait" data-si-wait hidden><div class="card si-wait-card"><span class="si-scan"><?= icon('text') ?><i></i></span><b data-si-wait-t>Đang đọc đề…</b><small class="muted" data-si-wait-s>Tách câu hỏi, phương án, đáp án và công thức</small><div class="si-wait-bar"><i></i></div></div></div>
<?php app_end();
