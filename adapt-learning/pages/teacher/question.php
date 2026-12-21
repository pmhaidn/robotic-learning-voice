<?php
/** Soạn / sửa một câu hỏi trong ngân hàng */
$u = require_role('teacher', 'admin');
$id = input_int('id');
if ($id) {
    $q = row('SELECT * FROM questions WHERE id = ?', [$id]);
    if (!$q || !can_manage_question($u, $q)) { http_response_code(404); render_error(404, 'Câu hỏi không tồn tại hoặc bạn không có quyền sửa.'); return; }
} else {
    $q = ['id' => 0, 'type' => 'single', 'content' => '', 'options' => json_encode(['', '', '', '']), 'answer' => 'null', 'explanation' => '', 'topic' => input('topic'),
          'difficulty' => 'medium', 'cog_level' => null, 'hint' => '', 'subject_id' => input_int('subject') ?: null, 'grade_id' => input_int('grade') ?: null, 'passage_id' => input_int('passage') ?: null];
    if ($q['passage_id'] && ($pp = passage((int)$q['passage_id']))) { $q['subject_id'] = $q['subject_id'] ?: $pp['subject_id']; $q['grade_id'] = $q['grade_id'] ?: $pp['grade_id']; }
    if (!$q['subject_id'] && $u['role'] === 'teacher') {
        $q['subject_id'] = val('SELECT subject_id FROM questions WHERE owner_id = ? ORDER BY id DESC LIMIT 1', [$u['id']])
            ?: val('SELECT subject_id FROM classes WHERE teacher_id = ? AND subject_id IS NOT NULL ORDER BY id DESC LIMIT 1', [$u['id']]);
    }
}
$errors = [];
if (is_post()) {
    verify_csrf();
    [$data, $errors] = question_from_input($_POST);
    $data['real_life'] = isset($_POST['real_life']) ? 1 : 0;
    $data['cog_auto'] = $data['cog_level'] ? 0 : 1;
    if (qsets_on()) { $sid = input_int('set_id'); $data['set_id'] = ($sid && ($qs = qset($sid)) && can_manage_qset($u, $qs)) ? $sid : null; }
    if (!$errors) {
        if ($id) {
            update('questions', $data, 'id = ?', [$id]);
        } else {
            $data['owner_id'] = $u['id'];
            $id = insert('questions', $data);
        }
        $msg = 'Đã lưu câu hỏi.';
        if (!$data['cog_level'] || trim((string)$data['topic']) === '') {
            // Giáo viên không chọn mức hoặc chưa ghi chủ đề: hệ thống tự phân loại (AI nếu đã bật) — mức nhận thức + chương
            $one = row('SELECT id, type, content, options, explanation, difficulty, cog_level FROM questions WHERE id = ?', [$id]);
            $res = cog_classify([$one]);
            cog_apply($res);
            $r = $res[$id];
            $how = $r['by'] === 'ai' ? ' (AI phân loại' . ($r['why'] ? ': ' . $r['why'] : '') . ')' : ' (nhận diện tự động)';
            if (!$data['cog_level']) $msg .= ' Hệ thống xếp vào mức ' . cog_label($r['cog']) . ($r['real'] ? ' · bài toán thực tiễn' : '');
            if (trim((string)$data['topic']) === '') $msg .= !empty($r['topic']) ? ' · thuộc chương "' . $r['topic'] . '"' : ' · chưa nhận ra chương, thầy cô ghi thêm chủ đề để câu được đưa vào bài luyện tập';
            $msg .= $how . '.';
        }
        flash('success', $msg);
        if (input('after') === 'new') redirect(url('t_question', array_filter(['subject' => $data['subject_id'], 'grade' => $data['grade_id'], 'topic' => $data['topic'], 'passage' => $data['passage_id'], 'set' => $data['set_id'] ?? null])));
        if ($data['passage_id']) redirect(url('t_passage', ['id' => $data['passage_id']]));
        redirect(url('t_questions', array_filter(['set' => $data['set_id'] ?? null])));
    }
    $q = array_merge($q, $data, ['options' => json_encode(array_values((array)($_POST['options'] ?? [])), JSON_UNESCAPED_UNICODE)]);
    $postedCorrect = array_map('intval', (array)($_POST['correct'] ?? []));
}

