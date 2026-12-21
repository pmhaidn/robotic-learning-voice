<?php
/** Sinh viên: Phiếu tự đánh giá (Phiếu A) theo 3 đợt, xem kết quả và cảnh báo thích ứng */
$u = require_role('student');
if (!sv_on()) { render_error(404, 'Chức năng này chưa được bật.'); exit; }
$open = sv_open_waves();
$wave = (string)($_GET['wave'] ?? '');

if (is_post()) {
    verify_csrf();
    $wave = input('wave');
    if (!in_array($wave, $open, true)) { flash('error', 'Đợt này chưa mở hoặc đã đóng.'); redirect(url('survey')); }
    $submit = input('action') === 'submit';
    $r = sv_save((int)$u['id'], $wave, (array)($_POST['q'] ?? []), $submit);
    if (!$r['ok']) {
        $_SESSION['sv_draft'] = (array)($_POST['q'] ?? []);
        flash('error', 'Bạn còn ' . count($r['missing']) . ' câu chưa trả lời (' . implode(', ', array_slice($r['missing'], 0, 6)) . (count($r['missing']) > 6 ? '…' : '') . '). Các câu đã chọn vẫn được giữ.');
        redirect(url('survey', ['wave' => $wave]) . '#sv-form');
    }
    flash('success', $submit ? 'Cảm ơn bạn đã hoàn thành ' . SV_WAVES[$wave][0] . '! Hệ thống đã cập nhật hồ sơ và gợi ý cho bạn.' : 'Đã lưu nháp. Bạn có thể quay lại làm tiếp bất cứ lúc nào.');
    redirect(url('survey', $submit ? [] : ['wave' => $wave]));
}

$def = sv_def();
$scaleHtml = function (array $it, $val): string {
    $h = '<div class="sv-opts' . ($it['na'] ? ' has-na' : '') . '">';
    foreach (SV_SCALES[$it['scale']] as $i => $lbl) {
        $v = $i + 1;
        $h .= '<label title="' . e($lbl) . '"><input type="radio" name="q[' . e($it['code']) . ']" value="' . $v . '"' . ((string)$val === (string)$v ? ' checked' : '') . '><span><b>' . $v . '</b><small>' . e($lbl) . '</small></span></label>';
    }
    if ($it['na']) $h .= '<label class="sv-na" title="Không áp dụng"><input type="radio" name="q[' . e($it['code']) . ']" value="0"' . ((string)$val === '0' ? ' checked' : '') . '><span><b>—</b><small>Không áp dụng</small></span></label>';
    return $h . '</div>';
};

