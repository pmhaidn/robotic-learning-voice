<?php
/**
 * Kết nối AI: Google Gemini (mặc định, có gói miễn phí) hoặc máy chủ tương thích OpenAI
 * (Ollama, LM Studio, OpenAI, Groq…). Ghi nhật ký, giới hạn lượt dùng, lưu đệm câu trả lời.
 */
declare(strict_types=1);

const AI_GEMINI_BASE = 'https://generativelanguage.googleapis.com/v1beta';

/** Cài đặt chung về AI (bật/tắt, giới hạn lượt). Các khóa và model nằm trong bảng ai_providers. */
function ai_settings(): array
{
    $pool = ai_pool();
    $first = $pool[0] ?? null;
    return [
        'enabled'  => setting('ai_enabled', '1') === '1',
        'provider' => $first ? ($first['kind'] === 'gemini' ? 'gemini' : 'openai') : 'gemini',
        'key'      => $first['api_key'] ?? '',
        'model'    => $first['model'] ?? 'gemini-flash-latest',
        'base'     => $first ? ai_base_of($first) : AI_GEMINI_BASE,
        'limit'    => max(1, (int)(setting('ai_daily_limit') ?: 60)),
        'count'    => count($pool),
    ];
}

/** Thông tin các loại nguồn AI và gợi ý model */
function ai_kinds(): array
{
    return [
        'gemini' => ['label' => 'Google Gemini', 'base' => AI_GEMINI_BASE, 'models' => ['gemini-flash-latest', 'gemini-flash-lite-latest', 'gemini-2.5-flash', 'gemini-2.5-pro', 'gemini-3-flash-preview'], 'key' => true],
        'openai' => ['label' => 'ChatGPT (OpenAI)', 'base' => 'https://api.openai.com/v1', 'models' => ['gpt-4o-mini', 'gpt-4.1-mini', 'gpt-4o', 'gpt-4.1'], 'key' => true],
        'compat' => ['label' => 'Khác (tương thích OpenAI)', 'base' => 'http://localhost:11434/v1', 'models' => ['qwen2.5:7b', 'llama-3.3-70b-versatile', 'deepseek-chat'], 'key' => false],
    ];
}

/** Gợi ý điền sẵn cho các nhà cung cấp phổ biến (loại compat) */
function ai_presets(): array
{
    return [
        'groq' => ['label' => 'Groq (miễn phí, rất nhanh)', 'kind' => 'compat', 'base' => 'https://api.groq.com/openai/v1', 'model' => 'llama-3.3-70b-versatile'],
        'openrouter' => ['label' => 'OpenRouter (có model miễn phí)', 'kind' => 'compat', 'base' => 'https://openrouter.ai/api/v1', 'model' => 'deepseek/deepseek-chat-v3-0324:free'],
        'deepseek' => ['label' => 'DeepSeek (rẻ)', 'kind' => 'compat', 'base' => 'https://api.deepseek.com/v1', 'model' => 'deepseek-chat'],
        'ollama' => ['label' => 'Ollama (chạy trên máy, không cần mạng)', 'kind' => 'compat', 'base' => 'http://localhost:11434/v1', 'model' => 'qwen2.5:7b'],
    ];
}

function ai_base_of(array $p): string
{
    $b = trim((string)($p['base'] ?? ''));
    if ($b === '') $b = $p['kind'] === 'gemini' ? (setting('ai_gemini_base') ?: AI_GEMINI_BASE) : ($p['kind'] === 'openai' ? 'https://api.openai.com/v1' : 'http://localhost:11434/v1');
    return rtrim($b, '/');
}

/** Tất cả nguồn AI theo thứ tự ưu tiên */
function ai_providers_all(): array
{
    try { return rows('SELECT * FROM ai_providers ORDER BY priority, id'); }
    catch (Throwable $e) { return []; }
}

/** Các nguồn AI đang bật và dùng được (có khóa / địa chỉ) */
function ai_pool(): array
{
    if (!empty($GLOBALS['AI_OVERRIDE'])) return [$GLOBALS['AI_OVERRIDE']];
    $out = [];
    foreach (ai_providers_all() as $p) {
        if (!$p['enabled']) continue;
        if ($p['kind'] !== 'compat' && trim((string)$p['api_key']) === '') continue;
        $out[] = $p;
    }
    // Bản cũ chưa nâng cấp CSDL: dùng khóa trong bảng settings
    if (!$out && setting('ai_key') !== '' && setting('ai_provider', 'gemini') === 'gemini') {
        $out[] = ['id' => 0, 'label' => 'Gemini', 'kind' => 'gemini', 'api_key' => setting('ai_key'), 'base' => setting('ai_gemini_base'), 'model' => setting('ai_model') ?: 'gemini-flash-latest', 'fallback' => null, 'state' => null, 'cooldown_until' => null];
    }
    return $out;
}

function ai_ready(): bool
{
    return setting('ai_enabled', '1') === '1' && function_exists('curl_init') && ai_pool() !== [];
}

