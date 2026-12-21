<?php
/** Soạn bài giảng: tạo mới (?chapter=) hoặc sửa (?id=) */
$u = require_role('teacher', 'admin');
$id = input_int('id');
if ($id) {
    $l = row('SELECT l.*, ch.course_id FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE l.id = ?', [$id]);
    if (!$l) { http_response_code(404); render_error(404, 'Bài giảng không tồn tại.'); return; }
    $chapterId = (int)$l['chapter_id'];
} else {
    $chapterId = input_int('chapter');
    $l = ['id' => 0, 'title' => '', 'type' => 'video', 'media_url' => '', 'file_path' => null, 'file_name' => null, 'content' => '', 'duration_min' => 0, 'status' => 'published', 'chapter_id' => $chapterId];
}
$ch = row('SELECT ch.*, co.title course_title, co.teacher_id, co.id course_id, co.subject_id course_subject, co.grade_id course_grade FROM chapters ch JOIN courses co ON co.id = ch.course_id WHERE ch.id = ?', [$chapterId]);
if (!$ch || !can_manage_course($u, $ch)) { http_response_code(404); render_error(404, 'Không tìm thấy chương hoặc bạn không có quyền soạn.'); return; }
$courseId = (int)$ch['course_id'];
$chapters = rows('SELECT id, title FROM chapters WHERE course_id = ? ORDER BY sort_order, id', [$courseId]);
$types = ['video' => ['Video', 'play', ['mp4', 'webm']], 'slide' => ['Slide', 'presentation', ['pdf', 'pptx', 'ppt']], 'document' => ['Tài liệu', 'file', ['pdf', 'docx', 'doc', 'xlsx', 'xls', 'pptx', 'zip', 'txt', 'png', 'jpg', 'jpeg']], 'text' => ['Bài đọc', 'text', []], 'quiz' => ['Bài kiểm tra', 'quiz', []]];
if (!$id && input('type') === 'quiz') $l['type'] = 'quiz';
$quiz = quiz_settings((int)$l['id']);
$picked = $l['id'] ? array_map('intval', array_column(quiz_questions((int)$l['id']), 'id')) : [];
$errors = [];

/* ----- Thầy AI: kịch bản dạy từng bước của bài ----- */
if (is_post() && $id && str_starts_with(input('action'), 'ai_')) {
    verify_csrf();
    $act = input('action');
    $back = url('t_lesson', ['id' => $id]) . '#thay-ai';
    if ($act === 'ai_make') {
        if (!ai_ready()) json_out(['ok' => false, 'error' => ai_off_message($u)]);
        try { aic_job_script($id, $u); json_out(['ok' => true, 'reload' => true]); }
        catch (RuntimeException $e) { json_out(['ok' => false, 'error' => $e->getMessage()]); }
    }
    if ($act === 'ai_approve') { q("UPDATE lessons SET ai_review = 'approved' WHERE id = ?", [$id]); flash('success', 'Đã duyệt. Học viên có thể học bài này cùng thầy AI.'); redirect($back); }
    if ($act === 'ai_remove') { q("UPDATE lessons SET ai_script = NULL, ai_review = 'none' WHERE id = ?", [$id]); flash('info', 'Đã gỡ thầy AI khỏi bài này.'); redirect($back); }
    if ($act === 'ai_save') {
        $steps = [];
        foreach ((array)($_POST['st'] ?? []) as $st) {
            $c = null;
            if (trim((string)($st['q'] ?? '')) !== '') {
                $opts = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string)($st['opts'] ?? ''))), fn($x) => $x !== ''));
                $c = $opts ? ['type' => 'single', 'question' => $st['q'], 'options' => $opts, 'answer' => max(0, (int)($st['ans'] ?? 1) - 1)]
                           : ['type' => 'short', 'question' => $st['q'], 'answer' => array_map('trim', explode('|', (string)($st['ans'] ?? '')))];
                $c['hint'] = (string)($st['hint'] ?? ''); $c['why'] = (string)($st['why'] ?? '');
            }
            $steps[] = ['title' => (string)($st['title'] ?? ''), 'explain' => (string)($st['explain'] ?? ''), 'check' => $c];
        }
        $sc = aic_clean_script(['goal' => input('goal'), 'steps' => $steps, 'summary' => (string)($_POST['summary'] ?? '')]);
        if (!$sc) { flash('error', 'Kịch bản cần ít nhất 2 bước có lời giảng. Câu hỏi trắc nghiệm cần ≥2 phương án và số thứ tự đáp án đúng hợp lệ.'); redirect($back); }
        q("UPDATE lessons SET ai_script = ?, ai_review = 'approved' WHERE id = ?", [json_encode($sc, JSON_UNESCAPED_UNICODE), $id]);
        flash('success', 'Đã lưu và duyệt kịch bản dạy.');
        redirect($back);
    }
    redirect($back);
}

