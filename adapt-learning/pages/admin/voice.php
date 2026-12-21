<?php
/**
 * Quản trị: tạo giọng đọc AI (Gemini) cho video bài giảng.
 * Mỗi video gọi Gemini một lần (cả lời giảng của bài, nghỉ dài giữa các slide); trình duyệt cắt âm thanh tại các chỗ nghỉ thành từng slide,
 * nén mp3 rồi gửi lên lưu. Cắt không khớp thì chia nhỏ lần gọi. Slide đã có giọng Gemini thì xóa giọng dự phòng cũ ở assets/tts/.
 */
$u = require_role('admin');
$self = url('a_voice');

/** Các bài có video bài giảng, kèm slide còn thiếu giọng và số ký tự từng slide */
$lessonsOf = function (int $courseId): array {
    $out = [];
    foreach (rows("SELECT l.id, l.title, l.lecture FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = ? AND l.lecture IS NOT NULL ORDER BY ch.sort_order, ch.id, l.sort_order, l.id", [$courseId]) as $l) {
        $d = lecture_data($l);
        if (!$d) continue;
        $need = []; $have = 0; $chars = [];
        foreach ($d['slides'] as $i => $s) {
            $txt = lecture_slide_text($s);
            if ($txt === '') continue;
            if (lecture_audio_find((int)$l['id'], $i, $txt) !== null) $have++; else { $need[] = $i; $chars[$i] = mb_strlen($txt); }
        }
        $out[] = ['id' => (int)$l['id'], 'title' => $l['title'], 'n' => count($d['slides']), 'have' => $have, 'need' => $need, 'chars' => $chars,
            'total' => array_sum(array_map(fn($s) => mb_strlen(lecture_slide_text($s)), $d['slides']))];
    }
    return $out;
};
$slideOf = function (int $lid, int $idx): ?array {
    $l = row('SELECT id, lecture FROM lessons WHERE id = ?', [$lid]);
    $d = $l ? lecture_data($l) : null;
    if (!$d || !isset($d['slides'][$idx])) return null;
    $txt = lecture_slide_text($d['slides'][$idx]);
    return $txt === '' ? null : ['text' => $txt, 'path' => lecture_audio_path($lid, $idx, $txt)];
};

