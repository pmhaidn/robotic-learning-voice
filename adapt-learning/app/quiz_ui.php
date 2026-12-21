<?php
/** Giao diện dùng chung: khung làm bài trắc nghiệm và phần xem lại bài làm (bài kiểm tra, bài test đầu vào, luyện đề) */
declare(strict_types=1);

/**
 * $o: save_url, attempt_id, remain (giây hoặc null), title, exit_url, layout, qs (câu hỏi theo id), answers, note (HTML)
 */
function quiz_runner(array $o): void
{
    $layout = $o['layout']; $qs = $o['qs']; $answers = $o['answers']; $remain = $o['remain'];
    $types = question_types();
    $passages = passages_of($qs);
    $pkey = ($o['pkey'] ?? 'a') . (int)$o['attempt_id'];
    ?>
    <?php $ct = $o['contest'] ?? null; ?>
    <form method="post" class="quiz-shell<?= $ct ? ' contest' : '' ?>" data-quiz data-save-url="<?= e($o['save_url']) ?>" data-attempt="<?= (int)$o['attempt_id'] ?>"<?= $remain !== null ? ' data-remain="' . $remain . '"' : '' ?><?= !empty($o['require_all']) ? ' data-require-all' : '' ?><?= $ct ? ' data-contest data-max-violations="' . (int)$ct['max'] . '" data-violations="' . (int)$ct['violations'] . '"' . ($ct['fullscreen'] ? ' data-fullscreen' : '') . ($ct['block_copy'] ? ' data-block-copy' : '') : '' ?> novalidate>
      <?= csrf_field() ?><input type="hidden" name="attempt" value="<?= (int)$o['attempt_id'] ?>"><input type="hidden" name="action" value="submit"><input type="hidden" name="answers" value="" data-answers-field>
      <header class="quiz-bar">
        <a class="btn btn-ghost btn-sm" href="<?= e($o['exit_url']) ?>"><?= icon('arrow-left') ?><span class="hide-sm">Thoát</span></a>
        <div class="grow quiz-title"><b class="ellipsis"><?= e($o['title']) ?></b><small class="muted"><span data-answered>0</span>/<?= count($layout) ?> câu đã trả lời · <span data-save-state>Tự động lưu</span></small></div>
        <?php if ($ct): ?><span class="contest-badge" title="Số lần rời khỏi trang thi"><?= icon('shield') ?><span class="hide-sm">Giám sát</span> <b data-viol-count><?= (int)$ct['violations'] ?></b><?= (int)$ct['max'] ? '/' . (int)$ct['max'] : '' ?></span><?php endif; ?>
        <?php if ($remain !== null): ?><div class="quiz-timer" data-timer><?= icon('timer') ?><span data-timer-text><?= sprintf('%02d:%02d', intdiv($remain, 60), $remain % 60) ?></span></div><?php endif; ?>
        <button class="btn btn-red" type="submit" data-submit><?= icon('send') ?>Nộp bài</button>
      </header>
      <div class="quiz-progress"><span data-quiz-progress style="--w:0%"></span></div>

      <div class="quiz-main">
        <div class="quiz-questions">
          <?php foreach ($layout as $i => $it): $q = $qs[$it['q']]; $opts = q_options($q); $given = $answers[$q['id']] ?? null; $pa = $passages[(int)($q['passage_id'] ?? 0)] ?? null; ?>
            <section class="card qslide<?= $pa ? ' has-passage' : '' ?>" data-qslide="<?= $i ?>" data-qid="<?= (int)$q['id'] ?>" data-qtype="<?= e($q['type']) ?>">
              <div class="qslide-head">
                <span class="qnum"><?= $i + 1 ?></span>
                <span class="muted small grow">Câu <?= $i + 1 ?> / <?= count($layout) ?> · <?= $pa && $q['topic'] ? '<b>' . e($q['topic']) . '</b>' : e($types[$q['type']][0]) ?><?= $q['type'] === 'multiple' ? ' (chọn tất cả đáp án đúng)' : '' ?></span>
                <button type="button" class="flag-btn" data-flag aria-pressed="false" title="Đánh dấu câu chưa chắc chắn để xem lại"><?= icon('flag') ?><span class="hide-sm">Chưa chắc chắn</span></button>
                <span data-qhelp="<?= (int)$q['id'] ?>" data-src="<?= e($o['src'] ?? 'exam') ?>"><button type="button" class="flag-btn" data-qh="report" title="Báo lỗi câu hỏi"><?= icon('message') ?><span class="sr">Báo lỗi câu hỏi</span></button></span>
              </div>
              <?php if ($pa): ?><div class="qsplit"><div class="qsplit-left"><?= passage_html($pa, ['key' => $pkey]) ?></div><div class="qsplit-right"><?php endif; ?>
              <div class="qcontent big"><?= rich_text($q['content']) ?></div>
              <?php if ($q['type'] === 'speaking'): ?>
                <?= speaking_widget($q, $given) ?>
              <?php elseif ($q['type'] === 'essay'): ?>
                <?php $GLOBALS['NEED_MATH_DLG'] = true; ?><div class="field"><label class="sr" for="a<?= (int)$q['id'] ?>">Bài làm</label><?= math_toolbar(false) ?><?php [$eText, $ePhotos] = essay_split($given); ?><textarea id="a<?= (int)$q['id'] ?>" class="essay-input" name="a[<?= (int)$q['id'] ?>]" data-math placeholder="Gõ bài làm tại đây (công thức dùng thanh công cụ phía trên)… hoặc viết ra giấy rồi chụp ảnh ở bên dưới" maxlength="8000" spellcheck="true"><?= e($eText) ?></textarea>
                  <div class="essay-photos" data-essay-photos data-url="<?= e(url('answer_photo')) ?>">
                    <input type="hidden" class="essay-photo-list" value="<?= e(json_encode(array_map(fn($p) => ['p' => $p, 'u' => essay_photo_url($p)], $ePhotos), JSON_UNESCAPED_SLASHES)) ?>">
                    <div class="ep-list" data-ep-list></div>
                    <div class="ep-actions">
                      <label class="btn btn-outline btn-sm"><input type="file" accept="image/*" capture="environment" class="sr" data-ep-file><?= icon('camera') ?>Chụp bài làm trên giấy</label>
                      <label class="btn btn-ghost btn-sm"><input type="file" accept="image/jpeg,image/png,image/webp" multiple class="sr" data-ep-file><?= icon('image') ?>Chọn ảnh có sẵn</label>
                      <span class="small muted">Tối đa 4 ảnh · AI đọc chữ viết tay, khoanh chỗ sai ngay trên ảnh</span>
                    </div>
                  </div>
                  <span class="hint row-between"><span><?= icon('sparkle') ?> Bài tự luận được AI chấm theo tiêu chí của giáo viên ngay khi nộp.</span><span data-wordcount>0 chữ</span></span></div>
              <?php elseif ($q['type'] === 'code'): $GLOBALS['NEED_CODE'] = true; $ca = code_answer($given); $pub = code_public($q); ?>
                <?= code_widget($q, $pub, $ca, false) ?>
              <?php elseif ($q['type'] === 'short'): ?>
                <div class="field"><label class="sr" for="a<?= (int)$q['id'] ?>">Câu trả lời</label><input id="a<?= (int)$q['id'] ?>" class="short-input" type="text" name="a[<?= (int)$q['id'] ?>]" value="<?= e(is_string($given) ? $given : '') ?>" placeholder="Nhập câu trả lời của bạn…" autocomplete="off" maxlength="300"></div>
              <?php else: ?>
                <div class="choices">
                  <?php $order = $q['type'] === 'truefalse' ? [0, 1] : $it['o']; foreach ($order as $k => $oi): $sel = is_array($given) ? in_array((int)$oi, array_map('intval', $given), true) : ($given !== null && (int)$given === (int)$oi); ?>
                    <label class="choice">
                      <input type="<?= $q['type'] === 'multiple' ? 'checkbox' : 'radio' ?>" name="a[<?= (int)$q['id'] ?>]<?= $q['type'] === 'multiple' ? '[]' : '' ?>" value="<?= (int)$oi ?>"<?= $sel ? ' checked' : '' ?>>
                      <span class="choice-key"><?= $q['type'] === 'truefalse' ? icon($oi ? 'x' : 'check') : chr(65 + $k) ?></span>
                      <span class="choice-text"><?= rich_text($opts[$oi] ?? '', true) ?></span>
                    </label>
                  <?php endforeach; ?>
                  <?php if (!empty($o['dontknow'])): $dk = is_array($given) ? in_array(-1, array_map('intval', $given), true) : ($given !== null && (int)$given === -1); ?>
                    <label class="choice dontknow">
                      <input type="<?= $q['type'] === 'multiple' ? 'checkbox' : 'radio' ?>" name="a[<?= (int)$q['id'] ?>]<?= $q['type'] === 'multiple' ? '[]' : '' ?>" value="-1"<?= $dk ? ' checked' : '' ?> data-dontknow>
                      <span class="choice-key"><?= icon('help') ?></span>
                      <span class="choice-text">Em chưa học / chưa biết làm câu này <small>(tính là chưa đúng, đừng đoán bừa nhé)</small></span>
                    </label>
                  <?php endif; ?>
                </div>
              <?php endif; ?>
              <?php if ($pa): ?></div></div><?php endif; ?>
              <div class="qslide-nav">
                <button type="button" class="btn btn-ghost" data-go="<?= $i - 1 ?>"<?= $i === 0 ? ' disabled' : '' ?>><?= icon('arrow-left') ?>Câu trước</button>
                <?php if ($i < count($layout) - 1): ?><button type="button" class="btn btn-primary" data-go="<?= $i + 1 ?>">Câu tiếp<?= icon('arrow-right') ?></button>
                <?php else: ?><button type="submit" class="btn btn-red"><?= icon('send') ?>Nộp bài</button><?php endif; ?>
              </div>
            </section>
          <?php endforeach; ?>
        </div>
        <aside class="card quiz-nav">
          <div class="card-head"><h2 class="card-title" style="margin:0">Danh sách câu</h2></div>
          <div class="qgrid">
            <?php foreach ($layout as $i => $it): ?><button type="button" class="qdot" data-go="<?= $i ?>" data-dot="<?= $i ?>"><?= $i + 1 ?></button><?php endforeach; ?>
          </div>
          <div class="qlegend small muted"><span><i class="qdot sm answered"></i>Đã làm</span><span><i class="qdot sm flagged"></i>Chưa chắc chắn</span><span><i class="qdot sm"></i>Chưa làm</span></div>
          <div class="card-body small muted" style="border-top:1px solid var(--line-2)"><?= $o['note'] ?></div>
        </aside>
      </div>
    </form>
    <?= report_dialog() ?>
    <?php
}

