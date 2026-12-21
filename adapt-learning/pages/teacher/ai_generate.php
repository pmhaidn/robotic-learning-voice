<?php
/** AI soạn câu hỏi từ bài giảng (cả tệp PDF) hoặc từ chủ đề / đoạn văn giáo viên dán vào */
$u = require_role('teacher', 'admin');
$isAdmin = $u['role'] === 'admin';
$types = question_types();

/* Bài giảng giáo viên được dùng làm nguồn, và các bài kiểm tra có thể thêm câu vào */
$own = $isAdmin ? '1=1' : 'co.teacher_id = ' . (int)$u['id'];
$sources = rows("SELECT l.id, l.title, l.type, co.id course_id, co.title course_title FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id
                  WHERE $own AND l.type <> 'quiz' ORDER BY co.title, ch.sort_order, l.sort_order");
$quizzes = rows("SELECT l.id, l.title, co.title course_title FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id
                  WHERE $own AND l.type = 'quiz' ORDER BY co.title, ch.sort_order, l.sort_order");
$quizIds = array_map('intval', array_column($quizzes, 'id'));
$sourceIds = array_map('intval', array_column($sources, 'id'));


if (is_post()) {
    verify_csrf();
    $action = input('action');

    if ($action === 'generate') {
        if (!ai_ready()) json_out(['ok' => false, 'error' => ai_off_message($u)]);
        $count = max(1, min(20, input_int('count', 5)));
        $want = array_values(array_intersect((array)($_POST['types'] ?? []), array_keys($types))) ?: ['single'];
        $diff = in_array(input('difficulty'), ['easy', 'medium', 'hard'], true) ? input('difficulty') : 'mixed';
        $lessonId = input_int('lesson');
        $files = [];
        $source = '';
        $def = ['subject_id' => input_int('subject_id') ?: null, 'grade_id' => input_int('grade_id') ?: null, 'topic' => mb_substr(input('topic'), 0, 120)];
        if ($lessonId && in_array($lessonId, $sourceIds, true)) {
            $l = row('SELECT l.*, co.title course_title, co.subject_id, co.grade_id FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id WHERE l.id = ?', [$lessonId]);
            $source = "Bài giảng: " . $l['title'] . " (khóa " . $l['course_title'] . ")\n" . trim((string)$l['content']);
            if ($l['file_path'] && strtolower(pathinfo($l['file_path'], PATHINFO_EXTENSION)) === 'pdf' && is_file(ROOT . '/' . $l['file_path'])) {
                $files[] = ['mime' => 'application/pdf', 'path' => ROOT . '/' . $l['file_path']];
                $source .= "\n(Kèm theo tệp PDF của bài giảng: hãy dựa chủ yếu vào nội dung tệp này.)";
            }
            $def['subject_id'] = $def['subject_id'] ?: ($l['subject_id'] ? (int)$l['subject_id'] : null);
            $def['grade_id'] = $def['grade_id'] ?: ($l['grade_id'] ? (int)$l['grade_id'] : null);
            if ($def['topic'] === '') $def['topic'] = mb_substr($l['title'], 0, 120);
        }
        $extra = trim((string)($_POST['text'] ?? ''));
        if ($extra !== '') $source .= ($source ? "\n\nTÀI LIỆU / YÊU CẦU THÊM CỦA GIÁO VIÊN:\n" : '') . mb_substr($extra, 0, 20000);
        if (trim($source) === '') json_out(['ok' => false, 'error' => 'Hãy chọn một bài giảng hoặc nhập chủ đề / dán nội dung để AI soạn câu hỏi.']);
        $subject = $def['subject_id'] ? (string)val('SELECT name FROM subjects WHERE id = ?', [$def['subject_id']]) : '';
        $grade = $def['grade_id'] ? (string)val('SELECT name FROM grades WHERE id = ?', [$def['grade_id']]) : '';
        $typeGuide = [
            'single' => '"single": 4 phương án, đúng 1. answer là chỉ số (0-3) của phương án đúng.',
            'multiple' => '"multiple": 4-5 phương án, có 2-3 phương án đúng. answer là mảng chỉ số, ví dụ [0,2].',
            'truefalse' => '"truefalse": một mệnh đề để học sinh nhận định Đúng/Sai. answer là true hoặc false. Không có options.',
            'short' => '"short": câu điền đáp án ngắn (một số, một từ, một cụm từ). answer là mảng các cách viết được chấp nhận, ví dụ ["16", "16 con"]. Không có options.',
            'essay' => '"essay": câu tự luận ngắn. answer là chuỗi tiêu chí chấm theo thang 10 (liệt kê ý và số điểm). Không có options.',
        ];
        $sys = ai_base_rules() . "\nBạn là giáo viên giỏi" . ($subject ? " môn $subject" : '') . ($grade ? " $grade" : '') . ", chuyên ra đề kiểm tra chất lượng cao.\n"
            . "Yêu cầu chất lượng:\n- Câu hỏi bám sát nội dung nguồn, chính xác tuyệt đối về kiến thức; không hỏi chi tiết vụn vặt.\n"
            . "- Phương án nhiễu hợp lý (là lỗi sai học sinh hay mắc), độ dài tương đương đáp án đúng; không dùng 'Tất cả các đáp án trên'.\n"
            . "- Đáp án đúng phân bố đều ở các vị trí A, B, C, D.\n- Mỗi câu có lời giải ngắn gọn, giải thích vì sao đúng.\n"
            . "- Không đánh số câu, không ghi A./B. trước phương án.\n- Công thức viết LaTeX trong \$…\$ (cả trong phương án và lời giải). Trong JSON phải nhân đôi dấu gạch chéo: \"\$\\\\frac{1}{2}\$\".\n"
            . "- Với câu hỏi về đồ thị hàm số, có thể chèn [[graph f=<biểu thức>; x=<a>:<b>]] vào nội dung câu hỏi.\n"
            . "- Mỗi câu ghi level = mức độ nhận thức: nb (nhận biết), th (thông hiểu), vd (vận dụng), vdc (vận dụng cao); hint = một gợi ý ngắn giúp học sinh tự nghĩ ra, không nói ra đáp án.\n"
            . "Các dạng câu được phép:\n- " . implode("\n- ", array_map(fn($t) => $typeGuide[$t], $want)) . "\n"
            . 'Trả về JSON đúng cấu trúc: {"questions":[{"type":"...","content":"...","options":["..."],"answer":...,"difficulty":"easy|medium|hard","level":"nb|th|vd|vdc","topic":"chủ đề ngắn","hint":"gợi ý ngắn, không lộ đáp án","explanation":"..."}]}';
        $diffText = ['mixed' => 'trộn mức độ: khoảng 40% dễ (nhận biết), 40% vừa (thông hiểu), 20% khó (vận dụng)', 'easy' => 'mức dễ (nhận biết)', 'medium' => 'mức vừa (thông hiểu)', 'hard' => 'mức khó (vận dụng, vận dụng cao)'][$diff];
        $prompt = "Hãy soạn đúng $count câu hỏi, $diffText, chỉ dùng các dạng: " . implode(', ', $want) . ".\n"
            . ($def['topic'] ? 'Chủ đề: ' . $def['topic'] . "\n" : '') . "\nNỘI DUNG NGUỒN:\n" . $source;
        try {
            $r = ai_call('qgen', $sys, [['role' => 'user', 'text' => $prompt, 'files' => $files]], ['json' => true, 'temperature' => 0.7, 'max_tokens' => 8192, 'timeout' => 150]);
            $j = ai_json($r['text']);
            $list = isset($j['questions']) ? (array)$j['questions'] : (array_keys($j) === range(0, count($j) - 1) ? $j : []);
            $out = [];
            foreach ($list as $x) if (is_array($x) && ($d = ai_to_question($x, $def))) $out[] = $d;
            if (!$out) json_out(['ok' => false, 'error' => 'AI chưa tạo được câu hỏi hợp lệ. Hãy bấm tạo lại hoặc bổ sung nội dung nguồn.']);
            $token = bin2hex(random_bytes(8));
            $_SESSION['aigen'] = [$token => $out];
            $view = [];
            foreach ($out as $i => $d) {
                $q = $d + ['id' => 0];
                $view[] = ['i' => $i, 'type' => $d['type'], 'type_label' => $types[$d['type']][0], 'content' => $d['content'], 'options' => q_options($q),
                    'correct' => in_array($d['type'], ['single', 'multiple', 'truefalse'], true) ? array_map('intval', (array)q_answer($q)) : [],
                    'answer' => in_array($d['type'], ['short', 'essay'], true) ? answer_text($q) : '', 'difficulty' => $d['difficulty'],
                    'difficulty_label' => difficulty_label($d['difficulty']), 'topic' => (string)$d['topic'], 'explanation' => (string)$d['explanation']];
            }
            json_out(['ok' => true, 'token' => $token, 'questions' => $view, 'ms' => $r['ms'], 'dropped' => count($list) - count($out)]);
        } catch (RuntimeException $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()]);
        }
    }

    if ($action === 'save') {
        $set = $_SESSION['aigen'][input('token')] ?? null;
        if (!$set) { flash('error', 'Phiên tạo câu hỏi đã hết hạn. Hãy tạo lại.'); redirect(url('t_aigen')); }
        $pick = array_values(array_unique(array_map('intval', (array)($_POST['pick'] ?? []))));
        $quiz = input_int('quiz');
        if ($quiz && !in_array($quiz, $quizIds, true)) $quiz = 0;
        $n = 0;
        $sort = $quiz ? (int)val('SELECT COALESCE(MAX(sort_order), 0) FROM lesson_questions WHERE lesson_id = ?', [$quiz]) : 0;
        foreach ($pick as $i) {
            if (!isset($set[$i])) continue;
            $qid = insert('questions', $set[$i] + ['owner_id' => $u['id']]);
            if ($quiz) insert('lesson_questions', ['lesson_id' => $quiz, 'question_id' => $qid, 'sort_order' => ++$sort, 'points' => 1]);
            $n++;
        }
        unset($_SESSION['aigen']);
        if (!$n) { flash('error', 'Bạn chưa chọn câu hỏi nào để lưu.'); redirect(url('t_aigen')); }
        flash('success', "Đã lưu $n câu hỏi do AI soạn vào ngân hàng" . ($quiz ? ' và thêm vào bài kiểm tra.' : '.'));
        redirect($quiz ? url('t_lesson', ['id' => $quiz]) : url('t_questions'));
    }
    redirect(url('t_aigen'));
}

