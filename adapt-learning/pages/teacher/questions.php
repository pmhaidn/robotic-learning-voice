<?php
/** Ngân hàng câu hỏi: tìm, lọc, xem nhanh, xóa */
$u = require_role('teacher', 'admin');
$isAdmin = $u['role'] === 'admin';
$scope = $isAdmin ? 'all' : (input('scope') === 'all' ? 'all' : 'mine');
$f = [
    'scope' => $scope, 'q' => input('q'), 'subject' => input_int('subject'), 'grade' => input_int('grade'),
    'difficulty' => in_array(input('difficulty'), ['easy', 'medium', 'hard'], true) ? input('difficulty') : '',
    'type' => array_key_exists(input('type'), question_types()) ? input('type') : '', 'topic' => input('topic'),
    'cog' => (input('cog') === 'none' || isset(cog_levels()[input('cog')])) ? input('cog') : '',
    'set' => qsets_on() ? (input('set') === 'none' ? 'none' : input_int('set')) : 0,
];
$curSet = is_int($f['set']) && $f['set'] ? qset($f['set']) : null;
if (is_int($f['set']) && $f['set'] && !$curSet) $f['set'] = 0;
$self = url('t_questions', array_filter($f + ['page' => input('page')]));

if (is_post()) {
    verify_csrf();
    $ids = array_map('intval', (array)($_POST['ids'] ?? [input_int('id')]));
    $ids = array_values(array_filter($ids));
    if (input('action') === 'classify') {
        @set_time_limit(300);
        $n = cog_classify_pending(100, null, $u['role'] === 'admin' ? null : (int)$u['id'], true);
        flash($n ? 'success' : 'info', $n ? "Đã phân loại $n câu theo mức Nhận biết · Thông hiểu · Vận dụng · Vận dụng cao" . (ai_ready() ? ' (dùng AI).' : ' (nhận diện theo từ khóa; bật AI ở Quản trị → Nguồn AI để phân loại chính xác hơn).') : 'Không còn câu nào chưa phân loại.');
        redirect(url('t_questions'));
    }
    if (in_array(input('action'), ['set_rename', 'set_delete', 'set_purge'], true)) {
        $qs = qset(input_int('set_id'));
        if (!$qs || !can_manage_qset($u, $qs)) { flash('error', 'Bạn chỉ sửa được thư mục do mình tạo.'); redirect(url('t_questions')); }
        if (input('action') === 'set_rename') {
            $nm = mb_substr(trim(input('name')), 0, 160);
            if ($nm !== '') { update('question_sets', ['name' => $nm], 'id = ?', [$qs['id']]); flash('success', 'Đã đổi tên thư mục.'); }
            redirect(url('t_questions', ['set' => $qs['id']]));
        }
        $n = 0;
        if (input('action') === 'set_purge') {
            foreach (rows('SELECT * FROM questions WHERE set_id = ?', [$qs['id']]) as $q) if (can_manage_question($u, $q)) { q('DELETE FROM questions WHERE id = ?', [$q['id']]); $n++; }
        }
        q('UPDATE questions SET set_id = NULL WHERE set_id = ?', [$qs['id']]);
        q('DELETE FROM question_sets WHERE id = ?', [$qs['id']]);
        flash('success', 'Đã xóa thư mục “' . $qs['name'] . '”' . ($n ? " cùng $n câu hỏi." : ', các câu hỏi vẫn giữ trong ngân hàng.'));
        redirect(url('t_questions'));
    }
    if (input('action') === 'move' && $ids && qsets_on()) {
        $to = input_int('to_set'); $qs = $to ? qset($to) : null;
        if ($to && (!$qs || !can_manage_qset($u, $qs))) $to = 0;
        $n = 0;
        foreach (rows('SELECT * FROM questions WHERE id IN (' . in_list($ids) . ')', $ids) as $q) if (can_manage_question($u, $q)) { q('UPDATE questions SET set_id = ? WHERE id = ?', [$to ?: null, $q['id']]); $n++; }
        flash('success', $to ? "Đã chuyển $n câu vào thư mục “{$qs['name']}”." : "Đã bỏ $n câu ra khỏi thư mục.");
    }
    if (input('action') === 'delete' && $ids) {
        $own = rows('SELECT * FROM questions WHERE id IN (' . in_list($ids) . ')', $ids);
        $n = 0;
        foreach ($own as $q) if (can_manage_question($u, $q)) { q('DELETE FROM questions WHERE id = ?', [$q['id']]); $n++; }
        flash($n ? 'success' : 'error', $n ? "Đã xóa $n câu hỏi." : 'Bạn chỉ xóa được câu hỏi do mình soạn.');
    }
    redirect($self);
}