/**
 * $o: layout, qs, answers, marks, reveal, attempt_id, ai_url (null = tắt AI), mark_url (null = không cho chấm tay)
 */
function quiz_review(array $o): void
{
    $layout = $o['layout']; $qs = $o['qs']; $answers = $o['answers']; $marks = $o['marks'] ?? []; $reveal = $o['reveal'];
    $fmt = fn($x) => rtrim(rtrim(number_format((float)$x, 2, ',', ''), '0'), ',');
    $passages = passages_of($qs); $lastP = 0;
    ?>
<h2 class="section-title mt-4">Xem lại bài làm</h2>
<div class="stack">
  <?php foreach ($layout as $i => $it): $q = $qs[$it['q']]; $opts = q_options($q); $given = $answers[$q['id']] ?? null; $mk = $marks[$q['id']] ?? null; $frac = question_fraction($q, $given, $mk); $ok = $frac >= 0.999; $ans = q_answer($q);
        $blank = $given === null || $given === '' || $given === [] || ($q['type'] === 'code' && trim(code_answer($given)['code']) === ''); $isEssay = q_open($q);
        $pid = (int)($q['passage_id'] ?? 0); if ($pid && $pid !== $lastP && isset($passages[$pid])) echo '<div class="card passage-review" data-anim>' . passage_html($passages[$pid], ['review' => true]) . '</div>'; $lastP = $pid;
        if ($q['type'] === 'code') $ok = $frac >= 0.999; $pend = $isEssay && (!$mk || !empty($mk['pending']));
        $cls = $isEssay ? ($pend ? 'wait' : ($frac >= 0.5 ? 'ok' : 'bad')) : ($ok ? 'ok' : 'bad'); ?>
    <article class="card qreview <?= $cls ?>" data-anim id="q<?= (int)$q['id'] ?>">
      <div class="qcard-head">
        <span class="qnum"><?= $i + 1 ?></span>
        <div class="grow row" style="gap:6px"><?php if ($isEssay): ?><span class="badge <?= $pend ? 'b-amber' : ($frac >= 0.5 ? 'b-green' : 'b-red') ?>"><?= icon($pend ? 'timer' : ($q['type'] === 'speaking' ? 'mic' : 'pen')) ?><?= $pend ? 'Chờ chấm' : ($q['type'] === 'speaking' ? 'Nói · ' : 'Tự luận · ') . $fmt($mk['score']) . '/10' ?></span><?php elseif ($q['type'] === 'code'): ?><span class="badge <?= $ok ? 'b-green' : ($frac > 0 ? 'b-amber' : 'b-red') ?>"><?= icon('code') ?><?= $blank ? 'Bỏ trống' : 'Đúng ' . (int)round($frac * 100) . '% test' ?></span><?php else: $dkn = is_array($given) ? in_array(-1, array_map('intval', $given), true) : (!$blank && (int)$given === -1); ?><span class="badge <?= $ok ? 'b-green' : ($dkn ? 'b-amber' : 'b-red') ?>"><?= icon($ok ? 'check' : ($dkn ? 'help' : 'x')) ?><?= $ok ? 'Đúng' : ($blank ? 'Bỏ trống' : ($dkn ? 'Chưa biết làm' : 'Sai')) ?></span><?php endif; ?><?= difficulty_badge($q['difficulty']) ?><?php if ($q['topic']): ?><span class="badge b-blue"><?= e($q['topic']) ?></span><?php endif; ?></div>
        <span class="small muted"><?= $fmt(round($it['p'] * $frac, 2)) ?>/<?= $fmt($it['p']) ?> điểm</span>
      </div>
      <div class="qcard-body">
        <div class="qcontent"><?= rich_text($q['content']) ?></div>
        <?php if ($isEssay): ?>
          <?= $blank ? '<div class="essay-answer"><span class="muted">(Bỏ trống)</span></div>' : open_answer_html($q, $given, $pend ? null : $mk) ?>
          <?php if (!$pend): ?>
            <div class="ai-mark <?= ($mk['by'] ?? '') === 'teacher' ? 'by-teacher' : '' ?>">
              <div class="ai-mark-head"><span class="ai-score"><?= $fmt($mk['score']) ?><small>/10</small></span><div><b><?= ($mk['by'] ?? '') === 'teacher' ? 'Giáo viên chấm' : (($mk['by'] ?? '') === 'ai' ? 'AI chấm theo tiêu chí của giáo viên' : 'Chấm tự động') ?></b><?php if (!empty($mk['at'])): ?><small class="muted"> · <?= e(vn_date($mk['at'], true)) ?></small><?php endif; ?></div></div>
              <?php if (!empty($mk['feedback'])): ?><?= ai_render((string)$mk['feedback']) ?><?php endif; ?>
            </div>
          <?php endif; ?>
          <?php if ($reveal && trim((string)$ans) !== ''): ?><details class="qexpl"><summary><?= icon('info') ?>Tiêu chí chấm / đáp án mẫu</summary><div><?= rich_text((string)$ans) ?></div></details><?php endif; ?>
          <?php if ($o['mark_url']): ?>
            <form method="post" action="<?= e($o['mark_url']) ?>" class="mark-form">
              <?= csrf_field() ?><input type="hidden" name="attempt" value="<?= (int)$o['attempt_id'] ?>"><input type="hidden" name="qid" value="<?= (int)$q['id'] ?>">
              <div class="field" style="max-width:130px"><label for="sc<?= (int)$q['id'] ?>">Điểm (0–10)</label><input id="sc<?= (int)$q['id'] ?>" type="number" name="score" min="0" max="10" step="0.25" value="<?= $pend ? '' : e((string)$mk['score']) ?>" required></div>
              <div class="field grow"><label for="fb<?= (int)$q['id'] ?>">Nhận xét của giáo viên</label><textarea id="fb<?= (int)$q['id'] ?>" name="feedback" style="min-height:70px"><?= e((string)($mk['feedback'] ?? '')) ?></textarea></div>
              <div class="row"><button class="btn btn-primary" name="action" value="mark"><?= icon('check') ?>Lưu điểm</button><?php if ($o['ai_url'] && !$blank): ?><button class="btn btn-ai" name="action" value="regrade" formnovalidate><?= icon('sparkle') ?><?= $pend ? 'AI chấm' : 'AI chấm lại' ?></button><?php endif; ?></div>
            </form>
          <?php endif; ?>
        <?php elseif ($q['type'] === 'code'): $GLOBALS['NEED_CODE'] = true; $ca = code_answer($given); $cc = code_config($q); ?>
          <?= code_widget($q, code_public($q, $reveal), $ca, true) ?>
          <?php if (!empty($mk['score']) || isset($mk['score'])): ?><div class="ai-mark by-teacher"><div class="ai-mark-head"><span class="ai-score"><?= $fmt($mk['score']) ?><small>/10</small></span><div><b>Giáo viên chấm lại</b></div></div><?php if (!empty($mk['feedback'])): ?><?= ai_render((string)$mk['feedback']) ?><?php endif; ?></div><?php endif; ?>
          <?php if ($reveal && trim((string)$ans) !== ''): ?><details class="qexpl"><summary><?= icon('code') ?>Lời giải mẫu</summary><pre class="code-pre"><?= e((string)$ans) ?></pre></details><?php endif; ?>
          <?php if ($o['mark_url']): ?>
            <form method="post" action="<?= e($o['mark_url']) ?>" class="mark-form">
              <?= csrf_field() ?><input type="hidden" name="attempt" value="<?= (int)$o['attempt_id'] ?>"><input type="hidden" name="qid" value="<?= (int)$q['id'] ?>">
              <div class="field" style="max-width:130px"><label for="sc<?= (int)$q['id'] ?>">Điểm (0–10)</label><input id="sc<?= (int)$q['id'] ?>" type="number" name="score" min="0" max="10" step="0.25" value="<?= isset($mk['score']) ? e((string)$mk['score']) : e((string)round($frac * 10, 2)) ?>" required></div>
              <div class="field grow"><label for="fb<?= (int)$q['id'] ?>">Nhận xét</label><textarea id="fb<?= (int)$q['id'] ?>" name="feedback" style="min-height:60px"><?= e((string)($mk['feedback'] ?? '')) ?></textarea></div>
              <div class="row"><button class="btn btn-primary" name="action" value="mark"><?= icon('check') ?>Lưu điểm câu này</button><span class="small muted">Bấm "Chạy lại tất cả test" ở trên để kiểm tra code trước khi chấm.</span></div>
            </form>
          <?php endif; ?>
        <?php elseif ($q['type'] === 'short'): ?>
          <div class="qopts">
            <div class="qopt <?= $ok ? 'correct picked' : ($blank ? '' : 'wrong picked') ?>"><span class="qkey"><?= icon('edit') ?></span><span>Bạn trả lời: <b><?= $blank ? '(bỏ trống)' : e((string)$given) ?></b></span></div>
            <?php if ($reveal && !$ok): ?><div class="qopt correct"><span class="qkey"><?= icon('check') ?></span><span>Đáp án đúng: <b><?= rich_text(implode(' hoặc ', (array)$ans), true) ?></b></span></div><?php endif; ?>
          </div>
        <?php else: ?>
          <div class="qopts">
            <?php $order = $q['type'] === 'truefalse' ? [0, 1] : $it['o'];
            foreach ($order as $k => $oi):
                $picked = is_array($given) ? in_array((int)$oi, array_map('intval', $given), true) : (!$blank && (int)$given === (int)$oi);
                $right = in_array((int)$oi, array_map('intval', (array)$ans), true);
                $cls = $picked ? ($right ? 'correct picked' : 'wrong picked') : ($right && $reveal ? 'correct' : ''); ?>
              <div class="qopt <?= $cls ?>"><span class="qkey"><?= $q['type'] === 'truefalse' ? icon($oi ? 'x' : 'check') : chr(65 + $k) ?></span><span><?= rich_text($opts[$oi] ?? '', true) ?></span><?php if ($picked): ?><span class="qtag">Bạn chọn</span><?php endif; ?></div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <?php if ($reveal && $q['explanation'] && !$isEssay): ?><div class="qexpl open"><div class="qexpl-title"><?= icon('info') ?>Lời giải</div><div><?= rich_text($q['explanation']) ?></div></div><?php endif; ?>
        <?php if (!$ok && !$isEssay && $q['type'] !== 'code' && $o['ai_url']): ?>
          <div data-ai-box>
            <button type="button" class="btn btn-sm btn-ai-ghost" data-ai-action="ai_explain" data-ai-url="<?= e($o['ai_url']) ?>" data-attempt="<?= (int)$o['attempt_id'] ?>" data-qid="<?= (int)$q['id'] ?>"><?= icon('sparkle') ?><?= $reveal ? 'AI giải thích vì sao sai' : 'AI gợi ý cách làm' ?></button>
            <div class="ai-out" data-ai-out hidden></div>
          </div>
        <?php endif; ?>
      </div>
    </article>
  <?php endforeach; ?>
</div>
<?php
}

