<?php
/** Trợ lý AI điều hành: khung chat trên mọi trang của giáo viên và quản trị */
$u = require_role('teacher', 'admin');
$uid = (int)$u['id'];
$render = function (array $ids) {
    if (!$ids) return '';
    $h = '';
    foreach (rows('SELECT * FROM ai_agent_msgs WHERE id IN (' . in_list($ids) . ') ORDER BY id', $ids) as $m) $h .= agent_msg_html($m);
    return $h;
};
if (!is_post()) {
    $ids = array_reverse(array_map('intval', array_column(rows('SELECT id FROM ai_agent_msgs WHERE user_id = ? ORDER BY id DESC LIMIT 30', [$uid]), 'id')));
    json_out(['ok' => true, 'html' => $render($ids)]);
}
verify_csrf();
$action = input('action');
try {
    if ($action === 'send') {
        if (!ai_ready()) json_out(['ok' => false, 'error' => ai_off_message($u)]);
        $text = trim((string)($_POST['text'] ?? ''));
        if ($text === '') json_out(['ok' => false, 'error' => 'Bạn muốn mình làm gì?']);
        json_out(['ok' => true, 'html' => $render(agent_handle($u, $text))]);
    }
    if ($action === 'confirm') json_out(['ok' => true, 'html' => $render(agent_confirm($u, input_int('id'))), 'replace' => input_int('id'), 'card' => agent_msg_html(row('SELECT * FROM ai_agent_msgs WHERE id = ?', [input_int('id')]))]);
    if ($action === 'cancel') {
        q("UPDATE ai_agent_msgs SET status = 'cancelled' WHERE id = ? AND user_id = ? AND status = 'pending'", [input_int('id'), $uid]);
        json_out(['ok' => true, 'replace' => input_int('id'), 'card' => agent_msg_html(row('SELECT * FROM ai_agent_msgs WHERE id = ?', [input_int('id')]))]);
    }
    if ($action === 'clear') { q('DELETE FROM ai_agent_msgs WHERE user_id = ?', [$uid]); json_out(['ok' => true]); }
} catch (RuntimeException $e) {
    json_out(['ok' => false, 'error' => $e->getMessage()]);
}
json_out(['ok' => false, 'error' => 'Yêu cầu không hợp lệ.'], 400);
