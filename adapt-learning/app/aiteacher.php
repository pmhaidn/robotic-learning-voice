<?php
/**
 * Giáo viên AI: tự soạn khóa học theo chương trình GDPT 2018 (khung → bài giảng → kịch bản dạy → bài kiểm tra),
 * giáo viên duyệt trước khi học sinh thấy; dạy học sinh từng bước, có câu hỏi kiểm tra và giảng lại khi sai.
 */
declare(strict_types=1);

function aic_series(): array
{
    return ['' => 'Chương trình GDPT 2018 (chung)', 'kntt' => 'Kết nối tri thức với cuộc sống', 'ctst' => 'Chân trời sáng tạo', 'cd' => 'Cánh diều'];
}

function aic_scopes(): array
{
    return ['year' => 'Cả năm học', 'hk1' => 'Học kỳ I', 'hk2' => 'Học kỳ II', 'topic' => 'Một chủ đề / chuyên đề'];
}

function aic_plan(array $co): array
{
    return json_decode((string)($co['ai_plan'] ?? ''), true) ?: [];
}

function aic_save_plan(int $courseId, array $plan): void
{
    q('UPDATE courses SET ai_plan = ? WHERE id = ?', [json_encode($plan, JSON_UNESCAPED_UNICODE), $courseId]);
}

function aic_enqueue(string $kind, ?int $courseId, ?int $lessonId, ?int $by): int
{
    q("DELETE FROM ai_jobs WHERE kind = ? AND course_id <=> ? AND lesson_id <=> ? AND status IN ('pending','error')", [$kind, $courseId, $lessonId]);
    return insert('ai_jobs', ['kind' => $kind, 'course_id' => $courseId, 'lesson_id' => $lessonId, 'created_by' => $by]);
}

/** Mô tả bối cảnh môn / khối / bộ sách cho lời nhắc */
function aic_context(array $co): string
{
    $plan = aic_plan($co);
    $subject = (string)val('SELECT name FROM subjects WHERE id = ?', [$co['subject_id']]);
    $grade = (string)val('SELECT name FROM grades WHERE id = ?', [$co['grade_id']]);
    $series = aic_series()[$plan['series'] ?? ''] ?? '';
    return "Môn: $subject · Khối: $grade · Chương trình Giáo dục phổ thông 2018" . (!empty($plan['series']) ? " · Bộ sách: $series" : '')
        . (!empty($plan['level']) && $plan['level'] === 'nang_cao' ? ' · Mức độ: nâng cao / bồi dưỡng học sinh giỏi' : ' · Mức độ: chuẩn kiến thức kỹ năng, phù hợp đa số học sinh');
}

/** Lấy 1 việc đang chờ và xử lý (gọi AI). Trả về việc đã xử lý hoặc null nếu hết việc. */
function aic_work(?int $courseId = null): ?array
{
    // Việc bị treo quá 4 phút (trình duyệt đóng giữa chừng) được làm lại
    q("UPDATE ai_jobs SET status = 'pending' WHERE status = 'running' AND updated_at < NOW() - INTERVAL 4 MINUTE AND attempts < 3");
    $job = row("SELECT * FROM ai_jobs WHERE status = 'pending'" . ($courseId ? ' AND course_id = ' . (int)$courseId : '') . ' ORDER BY id LIMIT 1');
    if (!$job) return null;
    if (!q("UPDATE ai_jobs SET status = 'running', attempts = attempts + 1 WHERE id = ? AND status = 'pending'", [$job['id']])->rowCount()) return $job;
    @set_time_limit(240);
    try {
        $by = $job['created_by'] ? row('SELECT * FROM users WHERE id = ?', [$job['created_by']]) : null;
        match ($job['kind']) {
            'outline' => aic_job_outline((int)$job['course_id'], $by),
            'lesson' => aic_job_lesson((int)$job['lesson_id'], $by),
            'quiz' => aic_job_quiz((int)$job['lesson_id'], $by),
            'script' => aic_job_script((int)$job['lesson_id'], $by),
            default => null,
        };
        q("UPDATE ai_jobs SET status = 'done', error = NULL WHERE id = ?", [$job['id']]);
    } catch (Throwable $e) {
        if (!($e instanceof RuntimeException)) log_error($e);
        $retry = (int)$job['attempts'] + 1 < 3 && !str_contains($e->getMessage(), 'chưa được cấu hình');
        q('UPDATE ai_jobs SET status = ?, error = ? WHERE id = ?', [$retry ? 'pending' : 'error', mb_substr($e->getMessage(), 0, 250), $job['id']]);
    }
    if ($job['course_id']) aic_refresh_status((int)$job['course_id']);
    return row('SELECT * FROM ai_jobs WHERE id = ?', [$job['id']]);
}

