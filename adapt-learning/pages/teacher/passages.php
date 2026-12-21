<?php
/** Đoạn văn / bài nghe dùng chung cho nhiều câu hỏi (đọc hiểu, nghe hiểu – luyện thi chứng chỉ) */
$u = require_role('teacher', 'admin');
$isAdmin = $u['role'] === 'admin';
$kw = trim((string)input('q'));
$where = ['1=1']; $params = [];
if (!$isAdmin) { $where[] = 'p.owner_id = ?'; $params[] = $u['id']; }
if ($kw !== '') { $where[] = '(p.title LIKE ? OR p.content LIKE ?)'; $params[] = '%' . $kw . '%'; $params[] = '%' . $kw . '%'; }
if (in_array(input('kind'), ['text', 'audio'], true)) { $where[] = 'p.kind = ?'; $params[] = input('kind'); }
$list = rows('SELECT p.*, s.name subject_name, g.name grade_name, o.name owner_name, (SELECT COUNT(*) FROM questions q WHERE q.passage_id = p.id) nq
                FROM passages p LEFT JOIN subjects s ON s.id = p.subject_id LEFT JOIN grades g ON g.id = p.grade_id LEFT JOIN users o ON o.id = p.owner_id
               WHERE ' . implode(' AND ', $where) . ' ORDER BY p.id DESC LIMIT 300', $params);

app_start('Đoạn văn & bài nghe', 't_questions');
page_head('Đoạn văn & bài nghe', 'Dùng chung cho nhiều câu hỏi: đọc hiểu, nghe hiểu, dạng đề Cambridge, IELTS…',
    '<a class="btn btn-primary" href="' . e(url('t_passage', ['kind' => 'audio'])) . '">' . icon('headphones') . 'Thêm bài nghe</a> <a class="btn btn-outline" href="' . e(url('t_passage', ['kind' => 'text'])) . '">' . icon('book-open') . 'Thêm đoạn văn</a>',
    crumbs(['Ngân hàng câu hỏi' => url('t_questions'), 'Đoạn văn & bài nghe' => null]));
?>
<section class="card" data-anim>
  <form class="card-head row" method="get" style="gap:10px;flex-wrap:wrap">
    <input type="hidden" name="p" value="t_passages">
    <div class="input-icon grow" style="min-width:220px"><?= icon('search') ?><input class="input" type="search" name="q" value="<?= e($kw) ?>" placeholder="Tìm theo tên, nội dung…"></div>
    <select name="kind" onchange="this.form.submit()"><option value="">Tất cả</option><option value="text"<?= input('kind') === 'text' ? ' selected' : '' ?>>Đoạn văn (đọc)</option><option value="audio"<?= input('kind') === 'audio' ? ' selected' : '' ?>>Bài nghe</option></select>
    <button class="btn btn-ghost"><?= icon('search') ?>Tìm</button>
  </form>
  <?php if (!$list): ?>
    <?= empty_state('headphones', 'Chưa có đoạn văn hay bài nghe nào', 'Tạo bài nghe (tải tệp mp3 hoặc dán lời thoại để máy đọc) hoặc đoạn văn đọc hiểu, rồi soạn các câu hỏi đi kèm.', '<a class="btn btn-primary" href="' . e(url('t_passage', ['kind' => 'audio'])) . '">' . icon('plus') . 'Thêm bài nghe</a>') ?>
  <?php else: ?>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>Tên</th><th>Loại</th><th>Môn · Khối</th><th class="text-right">Số câu</th><?= $isAdmin ? '<th>Người soạn</th>' : '' ?><th></th></tr></thead>
      <tbody><?php foreach ($list as $p): ?>
        <tr>
          <td><a href="<?= e(url('t_passage', ['id' => $p['id']])) ?>"><b><?= e($p['title']) ?></b></a><div class="small muted ellipsis" style="max-width:420px"><?= e(mb_strimwidth(trim(strip_tags((string)($p['content'] ?: $p['transcript']))), 0, 110, '…')) ?></div></td>
          <td><?= $p['kind'] === 'audio' ? '<span class="badge b-blue">' . icon('headphones') . 'Bài nghe' . ($p['audio_url'] ? '' : ' · máy đọc') . '</span>' : '<span class="badge">' . icon('book-open') . 'Đoạn văn</span>' ?></td>
          <td class="small"><?= e(trim(($p['subject_name'] ?? '') . ' · ' . ($p['grade_name'] ?? ''), ' ·')) ?></td>
          <td class="text-right"><?= (int)$p['nq'] ?></td>
          <?= $isAdmin ? '<td class="small muted">' . e((string)$p['owner_name']) . '</td>' : '' ?>
          <td class="text-right"><a class="btn btn-sm btn-ghost" href="<?= e(url('t_question', ['passage' => $p['id']])) ?>"><?= icon('plus') ?>Thêm câu</a> <a class="btn btn-sm btn-ghost btn-icon" href="<?= e(url('t_passage', ['id' => $p['id']])) ?>" aria-label="Sửa"><?= icon('edit') ?></a></td>
        </tr>
      <?php endforeach; ?></tbody>
    </table></div>
  <?php endif; ?>
</section>
<?php app_end();
