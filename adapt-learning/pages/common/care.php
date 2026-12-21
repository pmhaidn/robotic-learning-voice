<?php
/** Giáo viên / quản trị: tình hình học sinh — ai cần quan tâm, vì sao, nên làm gì, ai đã quan tâm */
$u = require_role('teacher', 'admin');

if (is_post() && input('action') === 'care_note') {
    verify_csrf();
    $sid = input_int('student_id');
    $ok = care_note_save($u, $sid, input('kind'), input('note'));
    if (is_ajax()) json_out($ok ? ['ok' => true, 'msg' => 'Đã ghi nhận. Cảm ơn thầy cô đã quan tâm em!'] : ['ok' => false, 'error' => 'Bạn không phụ trách học sinh này.']);
    flash($ok ? 'success' : 'error', $ok ? 'Đã ghi nhận. Cảm ơn thầy cô đã quan tâm em!' : 'Bạn không phụ trách học sinh này.');
    redirect(url('care', array_filter(['class' => input_int('class'), 'level' => input('level')])) . '#s' . $sid);
}

$classId = input_int('class');
$level = isset(CARE_LEVELS[$_GET['level'] ?? '']) ? $_GET['level'] : '';
$b = care_board($u, $classId);
$rows = $level ? array_values(array_filter($b['rows'], fn($r) => $r['level'] === $level)) : $b['rows'];
$self = fn(array $extra = []) => url('care', array_filter(['class' => $classId, 'level' => $level] + $extra, fn($v) => $v !== '' && $v !== 0 && $v !== null));

app_start('Tình hình học sinh', 'care');
page_head('Tình hình học sinh',
    'Hệ thống tự tổng hợp từ cách các em làm bài, số ngày học, bài tập và buổi học trực tuyến · 14 ngày gần nhất. Không cần học sinh tự khai.',
    count($b['classes']) > 1 || $u['role'] === 'admin'
        ? '<form method="get" action="' . e(url('care')) . '" class="row"><select class="select-sm" name="class" onchange="this.form.submit()" aria-label="Chọn lớp"><option value="0">' . ($u['role'] === 'admin' ? 'Toàn trung tâm' : 'Tất cả lớp của tôi') . '</option>'
          . implode('', array_map(fn($id, $n) => '<option value="' . $id . '"' . ($id === $classId ? ' selected' : '') . '>' . e($n) . '</option>', array_keys($b['classes']), $b['classes'])) . '</select>'
          . ($level ? '<input type="hidden" name="level" value="' . e($level) . '">' : '') . '</form>'
        : '');
?>
<div class="care-top" data-anim>
  <div class="grid g-4">
    <?php foreach (CARE_LEVELS as $k => [$lbl]): ?>
      <a class="card stat care-stat care-stat-<?= $k ?><?= $level === $k ? ' on' : '' ?>" href="<?= e($level === $k ? $self(['level' => '']) : $self(['level' => $k])) ?>">
        <span class="care-dot"></span><div><b><?= (int)$b['sum'][$k] ?></b><small><?= e($lbl) ?></small></div></a>
    <?php endforeach; ?>
    <div class="card stat care-stat care-stat-cared"><span class="care-dot"><?= icon('check') ?></span><div><b><?= (int)$b['sum']['cared'] ?></b><small>Đã được quan tâm (7 ngày)</small></div></div>
  </div>
  <div class="card card-pad mt-3">
    <div class="row-between"><h2 class="card-title" style="margin:0"><?= icon('heart') ?> Cảm xúc học tập<?= $classId ? ' · ' . e($b['classes'][$classId] ?? '') : '' ?></h2><small class="muted"><?= (int)$b['sum']['total'] ?> học sinh</small></div>
    <div class="lm-moods af-moods mt-2"><?php foreach (AFFECT_STATES as $sk => [$emo, $lbl]): ?><span><i><?= $emo ?></i><b><?= (int)$b['states'][$sk] ?></b><small><?= e($lbl) ?></small></span><?php endforeach; ?></div>
  </div>
</div>

<div class="row-between mt-4" style="margin-bottom:10px">
  <h2 class="section-title" style="margin:0"><?= $level ? e(CARE_LEVELS[$level][0]) : 'Tất cả học sinh' ?> <small class="muted">(<?= count($rows) ?>)</small></h2>
  <div class="care-chips"><a class="pill<?= !$level ? ' on' : '' ?>" href="<?= e($self(['level' => ''])) ?>">Tất cả</a><?php foreach (CARE_LEVELS as $k => [$lbl]): ?><a class="pill<?= $level === $k ? ' on' : '' ?>" href="<?= e($self(['level' => $k])) ?>"><?= e($lbl) ?></a><?php endforeach; ?></div>
</div>

<?php if (!$rows): ?>
  <div class="card card-pad empty"><?= icon('check-circle') ?><p><?= $b['sum']['total'] ? 'Không có học sinh nào ở mức này.' : 'Chưa có học sinh nào trong lớp của bạn.' ?></p></div>