/** Lời nhắn khi AI chưa sẵn sàng, theo vai trò người xem */
function ai_off_message(?array $u = null): string
{
    $u = $u ?? current_user();
    return ($u && $u['role'] === 'admin') ? 'AI chưa được cấu hình. Vào Quản trị → Nguồn AI để dán khóa API.' : 'Tính năng AI chưa được trung tâm bật.';
}

/** Số lượt AI còn lại hôm nay. Giáo viên và quản trị được gấp 5 lần học sinh. */
function ai_quota_left(array $u): int
{
    $limit = max(1, (int)(setting('ai_daily_limit') ?: 60)) * (in_array($u['role'], ['teacher', 'admin'], true) ? 5 : 1);
    $used = (int)val('SELECT COUNT(*) FROM ai_logs WHERE user_id = ? AND ok = 1 AND created_at >= CURDATE()', [$u['id']]);
    return max(0, $limit - $used);
}

function ai_http(string $url, array $headers, array $body, int $timeout = 90): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json; charset=utf-8'], $headers),
    ]);
    ai_curl_ca($ch);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($raw === false) throw new AiProviderError('Không kết nối được tới máy chủ AI (' . $err . ').', 0, 'net');
    $json = json_decode((string)$raw, true);
    return [$code, is_array($json) ? $json : ['_raw' => mb_substr((string)$raw, 0, 300)]];
}

/** XAMPP trên Windows thường chưa khai báo bộ chứng chỉ SSL: dùng bộ có sẵn nếu tìm thấy */
function ai_curl_ca($ch): void
{
    if (ini_get('curl.cainfo')) return;
    foreach (['C:/xampp/apache/bin/curl-ca-bundle.crt', 'C:/xampp/php/extras/ssl/cacert.pem', dirname(PHP_BINARY) . '/extras/ssl/cacert.pem'] as $ca) {
        if (is_file($ca)) { curl_setopt($ch, CURLOPT_CAINFO, $ca); return; }
    }
}

/** Model Gemini dự phòng (hạ dần khi model trên hết lượt / quá tải) */
function ai_fallback_models(?array $p = null): array
{
    $list = trim((string)($p['fallback'] ?? '')) ?: (setting('ai_fallback') ?: 'gemini-flash-latest,gemini-2.5-flash,gemini-flash-lite-latest,gemini-2.5-flash-lite,gemini-2.0-flash');
    return array_values(array_filter(array_map('trim', explode(',', $list))));
}

/** Lỗi từ một nguồn AI. kind: quota | overload | auth | model | bad | net | empty */
final class AiProviderError extends RuntimeException
{
    public string $kind;
    public bool $daily = false;
    public function __construct(string $msg, int $http, string $kind, bool $daily = false)
    {
        parent::__construct($msg, $http);
        $this->kind = $kind;
        $this->daily = $daily;
    }
}

function ai_classify(int $code, array $j): AiProviderError
{
    $msg = (string)($j['error']['message'] ?? (is_string($j['error'] ?? null) ? $j['error'] : '') ?: ($j['_raw'] ?? ''));
    $low = strtolower($msg . ' ' . json_encode($j['error']['details'] ?? ''));
    $daily = str_contains($low, 'perday') || str_contains($low, 'per day') || str_contains($low, 'daily') || str_contains($low, 'insufficient_quota') || str_contains($low, 'billing') || str_contains($low, 'credit');
    if ($code === 429 || str_contains($low, 'quota') || str_contains($low, 'rate limit') || str_contains($low, 'resource_exhausted')) return new AiProviderError('Hết lượt / quá giới hạn' . ($daily ? ' trong ngày' : ' trong phút'), $code, 'quota', $daily);
    if (in_array($code, [500, 502, 503, 504], true) || str_contains($low, 'overloaded') || str_contains($low, 'high demand')) return new AiProviderError('Máy chủ AI đang quá tải (' . $code . ')', $code, 'overload');
    if ($code === 401 || $code === 403 || ($code === 400 && (str_contains($low, 'api key') || str_contains($low, 'api_key')))) return new AiProviderError('Khóa API không hợp lệ hoặc không có quyền (' . $code . ')', $code, 'auth');
    if ($code === 404) return new AiProviderError('Không tìm thấy model', $code, 'model');
    return new AiProviderError('Lỗi ' . $code . ($msg !== '' ? ': ' . mb_substr($msg, 0, 140) : ''), $code, 'bad');
}

/** Thời điểm Google đặt lại hạn mức miễn phí hằng ngày (nửa đêm giờ Thái Bình Dương) */
function ai_daily_reset(): int
{
    $la = new DateTime('tomorrow', new DateTimeZone('America/Los_Angeles'));
    return $la->getTimestamp() + 120;
}

/** Lưu trạng thái tạm nghỉ của một model trong nguồn AI */
function ai_model_cool(array &$p, string $model, int $until): void
{
    $st = json_decode((string)($p['state'] ?? ''), true) ?: [];
    $st['cool'][$model] = $until;
    foreach ($st['cool'] as $m => $t) if ($t < time()) unset($st['cool'][$m]);
    $p['state'] = json_encode($st);
    if (!empty($p['id'])) q('UPDATE ai_providers SET state = ? WHERE id = ?', [$p['state'], $p['id']]);
}