if (is_post()) {
    verify_csrf();
    $type = array_key_exists(input('type'), $types) ? input('type') : 'text';
    $title = input('title');
    $newChapter = input_int('chapter_id');
    $data = [
        'title'        => mb_substr($title, 0, 160),
        'type'         => $type,
        'media_url'    => in_array($type, ['video', 'slide'], true) ? (mb_substr(input('media_url'), 0, 500) ?: null) : null,
        'content'      => (string)($_POST['content'] ?? ''),
        'duration_min' => max(0, min(600, input_int('duration_min'))),
        'status'       => input('status') === 'draft' ? 'draft' : 'published',
        'chapter_id'   => in_array($newChapter, array_map('intval', array_column($chapters, 'id')), true) ? $newChapter : $chapterId,
    ];
    if (mb_strlen($title) < 2) $errors['title'] = 'Vui lòng nhập tên bài.';
    if ($data['media_url'] && !preg_match('~^https?://~i', $data['media_url'])) $errors['media_url'] = 'Đường dẫn cần bắt đầu bằng http:// hoặc https://';

    if ($type === 'quiz') {
        $picked = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['qids'] ?? [])))));
        if ($picked) {
            $valid = array_flip(array_map('intval', array_column(rows('SELECT id FROM questions WHERE id IN (' . in_list($picked) . ')', $picked), 'id')));
            $picked = array_values(array_filter($picked, fn($x) => isset($valid[$x])));
        }
        $quiz = [
            'pass_percent'      => max(0, min(100, input_int('pass_percent', 70))),
            'time_limit_min'    => max(0, min(300, input_int('time_limit_min'))),
            'max_attempts'      => max(0, min(50, input_int('max_attempts'))),
            'shuffle_questions' => isset($_POST['shuffle_questions']) ? 1 : 0,
            'shuffle_options'   => isset($_POST['shuffle_options']) ? 1 : 0,
            'show_answers'      => in_array(input('show_answers'), ['always', 'after_pass', 'never'], true) ? input('show_answers') : 'always',
        ];
        if (!$picked && $data['status'] === 'published') $errors['qids'] = 'Hãy chọn ít nhất một câu hỏi trước khi đăng bài kiểm tra.';
        if (!$data['duration_min']) $data['duration_min'] = $quiz['time_limit_min'] ?: max(5, count($picked));
    }
    $removeOld = isset($_POST['remove_file']) || in_array($type, ['text', 'quiz'], true);
    if (!$errors && !empty($_FILES['file']['name']) && !in_array($type, ['text', 'quiz'], true)) {
        try {
            [$path, $orig] = save_upload($_FILES['file'], 'lessons', $types[$type][2]);
            delete_upload($l['file_path']);
            $data['file_path'] = $path;
            $data['file_name'] = mb_substr($orig, 0, 255);
            $removeOld = false;
        } catch (RuntimeException $ex) {
            $errors['file'] = $ex->getMessage();
        }
    } elseif ($removeOld && $l['file_path']) {
        delete_upload($l['file_path']);
        $data['file_path'] = null;
        $data['file_name'] = null;
    }
    if (!$errors && $l['file_path'] && empty($data['file_path']) && !$removeOld && !in_array($type, ['text', 'quiz'], true)) {
        $ext = strtolower(pathinfo($l['file_path'], PATHINFO_EXTENSION));
        if (!in_array($ext, $types[$type][2], true)) $errors['file'] = 'Tệp hiện tại (.' . $ext . ') không phù hợp với loại bài ' . $types[$type][0] . '. Hãy tải tệp khác hoặc bỏ tệp cũ.';
    }

    if (!$errors) {
        $wasPublished = $id && $l['status'] === 'published';
        if ($id) {
            update('lessons', $data, 'id = ?', [$id]);
        } else {
            $data['sort_order'] = (int)val('SELECT COALESCE(MAX(sort_order),0)+1 FROM lessons WHERE chapter_id = ?', [$data['chapter_id']]);
            $id = insert('lessons', $data);
        }
        if ($type === 'quiz') {
            q('INSERT INTO lesson_quiz (lesson_id, pass_percent, time_limit_min, max_attempts, shuffle_questions, shuffle_options, show_answers) VALUES (?, ?, ?, ?, ?, ?, ?)
               ON DUPLICATE KEY UPDATE pass_percent = VALUES(pass_percent), time_limit_min = VALUES(time_limit_min), max_attempts = VALUES(max_attempts),
               shuffle_questions = VALUES(shuffle_questions), shuffle_options = VALUES(shuffle_options), show_answers = VALUES(show_answers)',
               [$id, $quiz['pass_percent'], $quiz['time_limit_min'], $quiz['max_attempts'], $quiz['shuffle_questions'], $quiz['shuffle_options'], $quiz['show_answers']]);
            q('DELETE FROM lesson_questions WHERE lesson_id = ?', [$id]);
            foreach ($picked as $i => $qid) insert('lesson_questions', ['lesson_id' => $id, 'question_id' => $qid, 'sort_order' => $i + 1, 'points' => 1]);
        }
        if ($data['status'] === 'published' && !$wasPublished) announce_lesson($id);
        q('UPDATE courses SET updated_at = NOW() WHERE id = ?', [$courseId]);
        flash('success', 'Đã lưu bài "' . $data['title'] . '"' . ($data['status'] === 'published' ? ' và đăng cho học sinh.' : ' dưới dạng nháp.'));
        redirect(input('after') === 'new' ? url('t_lesson', ['chapter' => $data['chapter_id']]) : url('t_course', ['id' => $courseId]));
    }
    $l = array_merge($l, $data, ['file_path' => $data['file_path'] ?? $l['file_path'], 'file_name' => $data['file_name'] ?? $l['file_name']]);
}

