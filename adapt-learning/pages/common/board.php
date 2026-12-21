<?php
/** Bảng tin lớp */
$u = require_login();
$uid = (int)$u['id'];

// Các lớp người dùng có thể xem
if ($u['role'] === 'student') $mine = rows("SELECT cl.id, cl.name FROM class_students cs JOIN classes cl ON cl.id = cs.class_id AND cl.status = 'active' WHERE cs.student_id = ? ORDER BY cl.name", [$uid]);
elseif ($u['role'] === 'parent') $mine = rows("SELECT DISTINCT cl.id, cl.name FROM parent_links pl JOIN class_students cs ON cs.student_id = pl.student_id JOIN classes cl ON cl.id = cs.class_id AND cl.status = 'active' WHERE pl.parent_id = ? ORDER BY cl.name", [$uid]);
elseif ($u['role'] === 'teacher') $mine = rows("SELECT id, name FROM classes WHERE teacher_id = ? AND status = 'active' ORDER BY name", [$uid]);
else $mine = rows("SELECT id, name FROM classes WHERE status = 'active' ORDER BY name LIMIT 300");
$cid = input_int('class');
if (!$cid && $mine) {
    // Mặc định mở lớp có bài đăng mới nhất
    $ids = array_map('intval', array_column($mine, 'id'));
    $cid = (int)(val('SELECT class_id FROM class_posts WHERE class_id IN (' . in_list($ids) . ') ORDER BY created_at DESC LIMIT 1', $ids) ?: $ids[0]);
}
$access = $cid ? board_access($cid, $u) : null;
if (!$cid || !$access) {
    app_start('Bảng tin lớp', 'board');
    page_head('Bảng tin lớp', 'Thông báo, sự kiện và trao đổi của lớp');
    echo '<div class="card">' . empty_state('message', $mine ? 'Bạn không xem được bảng tin lớp này' : 'Bạn chưa ở lớp nào', 'Bảng tin hiện ở đây khi bạn tham gia lớp học.') . '</div>';
    app_end();
    return;
}
$c = row('SELECT cl.*, s.name subject_name, s.color subject_color, s.icon subject_icon, t.name teacher_name, t.avatar_color teacher_color FROM classes cl LEFT JOIN subjects s ON s.id = cl.subject_id LEFT JOIN users t ON t.id = cl.teacher_id WHERE cl.id = ?', [$cid]);
$self = url('board', ['class' => $cid]);
$manage = $access === 'manage';

