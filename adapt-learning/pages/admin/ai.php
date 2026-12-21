<?php
/** Quản trị: các nguồn AI (nhiều khóa, tự đổi khi hết lượt), giới hạn lượt dùng, thống kê */
$u = require_role('admin');
$self = url('a_ai');
$kinds = ai_kinds();

/** Đọc dữ liệu nguồn AI từ biểu mẫu */
$fromInput = function (?array $old = null) use ($kinds): array {
    $kind = array_key_exists(input('kind'), $kinds) ? input('kind') : ($old['kind'] ?? 'gemini');
    $key = preg_replace('/\s+/', '', (string)($_POST['api_key'] ?? ''));
    $model = trim(input('model')) ?: ($old['model'] ?? $kinds[$kind]['models'][0]);
    $base = trim(input('base'));
    if ($base !== '' && !preg_match('~^https?://~', $base)) throw new RuntimeException('Địa chỉ máy chủ phải bắt đầu bằng http:// hoặc https://');
    return [
        'label' => mb_substr(trim(input('label')) ?: ($old['label'] ?? $kinds[$kind]['label']), 0, 80),
        'kind' => $kind,
        'api_key' => $key !== '' ? $key : ($old['api_key'] ?? ''),
        'base' => $base !== '' ? rtrim($base, '/') : ($kind === 'gemini' ? null : ($old['base'] ?? $kinds[$kind]['base'])),
        'model' => mb_substr(preg_replace('~^models/~', '', $model), 0, 120),
        'fallback' => mb_substr(trim(input('fallback')), 0, 500) ?: null,
        'paid' => isset($_POST['paid']) ? 1 : 0,
    ];
};

if (is_post()) {
    verify_csrf();
    $action = input('action');
    $p = input_int('id') ? row('SELECT * FROM ai_providers WHERE id = ?', [input_int('id')]) : null;
    try {
        switch ($action) {
            case 'test': // kiểm tra (giá trị đang nhập hoặc nguồn đã lưu), thành công thì lưu luôn nếu là nguồn mới
                $data = $fromInput($p);
                if ($data['kind'] !== 'compat' && $data['api_key'] === '') json_out(['ok' => false, 'error' => 'Hãy dán khóa API trước khi kiểm tra.']);
                $r = ai_test_provider($data + ['id' => 0]);
                $saved = false;
                if (input('save') === '1') {
                    if ($p) { update('ai_providers', $data + ['cooldown_until' => null, 'last_error' => null, 'state' => null], 'id = ?', [$p['id']]); }
                    else { insert('ai_providers', $data + ['priority' => (int)val('SELECT COALESCE(MAX(priority), 0) + 10 FROM ai_providers')]); }
                    set_setting('ai_enabled', '1');
                    $saved = true;
                }
                json_out(['ok' => true, 'saved' => $saved, 'reply' => $r['reply'], 'model' => $r['model'], 'models' => $r['models'], 'ms' => $r['ms']]);
            case 'add':
                $data = $fromInput();
                if ($data['kind'] !== 'compat' && $data['api_key'] === '') throw new RuntimeException('Hãy dán khóa API.');
                insert('ai_providers', $data + ['priority' => (int)val('SELECT COALESCE(MAX(priority), 0) + 10 FROM ai_providers')]);
                set_setting('ai_enabled', '1');
                flash('success', 'Đã thêm nguồn AI "' . $data['label'] . '".');
                break;
            case 'update':
                if (!$p) break;
                update('ai_providers', $fromInput($p) + ['cooldown_until' => null, 'last_error' => null, 'state' => null], 'id = ?', [$p['id']]);
                flash('success', 'Đã lưu nguồn AI.');
                break;
            case 'toggle':
                if ($p) q('UPDATE ai_providers SET enabled = 1 - enabled WHERE id = ?', [$p['id']]);
                break;
            case 'wake':
                if ($p) q('UPDATE ai_providers SET cooldown_until = NULL, state = NULL, last_error = NULL WHERE id = ?', [$p['id']]);
                flash('success', 'Đã cho nguồn "' . ($p['label'] ?? '') . '" chạy lại ngay.');
                break;
            case 'move':
                if (!$p) break;
                $all = ai_providers_all();
                $ids = array_map('intval', array_column($all, 'id'));
                $i = array_search((int)$p['id'], $ids, true);
                $j = input('dir') === 'up' ? $i - 1 : $i + 1;
                if ($i !== false && isset($ids[$j])) { [$ids[$i], $ids[$j]] = [$ids[$j], $ids[$i]]; }
                foreach ($ids as $k => $id) q('UPDATE ai_providers SET priority = ? WHERE id = ?', [($k + 1) * 10, $id]);
                break;
            case 'delete':
                if ($p) { q('DELETE FROM ai_providers WHERE id = ?', [$p['id']]); flash('success', 'Đã xóa nguồn AI.'); }
                break;
            case 'settings':
                set_setting('ai_enabled', isset($_POST['ai_enabled']) ? '1' : '0');
                set_setting('ai_daily_limit', (string)max(1, min(10000, input_int('ai_daily_limit', 60))));
                flash('success', 'Đã lưu cài đặt AI.');
                break;
        }
    } catch (RuntimeException $e) {
        if ($action === 'test') json_out(['ok' => false, 'error' => $e->getMessage()]);
        flash('error', $e->getMessage());
    }
    redirect($self);
}