function ai_model_cooling(array $p, string $model): bool
{
    $st = json_decode((string)($p['state'] ?? ''), true) ?: [];
    return ($st['cool'][$model] ?? 0) > time();
}

function ai_provider_cool(array $p, int $until, string $why): void
{
    if (empty($p['id'])) return;
    q('UPDATE ai_providers SET cooldown_until = ?, last_error = ? WHERE id = ?', [date('Y-m-d H:i:s', $until), mb_substr($why, 0, 250), $p['id']]);
}

/** Gọi một nguồn Gemini, tự hạ model khi model hiện tại hết lượt / quá tải. Trả về [text, in, out, model]. */
function ai_call_gemini(array &$p, string $system, array $turns, array $opt, float $deadline): array
{
    $contents = [];
    foreach ($turns as $t) {
        $parts = [];
        foreach ($t['files'] ?? [] as $f) {
            if (is_file($f['path']) && filesize($f['path']) <= 15 * 1024 * 1024) $parts[] = ['inline_data' => ['mime_type' => $f['mime'], 'data' => base64_encode((string)file_get_contents($f['path']))]];
        }
        $parts[] = ['text' => (string)$t['text']];
        $contents[] = ['role' => $t['role'] === 'assistant' ? 'model' : 'user', 'parts' => $parts];
    }
    $fast = !empty($opt['fast']);
    $gen = ['temperature' => (float)($opt['temperature'] ?? 0.4), 'maxOutputTokens' => $fast ? max((int)($opt['max_tokens'] ?? 1500), 2048) : max((int)($opt['max_tokens'] ?? 4096), 8192)];
    if (!empty($opt['json'])) $gen['responseMimeType'] = 'application/json';
    $baseBody = ['contents' => $contents, 'generationConfig' => $gen];
    if ($system !== '') $baseBody['systemInstruction'] = ['parts' => [['text' => $system]]];
    $main = preg_replace('~^models/~', '', (string)$p['model']);
    $chain = array_values(array_unique(array_merge([$main], ai_fallback_models($p))));
    $live = array_values(array_filter($chain, fn($m) => !ai_model_cooling($p, $m)));
    if (!$live) throw new AiProviderError('Mọi model của khóa này đang tạm nghỉ vì hết lượt', 429, 'quota', true);
    $last = null; $quotaAll = true; $daily = true;
    foreach ($live as $n => $model) {
        if (microtime(true) > $deadline - 8) break;
        $more = count($live) - $n - 1;
        $body = $baseBody;
        // Tắt suy luận ngầm (thinking) cho chat hỏi-đáp nhanh trên Gemini 2.5 để trả lời ngay trong 2-3 giây
        if ($fast && preg_match('/gemini-2\.5-flash/i', $model)) {
            $body['generationConfig']['thinkingConfig'] = ['thinkingBudget' => 0];
        }
        try {
            $maxTries = ($n === 0 && !$fast) ? 2 : 1;
            for ($try = 0; $try < $maxTries; $try++) {
                $left = max(12, $deadline - microtime(true));
                // Còn model dự phòng thì không để một model treo ăn hết thời gian chờ
                $cap = $more ? max($fast ? 12 : 20, (int)($left * ($fast ? 0.4 : 0.6))) : (int)$left;
                [$code, $j] = ai_http(ai_base_of($p) . '/models/' . rawurlencode($model) . ':generateContent', ['x-goog-api-key: ' . $p['api_key']], $body, (int)min($left, $cap));
                if ($code === 400 && isset($body['generationConfig']['thinkingConfig'])) {
                    unset($body['generationConfig']['thinkingConfig']);
                    [$code, $j] = ai_http(ai_base_of($p) . '/models/' . rawurlencode($model) . ':generateContent', ['x-goog-api-key: ' . $p['api_key']], $body, (int)min($left, $cap));
                }
                if (!in_array($code, [500, 503], true)) break;
                usleep(1000000);
            }
        } catch (AiProviderError $e) {
            // Mạng chậm / model không phản hồi: tạm bỏ qua model này 10 phút, thử model nhẹ hơn
            $last = $e; $quotaAll = false;
            if ($more) ai_model_cool($p, $model, time() + 600);
            continue;
        }
        if ($code === 200) {
            $cand = $j['candidates'][0] ?? null;
            $text = '';
            foreach ($cand['content']['parts'] ?? [] as $part) if (empty($part['thought'])) $text .= (string)($part['text'] ?? '');
            if ($text === '') {
                $why = $cand['finishReason'] ?? ($j['promptFeedback']['blockReason'] ?? 'không rõ');
                if ($why === 'SAFETY' || isset($j['promptFeedback']['blockReason'])) throw new RuntimeException('AI từ chối trả lời nội dung này.');
                $last = new AiProviderError('AI không trả về nội dung (' . $why . ')', 200, 'empty');
                $quotaAll = false;
                continue;
            }
            return [$text, (int)($j['usageMetadata']['promptTokenCount'] ?? 0), (int)($j['usageMetadata']['candidatesTokenCount'] ?? 0), $model];
        }
        $last = ai_classify($code, $j);
        if ($last->kind === 'quota') {
            // Model này hết lượt: nghỉ tới khi đặt lại hạn mức (hằng ngày) hoặc 65 giây (theo phút), hạ xuống model tiếp theo
            ai_model_cool($p, $model, $last->daily ? ai_daily_reset() : time() + 65);
            $daily = $daily && $last->daily;
            continue;
        }
        $quotaAll = false;
        if (in_array($last->kind, ['overload', 'model'], true)) continue;
        throw $last; // sai khóa, lỗi yêu cầu: không thử model khác của khóa này
    }
    if ($last && $last->kind === 'quota' && $quotaAll) throw new AiProviderError($last->getMessage(), 429, 'quota', $daily);
    throw $last ?? new AiProviderError('Hết thời gian chờ AI', 0, 'net');
}