if (is_post()) {
    verify_csrf();
    $a = input('action');
    if ($a === 'settings') {
        if (isset(tts_voices()[input('voice')])) set_setting('tts_voice', input('voice'));
        set_setting('tts_model', preg_replace('~[^a-z0-9.\-]~i', '', input('model')));
        flash('success', 'Đã lưu giọng đọc. Các slide sẽ dùng giọng mới khi tạo giọng.');
        redirect($self . (input_int('course') ? '?course=' . input_int('course') : ''));
    }
    if ($a === 'ping') json_out(['ok' => true]); // giữ phiên đăng nhập khi trang chờ Gemini hồi lượt
    @set_time_limit(180);
    try {
        if ($a === 'sample') {
            $v = isset(tts_voices()[input('voice')]) ? input('voice') : tts_voice();
            json_out(['ok' => true] + tts_gemini('Chào các em! Hôm nay chúng ta cùng học định lí Vi-ét. Nếu x một và x hai là hai nghiệm của phương trình bậc hai, thì tổng hai nghiệm bằng trừ b trên a.', $v));
        }
        if ($a === 'gen') {
            // Một lần gọi cho một nhóm slide liền nhau của một bài (idx = "3,4,5")
            $lid = input_int('lesson');
            $idx = array_values(array_unique(array_filter(array_map('intval', explode(',', input('idx'))), fn($i) => $i >= 0)));
            $texts = []; $paths = [];
            foreach ($idx as $i) {
                $s = $slideOf($lid, $i);
                if (!$s) json_out(['ok' => false, 'error' => 'Không tìm thấy slide ' . ($i + 1) . '.'], 404);
                $texts[] = $s['text']; $paths[] = $s['path'];
            }
            if (!$texts || count($texts) > 30) json_out(['ok' => false, 'error' => 'Nhóm slide không hợp lệ.'], 400);
            json_out(['ok' => true, 'paths' => $paths] + tts_gemini(implode("\n\n", $texts), tts_voice(), count($texts)));
        }
        if ($a === 'save') {
            $s = $slideOf(input_int('lesson'), input_int('idx'));
            if (!$s || input('path') !== $s['path']) json_out(['ok' => false, 'error' => 'Lời giảng đã thay đổi, hãy tải lại trang.'], 409);
            $f = $_FILES['mp3'] ?? null;
            if (!$f || $f['error'] !== UPLOAD_ERR_OK || $f['size'] < 200 || $f['size'] > 9 * 1024 * 1024) json_out(['ok' => false, 'error' => 'Tệp âm thanh không hợp lệ.'], 400);
            $head = (string)file_get_contents($f['tmp_name'], false, null, 0, 3);
            if ($head !== 'ID3' && (ord($head[0] ?? "\0") !== 0xFF)) json_out(['ok' => false, 'error' => 'Không phải tệp mp3.'], 400);
            $dir = dirname(ROOT . '/' . $s['path']);
            if (!is_dir($dir)) mkdir($dir, 0775, true);
            // Bỏ các tệp giọng không còn ứng với slide nào (lời giảng đã sửa); giữ tệp của slide khác dù số slide đã đổi
            $lsn = row('SELECT id, lecture FROM lessons WHERE id = ?', [input_int('lesson')]);
            $keep = [];
            foreach ((lecture_data($lsn)['slides'] ?? []) as $sl) { $t = lecture_slide_text($sl); if ($t !== '') $keep[substr(md5(tts_voice() . '|' . $t), 0, 10)] = 1; }
            foreach (glob($dir . '/*-*.mp3') ?: [] as $old) if (preg_match('/-([0-9a-f]{10})\.mp3$/', $old, $mm) && !isset($keep[$mm[1]])) @unlink($old);
            if (!move_uploaded_file($f['tmp_name'], ROOT . '/' . $s['path'])) json_out(['ok' => false, 'error' => 'Không ghi được tệp lên máy chủ.'], 500);
            // Đã có giọng Gemini: xóa giọng dự phòng cũ của slide cho nhẹ máy chủ
            $old = ROOT . '/assets/tts/' . substr(md5('piper25h|' . $s['text']), 0, 12) . '.mp3';
            if (is_file($old)) @unlink($old);
            json_out(['ok' => true]);
        }
        if ($a === 'clear') {
            $lid = input_int('lesson');
            foreach (glob(ROOT . '/uploads/tts/' . $lid . '/*.mp3') ?: [] as $old) @unlink($old);
            flash('success', 'Đã xóa giọng đọc của bài. Bấm "Tạo giọng đọc" để tạo lại.');
            redirect($self . '?course=' . input_int('course'));
        }
    } catch (Throwable $e) {
        $m = $e->getMessage();
        json_out(['ok' => false, 'rate' => str_starts_with($m, 'RATE'), 'daily' => str_starts_with($m, 'RATEDAY:'), 'error' => preg_replace('/^RATE(DAY)?:/', '', $m)], 200);
    }
    json_out(['ok' => false, 'error' => 'Thao tác không hợp lệ.'], 400);
}

$courses = rows("SELECT co.id, co.title, (SELECT COUNT(*) FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = co.id AND l.lecture IS NOT NULL) n FROM courses co HAVING n > 0 ORDER BY co.id");
$cid = input_int('course') ?: (int)($courses[0]['id'] ?? 0);
$list = $cid ? $lessonsOf($cid) : [];
$need = array_sum(array_map(fn($l) => count($l['need']), $list));
$needLessons = count(array_filter($list, fn($l) => $l['need']));
$ready = tts_ready();