$where = ['1=1']; $params = [];
if ($scope === 'mine') { $where[] = 'q.owner_id = ?'; $params[] = $u['id']; }
if ($f['q'] !== '') { $where[] = '(q.content LIKE ? OR q.topic LIKE ?)'; $params[] = '%' . $f['q'] . '%'; $params[] = '%' . $f['q'] . '%'; }
if ($f['subject']) { $where[] = 'q.subject_id = ?'; $params[] = $f['subject']; }
if ($f['grade']) { $where[] = 'q.grade_id = ?'; $params[] = $f['grade']; }
if ($f['difficulty']) { $where[] = 'q.difficulty = ?'; $params[] = $f['difficulty']; }
if ($f['type']) { $where[] = 'q.type = ?'; $params[] = $f['type']; }
if ($f['cog'] === 'none') $where[] = 'q.cog_level IS NULL';
elseif ($f['cog']) { $where[] = 'q.cog_level = ?'; $params[] = $f['cog']; }
if ($f['topic'] !== '') { $where[] = 'q.topic = ?'; $params[] = $f['topic']; }
if ($f['set'] === 'none') $where[] = 'q.set_id IS NULL';
elseif ($f['set']) { $where[] = 'q.set_id = ?'; $params[] = $f['set']; }
$w = implode(' AND ', $where);
$total = (int)val("SELECT COUNT(*) FROM questions q WHERE $w", $params);
$per = 20;
$pages = max(1, (int)ceil($total / $per));
$pg = min($pages, max(1, input_int('page', 1)));
$list = rows("SELECT q.*, " . (qsets_on() ? 'qs.name set_name,' : '') . " s.name subject_name, s.color subject_color, g.name grade_name, o.name owner_name,
                     (SELECT COUNT(*) FROM lesson_questions lq WHERE lq.question_id = q.id) used
                FROM questions q LEFT JOIN subjects s ON s.id = q.subject_id LEFT JOIN grades g ON g.id = q.grade_id LEFT JOIN users o ON o.id = q.owner_id" . (qsets_on() ? ' LEFT JOIN question_sets qs ON qs.id = q.set_id' : '') . "
               WHERE $w ORDER BY " . ($f['set'] && $f['set'] !== 'none' ? 'q.id ASC' : 'q.id DESC') . "  LIMIT $per OFFSET " . (($pg - 1) * $per), $params);

$mineWhere = $isAdmin ? '1=1' : 'owner_id = ' . (int)$u['id'];
$stats = row("SELECT COUNT(*) n, SUM(difficulty = 'easy') e, SUM(difficulty = 'medium') m, SUM(difficulty = 'hard') h, COUNT(DISTINCT topic) t FROM questions WHERE $mineWhere");
$subjects = rows('SELECT id, name FROM subjects ORDER BY sort_order, name');
$grades = rows('SELECT id, name FROM grades ORDER BY sort_order');
$topics = array_column(rows("SELECT DISTINCT topic FROM questions WHERE topic IS NOT NULL AND topic <> '' " . ($scope === 'mine' ? 'AND owner_id = ' . (int)$u['id'] : '') . ' ORDER BY topic LIMIT 300'), 'topic');
$types = question_types();
$sets = qsets_for($u, $scope === 'all');
$noSet = qsets_on() ? (int)val('SELECT COUNT(*) FROM questions WHERE set_id IS NULL' . ($scope === 'mine' ? ' AND owner_id = ' . (int)$u['id'] : '')) : 0;
$openReports = (int)val("SELECT COUNT(*) FROM question_reports r JOIN questions q ON q.id = r.question_id WHERE r.status = 'open'" . ($isAdmin ? '' : ' AND q.owner_id = ' . (int)$u['id']));

app_start('Ngân hàng câu hỏi', 't_questions');
page_head('Ngân hàng câu hỏi', 'Soạn một lần, dùng lại cho mọi bài kiểm tra · chấm điểm tự động',
    '<a class="btn btn-outline" href="' . e(url('t_qreports')) . '">' . icon('flag') . 'Báo lỗi từ học sinh' . ($openReports ? ' <span class="badge b-red">' . $openReports . '</span>' : '') . '</a>'
    . '<a class="btn btn-outline" href="' . e(url('t_passages')) . '">' . icon('headphones') . 'Đoạn văn & bài nghe</a>'
    . '<a class="btn btn-outline" href="' . e(url('t_qimport')) . '">' . icon('sheet') . 'Excel / Moodle</a>'
    . '<a class="btn btn-outline" href="' . e(url('t_smartimport')) . '">' . icon('upload') . 'Nhập đề Word / PDF</a>'
    . '<a class="btn btn-ai" href="' . e(url('t_aigen')) . '">' . icon('sparkle') . 'AI soạn câu hỏi</a>'
    . '<a class="btn btn-primary" href="' . e(url('t_question', array_filter(['subject' => $f['subject'], 'grade' => $f['grade'], 'topic' => $f['topic'], 'set' => $curSet['id'] ?? null]))) . '">' . icon('plus') . 'Soạn câu hỏi</a>');
?>
<?php $own = $scope === 'mine' ? ' AND owner_id = ' . (int)$u['id'] : '';
      $cc = []; foreach (rows("SELECT COALESCE(cog_level, 'none') c, COUNT(*) k, SUM(real_life) r FROM questions WHERE type <> 'speaking'" . $own . ' GROUP BY c') as $r) $cc[$r['c']] = $r;
      $nAll = array_sum(array_map(fn($r) => (int)$r['k'], $cc)); $nReal = array_sum(array_map(fn($r) => (int)$r['r'], $cc)); $nNone = (int)($cc['none']['k'] ?? 0); ?>
<?php if ($nAll): ?>
<section class="card card-pad cogbar" data-anim>
  <div class="cogbar-top">
    <div><h2 class="card-title" style="margin:0"><?= icon('layers') ?> Mức độ nhận thức trong ngân hàng</h2>
      <p class="small muted" style="margin:4px 0 0">Hệ thống dùng mức này để rút đề vừa sức cho từng lớp: lớp Yếu nhiều câu Nhận biết, lớp Giỏi nhiều Vận dụng, luôn xếp từ dễ đến khó.</p></div>
    <?php if ($nNone): ?><form method="post" data-busy="Đang phân loại…"><?= csrf_field() ?><input type="hidden" name="action" value="classify"><button class="btn btn-ai"><?= icon('sparkle') ?>Phân loại tự động <?= $nNone ?> câu</button></form>
    <?php else: ?><span class="badge b-green"><?= icon('check-circle') ?>Đã phân loại đủ</span><?php endif; ?>
  </div>
  <div class="cogbar-bar" role="img" aria-label="Tỉ lệ câu theo mức nhận thức">
    <?php foreach (['nb' => 'Nhận biết', 'th' => 'Thông hiểu', 'vd' => 'Vận dụng', 'vdc' => 'Vận dụng cao', 'none' => 'Chưa phân loại'] as $k => $lbl): $n = (int)($cc[$k]['k'] ?? 0); if (!$n) continue; ?>
      <a class="cb-<?= $k ?>" style="flex:<?= $n ?>" href="<?= e(url('t_questions', ['cog' => $k])) ?>" title="<?= e($lbl) ?>: <?= $n ?> câu"><span><?= e($lbl) ?> · <?= $n ?></span></a>
    <?php endforeach; ?>
  </div>
  <div class="small muted mt-1"><?= icon('globe', 'ic-xs') ?> <?= $nReal ?> câu là bài toán thực tiễn · tổng <?= $nAll ?> câu</div>
</section>
<?php endif; ?>
<div class="grid g-4" data-anim>
  <div class="card stat"><span class="stat-ic"><?= icon('database') ?></span><div><div class="stat-label"><?= $isAdmin ? 'Toàn hệ thống' : 'Câu hỏi của tôi' ?></div><div class="stat-value" data-count="<?= (int)$stats['n'] ?>"><?= num((int)$stats['n']) ?></div></div></div>
  <div class="card stat"><span class="stat-ic green"><?= icon('check-circle') ?></span><div><div class="stat-label">Mức dễ</div><div class="stat-value" data-count="<?= (int)$stats['e'] ?>"><?= (int)$stats['e'] ?></div></div></div>
  <div class="card stat"><span class="stat-ic amber"><?= icon('target') ?></span><div><div class="stat-label">Mức vừa</div><div class="stat-value" data-count="<?= (int)$stats['m'] ?>"><?= (int)$stats['m'] ?></div></div></div>
  <div class="card stat"><span class="stat-ic red"><?= icon('flame') ?></span><div><div class="stat-label">Mức khó</div><div class="stat-value" data-count="<?= (int)$stats['h'] ?>"><?= (int)$stats['h'] ?></div></div></div>
</div>

<?php if (!$isAdmin): ?>
<div class="tabs mt-3">
  <a class="tab<?= $scope === 'mine' ? ' active' : '' ?>" href="<?= e(url('t_questions')) ?>">Câu hỏi của tôi</a>
  <a class="tab<?= $scope === 'all' ? ' active' : '' ?>" href="<?= e(url('t_questions', ['scope' => 'all'])) ?>">Toàn trường</a>
</div>
<?php else: ?><div class="mt-3"></div><?php endif; ?>

<?php if (qsets_on()): ?>
<div class="qset-bar" data-anim>
  <span class="qset-bar-label"><?= icon('folder') ?>Thư mục</span>
  <a class="qset-chip<?= !$f['set'] ? ' on' : '' ?>" href="<?= e(url('t_questions', array_filter(['scope' => $scope === 'all' && !$isAdmin ? 'all' : null]))) ?>">Tất cả</a>
  <?php foreach ($sets as $st): ?><a class="qset-chip<?= $f['set'] === (int)$st['id'] ? ' on' : '' ?>" href="<?= e(url('t_questions', array_filter(['set' => $st['id'], 'scope' => $scope === 'all' && !$isAdmin ? 'all' : null]))) ?>"><?= icon('folder') ?><?= e($st['name']) ?><small><?= (int)$st['n'] ?></small></a><?php endforeach; ?>
  <?php if ($sets && $noSet): ?><a class="qset-chip<?= $f['set'] === 'none' ? ' on' : '' ?>" href="<?= e(url('t_questions', array_filter(['set' => 'none', 'scope' => $scope === 'all' && !$isAdmin ? 'all' : null]))) ?>">Chưa xếp thư mục<small><?= $noSet ?></small></a><?php endif; ?>
  <a class="qset-chip qset-add" href="<?= e(url('t_qimport')) ?>"><?= icon('upload') ?>Nhập tệp thành thư mục mới</a>
</div>
<?php if ($curSet): $canSet = can_manage_qset($u, $curSet); ?>
<div class="card qset-head" data-anim>
  <span class="qset-head-ic"><?= icon('folder') ?></span>
  <div class="grow"><b><?= e($curSet['name']) ?></b><small class="muted"><?= num($total) ?> câu hỏi · tạo ngày <?= e(date('d/m/Y', strtotime($curSet['created_at']))) ?> · dùng khi soạn bài kiểm tra: chọn thư mục này rồi bấm “Chọn cả thư mục”</small></div>
  <a class="btn btn-sm btn-outline" href="<?= e(url('t_question', ['set' => $curSet['id']])) ?>"><?= icon('plus') ?>Thêm câu</a>
  <?php if ($canSet): ?>
    <details class="qset-menu"><summary class="btn btn-sm btn-ghost"><?= icon('edit') ?>Đổi tên / xóa</summary>
      <div class="card card-pad qset-pop">
        <form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="action" value="set_rename"><input type="hidden" name="set_id" value="<?= (int)$curSet['id'] ?>"><input class="input grow" type="text" name="name" value="<?= e($curSet['name']) ?>" maxlength="160" aria-label="Tên thư mục"><button class="btn btn-sm btn-primary"><?= icon('check') ?>Lưu tên</button></form>
        <div class="row mt-2">
          <form method="post" data-confirm="Xóa thư mục “<?= e($curSet['name']) ?>”? Các câu hỏi vẫn giữ trong ngân hàng."><?= csrf_field() ?><input type="hidden" name="action" value="set_delete"><input type="hidden" name="set_id" value="<?= (int)$curSet['id'] ?>"><button class="btn btn-sm btn-outline"><?= icon('folder') ?>Chỉ xóa thư mục</button></form>
          <form method="post" data-confirm="Xóa thư mục và toàn bộ <?= (int)$total ?> câu hỏi trong đó? Câu hỏi đang dùng trong bài kiểm tra sẽ bị gỡ khỏi bài." data-danger><?= csrf_field() ?><input type="hidden" name="action" value="set_purge"><input type="hidden" name="set_id" value="<?= (int)$curSet['id'] ?>"><button class="btn btn-sm btn-outline" style="color:var(--red-600)"><?= icon('trash') ?>Xóa cả thư mục và câu hỏi</button></form>
        </div>
      </div>
    </details>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php endif; ?>

<form class="filters" method="get" data-anim>
  <?php if ($f['set']): ?><input type="hidden" name="set" value="<?= e((string)$f['set']) ?>"><?php endif; ?>
  <input type="hidden" name="p" value="t_questions"><?php if ($scope === 'all' && !$isAdmin): ?><input type="hidden" name="scope" value="all"><?php endif; ?>
  <div class="search-box"><?= icon('search') ?><input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Tìm nội dung câu hỏi, nhấn Enter" aria-label="Tìm câu hỏi"></div>
  <select class="select-sm" name="subject" data-autosubmit aria-label="Môn"><option value="">Mọi môn</option><?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"<?= $f['subject'] === (int)$s['id'] ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select>
  <select class="select-sm" name="grade" data-autosubmit aria-label="Khối"><option value="">Mọi khối</option><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"<?= $f['grade'] === (int)$g['id'] ? ' selected' : '' ?>><?= e($g['name']) ?></option><?php endforeach; ?></select>
  <select class="select-sm" name="topic" data-autosubmit aria-label="Chủ đề"><option value="">Mọi chủ đề</option><?php foreach ($topics as $t): ?><option<?= $f['topic'] === $t ? ' selected' : '' ?>><?= e($t) ?></option><?php endforeach; ?></select>
  <select class="select-sm" name="difficulty" data-autosubmit aria-label="Độ khó"><option value="">Mọi độ khó</option><?php foreach (['easy', 'medium', 'hard'] as $d): ?><option value="<?= $d ?>"<?= $f['difficulty'] === $d ? ' selected' : '' ?>><?= e(difficulty_label($d)) ?></option><?php endforeach; ?></select>
  <select class="select-sm" name="cog" data-autosubmit aria-label="Mức độ nhận thức"><option value="">Mọi mức độ nhận thức</option><?php foreach (cog_levels() as $k => $lbl): ?><option value="<?= $k ?>"<?= $f['cog'] === $k ? ' selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?><option value="none"<?= $f['cog'] === 'none' ? ' selected' : '' ?>>Chưa phân loại</option></select>
  <select class="select-sm" name="type" data-autosubmit aria-label="Dạng câu"><option value="">Mọi dạng</option><?php foreach ($types as $k => [$lbl]): ?><option value="<?= $k ?>"<?= $f['type'] === $k ? ' selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?></select>
</form>

<div class="row-between mt-2 small muted" style="padding:0 4px"><span><?= num($total) ?> câu hỏi phù hợp</span><?php if (array_filter([$f['q'], $f['subject'], $f['grade'], $f['difficulty'], $f['type'], $f['topic'], $f['cog'], $f['set']])): ?><a href="<?= e(url('t_questions', $scope === 'all' && !$isAdmin ? ['scope' => 'all'] : [])) ?>">Bỏ lọc</a><?php endif; ?></div>

<div class="stack mt-2">
  <?php if (!$list): ?>
    <div class="card"><?= empty_state('database', $total || $f['q'] ? 'Không có câu hỏi phù hợp' : 'Ngân hàng câu hỏi đang trống', 'Soạn từng câu hoặc nhập hàng loạt từ tệp Excel theo mẫu.', '<div class="row" style="justify-content:center"><a class="btn btn-primary" href="' . e(url('t_question')) . '">' . icon('plus') . 'Soạn câu hỏi</a><a class="btn btn-outline" href="' . e(url('t_qimport')) . '">' . icon('sheet') . 'Nhập từ Excel</a></div>') ?></div>
  <?php endif; ?>
  <?php foreach ($list as $i => $q): $opts = q_options($q); $ans = q_answer($q); $mine = can_manage_question($u, $q); ?>
    <article class="card qcard" data-anim>
      <div class="qcard-head">
        <span class="qnum"><?= ($pg - 1) * $per + $i + 1 ?></span>
        <div class="row grow" style="gap:6px">
          <?= difficulty_badge($q['difficulty']) ?><?= cog_badge($q['cog_level'] ?? null) ?><?= real_badge($q['real_life'] ?? 0) ?><?= (int)($q['cog_auto'] ?? 0) === 2 ? '<span class="badge" title="Mức nhận thức do AI phân loại">' . icon('sparkle') . 'AI</span>' : '' ?>
          <span class="badge"><?= icon($types[$q['type']][1]) ?><?= e($types[$q['type']][0]) ?></span>
          <?php if ($q['subject_name']): ?><span class="subject-tag" style="--c:<?= e($q['subject_color'] ?: '#1D3B9A') ?>"><?= e($q['subject_name']) ?></span><?php endif; ?>
          <?php if ($q['grade_name']): ?><span class="badge"><?= e($q['grade_name']) ?></span><?php endif; ?>
          <?php if ($q['topic']): ?><span class="badge b-blue"><?= e($q['topic']) ?></span><?php endif; ?>
          <?php if (!empty($q['set_name']) && !$curSet): ?><a class="badge qset-badge" href="<?= e(url('t_questions', ['set' => $q['set_id']])) ?>"><?= icon('folder') ?><?= e($q['set_name']) ?></a><?php endif; ?>
          <?php if ($q['used']): ?><span class="badge b-green" title="Đang dùng trong bài kiểm tra"><?= icon('quiz') ?><?= (int)$q['used'] ?> bài</span><?php endif; ?>
        </div>
        <?php if ($mine): ?>
          <a class="btn btn-sm btn-icon btn-ghost" href="<?= e(url('t_question', ['id' => $q['id']])) ?>" aria-label="Sửa câu hỏi"><?= icon('edit') ?></a>
          <form method="post" data-confirm="Xóa câu hỏi này?<?= $q['used'] ? ' Câu hỏi đang được dùng trong ' . (int)$q['used'] . ' bài kiểm tra và sẽ bị gỡ khỏi các bài đó.' : '' ?>" data-danger><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$q['id'] ?>"><button class="btn btn-sm btn-icon btn-ghost" aria-label="Xóa câu hỏi"><?= icon('trash') ?></button></form>
        <?php else: ?><span class="small muted"><?= e($q['owner_name'] ?? '') ?></span><?php endif; ?>
      </div>
      <div class="qcard-body">
        <div class="qcontent"><?= rich_text($q['content']) ?></div>
        <?php if (!empty($q['passage_id']) && ($pq = passage((int)$q['passage_id']))): ?><div class="small muted" style="margin:-4px 0 8px"><?= icon($pq['kind'] === 'audio' ? 'headphones' : 'book-open') ?> Thuộc <a href="<?= e(url('t_passage', ['id' => $pq['id']])) ?>"><?= e($pq['title']) ?></a></div><?php endif; ?>
        <?php if (q_open($q)): ?>
          <div class="qopts"><div class="qopt"><span class="qkey"><?= icon($q['type'] === 'speaking' ? 'mic' : 'pen') ?></span><span><b>Tiêu chí chấm:</b> <?= nl2br(e(mb_strimwidth((string)$ans, 0, 400, '…'))) ?: '<span class="muted">(chưa có, AI chấm theo yêu cầu đề)</span>' ?></span></div></div>
        <?php elseif ($q['type'] === 'short'): ?>
          <div class="qopts"><div class="qopt correct"><span class="qkey"><?= icon('check') ?></span><span>Đáp án chấp nhận: <b><?= rich_text(implode('  |  ', (array)$ans), true) ?></b></span></div></div>
        <?php else: ?>
          <div class="qopts<?= count($opts) > 2 && max(array_map('mb_strlen', $opts)) < 28 ? ' qopts-2' : '' ?>">
            <?php foreach ($opts as $k => $o): $ok = in_array($k, array_map('intval', (array)$ans), true); ?>
              <div class="qopt<?= $ok ? ' correct' : '' ?>"><span class="qkey"><?= chr(65 + $k) ?></span><span><?= rich_text($o, true) ?></span></div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <?php if (!empty($q['hint'])): ?><div class="small muted" style="margin:6px 0"><?= icon('lightbulb') ?> <b>Gợi ý:</b> <?= rich_text($q['hint'], true) ?></div><?php endif; ?>
        <?php if ($q['explanation']): ?><details class="qexpl"><summary><?= icon('info') ?>Lời giải</summary><div><?= rich_text($q['explanation']) ?></div></details><?php endif; ?>
      </div>
    </article>
  <?php endforeach; ?>
</div>
<?php if ($pages > 1): ?>
  <div class="pager mt-3">
    <?php for ($i = 1; $i <= $pages; $i++): ?>
      <?php if ($i === $pg): ?><span class="on"><?= $i ?></span><?php else: ?><a href="<?= e(url('t_questions', array_filter($f + ['page' => $i]))) ?>"><?= $i ?></a><?php endif; ?>
    <?php endfor; ?>
  </div>
<?php endif; ?>
<?php app_end();