/** Cập nhật trạng thái khóa học theo các việc AI */
function aic_refresh_status(int $courseId): void
{
    $co = row('SELECT ai_status FROM courses WHERE id = ?', [$courseId]);
    if (!$co || !in_array($co['ai_status'], ['generating', 'review'], true)) return;
    $left = (int)val("SELECT COUNT(*) FROM ai_jobs WHERE course_id = ? AND status IN ('pending','running')", [$courseId]);
    if ($left) return;
    $pending = (int)val("SELECT COUNT(*) FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = ? AND l.ai_review = 'pending'", [$courseId]);
    q('UPDATE courses SET ai_status = ? WHERE id = ?', [$pending ? 'review' : 'done', $courseId]);
}

/* ---------------- 1. Khung khóa học ---------------- */
function aic_job_outline(int $courseId, ?array $by): void
{
    $co = row('SELECT * FROM courses WHERE id = ?', [$courseId]);
    $plan = aic_plan($co);
    $scope = aic_scopes()[$plan['scope'] ?? 'year'] ?? 'Cả năm học';
    $n = max(2, min(8, (int)($plan['per_chapter'] ?? 4)));
    $sys = ai_base_rules() . "\nBạn là chuyên gia chương trình và giáo viên cốt cán. Hãy lập KHUNG KHÓA HỌC trực tuyến bám sát chương trình GDPT 2018"
        . (!empty($plan['series']) ? ' và đúng thứ tự chương, tên bài của bộ sách đã nêu' : '') . ".\n"
        . "Yêu cầu: tên chương, tên bài đúng như sách giáo khoa (nếu không chắc chắn tên chính xác thì đặt tên theo đúng nội dung chương trình, không bịa); mỗi bài có mục tiêu ngắn (1–2 câu, động từ đo được: nêu được, giải được, vận dụng được…).\n"
        . "Mỗi chương khoảng $n bài (có thể ít hơn nếu chương trình ít bài). Không thêm bài ôn tập hay kiểm tra (hệ thống tự thêm).\n"
        . 'Trả về JSON: {"title":"tên khóa học","description":"giới thiệu 2-3 câu","chapters":[{"title":"Chương I. ...","lessons":[{"title":"Bài 1. ...","objectives":"..."}]}]}';
    $prompt = aic_context($co) . "\nPhạm vi: $scope" . (!empty($plan['topic']) ? ' — ' . $plan['topic'] : '') . (!empty($plan['note']) ? "\nYêu cầu thêm của giáo viên: " . $plan['note'] : '');
    $r = ai_call('course_outline', $sys, [['role' => 'user', 'text' => $prompt]], ['json' => true, 'temperature' => 0.3, 'max_tokens' => 8192, 'no_quota' => true, 'user' => $by, 'timeout' => 150]);
    $j = ai_json($r['text']);
    $chapters = [];
    foreach ((array)($j['chapters'] ?? []) as $ch) {
        $ls = [];
        foreach ((array)($ch['lessons'] ?? []) as $l) if (trim((string)($l['title'] ?? '')) !== '') $ls[] = ['title' => mb_substr(trim((string)$l['title']), 0, 160), 'objectives' => mb_substr(trim((string)($l['objectives'] ?? '')), 0, 600)];
        if ($ls && trim((string)($ch['title'] ?? '')) !== '') $chapters[] = ['title' => mb_substr(trim((string)$ch['title']), 0, 160), 'lessons' => array_slice($ls, 0, 12)];
    }
    if (!$chapters) throw new RuntimeException('AI chưa lập được khung khóa học, đang thử lại.');
    $plan['outline'] = ['title' => mb_substr(trim((string)($j['title'] ?? '')), 0, 160), 'description' => trim((string)($j['description'] ?? '')), 'chapters' => array_slice($chapters, 0, 16)];
    aic_save_plan($courseId, $plan);
    if (!empty($plan['outline']['title']) && str_starts_with($co['title'], 'Khóa học AI')) q('UPDATE courses SET title = ? WHERE id = ?', [$plan['outline']['title'], $courseId]);
    if (!empty($plan['outline']['description'])) q('UPDATE courses SET description = ? WHERE id = ? AND (description IS NULL OR description = \'\')', [$plan['outline']['description'], $courseId]);
    q("UPDATE courses SET ai_status = 'review_outline' WHERE id = ?", [$courseId]);
}