$list = ai_providers_all();
$uses = [];
foreach (rows('SELECT provider_id, COUNT(*) n, SUM(ok) okn FROM ai_logs WHERE created_at >= CURDATE() AND provider_id IS NOT NULL GROUP BY provider_id') as $r) $uses[(int)$r['provider_id']] = $r;
$stats = row("SELECT COUNT(*) n, COALESCE(SUM(ok), 0) okn, COUNT(DISTINCT user_id) users FROM ai_logs WHERE created_at >= CURDATE()");
$byFeature = rows("SELECT feature, COUNT(*) n FROM ai_logs WHERE ok = 1 AND created_at >= CURDATE() - INTERVAL 6 DAY GROUP BY feature ORDER BY n DESC LIMIT 8");
$featureName = ['qgen' => 'Soạn câu hỏi', 'essay_grade' => 'Chấm tự luận', 'explain' => 'Giải thích câu sai', 'review' => 'Nhận xét bài làm', 'tutor' => 'Trợ lý trong bài học', 'class_analysis' => 'Phân tích lớp', 'placement' => 'Nhận xét năng lực', 'hw_review' => 'Chấm bài tập', 'hw_hint' => 'Gợi ý bài tập', 'test' => 'Kiểm tra kết nối', 'course_outline' => 'Lập khung khóa học', 'course_lesson' => 'Soạn bài giảng', 'course_quiz' => 'Soạn bài kiểm tra', 'teach' => 'Dạy từng bước', 'agent' => 'Trợ lý điều hành', 'advisor' => 'Tư vấn khách'];
$now = time();
$status = function (array $p) use ($now): array {
    if (!$p['enabled']) return ['off', 'Đã tắt'];
    if ($p['kind'] !== 'compat' && trim((string)$p['api_key']) === '') return ['bad', 'Thiếu khóa'];
    if ($p['cooldown_until'] && strtotime($p['cooldown_until']) > $now) {
        $why = (string)$p['last_error'];
        return [str_contains($why, 'không hợp lệ') ? 'bad' : 'cool', (str_contains($why, 'không hợp lệ') ? 'Lỗi khóa' : 'Tạm nghỉ') . ' đến ' . date((strtotime($p['cooldown_until']) - $now > 86000 ? 'd/m ' : '') . 'H:i', strtotime($p['cooldown_until']))];
    }
    $st = json_decode((string)$p['state'], true) ?: [];
    $cool = array_filter($st['cool'] ?? [], fn($t) => $t > $now);
    if ($cool) return ['warn', 'Đã hạ model (' . count($cool) . ' model hết lượt)'];
    return ['ok', 'Sẵn sàng'];
};
$active = null;
foreach ($list as $p) if ($status($p)[0] === 'ok' || $status($p)[0] === 'warn') { $active = (int)$p['id']; break; }
$ready = count(array_filter($list, fn($p) => in_array($status($p)[0], ['ok', 'warn'], true)));

app_start('Nguồn AI', 'a_ai');
page_head('Nguồn AI', 'Thêm nhiều khóa: khóa đầu hết lượt sẽ tự hạ model rồi chuyển sang khóa tiếp theo, không gián đoạn việc học',
    '<button class="btn btn-primary" type="button" data-modal-open="ai-add">' . icon('plus') . 'Thêm khóa AI</button>');