/** Gọi nguồn kiểu OpenAI (ChatGPT, Groq, DeepSeek, OpenRouter, Ollama…). */
function ai_call_openai(array &$p, string $system, array $turns, array $opt, float $deadline): array
{
    $msgs = $system !== '' ? [['role' => 'system', 'content' => $system]] : [];
    foreach ($turns as $t) {
        $files = $t['files'] ?? [];
        if ($files && $p['kind'] === 'openai') {
            $content = [['type' => 'text', 'text' => (string)$t['text']]];
            foreach ($files as $f) {
                if (!is_file($f['path']) || filesize($f['path']) > 15 * 1024 * 1024) continue;
                $data = base64_encode((string)file_get_contents($f['path']));
                $content[] = str_starts_with($f['mime'], 'image/')
                    ? ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $f['mime'] . ';base64,' . $data]]
                    : ['type' => 'file', 'file' => ['filename' => basename($f['path']), 'file_data' => 'data:' . $f['mime'] . ';base64,' . $data]];
            }
            $msgs[] = ['role' => $t['role'] === 'assistant' ? 'assistant' : 'user', 'content' => $content];
        } else {
            $msgs[] = ['role' => $t['role'] === 'assistant' ? 'assistant' : 'user', 'content' => (string)$t['text'] . ($files ? "\n\n(Có tệp đính kèm nhưng nguồn AI này không đọc được tệp.)" : '')];
        }
    }
    $models = array_values(array_unique(array_filter(array_merge([(string)$p['model']], $p['kind'] !== 'gemini' && trim((string)($p['fallback'] ?? '')) !== '' ? array_map('trim', explode(',', (string)$p['fallback'])) : []))));
    $models = array_values(array_filter($models, fn($m) => !ai_model_cooling($p, $m))) ?: [(string)$p['model']];
    $headers = trim((string)$p['api_key']) !== '' ? ['Authorization: Bearer ' . trim((string)$p['api_key'])] : [];
    if (str_contains(ai_base_of($p), 'openrouter.ai')) $headers[] = 'X-Title: ' . (is_uni() ? 'Hoc tap thich ung' : 'Toan Thich Ung');
    $last = null;
    foreach ($models as $model) {
        $body = ['model' => $model, 'messages' => $msgs, 'temperature' => (float)($opt['temperature'] ?? 0.4), 'max_tokens' => (int)($opt['max_tokens'] ?? 4096), 'stream' => false];
        if (!empty($opt['json'])) $body['response_format'] = ['type' => 'json_object'];
        $left = (int)max(15, $deadline - microtime(true));
        [$code, $j] = ai_http(ai_base_of($p) . '/chat/completions', $headers, $body, $left);
        if ($code === 400 && !empty($opt['json'])) { // một số máy chủ không hỗ trợ chế độ JSON
            unset($body['response_format']);
            [$code, $j] = ai_http(ai_base_of($p) . '/chat/completions', $headers, $body, $left);
        }
        if ($code === 200) {
            $text = (string)($j['choices'][0]['message']['content'] ?? '');
            if ($text === '') { $last = new AiProviderError('AI không trả về nội dung', 200, 'empty'); continue; }
            return [$text, (int)($j['usage']['prompt_tokens'] ?? 0), (int)($j['usage']['completion_tokens'] ?? 0), $model];
        }
        $last = ai_classify($code, $j);
        if ($last->kind === 'quota') { ai_model_cool($p, $model, $last->daily ? time() + 6 * 3600 : time() + 65); continue; }
        if (in_array($last->kind, ['overload', 'model'], true)) continue;
        throw $last;
    }
    throw $last ?? new AiProviderError('Không gọi được AI', 0, 'net');
}

