<?php
/** Giáo viên: danh sách đề luyện & thi thử */
$u = require_role('teacher', 'admin');
$isAdmin = $u['role'] === 'admin';
if (is_post()) {
    verify_csrf();
    $title = input('title');
    if (mb_strlen($title) < 3 || !input_int('subject_id')) { flash('error', 'Hãy nhập tên đề và chọn môn.'); redirect(url('t_exams')); }
    $kind = in_array(input('kind'), ['exam', 'contest'], true) ? input('kind') : 'practice';
    $strict = $kind !== 'practice';
    $id = insert('exams', ['title' => mb_substr($title, 0, 160), 'kind' => $kind, 'subject_id' => input_int('subject_id'), 'grade_id' => input_int('grade_id') ?: null, 'owner_id' => $u['id'],
        'time_limit_min' => $kind === 'contest' ? 90 : ($kind === 'exam' ? 45 : 30), 'max_attempts' => $strict ? 1 : 0, 'show_answers' => $strict ? 'close' : 'submit', 'weighted' => $strict ? 1 : 0,
        'max_violations' => $kind === 'contest' ? 3 : 0, 'require_fullscreen' => $kind === 'contest' ? 1 : 0, 'block_copy' => $kind === 'contest' ? 1 : 0, 'shuffle' => $kind === 'contest' ? 0 : 1,
        'description' => $kind === 'contest' ? "Phòng thi chọn học sinh giỏi.\n\n- Làm **1 lần**, bài tự nộp khi hết giờ\n- Thi ở chế độ toàn màn hình, rời trang thi quá **3 lần** bài sẽ tự nộp\n- Kết quả công bố khi đóng phòng thi" : ($kind === 'exam' ? "Đề thi thử, làm nghiêm túc như thi thật.\n\n- Chỉ được làm **1 lần**\n- Đáp án công bố sau khi đóng đề" : "Đề luyện tập, làm lại bao nhiêu lần cũng được.\n\n- Nộp bài xem ngay đáp án và lời giải\n- Điểm cao nhất được tính vào **bảng xếp hạng**")]);
    if ($src = input_int('copy_from')) {
        $from = row('SELECT * FROM exams WHERE id = ?', [$src]);
        if ($from && ($isAdmin || (int)$from['owner_id'] === (int)$u['id'])) q('INSERT INTO exam_questions (exam_id, question_id, sort_order) SELECT ?, question_id, sort_order FROM exam_questions WHERE exam_id = ?', [$id, $src]);
    }
    flash('success', 'Đã tạo đề. Hãy chọn câu hỏi, đặt giờ mở và giao cho học sinh.');
    redirect(url('t_exam', ['id' => $id]));
}
$list = rows('SELECT ex.*, s.name subject_name, s.color subject_color, s.icon subject_icon, g.name grade_name, o.name owner_name,
                     (SELECT COUNT(*) FROM exam_questions eq WHERE eq.exam_id = ex.id) qn,
                     (SELECT COUNT(DISTINCT a.user_id) FROM exam_attempts a WHERE a.exam_id = ex.id AND a.submitted_at IS NOT NULL) takers,
                     (SELECT COUNT(*) FROM exam_attempts a WHERE a.exam_id = ex.id AND a.submitted_at IS NOT NULL) tries,
                     (SELECT AVG(a.percent) FROM exam_attempts a WHERE a.exam_id = ex.id AND a.submitted_at IS NOT NULL) avg_pct,
                     (SELECT COUNT(*) FROM exam_attempts a WHERE a.exam_id = ex.id AND a.needs_review = 1) review
                FROM exams ex LEFT JOIN subjects s ON s.id = ex.subject_id LEFT JOIN grades g ON g.id = ex.grade_id LEFT JOIN users o ON o.id = ex.owner_id
               WHERE ex.audience <> \'self\' AND ' . ($isAdmin ? '1=1' : 'ex.owner_id = ' . (int)$u['id']) . ' ORDER BY ex.created_at DESC');
$subjects = rows('SELECT id, name FROM subjects ORDER BY sort_order, name');
$grades = rows('SELECT id, name FROM grades ORDER BY sort_order');
app_start('Đề luyện & thi thử', 't_exams');
page_head('Đề luyện & thi thử', 'Tạo đề từ ngân hàng câu hỏi, đặt giờ mở – đóng, chấm tự động, thống kê từng câu và xếp hạng học sinh',
    '<a class="btn btn-outline" href="' . e(url('t_smartimport')) . '">' . icon('upload') . 'Nhập đề từ Word / PDF</a><button class="btn btn-primary" type="button" data-modal-open="new-exam">' . icon('plus') . 'Tạo đề mới</button>');
?>
<?php if (!$list): ?>
  <div class="card"><?= empty_state('clipboard', 'Chưa có đề nào', 'Tạo đề luyện tập (làm nhiều lần, xem lời giải ngay) hoặc đề thi thử (giới hạn lượt, có giờ mở – đóng).', '<button class="btn btn-primary" type="button" data-modal-open="new-exam">' . icon('plus') . 'Tạo đề mới</button>') ?></div>