app_start('Giọng đọc bài giảng', 'a_voice');
page_head('Giọng đọc bài giảng', 'Tạo giọng đọc AI tiếng Việt cho video bài giảng. Tạo một lần, học sinh nghe mãi không tốn thêm lượt AI.');
?>
<div class="grid g-main" data-voice data-url="<?= e($self) ?>" data-csrf="<?= e(csrf_token()) ?>">
  <section class="stack">
    <?php if (!$ready): ?><div class="alert"><?= icon('info') ?><span>Chưa có khóa Gemini. Vào <a href="<?= e(url('a_ai')) ?>">Nguồn AI</a> thêm khóa (miễn phí tại aistudio.google.com). Trong lúc chưa có giọng Gemini, video dùng giọng dự phòng có sẵn.</span></div><?php endif; ?>
    <div class="card card-pad">
      <div class="row-between" style="flex-wrap:wrap;gap:10px">
        <div><h2 class="card-title" style="margin:0">Bài có video bài giảng</h2>
          <small class="muted"><?= count($list) ?> bài · còn <b data-v-left><?= $needLessons ?></b> video, <?= $need ?> slide chưa có giọng Gemini</small></div>
        <?php if (count($courses) > 1): ?><form method="get"><select class="select-sm" name="course" data-autosubmit><?php foreach ($courses as $c): ?><option value="<?= (int)$c['id'] ?>" title="<?= e($c['title']) ?>"<?= (int)$c['id'] === $cid ? ' selected' : '' ?>><?= e(mb_strimwidth((string)$c['title'], 0, 44, '…', 'UTF-8')) ?></option><?php endforeach; ?></select></form><?php endif; ?>
      </div>
      <div class="row mt-2" style="gap:10px;flex-wrap:wrap">
        <button class="btn btn-ai" type="button" data-v-start<?= $need && $ready ? '' : ' disabled' ?>><?= icon('sparkle') ?>Tạo giọng đọc cho <?= $needLessons ?> video còn thiếu</button>
        <button class="btn btn-ghost" type="button" data-v-stop hidden><?= icon('square') ?>Tạm dừng</button>
        <span class="small muted" data-v-msg>Mỗi video chỉ dùng 1 lượt Gemini (mất khoảng 30–90 giây). Cứ để trang mở là được.</span>
      </div>
      <label class="check small mt-1"><input type="checkbox" data-v-auto checked> <span><b>Tự động</b>: mở trang là tự tạo; hết lượt Gemini thì trang tự chờ tới lúc Google hồi lượt (khoảng 14–15 giờ chiều, giờ Việt Nam) rồi tạo tiếp. Chỉ cần để trang này mở và máy không ngủ.</span></label>
      <div class="progress lg mt-2"><span data-v-bar style="--w:<?= $need ? 0 : 100 ?>%"></span></div>
    </div>
    <div class="card">
      <?php if (!$list): ?><div class="card-body"><?= empty_state('play', 'Chưa có bài nào có video bài giảng') ?></div><?php endif; ?>
      <div class="list">
        <?php foreach ($list as $l): ?>
          <div class="list-item" data-v-lesson="<?= $l['id'] ?>" data-v-need="<?= e(json_encode($l['need'])) ?>" data-v-chars="<?= e(json_encode($l['chars'])) ?>">
            <span class="meta"><b><?= e($l['title']) ?></b><small><?= $l['n'] ?> slide · <?= number_format($l['total'], 0, ',', '.') ?> ký tự lời giảng</small></span>
            <span class="badge <?= $l['need'] ? 'b-amber' : 'b-green' ?>" data-v-badge><?= $l['have'] ?>/<?= $l['have'] + count($l['need']) ?> có giọng</span>
            <a class="btn btn-sm btn-ghost" href="<?= e(url('lesson', ['id' => $l['id']])) ?>" target="_blank" rel="noopener"><?= icon('eye') ?>Xem</a>
            <?php if ($l['have']): ?><form method="post" data-confirm="Xóa giọng đọc của bài này để tạo lại?"><?= csrf_field() ?><input type="hidden" name="action" value="clear"><input type="hidden" name="lesson" value="<?= $l['id'] ?>"><input type="hidden" name="course" value="<?= $cid ?>"><button class="btn btn-sm btn-ghost" title="Xóa giọng để tạo lại"><?= icon('refresh') ?></button></form><?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </section>
  <aside class="stack">
    <form method="post" class="card card-pad form">
      <?= csrf_field() ?><input type="hidden" name="action" value="settings"><input type="hidden" name="course" value="<?= $cid ?>">
      <h2 class="card-title">Giọng đọc Gemini</h2>
      <?php foreach (tts_voices() as $k => $v): ?>
        <label class="check" style="justify-content:space-between"><span><input type="radio" name="voice" value="<?= e($k) ?>"<?= $k === tts_voice() ? ' checked' : '' ?>> <b><?= e($v[0]) ?></b> <span class="small muted"><?= e($v[1]) ?></span></span>
          <button type="button" class="btn btn-sm btn-ghost" data-v-sample="<?= e($k) ?>"<?= $ready ? '' : ' disabled' ?>><?= icon('play-solid') ?>Nghe thử</button></label>
      <?php endforeach; ?>
      <details class="small"><summary>Nâng cao</summary><div class="field mt-1"><label for="tts-model">Model giọng đọc</label><input id="tts-model" name="model" value="<?= e(setting('tts_model') ?: TTS_MODEL_DEFAULT) ?>"><span class="hint">Mặc định <?= TTS_MODEL_DEFAULT ?>. Google đổi tên model thì sửa ở đây.</span></div></details>
      <button class="btn btn-primary btn-block">Lưu giọng đọc</button>
      <p class="small muted" style="margin:0">Mỗi lần "Nghe thử" tốn 1 lượt Gemini. Đổi giọng thì phải tạo lại giọng cho các slide; trong lúc chưa tạo, video dùng giọng dự phòng có sẵn.</p>
    </form>
    <div class="card card-pad small muted" style="line-height:1.7"><b style="color:var(--ink)">Lượt dùng</b><br>Mỗi khóa Gemini miễn phí có khoảng 10 lượt giọng đọc mỗi ngày (Google có thể thay đổi); mỗi video dùng 1 lượt. Có nhiều khóa (thêm ở <a href="<?= e(url('a_ai')) ?>">Nguồn AI</a>) thì khóa nào hết lượt, trang tự chuyển sang khóa khác. Lượt tính theo <b>dự án</b> Google: hai khóa cùng một dự án dùng chung lượt. Giọng lưu thành tệp mp3 trên máy chủ nên trình duyệt nào cũng nghe được, học sinh nghe không tốn lượt.</div>
  </aside>
