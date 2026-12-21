<?php
/** Soạn / sửa đoạn văn hoặc bài nghe dùng chung, xem các câu hỏi đi kèm */
$u = require_role('teacher', 'admin');
$id = input_int('id');
if ($id) {
    $p = row('SELECT * FROM passages WHERE id = ?', [$id]);
    if (!$p || ($u['role'] !== 'admin' && (int)$p['owner_id'] !== (int)$u['id'])) { http_response_code(404); render_error(404, 'Không tìm thấy hoặc bạn không có quyền sửa.'); return; }
} else {
    $p = ['id' => 0, 'title' => '', 'kind' => input('kind') === 'text' ? 'text' : 'audio', 'content' => '', 'audio_url' => '', 'transcript' => '', 'play_limit' => 2,
          'subject_id' => val('SELECT subject_id FROM questions WHERE owner_id = ? ORDER BY id DESC LIMIT 1', [$u['id']]) ?: null, 'grade_id' => null];
}
$errors = [];
if (is_post()) {
    verify_csrf();
    if (input('action') === 'delete' && $id) {
        q('UPDATE questions SET passage_id = NULL WHERE passage_id = ?', [$id]);
        if ($p['audio_url'] && str_starts_with((string)$p['audio_url'], 'uploads/')) delete_upload($p['audio_url']);
        q('DELETE FROM passages WHERE id = ?', [$id]);
        flash('success', 'Đã xóa. Các câu hỏi đi kèm vẫn còn trong ngân hàng.');
        redirect(url('t_passages'));
    }
    $data = [
        'title' => mb_substr(trim((string)input('title')), 0, 160),
        'kind' => input('kind') === 'text' ? 'text' : 'audio',
        'content' => trim((string)($_POST['content'] ?? '')) ?: null,
        'transcript' => trim(str_replace("\r\n", "\n", (string)($_POST['transcript'] ?? ''))) ?: null,
        'play_limit' => max(0, min(5, input_int('play_limit'))),
        'subject_id' => input_int('subject_id') ?: null,
        'grade_id' => input_int('grade_id') ?: null,
    ];
    if ($data['title'] === '') $errors['title'] = 'Nhập tên (VD: Listening Part 1, Reading Part 3).';
    $audio = $p['audio_url'];
    if ($data['kind'] === 'audio') {
        $link = trim((string)input('audio_link'));
        if (!empty($_FILES['audio']['name'])) {
            try { $new = passage_save_audio($_FILES['audio']); if ($audio && str_starts_with((string)$audio, 'uploads/')) delete_upload($audio); $audio = $new; }
            catch (RuntimeException $e) { $errors['audio'] = $e->getMessage(); }
        } elseif ($link !== '') {
            if (!preg_match('~^https://\S+$~i', $link)) $errors['audio'] = 'Liên kết âm thanh phải bắt đầu bằng https://';
            else $audio = mb_substr($link, 0, 255);
        } elseif (input('remove_audio')) {
            if ($audio && str_starts_with((string)$audio, 'uploads/')) delete_upload($audio);
            $audio = null;
        }
        if (!$audio && !$data['transcript'] && !isset($errors['audio'])) $errors['audio'] = 'Tải tệp âm thanh lên hoặc nhập lời thoại để máy đọc.';
    } else {
        if (!$data['content']) $errors['content'] = 'Nhập nội dung đoạn văn.';
    }
    $data['audio_url'] = $data['kind'] === 'audio' ? ($audio ?: null) : null;
    if (!$errors) {
        $data['updated_at'] = date('Y-m-d H:i:s');
        if ($id) update('passages', $data, 'id = ?', [$id]);
        else { $data['owner_id'] = $u['id']; $id = insert('passages', $data); }
        flash('success', 'Đã lưu.');
        redirect(url('t_passage', ['id' => $id]));
    }
    $p = array_merge($p, $data);
}
$subjects = rows('SELECT id, name FROM subjects ORDER BY sort_order, name');
$grades = rows('SELECT id, name FROM grades ORDER BY sort_order');
$qs = $id ? rows('SELECT * FROM questions WHERE passage_id = ? ORDER BY id', [$id]) : [];
$types = question_types();