/** Tạo chương / bài từ khung đã duyệt, xếp hàng việc soạn từng bài */
function aic_build_from_outline(int $courseId, array $outline, bool $withQuiz, int $by): int
{
    $n = 0;
    $chOrder = (int)val('SELECT COALESCE(MAX(sort_order), 0) FROM chapters WHERE course_id = ?', [$courseId]);
    foreach ($outline['chapters'] as $ch) {
        $cid = insert('chapters', ['course_id' => $courseId, 'title' => $ch['title'], 'sort_order' => ++$chOrder]);
        foreach ($ch['lessons'] as $i => $l) {
            $lid = insert('lessons', ['chapter_id' => $cid, 'title' => $l['title'], 'type' => 'text', 'content' => '', 'status' => 'draft', 'ai_review' => 'pending', 'ai_objectives' => $l['objectives'] ?: null, 'sort_order' => $i + 1]);
            aic_enqueue('lesson', $courseId, $lid, $by);
            $n++;
        }
        if ($withQuiz) {
            $qid = insert('lessons', ['chapter_id' => $cid, 'title' => 'Kiểm tra: ' . preg_replace('/^Chương\s+[IVXLC\d]+[.:]?\s*/u', '', $ch['title']), 'type' => 'quiz', 'content' => 'Bài kiểm tra cuối chương, làm đạt yêu cầu để học tiếp chương sau.', 'status' => 'draft', 'ai_review' => 'pending', 'sort_order' => count($ch['lessons']) + 1]);
            insert('lesson_quiz', ['lesson_id' => $qid, 'pass_percent' => 60, 'time_limit_min' => 20, 'max_attempts' => 0, 'shuffle_questions' => 1, 'shuffle_options' => 1, 'show_answers' => 'always']);
            aic_enqueue('quiz', $courseId, $qid, $by);
            $n++;
        }
    }
    q("UPDATE courses SET ai_status = 'generating' WHERE id = ?", [$courseId]);
    return $n;
}

/* ---------------- 2. Bài giảng + kịch bản dạy ---------------- */
function aic_lesson_ctx(int $lessonId): array
{
    $l = row('SELECT l.*, ch.title chapter_title, ch.course_id FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE l.id = ?', [$lessonId]);
    if (!$l) throw new RuntimeException('Bài học không còn tồn tại.');
    $co = row('SELECT * FROM courses WHERE id = ?', [$l['course_id']]);
    return [$l, $co];
}