?>
<div class="grid g-4">
  <div class="card stat" data-anim><span class="stat-ic <?= $ready ? 'green' : 'red' ?>"><?= icon('sparkle') ?></span><div><div class="stat-label">Nguồn sẵn sàng</div><div class="stat-value"><?= $ready ?><small class="muted">/<?= count($list) ?></small></div></div></div>
  <div class="card stat" data-anim><span class="stat-ic"><?= icon('zap') ?></span><div><div class="stat-label">Lượt AI hôm nay</div><div class="stat-value" data-count="<?= (int)$stats['okn'] ?>">0</div></div></div>
  <div class="card stat" data-anim><span class="stat-ic amber"><?= icon('users') ?></span><div><div class="stat-label">Người dùng AI hôm nay</div><div class="stat-value" data-count="<?= (int)$stats['users'] ?>">0</div></div></div>
  <div class="card stat" data-anim><span class="stat-ic red"><?= icon('x') ?></span><div><div class="stat-label">Lượt lỗi hôm nay</div><div class="stat-value"><?= (int)$stats['n'] - (int)$stats['okn'] ?></div></div></div>
</div>

<div class="grid g-main mt-3">
  <section class="stack">
    <?php if (!$list): ?>
      <div class="card"><?= empty_state('sparkle', 'Chưa có khóa AI nào', 'Thêm khóa Gemini miễn phí (lấy ở aistudio.google.com) để bật toàn bộ tính năng AI.', '<button class="btn btn-primary" type="button" data-modal-open="ai-add">' . icon('plus') . 'Thêm khóa AI</button>') ?></div>
    <?php endif; ?>
    <?php foreach ($list as $i => $p): [$st, $stLabel] = $status($p); $use = $uses[(int)$p['id']] ?? null; ?>
      <article class="card prov-card st-<?= $st ?><?= (int)$p['id'] === $active ? ' active' : '' ?>" data-anim data-prov="<?= (int)$p['id'] ?>">
        <div class="prov-order"><span><?= $i + 1 ?></span>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="move"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="dir" value="up"><button class="btn btn-ghost btn-icon btn-sm" type="submit" aria-label="Ưu tiên cao hơn"<?= $i === 0 ? ' disabled' : '' ?>><?= icon('chevron-up') ?></button></form>
          <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="move"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><input type="hidden" name="dir" value="down"><button class="btn btn-ghost btn-icon btn-sm" type="submit" aria-label="Ưu tiên thấp hơn"<?= $i === count($list) - 1 ? ' disabled' : '' ?>><?= icon('chevron-down') ?></button></form>
        </div>
        <span class="prov-logo k-<?= e($p['kind']) ?>"><?= $p['kind'] === 'gemini' ? 'G' : ($p['kind'] === 'openai' ? 'AI' : '⚙') ?></span>
        <div class="grow prov-main">
          <div class="row" style="gap:8px"><b class="prov-name"><?= e($p['label']) ?></b><?php if ((int)$p['id'] === $active): ?><span class="badge b-green b-dot">Đang dùng</span><?php endif; ?><span class="prov-st st-<?= $st ?>"><?= e($stLabel) ?></span><?php if ($p['paid']): ?><span class="badge b-amber">Trả phí</span><?php endif; ?></div>
          <div class="small muted"><?= e($kinds[$p['kind']]['label']) ?> · <code><?= e($p['model']) ?></code><?= $p['kind'] === 'gemini' ? ' → tự hạ: ' . e(implode(', ', array_slice(array_diff(ai_fallback_models($p), [$p['model']]), 0, 3))) : ($p['fallback'] ? ' → ' . e($p['fallback']) : '') ?><?= $p['kind'] !== 'gemini' ? ' · ' . e(ai_base_of($p)) : '' ?></div>
          <div class="small muted">Khóa: <?= trim((string)$p['api_key']) !== '' ? '••••' . e(substr(trim((string)$p['api_key']), -4)) : 'không cần' ?> · Hôm nay: <b><?= (int)($use['okn'] ?? 0) ?></b> lượt<?= $use && $use['n'] > $use['okn'] ? ' (' . ((int)$use['n'] - (int)$use['okn']) . ' lỗi)' : '' ?><?= $p['last_ok_at'] ? ' · Lần cuối chạy tốt ' . e(time_ago($p['last_ok_at'])) : '' ?></div>
          <?php if ($p['last_error'] && $st !== 'ok'): ?><div class="small prov-err"><?= icon('info', 'ic-xs') ?> <?= e($p['last_error']) ?></div><?php endif; ?>
          <div class="prov-test" data-test-out hidden></div>
        </div>
        <div class="prov-actions">
          <button class="btn btn-sm btn-outline" type="button" data-prov-test="<?= (int)$p['id'] ?>"><?= icon('zap') ?>Kiểm tra</button>
          <div class="dropdown" data-dropdown>
            <button class="btn btn-ghost btn-icon btn-sm" type="button" data-dropdown-toggle aria-label="Thêm thao tác" aria-expanded="false"><?= icon('more') ?></button>
            <div class="dropdown-menu">
              <button type="button" data-prov-edit='<?= e(json_encode(['id' => $p['id'], 'label' => $p['label'], 'kind' => $p['kind'], 'model' => $p['model'], 'fallback' => $p['fallback'], 'base' => $p['base'], 'paid' => (int)$p['paid']], JSON_UNESCAPED_UNICODE)) ?>'><?= icon('edit') ?>Sửa</button>
              <?php if (in_array($st, ['cool', 'warn', 'bad'], true)): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="wake"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button type="submit"><?= icon('refresh') ?>Cho chạy lại ngay</button></form><?php endif; ?>
              <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button type="submit"><?= icon($p['enabled'] ? 'eye-off' : 'check-circle') ?><?= $p['enabled'] ? 'Tạm tắt' : 'Bật lại' ?></button></form>
              <form method="post" data-confirm="Xóa nguồn AI &quot;<?= e($p['label']) ?>&quot;?" data-danger><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button type="submit" style="color:var(--red-600)"><?= icon('trash') ?>Xóa</button></form>
            </div>
          </div>
        </div>
      </article>
    <?php endforeach; ?>
    <?php if ($list): ?><p class="small muted" style="margin:0"><?= icon('info', 'ic-xs') ?> Thứ tự từ trên xuống là thứ tự dùng. Khóa hết lượt trong phút sẽ nghỉ khoảng 1 phút; hết lượt trong ngày sẽ nghỉ tới khi Google đặt lại (khoảng 14–15 giờ chiều giờ Việt Nam), sau đó tự dùng lại.</p><?php endif; ?>
  </section>

  <aside class="stack">
    <form method="post" class="card card-pad form" data-anim>
      <?= csrf_field() ?><input type="hidden" name="action" value="settings">
      <h2 class="card-title">Cài đặt chung</h2>
      <label class="switch"><input type="checkbox" name="ai_enabled" value="1"<?= setting('ai_enabled', '1') === '1' ? ' checked' : '' ?>><span class="track"></span><span><b>Bật tính năng AI</b></span></label>
      <div class="field"><label for="ai_daily_limit">Lượt AI mỗi học sinh / ngày</label><input id="ai_daily_limit" type="number" name="ai_daily_limit" min="1" max="10000" value="<?= (int)(setting('ai_daily_limit') ?: 60) ?>"><span class="hint">Giáo viên được gấp 5 lần. Chấm bài, soạn khóa học tự động không tính lượt.</span></div>
      <button class="btn btn-outline" type="submit"><?= icon('check') ?>Lưu</button>
    </form>
    <div class="card card-pad small" data-anim style="line-height:1.75">
      <b style="font-size:15px">Lấy khóa ở đâu?</b>
      <p style="margin:8px 0 4px"><b>Gemini miễn phí:</b> vào <b>aistudio.google.com</b> → Get API key → Create API key. Lượt miễn phí tính theo <b>dự án</b>: muốn thêm lượt, tạo khóa bằng <b>Create API key in new project</b> (khóa cùng một dự án dùng chung lượt). Không nên lập nhiều tài khoản Google chỉ để lấy lượt miễn phí, dễ bị khóa tài khoản.</p>
      <p style="margin:4px 0"><b>ChatGPT (trả phí):</b> platform.openai.com → API keys. Nạp tiền rồi thêm khóa, chọn model gpt-4o-mini cho rẻ.</p>
      <p style="margin:4px 0"><b>Groq (miễn phí, rất nhanh):</b> console.groq.com → API Keys.</p>
      <p style="margin:4px 0 0"><b>Không cần mạng:</b> cài Ollama trên máy chủ, chọn "Khác" → Ollama.</p>
    </div>
    <?php if ($byFeature): ?>
      <div class="card" data-anim><div class="card-head"><h2 class="card-title" style="margin:0">Dùng AI 7 ngày qua</h2></div>
        <div class="card-body bars"><?php $mx = max(array_column($byFeature, 'n')); foreach ($byFeature as $f): ?><div class="bar-row" style="grid-template-columns:140px 1fr 44px"><span class="ellipsis small"><?= e($featureName[$f['feature']] ?? $f['feature']) ?></span><?= progress_bar((int)round($f['n'] * 100 / $mx)) ?><b class="small"><?= (int)$f['n'] ?></b></div><?php endforeach; ?></div></div>
    <?php endif; ?>
  </aside>