/**
 * Gọi AI qua danh sách nguồn: nguồn đầu hết lượt / lỗi thì tự chuyển nguồn sau.
 * $turns: [['role' => 'user'|'assistant', 'text' => '...', 'files' => [['mime' => ..., 'path' => ...]]], ...]
 * $opt: json (bool), temperature, max_tokens, timeout, user (mảng người dùng để tính lượt), no_quota
 * Trả về ['text', 'in', 'out', 'ms', 'model', 'provider']
 */
function ai_call(string $feature, string $system, array $turns, array $opt = []): array
{
    if (!ai_ready()) throw new RuntimeException(ai_off_message());
    $u = $opt['user'] ?? current_user();
    if ($u && empty($opt['no_quota']) && ai_quota_left($u) <= 0) throw new RuntimeException('Bạn đã dùng hết lượt AI hôm nay. Hãy quay lại vào ngày mai nhé.');
    $t0 = microtime(true);
    $deadline = $t0 + (int)($opt['timeout'] ?? 90);
    $hasFiles = (bool)array_filter($turns, fn($t) => !empty($t['files']));
    $pool = ai_pool();
    // Nguồn đang nghỉ (hết lượt) xếp sau cùng; có tệp thì ưu tiên nguồn đọc được tệp
    usort($pool, function ($a, $b) use ($hasFiles) {
        $ca = !empty($a['cooldown_until']) && strtotime($a['cooldown_until']) > time() ? 1 : 0;
        $cb = !empty($b['cooldown_until']) && strtotime($b['cooldown_until']) > time() ? 1 : 0;
        $fa = $hasFiles && $a['kind'] === 'compat' ? 1 : 0;
        $fb = $hasFiles && $b['kind'] === 'compat' ? 1 : 0;
        return [$ca, $fa] <=> [$cb, $fb];
    });
    $ok = 0; $in = 0; $out = 0; $text = ''; $model = null; $pid = null; $errors = [];
    try {
        foreach ($pool as $p) {
            if (microtime(true) > $deadline - 8 && $errors) break;
            $cooling = !empty($p['cooldown_until']) && strtotime($p['cooldown_until']) > time();
            if ($cooling && count($pool) > 1 && $p !== end($pool)) { $errors[] = $p['label'] . ': đang tạm nghỉ'; continue; }
            try {
                [$text, $in, $out, $model] = $p['kind'] === 'gemini' ? ai_call_gemini($p, $system, $turns, $opt, $deadline) : ai_call_openai($p, $system, $turns, $opt, $deadline);
                $pid = $p['id'] ?? null;
                if ($pid) q('UPDATE ai_providers SET last_ok_at = NOW(), cooldown_until = NULL, last_error = NULL WHERE id = ?', [$pid]);
                break;
            } catch (AiProviderError $e) {
                $errors[] = $p['label'] . ': ' . $e->getMessage();
                if ($e->kind === 'quota') ai_provider_cool($p, $e->daily ? ($p['kind'] === 'gemini' ? ai_daily_reset() : time() + 6 * 3600) : time() + 65, $e->getMessage());
                elseif ($e->kind === 'auth') ai_provider_cool($p, time() + 6 * 3600, $e->getMessage());
                elseif (!empty($p['id'])) q('UPDATE ai_providers SET last_error = ? WHERE id = ?', [mb_substr($e->getMessage(), 0, 250), $p['id']]);
                continue;
            }
        }
        if ($text === '') {
            $allQuota = $errors && !array_filter($errors, fn($x) => !str_contains($x, 'Hết lượt') && !str_contains($x, 'tạm nghỉ') && !str_contains($x, 'đang tạm nghỉ'));
            $allAuth = $errors && !array_filter($errors, fn($x) => !str_contains($x, 'Khóa API không hợp lệ'));
            throw new RuntimeException($allQuota
                ? 'Tất cả khóa AI đang hết lượt miễn phí. Thêm khóa khác ở Quản trị → Nguồn AI, hoặc thử lại sau.'
                : ($allAuth ? 'Khóa API không hợp lệ hoặc chưa được cấp quyền (' . mb_strimwidth(implode(' · ', $errors), 0, 200, '…') . '). Hãy sao chép lại đúng khóa.'
                : 'AI đang bận, chưa trả lời được (' . mb_strimwidth(implode(' · ', $errors), 0, 260, '…') . '). Vui lòng thử lại sau ít phút.'));
        }
        $text = trim(preg_replace('~<think>.*?</think>~s', '', $text));
        $ok = 1;
        return ['text' => $text, 'in' => $in, 'out' => $out, 'ms' => (int)((microtime(true) - $t0) * 1000), 'model' => $model, 'provider' => $pid];
    } finally {
        try {
            insert('ai_logs', ['user_id' => $u['id'] ?? null, 'feature' => mb_substr($feature, 0, 40), 'tokens_in' => $in, 'tokens_out' => $out,
                'ms' => (int)((microtime(true) - $t0) * 1000), 'ok' => $ok, 'provider_id' => $pid, 'model' => $model ? mb_substr($model, 0, 120) : null]);
        } catch (Throwable $e) {
            try { insert('ai_logs', ['user_id' => $u['id'] ?? null, 'feature' => mb_substr($feature, 0, 40), 'tokens_in' => $in, 'tokens_out' => $out, 'ms' => (int)((microtime(true) - $t0) * 1000), 'ok' => $ok]); } catch (Throwable $e2) { /* bỏ qua */ }
        }
    }
}