/** Khung làm bài lập trình: trình soạn code, chạy test mẫu, chấm tất cả test (test ẩn so khớp bằng mã băm) */
function code_widget(array $q, array $pub, array $ans, bool $readonly): string
{
    $code = $ans['code'] !== '' ? $ans['code'] : ($readonly ? '' : $pub['starter']);
    $id = (int)$q['id'];
    $vis = array_values(array_filter($pub['tests'], fn($t) => empty($t['hidden']) || isset($t['out'])));
    $hiddenN = count($pub['tests']) - count(array_filter($pub['tests'], fn($t) => empty($t['hidden'])));
    $h = '<div class="code-q' . ($readonly ? ' ro' : '') . '" data-code-q data-qid="' . $id . '" data-cfg="' . e(json_encode($pub, JSON_UNESCAPED_UNICODE)) . '" data-res="' . e(json_encode($ans['res'] ?? [])) . '">';
    if (!$readonly) $h .= '<textarea class="code-answer" name="a[' . $id . ']" hidden>' . e($ans['code'] !== '' ? json_encode($ans, JSON_UNESCAPED_UNICODE) : '') . '</textarea>';
    $h .= '<div class="code-head"><span class="code-lang">' . icon('code') . 'Python 3</span><span class="small muted">' . count($pub['tests']) . ' test' . ($hiddenN ? ' · ' . $hiddenN . ' test ẩn' : '') . ' · tối đa ' . round($pub['time_ms'] / 1000, 1) . ' giây/test</span></div>';
    $samples = array_slice(array_values(array_filter($pub['tests'], fn($t) => empty($t['hidden']))), 0, 2);
    if ($samples) {
        $h .= '<div class="code-ex">';
        foreach ($samples as $k => $t) $h .= '<div class="code-ex-item"><div><small>Ví dụ ' . ($k + 1) . ' · Dữ liệu vào</small><pre>' . ($t['in'] === '' ? '<span class="muted">(không có)</span>' : e($t['in'])) . '</pre></div><span class="code-ex-arrow" aria-hidden="true">→</span><div><small>Kết quả cần in ra</small><pre>' . e($t['out'] ?? '') . '</pre></div></div>';
        $h .= '</div>';
    }
    $h .= '<textarea class="code-src" data-code-src aria-label="Mã nguồn Python"' . ($readonly ? ' readonly' : '') . ' spellcheck="false">' . e($code) . '</textarea>';
    $h .= '<div class="code-bar">';
    if (!$readonly) $h .= '<button type="button" class="btn btn-outline btn-sm" data-code-run="sample">' . icon('play') . 'Chạy thử <kbd>Ctrl+Enter</kbd></button><button type="button" class="btn btn-primary btn-sm" data-code-run="all">' . icon('check-circle') . 'Chấm tất cả test</button>';
    else $h .= '<button type="button" class="btn btn-outline btn-sm" data-code-run="all">' . icon('refresh') . 'Chạy lại tất cả test</button>';
    $h .= '<button type="button" class="btn btn-ghost btn-sm" data-code-toggle-custom>' . icon('terminal') . 'Tự nhập dữ liệu</button><span class="code-status small" data-code-status></span></div>';
    $h .= '<div class="code-custom" data-code-custom hidden><label class="small muted" for="cin' . $id . '">Dữ liệu vào (stdin)</label><textarea id="cin' . $id . '" class="code-stdin" data-code-stdin rows="3" spellcheck="false"></textarea><button type="button" class="btn btn-ghost btn-sm" data-code-run="custom">' . icon('play') . 'Chạy</button><pre class="code-console" data-code-console hidden></pre></div>';
    $h .= '<div class="code-tests" data-code-tests>';
    foreach ($pub['tests'] as $k => $t) {
        $r = $ans['res'][$t['i']] ?? null;
        $st = $r === null ? '' : ($r ? ' pass' : ' fail');
        $h .= '<details class="ctest' . $st . '" data-test="' . (int)$t['i'] . '"><summary><span class="ct-dot"></span><b>Test ' . ($k + 1) . '</b>' . (!empty($t['hidden']) ? ' <span class="badge">Ẩn</span>' : '') . '<span class="ct-msg small muted">' . ($r === null ? 'Chưa chạy' : ($r ? 'Đúng' : 'Sai')) . '</span><span class="small muted ct-pts">' . rtrim(rtrim(number_format((float)$t['pts'], 2, ',', ''), '0'), ',') . ' điểm</span></summary>';
        if (empty($t['hidden']) || isset($t['out'])) $h .= '<div class="ct-body"><div><small>Dữ liệu vào</small><pre>' . e($t['in']) . '</pre></div><div><small>Kết quả đúng</small><pre>' . e($t['out'] ?? '') . '</pre></div><div class="ct-got" hidden><small>Chương trình của em in ra</small><pre data-got></pre></div><p class="ct-hint" hidden></p></div>';
        else $h .= '<div class="ct-body"><div><small>Dữ liệu vào</small><pre>' . e($t['in']) . '</pre></div><div><small>Kết quả đúng</small><pre class="muted">(ẩn)</pre></div><div class="ct-got" hidden><small>Chương trình của em in ra</small><pre data-got></pre></div><p class="ct-hint" hidden></p></div>';
        $h .= '</details>';
    }
    return $h . '</div></div>';
}