$opts = in_array($q['type'], ['truefalse', 'code', 'essay', 'speaking'], true) ? ['', '', '', ''] : (json_decode((string)$q['options'], true) ?: ['', '', '', '']);
if (!array_is_list_compat($opts)) $opts = ['', '', '', ''];
while (count($opts) < 4) $opts[] = '';
$ans = json_decode((string)$q['answer'], true);
$correct = $postedCorrect ?? array_map('intval', in_array($q['type'], ['single', 'multiple'], true) ? (array)$ans : []);
$tf = $q['type'] === 'truefalse' ? (int)$ans : 0;
$rubric = in_array($q['type'], ['essay', 'speaking'], true) ? (string)$ans : (string)($_POST['rubric'] ?? '');
$sc = $q['type'] === 'speaking' ? speaking_config($q) : ['max_sec' => 60, 'lang' => 'en-GB'];
$plist = rows('SELECT id, title, kind FROM passages' . ($u['role'] === 'admin' ? '' : ' WHERE owner_id = ' . (int)$u['id']) . ' ORDER BY id DESC LIMIT 300');
if (!empty($q['passage_id']) && !in_array((int)$q['passage_id'], array_map('intval', array_column($plist, 'id')), true) && ($pp = passage((int)$q['passage_id']))) $plist[] = $pp;
$accepted = $q['type'] === 'short' ? implode("\n", (array)$ans) : (string)($_POST['accepted'] ?? '');
$GLOBALS['NEED_CODE'] = true;
$cc = $q['type'] === 'code' ? code_config($q) : ['starter' => "n = int(input())\n", 'time_ms' => 2000, 'tests' => [['in' => '', 'out' => '', 'hidden' => false, 'pts' => 1], ['in' => '', 'out' => '', 'hidden' => true, 'pts' => 1]]];
if (is_post() && ($_POST['type'] ?? '') === 'code' && $errors) {
    $cc = code_config(['options' => $data['options'] ?? '']);
    if (!$cc['tests']) $cc['tests'] = [['in' => '', 'out' => '', 'hidden' => false, 'pts' => 1]];
}
$solution = $q['type'] === 'code' ? (string)$ans : (string)($_POST['solution'] ?? '');
$subjects = rows('SELECT id, name FROM subjects ORDER BY sort_order, name');
$grades = rows('SELECT id, name FROM grades ORDER BY sort_order');
// Gợi ý chủ đề: các chương của khóa Toán trước (đúng tên để câu hỏi tự vào bài luyện tập), rồi các chủ đề khác đã có
$topics = array_values(array_unique(array_merge(array_keys(math_topics()), array_column(rows("SELECT DISTINCT topic FROM questions WHERE topic IS NOT NULL AND topic <> '' ORDER BY topic LIMIT 300"), 'topic'))));
$types = question_types();

