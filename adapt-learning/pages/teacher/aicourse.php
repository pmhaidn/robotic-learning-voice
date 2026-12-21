<?php
/** Giáo viên AI: tạo khóa học tự động theo chương trình, duyệt khung, theo dõi AI soạn bài, duyệt từng bài */
$u = require_role('teacher', 'admin');
$isAdmin = $u['role'] === 'admin';
$id = input_int('id');
$co = $id ? row('SELECT co.*, s.name subject_name, g.name grade_name FROM courses co LEFT JOIN subjects s ON s.id = co.subject_id LEFT JOIN grades g ON g.id = co.grade_id WHERE co.id = ?', [$id]) : null;
if ($id && (!$co || (!$isAdmin && (int)$co['teacher_id'] !== (int)$u['id']))) { http_response_code(404); render_error(404, 'Khóa học không tồn tại hoặc bạn không có quyền.'); return; }
$self = $id ? url('t_aicourse', ['id' => $id]) : url('t_aicourse');

if (is_post()) {
    verify_csrf();
    $action = input('action');
    if ($action === 'create') {
        if (!ai_ready()) { flash('error', ai_off_message($u)); redirect($self); }
        $sid = input_int('subject_id'); $gid = input_int('grade_id');
        if (!$sid || !$gid) { flash('error', 'Hãy chọn môn và khối.'); redirect($self); }
        $plan = ['series' => array_key_exists(input('series'), aic_series()) ? input('series') : '', 'scope' => array_key_exists(input('scope'), aic_scopes()) ? input('scope') : 'year',
            'topic' => mb_substr(input('topic'), 0, 200), 'per_chapter' => max(2, min(8, input_int('per_chapter', 4))), 'quiz' => isset($_POST['quiz']), 'level' => input('level') === 'nang_cao' ? 'nang_cao' : 'chuan',
            'note' => mb_substr(trim((string)($_POST['note'] ?? '')), 0, 1000)];
        $name = (string)val('SELECT name FROM subjects WHERE id = ?', [$sid]) . ' ' . preg_replace('/^Lớp\s*/u', '', (string)val('SELECT name FROM grades WHERE id = ?', [$gid]));
        $cid = insert('courses', ['title' => 'Khóa học AI · ' . $name, 'subject_id' => $sid, 'grade_id' => $gid, 'teacher_id' => $u['id'], 'status' => 'draft', 'sequential' => 1, 'ai_plan' => json_encode($plan, JSON_UNESCAPED_UNICODE), 'ai_status' => 'outline']);
        aic_enqueue('outline', $cid, null, (int)$u['id']);
        redirect(url('t_aicourse', ['id' => $cid]));
    }
    if (!$co) redirect($self);
    if ($action === 'work') { // trình duyệt gọi liên tục để AI làm từng việc
        $job = aic_work($id);
        $co = row('SELECT * FROM courses WHERE id = ?', [$id]);
        $cnt = row("SELECT SUM(status = 'done') done, SUM(status IN ('pending','running')) todo, SUM(status = 'error') err, COUNT(*) total FROM ai_jobs WHERE course_id = ?", [$id]);
        json_out(['ok' => true, 'status' => $co['ai_status'], 'done' => (int)$cnt['done'], 'todo' => (int)$cnt['todo'], 'err' => (int)$cnt['err'], 'total' => (int)$cnt['total'],
            'last' => $job ? ['kind' => $job['kind'], 'lesson' => $job['lesson_id'] ? (string)val('SELECT title FROM lessons WHERE id = ?', [$job['lesson_id']]) : '', 'status' => $job['status'], 'error' => $job['error']] : null]);
    }
    if ($action === 'build') { // giáo viên duyệt khung → tạo bài và cho AI soạn
        $chs = [];
        foreach ((array)($_POST['ch'] ?? []) as $ci => $title) {
            $title = trim((string)$title);
            if ($title === '') continue;
            $ls = [];
            foreach ((array)($_POST['ls'][$ci] ?? []) as $li => $lt) {
                $lt = trim((string)$lt);
                if ($lt !== '') $ls[] = ['title' => mb_substr($lt, 0, 160), 'objectives' => mb_substr(trim((string)($_POST['obj'][$ci][$li] ?? '')), 0, 600)];
            }
            if ($ls) $chs[] = ['title' => mb_substr($title, 0, 160), 'lessons' => $ls];
        }
        if (!$chs) { flash('error', 'Khung khóa học chưa có bài nào.'); redirect($self); }
        if (trim(input('course_title')) !== '') q('UPDATE courses SET title = ? WHERE id = ?', [mb_substr(trim(input('course_title')), 0, 160), $id]);
        $plan = aic_plan($co);
        $plan['outline']['chapters'] = $chs;
        aic_save_plan($id, $plan);
        $n = aic_build_from_outline($id, ['chapters' => $chs], !empty($plan['quiz']), (int)$u['id']);
        flash('success', 'AI bắt đầu soạn ' . $n . ' bài. Cứ để trang này mở, các bài soạn xong sẽ lần lượt hiện ra để bạn duyệt.');
        redirect($self);
    }
    if ($action === 'redo_outline') {
        aic_enqueue('outline', $id, null, (int)$u['id']);
        q("UPDATE courses SET ai_status = 'outline' WHERE id = ?", [$id]);
        redirect($self);
    }
    $lid = input_int('lesson');
    $l = $lid ? row('SELECT l.* FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE l.id = ? AND ch.course_id = ?', [$lid, $id]) : null;
    if ($action === 'approve' && $l) {
        q("UPDATE lessons SET ai_review = 'approved', status = 'published' WHERE id = ?", [$l['id']]);
        aic_refresh_status($id);
        if (is_ajax()) json_out(['ok' => true]);
        flash('success', 'Đã duyệt bài "' . $l['title'] . '".');
    }
    if ($action === 'approve_chapter' || $action === 'approve_all') {
        $ids = array_map('intval', array_column(rows("SELECT l.id FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = ? AND l.ai_review = 'pending'" . ($action === 'approve_chapter' ? ' AND ch.id = ' . input_int('chapter') : '')
            . " AND NOT EXISTS (SELECT 1 FROM ai_jobs j WHERE j.lesson_id = l.id AND j.status IN ('pending','running','error'))", [$id]), 'id'));
        foreach ($ids as $x) q("UPDATE lessons SET ai_review = 'approved', status = 'published' WHERE id = ?", [$x]);
        aic_refresh_status($id);
        flash('success', 'Đã duyệt ' . count($ids) . ' bài.');
    }
    if ($action === 'redo' && $l) {
        aic_enqueue($l['type'] === 'quiz' ? 'quiz' : 'lesson', $id, (int)$l['id'], (int)$u['id']);
        q("UPDATE lessons SET ai_review = 'pending', status = 'draft' WHERE id = ?", [$l['id']]);
        q("UPDATE courses SET ai_status = 'generating' WHERE id = ?", [$id]);
        flash('success', 'AI đang soạn lại bài "' . $l['title'] . '".');
    }
    if ($action === 'publish') {
        q("UPDATE courses SET status = 'published', listed = ? WHERE id = ?", [isset($_POST['listed']) ? 1 : 0, $id]);
        if (!$co['ends_at']) update('courses', course_default_term(), 'id = ?', [$id]);
        $cls = array_map('intval', (array)($_POST['class_ids'] ?? []));
        $mine = array_map('intval', array_column(rows("SELECT id FROM classes WHERE status = 'active'" . ($isAdmin ? '' : ' AND teacher_id = ' . (int)$u['id'])), 'id'));
        $n = 0;
        foreach (array_intersect($cls, $mine) as $c) {
            $n += q('INSERT IGNORE INTO class_courses (class_id, course_id) VALUES (?, ?)', [$c, $id])->rowCount();
            $sids = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ?', [$c]), 'student_id'));
            notify($sids, 'Khóa học mới: ' . $co['title'], 'Học cùng thầy AI từng bước, có câu hỏi kiểm tra sau mỗi ý.', url('course', ['id' => $id]), 'info');
        }
        flash('success', 'Đã xuất bản khóa học' . (isset($_POST['listed']) ? ', đang hiện trên trang khóa học công khai' : '') . ($n ? ' và giao cho ' . $n . ' lớp' : '') . '.');
    }
    redirect($self);
}