<?php else: ?>
<div class="care-list">
  <?php foreach ($rows as $r): $af = $r['affect']; $st = $r['state']; ?>
    <article class="card care-row care-<?= e($r['level']) ?>" id="s<?= $r['id'] ?>">
      <div class="care-who">
        <?= avatar($r['user']) ?>
        <div class="grow" style="min-width:0">
          <a class="care-name" href="<?= e(url('learner', ['id' => $r['id']])) ?>"><?= e($r['user']['name']) ?></a>
          <small class="muted ellipsis"><?= e($r['classes'] ? implode(', ', $r['classes']) : 'Tự học') ?><?= $r['idle'] !== null ? ' · học gần nhất ' . ($r['idle'] === 0 ? 'hôm nay' : $r['idle'] . ' ngày trước') : '' ?></small>
        </div>
        <span class="badge <?= CARE_LEVELS[$r['level']][1] ?>"><?= e(CARE_LEVELS[$r['level']][0]) ?></span>
      </div>
      <div class="care-mood">
        <span class="care-emo" title="<?= e($st ? AFFECT_STATES[$st][1] : 'Chưa đủ dữ liệu') ?>"><?= $st ? AFFECT_STATES[$st][0] : '·' ?></span>
        <div style="min-width:0">
          <b><?= e($st ? AFFECT_STATES[$st][1] : 'Chưa đủ dữ liệu') ?></b>
          <div class="af-strip sm"><?php foreach ($af['days'] as [$day, $s]): ?><span class="af-d<?= $s ? ' af-' . e(AFFECT_STATES[$s][2]) : '' ?>" title="<?= e(date('d/m', strtotime($day)) . ': ' . ($s ? AFFECT_STATES[$s][1] : 'không học')) ?>"><?= $s ? AFFECT_STATES[$s][0] : '' ?></span><?php endforeach; ?></div>
        </div>
      </div>
      <div class="care-why">
        <?php if ($r['why']): ?><ul><?php foreach (array_slice($r['why'], 0, 4) as $w): ?><li><?= e($w) ?></li><?php endforeach; ?></ul>
        <?php else: ?><p class="muted small" style="margin:0"><?= icon('check-circle') ?> Không có dấu hiệu đáng lo.</p><?php endif; ?>
        <p class="care-tip"><?= icon('lightbulb') ?><span><?= e($r['tip']) ?></span></p>
      </div>
      <div class="care-act">
        <?php if ($r['note']): ?>
          <p class="care-last small"><?= icon(CARE_KINDS[$r['note']['kind']][1] ?? 'check') ?><span><b><?= e(CARE_KINDS[$r['note']['kind']][0] ?? 'Đã quan tâm') ?></b> · <?= e($r['note']['author'] ?? '') ?> · <?= e(time_ago($r['note']['created_at'])) ?><?= $r['note']['note'] ? '<br><span class="muted">“' . e($r['note']['note']) . '”</span>' : '' ?></span></p>
        <?php endif; ?>
        <details class="care-form">
          <summary class="btn btn-sm <?= $r['level'] === 'green' ? 'btn-ghost' : 'btn-primary' ?>"><?= icon('check') ?>Ghi nhận đã quan tâm</summary>
          <form method="post" action="<?= e(url('care')) ?>" data-care-form data-no-loading>
            <?= csrf_field() ?><input type="hidden" name="action" value="care_note"><input type="hidden" name="student_id" value="<?= $r['id'] ?>"><input type="hidden" name="class" value="<?= (int)$classId ?>"><input type="hidden" name="level" value="<?= e($level) ?>">
            <div class="care-kinds"><?php $i = 0; foreach (CARE_KINDS as $k => [$lbl, $ic]): ?><label><input type="radio" name="kind" value="<?= $k ?>"<?= $i++ === 0 ? ' checked' : '' ?>><span><?= icon($ic) ?><?= e($lbl) ?></span></label><?php endforeach; ?></div>
            <textarea class="input" name="note" rows="2" style="height:auto;padding:10px 14px" maxlength="600" placeholder="Ghi chú ngắn (không bắt buộc): em nói gì, đã thống nhất gì…"></textarea>
            <div class="row"><button class="btn btn-sm btn-primary"><?= icon('check') ?>Lưu</button><span class="small muted" data-care-msg></span></div>
          </form>
        </details>
        <div class="row care-links">
          <a class="btn btn-sm btn-ghost" href="<?= e(url('learner', ['id' => $r['id']])) ?>"><?= icon('layers') ?>Hồ sơ</a>
          <a class="btn btn-sm btn-ghost" href="<?= e(url('learner', ['id' => $r['id']])) ?>#needs"><?= icon('target') ?>Giao hỗ trợ</a>
        </div>
      </div>
    </article>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<p class="small muted mt-3"><?= icon('info') ?> Cảm xúc được <b>tự nhận biết</b> từ cách em làm bài (sai liên tiếp, bỏ dở, làm quá nhanh mà sai, học khuya, tự giác ôn…). Đây là gợi ý để thầy cô hỏi han, không phải kết luận. Mỗi sáng thứ Hai hệ thống gửi email tổng hợp cho giáo viên và quản lý.</p>
<?php app_end();