</div>
<script src="assets/vendor/lamejs/lame.min.js"></script>
<script>
(() => {
  const box = document.querySelector('[data-voice]'); if (!box) return;
  const url = box.dataset.url, token = box.dataset.csrf;
  const $ = s => box.querySelector(s), msg = t => { $('[data-v-msg]').textContent = t; };
  const sleep = ms => new Promise(r => setTimeout(r, ms));
  async function send(data, file) {
    const fd = new FormData(); Object.entries(data).forEach(([k, v]) => fd.append(k, v)); fd.append('_csrf', token);
    if (file) fd.append('mp3', file, 'a.mp3');
    try {
      const r = await fetch(url, { method: 'POST', body: fd, headers: { 'X-Requested-With': 'fetch', 'X-CSRF-Token': token }, credentials: 'same-origin' });
      const txt = await r.text();
      try { return JSON.parse(txt); } catch (e) {
        if (/name=["']password["']/.test(txt)) return { ok: false, login: true, error: 'Phiên đăng nhập đã hết. Tải lại trang, đăng nhập rồi bấm lại.' };
        return { ok: false, net: true, error: 'Máy chủ trả lời không hợp lệ (' + r.status + '), có thể do chờ quá lâu.' };
      }
    } catch (e) { return { ok: false, net: true, error: 'Mất kết nối tới máy chủ.' }; }
  }
  const pcmOf = b64 => { const bin = atob(b64), bytes = new Uint8Array(bin.length); for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i); return new Int16Array(bytes.buffer, 0, bytes.length >> 1); };
  function toMp3(pcm, rate) {
    const enc = new lamejs.Mp3Encoder(1, rate, 64), out = [];
    for (let i = 0; i < pcm.length; i += 1152) { const b = enc.encodeBuffer(pcm.subarray(i, i + 1152)); if (b.length) out.push(new Uint8Array(b)); }
    const end = enc.flush(); if (end.length) out.push(new Uint8Array(end));
    return new Blob(out, { type: 'audio/mpeg' });
  }
  // Năng lượng từng khung 20 ms, ngưỡng im lặng theo độ lớn giọng
  function frames(pcm, rate) {
    const fr = Math.max(1, Math.round(rate * 0.02)), nf = Math.floor(pcm.length / fr), en = new Float32Array(nf); let max = 0;
    for (let i = 0; i < nf; i++) { let s = 0; for (let k = i * fr; k < (i + 1) * fr; k++) s += pcm[k] * pcm[k]; en[i] = Math.sqrt(s / fr); if (en[i] > max) max = en[i]; }
    return { fr, nf, en, th: max * 0.05 };
  }
  // Bỏ khoảng lặng thừa ở đầu và cuối (giữ khoảng 0,15 giây)
  function trim(pcm, rate) {
    const { fr, nf, en, th } = frames(pcm, rate); let a = 0, b = nf - 1;
    while (a < nf && en[a] < th) a++; while (b > a && en[b] < th) b--;
    return pcm.subarray(Math.max(0, (a - 8) * fr), Math.min(pcm.length, (b + 9) * fr));
  }
  // Độ ồn nền (dB, mức của 10% khung nhỏ nhất) — Gemini đọc dài đôi khi nhiễu tăng dần về cuối
  function floorDb(pcm, rate) {
    const { en } = frames(pcm, rate); if (!en.length) return -99;
    const s = Array.from(en).sort((a, b) => a - b); return 20 * Math.log10((s[Math.floor(s.length * 0.1)] || 1) / 32768);
  }
  // Giảm tiếng xì ở chỗ ngừng: khung im lặng hạ xuống 15%, chuyển mượt
  function gate(pcm, rate) {
    const { fr, nf, en, th } = frames(pcm, rate), out = new Int16Array(pcm.length), g = new Float32Array(nf);
    for (let i = 0; i < nf; i++) g[i] = en[i] < th * 1.2 ? 0.15 : 1;
    for (let i = 1; i < nf - 1; i++) if (g[i] < 1 && (g[i - 1] === 1 || g[i + 1] === 1)) g[i] = 0.5;
    for (let i = 0; i < pcm.length; i++) { const f = Math.min(nf - 1, Math.floor(i / fr)); out[i] = pcm[i] * (nf ? g[f] : 1); }
    return out;
  }
  const CPS = 14.5; // ký tự / giây khi Gemini đọc vừa phải
  // Kiểm tra từng đoạn: độ dài hợp với số ký tự, không ồn; trả về lý do nếu hỏng
  function bad(segs, rate, w) {
    for (let k = 0; k < segs.length; k++) {
      const sec = segs[k].length / rate, exp = w[k] / CPS;
      if (sec < exp * 0.55 || sec > exp * 1.9) return `slide dài ${sec.toFixed(0)} giây, dự kiến khoảng ${exp.toFixed(0)} giây`;
      const f = floorDb(segs[k], rate); if (f > -53) return `ồn nền ${f.toFixed(0)} dB`;
    }
    return '';
  }
  // Cắt âm thanh của n slide tại các khoảng lặng dài, gần vị trí dự kiến theo số ký tự; không khớp thì trả null
  function split(pcm, rate, w) {
    const n = w.length; if (n === 1) return [trim(pcm, rate)];
    const { fr, nf, en, th } = frames(pcm, rate);
    let first = 0, last = nf - 1; while (first < nf && en[first] < th) first++; while (last > first && en[last] < th) last--;
    const runs = []; let st = -1;
    for (let i = first; i <= last + 1; i++) { const sil = i <= last && en[i] < th; if (sil && st < 0) st = i; if (!sil && st >= 0) { if (i - st >= 20) runs.push({ a: st, b: i, len: i - st }); st = -1; } }
    const total = w.reduce((x, y) => x + y, 0), span = last - first, cuts = []; let acc = 0, prev = first;
    for (let k = 0; k < n - 1; k++) {
      acc += w[k]; const exp = first + span * acc / total; let best = null, bs = -1e9;
      for (const r of runs) { if (r.a <= prev + 25) continue; const sc = r.len - Math.abs((r.a + r.b) / 2 - exp) * 0.12; if (sc > bs) { bs = sc; best = r; } }
      if (!best) return null; cuts.push(Math.round((best.a + best.b) / 2)); prev = best.b; best.used = true;
    }
    // Chỗ cắt phải là các khoảng lặng dài nhất (≥ 0,8 giây và dài hơn mọi chỗ nghỉ giữa câu), nếu không thì không chắc đúng ranh giới slide
    const minCut = Math.min(...runs.filter(r => r.used).map(r => r.len)), maxOther = Math.max(0, ...runs.filter(r => !r.used).map(r => r.len));
    if (minCut < 40 || minCut <= maxOther) return null;
    const segs = []; let s0 = first * fr;
    for (const c of [...cuts.map(c => c * fr), (last + 1) * fr]) { segs.push(pcm.subarray(s0, c)); s0 = c; }
    for (let k = 0; k < n; k++) { const ratio = segs[k].length / (span * fr * w[k] / total); if (ratio < 0.45 || ratio > 2.2) return null; }
    return segs.map(x => trim(x, rate));
  }
  window._voiceSplit = split; // để kiểm thử
  function alertBox(t) { msg(t); $('[data-v-msg]').style.color = '#C8102E'; }
  box.querySelectorAll('[data-v-sample]').forEach(b => b.onclick = async e => {
    e.preventDefault(); const old = b.innerHTML; b.disabled = true; b.textContent = 'Đang tạo…';
    const r = await send({ action: 'sample', voice: b.dataset.vSample });
    b.disabled = false; b.innerHTML = old;
    if (!r.ok) { alertBox(r.error); return; }
    new Audio(URL.createObjectURL(toMp3(pcmOf(r.pcm), r.rate))).play();
  });

  // Mỗi bài một việc; mỗi việc gồm các nhóm slide liền nhau, tối đa khoảng 1.800 ký tự mỗi nhóm
  const MAX = 1800; // khoảng 2 phút đọc mỗi lần gọi: đọc dài dễ bị ồn về cuối
  const lessons = [];
  box.querySelectorAll('[data-v-lesson]').forEach(row => {
    const need = JSON.parse(row.dataset.vNeed), chars = JSON.parse(row.dataset.vChars || '{}'); if (!need.length) return;
    const groups = []; let g = [], c = 0;
    for (const i of need) { const w = chars[i] || 200; if (g.length && c + w > MAX) { groups.push(g); g = []; c = 0; } g.push(i); c += w; }
    if (g.length) groups.push(g);
    lessons.push({ row, id: row.dataset.vLesson, chars, groups });
  });
  const totalL = lessons.length; let doneL = 0, run = false;
  function tick(row) {
    const b = row.querySelector('[data-v-badge]'); const [h, t] = b.textContent.split(' ')[0].split('/').map(Number);
    b.textContent = `${h + 1}/${t} có giọng`; if (h + 1 >= t) b.className = 'badge b-green';
  }
  const autoBox = $('[data-v-auto]');
  try { autoBox.checked = localStorage.getItem('voiceAuto') !== '0'; } catch (e) {}
  autoBox.onchange = () => { try { localStorage.setItem('voiceAuto', autoBox.checked ? '1' : '0'); } catch (e) {} };
  const auto = () => autoBox.checked;
  // Chờ (tính theo đồng hồ thật, tab ẩn vẫn đúng giờ); cứ 4 phút gọi máy chủ một lần để phiên đăng nhập không hết hạn
  async function wait(ms, label) {
    const end = Date.now() + ms; let ping = Date.now();
    while (run && Date.now() < end) {
      const left = Math.ceil((end - Date.now()) / 1000);
      msg(label(left >= 3600 ? Math.floor(left / 3600) + ' giờ ' + Math.floor(left % 3600 / 60) + ' phút' : left >= 60 ? Math.floor(left / 60) + ' phút ' + (left % 60) + ' giây' : left + ' giây'));
      if (Date.now() - ping > 240000) { ping = Date.now(); const r = await send({ action: 'ping' }); if (r.login) return false; }
      await sleep(1000);
    }
    return run;
  }
  // Gemini hồi lượt miễn phí lúc 0 giờ theo giờ California; chờ thêm 3 phút cho chắc
  function resetIn() {
    const f = new Intl.DateTimeFormat('en-US', { timeZone: 'America/Los_Angeles', hour12: false, hour: '2-digit', minute: '2-digit', second: '2-digit' }).formatToParts(new Date());
    const g = t => +(f.find(x => x.type === t) || { value: 0 }).value;
    return (86400 - ((g('hour') % 24) * 3600 + g('minute') * 60 + g('second')) + 180) * 1000;
  }
  async function loop() {
    while (run && lessons.length) {
      const L = lessons[0], name = L.row.querySelector('b').textContent;
      if (!L.groups.length) { lessons.shift(); doneL++; $('[data-v-bar]').style.setProperty('--w', Math.round(doneL * 100 / totalL) + '%'); $('[data-v-left]').textContent = totalL - doneL; continue; }
      const g = L.groups[0];
      $('[data-v-msg]').style.color = '';
      msg(`Đang tạo giọng: ${name} (${g.length} slide, video ${doneL + 1}/${totalL})… Gemini mất khoảng 30–90 giây.`);
      const r = await send({ action: 'gen', lesson: L.id, idx: g.join(',') });
      if (!r.ok) {
        if (r.login) { alertBox(r.error); break; }
        if (r.rate && !r.daily) { if (!await wait(65000, t => `Gemini giới hạn số lần gọi mỗi phút, thử lại sau ${t}…`)) break; continue; }
        if (r.rate) {
          if (!auto()) { alertBox((r.error || 'Hết lượt Gemini hôm nay.') + ' Bật "Tự động" để trang tự làm tiếp khi Google hồi lượt, hoặc thêm khóa Gemini ở Quản trị → Nguồn AI.'); break; }
          const ms = resetIn(); // vừa qua giờ hồi lượt mà vẫn báo hết: Google chưa kịp hồi, thử lại sau 1 giờ
          if (await wait(ms > 82800000 ? 3600000 : ms, t => `Đã hết lượt Gemini hôm nay. Trang tự tạo tiếp sau ${t} nữa (khi Google hồi lượt). Cứ để trang mở.`)) location.reload();
          break;
        }
        // Chờ quá lâu, hoặc model đọc nhóm dài bị lỗi: chia đôi nhóm rồi thử lại
        if ((r.net || /generate text|400/.test(r.error || '')) && g.length > 1) { const h = Math.ceil(g.length / 2); L.groups.splice(0, 1, g.slice(0, h), g.slice(h)); continue; }
        // Một slide vẫn lỗi (mạng chập chờn, máy chủ bận): chờ rồi thử lại vài lần, không được thì bỏ qua slide đó
        L.err = (L.err || 0) + 1;
        if (L.err <= 4) { if (!await wait([20, 40, 60, 90][L.err - 1] * 1000, t => `Lỗi tạm thời (${r.error}). Thử lại lần ${L.err}/4 sau ${t}…`)) break; continue; }
        L.err = 0; L.groups.shift(); alertBox(`${name} – slide ${g[0] + 1}: ${r.error} Bỏ qua slide này, sẽ thử lại ở lần sau.`); await sleep(4000); continue;
      }
      L.err = 0;
      const w = g.map(i => L.chars[i] || 200), pcm = pcmOf(r.pcm), segs = split(pcm, r.rate, w);
      const why = segs ? bad(segs, r.rate, w) : 'không cắt được đúng ranh giới slide';
      if (why) {
        // Hỏng: nhóm nhiều slide thì chia đôi rồi tạo lại; một slide thì thử lại tối đa 2 lần nữa
        if (g.length > 1) { const h = Math.ceil(g.length / 2); L.groups.splice(0, 1, g.slice(0, h), g.slice(h)); continue; }
        L.retry = (L.retry || 0) + 1;
        if (L.retry <= 2) { msg(`Slide ${g[0] + 1} chưa đạt (${why}), tạo lại…`); continue; }
        alertBox(`${name} – slide ${g[0] + 1}: Gemini tạo 3 lần vẫn chưa đạt (${why}). Bỏ qua slide này, sẽ thử lại ở lần sau.`);
        L.retry = 0; L.groups.shift(); await sleep(4000); continue;
      }
      L.retry = 0;
      for (let k = 0; k < g.length && run; k++) {
        const mp3 = toMp3(gate(segs[k], r.rate), r.rate); let sv;
        for (let t = 0; t < 4; t++) { sv = await send({ action: 'save', lesson: L.id, idx: g[k], path: r.paths[k] }, mp3); if (sv.ok || !sv.net) break; await sleep(5000 * (t + 1)); }
        if (!sv.ok) { alertBox('Lỗi lưu tệp: ' + sv.error); run = false; break; }
        tick(L.row);
      }
      if (!run) break;
      L.groups.shift();
    }
    if (!lessons.length) { msg('Đã tạo xong giọng đọc cho tất cả video. Mở bài học để nghe thử.'); $('[data-v-start]').disabled = true; $('[data-v-start]').lastChild.textContent = 'Đã đủ giọng đọc'; }
    run = false; $('[data-v-start]').hidden = false; $('[data-v-stop]').hidden = true;
  }
  const start = () => { if (!lessons.length || run) return; run = true; $('[data-v-start]').hidden = true; $('[data-v-stop]').hidden = false; $('[data-v-msg]').style.color = ''; loop(); };
  $('[data-v-start]').onclick = start;
  $('[data-v-stop]').onclick = () => { run = false; msg('Đã tạm dừng. Bấm lại nút để làm tiếp.'); };
  if (auto() && lessons.length && !$('[data-v-start]').disabled) setTimeout(start, 1500);
})();
</script>
<?php app_end();