function aic_script_rules(): string
{
    return "KỊCH BẢN DẠY (script) để thầy AI dạy 1–1 cho học sinh, gồm 4–6 bước, mỗi bước dạy MỘT ý nhỏ:\n"
        . "- explain: lời giảng 60–150 chữ, xưng \"thầy\" gọi \"em\", có ví dụ cụ thể, công thức LaTeX trong \$…\$.\n"
        . "- check: 1 câu hỏi kiểm tra ngay ý vừa giảng. type là \"single\" (options 3–4 phương án, answer là chỉ số 0-3) hoặc \"short\" (answer là mảng các cách viết đúng, ví dụ [\"5\",\"x=5\"]). Có \"hint\" (gợi ý khi sai lần đầu) và \"why\" (giải thích đáp án).\n"
        . "- Các bước đi từ dễ đến khó, bước cuối là bài vận dụng.\n"
        . '"script":{"goal":"mục tiêu bài 1 câu","steps":[{"title":"...","explain":"...","check":{"type":"single","question":"...","options":["..."],"answer":0,"hint":"...","why":"..."}}],"summary":"tóm tắt 3-4 gạch đầu dòng"}';
}

function aic_job_lesson(int $lessonId, ?array $by): void
{
    [$l, $co] = aic_lesson_ctx($lessonId);
    $sys = ai_base_rules() . "\nBạn là giáo viên giỏi, soạn BÀI GIẢNG TRỰC TUYẾN cho học sinh tự học, đúng chuẩn kiến thức chương trình GDPT 2018.\n"
        . "NỘI DUNG BÀI (content, Markdown): 500–900 chữ, gồm các phần ## Mục tiêu, ## Kiến thức trọng tâm (định nghĩa, tính chất, công thức đóng khung bằng **đậm**), ## Ví dụ minh họa (2–3 ví dụ có lời giải từng bước), ## Ghi nhớ, ## Luyện tập (2–3 bài tự luyện kèm đáp số). "
        . "Dùng gạch đầu dòng \"- \", in đậm **…**, công thức LaTeX trong \$…\$, có thể chèn [[graph f=…; x=a:b]] khi bài có đồ thị. Không dùng bảng HTML.\n"
        . aic_script_rules() . "\n"
        . 'Trả về JSON: {"content":"...","minutes":15,"script":{...}}. Trong JSON nhân đôi dấu \\ của LaTeX.';
    $prompt = aic_context($co) . "\nChương: " . $l['chapter_title'] . "\nBài: " . $l['title'] . ($l['ai_objectives'] ? "\nMục tiêu: " . $l['ai_objectives'] : '')
        . ((aic_plan($co)['note'] ?? '') !== '' ? "\nYêu cầu thêm của giáo viên: " . aic_plan($co)['note'] : '');
    $r = ai_call('course_lesson', $sys, [['role' => 'user', 'text' => $prompt]], ['json' => true, 'temperature' => 0.5, 'max_tokens' => 8192, 'no_quota' => true, 'user' => $by, 'timeout' => 170]);
    $j = ai_json($r['text']);
    $content = trim((string)($j['content'] ?? ''));
    if (mb_strlen($content) < 200) throw new RuntimeException('Bài giảng AI soạn quá ngắn, đang soạn lại.');
    $script = aic_clean_script((array)($j['script'] ?? []));
    update('lessons', ['content' => $content, 'duration_min' => max(5, min(60, (int)($j['minutes'] ?? 15))), 'ai_script' => $script ? json_encode($script, JSON_UNESCAPED_UNICODE) : null, 'ai_review' => 'pending'], 'id = ?', [$lessonId]);
}

/** Tạo kịch bản dạy cho bài giảng có sẵn (giáo viên tự soạn nội dung) */
function aic_job_script(int $lessonId, ?array $by): void
{
    [$l, $co] = aic_lesson_ctx($lessonId);
    $text = trim(strip_tags((string)$l['content']));
    if (mb_strlen($text) < 80) throw new RuntimeException('Bài chưa có nội dung chữ đủ dài để AI soạn kịch bản dạy. Hãy viết nội dung bài (loại "Bài đọc") trước.');
    $sys = ai_base_rules() . "\nDựa trên NỘI DUNG BÀI của giáo viên, hãy soạn " . aic_script_rules() . "\nChỉ dùng kiến thức trong bài. Trả về JSON: {\"script\":{...}}.";
    $r = ai_call('course_lesson', $sys, [['role' => 'user', 'text' => aic_context($co) . "\nBài: " . $l['title'] . "\n\nNỘI DUNG BÀI:\n" . mb_substr($text, 0, 12000)]], ['json' => true, 'temperature' => 0.4, 'max_tokens' => 6000, 'no_quota' => true, 'user' => $by, 'timeout' => 150]);
    $script = aic_clean_script((array)(ai_json($r['text'])['script'] ?? []));
    if (!$script) throw new RuntimeException('AI chưa tạo được kịch bản dạy, đang thử lại.');
    update('lessons', ['ai_script' => json_encode($script, JSON_UNESCAPED_UNICODE), 'ai_review' => 'pending'], 'id = ?', [$lessonId]);
}

