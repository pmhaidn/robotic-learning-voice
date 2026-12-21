<?php
/**
 * Dữ liệu dùng thử cho phiên bản 2: ngân hàng câu hỏi và bài kiểm tra trong các khóa học mẫu.
 * Chỉ chạy khi CSDL có tài khoản @demo.local và chưa có câu hỏi nào.
 */
declare(strict_types=1);

require_once ROOT . '/app/quiz.php';

function seed_demo_v2(): void
{
    $uid = fn(string $local) => (int)val('SELECT id FROM users WHERE email = ?', [$local . '@demo.local']);
    $sid = fn(string $n) => (int)val('SELECT id FROM subjects WHERE name = ?', [$n]) ?: null;
    $gid = fn(string $n) => (int)val('SELECT id FROM grades WHERE name = ?', [$n]) ?: null;

    // [loại, nội dung, phương án, đáp án, độ khó, giải thích]
    $bank = [
        'toan-can' => ['co.ha', 'Toán', 'Lớp 9', 'Căn bậc hai', [
            ['single', 'Căn bậc hai số học của 49 là:', ['7', '−7', '±7', '2401'], 0, 'easy', 'Căn bậc hai số học của a (a ≥ 0) là số không âm x với x² = a. Vì 7 ≥ 0 và 7² = 49 nên đáp án là 7.'],
            ['single', 'Giá trị của √((−3)²) bằng:', ['−3', '3', '9', '±3'], 1, 'easy', 'Áp dụng hằng đẳng thức √(A²) = |A|, ta có √((−3)²) = |−3| = 3.'],
            ['truefalse', 'Số −16 có căn bậc hai là −4.', null, 1, 'medium', 'Sai. Số âm không có căn bậc hai. Chỉ số 16 mới có hai căn bậc hai là 4 và −4.'],
            ['short', 'Tính √144 (chỉ ghi kết quả là một số).', null, ['12'], 'easy', 'Vì 12 ≥ 0 và 12² = 144 nên √144 = 12.'],
            ['multiple', 'Những số nào dưới đây có căn bậc hai số học là một số nguyên? (chọn tất cả đáp án đúng)', ['25', '50', '81', '0,4'], [0, 2], 'medium', '√25 = 5 và √81 = 9 là số nguyên; √50 = 5√2 và √0,4 không phải số nguyên.'],
            ['single', 'Biểu thức √(x − 2) có nghĩa khi:', ['x ≥ 2', 'x > 2', 'x ≤ 2', 'x ≠ 2'], 0, 'medium', '√A có nghĩa khi A ≥ 0, tức x − 2 ≥ 0 ⇔ x ≥ 2.'],
            ['short', 'Với x < 0, rút gọn biểu thức √(x²) + x. Kết quả bằng bao nhiêu?', null, ['0'], 'hard', 'Với x < 0 thì √(x²) = |x| = −x, nên √(x²) + x = −x + x = 0.'],
        ]],
        'toan-hpt' => ['co.ha', 'Toán', 'Lớp 9', 'Hệ phương trình', [
            ['single', 'Nghiệm của hệ phương trình x + y = 5 và x − y = 1 là:', ['(3; 2)', '(2; 3)', '(4; 1)', '(1; 4)'], 0, 'easy', 'Cộng từng vế: 2x = 6 ⇒ x = 3, suy ra y = 5 − 3 = 2. Nghiệm là (3; 2).'],
            ['single', 'Cặp số nào là một nghiệm của phương trình 2x + y = 7?', ['(2; 3)', '(3; 2)', '(1; 4)', '(0; 6)'], 0, 'easy', 'Thay (2; 3): 2·2 + 3 = 7. Các cặp còn lại cho kết quả 8, 6, 6.'],
            ['truefalse', 'Hệ phương trình x + y = 2 và 2x + 2y = 4 có vô số nghiệm.', null, 0, 'medium', 'Đúng. Phương trình thứ hai gấp đôi phương trình thứ nhất nên hai đường thẳng trùng nhau, hệ có vô số nghiệm.'],
            ['short', 'Giải hệ 2x + y = 7 và x − y = 2. Giá trị của x là bao nhiêu?', null, ['3'], 'medium', 'Cộng từng vế: 3x = 9 ⇒ x = 3, khi đó y = 1.'],
            ['single', 'Hệ phương trình x + 2y = 3 và x + 2y = 5:', ['Vô nghiệm', 'Có vô số nghiệm', 'Có nghiệm duy nhất', 'Có đúng hai nghiệm'], 0, 'medium', 'Cùng vế trái x + 2y nhưng vế phải khác nhau (3 ≠ 5), hai đường thẳng song song nên hệ vô nghiệm.'],
            ['multiple', 'Những phương pháp nào thường dùng để giải hệ hai phương trình bậc nhất hai ẩn?', ['Phương pháp thế', 'Phương pháp cộng đại số', 'Phương pháp quy nạp', 'Phương pháp phản chứng'], [0, 1], 'easy', 'Chương trình Toán 9 dùng hai phương pháp: thế và cộng đại số.'],
            ['short', 'Tổng của hai số là 25, hiệu của chúng là 7. Số lớn hơn là bao nhiêu?', null, ['16'], 'easy', 'Gọi hai số là x > y: x + y = 25, x − y = 7 ⇒ 2x = 32 ⇒ x = 16.'],
            ['single', 'Một mảnh vườn hình chữ nhật có chu vi 34 m, chiều dài hơn chiều rộng 7 m. Diện tích mảnh vườn là:', ['60 m²', '72 m²', '84 m²', '120 m²'], 0, 'hard', 'Dài + rộng = 17, dài − rộng = 7 ⇒ dài = 12 m, rộng = 5 m. Diện tích 12 · 5 = 60 m².'],
            ['single', 'Hệ mx + y = 1 và x + y = 2 có nghiệm duy nhất khi:', ['m ≠ 1', 'm = 1', 'm ≠ 0', 'm = 2'], 0, 'hard', 'Hệ có nghiệm duy nhất khi m/1 ≠ 1/1, tức m ≠ 1.'],
            ['short', '“Vừa gà vừa chó, bó lại cho tròn, ba mươi sáu con, một trăm chân chẵn.” Có bao nhiêu con chó?', null, ['14', '14 con'], 'hard', 'Gọi số gà x, số chó y: x + y = 36 và 2x + 4y = 100 ⇒ 2y = 28 ⇒ y = 14 con chó, x = 22 con gà.'],
        ]],
        'van-tn' => ['co.chau', 'Ngữ văn', 'Lớp 9', 'Truyện ngắn', [
            ['single', 'Tình huống truyện là gì?', ['Hoàn cảnh đặc biệt để nhân vật bộc lộ tính cách, tâm trạng', 'Phần mở đầu của câu chuyện', 'Lời kể của người kể chuyện', 'Nhan đề của tác phẩm'], 0, 'easy', 'Tình huống truyện là hoàn cảnh đặc biệt nhà văn tạo ra để nhân vật bộc lộ rõ nhất tính cách và tâm trạng.'],
            ['multiple', 'Những yếu tố nào là yếu tố quan trọng của truyện ngắn?', ['Cốt truyện', 'Nhân vật', 'Vần và nhịp', 'Tình huống truyện'], [0, 1, 3], 'medium', 'Vần và nhịp là đặc trưng của thơ; truyện ngắn có cốt truyện, nhân vật, tình huống, người kể chuyện.'],
            ['truefalse', 'Truyện ngắn thường có dung lượng ngắn, ít nhân vật và sự kiện.', null, 0, 'easy', 'Đúng. Đây là đặc điểm hình thức tiêu biểu của truyện ngắn.'],
            ['single', 'Theo hướng dẫn, phần thân đoạn của đoạn văn cảm nhận nhân vật nên phân tích:', ['2–3 chi tiết tiêu biểu', 'Đúng 1 chi tiết', 'Tất cả chi tiết trong truyện', 'Không cần chi tiết'], 0, 'medium', 'Chọn 2–3 chi tiết tiêu biểu giúp đoạn văn tập trung và có chiều sâu.'],
        ]],
        'anh-u1' => ['thay.long', 'Tiếng Anh', 'Lớp 9', 'Unit 1 · Local Community', [
            ['single', 'The word “artisan” means:', ['thợ thủ công', 'vùng ngoại ô', 'sản phẩm thủ công', 'người phục vụ cộng đồng'], 0, 'easy', 'artisan (n): a person who makes things by hand — thợ thủ công.'],
            ['single', 'The craft has been ___ down from generation to generation.', ['passed', 'set', 'turned', 'looked'], 0, 'easy', '“pass down” = truyền lại (cho thế hệ sau).'],
            ['short', 'Write the phrasal verb (2 words) meaning “thành lập”.', null, ['set up'], 'medium', '“set up” = thành lập, ví dụ: They set up a craft village.'],
            ['truefalse', '“suburb” nghĩa là vùng ngoại ô.', null, 0, 'easy', 'Đúng. suburb (n): vùng ngoại ô.'],
            ['single', 'She ___ the job offer because the salary was too low.', ['turned down', 'set up', 'looked around', 'passed down'], 0, 'medium', '“turn down” = từ chối (lời mời, đề nghị).'],
        ]],
        'tin-py' => ['thay.an', 'Tin học', 'Lớp 8', 'Python cơ bản', [
            ['single', 'Trong Python, giá trị 3.14 có kiểu dữ liệu nào?', ['float', 'int', 'str', 'bool'], 0, 'easy', 'Số có phần thập phân thuộc kiểu float (số thực).'],
            ['short', 'Lệnh range(1, 6) sinh ra bao nhiêu giá trị?', null, ['5'], 'medium', 'range(1, 6) gồm 1, 2, 3, 4, 5 — không lấy giá trị 6, nên có 5 giá trị.'],
            ['single', 'Từ khóa nào dùng để viết câu lệnh điều kiện?', ['if', 'for', 'print', 'def'], 0, 'easy', 'if dùng cho câu lệnh điều kiện; for dùng cho vòng lặp.'],
            ['truefalse', 'Sau lệnh ten = "An", biến ten có kiểu str.', null, 0, 'easy', 'Đúng. Giá trị đặt trong dấu nháy là chuỗi ký tự (str).'],
            ['multiple', 'Những kiểu dữ liệu nào là kiểu cơ bản trong Python?', ['int', 'float', 'str', 'loop'], [0, 1, 2], 'medium', 'loop không phải kiểu dữ liệu; int, float, str (và bool) là các kiểu cơ bản.'],
        ]],
        'tv-tl' => ['co.chau', 'Tiếng Việt', 'Lớp 4', 'Từ loại', [
            ['single', 'Từ nào dưới đây là danh từ?', ['quyển vở', 'chạy', 'đẹp', 'vui'], 0, 'easy', '“quyển vở” chỉ đồ vật nên là danh từ.'],
            ['multiple', 'Những từ nào là động từ?', ['đọc', 'viết', 'bàn', 'ghế'], [0, 1], 'easy', '“đọc”, “viết” chỉ hoạt động nên là động từ; “bàn”, “ghế” là danh từ.'],
            ['truefalse', '“mưa” là danh từ chỉ hiện tượng.', null, 0, 'easy', 'Đúng. Mưa, gió, sấm là các danh từ chỉ hiện tượng tự nhiên.'],
        ]],
    ];

    $qids = [];
    foreach ($bank as $key => [$owner, $subj, $grade, $topic, $items]) {
        foreach ($items as [$type, $content, $opts, $ans, $diff, $expl]) {
            $qids[$key][] = insert('questions', [
                'owner_id' => $uid($owner) ?: null, 'subject_id' => $sid($subj), 'grade_id' => $gid($grade), 'topic' => $topic,
                'difficulty' => $diff, 'type' => $type, 'content' => $content,
                'options' => $opts ? json_encode($opts, JSON_UNESCAPED_UNICODE) : null,
                'answer' => json_encode($ans, JSON_UNESCAPED_UNICODE), 'explanation' => $expl,
            ]);
        }
    }

    // [khóa học, chương, tiêu đề, bộ câu hỏi, đạt %, phút, số lượt, hiện đáp án, mô tả]
    $quizzes = [
        ['Toán 9 · Đại số', 'Chương 1 · Căn bậc hai', 'Luyện tập: Căn bậc hai', 'toan-can', 70, 0, 0, 'always',
            "Bài luyện tập 7 câu, làm không giới hạn thời gian.\n\nCần đạt **70%** để mở khóa Chương 2. Được làm lại nhiều lần."],
        ['Toán 9 · Đại số', 'Chương 2 · Hệ hai phương trình bậc nhất hai ẩn', 'Kiểm tra Chương 2: Hệ phương trình', 'toan-hpt', 60, 20, 3, 'after_pass',
            "Bài kiểm tra 10 câu trong **20 phút**, tối đa 3 lượt làm.\n\nĐáp án chi tiết sẽ hiện sau khi bạn đạt từ 60% trở lên."],
        ['Ngữ văn 9 · Truyện ngắn hiện đại', 'Bài 4 · Truyện ngắn', 'Trắc nghiệm: Đặc điểm truyện ngắn', 'van-tn', 75, 10, 0, 'always', "Củng cố kiến thức trước khi viết đoạn văn."],
        ['Tiếng Anh 9 · Unit 1–3', 'Unit 1 · Local Community', 'Quiz: Unit 1 Vocabulary & Grammar', 'anh-u1', 80, 0, 0, 'always', "Check your vocabulary and phrasal verbs before moving on to Unit 2."],
        ['Tin học 8 · Lập trình Python cơ bản', 'Chương 1 · Bắt đầu với Python', 'Kiểm tra nhanh: Python cơ bản', 'tin-py', 60, 10, 0, 'always', "5 câu hỏi về biến, kiểu dữ liệu, câu lệnh if và vòng lặp."],
        ['Tiếng Việt 4 · Luyện từ và câu', 'Chủ điểm 1 · Từ loại', 'Luyện tập: Danh từ và động từ', 'tv-tl', 70, 0, 0, 'always', "Ba câu hỏi nhỏ giúp em nhớ bài."],
    ];

    foreach ($quizzes as [$course, $chapter, $title, $key, $pass, $mins, $att, $show, $desc]) {
        $ch = row('SELECT ch.id, ch.course_id FROM chapters ch JOIN courses co ON co.id = ch.course_id WHERE co.title = ? AND ch.title = ?', [$course, $chapter]);
        if (!$ch) continue;
        $sort = (int)val('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM lessons WHERE chapter_id = ?', [$ch['id']]);
        $lid = insert('lessons', ['chapter_id' => $ch['id'], 'title' => $title, 'type' => 'quiz', 'content' => $desc, 'duration_min' => $mins ?: 10,
            'sort_order' => $sort, 'status' => 'published', 'created_at' => date('Y-m-d H:i:s', strtotime('-20 days'))]);
        insert('lesson_quiz', ['lesson_id' => $lid, 'pass_percent' => $pass, 'time_limit_min' => $mins, 'max_attempts' => $att,
            'shuffle_questions' => 1, 'shuffle_options' => 1, 'show_answers' => $show]);
        foreach ($qids[$key] as $i => $qid) insert('lesson_questions', ['lesson_id' => $lid, 'question_id' => $qid, 'sort_order' => $i + 1, 'points' => 1]);
        seed_quiz_history($lid, (int)$ch['course_id']);
    }
}