</div>

<dialog class="modal" id="ai-add" aria-labelledby="ai-add-title">
  <form method="post" class="ai-prov-form" data-ai-prov-form data-no-loading>
    <?= csrf_field() ?><input type="hidden" name="action" value="add"><input type="hidden" name="id" value="">
    <div class="modal-head"><h2 id="ai-add-title">Thêm khóa AI</h2><button type="button" class="btn btn-ghost btn-icon btn-sm" data-modal-close aria-label="Đóng"><?= icon('x') ?></button></div>
    <div class="modal-body form">
      <div class="field"><span class="label">Loại</span>
        <div class="kind-pick prov-kinds">
          <?php foreach ($kinds as $k => $kd): ?><label><input type="radio" name="kind" value="<?= $k ?>"<?= $k === 'gemini' ? ' checked' : '' ?> data-models="<?= e(implode(',', $kd['models'])) ?>" data-base="<?= e($kd['base']) ?>"><span><span class="prov-logo sm k-<?= $k ?>"><?= $k === 'gemini' ? 'G' : ($k === 'openai' ? 'AI' : '⚙') ?></span><b><?= e($kd['label']) ?></b><small><?= ['gemini' => 'Có gói miễn phí', 'openai' => 'Trả phí theo lượt dùng', 'compat' => 'Groq, DeepSeek, OpenRouter, Ollama…'][$k] ?></small></span></label><?php endforeach; ?>
        </div></div>
      <div class="lchips" data-show-for="kind:compat"><?php foreach (ai_presets() as $pk => $pr): ?><button type="button" class="lchip" data-preset='<?= e(json_encode($pr, JSON_UNESCAPED_UNICODE)) ?>'><?= e($pr['label']) ?></button><?php endforeach; ?></div>
      <div class="form-row">
        <div class="field"><label for="pv-label">Tên gợi nhớ</label><input id="pv-label" type="text" name="label" maxlength="80" placeholder="VD: Gemini tài khoản trường 2"></div>
        <div class="field"><label for="pv-model">Model</label><input id="pv-model" type="text" name="model" list="pv-models" placeholder="gemini-flash-latest"><datalist id="pv-models"></datalist></div>
      </div>
      <div class="field"><label for="pv-key">Khóa API</label><div class="input-icon"><?= icon('key') ?><input id="pv-key" type="password" name="api_key" autocomplete="new-password" data-lpignore="true" data-1p-ignore readonly onfocus="this.removeAttribute('readonly')" spellcheck="false" placeholder="Dán khóa API tại đây"><button type="button" class="toggle-pass" data-toggle-pass aria-label="Hiện"><?= icon('eye') ?></button></div><span class="hint" data-key-hint>Khóa chỉ lưu trong CSDL của trường, không hiện lại trên màn hình.</span></div>
      <details class="adv"><summary class="small">Tùy chọn nâng cao</summary>
        <div class="field mt-2"><label for="pv-base">Địa chỉ máy chủ</label><input id="pv-base" type="text" name="base" placeholder="Để trống dùng mặc định"></div>
        <div class="field"><label for="pv-fb">Model dự phòng (cách nhau dấu phẩy)</label><input id="pv-fb" type="text" name="fallback" placeholder="Gemini: để trống sẽ tự hạ flash → flash-lite"></div>
        <label class="check"><input type="checkbox" name="paid" value="1"><span>Đây là khóa trả phí</span></label>
      </details>
      <div class="prov-test" data-form-out hidden></div>
    </div>
    <div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close>Hủy</button><button type="submit" class="btn btn-outline" data-save-only>Lưu không kiểm tra</button><button type="button" class="btn btn-primary" data-test-save><?= icon('zap') ?>Kiểm tra &amp; lưu</button></div>
  </form>
</dialog>
<?php app_end();