$preLesson = input_int('lesson');
$preQuiz = input_int('quiz');
$pre = $preLesson ? row('SELECT co.subject_id, co.grade_id, l.title FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id JOIN courses co ON co.id = ch.course_id WHERE l.id = ?', [$preLesson]) : null;
$subjects = rows('SELECT id, name FROM subjects ORDER BY sort_order, name');
$grades = rows('SELECT id, name FROM grades ORDER BY sort_order');
$byCourse = [];
foreach ($sources as $s) $byCourse[$s['course_title']][] = $s;
$qByCourse = [];
foreach ($quizzes as $s) $qByCourse[$s['course_title']][] = $s;
$ready = ai_ready();

app_start('AI soạn câu hỏi', 't_questions');
page_head('AI soạn câu hỏi', 'Chọn bài giảng (AI đọc cả slide / tài liệu PDF) hoặc nhập chủ đề — AI soạn câu hỏi kèm đáp án và lời giải để bạn duyệt',
    '<a class="btn btn-ghost" href="' . e(url('t_questions')) . '">' . icon('database') . 'Ngân hàng câu hỏi</a>',
    crumbs(['Ngân hàng câu hỏi' => url('t_questions'), 'AI soạn câu hỏi' => null]));
?>
<?php if (!$ready): ?>
  <div class="alert alert-info" data-anim><?= icon('info') ?><span><?= e(ai_off_message($u)) ?><?php if ($isAdmin): ?> <a href="<?= e(url('a_settings')) ?>#ai">Mở cài đặt AI</a><?php endif; ?></span></div><div class="mt-2"></div>