/** Chuẩn hóa kịch bản AI trả về; bỏ bước / câu hỏi không hợp lệ */
function aic_clean_script(array $s): ?array
{
    $steps = [];
    foreach ((array)($s['steps'] ?? []) as $st) {
        $explain = trim((string)($st['explain'] ?? ''));
        if ($explain === '') continue;
        $c = aic_clean_check((array)($st['check'] ?? []));
        $steps[] = ['title' => mb_substr(trim((string)($st['title'] ?? '')) ?: 'Bước ' . (count($steps) + 1), 0, 120), 'explain' => mb_substr($explain, 0, 3000), 'check' => $c];
    }
    if (count($steps) < 2) return null;
    $sum = $s['summary'] ?? '';
    if (is_array($sum)) $sum = '- ' . implode("\n- ", array_map('strval', $sum));
    return ['goal' => mb_substr(trim((string)($s['goal'] ?? '')), 0, 400), 'steps' => array_slice($steps, 0, 8), 'summary' => mb_substr(trim((string)$sum), 0, 1500)];
}

function aic_clean_check(array $c): ?array
{
    $q = trim((string)($c['question'] ?? ''));
    if ($q === '') return null;
    $type = ($c['type'] ?? '') === 'short' ? 'short' : 'single';
    $out = ['type' => $type, 'question' => mb_substr($q, 0, 1000), 'hint' => mb_substr(trim((string)($c['hint'] ?? '')), 0, 600), 'why' => mb_substr(trim((string)($c['why'] ?? '')), 0, 1200)];
    if ($type === 'single') {
        $opts = array_values(array_filter(array_map(fn($o) => trim(preg_replace('/^[A-D][.)]\s+/u', '', (string)$o)), (array)($c['options'] ?? [])), fn($o) => $o !== ''));
        if (count($opts) < 2) return null;
        $a = $c['answer'] ?? 0;
        $idx = is_string($a) && preg_match('/^[A-Da-d]$/', trim($a)) ? ord(strtoupper(trim($a))) - 65 : (int)$a;
        if ($idx < 0 || $idx >= count($opts)) return null;
        $out['options'] = array_slice($opts, 0, 5);
        $out['answer'] = $idx;
    } else {
        $acc = array_values(array_filter(array_map(fn($x) => trim((string)$x), (array)($c['answer'] ?? [])), fn($x) => $x !== ''));
        if (!$acc) return null;
        $out['answer'] = array_slice($acc, 0, 6);
    }
    return $out;
}