/**
 * Tạo lịch sử làm bài hợp lý: học sinh đã học qua bài phía sau thì đã đạt bài kiểm tra;
 * học sinh vừa học tới bài kiểm tra thì có thể đã làm một lượt chưa đạt.
 */
function seed_quiz_history(int $lessonId, int $courseId): void
{
    $students = array_map('intval', array_column(rows('SELECT DISTINCT cs.student_id FROM class_courses cc JOIN class_students cs ON cs.class_id = cc.class_id WHERE cc.course_id = ?', [$courseId]), 'student_id'));
    $qs = quiz_questions($lessonId);
    $set = quiz_settings($lessonId);
    foreach ($students as $sid) {
        $seq = course_sequence($courseId, $sid);
        $ids = array_map('intval', array_column($seq, 'id'));
        $pos = array_search($lessonId, $ids, true);
        $before = array_slice($seq, 0, (int)$pos);
        $after = array_slice($seq, (int)$pos + 1);
        $doneBefore = !array_filter($before, fn($x) => !$x['completed_at']);
        $doneAfter = $after && $after[0]['completed_at'];
        $courseDone = !$after && $doneBefore && $before;
        if ($doneAfter || ($courseDone && random_int(0, 1))) {
            $runs = random_int(0, 2) ? [true] : [false, true];
        } elseif ($doneBefore && $before && random_int(0, 2) === 0) {
            $runs = [false];
        } else {
            continue;
        }
        $daysAgo = random_int(2, 12);
        foreach ($runs as $n => $shouldPass) {
            $total = count($qs);
            $need = (int)ceil($total * $set['pass_percent'] / 100);
            $correct = $shouldPass ? random_int($need, $total) : random_int(max(0, $need - 3), max(0, $need - 1));
            $pick = array_keys($qs);
            shuffle($pick);
            $right = array_flip(array_slice($pick, 0, $correct));
            $layout = []; $answers = [];
            foreach ($qs as $i => $q) {
                $layout[] = ['q' => (int)$q['id'], 'o' => array_keys(q_options($q)), 'p' => 1.0];
                $answers[$q['id']] = isset($right[$i]) ? seed_correct_answer($q) : seed_wrong_answer($q);
            }
            $start = strtotime('-' . ($daysAgo - $n) . ' days -' . random_int(1, 8) . ' hours');
            $used = random_int(3, max(4, ((int)$set['time_limit_min'] ?: 12) - 1)) * 60 + random_int(0, 59);
            $aid = insert('quiz_attempts', ['lesson_id' => $lessonId, 'user_id' => $sid, 'layout' => json_encode($layout), 'answers' => json_encode($answers, JSON_UNESCAPED_UNICODE),
                'started_at' => date('Y-m-d H:i:s', $start),
                'deadline_at' => $set['time_limit_min'] ? date('Y-m-d H:i:s', $start + (int)$set['time_limit_min'] * 60) : null]);
            $att = row('SELECT * FROM quiz_attempts WHERE id = ?', [$aid]);
            $att = submit_attempt($att);
            q('UPDATE quiz_attempts SET submitted_at = ? WHERE id = ?', [date('Y-m-d H:i:s', $start + $used), $aid]);
            if ($att['passed']) q('UPDATE lesson_progress SET completed_at = ?, last_view_at = ? WHERE user_id = ? AND lesson_id = ?', [date('Y-m-d H:i:s', $start + $used), date('Y-m-d H:i:s', $start + $used), $sid, $lessonId]);
        }
    }
}

function seed_correct_answer(array $q)
{
    $a = q_answer($q);
    return $q['type'] === 'short' ? (string)$a[0] : $a;
}

function seed_wrong_answer(array $q)
{
    $a = q_answer($q);
    switch ($q['type']) {
        case 'single': return ((int)$a + 1) % max(2, count(q_options($q)));
        case 'truefalse': return 1 - (int)$a;
        case 'multiple': return array_slice((array)$a, 0, 1) === (array)$a ? [((int)$a[0] + 1) % 4] : array_slice((array)$a, 0, 1);
        default: return '';
    }
}