<?php endif; ?>
<div class="grid aigen-grid">
  <form class="card card-pad form" data-aigen data-no-loading data-url="<?= e(url('t_aigen')) ?>" novalidate>
    <div class="field"><label for="lesson">Bài giảng làm nguồn</label>
      <select id="lesson" name="lesson">
        <option value="">Không chọn — dùng chủ đề / nội dung bên dưới</option>
        <?php foreach ($byCourse as $c => $ls): ?><optgroup label="<?= e($c) ?>"><?php foreach ($ls as $s): ?><option value="<?= (int)$s['id'] ?>"<?= $preLesson === (int)$s['id'] ? ' selected' : '' ?>><?= e(lesson_type_label($s['type']) . ' · ' . $s['title']) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?>
      </select>
      <span class="hint">AI đọc nội dung bài đọc, ghi chú và tệp PDF (slide, phiếu bài tập) của bài giảng.</span>
    </div>
    <div class="field"><label for="text">Chủ đề, nội dung hoặc yêu cầu thêm</label>
      <textarea id="text" name="text" style="min-height:150px" placeholder="VD: Hệ hai phương trình bậc nhất hai ẩn — giải bằng phương pháp thế và cộng đại số, bài toán thực tế. Ưu tiên dạng đề thi vào lớp 10.&#10;&#10;Hoặc dán nguyên văn một đoạn sách giáo khoa / tài liệu."></textarea>
    </div>
    <div class="field"><span class="label">Dạng câu hỏi</span>
      <div class="chips">
        <?php foreach ($types as $k => [$lbl, $ic]): ?><label class="chip"><input type="checkbox" name="types[]" value="<?= $k ?>"<?= in_array($k, ['single', 'truefalse'], true) ? ' checked' : '' ?>><span><?= icon($ic) ?><?= e($lbl) ?></span></label><?php endforeach; ?>
      </div>
    </div>
    <div class="form-row">
      <div class="field"><label for="count">Số câu</label><input id="count" type="number" name="count" min="1" max="20" value="8"></div>
      <div class="field"><label for="difficulty">Mức độ</label><select id="difficulty" name="difficulty"><option value="mixed">Trộn (dễ · vừa · khó)</option><option value="easy">Dễ — nhận biết</option><option value="medium">Vừa — thông hiểu</option><option value="hard">Khó — vận dụng</option></select></div>
    </div>
    <div class="form-row">
      <div class="field"><label for="subject_id">Môn</label><select id="subject_id" name="subject_id"><option value="">Theo bài giảng</option><?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"<?= $pre && (int)$pre['subject_id'] === (int)$s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="grade_id">Khối</label><select id="grade_id" name="grade_id"><option value="">Theo bài giảng</option><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"<?= $pre && (int)$pre['grade_id'] === (int)$g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?></option><?php endforeach; ?></select></div>
    </div>
    <div class="field"><label for="topic">Tên chủ đề (để lọc trong ngân hàng)</label><input id="topic" type="text" name="topic" maxlength="120" value="<?= e($pre['title'] ?? '') ?>" placeholder="VD: Hệ phương trình"></div>
    <button class="btn btn-ai btn-lg btn-block" type="submit"<?= $ready ? '' : ' disabled' ?>><?= icon('sparkle') ?>Tạo câu hỏi bằng AI</button>
    <p class="small muted" style="margin:0;text-align:center">Thường mất 10–40 giây. Luôn kiểm tra lại trước khi dùng.</p>
  </form>

  <section class="stack">
    <div class="card aigen-empty" data-aigen-empty>
      <div class="ai-orb lg"><?= icon('sparkle') ?></div>
      <h3>Câu hỏi AI soạn sẽ hiện ở đây</h3>
      <p class="muted small">Bạn duyệt từng câu, bỏ chọn câu chưa ưng, rồi lưu vào ngân hàng hoặc thêm thẳng vào bài kiểm tra.</p>
    </div>
    <div class="card aigen-loading" data-aigen-loading hidden>
      <div class="ai-thinking"><span></span><span></span><span></span></div>
      <b>AI đang đọc bài giảng và soạn câu hỏi…</b>
      <span class="muted small" data-aigen-timer>0 giây</span>
    </div>
    <form method="post" data-aigen-result hidden>
      <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="token" value="">
      <div class="card card-pad row-between" style="position:sticky;top:84px;z-index:5">
        <div><b data-aigen-count>0</b> câu đã chọn <span class="muted small" data-aigen-meta></span></div>
        <div class="row">
          <select name="quiz" class="select-sm" aria-label="Thêm vào bài kiểm tra">
            <option value="">Chỉ lưu vào ngân hàng</option>
            <?php foreach ($qByCourse as $c => $ls): ?><optgroup label="<?= e($c) ?>"><?php foreach ($ls as $s): ?><option value="<?= (int)$s['id'] ?>"<?= $preQuiz === (int)$s['id'] ? ' selected' : '' ?>>+ <?= e($s['title']) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?>
          </select>
          <button class="btn btn-primary" type="submit"><?= icon('check') ?>Lưu câu đã chọn</button>
        </div>
      </div>
      <div class="stack mt-2" data-aigen-list></div>
    </form>
  </section>
</div>
<?php app_end();
