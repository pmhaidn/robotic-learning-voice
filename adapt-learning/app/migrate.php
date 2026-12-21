<?php
/**
 * Tự nâng cấp cơ sở dữ liệu khi có phiên bản mới.
 * Mỗi bước chỉ chạy một lần, ghi lại phiên bản trong bảng settings (khóa db_version).
 */
declare(strict_types=1);

const DB_VERSION = 35;

function column_exists(string $table, string $col): bool
{
    return (bool)val('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$table, $col]);
}

function run_migrations(): void
{
    $current = (int)(val("SELECT svalue FROM settings WHERE skey = 'db_version'") ?? 1);
    if ($current >= DB_VERSION) return;

    $lock = ROOT . '/storage/migrate.lock';
    $fh = @fopen($lock, 'c');
    if ($fh && !flock($fh, LOCK_EX | LOCK_NB)) return; // một tiến trình khác đang nâng cấp

    try {
        // Đổi cấu trúc bảng trước, nạp dữ liệu mẫu sau (dữ liệu mẫu dùng cột của mọi phiên bản)
        if ($current < 2) migrate_v2();
        if ($current < 3) migrate_v3();
        if ($current < 5) migrate_v5();
        if ($current < 6) migrate_v6();
        if ($current < 7) migrate_v7();
        if ($current < 8) migrate_v8();
        if ($current < 9) migrate_v9();
        if ($current < 10) migrate_v10();
        if ($current < 11) migrate_v11();
        if ($current < 12) migrate_v12();
        if ($current < 13) migrate_v13();
        if ($current < 14) migrate_v14();
        if ($current < 15) migrate_v15();
        if ($current < 16) migrate_v16();
        if ($current < 17 && !column_exists('users', 'avatar_url')) db()->exec('ALTER TABLE users ADD avatar_url VARCHAR(255) NULL AFTER avatar_color');
        if ($current < 18) migrate_v18();
        if ($current < 19) migrate_v19();
        if ($current < 20) migrate_v20();
        if ($current < 21) migrate_v21();
        if ($current < 22) migrate_v22();
        if ($current < 23) migrate_v23();
        if ($current < 24) migrate_v24();
        if ($current < 25) migrate_v25();
        if ($current < 26) migrate_v26();
        if ($current < 27) migrate_v27();
        if ($current < 28) migrate_v28();
        if ($current < 29) migrate_v29();
        if ($current < 30 && !column_exists('assignments', 'auto_gen')) db()->exec('ALTER TABLE assignments ADD auto_gen TINYINT(1) NOT NULL DEFAULT 0 AFTER status');
        if ($current < 31) migrate_v31();
        if ($current < 32) migrate_v32();
        if ($current < 33) migrate_v33();
        if ($current < 34) migrate_v34();
        if ($current < 35) migrate_v35();
        $demo = (int)val("SELECT COUNT(*) FROM users WHERE email LIKE '%@demo.edtech.vn'") > 0;
        if ($demo && $current < 2 && !(int)val('SELECT COUNT(*) FROM questions')) {
            require_once ROOT . '/database/seed_v2.php';
            seed_demo_v2();
        }
        if ($demo && $current < 3) seed_demo_v3();
        if ($demo && $current < 4) seed_demo_v4();
        if ($demo && $current < 5) seed_demo_v5();
        if ($demo && $current < 7) seed_demo_v7();
        if ($demo && $current < 8) seed_demo_v8();
        if ($demo && $current < 9) seed_demo_v9();
        if ($demo && $current < 10) seed_demo_v10();
        if ($demo && $current < 12) seed_demo_v12();
        q("INSERT INTO settings (skey, svalue) VALUES ('db_version', ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)", [(string)DB_VERSION]);
    } finally {
        if ($fh) { flock($fh, LOCK_UN); fclose($fh); }
    }
}

/** Phiên bản 2: ngân hàng câu hỏi, bài kiểm tra chấm tự động, tiến độ tự động, học tuần tự */
function migrate_v2(): void
{
    $db = db();
    $db->exec("ALTER TABLE lessons MODIFY type ENUM('video','slide','document','text','quiz') NOT NULL DEFAULT 'text'");
    if (!column_exists('lessons', 'media_seconds')) $db->exec('ALTER TABLE lessons ADD media_seconds INT NOT NULL DEFAULT 0 AFTER duration_min');
    if (!column_exists('courses', 'sequential')) $db->exec('ALTER TABLE courses ADD sequential TINYINT(1) NOT NULL DEFAULT 1 AFTER status');
    if (!column_exists('lesson_progress', 'percent')) {
        $db->exec('ALTER TABLE lesson_progress ADD percent TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER lesson_id, ADD seconds INT UNSIGNED NOT NULL DEFAULT 0 AFTER percent');
        $db->exec('UPDATE lesson_progress SET percent = 100 WHERE completed_at IS NOT NULL');
    }

    $db->exec("CREATE TABLE IF NOT EXISTS questions (
        id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        owner_id    INT UNSIGNED NULL,
        subject_id  INT UNSIGNED NULL,
        grade_id    INT UNSIGNED NULL,
        topic       VARCHAR(120) NULL,
        difficulty  ENUM('easy','medium','hard') NOT NULL DEFAULT 'medium',
        type        ENUM('single','multiple','truefalse','short') NOT NULL DEFAULT 'single',
        content     TEXT NOT NULL,
        options     TEXT NULL,
        answer      TEXT NOT NULL,
        explanation TEXT NULL,
        created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_q_filter (subject_id, grade_id, difficulty),
        KEY idx_q_owner (owner_id),
        CONSTRAINT fk_q_owner   FOREIGN KEY (owner_id)   REFERENCES users(id)    ON DELETE SET NULL,
        CONSTRAINT fk_q_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE SET NULL,
        CONSTRAINT fk_q_grade   FOREIGN KEY (grade_id)   REFERENCES grades(id)   ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS lesson_quiz (
        lesson_id       INT UNSIGNED NOT NULL PRIMARY KEY,
        pass_percent    TINYINT UNSIGNED NOT NULL DEFAULT 70,
        time_limit_min  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        max_attempts    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        shuffle_questions TINYINT(1) NOT NULL DEFAULT 1,
        shuffle_options TINYINT(1) NOT NULL DEFAULT 1,
        show_answers    ENUM('always','after_pass','never') NOT NULL DEFAULT 'always',
        CONSTRAINT fk_lq_lesson FOREIGN KEY (lesson_id) REFERENCES lessons(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS lesson_questions (
        lesson_id   INT UNSIGNED NOT NULL,
        question_id INT UNSIGNED NOT NULL,
        sort_order  INT NOT NULL DEFAULT 0,
        points      DECIMAL(5,2) NOT NULL DEFAULT 1,
        PRIMARY KEY (lesson_id, question_id),
        KEY idx_lqq_q (question_id),
        CONSTRAINT fk_lqq_lesson   FOREIGN KEY (lesson_id)   REFERENCES lessons(id)   ON DELETE CASCADE,
        CONSTRAINT fk_lqq_question FOREIGN KEY (question_id) REFERENCES questions(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $db->exec("CREATE TABLE IF NOT EXISTS quiz_attempts (
        id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        lesson_id     INT UNSIGNED NOT NULL,
        user_id       INT UNSIGNED NOT NULL,
        layout        TEXT NOT NULL,
        answers       TEXT NULL,
        started_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        deadline_at   DATETIME NULL,
        submitted_at  DATETIME NULL,
        score         DECIMAL(7,2) NOT NULL DEFAULT 0,
        max_score     DECIMAL(7,2) NOT NULL DEFAULT 0,
        percent       TINYINT UNSIGNED NOT NULL DEFAULT 0,
        passed        TINYINT(1) NOT NULL DEFAULT 0,
        KEY idx_qa_user (user_id, lesson_id),
        KEY idx_qa_lesson (lesson_id),
        CONSTRAINT fk_qa_lesson FOREIGN KEY (lesson_id) REFERENCES lessons(id) ON DELETE CASCADE,
        CONSTRAINT fk_qa_user   FOREIGN KEY (user_id)   REFERENCES users(id)   ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

}

/** Phiên bản 3: trí tuệ nhân tạo — câu tự luận chấm bằng AI, trợ lý học tập, nhật ký và bộ đệm AI */
function migrate_v3(): void
{
    $db = db();
    $db->exec("ALTER TABLE questions MODIFY type ENUM('single','multiple','truefalse','short','essay') NOT NULL DEFAULT 'single'");
    if (!column_exists('quiz_attempts', 'marks')) $db->exec('ALTER TABLE quiz_attempts ADD marks TEXT NULL AFTER answers, ADD needs_review TINYINT(1) NOT NULL DEFAULT 0 AFTER passed');
    $db->exec("CREATE TABLE IF NOT EXISTS ai_logs (
        id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id    INT UNSIGNED NULL,
        feature    VARCHAR(40) NOT NULL,
        tokens_in  INT UNSIGNED NOT NULL DEFAULT 0,
        tokens_out INT UNSIGNED NOT NULL DEFAULT 0,
        ms         INT UNSIGNED NOT NULL DEFAULT 0,
        ok         TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_ai_user_day (user_id, created_at),
        KEY idx_ai_day (created_at),
        CONSTRAINT fk_ai_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS ai_cache (
        ckey       CHAR(64) NOT NULL PRIMARY KEY,
        body       MEDIUMTEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS ai_chats (
        id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id    INT UNSIGNED NOT NULL,
        lesson_id  INT UNSIGNED NOT NULL,
        role       ENUM('user','assistant') NOT NULL,
        content    TEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_chat (user_id, lesson_id, id),
        CONSTRAINT fk_chat_user   FOREIGN KEY (user_id)   REFERENCES users(id)   ON DELETE CASCADE,
        CONSTRAINT fk_chat_lesson FOREIGN KEY (lesson_id) REFERENCES lessons(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

}

/** Bài viết mẫu chấm bằng AI cho khóa Ngữ văn 9 (bản dùng thử) */
function seed_demo_v3(): void
{
    $ch = row("SELECT ch.id, co.teacher_id FROM chapters ch JOIN courses co ON co.id = ch.course_id WHERE co.title = 'Ngữ văn 9 · Truyện ngắn hiện đại' AND ch.title = 'Bài 4 · Truyện ngắn'");
    if ($ch && !val("SELECT 1 FROM questions WHERE type = 'essay' LIMIT 1")) {
        $sid = val("SELECT id FROM subjects WHERE name = 'Ngữ văn'") ?: null;
        $gid = val("SELECT id FROM grades WHERE name = 'Lớp 9'") ?: null;
        $q1 = insert('questions', ['owner_id' => $ch['teacher_id'], 'subject_id' => $sid, 'grade_id' => $gid, 'topic' => 'Truyện ngắn', 'difficulty' => 'medium', 'type' => 'essay',
            'content' => "Viết đoạn văn (khoảng 150–200 chữ) trình bày cảm nhận của em về một nhân vật trong truyện ngắn em đã học hoặc đã đọc.",
            'options' => null,
            'answer' => json_encode("Thang điểm 10:\n- Hình thức đoạn văn đúng (mở đoạn, thân đoạn, kết đoạn), đủ độ dài: 2 điểm\n- Giới thiệu được nhân vật và tác phẩm: 1 điểm\n- Phân tích 2–3 chi tiết tiêu biểu (ngoại hình, hành động, lời nói, tâm trạng) có dẫn chứng: 4 điểm\n- Nêu được ý nghĩa nhân vật, cảm xúc và liên hệ bản thân: 2 điểm\n- Diễn đạt trôi chảy, ít lỗi chính tả: 1 điểm", JSON_UNESCAPED_UNICODE),
            'explanation' => 'Đoạn văn tốt cần nêu rõ nhân vật, phân tích chi tiết có dẫn chứng và bày tỏ cảm xúc chân thật của người viết.']);
        $q2 = (int)val("SELECT id FROM questions WHERE type = 'single' AND topic = 'Truyện ngắn' ORDER BY id LIMIT 1");
        $sort = (int)val('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM lessons WHERE chapter_id = ?', [$ch['id']]);
        $lid = insert('lessons', ['chapter_id' => $ch['id'], 'title' => 'Bài viết: Cảm nhận nhân vật (AI chấm)', 'type' => 'quiz', 'duration_min' => 25, 'sort_order' => $sort, 'status' => 'published',
            'content' => "Viết bài trực tiếp trên web. **Trợ lý AI** sẽ chấm theo tiêu chí của cô và nhận xét chi tiết ngay sau khi nộp; cô sẽ xem lại điểm.\n\nCần đạt **50%** để hoàn thành."]);
        insert('lesson_quiz', ['lesson_id' => $lid, 'pass_percent' => 50, 'time_limit_min' => 30, 'max_attempts' => 3, 'shuffle_questions' => 0, 'shuffle_options' => 1, 'show_answers' => 'always']);
        if ($q2) insert('lesson_questions', ['lesson_id' => $lid, 'question_id' => $q2, 'sort_order' => 1, 'points' => 2]);
        insert('lesson_questions', ['lesson_id' => $lid, 'question_id' => $q1, 'sort_order' => 2, 'points' => 8]);
        // Học sinh đã đi qua bài sau thì không bị khóa lại vì bài mới
        q("INSERT IGNORE INTO lesson_progress (user_id, lesson_id, percent, completed_at, last_view_at)
           SELECT lp.user_id, ?, 100, lp.completed_at, lp.completed_at FROM lesson_progress lp JOIN lessons l ON l.id = lp.lesson_id
            WHERE l.chapter_id = ? AND l.sort_order > ? AND lp.completed_at IS NOT NULL", [$lid, $ch['id'], $sort]);
    }
}


/** Phiên bản 4 (dữ liệu mẫu): câu hỏi có công thức LaTeX và đồ thị hàm số cho Toán 9 */
function seed_demo_v4(): void
{
    $ch = row("SELECT ch.id, co.teacher_id FROM chapters ch JOIN courses co ON co.id = ch.course_id WHERE co.title = 'Toán 9 · Đại số' AND ch.title = 'Chương 3 · Hàm số y = ax²'");
    if (!$ch || val("SELECT 1 FROM lessons WHERE chapter_id = ? AND title = 'Luyện tập: Đồ thị hàm số y = ax²'", [$ch['id']])) return;
    // Thêm đồ thị minh họa vào bài đọc
    q("UPDATE lessons SET content = CONCAT(content, ?) WHERE chapter_id = ? AND title = 'Tính chất của hàm số y = ax²' AND content NOT LIKE '%[[graph%'",
      ["\n\n" . '## Minh họa' . "\n\n" . 'Đồ thị của $y = x^2$ (a > 0) và $y = -\frac{1}{2}x^2$ (a < 0):' . "\n\n" . '[[graph f=x^2; g=-1/2x^2; x=-3:3]]' . "\n\n" . 'Với $a > 0$, giá trị nhỏ nhất của hàm số là $y = 0$ khi $x = 0$.', $ch['id']]);
    $sid = val("SELECT id FROM subjects WHERE name = 'Toán'") ?: null;
    $gid = val("SELECT id FROM grades WHERE name = 'Lớp 9'") ?: null;
    $qs = [
        ['single', 'Cho hàm số $y = ax^2$ có đồ thị như hình dưới. Giá trị của $a$ là:' . "\n" . '[[graph f=2x^2; x=-2:2; y=-1:8; A(1;2)]]', ['$a = 2$', '$a = \\frac{1}{2}$', '$a = -2$', '$a = 1$'], 0, 'medium',
         'Đồ thị đi qua điểm $A(1; 2)$ nên $2 = a \\cdot 1^2 \\Rightarrow a = 2$.'],
        ['single', 'Hàm số $y = -\\frac{1}{3}x^2$ đồng biến khi:', ['$x < 0$', '$x > 0$', '$x \\in \\mathbb{R}$', '$x \\ne 0$'], 0, 'easy',
         'Với $a = -\\frac{1}{3} < 0$, hàm số đồng biến khi $x < 0$ và nghịch biến khi $x > 0$.'],
        ['short', 'Điểm $M(-2; m)$ thuộc đồ thị hàm số $y = \\frac{3}{4}x^2$. Tính $m$.', null, ['3'], 'medium', '$m = \\frac{3}{4} \\cdot (-2)^2 = \\frac{3}{4} \\cdot 4 = 3$.'],
        ['truefalse', 'Đồ thị hàm số $y = ax^2$ $(a \\ne 0)$ luôn nhận trục $Oy$ làm trục đối xứng.', null, 0, 'easy', 'Đúng, vì $f(-x) = a(-x)^2 = ax^2 = f(x)$.'],
        ['single', 'Giá trị nhỏ nhất của hàm số $y = 2x^2$ trên đoạn $[-1; 3]$ là:', ['$0$', '$2$', '$18$', '$-2$'], 0, 'hard',
         'Hàm số đạt giá trị nhỏ nhất $y = 0$ tại $x = 0 \\in [-1; 3]$.'],
        ['multiple', 'Những điểm nào thuộc đồ thị hàm số $y = x^2$?', ['$A(2; 4)$', '$B(-3; 9)$', '$C(1; -1)$', '$D(\\sqrt{2}; 2)$'], [0, 1, 3], 'medium',
         'Thay tọa độ: $2^2 = 4$, $(-3)^2 = 9$, $(\\sqrt{2})^2 = 2$ đúng; $1^2 = 1 \\ne -1$ nên C không thuộc.'],
    ];
    $sort = (int)val('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM lessons WHERE chapter_id = ?', [$ch['id']]);
    $lid = insert('lessons', ['chapter_id' => $ch['id'], 'title' => 'Luyện tập: Đồ thị hàm số y = ax²', 'type' => 'quiz', 'duration_min' => 15, 'sort_order' => $sort, 'status' => 'published',
        'content' => "Bài luyện tập có công thức và đồ thị. Cần đạt **60%** để hoàn thành chương."]);
    insert('lesson_quiz', ['lesson_id' => $lid, 'pass_percent' => 60, 'time_limit_min' => 0, 'max_attempts' => 0, 'shuffle_questions' => 1, 'shuffle_options' => 1, 'show_answers' => 'always']);
    foreach ($qs as $i => [$type, $content, $opts, $ans, $diff, $expl]) {
        $qid = insert('questions', ['owner_id' => $ch['teacher_id'], 'subject_id' => $sid, 'grade_id' => $gid, 'topic' => 'Hàm số y = ax²', 'difficulty' => $diff, 'type' => $type,
            'content' => $content, 'options' => $opts ? json_encode($opts, JSON_UNESCAPED_UNICODE) : null, 'answer' => json_encode($ans, JSON_UNESCAPED_UNICODE), 'explanation' => $expl]);
        insert('lesson_questions', ['lesson_id' => $lid, 'question_id' => $qid, 'sort_order' => $i + 1, 'points' => 1]);
    }
}

/** Phiên bản 5: bài test đầu vào, xếp loại năng lực theo môn, gắn mức lớp */
function migrate_v5(): void
{
    $db = db();
    $db->exec("CREATE TABLE IF NOT EXISTS placement_tests (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(160) NOT NULL,
        subject_id INT UNSIGNED NULL,
        grade_id INT UNSIGNED NULL,
        description TEXT NULL,
        owner_id INT UNSIGNED NULL,
        status ENUM('draft','published') NOT NULL DEFAULT 'draft',
        time_limit_min SMALLINT UNSIGNED NOT NULL DEFAULT 30,
        draw_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        th_gioi TINYINT UNSIGNED NOT NULL DEFAULT 85,
        th_kha TINYINT UNSIGNED NOT NULL DEFAULT 70,
        th_tb TINYINT UNSIGNED NOT NULL DEFAULT 50,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_pt_sg (subject_id, grade_id, status),
        CONSTRAINT fk_pt_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE SET NULL,
        CONSTRAINT fk_pt_grade FOREIGN KEY (grade_id) REFERENCES grades(id) ON DELETE SET NULL,
        CONSTRAINT fk_pt_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS placement_questions (
        test_id INT UNSIGNED NOT NULL,
        question_id INT UNSIGNED NOT NULL,
        sort_order INT NOT NULL DEFAULT 0,
        PRIMARY KEY (test_id, question_id),
        CONSTRAINT fk_pq_test FOREIGN KEY (test_id) REFERENCES placement_tests(id) ON DELETE CASCADE,
        CONSTRAINT fk_pq_q FOREIGN KEY (question_id) REFERENCES questions(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS placement_attempts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        test_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        layout TEXT NOT NULL,
        answers TEXT NULL,
        marks TEXT NULL,
        started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        deadline_at DATETIME NULL,
        submitted_at DATETIME NULL,
        score DECIMAL(7,2) NOT NULL DEFAULT 0,
        max_score DECIMAL(7,2) NOT NULL DEFAULT 0,
        percent TINYINT UNSIGNED NOT NULL DEFAULT 0,
        level ENUM('gioi','kha','tb','yeu') NULL,
        topics TEXT NULL,
        ai_comment TEXT NULL,
        KEY idx_pa_user (user_id, test_id),
        KEY idx_pa_test (test_id),
        CONSTRAINT fk_pa_test FOREIGN KEY (test_id) REFERENCES placement_tests(id) ON DELETE CASCADE,
        CONSTRAINT fk_pa_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS student_levels (
        user_id INT UNSIGNED NOT NULL,
        subject_id INT UNSIGNED NOT NULL,
        level ENUM('gioi','kha','tb','yeu') NOT NULL,
        percent TINYINT UNSIGNED NOT NULL DEFAULT 0,
        attempt_id INT UNSIGNED NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, subject_id),
        CONSTRAINT fk_sl_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_sl_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!column_exists('classes', 'level_tag')) $db->exec("ALTER TABLE classes ADD level_tag ENUM('gioi','kha','tb','yeu') NULL AFTER is_hsg");
}

/** Bài test đầu vào Toán 9 mẫu và kết quả của một số học sinh */
function seed_demo_v5(): void
{
    if (val('SELECT 1 FROM placement_tests LIMIT 1')) return;
    $sid = (int)val("SELECT id FROM subjects WHERE name = 'Toán'");
    $gid = (int)val("SELECT id FROM grades WHERE name = 'Lớp 9'");
    $ha = (int)val("SELECT id FROM users WHERE email = 'co.ha@demo.edtech.vn'");
    if (!$sid || !$ha) return;
    q("UPDATE classes SET level_tag = 'gioi' WHERE join_code = 'HSGTOAN9'");
    $qids = array_map('intval', array_column(rows("SELECT id FROM questions WHERE subject_id = ? AND grade_id = ? AND type IN ('single','multiple','truefalse','short') ORDER BY id LIMIT 18", [$sid, $gid]), 'id'));
    if (count($qids) < 6) return;
    $tid = insert('placement_tests', ['title' => 'Kiểm tra đầu vào Toán 9', 'subject_id' => $sid, 'grade_id' => $gid, 'owner_id' => $ha, 'status' => 'published', 'time_limit_min' => 20, 'draw_count' => min(12, count($qids)),
        'description' => "Bài kiểm tra giúp thầy cô biết em đang ở mức nào để xếp lớp phù hợp.\n\n- Gồm các chủ đề: căn bậc hai, hệ phương trình, hàm số \$y = ax^2\$\n- Làm trong **20 phút**, chỉ làm **một lần**\n- Không cần ôn trước, cứ làm hết sức mình"]);
    foreach ($qids as $i => $q) insert('placement_questions', ['test_id' => $tid, 'question_id' => $q, 'sort_order' => $i + 1]);
    $test = row('SELECT * FROM placement_tests WHERE id = ?', [$tid]);
    $students = array_map('intval', array_column(rows("SELECT id FROM users WHERE email LIKE 'hs9.%@demo.edtech.vn' ORDER BY id LIMIT 9"), 'id'));
    $targets = [95, 88, 76, 72, 64, 58, 47, 35, 82];
    foreach ($students as $k => $uid) {
        $aid = placement_start($test, $uid);
        $att = row('SELECT * FROM placement_attempts WHERE id = ?', [$aid]);
        $layout = json_decode($att['layout'], true);
        $ans = [];
        $need = (int)round(count($layout) * $targets[$k] / 100);
        $order = array_keys($layout);
        shuffle($order);
        $rightSet = array_flip(array_slice($order, 0, $need));
        foreach ($layout as $li => $it) {
            $q = row('SELECT * FROM questions WHERE id = ?', [$it['q']]);
            $right = isset($rightSet[$li]);
            $a = q_answer($q);
            if ($q['type'] === 'short') $ans[$q['id']] = $right ? (string)$a[0] : '0';
            elseif ($q['type'] === 'truefalse') $ans[$q['id']] = $right ? (int)$a : 1 - (int)$a;
            elseif ($q['type'] === 'multiple') $ans[$q['id']] = $right ? $a : [((int)$a[0] + 1) % 4];
            else $ans[$q['id']] = $right ? (int)$a : ((int)$a + 1) % 4;
        }
        $when = date('Y-m-d H:i:s', strtotime('-' . random_int(3, 20) . ' days'));
        q('UPDATE placement_attempts SET answers = ?, started_at = ? WHERE id = ?', [json_encode($ans), $when, $aid]);
        placement_submit((int)$aid, false);
        q('UPDATE placement_attempts SET submitted_at = DATE_ADD(started_at, INTERVAL ? MINUTE) WHERE id = ?', [random_int(8, 19), $aid]);
    }
}

/** Phiên bản 6: email (hàng đợi), đặt lại mật khẩu, nhắc học tự động */
function migrate_v6(): void
{
    $db = db();
    $db->exec("CREATE TABLE IF NOT EXISTS mail_queue (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        to_email VARCHAR(190) NOT NULL,
        to_name VARCHAR(120) NULL,
        subject VARCHAR(200) NOT NULL,
        html MEDIUMTEXT NOT NULL,
        status ENUM('pending','sent','failed') NOT NULL DEFAULT 'pending',
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        error VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        sent_at DATETIME NULL,
        KEY idx_mq_status (status, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS password_resets (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        token_hash CHAR(64) NOT NULL,
        expires_at DATETIME NOT NULL,
        used_at DATETIME NULL,
        ip VARCHAR(45) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_pr_token (token_hash),
        KEY idx_pr_user (user_id, created_at),
        CONSTRAINT fk_pr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS reminder_log (
        user_id INT UNSIGNED NOT NULL,
        kind VARCHAR(20) NOT NULL,
        ref_date DATE NOT NULL,
        PRIMARY KEY (user_id, kind, ref_date),
        CONSTRAINT fk_rl_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!column_exists('users', 'email_notify')) $db->exec('ALTER TABLE users ADD email_notify TINYINT(1) NOT NULL DEFAULT 1');
}

/** Phiên bản 7: luyện đề / thi thử, điểm thi đua và bảng xếp hạng */
function migrate_v7(): void
{
    $db = db();
    $db->exec("CREATE TABLE IF NOT EXISTS exams (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(160) NOT NULL,
        description TEXT NULL,
        kind ENUM('practice','exam') NOT NULL DEFAULT 'practice',
        subject_id INT UNSIGNED NULL,
        grade_id INT UNSIGNED NULL,
        owner_id INT UNSIGNED NULL,
        status ENUM('draft','published') NOT NULL DEFAULT 'draft',
        audience ENUM('grade','classes') NOT NULL DEFAULT 'grade',
        time_limit_min SMALLINT UNSIGNED NOT NULL DEFAULT 45,
        draw_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        shuffle TINYINT(1) NOT NULL DEFAULT 1,
        weighted TINYINT(1) NOT NULL DEFAULT 0,
        max_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        show_answers ENUM('submit','close','never') NOT NULL DEFAULT 'submit',
        open_at DATETIME NULL,
        close_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_ex_sg (status, subject_id, grade_id),
        CONSTRAINT fk_ex_subject FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE SET NULL,
        CONSTRAINT fk_ex_grade FOREIGN KEY (grade_id) REFERENCES grades(id) ON DELETE SET NULL,
        CONSTRAINT fk_ex_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS exam_questions (
        exam_id INT UNSIGNED NOT NULL,
        question_id INT UNSIGNED NOT NULL,
        sort_order INT NOT NULL DEFAULT 0,
        PRIMARY KEY (exam_id, question_id),
        CONSTRAINT fk_eq_exam FOREIGN KEY (exam_id) REFERENCES exams(id) ON DELETE CASCADE,
        CONSTRAINT fk_eq_q FOREIGN KEY (question_id) REFERENCES questions(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS exam_classes (
        exam_id INT UNSIGNED NOT NULL,
        class_id INT UNSIGNED NOT NULL,
        PRIMARY KEY (exam_id, class_id),
        CONSTRAINT fk_ec_exam FOREIGN KEY (exam_id) REFERENCES exams(id) ON DELETE CASCADE,
        CONSTRAINT fk_ec_class FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS exam_attempts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        exam_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        layout TEXT NOT NULL,
        answers MEDIUMTEXT NULL,
        marks TEXT NULL,
        started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        deadline_at DATETIME NULL,
        submitted_at DATETIME NULL,
        score DECIMAL(7,2) NOT NULL DEFAULT 0,
        max_score DECIMAL(7,2) NOT NULL DEFAULT 0,
        percent TINYINT UNSIGNED NOT NULL DEFAULT 0,
        duration_sec INT UNSIGNED NOT NULL DEFAULT 0,
        needs_review TINYINT(1) NOT NULL DEFAULT 0,
        KEY idx_ea_user (user_id, exam_id),
        KEY idx_ea_exam (exam_id, submitted_at),
        CONSTRAINT fk_ea_exam FOREIGN KEY (exam_id) REFERENCES exams(id) ON DELETE CASCADE,
        CONSTRAINT fk_ea_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS xp_events (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        kind VARCHAR(16) NOT NULL,
        ref_id INT UNSIGNED NOT NULL DEFAULT 0,
        points SMALLINT NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_xp (user_id, kind, ref_id),
        KEY idx_xp_time (created_at, user_id),
        CONSTRAINT fk_xp_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Tính điểm thi đua cho dữ liệu đã có
    q("INSERT IGNORE INTO xp_events (user_id, kind, ref_id, points, created_at)
       SELECT lp.user_id, 'lesson', lp.lesson_id, 10, lp.completed_at FROM lesson_progress lp JOIN users u ON u.id = lp.user_id AND u.role = 'student' WHERE lp.completed_at IS NOT NULL");
    q("INSERT IGNORE INTO xp_events (user_id, kind, ref_id, points, created_at)
       SELECT a.user_id, 'quiz', a.lesson_id, 20 + ROUND(MAX(a.percent) / 10), MIN(a.submitted_at) FROM quiz_attempts a WHERE a.passed = 1 GROUP BY a.user_id, a.lesson_id");
    q("INSERT IGNORE INTO xp_events (user_id, kind, ref_id, points, created_at)
       SELECT sd.user_id, 'day', CAST(DATE_FORMAT(sd.day, '%Y%m%d') AS UNSIGNED), 5, sd.day FROM study_days sd JOIN users u ON u.id = sd.user_id AND u.role = 'student'");
    q("INSERT IGNORE INTO xp_events (user_id, kind, ref_id, points, created_at)
       SELECT pa.user_id, 'placement', pa.test_id, 10, pa.submitted_at FROM placement_attempts pa WHERE pa.submitted_at IS NOT NULL");
}

/** Đề luyện tập và thi thử mẫu cho Toán 9, cùng bài làm của học sinh */
function seed_demo_v7(): void
{
    if (val('SELECT 1 FROM exams LIMIT 1')) return;
    $sid = (int)val("SELECT id FROM subjects WHERE name = 'Toán'");
    $gid = (int)val("SELECT id FROM grades WHERE name = 'Lớp 9'");
    $ha = (int)val("SELECT id FROM users WHERE email = 'co.ha@demo.edtech.vn'");
    if (!$sid || !$gid || !$ha) return;
    $qids = array_map('intval', array_column(rows("SELECT id FROM questions WHERE subject_id = ? AND grade_id = ? AND type IN ('single','multiple','truefalse','short') ORDER BY id", [$sid, $gid]), 'id'));
    if (count($qids) < 8) return;
    $cls = array_map('intval', array_column(rows("SELECT id FROM classes WHERE teacher_id = ? AND subject_id = ? AND status = 'active'", [$ha, $sid]), 'id'));
    $mk = function (array $data, array $q) {
        $id = insert('exams', $data);
        foreach ($q as $i => $x) insert('exam_questions', ['exam_id' => $id, 'question_id' => $x, 'sort_order' => $i + 1]);
        return $id;
    };
    $p1 = $mk(['title' => 'Luyện đề Toán 9 · Đề số 1', 'kind' => 'practice', 'subject_id' => $sid, 'grade_id' => $gid, 'owner_id' => $ha, 'status' => 'published', 'time_limit_min' => 25, 'draw_count' => min(10, count($qids)),
        'description' => "Đề tổng hợp căn bậc hai, hệ phương trình và hàm số \$y = ax^2\$.\n\n- Mỗi lần làm được **rút ngẫu nhiên 10 câu**, làm lại bao nhiêu lần cũng được\n- Nộp bài xem ngay đáp án và lời giải\n- Điểm cao nhất được tính vào **bảng xếp hạng**"], $qids);
    $e1 = $mk(['title' => 'Thi thử giữa kỳ I · Toán 9', 'kind' => 'exam', 'subject_id' => $sid, 'grade_id' => $gid, 'owner_id' => $ha, 'status' => 'published', 'audience' => $cls ? 'classes' : 'grade',
        'time_limit_min' => 45, 'max_attempts' => 1, 'weighted' => 1, 'show_answers' => 'close', 'open_at' => date('Y-m-d 07:00:00', strtotime('-2 days')), 'close_at' => date('Y-m-d 21:00:00', strtotime('+5 days')),
        'description' => "Đề thi thử giữa học kỳ I, cấu trúc giống đề thật.\n\n- Thời gian **45 phút**, chỉ được làm **1 lần**\n- Đáp án công bố sau khi đóng đề"], array_slice($qids, 0, 12));
    foreach ($cls as $c) insert('exam_classes', ['exam_id' => $e1, 'class_id' => $c]);
    $mk(['title' => 'Luyện đề Toán 9 · Đề số 2 (nâng cao)', 'kind' => 'practice', 'subject_id' => $sid, 'grade_id' => $gid, 'owner_id' => $ha, 'status' => 'published', 'time_limit_min' => 30,
        'open_at' => date('Y-m-d 19:00:00', strtotime('+3 days')), 'description' => 'Đề nâng cao dành cho các em muốn thử sức.'], array_reverse($qids));
    $students = array_map('intval', array_column(rows("SELECT id FROM users WHERE email LIKE 'hs9.%@demo.edtech.vn' ORDER BY id LIMIT 10"), 'id'));
    $targets = [[60, 90], [85], [70, 75], [55], [95], [40, 65], [80], [72, 88], [50], [66]];
    $examTargets = [9.0, 7.5, 6.5, 5.0, 9.5, 4.5, 8.0, 8.5, 6.0, 7.0];
    foreach ($students as $k => $uid) {
        foreach ($targets[$k] ?? [] as $n => $tg) seed_exam_attempt($p1, $uid, $tg, ($n === 0 ? 9 : 2) + $k % 3);
        if (in_array($uid, array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id IN (' . ($cls ? implode(',', $cls) : '0') . ')'), 'student_id')), true) || !$cls) {
            if ($k < 8) seed_exam_attempt($e1, $uid, (int)($examTargets[$k] * 10), 1);
        }
    }
}

function seed_exam_attempt(int $examId, int $uid, int $target, int $daysAgo): void
{
    $e = row('SELECT * FROM exams WHERE id = ?', [$examId]);
    $aid = exam_start($e, $uid);
    $att = row('SELECT * FROM exam_attempts WHERE id = ?', [$aid]);
    $layout = json_decode($att['layout'], true);
    $need = (int)round(count($layout) * $target / 100);
    $order = array_keys($layout);
    shuffle($order);
    $rightSet = array_flip(array_slice($order, 0, $need));
    $ans = [];
    foreach ($layout as $li => $it) {
        $q = row('SELECT * FROM questions WHERE id = ?', [$it['q']]);
        $right = isset($rightSet[$li]);
        $a = q_answer($q);
        if ($q['type'] === 'short') $ans[$q['id']] = $right ? (string)$a[0] : '0';
        elseif ($q['type'] === 'truefalse') $ans[$q['id']] = $right ? (int)$a : 1 - (int)$a;
        elseif ($q['type'] === 'multiple') $ans[$q['id']] = $right ? $a : [((int)$a[0] + 1) % 4];
        else $ans[$q['id']] = $right ? (int)$a : ((int)$a + 1) % 4;
    }
    $start = date('Y-m-d H:i:s', strtotime('-' . $daysAgo . ' days -' . random_int(1, 300) . ' minutes'));
    q('UPDATE exam_attempts SET answers = ?, started_at = ?, deadline_at = NULL WHERE id = ?', [json_encode($ans), $start, $aid]);
    exam_submit($aid, false);
    q('UPDATE exam_attempts SET submitted_at = DATE_ADD(started_at, INTERVAL ? SECOND), duration_sec = ? WHERE id = ?', [$d = random_int(9 * 60, 24 * 60), $d, $aid]);
    q("UPDATE xp_events SET created_at = (SELECT submitted_at FROM exam_attempts WHERE id = ?) WHERE user_id = ? AND kind = 'exam' AND ref_id = ?", [$aid, $uid, $examId]);
}

/** Phiên bản 8: bài tập về nhà (nộp bài, hạn nộp, chấm, AI nhận xét) */
function migrate_v8(): void
{
    $db = db();
    $db->exec("CREATE TABLE IF NOT EXISTS assignments (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        class_id INT UNSIGNED NOT NULL,
        teacher_id INT UNSIGNED NULL,
        title VARCHAR(160) NOT NULL,
        instructions MEDIUMTEXT NULL,
        rubric TEXT NULL,
        files TEXT NULL,
        submit_type ENUM('both','file','text') NOT NULL DEFAULT 'both',
        due_at DATETIME NULL,
        allow_late TINYINT(1) NOT NULL DEFAULT 1,
        max_score DECIMAL(5,2) NOT NULL DEFAULT 10,
        status ENUM('draft','published') NOT NULL DEFAULT 'published',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_as_class (class_id, status, due_at),
        CONSTRAINT fk_as_class FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE,
        CONSTRAINT fk_as_teacher FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS assignment_submissions (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        assignment_id INT UNSIGNED NOT NULL,
        student_id INT UNSIGNED NOT NULL,
        text_answer MEDIUMTEXT NULL,
        files TEXT NULL,
        status ENUM('submitted','graded','returned') NOT NULL DEFAULT 'submitted',
        submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        is_late TINYINT(1) NOT NULL DEFAULT 0,
        times SMALLINT UNSIGNED NOT NULL DEFAULT 1,
        score DECIMAL(5,2) NULL,
        feedback TEXT NULL,
        graded_by INT UNSIGNED NULL,
        graded_at DATETIME NULL,
        ai_feedback TEXT NULL,
        UNIQUE KEY uq_sub (assignment_id, student_id),
        KEY idx_sub_student (student_id),
        CONSTRAINT fk_sub_as FOREIGN KEY (assignment_id) REFERENCES assignments(id) ON DELETE CASCADE,
        CONSTRAINT fk_sub_student FOREIGN KEY (student_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** Bài tập về nhà mẫu cho lớp Toán 9A */
function seed_demo_v8(): void
{
    if (val('SELECT 1 FROM assignments LIMIT 1')) return;
    $c = row("SELECT id, teacher_id FROM classes WHERE join_code = 'TOAN9A'");
    if (!$c) return;
    $students = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ? ORDER BY student_id', [$c['id']]), 'student_id'));
    $a1 = insert('assignments', ['class_id' => $c['id'], 'teacher_id' => $c['teacher_id'], 'title' => 'Bài tập về nhà: Giải bài toán bằng cách lập hệ phương trình',
        'instructions' => "Giải các bài sau, trình bày đầy đủ các bước (gọi ẩn, đặt điều kiện, lập hệ, giải, kết luận):\n\n**Bài 1.** Tổng hai số là \$59\$. Hai lần số thứ nhất lớn hơn ba lần số thứ hai là \$7\$. Tìm hai số đó.\n\n**Bài 2.** Một mảnh vườn hình chữ nhật có chu vi \$34\$ m. Nếu tăng chiều dài thêm \$3\$ m và chiều rộng thêm \$2\$ m thì diện tích tăng \$45\$ m². Tính chiều dài, chiều rộng của mảnh vườn.\n\nEm có thể **chụp ảnh bài làm trên giấy** rồi nộp, hoặc gõ trực tiếp.",
        'rubric' => "Bài 1 (4 điểm): gọi ẩn x, y; hệ x + y = 59 và 2x - 3y = 7; đáp số x = 36,8 và y = 22,2 (chấp nhận nếu lập hệ đúng).\nBài 2 (6 điểm): gọi chiều dài x, chiều rộng y (x > y > 0); hệ x + y = 17 và (x+3)(y+2) - xy = 45 tức 2x + 3y = 39; đáp số x = 12, y = 5.\nTrừ 0,5 điểm nếu thiếu điều kiện hoặc kết luận.",
        'due_at' => date('Y-m-d 21:00:00', strtotime('-2 days')), 'max_score' => 10, 'created_at' => date('Y-m-d H:i:s', strtotime('-6 days'))]);
    $a2 = insert('assignments', ['class_id' => $c['id'], 'teacher_id' => $c['teacher_id'], 'title' => 'Vẽ đồ thị hàm số y = ax² và nhận xét',
        'instructions' => "Vẽ trên cùng một hệ trục đồ thị các hàm số \$y = x^2\$ và \$y = -\\frac{1}{2}x^2\$.\n\n[[graph f=x^2; g=-0.5x^2; x=-4:4; y=-6:8]]\n\n1. Lập bảng giá trị với \$x \\in \\{-2; -1; 0; 1; 2\\}\$.\n2. Nêu nhận xét về tính đối xứng và chiều biến thiên của hai đồ thị.\n\nNộp **ảnh chụp hình vẽ** và phần nhận xét.",
        'rubric' => "Bảng giá trị đúng (3 điểm). Vẽ đúng hai parabol, đi qua gốc O (4 điểm). Nhận xét: đối xứng qua Oy, a > 0 bề lõm hướng lên, a < 0 hướng xuống, đồng biến/nghịch biến đúng (3 điểm).",
        'due_at' => date('Y-m-d 21:00:00', strtotime('+2 days')), 'max_score' => 10, 'created_at' => date('Y-m-d H:i:s', strtotime('-1 day'))]);
    $answers = [
        "Gọi số thứ nhất là x, số thứ hai là y.\nTa có hệ: x + y = 59 và 2x - 3y = 7.\nTừ (1): x = 59 - y. Thay vào (2): 2(59 - y) - 3y = 7 => 118 - 5y = 7 => y = 22,2; x = 36,8.\nBài 2: gọi chiều dài x, chiều rộng y (m), x > y > 0. Ta có x + y = 17 và 2x + 3y = 39 => y = 5, x = 12.\nVậy chiều dài 12 m, chiều rộng 5 m.",
        "Bài 1: x + y = 59, 2x - 3y = 7 => x = 36,8; y = 22,2.\nBài 2: x + y = 17; (x + 3)(y + 2) = xy + 45 => 2x + 3y = 39 => x = 12, y = 5.",
        "Bài 1 em ra x = 37, y = 22.\nBài 2: chu vi 34 nên x + y = 34 ... em chưa làm xong.",
    ];
    foreach (array_slice($students, 0, 7) as $k => $sid) {
        $late = $k === 5;
        $sub = ['assignment_id' => $a1, 'student_id' => $sid, 'text_answer' => $answers[$k % 3], 'is_late' => $late ? 1 : 0,
            'submitted_at' => date('Y-m-d H:i:s', strtotime(($late ? '-1 days' : '-' . (3 + $k % 2) . ' days') . ' -' . (2 + $k) . ' hours'))];
        if ($k < 5) $sub += ['status' => 'graded', 'score' => [9.5, 8, 4.5, 10, 7.5][$k], 'feedback' => ['Trình bày rõ ràng, đủ các bước. Bài 2 nhớ ghi điều kiện của ẩn nhé.', 'Kết quả đúng nhưng thiếu bước gọi ẩn và kết luận.', 'Bài 1 tính sai, bài 2 lập hệ chưa đúng: chu vi 34 thì nửa chu vi là 17. Em xem lại nhé.', 'Rất tốt, bài làm hoàn chỉnh!', 'Đúng hướng, cần trình bày cẩn thận hơn.'][$k], 'graded_by' => $c['teacher_id'], 'graded_at' => date('Y-m-d H:i:s', strtotime('-1 day'))];
        insert('assignment_submissions', $sub);
    }
    foreach (array_slice($students, 0, 2) as $k => $sid) {
        insert('assignment_submissions', ['assignment_id' => $a2, 'student_id' => $sid, 'text_answer' => "Bảng giá trị:\nx: -2, -1, 0, 1, 2\ny = x²: 4, 1, 0, 1, 4\ny = -½x²: -2, -0,5, 0, -0,5, -2\nNhận xét: hai đồ thị đều đi qua gốc O và nhận Oy làm trục đối xứng. Đồ thị y = x² nằm phía trên trục hoành, y = -½x² nằm phía dưới.", 'submitted_at' => date('Y-m-d H:i:s', strtotime('-' . (3 + $k * 4) . ' hours'))]);
    }
}

/** Phiên bản 9: bảng tin lớp (thông báo, bài đăng, sự kiện, bình luận, cảm xúc) */
function migrate_v9(): void
{
    $db = db();
    $db->exec("CREATE TABLE IF NOT EXISTS class_posts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        class_id INT UNSIGNED NOT NULL,
        author_id INT UNSIGNED NULL,
        kind ENUM('post','announce','event') NOT NULL DEFAULT 'post',
        body MEDIUMTEXT NOT NULL,
        files TEXT NULL,
        event_at DATETIME NULL,
        pinned TINYINT(1) NOT NULL DEFAULT 0,
        allow_comments TINYINT(1) NOT NULL DEFAULT 1,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_cp_class (class_id, pinned, created_at),
        CONSTRAINT fk_cp_class FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE,
        CONSTRAINT fk_cp_author FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS class_post_comments (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        post_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        body TEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_cc_post (post_id, id),
        CONSTRAINT fk_cc_post FOREIGN KEY (post_id) REFERENCES class_posts(id) ON DELETE CASCADE,
        CONSTRAINT fk_cc_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS class_post_reactions (
        post_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        emoji VARCHAR(8) NOT NULL,
        PRIMARY KEY (post_id, user_id),
        CONSTRAINT fk_cr_post FOREIGN KEY (post_id) REFERENCES class_posts(id) ON DELETE CASCADE,
        CONSTRAINT fk_cr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS board_seen (
        user_id INT UNSIGNED NOT NULL,
        class_id INT UNSIGNED NOT NULL,
        seen_at DATETIME NOT NULL,
        PRIMARY KEY (user_id, class_id),
        CONSTRAINT fk_bs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_bs_class FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** Bảng tin mẫu cho lớp Toán 9A */
function seed_demo_v9(): void
{
    if (val('SELECT 1 FROM class_posts LIMIT 1')) return;
    $c = row("SELECT id, teacher_id FROM classes WHERE join_code = 'TOAN9A'");
    if (!$c || !$c['teacher_id']) return;
    $sts = array_map('intval', array_column(rows('SELECT student_id FROM class_students WHERE class_id = ? ORDER BY student_id LIMIT 6', [$c['id']]), 'student_id'));
    $parent = (int)val("SELECT id FROM users WHERE email = 'phuhuynh@demo.edtech.vn'");
    $p1 = insert('class_posts', ['class_id' => $c['id'], 'author_id' => $c['teacher_id'], 'kind' => 'announce', 'pinned' => 1, 'created_at' => date('Y-m-d 07:30:00', strtotime('-5 days')),
        'body' => "**Lịch kiểm tra giữa học kỳ I môn Toán**\n\n- Thời gian: tiết 3, thứ Sáu tuần sau (45 phút)\n- Nội dung: căn bậc hai, hệ phương trình, hàm số \$y = ax^2\$\n- Các em làm **đề thi thử** trong mục *Luyện đề & thi thử* để ôn tập nhé.\n\nPhụ huynh vui lòng nhắc các con ôn bài mỗi tối 20–30 phút."]);
    $p2 = insert('class_posts', ['class_id' => $c['id'], 'author_id' => $c['teacher_id'], 'kind' => 'event', 'event_at' => date('Y-m-d 19:30:00', strtotime('+6 days')), 'created_at' => date('Y-m-d 20:10:00', strtotime('-2 days')),
        'body' => "**Họp phụ huynh trực tuyến** qua Google Meet. Cô sẽ trao đổi về kết quả học tập nửa đầu học kỳ và kế hoạch ôn thi vào lớp 10."]);
    $p3 = insert('class_posts', ['class_id' => $c['id'], 'author_id' => $c['teacher_id'], 'kind' => 'post', 'created_at' => date('Y-m-d 21:00:00', strtotime('-1 day')),
        'body' => "Mẹo nhớ nhanh: đồ thị hàm số \$y = ax^2\$ luôn đi qua gốc tọa độ và nhận trục \$Oy\$ làm trục đối xứng. \$a > 0\$ thì parabol \"cười\" 🙂, \$a < 0\$ thì parabol \"buồn\" 🙁.\n\n[[graph f=x^2; g=-x^2; x=-3:3; y=-5:5]]"]);
    $emo = ['👍', '❤️', '👏', '👍', '👍', '❤️'];
    foreach ($sts as $k => $sid) { insert('class_post_reactions', ['post_id' => $p3, 'user_id' => $sid, 'emoji' => $emo[$k]]); if ($k < 4) insert('class_post_reactions', ['post_id' => $p1, 'user_id' => $sid, 'emoji' => '👍']); }
    if ($sts) {
        insert('class_post_comments', ['post_id' => $p3, 'user_id' => $sts[0], 'body' => 'Dễ nhớ quá cô ơi! Em cảm ơn cô ạ.', 'created_at' => date('Y-m-d 21:20:00', strtotime('-1 day'))]);
        insert('class_post_comments', ['post_id' => $p1, 'user_id' => $sts[1] ?? $sts[0], 'body' => 'Cô ơi đề thi thử làm được mấy lần ạ?', 'created_at' => date('Y-m-d 09:00:00', strtotime('-4 days'))]);
        insert('class_post_comments', ['post_id' => $p1, 'user_id' => $c['teacher_id'], 'body' => 'Đề thi thử chỉ làm 1 lần em nhé, còn đề luyện thì làm bao nhiêu lần cũng được.', 'created_at' => date('Y-m-d 09:30:00', strtotime('-4 days'))]);
    }
    if ($parent) insert('class_post_comments', ['post_id' => $p2, 'user_id' => $parent, 'body' => 'Gia đình sẽ tham dự đúng giờ. Cảm ơn cô!', 'created_at' => date('Y-m-d 21:00:00', strtotime('-2 days'))]);
}

/** Phiên bản 10: câu hỏi lập trình (Python chạy trên trình duyệt), phòng thi HSG (giám sát chuyển tab) */
function migrate_v10(): void
{
    $db = db();
    $db->exec("ALTER TABLE questions MODIFY type ENUM('single','multiple','truefalse','short','essay','code') NOT NULL DEFAULT 'single'");
    $db->exec('ALTER TABLE quiz_attempts MODIFY answers MEDIUMTEXT NULL');
    $db->exec('ALTER TABLE placement_attempts MODIFY answers MEDIUMTEXT NULL');
    $db->exec("ALTER TABLE exams MODIFY kind ENUM('practice','exam','contest') NOT NULL DEFAULT 'practice'");
    if (!column_exists('exams', 'max_violations')) $db->exec('ALTER TABLE exams ADD max_violations SMALLINT UNSIGNED NOT NULL DEFAULT 0, ADD require_fullscreen TINYINT(1) NOT NULL DEFAULT 0, ADD block_copy TINYINT(1) NOT NULL DEFAULT 0');
    if (!column_exists('exam_attempts', 'violations')) $db->exec('ALTER TABLE exam_attempts ADD violations SMALLINT UNSIGNED NOT NULL DEFAULT 0, ADD events TEXT NULL, ADD last_seen DATETIME NULL');
}

/** Câu hỏi lập trình Python mẫu, đề luyện lập trình và phòng thi HSG thử */
function seed_demo_v10(): void
{
    if (val("SELECT 1 FROM questions WHERE type = 'code' LIMIT 1")) return;
    $tin = (int)val("SELECT id FROM subjects WHERE name = 'Tin học'");
    $g8 = (int)val("SELECT id FROM grades WHERE name = 'Lớp 8'") ?: null;
    $owner = (int)val("SELECT teacher_id FROM classes WHERE join_code = 'TIN8A'") ?: (int)val("SELECT id FROM users WHERE role = 'teacher' ORDER BY id LIMIT 1");
    if (!$tin || !$owner) return;
    $mk = function (string $content, string $starter, string $solution, array $tests, string $diff, string $topic, string $expl = '') use ($tin, $g8, $owner): int {
        $t = [];
        foreach ($tests as [$in, $out, $hidden]) $t[] = ['in' => $in, 'out' => $out, 'hidden' => $hidden, 'pts' => 1];
        return insert('questions', ['type' => 'code', 'content' => $content, 'options' => json_encode(['lang' => 'python', 'starter' => $starter, 'time_ms' => 2000, 'tests' => $t], JSON_UNESCAPED_UNICODE),
            'answer' => json_encode($solution, JSON_UNESCAPED_UNICODE), 'explanation' => $expl ?: null, 'topic' => $topic, 'difficulty' => $diff, 'subject_id' => $tin, 'grade_id' => $g8, 'owner_id' => $owner]);
    };
    $q1 = $mk("**Tổng hai số.** Nhập hai số nguyên \$a\$ và \$b\$ trên cùng một dòng, cách nhau bởi dấu cách. In ra tổng \$a + b\$.\n\n**Ví dụ:** nhập `3 5` thì in ra `8`.",
        "a, b = map(int, input().split())\n# Viết tiếp chương trình của em ở đây\n", "a, b = map(int, input().split())\nprint(a + b)",
        [["3 5", "8", false], ["-4 10", "6", false], ["1000000000 1000000000", "2000000000", true], ["0 0", "0", true]], 'easy', 'Nhập xuất cơ bản', 'Dùng `split()` tách hai số rồi in tổng.');
    $q2 = $mk("**Số nguyên tố.** Nhập số nguyên dương \$n\$ (\$n \\le 10^6\$). In `YES` nếu \$n\$ là số nguyên tố, ngược lại in `NO`.",
        "n = int(input())\n", "n = int(input())\nok = n >= 2\ni = 2\nwhile i * i <= n:\n    if n % i == 0:\n        ok = False\n        break\n    i += 1\nprint('YES' if ok else 'NO')",
        [["7", "YES", false], ["1", "NO", false], ["999983", "YES", true], ["1000000", "NO", true], ["2", "YES", true]], 'medium', 'Số học', 'Chỉ cần thử các ước từ 2 đến $\\sqrt{n}$.');
    $q3 = $mk("**Dãy Fibonacci.** Dãy Fibonacci: \$F_1 = F_2 = 1\$, \$F_n = F_{n-1} + F_{n-2}\$. Nhập \$n\$ (\$1 \\le n \\le 90\$), in ra \$F_n\$.",
        "n = int(input())\n", "n = int(input())\na, b = 1, 1\nfor _ in range(n - 1):\n    a, b = b, a + b\nprint(a)",
        [["1", "1", false], ["10", "55", false], ["50", "12586269025", true], ["90", "2880067194370816120", true]], 'medium', 'Vòng lặp', 'Dùng hai biến lưu hai số liền trước, không dùng đệ quy để tránh chậm.');
    $q4 = $mk("**Đếm chữ số chẵn.** Nhập một số nguyên dương \$N\$ (có thể rất lớn, tới 1000 chữ số). Đếm xem \$N\$ có bao nhiêu chữ số chẵn.\n\n**Ví dụ:** \$N = 123456\$ có 3 chữ số chẵn (2, 4, 6).",
        "s = input().strip()\n", "s = input().strip()\nprint(sum(1 for c in s if c in '02468'))",
        [["123456", "3", false], ["13579", "0", false], ["2000000000000000000000000002", "28", true]], 'easy', 'Xâu ký tự');
    $q5 = $mk("**Tổng lớn nhất của đoạn con.** Dòng 1: số nguyên \$n\$ (\$1 \\le n \\le 10^5\$). Dòng 2: \$n\$ số nguyên. In ra tổng lớn nhất của một đoạn con liên tiếp (khác rỗng).",
        "n = int(input())\na = list(map(int, input().split()))\n", "n = int(input())\na = list(map(int, input().split()))\nbest = cur = a[0]\nfor x in a[1:]:\n    cur = max(x, cur + x)\n    best = max(best, cur)\nprint(best)",
        [["5\n-2 1 -3 4 -1", "4", false], ["3\n-5 -2 -7", "-2", false], ["8\n2 -1 2 3 -9 4 5 -1", "9", true], ["1\n100", "100", true]], 'hard', 'Quy hoạch động', 'Thuật toán Kadane: tại mỗi vị trí, giữ tổng lớn nhất của đoạn kết thúc tại đó.');
    $all = [$q1, $q2, $q3, $q4, $q5];
    $e1 = insert('exams', ['title' => 'Luyện lập trình Python cơ bản', 'kind' => 'practice', 'subject_id' => $tin, 'grade_id' => null, 'owner_id' => $owner, 'status' => 'published', 'time_limit_min' => 0, 'shuffle' => 0,
        'description' => "Viết chương trình Python ngay trên trình duyệt, bấm **Chạy thử** để xem kết quả từng test.\n\n- Có test công khai và **test ẩn**\n- Nộp bài để được chấm điểm tự động, làm lại bao nhiêu lần cũng được"]);
    foreach ([$q1, $q2, $q4, $q3] as $i => $q) insert('exam_questions', ['exam_id' => $e1, 'question_id' => $q, 'sort_order' => $i + 1]);
    $tinClass = (int)val("SELECT id FROM classes WHERE join_code = 'TIN8A'");
    $e2 = insert('exams', ['title' => 'Phòng thi HSG Tin học (thi thử)', 'kind' => 'contest', 'subject_id' => $tin, 'grade_id' => $g8, 'owner_id' => $owner, 'status' => 'published', 'audience' => $tinClass ? 'classes' : 'grade',
        'time_limit_min' => 90, 'max_attempts' => 1, 'shuffle' => 0, 'weighted' => 1, 'show_answers' => 'close', 'max_violations' => 3, 'require_fullscreen' => 1, 'block_copy' => 1,
        'open_at' => date('Y-m-d H:00:00', strtotime('-1 hour')), 'close_at' => date('Y-m-d 21:00:00', strtotime('+6 days')),
        'description' => "Kỳ thi thử chọn học sinh giỏi môn Tin học.\n\n- Thời gian **90 phút**, làm **1 lần**, bài tự nộp khi hết giờ\n- Màn hình chuyển sang chế độ toàn màn hình. **Rời khỏi trang thi quá 3 lần** bài sẽ bị nộp tự động\n- Không sao chép, dán nội dung từ bên ngoài"]);
    foreach ($all as $i => $q) insert('exam_questions', ['exam_id' => $e2, 'question_id' => $q, 'sort_order' => $i + 1]);
    if ($tinClass) insert('exam_classes', ['exam_id' => $e2, 'class_id' => $tinClass]);
    // Phòng thi HSG Toán 9 cho lớp bồi dưỡng
    $hsg = row("SELECT id, teacher_id FROM classes WHERE join_code = 'HSGTOAN9'");
    $toan = (int)val("SELECT id FROM subjects WHERE name = 'Toán'");
    $g9 = (int)val("SELECT id FROM grades WHERE name = 'Lớp 9'");
    $hard = array_map('intval', array_column(rows("SELECT id FROM questions WHERE subject_id = ? AND grade_id = ? AND type IN ('single','short','multiple') ORDER BY FIELD(difficulty,'hard','medium','easy'), id LIMIT 10", [$toan, $g9]), 'id'));
    if ($hsg && $hard) {
        $e3 = insert('exams', ['title' => 'Phòng thi HSG Toán 9 · Vòng 1', 'kind' => 'contest', 'subject_id' => $toan, 'grade_id' => $g9, 'owner_id' => $hsg['teacher_id'], 'status' => 'published', 'audience' => 'classes',
            'time_limit_min' => 60, 'max_attempts' => 1, 'shuffle' => 1, 'weighted' => 1, 'show_answers' => 'close', 'max_violations' => 3, 'require_fullscreen' => 1, 'block_copy' => 1,
            'open_at' => date('Y-m-d H:00:00', strtotime('-1 hour')), 'close_at' => date('Y-m-d 21:00:00', strtotime('+3 days')),
            'description' => "Vòng 1 chọn đội tuyển học sinh giỏi Toán 9.\n\n- **60 phút**, làm **1 lần**\n- Thi ở chế độ toàn màn hình, rời trang thi quá **3 lần** bài sẽ tự nộp\n- Kết quả và xếp hạng công bố khi đóng phòng thi"]);
        foreach ($hard as $i => $q) insert('exam_questions', ['exam_id' => $e3, 'question_id' => $q, 'sort_order' => $i + 1]);
        insert('exam_classes', ['exam_id' => $e3, 'class_id' => $hsg['id']]);
    }
}

/** Phiên bản 11: nhiều nguồn AI (tự đổi khóa / hạ model khi hết lượt), giáo viên AI (soạn khóa học, kịch bản dạy từng bước), trợ lý điều hành */
function migrate_v11(): void
{
    $db = db();
    $db->exec("CREATE TABLE IF NOT EXISTS ai_providers (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        label VARCHAR(80) NOT NULL,
        kind ENUM('gemini','openai','compat') NOT NULL DEFAULT 'gemini',
        api_key TEXT NULL,
        base VARCHAR(300) NULL,
        model VARCHAR(120) NOT NULL,
        fallback VARCHAR(500) NULL,
        priority INT NOT NULL DEFAULT 10,
        enabled TINYINT(1) NOT NULL DEFAULT 1,
        paid TINYINT(1) NOT NULL DEFAULT 0,
        cooldown_until DATETIME NULL,
        state TEXT NULL,
        last_error VARCHAR(255) NULL,
        last_ok_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_ap_pri (enabled, priority)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!column_exists('ai_logs', 'provider_id')) $db->exec('ALTER TABLE ai_logs ADD provider_id INT UNSIGNED NULL, ADD model VARCHAR(120) NULL, ADD KEY idx_al_prov (provider_id, created_at)');
    // Chuyển khóa AI đang dùng (bản cũ chỉ có 1 khóa) vào danh sách nguồn AI
    if (!(int)val('SELECT COUNT(*) FROM ai_providers')) {
        $prov = setting('ai_provider', 'gemini');
        $key = setting('ai_key');
        if ($prov === 'gemini' && $key !== '') {
            insert('ai_providers', ['label' => 'Gemini miễn phí 1', 'kind' => 'gemini', 'api_key' => $key, 'base' => setting('ai_gemini_base') ?: null, 'model' => setting('ai_model') ?: 'gemini-flash-latest', 'priority' => 10]);
        } elseif ($prov === 'openai' && setting('ai_base') !== '') {
            insert('ai_providers', ['label' => 'Máy chủ AI', 'kind' => str_contains(setting('ai_base'), 'api.openai.com') ? 'openai' : 'compat', 'api_key' => $key ?: null, 'base' => setting('ai_base'), 'model' => setting('ai_model') ?: 'llama3.1', 'priority' => 10]);
        }
    }
    // Giáo viên AI
    if (!column_exists('lessons', 'ai_script')) $db->exec("ALTER TABLE lessons ADD ai_script MEDIUMTEXT NULL, ADD ai_review ENUM('none','pending','approved') NOT NULL DEFAULT 'none', ADD ai_objectives TEXT NULL");
    if (!column_exists('courses', 'ai_plan')) $db->exec("ALTER TABLE courses ADD ai_plan MEDIUMTEXT NULL, ADD ai_status ENUM('none','outline','review_outline','generating','review','done') NOT NULL DEFAULT 'none'");
    $db->exec("CREATE TABLE IF NOT EXISTS ai_jobs (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        course_id INT UNSIGNED NULL,
        lesson_id INT UNSIGNED NULL,
        kind VARCHAR(20) NOT NULL,
        status ENUM('pending','running','done','error') NOT NULL DEFAULT 'pending',
        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
        error VARCHAR(255) NULL,
        created_by INT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_aj (status, id),
        KEY idx_aj_course (course_id),
        CONSTRAINT fk_aj_course FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
        CONSTRAINT fk_aj_lesson FOREIGN KEY (lesson_id) REFERENCES lessons(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS ai_tutor_sessions (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        lesson_id INT UNSIGNED NOT NULL,
        step SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
        alt_check TEXT NULL,
        history MEDIUMTEXT NULL,
        first_ok SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        wrong SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        state ENUM('learning','done') NOT NULL DEFAULT 'learning',
        started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        finished_at DATETIME NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_ts (user_id, lesson_id),
        CONSTRAINT fk_ts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_ts_lesson FOREIGN KEY (lesson_id) REFERENCES lessons(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS ai_step_log (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        lesson_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        step SMALLINT UNSIGNED NOT NULL,
        correct TINYINT(1) NOT NULL,
        alt TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_sl (lesson_id, step),
        CONSTRAINT fk_sl_lesson FOREIGN KEY (lesson_id) REFERENCES lessons(id) ON DELETE CASCADE,
        CONSTRAINT fk_sl_user2 FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Trợ lý điều hành: lịch sử hội thoại và các thao tác chờ xác nhận
    $db->exec("CREATE TABLE IF NOT EXISTS ai_agent_msgs (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        role ENUM('user','assistant','tool') NOT NULL,
        body MEDIUMTEXT NOT NULL,
        actions TEXT NULL,
        status ENUM('none','pending','done','cancelled') NOT NULL DEFAULT 'none',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_am (user_id, id),
        CONSTRAINT fk_am_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}


/* ---------- v12: trung tâm học online — ghi danh tự do, bán khóa học, mã giảm giá ---------- */
function migrate_v12(): void
{
    $db = db();
    if (!column_exists('courses', 'price')) $db->exec("ALTER TABLE courses ADD price INT UNSIGNED NOT NULL DEFAULT 0, ADD sale_price INT UNSIGNED NULL,
        ADD listed TINYINT(1) NOT NULL DEFAULT 0, ADD cover VARCHAR(255) NULL, ADD outcomes TEXT NULL, ADD audience VARCHAR(255) NULL,
        ADD access_days INT UNSIGNED NOT NULL DEFAULT 0, ADD featured TINYINT(1) NOT NULL DEFAULT 0, ADD KEY idx_co_listed (listed, status)");
    if (!column_exists('users', 'bio')) $db->exec('ALTER TABLE users ADD bio VARCHAR(500) NULL');
    if (!column_exists('lessons', 'is_preview')) $db->exec('ALTER TABLE lessons ADD is_preview TINYINT(1) NOT NULL DEFAULT 0');
    $db->exec("CREATE TABLE IF NOT EXISTS enrollments (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        course_id INT UNSIGNED NOT NULL,
        source ENUM('free','paid','admin') NOT NULL DEFAULT 'free',
        order_id INT UNSIGNED NULL,
        expires_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_enr (user_id, course_id),
        KEY idx_enr_course (course_id),
        CONSTRAINT fk_enr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_enr_course FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS coupons (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(30) NOT NULL,
        percent TINYINT UNSIGNED NOT NULL DEFAULT 0,
        amount_off INT UNSIGNED NOT NULL DEFAULT 0,
        course_id INT UNSIGNED NULL,
        max_uses INT UNSIGNED NOT NULL DEFAULT 0,
        used INT UNSIGNED NOT NULL DEFAULT 0,
        expires_at DATETIME NULL,
        active TINYINT(1) NOT NULL DEFAULT 1,
        note VARCHAR(160) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_coupon (code),
        CONSTRAINT fk_coupon_course FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS orders (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(20) NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        course_id INT UNSIGNED NOT NULL,
        list_price INT UNSIGNED NOT NULL DEFAULT 0,
        discount INT UNSIGNED NOT NULL DEFAULT 0,
        amount INT UNSIGNED NOT NULL DEFAULT 0,
        coupon_id INT UNSIGNED NULL,
        status ENUM('pending','paid','cancelled') NOT NULL DEFAULT 'pending',
        method VARCHAR(20) NOT NULL DEFAULT 'bank',
        paid_amount INT UNSIGNED NULL,
        bank_ref VARCHAR(120) NULL,
        confirmed_by INT UNSIGNED NULL,
        note VARCHAR(255) NULL,
        paid_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_order_code (code),
        KEY idx_order_status (status, created_at),
        KEY idx_order_user (user_id),
        CONSTRAINT fk_order_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_order_course FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS course_reviews (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        course_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        rating TINYINT UNSIGNED NOT NULL,
        body TEXT NULL,
        hidden TINYINT(1) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_review (course_id, user_id),
        CONSTRAINT fk_rev_course FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
        CONSTRAINT fk_rev_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS ai_advisor_log (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        sid VARCHAR(64) NOT NULL,
        user_id INT UNSIGNED NULL,
        ip VARCHAR(45) NULL,
        question TEXT NOT NULL,
        answer TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_adv_sid (sid, created_at),
        KEY idx_adv_ip (ip, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Học viên đã học qua lớp giữ nguyên quyền; từ nay khóa học được mở bán/ghi danh tự do
    foreach (['store_enabled' => '1', 'sell_enabled' => '0', 'open_signup' => '1', 'bank_bin' => '', 'bank_account' => '', 'bank_holder' => '', 'pay_prefix' => 'HLS', 'pay_hook_key' => ''] as $k => $v) {
        q('INSERT IGNORE INTO settings (skey, svalue) VALUES (?, ?)', [$k, $v]);
    }
}

function seed_demo_v12(): void
{
    // Mở bán các khóa học demo đã xuất bản: một nửa miễn phí, một nửa có phí; bài đầu mỗi khóa cho học thử
    $i = 0;
    foreach (rows("SELECT id, title FROM courses WHERE status = 'published' ORDER BY id") as $co) {
        $paid = $i % 2 === 1;
        $price = $paid ? [299000, 399000, 499000, 199000][$i % 4] : 0;
        update('courses', ['listed' => 1, 'price' => $price, 'sale_price' => $paid && $i % 3 === 0 ? (int)round($price * 0.7 / 1000) * 1000 : null, 'featured' => $i < 3 ? 1 : 0,
            'outcomes' => "Nắm chắc kiến thức trọng tâm theo chương trình\nLuyện tập có chấm điểm tự động\nHọc cùng thầy AI, hỏi bất cứ lúc nào"], 'id = ?', [$co['id']]);
        $first = val("SELECT l.id FROM lessons l JOIN chapters ch ON ch.id = l.chapter_id WHERE ch.course_id = ? AND l.status = 'published' AND l.type <> 'quiz' ORDER BY ch.sort_order, ch.id, l.sort_order, l.id LIMIT 1", [$co['id']]);
        if ($first) q('UPDATE lessons SET is_preview = 1 WHERE id = ?', [$first]);
        $i++;
    }
    q("INSERT INTO coupons (code, percent, note) VALUES ('CHAOMUNG', 20, 'Giảm 20% cho học viên mới') ON DUPLICATE KEY UPDATE code = code");
}


/* ---------- v13: nhập đề thông minh, AI khoanh lỗi trên ảnh bài làm ---------- */
function migrate_v13(): void
{
    $db = db();
    $db->exec("CREATE TABLE IF NOT EXISTS qimport_drafts (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        name VARCHAR(200) NOT NULL,
        meta TEXT NULL,
        data MEDIUMTEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY idx_qd_user (user_id, id),
        CONSTRAINT fk_qd_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!column_exists('assignment_submissions', 'ai_marks')) $db->exec('ALTER TABLE assignment_submissions ADD ai_marks MEDIUMTEXT NULL');
    if (!column_exists('assignments', 'ai_check')) $db->exec('ALTER TABLE assignments ADD ai_check TINYINT(1) NOT NULL DEFAULT 1');
}

/* ---------- v14: học liệu Toán 1–12 soạn sẵn, ẩn khóa học demo khỏi trang công khai ---------- */
function migrate_v14(): void
{
    q("UPDATE courses co LEFT JOIN users u ON u.id = co.teacher_id SET co.listed = 0, co.featured = 0
        WHERE u.email LIKE '%@demo.edtech.vn' OR co.title LIKE 'Khóa thử nghiệm%' OR co.title = 'Toán 9 cùng thầy AI'");
}

/* ---------- v15: dọn dữ liệu mẫu (tài khoản demo, lớp, khóa thử nghiệm), tắt đăng nhập nhanh ---------- */
function migrate_v15(): void
{
    set_setting('demo_mode', '0');
    // Chỉ dọn khi đã có tài khoản quản trị thật, để không ai bị khóa ngoài hệ thống
    $realAdmin = (int)val("SELECT COUNT(*) FROM users WHERE role = 'admin' AND status = 'active' AND email NOT LIKE '%@demo.edtech.vn'");
    $demo = array_map('intval', array_column(rows("SELECT id FROM users WHERE email LIKE '%@demo.edtech.vn'"), 'id'));
    if (!$realAdmin) return;
    $packIds = array_map('intval', array_column(rows("SELECT svalue FROM settings WHERE skey LIKE 'pack:%'"), 'svalue'));
    $junk = rows("SELECT co.id FROM courses co LEFT JOIN users t ON t.id = co.teacher_id
                  WHERE t.email LIKE '%@demo.edtech.vn' OR co.title LIKE 'Khóa thử nghiệm%' OR co.title = 'Toán 9 cùng thầy AI'");
    $junk = array_values(array_diff(array_map('intval', array_column($junk, 'id')), $packIds));
    if (!$demo && !$junk) return;
    try { backup_create(false, 'truoc-khi-don-du-lieu-mau'); } catch (Throwable $e) { log_error($e); return; } // không sao lưu được thì không xóa
    $db = db();
    $db->beginTransaction();
    try {
        if ($junk) q('DELETE FROM courses WHERE id IN (' . in_list($junk) . ')', $junk);
        if ($demo) {
            $in = in_list($demo);
            q("DELETE FROM classes WHERE teacher_id IN ($in)", $demo);
            q("DELETE FROM exams WHERE owner_id IN ($in)", $demo);
            q("DELETE FROM placement_tests WHERE owner_id IN ($in)", $demo);
            q("DELETE FROM questions WHERE owner_id IN ($in) AND id NOT IN (SELECT question_id FROM lesson_questions)", $demo);
            q("DELETE FROM users WHERE id IN ($in)", $demo);
        }
        q("DELETE FROM coupons WHERE code = 'CHAOMUNG'");
        q("DELETE FROM questions WHERE owner_id IS NULL AND id NOT IN (SELECT question_id FROM lesson_questions) AND id NOT IN (SELECT question_id FROM exam_questions) AND id NOT IN (SELECT question_id FROM placement_questions)");
        $db->commit();
    } catch (Throwable $e) {
        $db->rollBack();
        log_error($e);
    }
}

/** Phiên bản 16: dạy học thích ứng — kỹ năng, mức thành thạo, nhật ký trả lời, lịch ôn tập */
function migrate_v16(): void
{
    $db = db();
    $db->exec("CREATE TABLE IF NOT EXISTS skills (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        subject_id INT UNSIGNED NULL,
        grade_id INT UNSIGNED NULL,
        name VARCHAR(160) NOT NULL,
        skey VARCHAR(160) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_skill (subject_id, grade_id, skey),
        KEY idx_skill_key (skey)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS skill_mastery (
        user_id INT UNSIGNED NOT NULL,
        skill_id INT UNSIGNED NOT NULL,
        mastery DECIMAL(4,3) NOT NULL DEFAULT 0.350,
        n INT UNSIGNED NOT NULL DEFAULT 0,
        n_correct DECIMAL(8,3) NOT NULL DEFAULT 0,
        box TINYINT UNSIGNED NOT NULL DEFAULT 0,
        due_at DATETIME NULL,
        last_at DATETIME NULL,
        PRIMARY KEY (user_id, skill_id),
        KEY idx_sm_skill (skill_id),
        KEY idx_sm_due (user_id, due_at),
        CONSTRAINT fk_sm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_sm_skill FOREIGN KEY (skill_id) REFERENCES skills(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS learn_events (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        question_id INT UNSIGNED NOT NULL,
        skill_id INT UNSIGNED NULL,
        source VARCHAR(16) NOT NULL,
        ref VARCHAR(64) NULL,
        score DECIMAL(4,3) NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_le_ref (ref),
        KEY idx_le_user (user_id, created_at),
        KEY idx_le_q (question_id),
        KEY idx_le_skill (skill_id, user_id),
        CONSTRAINT fk_le_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_le_q FOREIGN KEY (question_id) REFERENCES questions(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!column_exists('questions', 'skill_id')) $db->exec('ALTER TABLE questions ADD skill_id INT UNSIGNED NULL AFTER topic, ADD KEY idx_q_skill (skill_id)');
    // Tính hồ sơ năng lực từ các bài đã làm trước đây
    @set_time_limit(240);
    try {
        foreach ([['quiz', 'quiz_attempts'], ['exam', 'exam_attempts'], ['placement', 'placement_attempts']] as [$src, $tbl]) {
            $atts = rows("SELECT a.* FROM $tbl a JOIN users u ON u.id = a.user_id AND u.role = 'student' WHERE a.submitted_at IS NOT NULL ORDER BY a.submitted_at LIMIT 3000");
            foreach ($atts as $a) {
                $layout = json_decode((string)$a['layout'], true) ?: [];
                $ids = array_column($layout, 'q');
                if (!$ids) continue;
                $qs = [];
                foreach (rows('SELECT * FROM questions WHERE id IN (' . in_list($ids) . ')', $ids) as $q) $qs[$q['id']] = $q;
                mastery_from_attempt($src, (int)$a['id'], (int)$a['user_id'], $layout, $qs, json_decode((string)$a['answers'], true) ?: [], json_decode((string)($a['marks'] ?? ''), true) ?: []);
            }
        }
    } catch (Throwable $e) { log_error($e); }
}

/** Phiên bản 18: đoạn văn / bài nghe dùng chung cho nhiều câu, câu hỏi nói (thu âm) — luyện thi chứng chỉ */
function migrate_v18(): void
{
    $db = db();
    $db->exec("CREATE TABLE IF NOT EXISTS passages (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        owner_id INT UNSIGNED NULL,
        subject_id INT UNSIGNED NULL,
        grade_id INT UNSIGNED NULL,
        title VARCHAR(160) NOT NULL,
        kind ENUM('text','audio') NOT NULL DEFAULT 'text',
        content MEDIUMTEXT NULL,
        audio_url VARCHAR(255) NULL,
        transcript MEDIUMTEXT NULL,
        play_limit TINYINT UNSIGNED NOT NULL DEFAULT 2,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL,
        KEY idx_pa_owner (owner_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!column_exists('questions', 'passage_id')) $db->exec('ALTER TABLE questions ADD passage_id INT UNSIGNED NULL AFTER skill_id, ADD KEY idx_q_passage (passage_id)');
    $db->exec("ALTER TABLE questions MODIFY type ENUM('single','multiple','truefalse','short','essay','code','speaking') NOT NULL DEFAULT 'single'");
}

/** v19: mức độ nhận thức + gợi ý cho câu hỏi, báo lỗi câu hỏi, giao luyện chủ điểm */
function migrate_v19(): void
{
    $db = db();
    if (!column_exists('questions', 'cog_level')) $db->exec("ALTER TABLE questions ADD cog_level ENUM('nb','th','vd','vdc') NULL AFTER difficulty");
    if (!column_exists('questions', 'hint')) $db->exec('ALTER TABLE questions ADD hint TEXT NULL AFTER explanation');
    $db->exec("CREATE TABLE IF NOT EXISTS question_reports (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        question_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NULL,
        reason ENUM('answer','content','unclear','other') NOT NULL DEFAULT 'other',
        note VARCHAR(500) NULL,
        source VARCHAR(16) NULL,
        status ENUM('open','resolved') NOT NULL DEFAULT 'open',
        reply VARCHAR(500) NULL,
        resolved_by INT UNSIGNED NULL,
        resolved_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_qr_q (question_id),
        KEY idx_qr_status (status, created_at),
        CONSTRAINT fk_qr_q FOREIGN KEY (question_id) REFERENCES questions(id) ON DELETE CASCADE,
        CONSTRAINT fk_qr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!column_exists('assignments', 'practice_cfg')) $db->exec('ALTER TABLE assignments ADD practice_cfg TEXT NULL AFTER rubric');
}

/** v20: đề tự luyện — học sinh tự tạo đề từ ngân hàng câu hỏi (đề riêng, không lẫn với đề thầy cô giao) */
function migrate_v20(): void
{
    $db = db();
    $db->exec("ALTER TABLE exams MODIFY audience ENUM('grade','classes','self') NOT NULL DEFAULT 'grade'");
    if (!column_exists('exams', 'self_cfg')) $db->exec('ALTER TABLE exams ADD self_cfg TEXT NULL AFTER block_copy');
}

/** v21: mô hình người học 6 chiều — phiếu tự khai, phản hồi cảm xúc sau mỗi bài, phương án thích ứng giáo viên giao riêng */
function migrate_v21(): void
{
    $db = db();
    $db->exec("CREATE TABLE IF NOT EXISTS learner_profiles (
        user_id INT UNSIGNED NOT NULL PRIMARY KEY,
        goal VARCHAR(20) NULL,
        daily_min SMALLINT UNSIGNED NULL,
        prefer VARCHAR(20) NULL,
        when_stuck VARCHAR(20) NULL,
        pace VARCHAR(10) NULL,
        motivation TINYINT UNSIGNED NULL,
        note VARCHAR(300) NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        CONSTRAINT fk_lrn_prof_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS learner_checkins (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        source VARCHAR(16) NOT NULL,
        ref_id INT UNSIGNED NULL,
        title VARCHAR(160) NULL,
        mood TINYINT UNSIGNED NOT NULL,
        difficulty TINYINT UNSIGNED NULL,
        note VARCHAR(300) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_lc (user_id, source, ref_id),
        KEY idx_lc_user (user_id, created_at),
        CONSTRAINT fk_lrn_ck_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS adapt_actions (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        student_id INT UNSIGNED NOT NULL,
        teacher_id INT UNSIGNED NULL,
        class_id INT UNSIGNED NULL,
        branch ENUM('content','task','support') NOT NULL,
        need VARCHAR(40) NOT NULL,
        title VARCHAR(200) NOT NULL,
        message VARCHAR(600) NULL,
        skill_id INT UNSIGNED NULL,
        lesson_id INT UNSIGNED NULL,
        target_n SMALLINT UNSIGNED NULL,
        m_before DECIMAL(4,3) NULL,
        status ENUM('open','done','closed') NOT NULL DEFAULT 'open',
        done_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_aa_student (student_id, status),
        KEY idx_aa_class (class_id, created_at),
        CONSTRAINT fk_lrn_act_student FOREIGN KEY (student_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_lrn_act_teacher FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** v22: dạy trực tuyến — lịch buổi học, phòng học video nhúng trong web, điểm danh, nhật ký buổi học */
function migrate_v22(): void
{
    $db = db();
    $db->exec("CREATE TABLE IF NOT EXISTS live_sessions (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        class_id INT UNSIGNED NOT NULL,
        teacher_id INT UNSIGNED NULL,
        title VARCHAR(160) NOT NULL,
        starts_at DATETIME NOT NULL,
        duration_min SMALLINT UNSIGNED NOT NULL DEFAULT 90,
        status ENUM('scheduled','done','cancelled') NOT NULL DEFAULT 'scheduled',
        room VARCHAR(40) NOT NULL,
        series VARCHAR(16) NULL,
        started_at DATETIME NULL,
        ended_at DATETIME NULL,
        content TEXT NULL,
        homework TEXT NULL,
        note TEXT NULL,
        reported_at DATETIME NULL,
        reminded TINYINT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_live_class (class_id, starts_at),
        KEY idx_live_start (starts_at, status),
        CONSTRAINT fk_live_sess_class FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE,
        CONSTRAINT fk_live_sess_teacher FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $db->exec("CREATE TABLE IF NOT EXISTS live_attendance (
        session_id INT UNSIGNED NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        first_join DATETIME NULL,
        last_seen DATETIME NULL,
        seconds INT UNSIGNED NOT NULL DEFAULT 0,
        status ENUM('present','late','absent','excused') NULL,
        comment VARCHAR(600) NULL,
        PRIMARY KEY (session_id, user_id),
        KEY idx_live_att_user (user_id),
        CONSTRAINT fk_live_att_sess FOREIGN KEY (session_id) REFERENCES live_sessions(id) ON DELETE CASCADE,
        CONSTRAINT fk_live_att_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** v23: sổ quan tâm học sinh — giáo viên ghi lại đã hỏi han, gọi phụ huynh, gặp riêng… */
function migrate_v23(): void
{
    db()->exec("CREATE TABLE IF NOT EXISTS care_notes (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        student_id INT UNSIGNED NOT NULL,
        author_id INT UNSIGNED NULL,
        kind ENUM('talk','message','parent','meet','support','other') NOT NULL DEFAULT 'talk',
        note VARCHAR(600) NULL,
        state VARCHAR(16) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_care_student (student_id, created_at),
        CONSTRAINT fk_care_student FOREIGN KEY (student_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_care_author FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** Phiếu tự đánh giá của sinh viên (Phiếu A của đề tài): mỗi đợt T0 / T1 / T2 một bản trả lời */
function migrate_v24(): void
{
    db()->exec("CREATE TABLE IF NOT EXISTS survey_responses (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        form VARCHAR(8) NOT NULL DEFAULT 'A',
        wave VARCHAR(4) NOT NULL,
        answers MEDIUMTEXT NULL,
        scores TEXT NULL,
        alerts TEXT NULL,
        consent TINYINT(1) NULL,
        submitted_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uq_survey (user_id, form, wave),
        CONSTRAINT fk_survey_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** v25: thư mục câu hỏi (bộ câu hỏi) để nhập theo tệp và chọn nhanh khi soạn bài kiểm tra */
function migrate_v25(): void
{
    db()->exec("CREATE TABLE IF NOT EXISTS question_sets (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        owner_id INT UNSIGNED NULL,
        subject_id INT UNSIGNED NULL,
        name VARCHAR(160) NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_qset_owner (owner_id),
        CONSTRAINT fk_qset_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!column_exists('questions', 'set_id')) {
        db()->exec('ALTER TABLE questions ADD set_id INT UNSIGNED NULL AFTER passage_id, ADD KEY idx_q_set (set_id)');
        db()->exec('ALTER TABLE questions ADD CONSTRAINT fk_q_set FOREIGN KEY (set_id) REFERENCES question_sets(id) ON DELETE SET NULL');
    }
}

/** v26: lịch học trực tuyến lưu nháp trước, báo cho học sinh sau (announced_at = lúc đã báo) */
function migrate_v26(): void
{
    if (!column_exists('live_sessions', 'announced_at')) {
        db()->exec('ALTER TABLE live_sessions ADD announced_at DATETIME NULL AFTER reminded');
        db()->exec('UPDATE live_sessions SET announced_at = COALESCE(created_at, NOW())');
    }
}

/** Phiên bản 27: thay mã số, họ tên sinh viên thật trong ví dụ của học liệu bằng dữ liệu hư cấu */
function migrate_v27(): void
{
    q("UPDATE lessons SET content = REGEXP_REPLACE(REGEXP_REPLACE(content, '3120300260[0-9]{2}', '2611000001'), '\\'2611000001\\', \\'[^\\']*\\'', '\\'2611000001\\', \\'Nguyễn Văn An\\'') WHERE content REGEXP '3120300260[0-9]{2}'");
    q("UPDATE questions SET options = REGEXP_REPLACE(options, '3120300260[0-9]{2}', '2611000001') WHERE options REGEXP '3120300260[0-9]{2}'");
}

/** Phiên bản 28: thêm cấp “Đại học”; bản đại học có cả Năm 1–4 (sinh viên) và Lớp 6–12 (học sinh) để chọn khi đăng ký */
function migrate_v28(): void
{
    q("ALTER TABLE grades MODIFY level ENUM('tieu_hoc','thcs','thpt','dai_hoc') NOT NULL");
    q("UPDATE grades SET level = 'dai_hoc' WHERE name LIKE 'Năm %'");
    if (!is_uni()) return;
    $sort = 0;
    foreach (['Năm 1', 'Năm 2', 'Năm 3', 'Năm 4'] as $n) {
        $sort++;
        if (!val('SELECT 1 FROM grades WHERE name = ?', [$n])) insert('grades', ['name' => $n, 'level' => 'dai_hoc', 'sort_order' => $sort]);
    }
    foreach ([6 => 'thcs', 7 => 'thcs', 8 => 'thcs', 9 => 'thcs', 10 => 'thpt', 11 => 'thpt', 12 => 'thpt'] as $k => $lv) {
        if (!val('SELECT 1 FROM grades WHERE name = ?', ['Lớp ' . $k])) insert('grades', ['name' => 'Lớp ' . $k, 'level' => $lv, 'sort_order' => 10 + $k]);
    }
}

/** Phiên bản 29: tự xếp lớp theo cấp độ sau bài test đầu vào, đánh giá lại cấp độ hằng tuần, nhật ký chuyển lớp */
function migrate_v29(): void
{
    if (!column_exists('placement_tests', 'auto_class')) db()->exec('ALTER TABLE placement_tests ADD auto_class TINYINT(1) NOT NULL DEFAULT 1 AFTER th_tb, ADD readjust TINYINT(1) NOT NULL DEFAULT 1 AFTER auto_class');
    db()->exec("CREATE TABLE IF NOT EXISTS class_moves (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        subject_id INT UNSIGNED NULL,
        from_class_id INT UNSIGNED NULL,
        to_class_id INT UNSIGNED NULL,
        from_level ENUM('gioi','kha','tb','yeu') NULL,
        to_level ENUM('gioi','kha','tb','yeu') NULL,
        by_user_id INT UNSIGNED NULL,
        reason VARCHAR(255) NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_cm_user (user_id, subject_id, created_at),
        KEY idx_cm_to (to_class_id),
        CONSTRAINT fk_cm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_cm_from FOREIGN KEY (from_class_id) REFERENCES classes(id) ON DELETE SET NULL,
        CONSTRAINT fk_cm_to FOREIGN KEY (to_class_id) REFERENCES classes(id) ON DELETE SET NULL,
        CONSTRAINT fk_cm_by FOREIGN KEY (by_user_id) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** Phiên bản 31: khóa học có ngày bắt đầu – kết thúc (hết hạn thì đóng, không học tiếp), tiêu chí và giấy chứng nhận hoàn thành */
function migrate_v31(): void
{
    if (!column_exists('courses', 'starts_at')) {
        db()->exec("ALTER TABLE courses ADD starts_at DATETIME NULL AFTER status, ADD ends_at DATETIME NULL AFTER starts_at,
                    ADD cert_on TINYINT(1) NOT NULL DEFAULT 1 AFTER ends_at, ADD cert_min_score DECIMAL(4,2) NOT NULL DEFAULT 5.00 AFTER cert_on,
                    ADD cert_min_progress TINYINT UNSIGNED NOT NULL DEFAULT 80 AFTER cert_min_score, ADD certs_issued_at DATETIME NULL AFTER cert_min_progress");
        // Khóa giao cho lớp: bắt đầu từ ngày tạo, kết thúc sau 10 tuần kể từ hôm nay (giáo viên chỉnh lại trong trang khóa học).
        // Khóa mở công khai (học viên tự ghi danh / mua) giữ nguyên không thời hạn, đã có "Thời hạn học" theo từng người.
        q("UPDATE courses SET starts_at = DATE(created_at), ends_at = CONCAT(DATE_ADD(CURDATE(), INTERVAL 10 WEEK), ' 23:59:00') WHERE listed = 0");
    }
    db()->exec("CREATE TABLE IF NOT EXISTS certificates (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(16) NOT NULL,
        user_id INT UNSIGNED NOT NULL,
        course_id INT UNSIGNED NULL,
        class_id INT UNSIGNED NULL,
        student_name VARCHAR(120) NOT NULL,
        course_title VARCHAR(160) NOT NULL,
        teacher_name VARCHAR(120) NULL,
        starts_at DATETIME NULL,
        ends_at DATETIME NULL,
        score DECIMAL(4,2) NOT NULL,
        rank_label VARCHAR(20) NOT NULL,
        progress TINYINT UNSIGNED NOT NULL DEFAULT 0,
        detail TEXT NULL,
        issued_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        issued_by INT UNSIGNED NULL,
        revoked_at DATETIME NULL,
        UNIQUE KEY uq_cert_code (code),
        UNIQUE KEY uq_cert_user_course (user_id, course_id),
        KEY idx_cert_course (course_id),
        CONSTRAINT fk_cert_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_cert_course FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE SET NULL,
        CONSTRAINT fk_cert_class FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/** Phiên bản 32 (Toán Thích Ứng): cờ bài toán thực tiễn, nguồn phân loại mức nhận thức, giấy ghi nhận nỗ lực, bậc giấy khen */
function migrate_v32(): void
{
    if (!column_exists('questions', 'real_life')) db()->exec('ALTER TABLE questions ADD real_life TINYINT(1) NOT NULL DEFAULT 0 AFTER cog_level, ADD cog_auto TINYINT(1) NOT NULL DEFAULT 0 AFTER real_life');
    if (!column_exists('courses', 'cert_participation')) db()->exec('ALTER TABLE courses ADD cert_participation TINYINT(1) NOT NULL DEFAULT 1 AFTER cert_min_progress');
    if (!column_exists('certificates', 'tier')) db()->exec("ALTER TABLE certificates ADD tier VARCHAR(20) NULL AFTER rank_label, ADD top_pct TINYINT UNSIGNED NULL AFTER tier");
    if (!column_exists('placement_tests', 'auto_class')) return;
}

/** Phiên bản 33: kho đề theo khóa học — loại đề (thường xuyên, giữa kì, cuối kì, đề thi), gắn với khóa học, đề làm thử miễn phí */
function migrate_v33(): void
{
    if (!column_exists('exams', 'cat')) db()->exec("ALTER TABLE exams ADD cat VARCHAR(8) NULL AFTER kind, ADD course_id INT UNSIGNED NULL AFTER grade_id, ADD free TINYINT(1) NOT NULL DEFAULT 0 AFTER cat, ADD KEY idx_exam_course (course_id, cat)");
}

/** Phiên bản 34: video bài giảng (slide + lời giảng, giọng đọc AI) cho từng bài học */
function migrate_v34(): void
{
    if (!column_exists('lessons', 'lecture')) db()->exec('ALTER TABLE lessons ADD lecture MEDIUMTEXT NULL AFTER content');
}

/**
 * Phiên bản 35: lộ trình mở khóa theo chương và học vượt.
 * courses.sequential: 0 = mở tự do, 1 = theo lộ trình (được học vượt theo trình độ), 2 = theo lộ trình nghiêm ngặt.
 * chapter_skips ghi mỗi lượt làm bài kiểm tra chương để vượt chương.
 */
function migrate_v35(): void
{
    db()->exec("CREATE TABLE IF NOT EXISTS chapter_skips (
        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id INT UNSIGNED NOT NULL,
        chapter_id INT UNSIGNED NOT NULL,
        lesson_id INT UNSIGNED NOT NULL,
        attempt_id INT UNSIGNED NULL,
        level_tag VARCHAR(8) NULL,
        need_pct TINYINT UNSIGNED NOT NULL DEFAULT 80,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_cs_user (user_id, chapter_id),
        CONSTRAINT fk_cs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        CONSTRAINT fk_cs_chapter FOREIGN KEY (chapter_id) REFERENCES chapters(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Khóa học dựng sẵn (Toán 9, Toán 12) chuyển sang học theo lộ trình
    q('UPDATE courses SET sequential = 1 WHERE listed = 1 AND sequential = 0');
}
