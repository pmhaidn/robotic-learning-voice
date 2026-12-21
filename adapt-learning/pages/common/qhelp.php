<?php
/** Trợ giúp trong lúc luyện tập: gợi ý, AI gợi ý, AI dịch, báo lỗi câu hỏi (yêu cầu nền, trả JSON) */
$u = require_login();
if (!is_post()) json_out(['ok' => false, 'error' => 'Yêu cầu không hợp lệ.'], 405);
verify_csrf();
$uid = (int)$u['id'];
$qid = input_int('id');
$action = (string)input('action');
$q = $qid ? row('SELECT q.*, s.name subject_name FROM questions q LEFT JOIN subjects s ON s.id = q.subject_id WHERE q.id = ?', [$qid]) : null;
if (!$q) json_out(['ok' => false, 'error' => 'Không tìm thấy câu hỏi.'], 404);

if ($action === 'report') {
    $reason = array_key_exists(input('reason'), report_reasons()) ? input('reason') : 'other';
    $note = mb_substr(trim((string)input('note')), 0, 500);
    if ((int)val('SELECT COUNT(*) FROM question_reports WHERE user_id = ? AND created_at >= CURDATE()', [$uid]) >= 20) json_out(['ok' => false, 'error' => 'Hôm nay em đã gửi nhiều báo lỗi rồi, cảm ơn em nhé!']);
    if (val("SELECT id FROM question_reports WHERE user_id = ? AND question_id = ? AND status = 'open'", [$uid, $qid])) json_out(['ok' => true, 'msg' => 'Em đã báo lỗi câu này rồi, giáo viên đang xem.']);
    $src = in_array(input('src'), ['practice', 'quiz', 'exam', 'placement'], true) ? input('src') : null;
    insert('question_reports', ['question_id' => $qid, 'user_id' => $uid, 'reason' => $reason, 'note' => $note ?: null, 'source' => $src]);
    $to = array_filter([(int)($q['owner_id'] ?? 0)]);
    if (!$to) $to = array_map('intval', array_column(rows("SELECT id FROM users WHERE role = 'admin' AND status = 'active' LIMIT 3"), 'id'));
    if ($to) notify($to, 'Học sinh báo lỗi câu hỏi #' . $qid, report_reasons()[$reason] . ($note ? ': ' . mb_strimwidth($note, 0, 120, '…') : ''), url('t_qreports'), 'info');
    json_out(['ok' => true, 'msg' => 'Đã gửi báo lỗi. Cảm ơn em!']);
}

// Gợi ý / dịch chỉ dùng khi đang luyện tập câu này (không dùng trong bài kiểm tra)
$inPractice = in_array($qid, array_map('intval', (array)($_SESSION['practice']['ids'] ?? [])), true);
if (!$inPractice && !in_array($u['role'], ['teacher', 'admin'], true)) json_out(['ok' => false, 'error' => 'Gợi ý chỉ dùng trong phần luyện tập.'], 403);

if ($action === 'hint') {
    $h = trim((string)$q['hint']);
    json_out($h !== '' ? ['ok' => true, 'html' => rich_text($h)] : ['ok' => false, 'error' => 'Câu này chưa có gợi ý.']);
}

if ($action === 'aihint' || $action === 'translate') {
    $brief = str_replace("Học sinh bỏ trống câu này.\n", '', ai_question_brief($q, null, false));
    $key = $action . ':' . $qid . ':' . md5((string)($q['updated_at'] ?? '') . $q['content']);
    try {
        $text = ai_cache_get($key);
        if ($text === null) {
            if ($action === 'aihint') {
                $sys = ai_base_rules() . "\nBạn là gia sư" . ($q['subject_name'] ? ' môn ' . $q['subject_name'] : '') . ". Học sinh đang tự luyện một câu hỏi và xin gợi ý.\n"
                    . "TUYỆT ĐỐI không nêu đáp án, không nói phương án nào đúng/sai, không tính ra kết quả cuối.\n"
                    . "Chỉ đưa 1–3 gợi ý ngắn: kiến thức/công thức cần nhớ, bước đầu tiên nên làm, hoặc một câu hỏi gợi mở. Tối đa 70 chữ, tiếng Việt.";
                $r = ai_call('hint', $sys, [['role' => 'user', 'text' => $brief]], ['temperature' => 0.3, 'max_tokens' => 600]);
            } else {
                $sys = ai_base_rules() . "\nDịch câu hỏi sau sang tiếng Việt tự nhiên, dễ hiểu với học sinh. Dịch cả phần câu hỏi và từng phương án (giữ nguyên ký hiệu A, B, C…).\n"
                    . "Chỉ dịch, KHÔNG giải, KHÔNG cho biết đáp án đúng. Nếu có đoạn văn/bài đọc đi kèm thì không cần dịch đoạn văn.";
                $r = ai_call('translate', $sys, [['role' => 'user', 'text' => $brief]], ['temperature' => 0.2, 'max_tokens' => 1200]);
            }
            $text = $r['text'];
            ai_cache_put($key, $text);
        }
        json_out(['ok' => true, 'html' => ai_render($text)]);
    } catch (RuntimeException $ex) {
        json_out(['ok' => false, 'error' => $ex->getMessage()]);
    }
}

json_out(['ok' => false, 'error' => 'Yêu cầu không hợp lệ.'], 400);