/** Kiểm tra một nguồn AI (gọi thử, lấy danh sách model). Trả về [ok, reply, model, models[], ms] */
function ai_test_provider(array $p): array
{
    $GLOBALS['AI_OVERRIDE'] = $p + ['id' => 0, 'state' => null, 'cooldown_until' => null, 'fallback' => null];
    $models = [];
    try {
        $ch = $p['kind'] === 'gemini' ? curl_init(ai_base_of($p) . '/models?pageSize=200') : curl_init(ai_base_of($p) . '/models');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => $p['kind'] === 'gemini' ? ['x-goog-api-key: ' . $p['api_key']] : (trim((string)$p['api_key']) !== '' ? ['Authorization: Bearer ' . trim((string)$p['api_key'])] : [])]);
        ai_curl_ca($ch);
        $j = json_decode((string)curl_exec($ch), true);
        curl_close($ch);
        if ($p['kind'] === 'gemini') {
            foreach ($j['models'] ?? [] as $m) if (in_array('generateContent', $m['supportedGenerationMethods'] ?? [], true) && preg_match('~gemini~', $m['name']) && !preg_match('~image|tts|audio|live|embedding|vision~i', $m['name'])) $models[] = preg_replace('~^models/~', '', $m['name']);
        } else {
            foreach ($j['data'] ?? [] as $m) if (!empty($m['id'])) $models[] = $m['id'];
        }
        $r = ai_call('test', ai_base_rules(), [['role' => 'user', 'text' => 'Chào bạn! Hãy giới thiệu ngắn gọn trong 1 câu bạn có thể giúp học sinh học tập như thế nào.']], ['temperature' => 0.7, 'max_tokens' => 400, 'no_quota' => true, 'timeout' => 45]);
        return ['ok' => true, 'reply' => $r['text'], 'model' => $r['model'], 'models' => array_slice($models, 0, 80), 'ms' => $r['ms']];
    } finally {
        unset($GLOBALS['AI_OVERRIDE']);
    }
}

/** Đọc JSON từ câu trả lời của AI (bỏ khối ```json nếu có) */
function ai_json(string $text): array
{
    $t = trim($text);
    if (preg_match('~```(?:json)?\s*(.+?)```~s', $t, $m)) $t = trim($m[1]);
    // AI hay quên nhân đôi dấu \ của LaTeX trong JSON (\sqrt, \(, \le…): sửa các chuỗi thoát không hợp lệ
    $t = preg_replace('/(?<!\\\\)\\\\(?![\\\\"\/bfnrtu])/', '\\\\\\\\', $t);
    $j = json_decode($t, true);
    if (!is_array($j)) {
        $a = strpos($t, '{'); $b = strrpos($t, '}');
        $a2 = strpos($t, '['); $b2 = strrpos($t, ']');
        if ($a2 !== false && ($a === false || $a2 < $a)) { $a = $a2; $b = $b2; }
        if ($a !== false && $b !== false) $j = json_decode(substr($t, $a, $b - $a + 1), true);
    }
    if (!is_array($j)) throw new RuntimeException('AI trả về dữ liệu không đúng định dạng. Hãy bấm thử lại.');
    return ai_fix_tex($j);
}

/** \frac, \times, \beta, \right… bị JSON hiểu nhầm thành ký tự điều khiển: khôi phục lại bên trong công thức */
function ai_fix_tex($v)
{
    if (is_array($v)) { foreach ($v as $k => $x) $v[$k] = ai_fix_tex($x); return $v; }
    if (!is_string($v) || !preg_match('/[\x08\x09\x0A\x0C\x0D]/', $v)) return $v;
    return preg_replace_callback('/\$[^$]*\$/u', fn($m) => strtr(preg_replace_callback('/([\x08\x09\x0A\x0C\x0D])(?=[a-zA-Z])/', fn($c) => '\\' . ["\x08" => 'b', "\x09" => 't', "\x0A" => 'n', "\x0C" => 'f', "\x0D" => 'r'][$c[1]], $m[0]), []), $v);
}

/** Lưu đệm câu trả lời AI để không gọi lại cho cùng một yêu cầu */
function ai_cache_get(string $key): ?string
{
    $v = val('SELECT body FROM ai_cache WHERE ckey = ? AND created_at >= NOW() - INTERVAL 60 DAY', [hash('sha256', $key)]);
    return $v === null || $v === false ? null : (string)$v;
}

function ai_cache_put(string $key, string $body): void
{
    q('INSERT INTO ai_cache (ckey, body) VALUES (?, ?) ON DUPLICATE KEY UPDATE body = VALUES(body), created_at = NOW()', [hash('sha256', $key), $body]);
}