app_start($id ? 'Sửa ' . ($p['kind'] === 'audio' ? 'bài nghe' : 'đoạn văn') : 'Thêm đoạn văn / bài nghe', 't_questions');
page_head($id ? e($p['title']) : ($p['kind'] === 'audio' ? 'Thêm bài nghe' : 'Thêm đoạn văn'), 'Dùng chung cho nhiều câu hỏi: hiện bên cạnh câu hỏi khi học sinh làm bài', '',
    crumbs(['Ngân hàng câu hỏi' => url('t_questions'), 'Đoạn văn & bài nghe' => url('t_passages'), $id ? 'Sửa' : 'Thêm mới' => null]));
?>
<div class="grid g-main">
  <form method="post" enctype="multipart/form-data" class="card card-pad form" data-anim novalidate>
    <?= csrf_field() ?>
    <div class="field"><span class="label">Loại</span>
      <div class="segmented"><label><input type="radio" name="kind" value="audio"<?= $p['kind'] === 'audio' ? ' checked' : '' ?>><span><?= icon('headphones') ?>Bài nghe</span></label><label><input type="radio" name="kind" value="text"<?= $p['kind'] === 'text' ? ' checked' : '' ?>><span><?= icon('book-open') ?>Đoạn văn (đọc hiểu)</span></label></div>
    </div>
    <div class="field<?= isset($errors['title']) ? ' has-error' : '' ?>"><label for="title">Tên</label><input id="title" name="title" value="<?= e($p['title']) ?>" maxlength="160" placeholder="VD: KET Listening – Part 1" required><?php if (isset($errors['title'])): ?><span class="error-text"><?= e($errors['title']) ?></span><?php endif; ?></div>
    <div class="form-row">
      <div class="field"><label for="subject_id">Môn học</label><select id="subject_id" name="subject_id"><option value="">Chọn môn</option><?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"<?= (int)$p['subject_id'] === (int)$s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="grade_id">Khối</label><select id="grade_id" name="grade_id"><option value="">Mọi khối</option><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"<?= (int)$p['grade_id'] === (int)$g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?></option><?php endforeach; ?></select></div>
    </div>

    <div data-show-for="kind:audio" class="stack" style="gap:14px">
      <div class="field<?= isset($errors['audio']) ? ' has-error' : '' ?>">
        <span class="label">Tệp âm thanh</span>
        <?php if ($p['audio_url']): ?><div class="row" style="gap:10px"><audio controls preload="none" src="<?= e(asset_url_of((string)$p['audio_url'])) ?>" style="height:40px;max-width:100%"></audio><label class="small"><input type="checkbox" name="remove_audio" value="1"> Bỏ tệp này (dùng máy đọc)</label></div><?php endif; ?>
        <label class="dropzone" style="min-height:90px"><input type="file" name="audio" accept=".mp3,.m4a,.aac,.ogg,.oga,.wav,.webm,.opus,audio/*"><?= icon('upload') ?> <b>Chọn hoặc kéo thả tệp mp3, m4a, wav, ogg…</b><br><small class="muted">hoặc dán liên kết https:// bên dưới</small> <span class="file-chosen small"></span></label>
        <input type="url" name="audio_link" placeholder="https://… (liên kết trực tiếp tới tệp âm thanh)" value="">
        <?php if (isset($errors['audio'])): ?><span class="error-text"><?= e($errors['audio']) ?></span><?php endif; ?>
      </div>
      <div class="field"><label for="transcript">Lời thoại (tapescript)</label>
        <textarea id="transcript" name="transcript" style="min-height:200px;font-family:inherit" placeholder="Mỗi lượt nói một dòng, tên người nói đứng đầu:&#10;Woman: Hi Tom, are you going to the sports centre today?&#10;Man: Yes, I'm going at half past four.&#10;&#10;Chưa có tệp âm thanh thì máy sẽ đọc lời thoại này (giọng nam / nữ theo tên người nói)."><?= e((string)$p['transcript']) ?></textarea>
        <span class="hint">Học sinh chỉ xem được lời thoại sau khi nộp bài. Người nói tên Woman, Girl, Mum, Mrs… đọc giọng nữ; Man, Boy, Dad, Mr… đọc giọng nam.</span></div>
      <div class="field" style="max-width:260px"><label for="play_limit">Số lần được nghe khi làm bài</label><select id="play_limit" name="play_limit"><?php foreach ([2 => '2 lần (như thi thật)', 1 => '1 lần', 3 => '3 lần', 0 => 'Không giới hạn'] as $k => $lbl): ?><option value="<?= $k ?>"<?= (int)$p['play_limit'] === $k ? ' selected' : '' ?>><?= $lbl ?></option><?php endforeach; ?></select></div>
    </div>

    <div class="field<?= isset($errors['content']) ? ' has-error' : '' ?>">
      <label for="content"><span data-show-for="kind:text">Nội dung đoạn văn</span><span data-show-for="kind:audio">Hướng dẫn / nội dung hiện kèm bài nghe (không bắt buộc)</span></label>
      <textarea id="content" name="content" data-math style="min-height:220px" placeholder="Dán đoạn văn, thông báo, email… Có thể chèn ảnh: ![](đường dẫn ảnh)"><?= e((string)$p['content']) ?></textarea>
      <?php if (isset($errors['content'])): ?><span class="error-text"><?= e($errors['content']) ?></span><?php endif; ?>
    </div>
    <div class="row">
      <button class="btn btn-primary"><?= icon('check') ?>Lưu</button>
    </div>
  </form>

  <aside class="stack">
    <?php if ($id): ?>
      <form method="post" class="card card-pad row-between" data-anim data-confirm="Xóa đoạn văn / bài nghe này? Các câu hỏi đi kèm vẫn được giữ trong ngân hàng." data-danger><?= csrf_field() ?><span class="small muted">Không dùng nữa?</span><button class="btn btn-sm btn-ghost c-red" name="action" value="delete"><?= icon('trash') ?>Xóa</button></form>
      <section class="card card-pad" data-anim><h2 class="card-title"><?= icon('eye') ?> Học sinh thấy như sau</h2><?= passage_html($p, ['free' => true, 'key' => 'tp']) ?></section>
      <section class="card" data-anim>
        <div class="card-head"><h2 class="card-title" style="margin:0">Câu hỏi đi kèm (<?= count($qs) ?>)</h2><a class="btn btn-sm btn-primary" href="<?= e(url('t_question', ['passage' => $id])) ?>"><?= icon('plus') ?>Thêm câu</a></div>
        <?php if (!$qs): ?><p class="card-body muted small">Chưa có câu hỏi. Bấm <b>Thêm câu</b> để soạn câu hỏi cho <?= $p['kind'] === 'audio' ? 'bài nghe' : 'đoạn văn' ?> này. Khi đưa câu vào bài kiểm tra hoặc đề, hệ thống tự xếp các câu cùng nhóm liền nhau.</p>
        <?php else: ?><div class="list"><?php foreach ($qs as $i => $q): ?>
          <a class="list-item" href="<?= e(url('t_question', ['id' => $q['id']])) ?>"><span class="qnum sm"><?= $i + 1 ?></span><span class="meta"><b class="ellipsis"><?= e(mb_strimwidth(trim(strip_tags((string)$q['content'])), 0, 80, '…')) ?></b><small><?= e($types[$q['type']][0] ?? $q['type']) ?><?= $q['topic'] ? ' · ' . e($q['topic']) : '' ?></small></span><?= icon('chevron-right') ?></a>
        <?php endforeach; ?></div><?php endif; ?>
      </section>
    <?php else: ?>
      <div class="card card-pad small muted" style="line-height:1.7" data-anim>
        <b style="color:var(--ink)">Cách dùng</b><br>
        1. Tạo bài nghe (tải mp3 hoặc dán lời thoại) hoặc đoạn văn.<br>
        2. Bấm <b>Thêm câu</b> để soạn các câu hỏi của nhóm (trắc nghiệm, điền từ…).<br>
        3. Đưa các câu vào bài kiểm tra hoặc đề thi như bình thường. Khi làm bài, đoạn văn / bài nghe hiện bên trái, câu hỏi bên phải; bài nghe giới hạn số lần nghe.
      </div>
    <?php endif; ?>
  </aside>
</div>
<?= math_dialogs() ?>
<?php app_end();