/* ---------------- 3. Bài kiểm tra cuối chương ---------------- */
function aic_job_quiz(int $lessonId, ?array $by): void
{
    [$l, $co] = aic_lesson_ctx($lessonId);
    $titles = array_column(rows("SELECT title, content FROM lessons WHERE chapter_id = ? AND type <> 'quiz' ORDER BY sort_order", [$l['chapter_id']]), 'title');
    $sys = ai_base_rules() . "\nBạn là giáo viên ra đề kiểm tra cuối chương, chính xác tuyệt đối về kiến thức.\n"
        . "Ra 10 câu: 6 câu \"single\" (4 phương án, answer là chỉ số 0-3), 2 câu \"truefalse\" (answer true/false), 2 câu \"short\" (answer là mảng cách viết đúng). Độ khó: 4 dễ, 4 vừa, 2 khó. Mỗi câu có explanation ngắn, topic là tên bài.\n"
        . "Phương án nhiễu là lỗi sai học sinh hay mắc; đáp án đúng phân bố đều; không đánh số câu.\n"
        . 'Trả về JSON: {"questions":[{"type":"...","content":"...","options":["..."],"answer":...,"difficulty":"easy|medium|hard","level":"nb|th|vd|vdc","topic":"...","hint":"...","explanation":"..."}]}';
    $r = ai_call('course_quiz', $sys, [['role' => 'user', 'text' => aic_context($co) . "\nChương: " . $l['chapter_title'] . "\nCác bài trong chương:\n- " . implode("\n- ", $titles)]], ['json' => true, 'temperature' => 0.6, 'max_tokens' => 8192, 'no_quota' => true, 'user' => $by, 'timeout' => 150]);
    $j = ai_json($r['text']);
    $def = ['subject_id' => $co['subject_id'] ? (int)$co['subject_id'] : null, 'grade_id' => $co['grade_id'] ? (int)$co['grade_id'] : null, 'topic' => mb_substr($l['chapter_title'], 0, 120)];
    $ids = [];
    foreach ((array)($j['questions'] ?? []) as $x) {
        if (!is_array($x)) continue;
        $d = ai_to_question($x, $def);
        if ($d) $ids[] = insert('questions', $d + ['owner_id' => $co['teacher_id'] ?: ($by['id'] ?? null)]);
    }
    if (count($ids) < 4) { foreach ($ids as $qid) q('DELETE FROM questions WHERE id = ?', [$qid]); throw new RuntimeException('AI ra đề chưa đạt, đang thử lại.'); }
    q('DELETE FROM lesson_questions WHERE lesson_id = ?', [$lessonId]);
    foreach ($ids as $i => $qid) insert('lesson_questions', ['lesson_id' => $lessonId, 'question_id' => $qid, 'points' => 1, 'sort_order' => $i + 1]);
    q("UPDATE lessons SET ai_review = 'pending' WHERE id = ?", [$lessonId]);
}

/* ---------------- Dạy từng bước ---------------- */
function aic_script(array $l): ?array
{
    $s = json_decode((string)($l['ai_script'] ?? ''), true);
    return is_array($s) && !empty($s['steps']) ? $s : null;
}

/** Học sinh học cùng thầy AI được khi bài có kịch bản đã duyệt */
function aic_can_teach(array $l): bool
{
    return $l['status'] === 'published' && $l['ai_review'] !== 'pending' && aic_script($l) !== null;
}

/** Chấm câu trả lời của một câu hỏi kiểm tra trong kịch bản */
function aic_check_answer(array $c, $given): bool
{
    if ($c['type'] === 'single') return $given !== null && $given !== '' && (int)$given === (int)$c['answer'];
    $g = normalize_short((string)$given);
    if ($g === '') return false;
    foreach ((array)$c['answer'] as $a) {
        $n = normalize_short((string)$a);
        if ($g === $n || (is_numeric($g) && is_numeric($n) && abs((float)$g - (float)$n) < 1e-9)) return true;
        if (normalize_short(preg_replace('/^[a-z]\s*=\s*/u', '', $g)) === normalize_short(preg_replace('/^[a-z]\s*=\s*/u', '', $n))) return true;
    }
    return false;
}