function ai_cache_forget(string $key): void
{
    q('DELETE FROM ai_cache WHERE ckey = ?', [hash('sha256', $key)]);
}

/** Hiển thị văn bản AI an toàn: tiêu đề, gạch đầu dòng, danh sách số, chữ đậm, công thức trong `…` */
/** Đổi các ký hiệu LaTeX AI hay dùng sang ký hiệu thường để học sinh đọc được */
function ai_delatex(string $t): string
{
    $map = ['\\rightarrow' => '→', '\\Rightarrow' => '⇒', '\\Leftrightarrow' => '⇔', '\\leftrightarrow' => '↔', '\\to' => '→', '\\leq' => '≤', '\\geq' => '≥', '\\le' => '≤', '\\ge' => '≥',
            '\\neq' => '≠', '\\ne' => '≠', '\\times' => '×', '\\cdot' => '·', '\\div' => '÷', '\\pm' => '±', '\\pi' => 'π', '\\infty' => '∞', '\\approx' => '≈',
            '\\in' => '∈', '\\Delta' => 'Δ', '\\alpha' => 'α', '\\beta' => 'β', '\\circ' => '°', '\\%' => '%', '\\left' => '', '\\right' => '', '\\,' => ' ', '\\;' => ' ', '\\quad' => '  '];
    $t = preg_replace_callback('/\$\$?([^$\n]{1,300})\$\$?/u', function ($m) use ($map) {
        $x = $m[1];
        for ($i = 0; $i < 3; $i++) {
            $x = preg_replace('/\\\\frac\{([^{}]*)\}\{([^{}]*)\}/u', '($1)/($2)', $x);
            $x = preg_replace('/\\\\sqrt\{([^{}]*)\}/u', '√($1)', $x);
        }
        $x = strtr($x, $map);
        $x = preg_replace(['/\^\{?2\}?/u', '/\^\{?3\}?/u', '/\\\\text\{([^{}]*)\}/u', '/\\\\[a-zA-Z]+/u', '/[{}]/u'], ['²', '³', '$1', '', ''], $x);
        return trim($x);
    }, $t);
    return strtr($t, $map);
}

function ai_render(string $text): string
{
    $text = str_replace(["\r\n", "\r"], "\n", trim($text));
    $slots = [];
    $text = rich_slots($text, $slots);
    $fmt = function (string $s): string {
        // Giữ nguyên công thức LaTeX ($…$, $$…$$, \(…\)) để KaTeX vẽ; chỉ định dạng phần chữ thường
        $parts = preg_split('/(\$\$.+?\$\$|\$[^$\n]+?\$|\\\(.+?\\\))/u', $s, -1, PREG_SPLIT_DELIM_CAPTURE);
        $o = '';
        foreach ($parts as $k => $p) {
            if ($k % 2) { $o .= e($p); continue; }
            $p = e($p);
            $p = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $p);
            $p = preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/u', '<em>$1</em>', $p);
            $o .= preg_replace('/`([^`]+)`/u', '<code>$1</code>', $p);
        }
        return $o;
    };
    $out = []; $list = null; $para = [];
    $flushPara = function () use (&$para, &$out, $fmt) { if ($para) { $out[] = '<p>' . implode('<br>', array_map($fmt, $para)) . '</p>'; $para = []; } };
    $flushList = function () use (&$list, &$out) { if ($list) { $out[] = '<' . $list[0] . '>' . implode('', $list[1]) . '</' . $list[0] . '>'; $list = null; } };
    foreach (explode("\n", $text) as $line) {
        $t = trim($line);
        if ($t === '') { $flushPara(); $flushList(); continue; }
        if (preg_match('/^#{1,4}\s+(.*)$/u', $t, $m)) { $flushPara(); $flushList(); $out[] = '<h4>' . $fmt($m[1]) . '</h4>'; continue; }
        if (preg_match('/^[-*•]\s+(.*)$/u', $t, $m)) { $flushPara(); if (!$list || $list[0] !== 'ul') { $flushList(); $list = ['ul', []]; } $list[1][] = '<li>' . $fmt($m[1]) . '</li>'; continue; }
        if (preg_match('/^\d+[.)]\s+(.*)$/u', $t, $m)) { $flushPara(); if (!$list || $list[0] !== 'ol') { $flushList(); $list = ['ol', []]; } $list[1][] = '<li>' . $fmt($m[1]) . '</li>'; continue; }
        $flushList();
        $para[] = $t;
    }
    $flushPara(); $flushList();
    return '<div class="ai-text">' . rich_fill(implode("\n", $out), $slots) . '</div>';
}

