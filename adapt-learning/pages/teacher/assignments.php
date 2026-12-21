<?php
/** Giáo viên: danh sách bài tập về nhà đã giao */
$u = require_role('teacher', 'admin');
$isAdmin = $u['role'] === 'admin';
$classes = rows("SELECT cl.id, cl.name, cl.level_tag FROM classes cl WHERE cl.status = 'active'" . ($isAdmin ? '' : ' AND cl.teacher_id = ' . (int)$u['id']) . ' ORDER BY cl.name');
$classIds = array_map('intval', array_column($classes, 'id'));
if (is_post()) {
    verify_csrf();
    $cid = input_int('class_id');
    if (!in_array($cid, $classIds, true) || mb_strlen(input('title')) < 3) { flash('error', 'Hãy chọn lớp và nhập tên bài tập.'); redirect(url('t_assignments')); }
    $due = input('due_at') ? date('Y-m-d H:i:s', strtotime(input('due_at'))) : null;
    $id = insert('assignments', ['class_id' => $cid, 'teacher_id' => $u['id'], 'title' => mb_substr(input('title'), 0, 160), 'due_at' => $due, 'status' => 'draft', 'instructions' => '']);
    flash('success', 'Đã tạo bài tập. Hãy viết đề bài, đính kèm tài liệu rồi giao cho lớp.');
    redirect(url('t_assignment', ['id' => $id, 'tab' => 'edit']));
}
$cf = input_int('class');
$where = $classIds ? 'a.class_id IN (' . implode(',', $classIds) . ')' : '0';
if ($cf && in_array($cf, $classIds, true)) $where .= ' AND a.class_id = ' . $cf;
$list = $classIds ? rows("SELECT a.*, cl.name class_name, s.color subject_color, s.icon subject_icon,
                        (SELECT COUNT(*) FROM class_students cs WHERE cs.class_id = a.class_id) total,
                        (SELECT COUNT(*) FROM assignment_submissions x WHERE x.assignment_id = a.id) submitted,
                        (SELECT COUNT(*) FROM assignment_submissions x WHERE x.assignment_id = a.id AND x.status = 'submitted') to_grade,
                        (SELECT AVG(x.score) FROM assignment_submissions x WHERE x.assignment_id = a.id AND x.status = 'graded') avg_score
                   FROM assignments a JOIN classes cl ON cl.id = a.class_id LEFT JOIN subjects s ON s.id = cl.subject_id
                  WHERE $where ORDER BY (a.status = 'draft') DESC, (a.due_at IS NULL), a.due_at DESC, a.id DESC") : [];
$toGrade = array_sum(array_column($list, 'to_grade'));
app_start('Bài tập về nhà', 't_assignments');
page_head('Bài tập về nhà', 'Giao bài theo lớp, học sinh nộp ảnh / tệp, chấm điểm với gợi ý của AI', $classes ? '<button class="btn btn-primary" type="button" data-modal-open="new-hw">' . icon('plus') . 'Giao bài tập</button>' : '');
?>
<?php if ($toGrade): ?><div class="banner placement-banner" data-anim><span class="banner-ic"><?= icon('pen') ?></span><div class="grow"><b>Có <?= $toGrade ?> bài nộp đang chờ chấm</b><span>Bấm vào bài tập để chấm. AI có thể gợi ý điểm và nhận xét, kể cả bài làm chụp ảnh.</span></div></div><div class="mt-2"></div><?php endif; ?>
<?php if (count($classes) > 1): ?>
  <div class="lchips" style="margin-bottom:14px"><a class="lchip<?= !$cf ? ' active' : '' ?>" href="<?= e(url('t_assignments')) ?>">Tất cả lớp</a><?php foreach ($classes as $c): ?><a class="lchip<?= $cf === (int)$c['id'] ? ' active' : '' ?>" href="<?= e(url('t_assignments', ['class' => $c['id']])) ?>"><?= e($c['name']) ?></a><?php endforeach; ?></div>
<?php endif; ?>
<?php if (!$classes): ?>
  <div class="card"><?= empty_state('users', 'Bạn chưa có lớp nào', 'Tạo lớp trước rồi mới giao bài tập được.') ?></div>
<?php elseif (!$list): ?>
  <div class="card"><?= empty_state('pen', 'Chưa có bài tập nào', 'Giao bài tập về nhà: học sinh chụp ảnh bài làm và nộp ngay trên điện thoại.', '<button class="btn btn-primary" type="button" data-modal-open="new-hw">' . icon('plus') . 'Giao bài tập</button>') ?></div>
<?php else: ?>
  <div class="card" data-anim><div class="table-wrap"><table class="table">
    <thead><tr><th>Bài tập</th><th>Hạn nộp</th><th class="text-center">Đã nộp</th><th class="text-center">Chờ chấm</th><th class="text-center">Điểm TB</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($list as $a): $pct = $a['total'] ? (int)round($a['submitted'] * 100 / $a['total']) : 0; ?>
      <tr>
        <td><a class="person" href="<?= e(url('t_assignment', ['id' => $a['id']])) ?>"><?= subject_tile($a['subject_icon'], $a['subject_color'], 'sm') ?><span><b><?= e($a['title']) ?></b><small><?= e($a['class_name']) ?><?= $a['status'] === 'draft' ? ' · <span class="badge b-dot">Nháp</span>' : '' ?></small></span></a></td>
        <td class="small nowrap"><?= $a['due_at'] ? e(vn_date($a['due_at'], true)) . '<br><span class="muted">' . e(hw_due_label($a['due_at'])) . '</span>' : '<span class="muted">Không hạn</span>' ?></td>
        <td class="text-center" style="min-width:120px"><b><?= (int)$a['submitted'] ?></b><span class="muted">/<?= (int)$a['total'] ?></span><div class="progress mt-1"><span style="--w:<?= $pct ?>%"></span></div></td>
        <td class="text-center"><?= $a['to_grade'] ? '<span class="badge b-amber">' . (int)$a['to_grade'] . '</span>' : '<span class="muted">0</span>' ?></td>
        <td class="text-center"><?= $a['avg_score'] !== null ? '<b>' . hw_score(round((float)$a['avg_score'] * 4) / 4) . '</b><span class="muted">/' . hw_score($a['max_score']) . '</span>' : '<span class="muted">—</span>' ?></td>
        <td class="text-right nowrap"><a class="btn btn-sm <?= $a['to_grade'] ? 'btn-primary' : 'btn-ghost' ?>" href="<?= e(url('t_assignment', ['id' => $a['id']])) ?>"><?= icon('pen') ?><?= $a['to_grade'] ? 'Chấm bài' : 'Xem' ?></a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div></div>
<?php endif; ?>

<dialog class="modal" id="new-hw" aria-labelledby="nh-title">
  <form method="post">
    <?= csrf_field() ?>
    <div class="modal-head"><h2 id="nh-title">Giao bài tập về nhà</h2><button type="button" class="btn btn-ghost btn-icon btn-sm" data-modal-close aria-label="Đóng"><?= icon('x') ?></button></div>
    <div class="modal-body form">
      <div class="field"><label for="nh-class">Lớp</label><select id="nh-class" name="class_id" required><?php foreach ($classes as $c): ?><option value="<?= (int)$c['id'] ?>"<?= $cf === (int)$c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?><?= $c['level_tag'] && mb_stripos($c['name'], lv_label($c['level_tag'])) === false ? ' (lớp ' . e(lv_label($c['level_tag'])) . ')' : '' ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="nh-title-in">Tên bài tập</label><input id="nh-title-in" type="text" name="title" required maxlength="160" placeholder="VD: Bài tập về nhà tuần 8 · Hệ phương trình"></div>
      <div class="field"><label for="nh-due">Hạn nộp</label><input id="nh-due" type="datetime-local" name="due_at" value="<?= e(date('Y-m-d\T21:00', strtotime('+3 days'))) ?>"></div>
    </div>
    <div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close>Hủy</button><button class="btn btn-primary" type="submit"><?= icon('check') ?>Tiếp tục soạn đề</button></div>
  </form>
</dialog>
<?php if (input('new')): ?><script>document.addEventListener('DOMContentLoaded', () => { const m = document.getElementById('new-hw'); if (m) { m.showModal(); m.querySelector('#nh-title-in')?.focus(); } });</script><?php endif; ?>
<?php app_end();