/** AI giảng lại theo cách khác và ra một câu hỏi tương tự (khi học sinh trả lời sai) */
function aic_reteach(array $l, array $step, array $check, $given, array $u): array
{
    $ans = $check['type'] === 'single' ? ($check['options'][(int)$check['answer']] ?? '') : implode(' hoặc ', (array)$check['answer']);
    $gv = $check['type'] === 'single' ? ($check['options'][(int)$given] ?? '(bỏ trống)') : (string)$given;
    $sys = ai_base_rules() . "\nBạn là thầy giáo kiên nhẫn đang dạy kèm 1–1. Học sinh vừa trả lời SAI câu kiểm tra. Hãy:\n"
        . "1) Chỉ ra nhẹ nhàng chỗ em có thể đã hiểu nhầm (dựa vào đáp án em chọn).\n2) Giảng lại ý này theo CÁCH KHÁC, đơn giản hơn, có ví dụ mới (80–150 chữ). KHÔNG nói đáp án của câu cũ.\n"
        . "3) Ra MỘT câu hỏi mới tương tự (cùng dạng, số liệu khác) để kiểm tra lại.\n"
        . 'Trả về JSON: {"reteach":"...","check":{"type":"single|short","question":"...","options":["..."],"answer":0 hoặc ["..."],"hint":"...","why":"..."}}';
    $prompt = "Bài: " . $l['title'] . "\nÝ đang dạy: " . $step['title'] . "\nLời giảng ban đầu: " . $step['explain'] . "\nCâu hỏi: " . $check['question']
        . ($check['type'] === 'single' ? "\nCác phương án: " . implode(' | ', $check['options']) : '') . "\nĐáp án đúng: $ans\nEm trả lời: $gv";
    $r = ai_call('teach', $sys, [['role' => 'user', 'text' => $prompt]], ['json' => true, 'temperature' => 0.6, 'max_tokens' => 2500, 'user' => $u, 'timeout' => 60]);
    $j = ai_json($r['text']);
    return ['reteach' => trim((string)($j['reteach'] ?? '')), 'check' => aic_clean_check((array)($j['check'] ?? []))];
}

/** Thầy AI trả lời câu hỏi tự do của học sinh trong lúc học (bám nội dung bài) */
function aic_ask(array $l, array $step, string $question, array $u): string
{
    $sys = ai_base_rules() . "\nBạn là thầy giáo dạy kèm, đang dạy bài \"" . $l['title'] . "\". Trả lời câu hỏi của học sinh ngắn gọn (tối đa 150 chữ), dễ hiểu, có ví dụ nếu cần. "
        . 'Nếu câu hỏi không liên quan việc học, nhẹ nhàng hướng em quay lại bài. Không làm hộ bài kiểm tra.';
    $r = ai_call('teach', $sys, [['role' => 'user', 'text' => 'Ý đang học: ' . $step['title'] . "\n" . $step['explain'] . "\n\nEm hỏi: " . mb_substr($question, 0, 600)]], ['temperature' => 0.5, 'max_tokens' => 1200, 'user' => $u, 'timeout' => 45]);
    return $r['text'];
}

/** Thống kê học cùng AI của một bài cho giáo viên */
function aic_lesson_stats(int $lessonId): array
{
    $steps = [];
    foreach (rows('SELECT step, SUM(correct) ok, COUNT(*) n, SUM(alt = 0 AND correct = 0) first_wrong FROM ai_step_log WHERE lesson_id = ? GROUP BY step ORDER BY step', [$lessonId]) as $r) $steps[(int)$r['step']] = $r;
    $sess = row("SELECT COUNT(*) n, SUM(state = 'done') done FROM ai_tutor_sessions WHERE lesson_id = ?", [$lessonId]);
    return ['steps' => $steps, 'learners' => (int)$sess['n'], 'done' => (int)$sess['done']];
}

/** Một dòng trong cuộc học cùng thầy AI */
function aic_item_html(array $it): string
{
    $w = $it['w'] ?? 'ai';
    if ($w === 'me') return '<div class="tl-msg me"><div class="tl-bubble">' . $it['h'] . '</div></div>';
    return '<div class="tl-msg ai k-' . e($it['k'] ?? '') . '"><span class="ai-orb sm">' . icon('sparkle') . '</span><div class="tl-bubble">' . $it['h'] . '</div></div>';
}

/** Bài chưa học tiếp theo trong một khóa */
function next_lesson_for_course(int $courseId, int $uid): ?int
{
    $nx = course_path($courseId, $uid)['next'] ?? null;
    return $nx ? (int)$nx['id'] : null;
}