$pool = rows('SELECT q.id, q.type, q.content, q.topic, q.difficulty, q.set_id, q.options, q.answer, s.name subject_name FROM questions q LEFT JOIN subjects s ON s.id = q.subject_id
               WHERE (q.subject_id <=> ? OR q.subject_id IS NULL OR q.owner_id = ? OR q.set_id IS NOT NULL) ORDER BY q.topic, q.id DESC LIMIT 800', [$ch['course_subject'], $u['id']]);
$poolIds = array_map('intval', array_column($pool, 'id'));
$missing = array_values(array_diff($picked, $poolIds));
if ($missing) $pool = array_merge($pool, rows('SELECT q.id, q.type, q.content, q.topic, q.difficulty, q.set_id, q.options, q.answer, s.name subject_name FROM questions q LEFT JOIN subjects s ON s.id = q.subject_id WHERE q.id IN (' . in_list($missing) . ')', $missing));
$order = array_flip($picked);
usort($pool, fn($a, $b) => [isset($order[$a['id']]) ? 0 : 1, $order[$a['id']] ?? 0] <=> [isset($order[$b['id']]) ? 0 : 1, $order[$b['id']] ?? 0]);
$qTypes = question_types();

app_start($id ? 'Sửa bài giảng' : 'Bài giảng mới', 't_courses');
page_head($id ? 'Sửa bài giảng' : 'Thêm bài giảng', e($ch['course_title']) . ' · ' . e($ch['title']),
    $id ? '<a class="btn btn-ghost" href="' . e(url('lesson', ['id' => $id])) . '">' . icon('eye') . 'Xem trước</a>' : '',
    crumbs(['Khóa học' => url('t_courses'), $ch['course_title'] => url('t_course', ['id' => $courseId]), $id ? 'Sửa bài' : 'Bài mới' => null]));
?>
<form method="post" enctype="multipart/form-data" class="grid g-main" novalidate data-upload-url="<?= e(url('t_upload_image')) ?>">
  <?= csrf_field() ?>
  <div class="stack">
    <section class="card card-pad form" data-anim>
      <div class="field<?= isset($errors['title']) ? ' has-error' : '' ?>">
        <label for="title">Tên bài</label>
        <input id="title" type="text" name="title" value="<?= e($l['title']) ?>" required maxlength="160" placeholder="VD: Bài 5 · Giải hệ phương trình bằng phương pháp thế" style="height:52px;font-size:17px;font-weight:600">
        <?php if (isset($errors['title'])): ?><span class="error-text"><?= e($errors['title']) ?></span><?php endif; ?>
      </div>
      <div class="field">
        <span class="label">Loại bài</span>
        <div class="segmented" style="max-width:100%;overflow-x:auto">
          <?php foreach ($types as $k => [$lbl, $ic]): ?>
            <label><input type="radio" name="type" value="<?= $k ?>"<?= $l['type'] === $k ? ' checked' : '' ?>><span><?= icon($ic) ?><?= e($lbl) ?></span></label>
          <?php endforeach; ?>
        </div>
      </div>

      <div class="field<?= isset($errors['media_url']) ? ' has-error' : '' ?>" data-show-for="type:video,slide">
        <label for="media_url">Đường dẫn <span data-show-for="type:video">video (YouTube, Google Drive)</span><span data-show-for="type:slide">Google Slides</span></label>
        <div class="input-icon"><?= icon('link') ?><input id="media_url" type="url" name="media_url" value="<?= e($l['media_url']) ?>" placeholder="https://www.youtube.com/watch?v=…"></div>
        <span class="hint">Không bắt buộc nếu bạn tải tệp lên bên dưới. Nếu có cả hai, tệp tải lên được ưu tiên.</span>
        <?php if (isset($errors['media_url'])): ?><span class="error-text"><?= e($errors['media_url']) ?></span><?php endif; ?>
      </div>

      <div class="field<?= isset($errors['file']) ? ' has-error' : '' ?>" data-show-for="type:video,slide,document">
        <span class="label">Tệp đính kèm</span>
        <?php if ($l['file_path']): ?>
          <div class="row-between" style="padding:12px 14px;border:1px solid var(--line);border-radius:12px">
            <span class="person"><span class="subject-tile sm" style="--c:#1C7C54"><?= icon('file') ?></span><span><b><?= e($l['file_name'] ?: basename($l['file_path'])) ?></b><small><?= e(file_size_label($l['file_path'])) ?></small></span></span>
            <label class="check small"><input type="checkbox" name="remove_file" value="1">Bỏ tệp này</label>
          </div>
        <?php endif; ?>
        <label class="dropzone">
          <input type="file" name="file" aria-label="Chọn tệp">
          <?= icon('upload') ?>
          <b><?= $l['file_path'] ? 'Thay tệp khác' : 'Kéo tệp vào đây hoặc bấm để chọn' ?></b>
          <span class="small" data-show-for="type:video">MP4, WEBM</span>
          <span class="small" data-show-for="type:slide">PDF (xem ngay trên web) hoặc PPTX (tải về)</span>
          <span class="small" data-show-for="type:document">PDF, Word, Excel, PowerPoint, ZIP, ảnh</span>
          <span class="small"> · tối đa <?= (int)($GLOBALS['CONFIG']['max_upload_mb'] ?? 200) ?> MB (giới hạn của máy chủ: <?= e(ini_get('upload_max_filesize')) ?>)</span>
          <div class="file-chosen"></div>
        </label>
        <?php if (isset($errors['file'])): ?><span class="error-text"><?= e($errors['file']) ?></span><?php endif; ?>
      </div>

      <div class="field">
        <label for="content"><span data-show-for="type:text">Nội dung bài đọc</span><span data-show-for="type:video,slide,document">Ghi chú cho học sinh (không bắt buộc)</span><span data-show-for="type:quiz">Hướng dẫn làm bài (không bắt buộc)</span></label>
        <?= math_toolbar() ?>
        <textarea id="content" name="content" data-math style="min-height:220px" placeholder="## Tiêu đề nhỏ&#10;&#10;Đoạn văn thứ nhất…&#10;&#10;- Ý thứ nhất&#10;- Ý thứ hai có **chữ đậm**"><?= e($l['content']) ?></textarea>
        <span class="hint">Dòng trống để tách đoạn · "## " để tạo tiêu đề · "- " để gạch đầu dòng · **chữ đậm**.</span>
      </div>
    </section>

    <section class="card<?= isset($errors['qids']) ? ' has-error' : '' ?>" data-show-for="type:quiz" data-qpicker>
      <div class="card-head">
        <div><h2 class="card-title">Câu hỏi trong bài · <span data-qcount><?= count($picked) ?></span> câu</h2><span class="muted small">Tích chọn câu hỏi từ ngân hàng. Câu được chọn sẽ xếp lên đầu theo thứ tự bạn tích.</span></div>
        <div class="row"><a class="btn btn-ai btn-sm" href="<?= e(url('t_aigen', array_filter(['quiz' => $id]))) ?>"<?= $id ? '' : ' target="_blank" rel="noopener"' ?>><?= icon('sparkle') ?>AI soạn câu hỏi</a>
        <a class="btn btn-outline btn-sm" href="<?= e(url('t_question', ['subject' => $ch['course_subject'], 'grade' => $ch['course_grade']])) ?>" target="_blank" rel="noopener"><?= icon('plus') ?>Soạn tay</a></div>
      </div>
      <?php if (isset($errors['qids'])): ?><div class="alert alert-error" style="margin:16px 18px 0"><?= icon('alert') ?><span><?= e($errors['qids']) ?></span></div><?php endif; ?>
      <div class="lvq" data-lvq>
        <div class="small"><b>Mỗi lớp cấp độ sẽ làm:</b> <span class="muted">bài học chung, đề tự rút theo ma trận Nhận biết · Thông hiểu · Vận dụng · Vận dụng cao của từng lớp, luôn xếp từ dễ đến khó. Chọn đủ câu ở cả 4 mức để đề mỗi lớp khác nhau rõ hơn.</span></div>
        <div class="lvq-row"><?php foreach (['yeu', 'tb', 'kha', 'gioi'] as $lv): ?><span class="lvq-it lvb-<?= $lv ?>"><?= level_badge($lv) ?><b data-lvq-n="<?= $lv ?>">0</b> câu<small><?= e(lv_mix_text($lv)) ?></small></span><?php endforeach; ?></div>
        <div class="small muted" data-lvq-diff></div>
      </div>
      <script>(() => {
        const box = document.currentScript.closest('[data-qpicker]'); const R = <?= json_encode(LV_QUIZ) ?>;
        const run = () => {
          const qs = [...box.querySelectorAll('label.qpick input:checked')].map((i) => i.closest('label').dataset.diff || 'medium');
          const c = { easy: 0, medium: 0, hard: 0 }; qs.forEach((d) => c[d]++);
          box.querySelector('[data-lvq-diff]').textContent = 'Đã chọn: ' + c.easy + ' dễ · ' + c.medium + ' trung bình · ' + c.hard + ' khó';
          for (const lv in R) {
            let n = qs.length;
            if (n > 4) n = Math.max(4, Math.min(n, Math.round(n * 0.75)));
            box.querySelector('[data-lvq-n="' + lv + '"]').textContent = n;
          }
        };
        box.addEventListener('change', run); setTimeout(run, 0); box.addEventListener('click', () => setTimeout(run, 50));
      })();</script>
      <?= qset_picker_tools($u, $pool) ?>
      <div class="qpick-tools">
        <div class="search-box grow"><?= icon('search') ?><input type="search" placeholder="Tìm theo nội dung hoặc chủ đề…" data-filter="qpool"></div>
        <div class="row qpick-random">
          <span class="small muted">Chọn ngẫu nhiên</span>
          <input type="number" min="1" max="100" value="10" data-rand-n aria-label="Số câu">
          <select class="select-sm" data-rand-diff aria-label="Độ khó"><option value="">Mọi mức</option><option value="easy">Dễ</option><option value="medium">Vừa</option><option value="hard">Khó</option></select>
          <button type="button" class="btn btn-ghost btn-sm" data-rand-go><?= icon('shuffle') ?>Chọn</button>
          <button type="button" class="btn btn-ghost btn-sm" data-rand-clear>Bỏ chọn hết</button>
        </div>
      </div>
      <div class="qpool" id="qpool">
        <?php if (!$pool): ?>
          <?= empty_state('database', 'Ngân hàng chưa có câu hỏi cho môn này', 'Bấm "Soạn câu hỏi mới" hoặc nhập từ Excel, sau đó tải lại trang này.') ?>
        <?php endif; ?>
        <?php foreach ($pool as $pq): $on = isset($order[$pq['id']]); ?>
          <label class="qpick<?= $on ? ' on' : '' ?>" data-set="<?= (int)($pq['set_id'] ?? 0) ?>" data-search="<?= e(mb_strtolower($pq['content'] . ' ' . $pq['topic'])) ?>" data-diff="<?= e($pq['difficulty']) ?>">
            <input type="checkbox" name="qids[]" value="<?= (int)$pq['id'] ?>"<?= $on ? ' checked' : '' ?>>
            <span class="qpick-body"><span class="qpick-text"><?= e(mb_strimwidth(preg_replace('/\s+/u', ' ', $pq['content']), 0, 180, '…')) ?></span>
              <span class="row" style="gap:6px;margin-top:6px"><?= difficulty_badge($pq['difficulty']) ?><span class="badge"><?= icon($qTypes[$pq['type']][1]) ?><?= e($qTypes[$pq['type']][0]) ?></span><?php if ($pq['topic']): ?><span class="badge b-blue"><?= e($pq['topic']) ?></span><?php endif; ?></span><?php if (($ab = q_answer_brief($pq)) !== ''): ?><span class="qpick-ans"><?= icon('check') ?>Đáp án: <?= e($ab) ?></span><?php endif; ?></span>
          </label>
        <?php endforeach; ?>
      </div>
    </section>
  </div>

  <aside class="stack">
    <section class="card card-pad form" data-anim data-show-for="type:quiz">
      <h2 class="card-title"><?= icon('settings') ?> Cài đặt bài kiểm tra</h2>
      <div class="grid g-2" style="gap:12px">
        <div class="field"><label for="pass_percent">Điểm đạt (%)</label><input id="pass_percent" type="number" name="pass_percent" min="0" max="100" value="<?= (int)$quiz['pass_percent'] ?>"></div>
        <div class="field"><label for="time_limit_min">Thời gian (phút)</label><input id="time_limit_min" type="number" name="time_limit_min" min="0" max="300" value="<?= (int)$quiz['time_limit_min'] ?>"></div>
      </div>
      <div class="field"><label for="max_attempts">Số lượt làm tối đa</label><input id="max_attempts" type="number" name="max_attempts" min="0" max="50" value="<?= (int)$quiz['max_attempts'] ?>"><span class="hint">0 = không giới hạn. Thời gian 0 = không tính giờ.</span></div>
      <label class="switch"><input type="checkbox" name="shuffle_questions" value="1"<?= $quiz['shuffle_questions'] ? ' checked' : '' ?>><span class="track"></span><span>Trộn thứ tự câu hỏi</span></label>
      <label class="switch"><input type="checkbox" name="shuffle_options" value="1"<?= $quiz['shuffle_options'] ? ' checked' : '' ?>><span class="track"></span><span>Trộn thứ tự đáp án</span></label>
      <div class="field"><label for="show_answers">Cho xem đáp án và lời giải</label>
        <select id="show_answers" name="show_answers">
          <option value="always"<?= $quiz['show_answers'] === 'always' ? ' selected' : '' ?>>Ngay sau khi nộp bài</option>
          <option value="after_pass"<?= $quiz['show_answers'] === 'after_pass' ? ' selected' : '' ?>>Chỉ khi đã đạt</option>
          <option value="never"<?= $quiz['show_answers'] === 'never' ? ' selected' : '' ?>>Không cho xem</option>
        </select></div>
      <p class="small muted" style="margin:0">Học sinh phải đạt điểm này mới hoàn thành bài và mở khóa bài tiếp theo.</p>
    </section>
    <section class="card card-pad form" data-anim>
      <h2 class="card-title">Đăng bài</h2>
      <div class="field"><span class="label">Trạng thái</span>
        <div class="segmented"><label><input type="radio" name="status" value="published"<?= $l['status'] === 'published' ? ' checked' : '' ?>><span><?= icon('check-circle') ?>Đăng ngay</span></label><label><input type="radio" name="status" value="draft"<?= $l['status'] === 'draft' ? ' checked' : '' ?>><span><?= icon('eye-off') ?>Lưu nháp</span></label></div>
        <span class="hint">Khi đăng, học sinh các lớp được giao sẽ nhận thông báo (nếu khóa học đã xuất bản).</span>
      </div>
      <div class="field"><label for="chapter_id">Thuộc chương</label><select id="chapter_id" name="chapter_id"><?php foreach ($chapters as $c): ?><option value="<?= (int)$c['id'] ?>"<?= (int)$c['id'] === $chapterId ? ' selected' : '' ?>><?= e($c['title']) ?></option><?php endforeach; ?></select></div>
      <div class="field" data-show-for="type:video,slide,document,text"><label for="duration_min">Thời lượng (phút)</label><input id="duration_min" type="number" name="duration_min" min="0" max="600" value="<?= (int)$l['duration_min'] ?>"></div>
      <button class="btn btn-primary btn-block" type="submit" name="after" value="back"><?= icon('check') ?>Lưu bài giảng</button>
      <button class="btn btn-outline btn-block" type="submit" name="after" value="new"><?= icon('plus') ?>Lưu và thêm bài tiếp</button>
      <a class="btn btn-ghost btn-block" href="<?= e(url('t_course', ['id' => $courseId])) ?>">Hủy</a>
    </section>
  </aside>
</form>
<?php if ($id && $l['type'] !== 'quiz'): $sc = aic_script($l); $stats = $sc ? aic_lesson_stats($id) : null; ?>
<section class="card card-pad mt-3 ai-script-card" id="thay-ai" data-anim>
  <div class="row-between"><h2 class="card-title"><span class="ai-orb sm"><?= icon('sparkle') ?></span> Thầy AI dạy bài này</h2>
    <?php if ($sc): ?><span class="badge <?= $l['ai_review'] === 'pending' ? 'b-amber' : 'b-green' ?>"><?= $l['ai_review'] === 'pending' ? 'Chờ giáo viên duyệt' : 'Đã duyệt · học viên đang dùng' ?></span><?php endif; ?></div>
  <?php if (!$sc): ?>
    <p class="muted small mt-1">AI đọc nội dung bài của bạn, chia thành 4–6 ý nhỏ: giảng từng ý → hỏi lại học viên → sai thì gợi ý, giảng lại cách khác. Bạn xem và duyệt trước khi học viên dùng.</p>
    <button class="btn btn-ai mt-2" type="button" data-ai-script="<?= e(url('t_lesson', ['id' => $id])) ?>"><?= icon('sparkle') ?>AI soạn kịch bản dạy từng bước</button>
  <?php else: ?>
    <?php if ($stats['learners']): ?>
      <div class="ai-stats mt-2"><span><b><?= $stats['learners'] ?></b> học viên đã học · <b><?= $stats['done'] ?></b> học xong</span>
        <?php $hard = null; foreach ($stats['steps'] as $k => $r) if ((int)$r['n'] >= 3 && (!$hard || $r['first_wrong'] / $r['n'] > $hard[1])) $hard = [$k, $r['first_wrong'] / $r['n']]; ?>
        <?php if ($hard && $hard[1] >= 0.3): ?><span class="text-red"><?= icon('alert') ?>Nhiều em vướng ở ý <?= $hard[0] + 1 ?> “<?= e($sc['steps'][$hard[0]]['title'] ?? '') ?>” (<?= (int)round($hard[1] * 100) ?>% sai lần đầu)</span><?php endif; ?></div>
    <?php endif; ?>
    <form method="post" action="<?= e(url('t_lesson', ['id' => $id])) ?>" class="form mt-2 script-form">
      <?= csrf_field() ?><input type="hidden" name="action" value="ai_save">
      <div class="field"><label>Mục tiêu bài</label><input name="goal" value="<?= e($sc['goal']) ?>" maxlength="400"></div>
      <?php foreach ($sc['steps'] as $i => $st): $c = $st['check']; $r = $stats['steps'][$i] ?? null; ?>
        <details class="script-step"<?= $i === 0 ? ' open' : '' ?>>
          <summary><span class="step-n"><?= $i + 1 ?></span><b class="grow"><?= e($st['title']) ?></b><?php if ($r && (int)$r['n']): ?><span class="small muted"><?= (int)round(($r['n'] - $r['first_wrong']) * 100 / $r['n']) ?>% đúng</span><?php endif; ?><?= icon('chevron-down', 'chev') ?></summary>
          <div class="field"><label>Tên ý</label><input name="st[<?= $i ?>][title]" value="<?= e($st['title']) ?>" maxlength="120"></div>
          <div class="field"><label>Lời giảng</label><textarea name="st[<?= $i ?>][explain]" rows="4"><?= e($st['explain']) ?></textarea></div>
          <div class="field"><label>Câu hỏi kiểm tra</label><input name="st[<?= $i ?>][q]" value="<?= e($c['question'] ?? '') ?>"></div>
          <div class="form-row">
            <div class="field"><label>Phương án <span class="muted small">(mỗi dòng một phương án; bỏ trống = câu điền đáp án)</span></label><textarea name="st[<?= $i ?>][opts]" rows="4"><?= e($c && $c['type'] === 'single' ? implode("\n", $c['options']) : '') ?></textarea></div>
            <div class="field"><label>Đáp án <span class="muted small">(trắc nghiệm: số thứ tự 1, 2…; điền: các cách viết đúng cách nhau bởi |)</span></label><input name="st[<?= $i ?>][ans]" value="<?= e($c ? ($c['type'] === 'single' ? (string)($c['answer'] + 1) : implode(' | ', $c['answer'])) : '') ?>"></div>
          </div>
          <div class="form-row">
            <div class="field"><label>Gợi ý khi sai lần đầu</label><input name="st[<?= $i ?>][hint]" value="<?= e($c['hint'] ?? '') ?>"></div>
            <div class="field"><label>Giải thích đáp án</label><input name="st[<?= $i ?>][why]" value="<?= e($c['why'] ?? '') ?>"></div>
          </div>
        </details>
      <?php endforeach; ?>
      <div class="field"><label>Tổng kết (ghi nhớ)</label><textarea name="summary" rows="3"><?= e($sc['summary']) ?></textarea></div>
      <div class="row">
        <button class="btn btn-primary" type="submit"><?= icon('check') ?>Lưu & duyệt</button>
        <a class="btn btn-ghost" href="<?= e(url('ai_learn', ['lesson' => $id])) ?>" target="_blank"><?= icon('play') ?>Học thử như học viên</a>
        <button class="btn btn-ghost" type="button" data-ai-script="<?= e(url('t_lesson', ['id' => $id])) ?>" data-confirm-msg="AI soạn lại kịch bản mới (kịch bản hiện tại sẽ bị thay)?"><?= icon('refresh') ?>AI soạn lại</button>
      </div>
    </form>
    <div class="row mt-1">
      <?php if ($l['ai_review'] === 'pending'): ?><form method="post" action="<?= e(url('t_lesson', ['id' => $id])) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="ai_approve"><button class="btn btn-sm btn-outline" type="submit"><?= icon('check-circle') ?>Duyệt nhanh, không sửa</button></form><?php endif; ?>
      <form method="post" action="<?= e(url('t_lesson', ['id' => $id])) ?>" data-confirm="Gỡ thầy AI khỏi bài này?"><?= csrf_field() ?><input type="hidden" name="action" value="ai_remove"><button class="btn btn-sm btn-ghost" type="submit"><?= icon('trash') ?>Gỡ thầy AI</button></form>
    </div>
  <?php endif; ?>
</section>
<?php endif; ?>
<?= math_dialogs() ?>
<?php app_end();