if ($wave !== '' && isset(SV_WAVES[$wave])) {
    // ---------- Trang làm phiếu ----------
    if (!in_array($wave, $open, true)) { flash('error', 'Đợt này chưa mở.'); redirect(url('survey')); }
    $cur = sv_get((int)$u['id'], $wave);
    $val = $_SESSION['sv_draft'] ?? ($cur['answers'] ?? []);
    unset($_SESSION['sv_draft']);
    [$wname, $secs, $wdesc] = SV_WAVES[$wave];
    $items = sv_items($wave);
    $total = count($items) + (in_array('bg', $secs, true) ? count(array_filter($def['bg'], fn($q) => $q['opts'])) : 0);
    app_start('Phiếu tự đánh giá', 'survey');
    page_head($wname, $wdesc, '<a class="btn btn-ghost" href="' . e(url('survey')) . '">' . icon('arrow-left') . 'Quay lại</a>');
    ?>
    <div class="card card-pad sv-intro" data-anim><p style="margin:0"><?= e($def['intro']) ?></p></div>
    <form method="post" action="<?= e(url('survey')) ?>" class="sv-form mt-3" id="sv-form" data-sv-form data-total="<?= $total ?>">
      <?= csrf_field() ?><input type="hidden" name="wave" value="<?= e($wave) ?>">
      <div class="sv-progress card"><span>Đã trả lời <b data-sv-done>0</b>/<?= $total ?> câu</span><span class="sv-pbar"><i data-sv-bar></i></span></div>
      <?php if (in_array('bg', $secs, true)): ?>
        <section class="card card-pad sv-sec">
          <h2 class="card-title">Phần I. Thông tin nền</h2>
          <?php foreach ($def['bg'] as $q): $k = 'bg' . $q['n']; ?>
            <div class="sv-q" data-sv-q="<?= $q['opts'] ? $k : '' ?>">
              <p class="sv-qt"><span class="sv-no"><?= $q['n'] ?></span><?= e($q['q']) ?></p>
              <?php if (!$q['opts']): ?>
                <input type="text" name="q[<?= $k ?>]" value="<?= e((string)($val[$k] ?? '')) ?>" maxlength="200" placeholder="Ví dụ: Trường ĐH Sư phạm – Khoa Tin học">
              <?php else: ?>
                <div class="sv-chips"><?php foreach ($q['opts'] as $i => $o): ?><label><input type="radio" name="q[<?= $k ?>]" value="<?= $i + 1 ?>"<?= (int)($val[$k] ?? 0) === $i + 1 ? ' checked' : '' ?>><span><?= e($o) ?></span></label><?php endforeach; ?></div>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </section>
      <?php endif; ?>
      <?php foreach (array_diff($secs, ['bg', 'open']) as $sec): $its = array_filter($items, fn($i) => $i['sec'] === $sec); ?>
        <section class="card card-pad sv-sec mt-3">
          <h2 class="card-title"><?= e(SV_SECTIONS[$sec]) ?></h2>
          <?php if ($sec === 'A7'): ?><div class="sv-desc"><b>Mô tả hệ thống học tập thích ứng</b> (bạn đọc trước khi trả lời A7 và A8)<p><?= e($def['desc']) ?></p></div><?php endif; ?>
          <?php $first = reset($its); if ($first['scale'] !== 'abc'): ?>
            <p class="sv-legend small muted"><?= implode(' · ', array_map(fn($i, $l) => ($i + 1) . ' = ' . $l, array_keys(SV_SCALES[$first['scale']]), SV_SCALES[$first['scale']])) ?><?= $sec === 'A7' ? '<br>Từ A7.11 trở đi: mức độ đồng ý (1 = Hoàn toàn không đồng ý … 5 = Hoàn toàn đồng ý).' : '' ?></p>
          <?php else: ?><p class="sv-legend small muted">Chọn (a), (b) hoặc (c) Không ưu tiên.</p><?php endif; ?>
          <?php foreach ($its as $it): ?>
            <div class="sv-q" data-sv-q="<?= e($it['code']) ?>">
              <p class="sv-qt"><span class="sv-no"><?= e($it['code']) ?></span><?= e($it['text']) ?><?= $it['hint'] ? ' <small class="muted">(' . e($it['hint']) . ')</small>' : '' ?></p>
              <?php if ($it['scale'] === 'abc'): ?>
                <div class="sv-chips"><?php foreach (['a', 'b', 'c'] as $i => $o): ?><label><input type="radio" name="q[<?= e($it['code']) ?>]" value="<?= $o ?>"<?= ($val[$it['code']] ?? '') === $o ? ' checked' : '' ?>><span>(<?= $o ?>) <?= e($it['opts'][$i]) ?></span></label><?php endforeach; ?></div>
              <?php else: ?>
                <?= $scaleHtml($it, $val[$it['code']] ?? '') ?>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </section>
      <?php endforeach; ?>
      <?php if (in_array('open', $secs, true)): ?>
        <section class="card card-pad sv-sec mt-3">
          <h2 class="card-title">Phần III. Câu hỏi mở <small class="muted">(không bắt buộc)</small></h2>
          <?php foreach ($def['open'] as $i => $q): $k = 'open' . ($i + 1); ?>
            <div class="sv-q"><p class="sv-qt"><span class="sv-no"><?= $i + 1 ?></span><?= e($q) ?></p><textarea name="q[<?= $k ?>]" rows="3" maxlength="1500"><?= e((string)($val[$k] ?? '')) ?></textarea></div>
          <?php endforeach; ?>
        </section>
      <?php endif; ?>
      <div class="sv-actions">
        <button class="btn btn-ghost" name="action" value="draft"><?= icon('check-circle') ?>Lưu nháp</button>
        <button class="btn btn-primary btn-lg" name="action" value="submit"><?= icon('check') ?>Nộp phiếu</button>
      </div>
    </form>
    <script>
    (function(){const f=document.querySelector('[data-sv-form]');if(!f)return;const tot=+f.dataset.total,d=f.querySelector('[data-sv-done]'),bar=f.querySelector('[data-sv-bar]');
    function upd(){let n=0;f.querySelectorAll('[data-sv-q]').forEach(q=>{const k=q.dataset.svQ;if(!k)return;const ok=!!f.querySelector('input[name="q['+k+']"]:checked');q.classList.toggle('done',ok);if(ok)n++});d.textContent=n;bar.style.width=(tot?n*100/tot:0)+'%'}
    f.addEventListener('change',upd);upd();
    f.addEventListener('submit',e=>{if(e.submitter&&e.submitter.value==='submit'){const miss=[...f.querySelectorAll('[data-sv-q]')].filter(q=>q.dataset.svQ&&!q.classList.contains('done'));if(miss.length){e.preventDefault();miss.forEach(q=>q.classList.add('miss'));miss[0].scrollIntoView({behavior:'smooth',block:'center'});window.htu&&htu.toast('Còn '+miss.length+' câu chưa trả lời (tô đỏ).','error')}}});
    })();
    </script>
    <?php
    app_end();
    return;
}

