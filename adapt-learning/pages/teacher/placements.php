<?php
/** Giáo viên: danh sách bài test đầu vào */
$u = require_role('teacher', 'admin');
$isAdmin = $u['role'] === 'admin';
if (is_post()) {
    verify_csrf();
    $title = input('title');
    if (mb_strlen($title) < 3 || !input_int('subject_id')) { flash('error', 'Hãy nhập tên bài test và chọn môn.'); redirect(url('t_placements')); }
    $id = insert('placement_tests', ['title' => mb_substr($title, 0, 160), 'subject_id' => input_int('subject_id'), 'grade_id' => input_int('grade_id') ?: null, 'owner_id' => $u['id'],
        'description' => "Bài kiểm tra giúp thầy cô biết em đang ở mức nào để xếp lớp phù hợp.\n\n- Làm trong thời gian quy định, chỉ làm **một lần**\n- Không cần ôn trước, cứ làm hết sức mình"]);
    flash('success', 'Đã tạo bài test. Hãy chọn câu hỏi rồi đăng cho học sinh.');
    redirect(url('t_placement', ['id' => $id]));
}
$list = rows('SELECT pt.*, s.name subject_name, s.color subject_color, s.icon subject_icon, g.name grade_name, o.name owner_name,
                     (SELECT COUNT(*) FROM placement_questions pq WHERE pq.test_id = pt.id) qn,
                     (SELECT COUNT(*) FROM placement_attempts pa WHERE pa.test_id = pt.id AND pa.submitted_at IS NOT NULL) an
                FROM placement_tests pt LEFT JOIN subjects s ON s.id = pt.subject_id LEFT JOIN grades g ON g.id = pt.grade_id LEFT JOIN users o ON o.id = pt.owner_id
               WHERE ' . ($isAdmin ? '1=1' : 'pt.owner_id = ' . (int)$u['id']) . ' ORDER BY pt.created_at DESC');
$dist = [];
foreach (rows("SELECT test_id, level, COUNT(*) n FROM placement_attempts WHERE submitted_at IS NOT NULL GROUP BY test_id, level") as $r) $dist[(int)$r['test_id']][$r['level']] = (int)$r['n'];
$subjects = rows('SELECT id, name FROM subjects ORDER BY sort_order, name');
$grades = rows('SELECT id, name FROM grades ORDER BY sort_order');
app_start('Test đầu vào', 't_placements');
page_head('Bài test đầu vào', 'Đánh giá năng lực học sinh mới, xếp loại Giỏi · Khá · Trung bình · Yếu theo từng chủ đề và gợi ý lớp',
    '<button class="btn btn-primary" type="button" data-modal-open="new-pt">' . icon('plus') . 'Tạo bài test</button>');
?>
<?php if (!$list): ?>
  <div class="card"><?= empty_state('target', 'Chưa có bài test đầu vào', 'Tạo bài test từ ngân hàng câu hỏi, học sinh làm xong được xếp loại và gợi ý lớp tự động.', '<button class="btn btn-primary" type="button" data-modal-open="new-pt">' . icon('plus') . 'Tạo bài test</button>') ?></div>
<?php endif; ?>
<div class="grid g-auto">
  <?php foreach ($list as $t): $d = $dist[(int)$t['id']] ?? []; $tot = array_sum($d); ?>
    <a class="card card-pad pt-card" href="<?= e(url('t_placement', ['id' => $t['id']])) ?>" data-anim>
      <div class="row" style="flex-wrap:nowrap"><?= subject_tile($t['subject_icon'], $t['subject_color']) ?><div class="grow"><b><?= e($t['title']) ?></b><div class="small muted"><?= e(($t['subject_name'] ?? '') . ($t['grade_name'] ? ' · ' . $t['grade_name'] : '')) ?></div></div>
        <?= $t['status'] === 'published' ? '<span class="badge b-green b-dot">Đang mở</span>' : '<span class="badge b-dot">Nháp</span>' ?></div>
      <div class="row small muted mt-2" style="gap:14px"><span><?= (int)$t['qn'] ?> câu trong đề</span><span><?= (int)$t['time_limit_min'] ?> phút</span><span><b style="color:var(--ink)"><?= (int)$t['an'] ?></b> học sinh đã làm</span></div>
      <?php if ($tot): ?>
        <div class="lvdist mt-2"><?php foreach (['gioi', 'kha', 'tb', 'yeu'] as $k): if (empty($d[$k])) continue; ?><span class="lv-<?= $k ?>" style="flex:<?= $d[$k] ?>" title="<?= e(lv_label($k)) ?>: <?= $d[$k] ?>"><?= $d[$k] ?></span><?php endforeach; ?></div>
        <div class="row small muted mt-1" style="gap:10px"><?php foreach (['gioi', 'kha', 'tb', 'yeu'] as $k): ?><span><i class="dot lv-<?= $k ?>"></i><?= e(lv_label($k)) ?></span><?php endforeach; ?></div>
      <?php endif; ?>
    </a>
  <?php endforeach; ?>
</div>

<dialog class="modal" id="new-pt" aria-labelledby="new-pt-title">
  <form method="post">
    <?= csrf_field() ?>
    <div class="modal-head"><h2 id="new-pt-title">Tạo bài test đầu vào</h2><button type="button" class="btn btn-ghost btn-icon btn-sm" data-modal-close aria-label="Đóng"><?= icon('x') ?></button></div>
    <div class="modal-body form">
      <div class="field"><label for="pt-title">Tên bài test</label><input id="pt-title" type="text" name="title" required maxlength="160" placeholder="VD: Kiểm tra đầu vào Toán 10"></div>
      <div class="form-row">
        <div class="field"><label for="pt-subject">Môn</label><select id="pt-subject" name="subject_id" required><option value="">Chọn môn</option><?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="pt-grade">Khối</label><select id="pt-grade" name="grade_id"><option value="">Mọi khối</option><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"><?= e($g['name']) ?></option><?php endforeach; ?></select></div>
      </div>
    </div>
    <div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close>Hủy</button><button class="btn btn-primary" type="submit"><?= icon('check') ?>Tạo và chọn câu hỏi</button></div>
  </form>
</dialog>
<?php app_end();
