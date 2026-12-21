<?php
/** Báo lỗi câu hỏi từ học sinh: xem, sửa câu, trả lời học sinh */
$u = require_role('teacher', 'admin');
$isAdmin = $u['role'] === 'admin';
$tab = input('tab') === 'resolved' ? 'resolved' : 'open';
$own = $isAdmin ? '1=1' : 'q.owner_id = ' . (int)$u['id'];

if (is_post()) {
    verify_csrf();
    $r = row("SELECT r.*, q.owner_id FROM question_reports r JOIN questions q ON q.id = r.question_id WHERE r.id = ? AND $own", [input_int('id')]);
    if ($r && $r['status'] === 'open') {
        $reply = mb_substr(trim((string)input('reply')), 0, 500);
        q("UPDATE question_reports SET status = 'resolved', reply = ?, resolved_by = ?, resolved_at = NOW() WHERE id = ?", [$reply ?: null, $u['id'], $r['id']]);
        // Gộp: các báo lỗi khác cùng câu cũng coi như đã xử lý
        if (input('all') === '1') q("UPDATE question_reports SET status = 'resolved', reply = ?, resolved_by = ?, resolved_at = NOW() WHERE question_id = ? AND status = 'open'", [$reply ?: null, $u['id'], $r['question_id']]);
        $who = input('all') === '1' ? array_map('intval', array_column(rows('SELECT DISTINCT user_id FROM question_reports WHERE question_id = ? AND resolved_at >= NOW() - INTERVAL 1 MINUTE AND user_id IS NOT NULL', [$r['question_id']]), 'user_id')) : array_filter([(int)$r['user_id']]);
        if ($who && $reply !== '') notify($who, 'Thầy cô đã xem báo lỗi câu hỏi của em', $reply, '', 'success');
        flash('success', 'Đã đánh dấu xử lý' . ($who && $reply !== '' ? ' và gửi phản hồi cho học sinh.' : '.'));
    }
    redirect(url('t_qreports', ['tab' => $tab]));
}

$list = rows("SELECT r.*, q.content, q.type, q.options, q.answer, q.explanation, q.topic, q.owner_id, us.name student_name, rb.name resolver_name,
                     (SELECT COUNT(*) FROM question_reports r2 WHERE r2.question_id = r.question_id AND r2.status = 'open') same_open
                FROM question_reports r JOIN questions q ON q.id = r.question_id LEFT JOIN users us ON us.id = r.user_id LEFT JOIN users rb ON rb.id = r.resolved_by
               WHERE r.status = ? AND $own ORDER BY r.created_at DESC LIMIT 100", [$tab]);
$counts = row("SELECT SUM(r.status = 'open') o, SUM(r.status = 'resolved') d FROM question_reports r JOIN questions q ON q.id = r.question_id WHERE $own");
$reasons = report_reasons();
$srcLabel = ['practice' => 'Luyện tập', 'quiz' => 'Bài kiểm tra', 'exam' => 'Đề thi', 'placement' => 'Test đầu vào'];

app_start('Báo lỗi câu hỏi', 't_questions');
page_head('Báo lỗi câu hỏi', 'Học sinh báo câu sai đáp án, thiếu dữ kiện hoặc khó hiểu · sửa câu rồi trả lời các em',
    '<a class="btn btn-ghost" href="' . e(url('t_questions')) . '">' . icon('arrow-left') . 'Ngân hàng câu hỏi</a>');
?>
<div class="tabs">
  <a class="tab<?= $tab === 'open' ? ' active' : '' ?>" href="<?= e(url('t_qreports')) ?>">Chờ xử lý <span class="badge<?= (int)$counts['o'] ? ' b-red' : '' ?>"><?= (int)$counts['o'] ?></span></a>
  <a class="tab<?= $tab === 'resolved' ? ' active' : '' ?>" href="<?= e(url('t_qreports', ['tab' => 'resolved'])) ?>">Đã xử lý <span class="badge"><?= (int)$counts['d'] ?></span></a>
</div>
<div class="stack mt-2">
  <?php if (!$list): ?>
    <div class="card"><?= empty_state('check-circle', $tab === 'open' ? 'Không có báo lỗi nào đang chờ' : 'Chưa xử lý báo lỗi nào', 'Khi học sinh bấm "Báo lỗi" ở một câu hỏi, báo lỗi sẽ hiện ở đây kèm nội dung câu.') ?></div>
  <?php endif; ?>
  <?php foreach ($list as $r): $q = $r; $opts = q_options($q); $ans = q_answer($q); ?>
    <article class="card qcard" data-anim>
      <div class="qcard-head">
        <span class="badge b-red"><?= icon('message') ?><?= e($reasons[$r['reason']] ?? $r['reason']) ?></span>
        <span class="small muted grow"><?= e($r['student_name'] ?? 'Học sinh') ?> · <?= e($srcLabel[$r['source']] ?? '') ?> · <?= e(vn_date($r['created_at'], true)) ?><?= (int)$r['same_open'] > 1 ? ' · <b>' . (int)$r['same_open'] . ' báo lỗi cùng câu</b>' : '' ?></span>
        <a class="btn btn-sm btn-outline" href="<?= e(url('t_question', ['id' => $r['question_id']])) ?>"><?= icon('edit') ?>Sửa câu #<?= (int)$r['question_id'] ?></a>
      </div>
      <div class="qcard-body">
        <?php if ($r['note']): ?><div class="advice mid" style="margin-bottom:10px"><?= icon('message') ?><div><b>Học sinh viết:</b> <?= e($r['note']) ?></div></div><?php endif; ?>
        <div class="qcontent"><?= rich_text($q['content']) ?></div>
        <?php if (in_array($q['type'], ['single', 'multiple', 'truefalse'], true)): ?>
          <div class="qopts"><?php foreach ($opts as $k => $o): $ok = in_array($k, array_map('intval', (array)$ans), true); ?><div class="qopt<?= $ok ? ' correct' : '' ?>"><span class="qkey"><?= chr(65 + $k) ?></span><span><?= rich_text($o, true) ?></span></div><?php endforeach; ?></div>
        <?php elseif ($q['type'] === 'short'): ?>
          <div class="qopts"><div class="qopt correct"><span class="qkey"><?= icon('check') ?></span><span>Đáp án chấp nhận: <b><?= e(implode(' | ', (array)$ans)) ?></b></span></div></div>
        <?php endif; ?>
        <?php if ($tab === 'open'): ?>
          <form method="post" class="form mt-2"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <div class="field"><label for="rp<?= (int)$r['id'] ?>">Trả lời học sinh (không bắt buộc)</label><input id="rp<?= (int)$r['id'] ?>" type="text" name="reply" maxlength="500" placeholder="VD: Cảm ơn em, thầy đã sửa đáp án thành B."></div>
            <div class="row"><button class="btn btn-primary" type="submit"><?= icon('check') ?>Đã xử lý</button>
              <?php if ((int)$r['same_open'] > 1): ?><button class="btn btn-outline" type="submit" name="all" value="1"><?= icon('check') ?>Xử lý cả <?= (int)$r['same_open'] ?> báo lỗi của câu này</button><?php endif; ?></div>
          </form>
        <?php else: ?>
          <div class="small muted mt-2"><?= icon('check') ?> <?= e($r['resolver_name'] ?? '') ?> xử lý lúc <?= e(vn_date($r['resolved_at'], true)) ?><?= $r['reply'] ? ' · Trả lời: “' . e($r['reply']) . '”' : '' ?></div>
        <?php endif; ?>
      </div>
    </article>
  <?php endforeach; ?>
</div>
<?php app_end();