/** Lời dặn chung cho mọi tính năng AI */
function ai_base_rules(): string
{
    return "Bạn là trợ lý giáo dục của nền tảng " . site_name() . " " . (is_uni() ? "dành cho sinh viên đại học ở Việt Nam (học phần ở bậc đại học, ví dụ Cơ sở lập trình); xưng hô với người học là \"bạn\".\n" : "dành cho học sinh Việt Nam từ Tiểu học đến THPT, theo chương trình Giáo dục phổ thông 2018.\n")
        . "Luôn trả lời bằng tiếng Việt chuẩn, rõ ràng, thân thiện, phù hợp lứa tuổi (trừ khi nội dung là môn Tiếng Anh).\n"
        . "Mọi công thức Toán, Lý, Hóa viết bằng LaTeX đặt giữa hai dấu \$ (ví dụ \$x^2-2x+1=0\$, \$\\frac{a}{b}\$, \$\\sqrt{x}\$; công thức Hóa học dùng \$\\ce{2H2 + O2 -> 2H2O}\$). "
        . "Khi cần minh họa đồ thị hàm số, chèn một dòng [[graph f=<biểu thức theo x>; x=<a>:<b>]] (ví dụ [[graph f=x^2-2*x; x=-2:4]]). Không bịa đặt kiến thức; nếu không chắc thì nói rõ.";
}

/** Văn bản mô tả câu hỏi để đưa vào lời nhắc AI */
function ai_question_brief(array $q, $given = null, bool $withAnswer = true): string
{
    $s = 'Câu hỏi (' . (question_types()[$q['type']][0] ?? $q['type']) . "): " . $q['content'] . "\n";
    $opts = $q['type'] === 'essay' || $q['type'] === 'short' ? [] : q_options($q);
    foreach ($opts as $i => $o) $s .= chr(65 + $i) . '. ' . $o . "\n";
    if ($withAnswer) {
        if ($q['type'] === 'essay') $s .= 'Đáp án mẫu / tiêu chí chấm: ' . (string)q_answer($q) . "\n";
        else $s .= 'Đáp án đúng: ' . answer_text($q) . "\n";
        if (!empty($q['explanation'])) $s .= 'Lời giải của giáo viên: ' . $q['explanation'] . "\n";
    }
    if (func_num_args() >= 2) {
        if ($given === null || $given === '' || $given === []) $s .= "Học sinh bỏ trống câu này.\n";
        elseif (in_array($q['type'], ['short', 'essay'], true)) $s .= 'Học sinh trả lời: ' . mb_substr((string)$given, 0, 4000) . "\n";
        else $s .= 'Học sinh chọn: ' . implode(', ', array_map(fn($i) => chr(65 + (int)$i) . '. ' . ($opts[(int)$i] ?? ''), (array)$given)) . "\n";
    }
    return $s;
}

/** Chuyển một câu AI tạo ra về dạng dữ liệu của ngân hàng câu hỏi; trả về null nếu không hợp lệ */
function ai_to_question(array $x, array $def): ?array
{
    $type = in_array($x['type'] ?? '', ['single', 'multiple', 'truefalse', 'short', 'essay'], true) ? $x['type'] : 'single';
    $in = ['type' => $type, 'content' => (string)($x['content'] ?? ''), 'explanation' => (string)($x['explanation'] ?? ''),
           'topic' => (string)($x['topic'] ?? '') ?: $def['topic'], 'difficulty' => (string)($x['difficulty'] ?? 'medium'),
           'cog_level' => (string)($x['level'] ?? $x['cog_level'] ?? ''), 'hint' => (string)($x['hint'] ?? ''),
           'subject_id' => $def['subject_id'], 'grade_id' => $def['grade_id']];
    $ans = $x['answer'] ?? null;
    if ($type === 'single' || $type === 'multiple') {
        $opts = array_values(array_filter(array_map(fn($o) => trim(preg_replace('/^[A-F][.)]\s+/u', '', (string)$o)), (array)($x['options'] ?? [])), fn($o) => $o !== ''));
        if (count($opts) < 2 || count($opts) > 6) return null;
        $idx = [];
        foreach ((array)$ans as $a) {
            if (is_int($a) || ctype_digit((string)$a)) $idx[] = (int)$a;
            elseif (is_string($a) && preg_match('/^[A-Fa-f]$/', trim($a))) $idx[] = ord(strtoupper(trim($a))) - 65;
        }
        $idx = array_values(array_unique(array_filter($idx, fn($i) => $i >= 0 && $i < count($opts))));
        if (!$idx) return null;
        if ($type === 'single' && count($idx) > 1) return null;
        $in['options'] = $opts;
        $in['correct'] = $idx;
    } elseif ($type === 'truefalse') {
        $v = is_bool($ans) ? $ans : in_array(mb_strtolower(trim((string)$ans)), ['true', 'đúng', 'dung', '1', 'a'], true);
        $in['tf'] = $v ? '0' : '1';
    } elseif ($type === 'short') {
        $acc = array_values(array_filter(array_map(fn($a) => trim((string)$a), (array)$ans)));
        if (!$acc) return null;
        $in['accepted'] = implode("\n", array_slice($acc, 0, 6));
    } else {
        $in['rubric'] = is_array($ans) ? implode("\n", array_map('strval', $ans)) : (string)$ans;
    }
    [$data, $errors] = question_from_input($in);
    return $errors ? null : $data;
}
