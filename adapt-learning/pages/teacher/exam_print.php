<?php
/** In đề / lưu PDF: đề trình bày theo từng phần, đoạn văn / bài nghe, kèm đáp án (tùy chọn) */
$u = require_role('teacher', 'admin');
$id = input_int('id');
$e = row('SELECT ex.*, s.name subject_name, g.name grade_name FROM exams ex LEFT JOIN subjects s ON s.id = ex.subject_id LEFT JOIN grades g ON g.id = ex.grade_id WHERE ex.id = ?', [$id]);
if (!$e || ($u['role'] !== 'admin' && (int)$e['owner_id'] !== (int)$u['id'])) { http_response_code(404); render_error(404, 'Đề không tồn tại hoặc bạn không có quyền.'); return; }
$withKey = input('key') === '1';
$qs = group_by_passage(rows('SELECT q.* FROM exam_questions eq JOIN questions q ON q.id = eq.question_id WHERE eq.exam_id = ? ORDER BY eq.sort_order', [$id]));
$passages = passages_of($qs);
app_start('In đề · ' . $e['title'], 't_exams');
?>
<div class="print-bar no-print row-between" data-anim>
  <a class="btn btn-ghost" href="<?= e(url('t_exam', ['id' => $id])) ?>"><?= icon('arrow-left') ?>Về đề</a>
  <div class="row">
    <a class="btn btn-ghost" href="<?= e(url('exam_print', ['id' => $id] + ($withKey ? [] : ['key' => 1]))) ?>"><?= icon($withKey ? 'eye-off' : 'eye') ?><?= $withKey ? 'Bỏ đáp án' : 'Kèm đáp án' ?></a>
    <button class="btn btn-primary" type="button" onclick="window.print()"><?= icon('printer') ?>In / Lưu PDF</button>
  </div>
</div>
<article class="print-sheet">
  <header class="print-head">
    <div><b><?= e(setting('app_name', site_name())) ?></b><br><small><?= e(trim(($e['subject_name'] ?? '') . ' · ' . ($e['grade_name'] ?? ''), ' ·')) ?></small></div>
    <div class="text-right"><small>Thời gian: <?= (int)$e['time_limit_min'] ? (int)$e['time_limit_min'] . ' phút' : '—' ?> · <?= count($qs) ?> câu</small></div>
  </header>
  <h1 class="print-title"><?= e($e['title']) ?></h1>
  <p class="print-name">Họ và tên: ........................................................ Lớp: ............ Điểm: ............</p>
  <?php if ($e['description']): ?><div class="reading"><?= render_text($e['description']) ?></div><?php endif; ?>
  <?php $lastTopic = null; $lastP = 0; $key = [];
  foreach ($qs as $i => $q):
      $topic = trim((string)$q['topic']);
      if ($topic !== '' && $topic !== $lastTopic): $lastTopic = $topic; ?><h2 class="print-part"><?= e($topic) ?></h2><?php endif;
      $pid = (int)($q['passage_id'] ?? 0);
      if ($pid && $pid !== $lastP && isset($passages[$pid])): $pa = $passages[$pid]; ?>
        <div class="print-passage">
          <?php if ($pa['kind'] === 'audio'): ?><p class="small"><b>🎧 <?= e($pa['title']) ?></b> — nghe <?= (int)$pa['play_limit'] ?: 'nhiều' ?> lần.</p><?php endif; ?>
          <?php if (trim((string)$pa['content']) !== ''): ?><div class="qcontent"><?= rich_text((string)$pa['content']) ?></div><?php endif; ?>
          <?php if ($pa['kind'] === 'audio' && $withKey && trim((string)$pa['transcript']) !== ''): ?><div class="print-tapescript"><small><b>Lời thoại:</b></small><br><?= nl2br(e((string)$pa['transcript'])) ?></div><?php endif; ?>
        </div>
      <?php endif; $lastP = $pid;
      $opts = q_options($q); $key[] = ($i + 1) . '. ' . strip_tags(answer_text($q)); ?>
    <div class="print-q">
      <div class="qcontent"><b><?= $i + 1 ?>.</b> <?= rich_text($q['content']) ?></div>
      <?php if ($q['type'] === 'truefalse'): ?><div class="print-opts"><span>☐ Đúng</span><span>☐ Sai</span></div>
      <?php elseif ($opts): ?><div class="print-opts"><?php foreach ($opts as $k => $o): ?><span><b><?= chr(65 + $k) ?>.</b> <?= rich_text($o, true) ?></span><?php endforeach; ?></div>
      <?php elseif ($q['type'] === 'short'): ?><p>Trả lời: ..........................................................</p>
      <?php elseif ($q['type'] === 'speaking'): ?><p class="small muted">(Phần nói: học sinh trả lời trực tiếp với giáo viên hoặc thu âm trên hệ thống.)</p>
      <?php else: ?><div class="print-lines"></div><?php endif; ?>
    </div>
  <?php endforeach; ?>
  <?php if ($withKey): ?>
    <h2 class="print-part">Đáp án</h2>
    <div class="print-key"><?php foreach ($key as $k): ?><div><?= e(mb_strimwidth($k, 0, 160, '…')) ?></div><?php endforeach; ?></div>
  <?php endif; ?>
</article>
<?php app_end();