<?php else: ?>
<div class="card" data-anim>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Đề</th><th>Loại</th><th>Trạng thái</th><th class="text-center">Số câu</th><th class="text-center">Học sinh làm</th><th class="text-center">Điểm TB</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($list as $x): $st = $x['status'] === 'published' ? exam_state($x) : 'draft'; ?>
      <tr>
        <td><a class="person" href="<?= e(url('t_exam', ['id' => $x['id']])) ?>"><?= subject_tile($x['subject_icon'], $x['subject_color'], 'sm') ?><span><b><?= e($x['title']) ?></b><small><?= e(($x['subject_name'] ?? '') . ($x['grade_name'] ? ' · ' . $x['grade_name'] : '')) ?><?= $isAdmin && $x['owner_name'] ? ' · ' . e($x['owner_name']) : '' ?></small></span></a></td>
        <td><?= exam_kind_badge($x['kind']) ?></td>
        <td><?= ['draft' => '<span class="badge b-dot">Nháp</span>', 'open' => '<span class="badge b-green b-dot">Đang mở</span>', 'upcoming' => '<span class="badge b-amber b-dot">Mở ' . e(vn_date($x['open_at'], true)) . '</span>', 'closed' => '<span class="badge b-dot">Đã đóng</span>'][$st] ?>
          <?php if ($x['review']): ?><span class="badge b-amber"><?= icon('pen') ?><?= (int)$x['review'] ?> bài chờ chấm</span><?php endif; ?></td>
        <td class="text-center"><?= (int)$x['qn'] ?><?= (int)$x['draw_count'] ? '<small class="muted"> (rút ' . (int)$x['draw_count'] . ')</small>' : '' ?></td>
        <td class="text-center"><b><?= (int)$x['takers'] ?></b><small class="muted"> · <?= (int)$x['tries'] ?> lượt</small></td>
        <td class="text-center"><?= $x['avg_pct'] !== null ? '<b class="score-pill ' . score10_class((float)$x['avg_pct'] / 10) . '">' . score10((float)$x['avg_pct']) . '</b>' : '<span class="muted">—</span>' ?></td>
        <td class="text-right nowrap"><a class="btn btn-sm btn-ghost" href="<?= e(url('t_exam', ['id' => $x['id'], 'tab' => 'results'])) ?>"><?= icon('chart') ?>Kết quả</a><a class="btn btn-sm btn-ghost btn-icon" href="<?= e(url('t_exam', ['id' => $x['id']])) ?>" title="Sửa đề"><?= icon('edit') ?></a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php endif; ?>

<dialog class="modal" id="new-exam" aria-labelledby="ne-title">
  <form method="post">
    <?= csrf_field() ?>
    <div class="modal-head"><h2 id="ne-title">Tạo đề mới</h2><button type="button" class="btn btn-ghost btn-icon btn-sm" data-modal-close aria-label="Đóng"><?= icon('x') ?></button></div>
    <div class="modal-body form">
      <div class="field"><span class="label">Loại đề</span>
        <div class="kind-pick">
          <label><input type="radio" name="kind" value="practice" checked><span><?= icon('rotate') ?><b>Luyện đề</b><small>Làm nhiều lần, xem lời giải ngay khi nộp, tính điểm cao nhất.</small></span></label>
          <label><input type="radio" name="kind" value="exam"><span><?= icon('clock') ?><b>Thi thử</b><small>Có giờ mở – đóng, giới hạn lượt, đáp án công bố sau khi đóng.</small></span></label>
          <label><input type="radio" name="kind" value="contest"><span><?= icon('shield') ?><b>Phòng thi HSG</b><small>Toàn màn hình, giám sát rời trang, chặn sao chép, theo dõi trực tiếp.</small></span></label>
        </div></div>
      <div class="field"><label for="ne-title-in">Tên đề</label><input id="ne-title-in" type="text" name="title" required maxlength="160" placeholder="VD: Thi thử giữa kỳ I · Toán 9"></div>
      <div class="form-row">
        <div class="field"><label for="ne-subject">Môn</label><select id="ne-subject" name="subject_id" required><option value="">Chọn môn</option><?php foreach ($subjects as $s): ?><option value="<?= (int)$s['id'] ?>"><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="ne-grade">Khối</label><select id="ne-grade" name="grade_id"><option value="">Mọi khối</option><?php foreach ($grades as $g): ?><option value="<?= (int)$g['id'] ?>"><?= e($g['name']) ?></option><?php endforeach; ?></select></div>
      </div>
      <?php if ($list): ?><div class="field"><label for="ne-copy">Chép câu hỏi từ đề có sẵn (không bắt buộc)</label><select id="ne-copy" name="copy_from"><option value="">Không chép</option><?php foreach ($list as $x): ?><option value="<?= (int)$x['id'] ?>"><?= e($x['title']) ?> (<?= (int)$x['qn'] ?> câu)</option><?php endforeach; ?></select></div><?php endif; ?>
    </div>
    <div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close>Hủy</button><button class="btn btn-primary" type="submit"><?= icon('check') ?>Tạo và chọn câu hỏi</button></div>
  </form>
</dialog>
<?php app_end();
