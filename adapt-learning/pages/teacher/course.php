<?php
/** Trình soạn khóa học: chương, bài, kéo thả sắp xếp, xuất bản, giao lớp */
$u = require_role('teacher', 'admin');
$isAdmin = $u['role'] === 'admin';
$id = input_int('id');
$co = row("SELECT co.*, s.name subject_name, s.color subject_color, s.icon subject_icon, g.name grade_name, t.name teacher_name
             FROM courses co LEFT JOIN subjects s ON s.id = co.subject_id LEFT JOIN grades g ON g.id = co.grade_id LEFT JOIN users t ON t.id = co.teacher_id
            WHERE co.id = ?", [$id]);
if (!$co || !can_manage_course($u, $co)) { http_response_code(404); render_error(404, 'Khóa học không tồn tại hoặc bạn không phải người soạn.'); return; }
$self = url('t_course', ['id' => $id]);

/** Kiểm tra chương / bài thuộc khóa học này */
$ownChapter = fn(int $cid) => (bool)val('SELECT 1 FROM chapters WHERE id = ? AND course_id = ?', [$cid, $id]);
$ownLesson = fn(int $lid) => row('SELECT l.* FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE l.id = ? AND ch.course_id = ?', [$lid, $id]);

if (is_post()) {
    verify_csrf();
    $action = input('action');
    switch ($action) {
        case 'sort':
            $ids = array_map('intval', (array)($_POST['ids'] ?? []));
            foreach ($ids as $i => $lid) {
                if ($ownLesson($lid)) q('UPDATE lessons SET sort_order = ? WHERE id = ?', [$i + 1, $lid]);
            }
            json_out(['ok' => true]);
        case 'update':
            $title = input('title');
            if (mb_strlen($title) < 2) { flash('error', 'Tên khóa học quá ngắn.'); break; }
            update('courses', ['title' => $title, 'subject_id' => input_int('subject_id') ?: null, 'grade_id' => input_int('grade_id') ?: null, 'description' => input('description') ?: null], 'id = ?', [$id]);
            flash('success', 'Đã lưu thông tin khóa học.');
            break;
        case 'sequential':
            $m = max(0, min(2, input_int('sequential')));
            q('UPDATE courses SET sequential = ? WHERE id = ?', [$m, $id]);
            flash('success', 'Cách mở bài: ' . path_mode_label($m) . '.');
            break;
        case 'schedule':
            $st = trim(input('starts_at')); $en = trim(input('ends_at'));
            $stT = $st !== '' ? strtotime($st) : false; $enT = $en !== '' ? strtotime($en) : false;
            if (!$enT && !$co['listed']) { flash('error', 'Hãy chọn ngày giờ kết thúc khóa học: hết hạn thì khóa đóng và hệ thống cấp giấy chứng nhận.'); break; }
            if ($stT && $enT && $stT >= $enT) { flash('error', 'Ngày kết thúc phải sau ngày bắt đầu.'); break; }
            $data = ['starts_at' => $stT ? date('Y-m-d H:i:s', $stT) : null, 'ends_at' => $enT ? date('Y-m-d H:i:s', $enT) : null,
                'cert_on' => isset($_POST['cert_on']) ? 1 : 0, 'cert_participation' => isset($_POST['cert_participation']) ? 1 : 0,
                'cert_min_score' => max(0, min(10, round((float)str_replace(',', '.', input('cert_min_score') ?: '5'), 1))),
                'cert_min_progress' => max(0, min(100, input_int('cert_min_progress', 80)))];
            // Gia hạn sau khi đã chốt: mở lại khóa, lần hết hạn mới sẽ xét tiếp các em chưa có giấy
            if ((!$enT || $enT > time()) && $co['certs_issued_at']) $data['certs_issued_at'] = null;
            update('courses', $data, 'id = ?', [$id]);
            $reopen = $co['ends_at'] && strtotime($co['ends_at']) < time() && (!$enT || $enT > time());
            if ($reopen && $co['status'] === 'published') notify(course_student_ids($id), 'Khóa học "' . $co['title'] . '" được gia hạn', 'Khóa học mở lại' . ($data['ends_at'] ? ' đến ' . vn_date($data['ends_at'], true) : '') . '. Em tranh thủ hoàn thành để nhận giấy chứng nhận.', url('course', ['id' => $id]), 'lesson');
            flash('success', 'Đã lưu thời gian khóa học: ' . (vn_date($data['starts_at']) ?: 'ngay') . ' – ' . ($data['ends_at'] ? vn_date($data['ends_at'], true) : 'không thời hạn') . ($reopen ? '. Khóa học đã mở lại.' : '.'));
            break;
        case 'finish_now':
            if ($co['status'] !== 'published') { flash('error', 'Khóa học chưa xuất bản.'); break; }
            if (!$co['ends_at'] || strtotime($co['ends_at']) > time()) q('UPDATE courses SET ends_at = NOW(), starts_at = IF(starts_at > NOW(), NULL, starts_at) WHERE id = ?', [$id]);
            $fresh = row('SELECT * FROM courses WHERE id = ?', [$id]);
            $r = cert_issue_course($fresh, (int)$u['id']);
            flash('success', 'Đã kết thúc khóa học và chốt điểm: cấp mới ' . $r['issued'] . ' giấy chứng nhận' . ($r['had'] ? ', ' . $r['had'] . ' em đã có giấy' : '') . ($r['not'] ? ', ' . $r['not'] . ' em chưa đạt' : '') . '.');
            redirect(url('t_certs', ['course' => $id]));
        case 'publish':
            $to = $co['status'] === 'published' ? 'draft' : 'published';
            if ($to === 'published' && !$co['ends_at'] && !$co['listed']) { flash('error', 'Đặt thời gian học (ngày bắt đầu – kết thúc) ở mục "Thời gian & chứng nhận" trước khi xuất bản.'); break; }
            q('UPDATE courses SET status = ? WHERE id = ?', [$to, $id]);
            if ($to === 'published') {
                notify(course_student_ids($id), 'Khóa học mới: ' . $co['title'], 'Giáo viên vừa xuất bản khóa học cho lớp của bạn.', url('course', ['id' => $id]), 'lesson');
                flash('success', 'Đã xuất bản khóa học. Học sinh các lớp được giao đã được thông báo.');
            } else {
                flash('info', 'Đã chuyển khóa học về bản nháp. Học sinh tạm thời không thấy khóa học.');
            }
            break;
        case 'add_chapter':
            $t = input('title') ?: 'Chương mới';
            insert('chapters', ['course_id' => $id, 'title' => mb_substr($t, 0, 160), 'sort_order' => (int)val('SELECT COALESCE(MAX(sort_order),0)+1 FROM chapters WHERE course_id = ?', [$id])]);
            flash('success', 'Đã thêm chương "' . $t . '".');
            break;
        case 'rename_chapter':
            if ($ownChapter(input_int('chapter_id')) && input('title') !== '') {
                q('UPDATE chapters SET title = ? WHERE id = ?', [mb_substr(input('title'), 0, 160), input_int('chapter_id')]);
                flash('success', 'Đã đổi tên chương.');
            }
            break;
        case 'move_chapter':
            $cid = input_int('chapter_id');
            $list = array_map('intval', array_column(rows('SELECT id FROM chapters WHERE course_id = ? ORDER BY sort_order, id', [$id]), 'id'));
            $i = array_search($cid, $list, true);
            $j = input('dir') === 'up' ? $i - 1 : $i + 1;
            if ($i !== false && isset($list[$j])) {
                [$list[$i], $list[$j]] = [$list[$j], $list[$i]];
                foreach ($list as $k => $x) q('UPDATE chapters SET sort_order = ? WHERE id = ?', [$k + 1, $x]);
            }
            break;
        case 'delete_chapter':
            $cid = input_int('chapter_id');
            if ($ownChapter($cid)) {
                foreach (rows('SELECT file_path FROM lessons WHERE chapter_id = ?', [$cid]) as $f) delete_upload($f['file_path']);
                q('DELETE FROM chapters WHERE id = ?', [$cid]);
                flash('success', 'Đã xóa chương và các bài trong chương.');
            }
            break;
        case 'lesson_status':
            if ($l = $ownLesson(input_int('lesson_id'))) {
                $to = $l['status'] === 'published' ? 'draft' : 'published';
                q('UPDATE lessons SET status = ? WHERE id = ?', [$to, $l['id']]);
                if ($to === 'published') announce_lesson((int)$l['id']);
                flash('success', $to === 'published' ? 'Đã đăng bài "' . $l['title'] . '".' : 'Đã chuyển bài về nháp.');
            }
            break;
        case 'delete_lesson':
            if ($l = $ownLesson(input_int('lesson_id'))) {
                delete_upload($l['file_path']);
                q('DELETE FROM lessons WHERE id = ?', [$l['id']]);
                flash('success', 'Đã xóa bài "' . $l['title'] . '".');
            }
            break;
        case 'classes':
            $mine = array_map('intval', array_column(rows('SELECT id FROM classes WHERE ' . ($isAdmin ? '1=1' : 'teacher_id = ?'), $isAdmin ? [] : [$u['id']]), 'id'));
            $want = array_values(array_intersect(array_map('intval', (array)($_POST['class_ids'] ?? [])), $mine));
            $had = array_map('intval', array_column(rows('SELECT class_id FROM class_courses WHERE course_id = ?', [$id]), 'class_id'));
            foreach (array_diff($mine, $want) as $cid) q('DELETE FROM class_courses WHERE class_id = ? AND course_id = ?', [$cid, $id]);
            $added = array_diff($want, $had);
            foreach ($added as $cid) q('INSERT IGNORE INTO class_courses (class_id, course_id) VALUES (?, ?)', [$cid, $id]);
            if ($added && $co['status'] === 'published') {
                $sids = array_column(rows('SELECT DISTINCT student_id FROM class_students WHERE class_id IN (' . in_list($added) . ')', array_values($added)), 'student_id');
                notify($sids, 'Khóa học mới: ' . $co['title'], 'Đã được giao cho lớp của bạn.', url('course', ['id' => $id]), 'lesson');
            }
            flash('success', 'Đã cập nhật lớp được giao.');
            break;
        case 'store':
            $data = ['listed' => isset($_POST['listed']) ? 1 : 0, 'price' => max(0, (int)round(input_int('price') / 1000) * 1000), 'access_days' => max(0, min(3650, input_int('access_days'))),
                'outcomes' => mb_substr(trim((string)($_POST['outcomes'] ?? '')), 0, 3000) ?: null, 'audience' => mb_substr(input('audience'), 0, 250) ?: null];
            $sp = trim(input('sale_price'));
            $data['sale_price'] = $sp !== '' && (int)$sp > 0 && (int)$sp < $data['price'] ? (int)round((int)$sp / 1000) * 1000 : null;
            if ($isAdmin) $data['featured'] = isset($_POST['featured']) ? 1 : 0;
            if (!empty($_FILES['cover']['name'])) {
                try { $up = save_upload($_FILES['cover'], 'covers', ['jpg', 'jpeg', 'png', 'webp']); delete_upload($co['cover']); $data['cover'] = $up['path']; }
                catch (RuntimeException $e) { flash('error', $e->getMessage()); break; }
            }
            if (isset($_POST['cover_clear'])) { delete_upload($co['cover']); $data['cover'] = null; }
            update('courses', $data, 'id = ?', [$id]);
            flash('success', $data['listed'] ? ($co['status'] === 'published' ? 'Đã lưu. Khóa học đang hiện trên trang khóa học công khai.' : 'Đã lưu. Khóa học sẽ hiện công khai khi bạn bấm Xuất bản.') : 'Đã lưu. Khóa học không hiện công khai.');
            break;
        case 'lesson_preview':
            if ($l = $ownLesson(input_int('lesson_id'))) {
                q('UPDATE lessons SET is_preview = 1 - is_preview WHERE id = ?', [$l['id']]);
                if (is_ajax()) json_out(['ok' => true, 'on' => !$l['is_preview']]);
                flash('success', !$l['is_preview'] ? 'Khách có thể học thử bài "' . $l['title'] . '".' : 'Đã tắt học thử bài "' . $l['title'] . '".');
            }
            break;
        case 'owner':
            if (!$isAdmin) break;
            $tid = input_int('teacher_id');
            $t = row("SELECT id, name, role FROM users WHERE id = ? AND role IN ('teacher','admin') AND status = 'active'", [$tid]);
            if (!$t) { flash('error', 'Chọn giáo viên phụ trách.'); break; }
            if ((int)$t['id'] === (int)$co['teacher_id']) break;
            // Chuyển luôn quyền sửa các câu hỏi của khóa (câu do người phụ trách cũ tạo)
            q('UPDATE questions SET owner_id = ? WHERE owner_id <=> ? AND id IN (SELECT x.qid FROM (SELECT lq.question_id qid FROM lesson_questions lq JOIN lessons l ON l.id = lq.lesson_id JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = ?) x)',
                [$t['id'], $co['teacher_id'], $id]);
            q('UPDATE courses SET teacher_id = ? WHERE id = ?', [$t['id'], $id]);
            if ($t['role'] === 'teacher') notify([(int)$t['id']], 'Bạn được giao phụ trách khóa học: ' . $co['title'], 'Bạn có thể soạn, sửa bài giảng và bài kiểm tra của khóa này.', url('t_course', ['id' => $id]), 'lesson');
            flash('success', 'Đã giao khóa học cho ' . ($t['role'] === 'admin' ? (is_uni() ? 'quản trị' : 'quản trị (Đội ngũ EdTech)') : $t['name']) . '.');
            break;
        case 'delete':
            foreach (rows('SELECT l.file_path FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = ?', [$id]) as $f) delete_upload($f['file_path']);
            q('DELETE FROM courses WHERE id = ?', [$id]);
            flash('success', 'Đã xóa khóa học.');
            redirect(url('t_courses'));
    }
    redirect($self);
}

$chapters = rows('SELECT * FROM chapters WHERE course_id = ? ORDER BY sort_order, id', [$id]);
$lessons = rows('SELECT l.* FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = ? ORDER BY l.sort_order, l.id', [$id]);
$byChapter = [];
foreach ($lessons as $l) $byChapter[$l['chapter_id']][] = $l;
$published = count(array_filter($lessons, fn($l) => $l['status'] === 'published'));
$myClasses = rows('SELECT cl.*, (SELECT 1 FROM class_courses cc WHERE cc.class_id = cl.id AND cc.course_id = ?) assigned FROM classes cl WHERE ' . ($isAdmin ? '1=1' : 'cl.teacher_id = ?') . " AND cl.status = 'active' ORDER BY cl.name",
    $isAdmin ? [$id] : [$id, $u['id']]);
$subjects = rows('SELECT * FROM subjects ORDER BY sort_order, name');
$grades = rows('SELECT * FROM grades ORDER BY sort_order');

app_start($co['title'], 't_courses');
$pub = $co['status'] === 'published';
page_head($co['title'],
    '<span class="badge ' . ($pub ? 'b-green' : '') . ' b-dot">' . ($pub ? 'Đã xuất bản' : 'Bản nháp') . '</span> &nbsp;' . e(($co['subject_name'] ?? 'Chưa chọn môn') . ($co['grade_name'] ? ' · ' . $co['grade_name'] : '')) . ' · ' . count($chapters) . ' chương · ' . count($lessons) . ' bài (' . $published . ' đã đăng)',
    '<a class="btn btn-ghost" href="' . e(url('course', ['id' => $id])) . '">' . icon('eye') . 'Xem trước</a>'
    . '<button class="btn btn-outline" type="button" data-modal-open="edit-course">' . icon('settings') . 'Thông tin</button>'
    . '<form method="post">' . csrf_field() . '<input type="hidden" name="action" value="publish"><button class="btn ' . ($pub ? 'btn-outline' : 'btn-red') . '">' . icon($pub ? 'eye-off' : 'upload') . ($pub ? 'Chuyển về nháp' : 'Xuất bản khóa học') . '</button></form>',
    crumbs(['Khóa học' => url('t_courses'), $co['title'] => null]));
?>
<div class="grid g-main">
  <section>
    <?php if (!$pub): ?><div class="alert alert-info" data-anim><?= icon('info') ?><span>Khóa học đang ở dạng <b>bản nháp</b>: học sinh chưa thấy. Soạn xong hãy bấm <b>Xuất bản khóa học</b>. Mỗi bài cũng có trạng thái đăng / nháp riêng.</span></div><div class="mt-2"></div><?php endif; ?>

    <?php if (!$chapters): ?><div class="card"><?= empty_state('layers', 'Chưa có chương nào', 'Thêm chương đầu tiên ở cuối trang.') ?></div><?php endif; ?>
    <?php foreach ($chapters as $n => $ch): $ls = $byChapter[$ch['id']] ?? []; ?>
      <div class="chapter" data-anim>
        <div class="chapter-head">
          <span class="badge b-blue">Chương <?= $n + 1 ?></span>
          <form method="post" class="grow row" style="flex-wrap:nowrap;gap:6px">
            <?= csrf_field() ?><input type="hidden" name="action" value="rename_chapter"><input type="hidden" name="chapter_id" value="<?= (int)$ch['id'] ?>">
            <label class="sr" for="ch-<?= (int)$ch['id'] ?>">Tên chương</label>
            <input id="ch-<?= (int)$ch['id'] ?>" class="input" style="height:38px;font-weight:700;border-color:transparent;background:transparent" name="title" value="<?= e($ch['title']) ?>" onfocus="this.style.borderColor=''" maxlength="160">
            <button class="btn btn-sm btn-ghost" type="submit" title="Lưu tên chương"><?= icon('check') ?></button>
          </form>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="move_chapter"><input type="hidden" name="chapter_id" value="<?= (int)$ch['id'] ?>"><input type="hidden" name="dir" value="up"><button class="btn btn-sm btn-icon btn-ghost" aria-label="Chuyển chương lên"<?= $n === 0 ? ' disabled' : '' ?>><?= icon('chevron-up') ?></button></form>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="move_chapter"><input type="hidden" name="chapter_id" value="<?= (int)$ch['id'] ?>"><input type="hidden" name="dir" value="down"><button class="btn btn-sm btn-icon btn-ghost" aria-label="Chuyển chương xuống"<?= $n === count($chapters) - 1 ? ' disabled' : '' ?>><?= icon('chevron-down') ?></button></form>
          <form method="post" data-confirm="Xóa chương &quot;<?= e($ch['title']) ?>&quot; và <?= count($ls) ?> bài trong chương?" data-danger><?= csrf_field() ?><input type="hidden" name="action" value="delete_chapter"><input type="hidden" name="chapter_id" value="<?= (int)$ch['id'] ?>"><button class="btn btn-sm btn-icon btn-ghost" aria-label="Xóa chương"><?= icon('trash') ?></button></form>
        </div>
        <div data-sortable="<?= e($self) ?>&amp;action=sort" class="lesson-list">
          <?php foreach ($ls as $l): ?>
            <div class="lesson-row" draggable="true" data-id="<?= (int)$l['id'] ?>">
              <span class="drag-handle" title="Kéo để sắp xếp"><?= icon('drag') ?></span>
              <span class="type t-<?= e($l['type']) ?>"><?= icon(lesson_type_icon($l['type'])) ?></span>
              <a class="title" href="<?= e(url('t_lesson', ['id' => $l['id']])) ?>" style="color:inherit"><?= e($l['title']) ?><small><?= e(lesson_type_label($l['type'])) ?><?= $l['type'] === 'quiz' ? ' · ' . (int)val('SELECT COUNT(*) FROM lesson_questions WHERE lesson_id = ?', [$l['id']]) . ' câu' : ($l['duration_min'] ? ' · ' . (int)$l['duration_min'] . ' phút' : '') ?><?= $l['file_name'] ? ' · ' . e($l['file_name']) : '' ?></small></a>
              <?php if ($l['type'] === 'quiz'): ?><a class="btn btn-sm btn-icon btn-ghost" href="<?= e(url('t_results', ['lesson' => $l['id']])) ?>" aria-label="Kết quả làm bài" title="Kết quả làm bài"><?= icon('chart') ?></a>
              <?php else: ?><a class="btn btn-sm btn-icon btn-ghost ai-ic" href="<?= e(url('t_aigen', ['lesson' => $l['id']])) ?>" aria-label="AI soạn câu hỏi từ bài này" title="AI soạn câu hỏi từ bài này"><?= icon('sparkle') ?></a><?php endif; ?>
              <?php if ($l['type'] !== 'quiz'): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="lesson_preview"><input type="hidden" name="lesson_id" value="<?= (int)$l['id'] ?>"><button class="badge <?= $l['is_preview'] ? 'b-blue' : 'b-ghost' ?>" style="border:0;cursor:pointer" title="<?= $l['is_preview'] ? 'Khách đang học thử được bài này. Bấm để tắt.' : 'Bấm để cho khách học thử miễn phí bài này' ?>"><?= icon('play') ?><span class="hide-sm"><?= $l['is_preview'] ? 'Học thử' : 'Thử?' ?></span></button></form><?php endif; ?>
              <?php if (!empty($l['ai_script'])): ?><span class="badge <?= $l['ai_review'] === 'pending' ? 'b-amber' : 'b-violet' ?>" title="<?= $l['ai_review'] === 'pending' ? 'Kịch bản thầy AI chờ duyệt' : 'Có thầy AI dạy từng bước' ?>"><?= icon('sparkle') ?><span class="hide-sm"><?= $l['ai_review'] === 'pending' ? 'Chờ duyệt' : 'Thầy AI' ?></span></span><?php endif; ?>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="lesson_status"><input type="hidden" name="lesson_id" value="<?= (int)$l['id'] ?>">
                <button class="badge <?= $l['status'] === 'published' ? 'b-green' : '' ?>" style="border:0;cursor:pointer" title="Bấm để <?= $l['status'] === 'published' ? 'chuyển về nháp' : 'đăng bài' ?>"><?= icon($l['status'] === 'published' ? 'check-circle' : 'eye-off') ?><?= $l['status'] === 'published' ? 'Đã đăng' : 'Nháp' ?></button></form>
              <a class="btn btn-sm btn-icon btn-ghost" href="<?= e(url('lesson', ['id' => $l['id']])) ?>" aria-label="Xem trước"><?= icon('eye') ?></a>
              <a class="btn btn-sm btn-icon btn-ghost" href="<?= e(url('t_lesson', ['id' => $l['id']])) ?>" aria-label="Sửa bài"><?= icon('edit') ?></a>
              <form method="post" data-confirm="Xóa bài &quot;<?= e($l['title']) ?>&quot;?" data-danger><?= csrf_field() ?><input type="hidden" name="action" value="delete_lesson"><input type="hidden" name="lesson_id" value="<?= (int)$l['id'] ?>"><button class="btn btn-sm btn-icon btn-ghost" aria-label="Xóa bài"><?= icon('trash') ?></button></form>
            </div>
          <?php endforeach; ?>
        </div>
        <div style="padding:12px 18px;border-top:1px solid var(--line-2)">
          <a class="btn btn-sm btn-outline" href="<?= e(url('t_lesson', ['chapter' => $ch['id']])) ?>"><?= icon('plus') ?>Thêm bài giảng</a>
          <a class="btn btn-sm btn-ghost" href="<?= e(url('t_lesson', ['chapter' => $ch['id'], 'type' => 'quiz'])) ?>"><?= icon('quiz') ?>Thêm bài kiểm tra</a>
          <a class="btn btn-sm btn-ghost" href="<?= e(url('t_smartimport', ['chapter' => $ch['id']])) ?>" title="Thả tệp Word / PDF / ảnh chụp đề, hệ thống tự nhận câu hỏi và đáp án"><?= icon('upload') ?>Nhập đề từ Word/PDF</a>
        </div>
      </div>
    <?php endforeach; ?>

    <form method="post" class="card card-pad row mt-2" data-anim style="gap:12px">
      <?= csrf_field() ?><input type="hidden" name="action" value="add_chapter">
      <span class="banner-ic" style="background:var(--primary-50);box-shadow:none"><?= icon('layers') ?></span>
      <div class="field grow" style="min-width:220px"><label class="sr" for="new-ch">Tên chương mới</label><input id="new-ch" type="text" name="title" placeholder="Tên chương mới, VD: Chương 2 · Hàm số" maxlength="160"></div>
      <button class="btn btn-primary" type="submit"><?= icon('plus') ?>Thêm chương</button>
    </form>
  </section>

  <aside class="stack">
    <?php $win = course_window($co); $nStu = count(course_student_ids($id)); $nCert = (int)val('SELECT COUNT(*) FROM certificates WHERE course_id = ? AND revoked_at IS NULL', [$id]);
          $dl = fn($v) => $v ? date('Y-m-d\\TH:i', strtotime($v)) : ''; ?>
    <form method="post" class="card card-pad form term-card" data-anim>
      <?= csrf_field() ?><input type="hidden" name="action" value="schedule">
      <div class="row-between"><h2 class="card-title"><?= icon('calendar') ?> Thời gian &amp; chứng nhận</h2><?= course_window_badge($co) ?></div>
      <p class="small muted" style="margin:4px 0 2px">Khóa học chỉ mở trong khoảng thời gian này. Hết hạn, khóa đóng lại, hệ thống chốt điểm và cấp giấy chứng nhận cho học sinh đạt tiêu chí.<?= $co['listed'] ? ' Khóa mở công khai có thể để trống ngày kết thúc (học viên học theo "Thời hạn học" riêng).' : '' ?></p>
      <div class="form-row">
        <div class="field"><label for="t-st">Bắt đầu</label><input id="t-st" type="datetime-local" name="starts_at" value="<?= e($dl($co['starts_at'])) ?>"></div>
        <div class="field"><label for="t-en">Kết thúc<?= $co['listed'] ? '' : ' <span class="req">*</span>' ?></label><input id="t-en" type="datetime-local" name="ends_at" value="<?= e($dl($co['ends_at'])) ?>"<?= $co['listed'] ? '' : ' required' ?>></div>
      </div>
      <div class="term-quick small"><span class="muted">Nhanh:</span>
        <?php foreach ([4 => '4 tuần', 8 => '8 tuần', 10 => '10 tuần', 15 => '15 tuần (1 học kỳ)'] as $w => $t): ?><button type="button" class="term-chip" data-term-weeks="<?= $w ?>"><?= $t ?></button><?php endforeach; ?>
      </div>
      <label class="switch"><input type="checkbox" name="cert_on" value="1"<?= $co['cert_on'] ? ' checked' : '' ?>><span class="track"></span><span><b>Cấp giấy chứng nhận khi kết thúc</b></span></label>
      <div class="form-row">
        <div class="field"><label for="t-ms">Điểm tổng kết tối thiểu</label><input id="t-ms" type="number" name="cert_min_score" min="0" max="10" step="0.5" value="<?= e(rtrim(rtrim((string)$co['cert_min_score'], '0'), '.')) ?>"></div>
        <div class="field"><label for="t-mp">Tiến độ tối thiểu (%)</label><input id="t-mp" type="number" name="cert_min_progress" min="0" max="100" step="5" value="<?= (int)$co['cert_min_progress'] ?>"></div>
      </div>
      <label class="switch"><input type="checkbox" name="cert_participation" value="1"<?= !empty($co['cert_participation']) ? ' checked' : '' ?>><span class="track"></span><span><b>Giấy ghi nhận nỗ lực</b> <small class="muted">cho em học đủ tiến độ nhưng chưa đạt điểm</small></span></label>
      <span class="hint">Điểm tổng kết = bài kiểm tra trong khóa 30% · đề thi 40% · bài tập 30% (bài được giao mà không làm tính 0). Bậc giấy: Bằng khen ≥ 9,5 · Giấy khen Xuất sắc ≥ 9 · Giỏi ★★ ≥ 8,5 · Giỏi ★ ≥ 8 · Khá ≥ 6,5 · Trung bình ≥ 5 · Ghi nhận nỗ lực (dưới 5). Mỗi bậc một màu riêng.</span>
      <button class="btn btn-primary btn-block" type="submit"><?= icon('check') ?>Lưu thời gian</button>
      <div class="term-stat">
        <a href="<?= e(url('t_certs', ['course' => $id])) ?>"><b><?= $nStu ?></b><span>học sinh</span></a>
        <a href="<?= e(url('t_certs', ['course' => $id])) ?>"><b><?= $nCert ?></b><span>đã cấp giấy</span></a>
        <a href="<?= e(url('t_certs', ['course' => $id])) ?>"><b><?= $win === 'ended' ? 'Đã đóng' : ($win === 'upcoming' ? 'Chưa mở' : (course_days_left($co) . ' ngày')) ?></b><span><?= $win === 'open' ? 'còn lại' : 'trạng thái' ?></span></a>
      </div>
      <a class="btn btn-outline btn-block" href="<?= e(url('t_certs', ['course' => $id])) ?>"><?= icon('medal') ?>Bảng xét chứng nhận</a>
    </form>
    <?php if ($isAdmin): $teachersAll = rows("SELECT id, name, email, role FROM users WHERE role IN ('teacher','admin') AND status = 'active' ORDER BY role = 'admin' DESC, name"); ?>
    <form method="post" class="card card-pad form" data-anim>
      <?= csrf_field() ?><input type="hidden" name="action" value="owner">
      <h2 class="card-title"><?= icon('user') ?> Giáo viên phụ trách</h2>
      <p class="small muted" style="margin:4px 0 10px">Giáo viên phụ trách được soạn, sửa, xóa bài giảng và bài kiểm tra của khóa này; học sinh thấy tên thầy cô trên khóa học.</p>
      <div class="row" style="flex-wrap:nowrap;gap:8px">
        <select name="teacher_id" class="grow" aria-label="Giáo viên phụ trách">
          <?php foreach ($teachersAll as $t): ?><option value="<?= (int)$t['id'] ?>"<?= (int)$t['id'] === (int)$co['teacher_id'] ? ' selected' : '' ?>><?= e($t['role'] === 'admin' ? 'Quản trị · ' . $t['name'] . ' (Đội ngũ EdTech)' : $t['name'] . ' · ' . $t['email']) ?></option><?php endforeach; ?>
        </select>
        <button class="btn btn-primary" type="submit">Giao</button>
      </div>
    </form>
    <?php endif; ?>
    <form method="post" class="card card-pad form store-card" data-anim enctype="multipart/form-data">
      <?= csrf_field() ?><input type="hidden" name="action" value="store">
      <div class="row-between"><h2 class="card-title"><?= icon('globe') ?> Mở công khai</h2><?php if ($co['listed'] && $pub): ?><a class="small" href="<?= e(url('c', ['id' => $id])) ?>" target="_blank"><b>Xem trang khóa học</b></a><?php endif; ?></div>
      <label class="switch mt-1"><input type="checkbox" name="listed" value="1"<?= $co['listed'] ? ' checked' : '' ?>><span class="track"></span><span><b>Hiện trên trang khóa học công khai</b><br><span class="small muted">Ai cũng xem được, tự ghi danh<?= sell_on() ? ' hoặc mua' : '' ?>.</span></span></label>
      <?php if ($isAdmin): ?><label class="check"><input type="checkbox" name="featured" value="1"<?= $co['featured'] ? ' checked' : '' ?>><span>Khóa học nổi bật (hiện ở trang chủ)</span></label><?php endif; ?>
      <div class="form-row">
        <div class="field"><label for="s-price">Học phí (đ)</label><input id="s-price" type="number" name="price" min="0" step="1000" value="<?= (int)$co['price'] ?: '' ?>" placeholder="0 = miễn phí"></div>
        <div class="field"><label for="s-sale">Giá khuyến mãi</label><input id="s-sale" type="number" name="sale_price" min="0" step="1000" value="<?= $co['sale_price'] !== null ? (int)$co['sale_price'] : '' ?>" placeholder="Bỏ trống"></div>
      </div>
      <?php if (!sell_on()): ?><span class="hint" style="margin-top:-6px"><?= icon('info', 'ic-xs') ?> Trung tâm đang <b>tắt bán khóa học</b> nên học viên ghi danh miễn phí. Giá chỉ áp dụng khi quản trị bật bán.</span><?php endif; ?>
      <div class="field"><label for="s-days">Thời hạn học</label><select id="s-days" name="access_days"><?php foreach ([0 => 'Trọn đời', 30 => '30 ngày', 90 => '3 tháng', 180 => '6 tháng', 365 => '1 năm'] as $d => $t): ?><option value="<?= $d ?>"<?= (int)$co['access_days'] === $d ? ' selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="s-out">Học xong được gì <span class="muted small">(mỗi dòng một ý)</span></label><textarea id="s-out" name="outcomes" rows="3" placeholder="Giải thành thạo hệ phương trình&#10;Tự tin làm đề thi vào 10"><?= e($co['outcomes']) ?></textarea></div>
      <div class="field"><label for="s-aud">Dành cho ai</label><input id="s-aud" name="audience" value="<?= e($co['audience']) ?>" maxlength="250" placeholder="VD: Học sinh lớp 9 ôn thi vào 10"></div>
      <div class="field"><label for="s-cover">Ảnh bìa</label><input id="s-cover" type="file" name="cover" accept="image/jpeg,image/png,image/webp"><?php if ($co['cover']): ?><label class="check small"><input type="checkbox" name="cover_clear" value="1"><span>Bỏ ảnh bìa hiện tại</span></label><?php endif; ?><span class="hint">Tỉ lệ 16:9. Không có ảnh thì dùng ảnh theo môn học.</span></div>
      <button class="btn btn-primary btn-block" type="submit"><?= icon('check') ?>Lưu</button>
    </form>
    <form method="post" class="card card-pad" data-anim>
      <?= csrf_field() ?><input type="hidden" name="action" value="sequential">
      <h2 class="card-title">Cách mở bài</h2>
      <div class="path-opts mt-2">
        <?php foreach ([
            PATH_SKIP => 'Học xong bài trước mới mở bài sau, xong chương mới mở chương sau. Lớp Trung bình trở lên được thi vượt chương đang học (Trung bình cần ' . SKIP_NEED['tb'] . '%, Khá, Giỏi cần ' . SKIP_NEED['kha'] . '%, ' . SKIP_TRIES . ' lượt mỗi chương). Lớp Yếu học lần lượt.',
            PATH_STRICT => 'Học xong bài trước mới mở bài sau, không ai được học vượt.',
            PATH_FREE => 'Mở hết mọi bài, học sinh tự chọn bài.',
          ] as $mv => $desc): ?>
          <label class="check path-opt"><input type="radio" name="sequential" value="<?= $mv ?>" data-autosubmit<?= (int)$co['sequential'] === $mv ? ' checked' : '' ?>><span><b><?= e(path_mode_label($mv)) ?><?= $mv === PATH_SKIP ? ' <span class="badge b-green">Khuyên dùng</span>' : '' ?></b><br><span class="small muted"><?= e($desc) ?></span></span></label>
        <?php endforeach; ?>
      </div>
    </form>
    <form method="post" class="card" data-anim>
      <?= csrf_field() ?><input type="hidden" name="action" value="classes">
      <div class="card-head"><h2>Giao cho lớp</h2></div>
      <div class="card-body stack" style="gap:12px">
        <?php if (!$myClasses): ?><p class="muted small">Bạn chưa có lớp nào. <a href="<?= e(url('t_classes')) ?>#new">Tạo lớp</a></p><?php endif; ?>
        <?php foreach ($myClasses as $c): ?>
          <label class="check"><input type="checkbox" name="class_ids[]" value="<?= (int)$c['id'] ?>"<?= $c['assigned'] ? ' checked' : '' ?>><span><b><?= e($c['name']) ?></b> <span class="muted small">· <?= (int)val('SELECT COUNT(*) FROM class_students WHERE class_id = ?', [$c['id']]) ?> học sinh</span></span></label>
        <?php endforeach; ?>
        <?php if ($myClasses): ?><button class="btn btn-primary btn-block" type="submit"><?= icon('check') ?>Lưu lớp được giao</button><?php endif; ?>
      </div>
    </form>
    <div class="card card-pad" data-anim>
      <h2 class="card-title">Mẹo soạn bài</h2>
      <ul class="small muted" style="padding-left:18px;margin:10px 0 0;line-height:1.7">
        <li>Kéo biểu tượng <?= icon('drag', 'ic-xs') ?> để đổi thứ tự bài trong chương.</li>
        <li>Video: dán link YouTube hoặc tải tệp MP4.</li>
        <li>Slide: tải PDF để học sinh xem ngay trên web, hoặc dán link Google Slides.</li>
        <li>Bấm vào nhãn <b>Nháp / Đã đăng</b> để đổi trạng thái bài.</li>
        <li>Đặt <b>bài kiểm tra</b> cuối mỗi chương để học sinh phải đạt điểm mới học tiếp.</li>
      </ul>
    </div>
    <form method="post" class="card card-pad" data-anim data-confirm="Xóa vĩnh viễn khóa học &quot;<?= e($co['title']) ?>&quot; cùng toàn bộ bài giảng và tệp đính kèm?" data-danger>
      <?= csrf_field() ?><input type="hidden" name="action" value="delete">
      <h2 class="card-title">Xóa khóa học</h2><p class="muted small mt-1">Không thể khôi phục sau khi xóa.</p>
      <button class="btn btn-danger btn-block mt-2" type="submit"><?= icon('trash') ?>Xóa khóa học</button>
    </form>
  </aside>
</div>

<dialog class="modal" id="edit-course" aria-labelledby="edit-course-title">
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="update">
    <div class="modal-head"><h2 id="edit-course-title">Thông tin khóa học</h2><button type="button" class="btn btn-ghost btn-icon btn-sm" data-modal-close aria-label="Đóng"><?= icon('x') ?></button></div>
    <div class="modal-body form">
      <div class="field"><label for="e-title">Tên khóa học</label><input id="e-title" type="text" name="title" value="<?= e($co['title']) ?>" required maxlength="160"></div>
      <div class="form-row">
        <div class="field"><label for="e-subject">Môn học</label><select id="e-subject" name="subject_id"><option value="">Chọn môn</option><?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"<?= $co['subject_id'] == $s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="e-grade">Khối</label><select id="e-grade" name="grade_id"><option value="">Chọn khối</option><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"<?= $co['grade_id'] == $g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?></option><?php endforeach; ?></select></div>
      </div>
      <div class="field"><label for="e-desc">Giới thiệu</label><textarea id="e-desc" name="description"><?= e($co['description']) ?></textarea><span class="hint">Dòng trống để tách đoạn, "- " để gạch đầu dòng, **chữ đậm**.</span></div>
    </div>
    <div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close>Hủy</button><button class="btn btn-primary" type="submit"><?= icon('check') ?>Lưu</button></div>
  </form>
</dialog>
<?php app_end();