if (is_post()) {
    verify_csrf();
    $action = input('action');
    $post = input_int('post') ? row('SELECT * FROM class_posts WHERE id = ? AND class_id = ?', [input_int('post'), $cid]) : null;
    if ($action === 'react') {
        if (!$post) json_out(['ok' => false, 'error' => 'Không tìm thấy bài.'], 404);
        $em = in_array(input('emoji'), board_emojis(), true) ? input('emoji') : '👍';
        $cur = val('SELECT emoji FROM class_post_reactions WHERE post_id = ? AND user_id = ?', [$post['id'], $uid]);
        if ($cur === $em) q('DELETE FROM class_post_reactions WHERE post_id = ? AND user_id = ?', [$post['id'], $uid]);
        else q('INSERT INTO class_post_reactions (post_id, user_id, emoji) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE emoji = VALUES(emoji)', [$post['id'], $uid, $em]);
        $counts = [];
        foreach (rows('SELECT emoji, COUNT(*) n FROM class_post_reactions WHERE post_id = ? GROUP BY emoji', [$post['id']]) as $r) $counts[$r['emoji']] = (int)$r['n'];
        json_out(['ok' => true, 'counts' => $counts, 'mine' => $cur === $em ? null : $em]);
    }
    if ($action === 'comment') {
        $body = mb_substr(trim((string)($_POST['body'] ?? '')), 0, 2000);
        if ($post && $body !== '' && ($post['allow_comments'] || $manage)) {
            $cmid = insert('class_post_comments', ['post_id' => $post['id'], 'user_id' => $uid, 'body' => $body]);
            $to = [];
            if ($post['author_id'] && (int)$post['author_id'] !== $uid) $to[] = (int)$post['author_id'];
            if ($manage) $to = array_merge($to, array_map('intval', array_column(rows('SELECT DISTINCT user_id FROM class_post_comments WHERE post_id = ? AND user_id <> ?', [$post['id'], $uid]), 'user_id')));
            if ($to) notify(array_values(array_unique($to)), $u['name'] . ' đã bình luận trong bảng tin ' . $c['name'], mb_strimwidth($body, 0, 90, '…'), $self . '#post-' . $post['id'], 'info');
            redirect($self . '#cm-' . $cmid);
        }
        redirect($self . ($post ? '#post-' . $post['id'] : ''));
    }
    if ($action === 'del_comment') {
        $cm = row('SELECT cm.* FROM class_post_comments cm JOIN class_posts p ON p.id = cm.post_id WHERE cm.id = ? AND p.class_id = ?', [input_int('comment'), $cid]);
        if ($cm && ($manage || (int)$cm['user_id'] === $uid)) q('DELETE FROM class_post_comments WHERE id = ?', [$cm['id']]);
        redirect($self . ($cm ? '#post-' . $cm['post_id'] : ''));
    }
    if (!$manage) { flash('error', 'Chỉ giáo viên của lớp mới đăng bài được.'); redirect($self); }
    if ($action === 'create') {
        $body = trim((string)($_POST['body'] ?? ''));
        $kind = in_array(input('kind'), ['post', 'announce', 'event'], true) ? input('kind') : 'post';
        $files = [];
        try { foreach (hw_uploaded_files() as $f) { if (count($files) >= 8) break; $files[] = hw_store_file($f, 'board'); } }
        catch (RuntimeException $ex) { foreach ($files as $f) hw_delete_file($f); flash('error', $ex->getMessage()); redirect($self); }
        if ($body === '' && !$files) { flash('error', 'Hãy viết nội dung bài đăng.'); redirect($self); }
        $eventAt = $kind === 'event' && input('event_at') ? date('Y-m-d H:i:s', strtotime(input('event_at'))) : null;
        if ($kind === 'event' && !$eventAt) { flash('error', 'Hãy chọn thời gian diễn ra sự kiện.'); redirect($self); }
        $pid = insert('class_posts', ['class_id' => $cid, 'author_id' => $uid, 'kind' => $kind, 'body' => mb_substr($body, 0, 20000), 'files' => $files ? json_encode($files, JSON_UNESCAPED_UNICODE) : null,
            'event_at' => $eventAt, 'pinned' => isset($_POST['pinned']) ? 1 : 0, 'allow_comments' => isset($_POST['allow_comments']) ? 1 : 0]);
        $withParents = $kind !== 'post' || isset($_POST['to_parents']);
        $to = board_audience($cid, $withParents);
        $title = ($kind === 'announce' ? '📢 Thông báo lớp ' : ($kind === 'event' ? '📅 Sự kiện lớp ' : 'Bài mới trong lớp ')) . $c['name'];
        $excerpt = ($eventAt ? vn_date($eventAt, true) . ' · ' : '') . board_excerpt($body, 100);
        notify($to, $title, $excerpt, $self . '#post-' . $pid, 'class');
        if (isset($_POST['email']) && $kind !== 'post') {
            $html = '<p><b>' . e($c['name']) . '</b>' . ($eventAt ? ' · ' . e(vn_date($eventAt, true)) : '') . '</p>' . render_text($body);
            foreach ($to as $rid) mail_user($rid, $title, $kind === 'event' ? 'Sự kiện của lớp ' . $c['name'] : 'Thông báo của lớp ' . $c['name'], $html, 'Xem trên bảng tin', $self . '#post-' . $pid);
        }
        flash('success', 'Đã đăng lên bảng tin và báo cho ' . count($to) . ' người' . ($withParents ? ' (gồm phụ huynh)' : '') . '.');
        redirect($self . '#post-' . $pid);
    }
    if ($post && $action === 'pin') { q('UPDATE class_posts SET pinned = 1 - pinned WHERE id = ?', [$post['id']]); redirect($self . '#post-' . $post['id']); }
    if ($post && $action === 'delete') {
        foreach (hw_files($post['files']) as $f) hw_delete_file($f);
        q('DELETE FROM class_posts WHERE id = ?', [$post['id']]);
        flash('success', 'Đã xóa bài đăng.');
    }
    redirect($self);
}