/* ======================= Trang tạo mới ======================= */
if (!$co) {
    $subjects = rows('SELECT id, name FROM subjects ORDER BY sort_order, name');
    $grades = rows('SELECT id, name FROM grades ORDER BY sort_order');
    $mine = rows("SELECT co.*, s.name subject_name, g.name grade_name,
                         (SELECT COUNT(*) FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = co.id) nl,
                         (SELECT COUNT(*) FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = co.id AND l.ai_review = 'pending') np
                    FROM courses co LEFT JOIN subjects s ON s.id = co.subject_id LEFT JOIN grades g ON g.id = co.grade_id
                   WHERE co.ai_status <> 'none'" . ($isAdmin ? '' : ' AND co.teacher_id = ' . (int)$u['id']) . ' ORDER BY co.id DESC');
    $stLabel = ['outline' => ['b-amber', 'AI đang lập khung'], 'review_outline' => ['b-blue', 'Chờ duyệt khung'], 'generating' => ['b-amber', 'AI đang soạn bài'], 'review' => ['b-blue', 'Chờ duyệt bài'], 'done' => ['b-green', 'Đã duyệt xong']];
    app_start('Giáo viên AI', 't_aicourse');
    page_head('Giáo viên AI', 'AI tự soạn cả khóa học theo chương trình SGK: bài giảng, ví dụ, kịch bản dạy từng bước và bài kiểm tra. Bạn chỉ cần duyệt.');
    ?>
    <div class="grid g-main">
      <form method="post" class="card card-pad form aic-new" data-anim>
        <?= csrf_field() ?><input type="hidden" name="action" value="create">
        <div class="aic-steps"><span class="on"><b>1</b>Chọn môn, khối</span><span><b>2</b>Duyệt khung</span><span><b>3</b>AI soạn bài</span><span><b>4</b>Duyệt & giao lớp</span></div>
        <?php if (!ai_ready()): ?><div class="alert"><?= icon('info') ?><span><?= e(ai_off_message($u)) ?></span></div><?php endif; ?>
        <div class="form-row">
          <div class="field"><label for="a-subject">Môn học</label><select id="a-subject" name="subject_id" required><option value="">Chọn môn</option><?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="a-grade">Khối</label><select id="a-grade" name="grade_id" required><option value="">Chọn khối</option><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"><?= e($g['name']) ?></option><?php endforeach; ?></select></div>
        </div>
        <div class="field"><label for="a-series">Bộ sách giáo khoa</label><select id="a-series" name="series"><?php foreach (aic_series() as $k => $v): ?><option value="<?= e($k) ?>"><?= e($v) ?></option><?php endforeach; ?></select></div>
        <div class="field"><span class="label">Phạm vi</span><div class="segmented sm"><?php foreach (aic_scopes() as $k => $v): ?><label><input type="radio" name="scope" value="<?= $k ?>"<?= $k === 'hk1' ? ' checked' : '' ?>><span><?= e($v) ?></span></label><?php endforeach; ?></div></div>
        <div class="field" data-show-for="scope:topic"><label for="a-topic">Tên chủ đề / chuyên đề</label><input id="a-topic" type="text" name="topic" maxlength="200" placeholder="VD: Hệ phương trình bậc nhất hai ẩn"></div>
        <div class="form-row">
          <div class="field"><span class="label">Mức độ</span><div class="segmented sm"><label><input type="radio" name="level" value="chuan" checked><span>Chuẩn</span></label><label><input type="radio" name="level" value="nang_cao"><span>Nâng cao / HSG</span></label></div></div>
          <div class="field" style="max-width:170px"><label for="a-per">Số bài mỗi chương</label><input id="a-per" type="number" name="per_chapter" min="2" max="8" value="4"></div>
        </div>
        <label class="switch"><input type="checkbox" name="quiz" value="1" checked><span class="track"></span><span><b>Thêm bài kiểm tra cuối mỗi chương</b><br><span class="small muted">10 câu, tự chấm, đạt 60% mới học tiếp chương sau.</span></span></label>
        <div class="field"><label for="a-note">Dặn thêm AI (không bắt buộc)</label><textarea id="a-note" name="note" rows="2" placeholder="VD: Học sinh vùng khó khăn, giảng chậm, nhiều ví dụ đời sống. Mỗi bài có 1 ví dụ dùng tiền Việt Nam."></textarea></div>
        <button class="btn btn-ai btn-lg" type="submit"<?= ai_ready() ? '' : ' disabled' ?>><?= icon('sparkle') ?>Để AI lập khung khóa học</button>
      </form>
      <aside class="stack">
        <div class="card card-pad aic-how" data-anim>
          <h2 class="card-title">AI làm những gì?</h2>
          <ul class="xp-rules">
            <li><span class="xp-ic"><?= icon('layers') ?></span><span class="grow">Lập khung chương, bài theo chương trình GDPT 2018</span></li>
            <li><span class="xp-ic"><?= icon('book-open') ?></span><span class="grow">Soạn bài giảng: kiến thức, công thức, đồ thị, ví dụ có lời giải, bài tự luyện</span></li>
            <li><span class="xp-ic"><?= icon('message') ?></span><span class="grow">Soạn kịch bản để thầy AI dạy từng bước, hỏi lại sau mỗi ý</span></li>
            <li><span class="xp-ic"><?= icon('clipboard') ?></span><span class="grow">Ra bài kiểm tra cuối chương, tự chấm điểm</span></li>
            <li><span class="xp-ic"><?= icon('check-circle') ?></span><span class="grow"><b>Bạn duyệt</b> từng bài (sửa được) rồi mới giao cho học sinh</span></li>
          </ul>
        </div>
        <?php if ($mine): ?>
          <section class="card" data-anim><div class="card-head"><h2 class="card-title" style="margin:0">Khóa học AI của bạn</h2></div>
            <div class="list"><?php foreach ($mine as $m): $sl = $stLabel[$m['ai_status']] ?? ['', '']; ?>
              <a class="list-item" href="<?= e(url('t_aicourse', ['id' => $m['id']])) ?>"><span class="xp-ic"><?= icon('sparkle') ?></span><span class="meta"><b class="ellipsis"><?= e($m['title']) ?></b><small><?= e(($m['subject_name'] ?? '') . ' · ' . ($m['grade_name'] ?? '')) ?> · <?= (int)$m['nl'] ?> bài<?= (int)$m['np'] ? ' · ' . (int)$m['np'] . ' chờ duyệt' : '' ?></small></span><span class="badge <?= $sl[0] ?>"><?= $sl[1] ?></span></a>
            <?php endforeach; ?></div></section>
        <?php endif; ?>
      </aside>
    </div>
    <?php app_end();
    return;
}

/* ======================= Xưởng soạn của một khóa ======================= */
$plan = aic_plan($co);
$st = $co['ai_status'];
$jobs = [];
foreach (rows('SELECT * FROM ai_jobs WHERE course_id = ? ORDER BY id', [$id]) as $j) if ($j['lesson_id']) $jobs[(int)$j['lesson_id']] = $j; else $jobs['outline'] = $j;
$todo = (int)val("SELECT COUNT(*) FROM ai_jobs WHERE course_id = ? AND status IN ('pending','running')", [$id]);
$chapters = rows('SELECT * FROM chapters WHERE course_id = ? ORDER BY sort_order, id', [$id]);
$lessons = rows('SELECT l.*, (SELECT COUNT(*) FROM lesson_questions lq WHERE lq.lesson_id = l.id) nq FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = ? ORDER BY l.sort_order, l.id', [$id]);
$byCh = [];
foreach ($lessons as $l) $byCh[(int)$l['chapter_id']][] = $l;
$pending = count(array_filter($lessons, fn($l) => $l['ai_review'] === 'pending'));
$approved = count(array_filter($lessons, fn($l) => $l['ai_review'] === 'approved'));
app_start($co['title'], 't_aicourse');
page_head($co['title'], e(($co['subject_name'] ?? '') . ' · ' . ($co['grade_name'] ?? '') . (!empty($plan['series']) ? ' · ' . aic_series()[$plan['series']] : '')),
    $lessons ? '<a class="btn btn-ghost" href="' . e(url('t_course', ['id' => $id])) . '">' . icon('settings') . 'Mở trình soạn khóa học</a>' : '',
    crumbs(['Giáo viên AI' => url('t_aicourse'), $co['title'] => null]));
$stepOn = ['outline' => 1, 'review_outline' => 2, 'generating' => 3, 'review' => 4, 'done' => 4][$st] ?? 1;
?>
<div class="aic-steps big" data-anim><?php foreach (['Chọn môn, khối', 'Duyệt khung', 'AI soạn bài', 'Duyệt & xuất bản'] as $i => $lbl): ?><span class="<?= $i + 1 < $stepOn ? 'done' : ($i + 1 === $stepOn ? 'on' : '') ?>"><b><?= $i + 1 < $stepOn ? '✓' : $i + 1 ?></b><?= $lbl ?></span><?php endforeach; ?></div>

<?php if ($st === 'outline'): $oj = $jobs['outline'] ?? null; ?>
  <section class="card card-pad aic-working mt-3" data-aic-work="<?= e($self) ?>" data-anim>
    <div class="aic-orb"><?= icon('sparkle') ?></div>
    <h2>AI đang lập khung khóa học…</h2>
    <p class="muted">Thường mất 20–60 giây. Đang tra chương trình <?= e($co['subject_name'] . ' ' . $co['grade_name']) ?><?= !empty($plan['series']) ? ' bộ ' . e(aic_series()[$plan['series']]) : '' ?>.</p>
    <p class="small aic-msg" data-aic-msg><?= $oj && $oj['status'] === 'error' ? e($oj['error']) : '' ?></p>
    <?php if ($oj && $oj['status'] === 'error'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="redo_outline"><button class="btn btn-primary" type="submit"><?= icon('refresh') ?>Thử lại</button></form><?php endif; ?>
  </section>

<?php elseif ($st === 'review_outline'): $o = $plan['outline'] ?? ['chapters' => []]; ?>
  <form method="post" class="mt-3" data-outline>
    <?= csrf_field() ?><input type="hidden" name="action" value="build">
    <div class="alert alert-info" data-anim><?= icon('info') ?><span><b>Bước 2: duyệt khung.</b> Sửa tên chương, bài cho đúng sách bạn đang dạy, xóa bài không cần, thêm bài còn thiếu. Bấm <b>"Cho AI soạn tất cả bài"</b> khi đã ưng ý.</span></div>
    <div class="card card-pad form mt-2" data-anim><div class="field"><label for="ct">Tên khóa học</label><input id="ct" type="text" name="course_title" value="<?= e($co['title']) ?>" maxlength="160"></div></div>
    <?php foreach ($o['chapters'] as $ci => $ch): ?>
      <section class="card outline-ch mt-2" data-anim data-ch="<?= $ci ?>">
        <div class="card-head"><span class="badge b-blue">Chương <?= $ci + 1 ?></span><input class="input oc-title" type="text" name="ch[<?= $ci ?>]" value="<?= e($ch['title']) ?>" aria-label="Tên chương"><button type="button" class="btn btn-ghost btn-icon btn-sm" data-oc-del aria-label="Xóa chương"><?= icon('trash') ?></button></div>
        <div class="oc-lessons">
          <?php foreach ($ch['lessons'] as $li => $l): ?>
            <div class="oc-row"><span class="oc-no"><?= $li + 1 ?></span><div class="grow"><input type="text" name="ls[<?= $ci ?>][]" value="<?= e($l['title']) ?>" aria-label="Tên bài"><input class="oc-obj" type="text" name="obj[<?= $ci ?>][]" value="<?= e($l['objectives']) ?>" placeholder="Mục tiêu bài (không bắt buộc)" aria-label="Mục tiêu"></div><button type="button" class="btn btn-ghost btn-icon btn-sm" data-oc-rm aria-label="Xóa bài"><?= icon('x') ?></button></div>
          <?php endforeach; ?>
        </div>
        <div class="card-body" style="padding-top:0"><button type="button" class="btn btn-ghost btn-sm" data-oc-add><?= icon('plus') ?>Thêm bài</button></div>
      </section>
    <?php endforeach; ?>
    <div class="row mt-3 aic-bar">
      <button type="button" class="btn btn-ghost" data-oc-addch><?= icon('plus') ?>Thêm chương</button>
      <button type="submit" class="btn btn-ghost" form="redo-outline"><?= icon('refresh') ?>AI lập khung lại</button>
      <span class="grow"></span>
      <span class="small muted" data-oc-count></span>
      <button class="btn btn-ai btn-lg" type="submit"><?= icon('sparkle') ?>Cho AI soạn tất cả bài</button>
    </div>
  </form>
  <form method="post" id="redo-outline" data-confirm="AI lập khung khác? Các sửa đổi trên trang sẽ mất."><?= csrf_field() ?><input type="hidden" name="action" value="redo_outline"></form>

<?php else: ?>
  <div class="grid g-main mt-3">
    <section class="stack">
      <?php if ($todo): ?>
        <div class="card card-pad aic-progress" data-aic-work="<?= e($self) ?>" data-anim>
          <div class="row" style="flex-wrap:nowrap"><div class="aic-orb sm"><?= icon('sparkle') ?></div><div class="grow"><b>AI đang soạn bài…</b> <span class="small muted" data-aic-count></span><div class="small muted" data-aic-msg>Cứ để trang này mở. Bài soạn xong sẽ hiện nút Duyệt; bạn có thể duyệt ngay trong lúc chờ.</div></div></div>
          <div class="progress lg mt-2"><span data-aic-bar style="--w:<?= count($lessons) ? (int)round((count($lessons) - $todo) * 100 / count($lessons)) : 0 ?>%"></span></div>
        </div>
      <?php endif; ?>
      <?php foreach ($chapters as $ci => $ch): $ls = $byCh[(int)$ch['id']] ?? []; $chPending = count(array_filter($ls, fn($l) => $l['ai_review'] === 'pending')); ?>
        <section class="card" data-anim>
          <div class="card-head"><div><span class="badge b-blue">Chương <?= $ci + 1 ?></span> <b><?= e($ch['title']) ?></b></div>
            <?php if ($chPending): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="approve_chapter"><input type="hidden" name="chapter" value="<?= (int)$ch['id'] ?>"><button class="btn btn-sm btn-outline" type="submit"><?= icon('check') ?>Duyệt cả chương</button></form><?php endif; ?></div>
          <div class="list">
            <?php foreach ($ls as $l): $j = $jobs[(int)$l['id']] ?? null; $busy = $j && in_array($j['status'], ['pending', 'running'], true); $err = $j && $j['status'] === 'error';
                $sc = aic_script($l); ?>
              <div class="list-item aic-ls st-<?= $busy ? 'busy' : ($err ? 'err' : $l['ai_review']) ?>" data-lesson="<?= (int)$l['id'] ?>">
                <span class="type t-<?= e($l['type']) ?>"><?= icon(lesson_type_icon($l['type'])) ?></span>
                <span class="meta"><b><?= e($l['title']) ?></b><small><?= $busy ? '<span class="aic-dots">AI đang soạn</span>' : ($err ? 'Lỗi: ' . e($j['error']) : ($l['type'] === 'quiz' ? (int)$l['nq'] . ' câu hỏi' : mb_strlen(strip_tags((string)$l['content'])) . ' ký tự · ' . ($sc ? count($sc['steps']) . ' bước dạy' : 'chưa có kịch bản') . ' · ' . (int)$l['duration_min'] . ' phút')) ?></small></span>
                <?php if (!$busy): ?>
                  <?= $l['ai_review'] === 'approved' ? '<span class="badge b-green">' . icon('check') . 'Đã duyệt</span>' : ($err ? '' : '<span class="badge b-amber">Chờ duyệt</span>') ?>
                  <a class="btn btn-sm btn-ghost" href="<?= e(url('t_lesson', ['id' => $l['id']])) ?>" title="Xem, sửa nội dung và kịch bản"><?= icon('eye') ?>Xem & sửa</a>
                  <?php if ($l['ai_review'] === 'pending' && !$err): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="approve"><input type="hidden" name="lesson" value="<?= (int)$l['id'] ?>"><button class="btn btn-sm btn-primary" type="submit"><?= icon('check') ?>Duyệt</button></form><?php endif; ?>
                  <form method="post" data-confirm="Cho AI soạn lại bài này? Nội dung hiện tại sẽ được thay."><?= csrf_field() ?><input type="hidden" name="action" value="redo"><input type="hidden" name="lesson" value="<?= (int)$l['id'] ?>"><button class="btn btn-sm btn-ghost btn-icon" type="submit" title="AI soạn lại"><?= icon('refresh') ?></button></form>
                <?php endif; ?>
              </div>
            <?php endforeach; ?>
          </div>
        </section>
      <?php endforeach; ?>
    </section>
    <aside class="stack">
      <div class="card card-pad" data-anim>
        <h2 class="card-title">Tiến độ</h2>
        <div class="aic-kpis"><div><b><?= count($lessons) ?></b><small>bài</small></div><div><b><?= $pending ?></b><small>chờ duyệt</small></div><div><b><?= $approved ?></b><small>đã duyệt</small></div></div>
        <?php if ($pending && !$todo): ?><form method="post" class="mt-2" data-confirm="Duyệt tất cả <?= $pending ?> bài? Nên xem qua vài bài trước."><?= csrf_field() ?><input type="hidden" name="action" value="approve_all"><button class="btn btn-outline btn-block" type="submit"><?= icon('check') ?>Duyệt tất cả</button></form><?php endif; ?>
      </div>
      <?php $myClasses = rows("SELECT cl.id, cl.name, (SELECT 1 FROM class_courses cc WHERE cc.class_id = cl.id AND cc.course_id = ?) assigned FROM classes cl WHERE cl.status = 'active'" . ($isAdmin ? '' : ' AND cl.teacher_id = ' . (int)$u['id']) . ' ORDER BY (cl.subject_id <=> ?) DESC, cl.name', [$id, $co['subject_id']]); ?>
      <form method="post" class="card card-pad form" data-anim>
        <?= csrf_field() ?><input type="hidden" name="action" value="publish">
        <h2 class="card-title">Xuất bản</h2>
        <p class="small muted" style="margin:0">Học viên chỉ thấy các bài <b>đã duyệt</b>. Bài chưa duyệt vẫn ẩn.</p>
        <label class="switch"><input type="checkbox" name="listed" value="1"<?= $co['status'] !== 'published' || $co['listed'] ? ' checked' : '' ?>><span class="track"></span><span><b>Mở công khai</b><br><span class="small muted">Ai cũng xem và tự ghi danh được. Đặt giá, ảnh bìa ở trình soạn khóa học.</span></span></label>
        <?php if ($myClasses): ?><div class="small muted">Giao thêm cho lớp kèm (không bắt buộc):</div><?php endif; ?>
        <div class="class-picks"><?php foreach ($myClasses as $c): ?><label class="check"><input type="checkbox" name="class_ids[]" value="<?= (int)$c['id'] ?>"<?= $c['assigned'] ? ' checked' : '' ?>><span><?= e($c['name']) ?></span></label><?php endforeach; ?></div>
        <button class="btn btn-red btn-block" type="submit"<?= $approved ? '' : ' disabled' ?>><?= icon('upload') ?><?= $co['status'] === 'published' ? 'Cập nhật' : 'Xuất bản khóa học' ?></button>
      </form>
      <div class="card card-pad small muted" data-anim style="line-height:1.7"><b style="color:var(--ink)">Mẹo duyệt nhanh</b><br>Bấm <b>Xem & sửa</b> để đọc bài và kịch bản dạy. Thấy chỗ nào chưa ổn thì sửa trực tiếp, hoặc bấm <?= icon('refresh', 'ic-xs') ?> để AI soạn lại.</div>
    </aside>
  </div>
<?php endif; ?>
<?php app_end();