app_start($id ? 'Sửa câu hỏi' : 'Soạn câu hỏi', 't_questions');
page_head($id ? 'Sửa câu hỏi' : 'Soạn câu hỏi mới', 'Hệ thống tự chấm theo đáp án bạn đánh dấu', '', crumbs(['Ngân hàng câu hỏi' => url('t_questions'), $id ? 'Sửa câu hỏi' : 'Câu mới' => null]));
?>
<form method="post" class="grid g-main" novalidate data-qeditor data-upload-url="<?= e(url('t_upload_image')) ?>">
  <?= csrf_field() ?>
  <div class="stack">
    <section class="card card-pad form" data-anim>
      <div class="field"><span class="label">Dạng câu hỏi</span>
        <div class="segmented" style="max-width:100%;overflow-x:auto">
          <?php foreach ($types as $k => [$lbl, $ic]): ?>
            <label><input type="radio" name="type" value="<?= $k ?>"<?= $q['type'] === $k ? ' checked' : '' ?>><span><?= icon($ic) ?><?= e($lbl) ?></span></label>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="field<?= isset($errors['content']) ? ' has-error' : '' ?>">
        <label for="content">Nội dung câu hỏi</label>
        <div class="math-sticky"><?= math_toolbar() ?></div>
        <textarea id="content" name="content" data-math style="min-height:130px;font-size:16px" placeholder="VD: Nghiệm của hệ $\begin{cases} x+y=5 \\ x-y=1 \end{cases}$ là:" required><?= e($q['content']) ?></textarea>
        <span class="hint">Thanh công cụ chèn vào ô đang chọn (câu hỏi, phương án, lời giải). Dán ảnh trực tiếp bằng Ctrl+V.</span>
        <?php if (isset($errors['content'])): ?><span class="error-text"><?= e($errors['content']) ?></span><?php endif; ?>
      </div>

      <div class="field<?= isset($errors['options']) || isset($errors['correct']) ? ' has-error' : '' ?>" data-show-for="type:single,multiple">
        <span class="label">Phương án trả lời <span class="muted small" data-show-for="type:single">· bấm vào chữ cái để chọn đáp án đúng</span><span class="muted small" data-show-for="type:multiple">· có thể chọn nhiều đáp án đúng</span></span>
        <div class="opt-list" data-opt-list>
          <?php foreach ($opts as $k => $o): ?>
            <div class="opt-row">
              <label class="opt-key" title="Đánh dấu đáp án đúng"><input type="checkbox" name="correct[]" value="<?= $k ?>"<?= in_array($k, $correct, true) ? ' checked' : '' ?>><span><?= chr(65 + $k) ?></span></label>
              <input type="text" name="options[]" data-math value="<?= e($o) ?>" placeholder="Phương án <?= chr(65 + $k) ?>" maxlength="500">
              <button type="button" class="btn btn-sm btn-icon btn-ghost" data-opt-remove aria-label="Bỏ phương án"><?= icon('x') ?></button>
            </div>
          <?php endforeach; ?>
        </div>
        <button type="button" class="btn btn-sm btn-ghost" data-opt-add style="align-self:flex-start"><?= icon('plus') ?>Thêm phương án</button>
        <?php foreach (['options', 'correct'] as $k): if (isset($errors[$k])): ?><span class="error-text"><?= e($errors[$k]) ?></span><?php endif; endforeach; ?>
      </div>

      <div class="field" data-show-for="type:truefalse">
        <span class="label">Đáp án đúng</span>
        <div class="segmented"><label><input type="radio" name="tf" value="0"<?= $tf === 0 ? ' checked' : '' ?>><span><?= icon('check') ?>Đúng</span></label><label><input type="radio" name="tf" value="1"<?= $tf === 1 ? ' checked' : '' ?>><span><?= icon('x') ?>Sai</span></label></div>
      </div>

      <div class="field<?= isset($errors['accepted']) ? ' has-error' : '' ?>" data-show-for="type:short">
        <label for="accepted">Các đáp án được chấp nhận (mỗi dòng một đáp án)</label>
        <textarea id="accepted" name="accepted" style="min-height:90px" placeholder="16&#10;16 con"><?= e($accepted) ?></textarea>
        <span class="hint">Khi chấm, hệ thống bỏ qua chữ hoa/thường, khoảng trắng thừa, và coi 1,5 = 1.5.</span>
        <?php if (isset($errors['accepted'])): ?><span class="error-text"><?= e($errors['accepted']) ?></span><?php endif; ?>
      </div>

      <div class="form-row" data-show-for="type:speaking">
        <div class="field"><label for="max_sec">Thời gian nói tối đa</label><select id="max_sec" name="max_sec"><?php foreach ([30 => '30 giây', 45 => '45 giây', 60 => '1 phút', 90 => '1 phút 30 giây', 120 => '2 phút', 180 => '3 phút'] as $k => $lbl): ?><option value="<?= $k ?>"<?= (int)$sc['max_sec'] === $k ? ' selected' : '' ?>><?= $lbl ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="speak_lang">Ngôn ngữ nói (để máy chép lời)</label><select id="speak_lang" name="speak_lang"><?php foreach (['en-GB' => 'Tiếng Anh (Anh)', 'en-US' => 'Tiếng Anh (Mỹ)', 'vi-VN' => 'Tiếng Việt'] as $k => $lbl): ?><option value="<?= $k ?>"<?= $sc['lang'] === $k ? ' selected' : '' ?>><?= $lbl ?></option><?php endforeach; ?></select></div>
      </div>
      <div class="field" data-show-for="type:essay,speaking">
        <label for="rubric">Đáp án mẫu / tiêu chí chấm (thang điểm 10)</label>
        <textarea id="rubric" name="rubric" data-math style="min-height:160px" placeholder="VD:&#10;- Đúng hình thức đoạn văn, đủ độ dài: 2 điểm&#10;- Nêu được nhân vật, tác phẩm: 1 điểm&#10;- Phân tích 2–3 chi tiết có dẫn chứng: 4 điểm&#10;- Cảm xúc, liên hệ bản thân: 2 điểm&#10;- Diễn đạt, chính tả: 1 điểm"><?= e($rubric) ?></textarea>
        <span class="hint"><?= icon('sparkle') ?> AI chấm bài của học sinh theo đúng các tiêu chí này, cho điểm và nhận xét. Giáo viên luôn có thể sửa lại điểm.</span>
      </div>

      <div class="code-admin" data-show-for="type:code" data-code-admin>
        <div class="form-row">
          <div class="field"><label for="starter">Code khởi đầu cho học sinh</label><textarea id="starter" name="starter" class="code-edit" spellcheck="false" rows="5"><?= e($cc['starter']) ?></textarea></div>
          <div class="field"><label for="solution">Lời giải mẫu <span class="muted">(chỉ giáo viên thấy, học sinh xem khi được công bố đáp án)</span></label><textarea id="solution" name="solution" class="code-edit" spellcheck="false" rows="5"><?= e($solution) ?></textarea></div>
        </div>
        <div class="field<?= isset($errors['tests']) ? ' has-error' : '' ?>">
          <div class="row-between"><span class="label">Bộ test <span class="muted small">· so khớp kết quả in ra (bỏ qua khoảng trắng cuối dòng)</span></span>
            <span class="row"><label class="small muted" for="time_ms">Giới hạn</label><select id="time_ms" name="time_ms" class="select-sm"><?php foreach ([1000, 2000, 3000, 5000] as $t): ?><option value="<?= $t ?>"<?= (int)$cc['time_ms'] === $t ? ' selected' : '' ?>><?= $t / 1000 ?> giây/test</option><?php endforeach; ?></select></span></div>
          <div class="test-list" data-test-list>
            <?php foreach ($cc['tests'] as $k => $t): ?>
              <div class="test-row">
                <span class="tr-no"><?= $k + 1 ?></span>
                <div><small>Dữ liệu vào (stdin)</small><textarea name="test_in[]" rows="2" spellcheck="false"><?= e($t['in']) ?></textarea></div>
                <div><small>Kết quả đúng (stdout)</small><textarea name="test_out[]" rows="2" spellcheck="false"><?= e($t['out']) ?></textarea></div>
                <div class="tr-opt"><select name="test_hidden[]" class="select-sm" aria-label="Loại test"><option value="0">Công khai</option><option value="1"<?= $t['hidden'] ? ' selected' : '' ?>>Ẩn</option></select>
                  <label class="small"><input type="number" name="test_pts[]" value="<?= e((string)(float)$t['pts']) ?>" min="0" step="0.5" aria-label="Điểm"> điểm</label>
                  <button type="button" class="btn btn-ghost btn-icon btn-sm" data-test-remove aria-label="Xóa test"><?= icon('trash') ?></button></div>
              </div>
            <?php endforeach; ?>
          </div>
          <?php if (isset($errors['tests'])): ?><span class="error-text"><?= e($errors['tests']) ?></span><?php endif; ?>
          <div class="row"><button type="button" class="btn btn-ghost btn-sm" data-test-add><?= icon('plus') ?>Thêm test</button>
            <button type="button" class="btn btn-outline btn-sm" data-test-gen><?= icon('play') ?>Sinh kết quả từ lời giải mẫu</button>
            <span class="small muted" data-test-status>Viết dữ liệu vào và lời giải mẫu, hệ thống chạy để điền kết quả đúng.</span></div>
          <span class="hint">Test <b>công khai</b> học sinh thấy dữ liệu và kết quả. Test <b>ẩn</b> chỉ thấy đúng/sai (kết quả đúng được mã hóa, không lộ ra trình duyệt). Chương trình nên đọc bằng <code>input()</code> và in bằng <code>print()</code>.</span>
        </div>
      </div>

      <div class="field">
        <label for="explanation">Lời giải / giải thích (học sinh xem sau khi nộp bài)</label>
        <textarea id="explanation" name="explanation" data-math style="min-height:100px" placeholder="Trình bày ngắn gọn vì sao đáp án đúng."><?= e($q['explanation']) ?></textarea>
      </div>
      <div class="field">
        <label for="hint">Gợi ý khi luyện tập <span class="muted">(không bắt buộc)</span></label>
        <textarea id="hint" name="hint" data-math style="min-height:64px" maxlength="2000" placeholder="Một câu gợi hướng suy nghĩ, không nói ra đáp án. Để trống thì học sinh có thể nhờ AI gợi ý."><?= e($q['hint'] ?? '') ?></textarea>
      </div>
    </section>
  </div>

  <aside class="stack">
    <section class="card qpreview-card" data-anim>
      <div class="card-head"><h2 class="card-title" style="margin:0"><?= icon('eye') ?> Xem trước</h2><span class="small muted">như học sinh thấy</span></div>
      <div class="card-body" data-qpreview></div>
    </section>
    <section class="card card-pad form" data-anim>
      <h2 class="card-title">Phân loại</h2>
      <div class="field"><span class="label">Độ khó</span>
        <div class="segmented"><?php foreach (['easy' => 'Dễ', 'medium' => 'Vừa', 'hard' => 'Khó'] as $k => $lbl): ?><label><input type="radio" name="difficulty" value="<?= $k ?>"<?= $q['difficulty'] === $k ? ' checked' : '' ?>><span><?= $lbl ?></span></label><?php endforeach; ?></div>
      </div>
      <div class="field"><label for="cog_level">Mức độ nhận thức</label><select id="cog_level" name="cog_level"><option value="">Chưa phân loại</option><?php foreach (cog_levels() as $k => $lbl): ?><option value="<?= $k ?>"<?= ($q['cog_level'] ?? '') === $k ? ' selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?></select><span class="hint">Để "Chưa phân loại" thì khi lưu, hệ thống tự xếp mức (dùng AI nếu đã bật) và chỉnh độ khó theo mức. Mức này quyết định câu được giao cho lớp Yếu, Trung bình, Khá hay Giỏi.<?= !empty($q['cog_auto']) && $q['cog_level'] ? ' <b>Hiện do ' . ((int)$q['cog_auto'] === 2 ? 'AI' : 'hệ thống') . ' xếp.</b>' : '' ?></span></div>
      <label class="switch"><input type="checkbox" name="real_life" value="1"<?= !empty($q['real_life']) ? ' checked' : '' ?>><span class="track"></span><span><b>Bài toán thực tiễn</b> <small class="muted">gắn với đời sống, đo đạc, tiền bạc…</small></span></label>
      <div class="field"><label for="subject_id">Môn học</label><select id="subject_id" name="subject_id"><option value="">Chọn môn</option><?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"<?= (int)$q['subject_id'] === (int)$s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="grade_id">Khối</label><select id="grade_id" name="grade_id"><option value="">Chọn khối</option><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"<?= (int)$q['grade_id'] === (int)$g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="passage_id">Đoạn văn / bài nghe dùng chung</label><select id="passage_id" name="passage_id"><option value="">Không dùng</option><?php foreach ($plist as $pp): ?><option value="<?= (int)$pp['id'] ?>"<?= (int)($q['passage_id'] ?? 0) === (int)$pp['id'] ? ' selected' : '' ?>><?= $pp['kind'] === 'audio' ? '🎧 ' : '📄 ' ?><?= e($pp['title']) ?></option><?php endforeach; ?></select><span class="hint">Câu đọc hiểu, nghe hiểu: chọn đoạn văn / bài nghe để hiện bên cạnh câu hỏi. <a href="<?= e(url('t_passages')) ?>">Quản lý đoạn văn, bài nghe</a></span></div>
      <div class="field"><label for="topic">Chủ đề</label><input id="topic" type="text" name="topic" list="topic-list" value="<?= e($q['topic']) ?>" maxlength="120" placeholder="Để trống: hệ thống tự nhận ra chương"><datalist id="topic-list"><?php foreach ($topics as $t): ?><option value="<?= e($t) ?>"><?php endforeach; ?></datalist></div>
      <?php if (qsets_on()): ?><div class="field"><label for="set_id">Thư mục câu hỏi</label><?= qset_select($u, (int)($q['set_id'] ?? 0) ?: input_int('set')) ?><span class="hint">Gom các câu của cùng một bài để chọn nhanh khi soạn bài kiểm tra.</span></div><?php endif; ?>
      <button class="btn btn-primary btn-block" type="submit" name="after" value="back"><?= icon('check') ?>Lưu câu hỏi</button>
      <button class="btn btn-outline btn-block" type="submit" name="after" value="new"><?= icon('plus') ?>Lưu và soạn câu tiếp</button>
      <a class="btn btn-ghost btn-block" href="<?= e(url('t_questions')) ?>">Hủy</a>
    </section>
    <div class="card card-pad small muted" data-anim style="line-height:1.7">
      <b style="color:var(--ink)">Mẹo</b><br>
      Chủ đề giúp tạo đề luyện tập theo chuyên đề và xếp loại năng lực học sinh theo từng mảng kiến thức.
    </div>
  </aside>
</form>
<?= math_dialogs() ?>
<?php app_end();