board_mark_seen($cid, $uid);
$filter = in_array(input('kind'), ['announce', 'event', 'post'], true) ? input('kind') : '';
$posts = rows('SELECT p.*, u.name author_name, u.avatar_color, u.role author_role FROM class_posts p LEFT JOIN users u ON u.id = p.author_id WHERE p.class_id = ?' . ($filter ? ' AND p.kind = ?' : '') . ' ORDER BY p.pinned DESC, p.created_at DESC LIMIT 60', $filter ? [$cid, $filter] : [$cid]);
$pids = array_map('intval', array_column($posts, 'id'));
$comments = []; $reacts = []; $myReact = [];
if ($pids) {
    foreach (rows('SELECT cm.*, u.name, u.avatar_color, u.role FROM class_post_comments cm JOIN users u ON u.id = cm.user_id WHERE cm.post_id IN (' . in_list($pids) . ') ORDER BY cm.id', $pids) as $r) $comments[(int)$r['post_id']][] = $r;
    foreach (rows('SELECT post_id, emoji, COUNT(*) n FROM class_post_reactions WHERE post_id IN (' . in_list($pids) . ') GROUP BY post_id, emoji', $pids) as $r) $reacts[(int)$r['post_id']][$r['emoji']] = (int)$r['n'];
    foreach (rows('SELECT post_id, emoji FROM class_post_reactions WHERE user_id = ? AND post_id IN (' . in_list($pids) . ')', array_merge([$uid], $pids)) as $r) $myReact[(int)$r['post_id']] = $r['emoji'];
}
$events = rows("SELECT id, body, event_at FROM class_posts WHERE class_id = ? AND kind = 'event' AND event_at >= NOW() ORDER BY event_at LIMIT 4", [$cid]);
$hwDue = rows("SELECT id, title, due_at FROM assignments WHERE class_id = ? AND status = 'published' AND due_at >= NOW() ORDER BY due_at LIMIT 4", [$cid]);
$exOpen = rows("SELECT ex.id, ex.title, ex.close_at, ex.kind FROM exams ex WHERE ex.status = 'published' AND (ex.close_at IS NULL OR ex.close_at > NOW())
                 AND ((ex.audience = 'classes' AND EXISTS (SELECT 1 FROM exam_classes ec WHERE ec.exam_id = ex.id AND ec.class_id = ?)) OR (ex.audience = 'grade' AND ex.grade_id <=> ? AND ex.subject_id <=> ?))
               ORDER BY ex.close_at IS NULL, ex.close_at LIMIT 4", [$cid, $c['grade_id'], $c['subject_id']]);
$roleTag = ['teacher' => 'Giáo viên', 'admin' => 'Quản trị', 'parent' => 'Phụ huynh', 'student' => ''];

app_start('Bảng tin · ' . $c['name'], 'board');
page_head('Bảng tin lớp ' . $c['name'], e(($c['subject_name'] ?? '') . ($c['teacher_name'] ? ' · ' . $c['teacher_name'] : '')),
    count($mine) > 1 ? '<form method="get" class="row"><input type="hidden" name="p" value="board"><label class="sr" for="bclass">Lớp</label><select id="bclass" name="class" class="select-sm" data-autosubmit>' . implode('', array_map(fn($m) => '<option value="' . (int)$m['id'] . '"' . ((int)$m['id'] === $cid ? ' selected' : '') . '>' . e($m['name']) . '</option>', $mine)) . '</select></form>' : '');
?>
<div class="grid g-main">
  <div class="stack">
    <?php if ($manage): ?>
      <form method="post" enctype="multipart/form-data" class="card card-pad form composer" data-anim data-upload-url="<?= e(url('t_upload_image')) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="create">
        <div class="row-between"><div class="segmented sm"><?php foreach (['post' => ['message', 'Bài viết'], 'announce' => ['bell', 'Thông báo'], 'event' => ['calendar', 'Sự kiện']] as $k => [$ic, $lbl]): ?><label><input type="radio" name="kind" value="<?= $k ?>"<?= $k === 'post' ? ' checked' : '' ?>><span><?= icon($ic) ?><?= $lbl ?></span></label><?php endforeach; ?></div></div>
        <div class="field"><label class="sr" for="body">Nội dung</label><?= math_toolbar() ?><textarea id="body" name="body" data-math style="min-height:110px" placeholder="Viết thông báo, dặn dò hoặc chia sẻ với lớp… (gõ công thức, chèn ảnh, đồ thị bằng thanh công cụ)"></textarea>
          <div class="card-pad live-preview reading" data-live-preview="body" hidden></div></div>
        <div class="field" data-show-for="kind:event"><label for="event_at">Thời gian diễn ra</label><input id="event_at" type="datetime-local" name="event_at" style="max-width:260px"></div>
        <label class="dropzone" style="padding:14px"><input type="file" name="files[]" multiple accept="image/*,.pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.zip,.mp3,.m4a"><?= icon('paperclip') ?><b>Đính kèm ảnh / tệp</b><div class="file-chosen"></div></label>
        <div class="row composer-opts">
          <label class="check"><input type="checkbox" name="pinned" value="1"><span>Ghim lên đầu</span></label>
          <label class="check"><input type="checkbox" name="allow_comments" value="1" checked><span>Cho bình luận</span></label>
          <label class="check" data-show-for="kind:post"><input type="checkbox" name="to_parents" value="1"><span>Báo cả phụ huynh</span></label>
          <label class="check" data-show-for="kind:announce,event"><input type="checkbox" name="email" value="1"><span>Gửi kèm email</span></label>
          <button class="btn btn-primary" type="submit" style="margin-left:auto"><?= icon('send') ?>Đăng</button>
        </div>
      </form>
      <?= math_dialogs() ?>
    <?php endif; ?>

    <div class="lchips"><?php foreach (['' => 'Tất cả', 'announce' => 'Thông báo', 'event' => 'Sự kiện', 'post' => 'Bài viết'] as $k => $lbl): ?><a class="lchip<?= $filter === $k ? ' active' : '' ?>" href="<?= e(url('board', array_filter(['class' => $cid, 'kind' => $k]))) ?>"><?= $lbl ?></a><?php endforeach; ?></div>

    <?php if (!$posts): ?>
      <div class="card"><?= empty_state('message', 'Bảng tin chưa có bài nào', $manage ? 'Đăng thông báo đầu tiên cho lớp: lịch kiểm tra, dặn dò, tài liệu ôn tập…' : 'Thông báo của thầy cô sẽ hiện ở đây.') ?></div>
    <?php endif; ?>
    <?php foreach ($posts as $p): $files = hw_files($p['files']); $imgs = array_filter($files, 'hw_is_image'); $cms = $comments[(int)$p['id']] ?? []; $rc = $reacts[(int)$p['id']] ?? []; ?>
      <article class="card post kind-<?= e($p['kind']) ?><?= $p['pinned'] ? ' pinned' : '' ?>" id="post-<?= (int)$p['id'] ?>" data-anim>
        <header class="post-head">
          <?= avatar(['name' => $p['author_name'] ?? '?', 'avatar_color' => $p['avatar_color']]) ?>
          <div class="grow"><b><?= e($p['author_name'] ?? 'Đã xóa') ?></b><?php if (!empty($roleTag[$p['author_role'] ?? ''])): ?> <span class="badge b-blue"><?= $roleTag[$p['author_role']] ?></span><?php endif; ?>
            <div class="small muted"><?= e(time_ago($p['created_at'])) ?> · <?= e(board_kind_label($p['kind'])) ?><?= $p['pinned'] ? ' · ' . icon('pin', 'ic-xs') . ' Đã ghim' : '' ?></div></div>
          <?php if ($manage): ?>
            <div class="dropdown" data-dropdown>
              <button class="btn btn-ghost btn-icon btn-sm" type="button" data-dropdown-toggle aria-label="Tùy chọn" aria-expanded="false"><?= icon('more') ?></button>
              <div class="dropdown-menu">
                <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="pin"><input type="hidden" name="post" value="<?= (int)$p['id'] ?>"><button type="submit"><?= icon('pin') ?><?= $p['pinned'] ? 'Bỏ ghim' : 'Ghim lên đầu' ?></button></form>
                <form method="post" data-confirm="Xóa bài đăng này?" data-danger><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="post" value="<?= (int)$p['id'] ?>"><button type="submit" style="color:var(--red-600)"><?= icon('trash') ?>Xóa bài</button></form>
              </div></div>
          <?php endif; ?>
        </header>
        <?php if ($p['kind'] === 'event' && $p['event_at']): $t = strtotime($p['event_at']); ?>
          <div class="event-chip<?= $t < time() ? ' past' : '' ?>"><span class="ev-date"><b><?= date('d', $t) ?></b><small>Th<?= date('n', $t) ?></small></span><span><b><?= ['CN', 'Thứ Hai', 'Thứ Ba', 'Thứ Tư', 'Thứ Năm', 'Thứ Sáu', 'Thứ Bảy'][(int)date('w', $t)] ?>, <?= date('H:i', $t) ?></b><small><?= $t < time() ? 'Đã diễn ra' : e(str_replace('Còn', 'Còn', hw_due_label($p['event_at']))) ?></small></span></div>
        <?php endif; ?>
        <div class="post-body reading"><?= render_text((string)$p['body']) ?></div>
        <?php if ($imgs): ?><div class="post-imgs n<?= min(4, count($imgs)) ?>"><?php foreach ($files as $i => $f): if (!hw_is_image($f)) continue; $src = url('hw_file', ['post' => $p['id'], 'i' => $i]); ?><a href="<?= e($src) ?>" target="_blank" rel="noopener"><img src="<?= e($src) ?>" alt="<?= e($f['name']) ?>" loading="lazy"></a><?php endforeach; ?></div><?php endif; ?>
        <?php if (count($imgs) < count($files)): ?><div class="hw-files post-files"><?php foreach ($files as $i => $f): if (hw_is_image($f)) continue; ?><a class="hw-file" href="<?= e(url('hw_file', ['post' => $p['id'], 'i' => $i])) ?>" target="_blank" rel="noopener"><?= icon('paperclip') ?><span><b><?= e($f['name']) ?></b><small><?= hw_size_label((int)$f['size']) ?></small></span></a><?php endforeach; ?></div><?php endif; ?>
        <footer class="post-foot">
          <div class="reacts" data-react-url="<?= e($self) ?>" data-post="<?= (int)$p['id'] ?>">
            <?php foreach (board_emojis() as $em): $n = $rc[$em] ?? 0; ?><button type="button" class="react<?= ($myReact[(int)$p['id']] ?? '') === $em ? ' mine' : '' ?><?= $n ? '' : ' zero' ?>" data-emoji="<?= e($em) ?>" aria-label="Thả <?= e($em) ?>"><span><?= $em ?></span><b><?= $n ?: '' ?></b></button><?php endforeach; ?>
          </div>
          <span class="small muted"><?= icon('message', 'ic-xs') ?> <?= count($cms) ?> bình luận</span>
        </footer>
        <?php if ($cms || $p['allow_comments'] || $manage): ?>
          <div class="comments">
            <?php foreach ($cms as $cm): ?>
              <div class="cm" id="cm-<?= (int)$cm['id'] ?>"><?= avatar($cm, 'sm') ?><div class="cm-bubble"><b><?= e($cm['name']) ?></b><?php if (!empty($roleTag[$cm['role']])): ?> <small class="badge b-blue"><?= $roleTag[$cm['role']] ?></small><?php endif; ?><div><?= nl2br(e($cm['body'])) ?></div>
                <small class="muted"><?= e(time_ago($cm['created_at'])) ?><?php if ($manage || (int)$cm['user_id'] === $uid): ?> · <button type="submit" form="dc-<?= (int)$cm['id'] ?>" class="link-btn">Xóa</button><?php endif; ?></small></div></div>
              <?php if ($manage || (int)$cm['user_id'] === $uid): ?><form method="post" id="dc-<?= (int)$cm['id'] ?>" hidden><?= csrf_field() ?><input type="hidden" name="action" value="del_comment"><input type="hidden" name="comment" value="<?= (int)$cm['id'] ?>"></form><?php endif; ?>
            <?php endforeach; ?>
            <?php if ($p['allow_comments'] || $manage): ?>
              <form method="post" class="cm-form"><?= csrf_field() ?><input type="hidden" name="action" value="comment"><input type="hidden" name="post" value="<?= (int)$p['id'] ?>"><?= avatar($u, 'sm') ?>
                <label class="sr" for="cmb-<?= (int)$p['id'] ?>">Bình luận</label><input id="cmb-<?= (int)$p['id'] ?>" type="text" name="body" maxlength="2000" placeholder="Viết bình luận…" autocomplete="off" required><button class="btn btn-ghost btn-icon btn-sm" type="submit" aria-label="Gửi"><?= icon('send') ?></button></form>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </div>

  <aside class="stack">
    <section class="card card-pad" data-anim>
      <div class="row" style="flex-wrap:nowrap"><?= subject_tile($c['subject_icon'], $c['subject_color']) ?><div><b><?= e($c['name']) ?></b><div class="small muted"><?= (int)val('SELECT COUNT(*) FROM class_students WHERE class_id = ?', [$cid]) ?> học sinh<?= $c['teacher_name'] ? ' · ' . e($c['teacher_name']) : '' ?></div></div></div>
      <?php if ($u['role'] === 'student'): ?><a class="btn btn-ghost btn-sm mt-2" href="<?= e(url('class', ['id' => $cid])) ?>"><?= icon('book-open') ?>Khóa học của lớp</a><?php elseif ($manage && $u['role'] === 'teacher'): ?><a class="btn btn-ghost btn-sm mt-2" href="<?= e(url('t_class', ['id' => $cid])) ?>"><?= icon('settings') ?>Quản lý lớp</a><?php endif; ?>
    </section>
    <section class="card" data-anim>
      <div class="card-head"><h2 class="card-title" style="margin:0"><?= icon('calendar') ?> Sắp tới</h2></div>
      <?php if (!$events && !$hwDue && !$exOpen): ?><p class="card-body small muted">Chưa có lịch nào sắp tới.</p><?php endif; ?>
      <div class="list">
        <?php foreach ($events as $ev): ?><a class="list-item" href="#post-<?= (int)$ev['id'] ?>"><span class="up-ic ev"><?= icon('calendar') ?></span><span class="meta"><b class="ellipsis"><?= e(board_excerpt($ev['body'], 60)) ?></b><small><?= e(vn_date($ev['event_at'], true)) ?></small></span></a><?php endforeach; ?>
        <?php foreach ($hwDue as $h): ?><a class="list-item" href="<?= e($u['role'] === 'student' ? url('assignment', ['id' => $h['id']]) : ($manage ? url('t_assignment', ['id' => $h['id']]) : '#')) ?>"><span class="up-ic hw"><?= icon('pen') ?></span><span class="meta"><b class="ellipsis"><?= e($h['title']) ?></b><small>Bài tập · hạn <?= e(vn_date($h['due_at'], true)) ?></small></span></a><?php endforeach; ?>
        <?php foreach ($exOpen as $x): ?><a class="list-item" href="<?= e($u['role'] === 'student' ? url('exam', ['id' => $x['id']]) : ($manage ? url('t_exam', ['id' => $x['id']]) : '#')) ?>"><span class="up-ic ex"><?= icon('clipboard') ?></span><span class="meta"><b class="ellipsis"><?= e($x['title']) ?></b><small><?= e(exam_kind_label($x['kind'])) ?><?= $x['close_at'] ? ' · đóng ' . e(vn_date($x['close_at'], true)) : '' ?></small></span></a><?php endforeach; ?>
      </div>
    </section>
  </aside>
</div>
<?php app_end();