// ---------- Trang tổng quan: các đợt + kết quả + cảnh báo ----------
$p = sv_profile((int)$u['id']);
app_start('Phiếu tự đánh giá', 'survey');
page_head('Phiếu tự đánh giá', 'Bạn tự đánh giá cách học của mình qua 3 đợt. Hệ thống dùng câu trả lời cùng dữ liệu học tập để đưa ra gợi ý và cảnh báo thích ứng cho riêng bạn.');
?>
<div class="grid g-3 sv-waves" data-anim>
  <?php foreach (SV_WAVES as $w => [$wn, $secs, $wd]): $r = sv_get((int)$u['id'], $w); $isOpen = in_array($w, $open, true); ?>
    <div class="card card-pad sv-wave<?= $r && $r['submitted_at'] ? ' done' : ($isOpen ? ' open' : '') ?>">
      <div class="row-between"><b><?= e($wn) ?></b><?= $r && $r['submitted_at'] ? '<span class="badge b-green">Đã nộp ' . e(date('d/m', strtotime($r['submitted_at']))) . '</span>' : ($isOpen ? '<span class="badge b-amber">Đang mở</span>' : '<span class="badge">Chưa mở</span>') ?></div>
      <p class="small muted"><?= e($wd) ?> · <?= count(sv_items($w)) + ($w === 'T0' ? 14 : 0) ?> câu</p>
      <?php if ($isOpen): ?><a class="btn btn-sm <?= $r && $r['submitted_at'] ? 'btn-ghost' : 'btn-primary' ?>" href="<?= e(url('survey', ['wave' => $w])) ?>"><?= icon($r && $r['submitted_at'] ? 'pen' : 'arrow-right') ?><?= $r && $r['submitted_at'] ? 'Xem lại, sửa câu trả lời' : ($r ? 'Làm tiếp' : 'Bắt đầu') ?></a><?php endif; ?>
    </div>
  <?php endforeach; ?>
</div>
<?php if ($p): ?>
  <div class="grid g-main mt-4" style="grid-template-columns:minmax(0,1.15fr) minmax(0,1fr)">
    <section class="card card-pad"><h2 class="card-title"><?= icon('alert') ?> Cảnh báo thích ứng dành cho bạn</h2><?= sv_alerts_html($p['alerts'], 'sv') ?></section>
    <section class="card card-pad"><h2 class="card-title"><?= icon('chart') ?> Kết quả tự đánh giá</h2><p class="small muted" style="margin:6px 0 14px;line-height:1.5">Điểm trung bình thang 1–5 của từng thang đo.</p><?= sv_scores_html($p['scores']) ?>
      <?php if ($p['prefs']): ?><h3 class="sv-h3">Cách học bạn ưa thích</h3><ul class="small sv-prefs"><?php foreach ($p['prefs'] as [, , $t]): ?><li><?= e($t) ?></li><?php endforeach; ?></ul><?php endif; ?>
    </section>
  </div>
<?php else: ?>
  <div class="card card-pad mt-4 empty"><?= icon('clipboard') ?><p>Bạn chưa nộp đợt nào. Hoàn thành đợt đang mở để nhận gợi ý học tập phù hợp với bạn.</p></div>
<?php endif; ?>
<p class="small muted mt-3"><?= icon('shield') ?> Phiếu không phải bài kiểm tra, không có câu trả lời đúng hay sai và không ảnh hưởng điểm học phần. Thông tin của bạn được bảo mật; dữ liệu nghiên cứu chỉ dùng mã hóa, không kèm họ tên.</p>
<?php app_end();
