<?php
/**
 * Dữ liệu ban đầu: danh mục khối, môn học và (tùy chọn) dữ liệu dùng thử.
 * Được gọi bởi install.php sau khi tạo bảng.
 */
declare(strict_types=1);

function seed_catalog(string $siteName): void
{
    set_setting('site_name', $siteName);
    set_setting('demo_mode', '0');
    set_setting('google_client_id', '');
    set_setting('google_client_secret', '');

    if (is_uni() && !(int)val('SELECT COUNT(*) FROM grades')) {
        // Bản đại học: năm học của sinh viên thay cho khối lớp phổ thông
        for ($i = 1; $i <= 4; $i++) insert('grades', ['name' => 'Năm ' . $i, 'level' => 'thpt', 'sort_order' => $i]);
    }
    if (is_uni() && !(int)val('SELECT COUNT(*) FROM subjects')) {
        foreach ([['Tin học', '#17318A', 'monitor'], ['Toán', '#1D3B9A', 'calculator'], ['Tiếng Anh', '#0F6E8C', 'languages'], ['Khoa học giáo dục', '#9A2A5A', 'book']] as $i => [$n, $c, $ic])
            insert('subjects', ['name' => $n, 'color' => $c, 'icon' => $ic, 'sort_order' => $i + 1]);
    }
    if (!(int)val('SELECT COUNT(*) FROM grades')) {
        // Toán Thích Ứng: khối Tiểu học, THCS và THPT
        for ($i = 1; $i <= 12; $i++) {
            insert('grades', ['name' => 'Lớp ' . $i, 'level' => $i <= 5 ? 'tieu_hoc' : ($i <= 9 ? 'thcs' : 'thpt'), 'sort_order' => $i]);
        }
    }
    if (!(int)val('SELECT COUNT(*) FROM subjects')) {
        // Toán Thích Ứng: chỉ một môn Toán
        insert('subjects', ['name' => 'Toán', 'color' => '#1E3A8A', 'icon' => 'calculator', 'sort_order' => 1]);
    }
}

function seed_demo(string $password): void
{
    set_setting('demo_mode', '1');
    $g = [];
    foreach (rows('SELECT id, name FROM grades') as $r) $g[$r['name']] = (int)$r['id'];
    $s = [];
    foreach (rows('SELECT id, name FROM subjects') as $r) $s[$r['name']] = (int)$r['id'];
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $palette = avatar_palette();

    $mk = function (string $name, string $local, string $role, ?string $grade = null, int $daysAgo = 60) use ($hash, $palette, $g): int {
        return insert('users', [
            'name' => $name, 'email' => $local . '@demo.local', 'password_hash' => $hash, 'role' => $role,
            'grade_id' => $grade ? ($g[$grade] ?? null) : null, 'avatar_color' => $palette[crc32($local) % count($palette)],
            'link_code' => $role === 'student' ? unique_code('users', 'link_code', 8) : null,
            'created_at' => date('Y-m-d H:i:s', strtotime("-$daysAgo days")),
            'last_login_at' => date('Y-m-d H:i:s', strtotime('-' . random_int(1, 70) . ' hours')),
        ]);
    };

    /* ---------- Tài khoản ---------- */
    $admin = $mk('Quản trị Demo', 'quantri', 'admin');
    $ha = $mk('Trần Thu Hà', 'co.ha', 'teacher');
    $chau = $mk('Lê Minh Châu', 'co.chau', 'teacher');
    $long = $mk('Phạm Đức Long', 'thay.long', 'teacher');
    $an = $mk('Nguyễn Văn An', 'thay.an', 'teacher');
    $khoa = $mk('Nguyễn Minh Khoa', 'minhkhoa', 'student', 'Lớp 9', 40);
    $names9 = ['Trần Gia Bảo', 'Lê Thu Trang', 'Phạm Đức Huy', 'Vũ Ngọc Mai', 'Đỗ Khánh Linh', 'Hoàng Quốc Anh', 'Bùi Bảo Ngọc',
               'Ngô Hoàng Nam', 'Đặng Phương Thảo', 'Lý Tuấn Kiệt', 'Mai Hà My', 'Trịnh Minh Đức'];
    $class9 = [$khoa];
    foreach ($names9 as $i => $n) $class9[] = $mk($n, 'hs9.' . ($i + 1), 'student', 'Lớp 9', random_int(20, 50));
    $class8 = [];
    foreach (['Nguyễn Hải Đăng', 'Phan Thùy Dương', 'Lê Bảo Châu', 'Trần Nhật Minh', 'Võ Gia Hân', 'Đinh Quang Vinh'] as $i => $n) $class8[] = $mk($n, 'hs8.' . ($i + 1), 'student', 'Lớp 8', random_int(15, 40));
    $class4 = [];
    foreach (['Nguyễn An Nhiên', 'Trần Minh Tâm', 'Phạm Bảo Anh', 'Lê Gia Huy', 'Hồ Ngọc Diệp'] as $i => $n) $class4[] = $mk($n, 'hs4.' . ($i + 1), 'student', 'Lớp 4', random_int(15, 40));
    $class11 = [];
    foreach (['Đoàn Thanh Tùng', 'Nguyễn Khánh Vy', 'Phạm Hữu Phước', 'Trương Mỹ Linh'] as $i => $n) $class11[] = $mk($n, 'hs11.' . ($i + 1), 'student', 'Lớp 11', random_int(15, 40));
    $parent = $mk('Nguyễn Văn Bình', 'phuhuynh', 'parent');
    q('INSERT INTO parent_links (parent_id, student_id) VALUES (?, ?)', [$parent, $khoa]);

    /* ---------- Lớp ---------- */
    $mkClass = function (string $name, string $subj, string $grade, int $teacher, string $code, array $students, int $hsg = 0, string $desc = '') use ($s, $g): int {
        $id = insert('classes', ['name' => $name, 'subject_id' => $s[$subj] ?? null, 'grade_id' => $g[$grade] ?? null, 'teacher_id' => $teacher,
            'join_code' => $code, 'is_hsg' => $hsg, 'description' => $desc ?: null, 'created_at' => date('Y-m-d H:i:s', strtotime('-50 days'))]);
        foreach ($students as $i => $sid) insert('class_students', ['class_id' => $id, 'student_id' => $sid, 'joined_at' => date('Y-m-d H:i:s', strtotime('-' . (45 - $i) . ' days'))]);
        return $id;
    };
    $cToan = $mkClass('Toán 9A', 'Toán', 'Lớp 9', $ha, 'TOAN9A', $class9, 0, 'Lịch học: Thứ 2, 4, 6 · Tiết 2. Ôn thi vào lớp 10.');
    $cVan = $mkClass('Ngữ văn 9A', 'Ngữ văn', 'Lớp 9', $chau, 'VAN9A', $class9);
    $cAnh = $mkClass('Tiếng Anh 9A', 'Tiếng Anh', 'Lớp 9', $long, 'ANH9A', $class9);
    $cHsg = $mkClass('Bồi dưỡng HSG Toán 9', 'Toán', 'Lớp 9', $ha, 'HSGTOAN9', [$khoa, $class9[1], $class9[2], $class9[5], $class9[9]], 1, 'Đội tuyển học sinh giỏi Toán cấp quận. Học tối thứ 3 và thứ 5.');
    $cTin = $mkClass('Tin học 8A', 'Tin học', 'Lớp 8', $an, 'TIN8A', $class8);
    $cTv = $mkClass('Tiếng Việt 4B', 'Tiếng Việt', 'Lớp 4', $chau, 'TV4B', $class4);
    $cHoa = $mkClass('Hóa học 11A1', 'Hóa học', 'Lớp 11', $an, 'HOA11A1', $class11);

    /* ---------- Khóa học, chương, bài ---------- */
    $mkCourse = function (string $title, string $subj, string $grade, int $teacher, string $desc, array $chapters, array $classIds, string $status = 'published') use ($s, $g): int {
        $cid = insert('courses', ['title' => $title, 'subject_id' => $s[$subj] ?? null, 'grade_id' => $g[$grade] ?? null, 'teacher_id' => $teacher,
            'description' => $desc, 'status' => $status, 'created_at' => date('Y-m-d H:i:s', strtotime('-40 days'))]);
        $age = 38;
        foreach ($chapters as $ci => [$chTitle, $lessons]) {
            $chid = insert('chapters', ['course_id' => $cid, 'title' => $chTitle, 'sort_order' => $ci + 1]);
            foreach ($lessons as $li => $l) {
                $age = max(0, $age - random_int(2, 5));
                insert('lessons', [
                    'chapter_id' => $chid, 'title' => $l[0], 'type' => $l[1], 'media_url' => $l['url'] ?? null,
                    'file_path' => $l['file'] ?? null, 'file_name' => $l['fname'] ?? null, 'content' => $l[2] ?? '',
                    'duration_min' => $l[3] ?? 0, 'sort_order' => $li + 1, 'status' => $l['status'] ?? 'published',
                    'created_at' => date('Y-m-d H:i:s', strtotime("-$age days -" . random_int(1, 20) . ' hours')),
                ]);
            }
        }
        foreach ($classIds as $cl) insert('class_courses', ['class_id' => $cl, 'course_id' => $cid]);
        return $cid;
    };

    $mkCourse('Toán 9 · Đại số', 'Toán', 'Lớp 9', $ha,
        "Khóa học bám sát chương trình Toán 9, tập trung vào phần Đại số.\n\n- Căn bậc hai và hằng đẳng thức\n- Hệ hai phương trình bậc nhất hai ẩn\n- Hàm số y = ax²\n\nMỗi chương có video, slide, bài đọc và phiếu bài tập.",
        [
            ['Chương 1 · Căn bậc hai', [
                ['Căn bậc hai và căn bậc hai số học', 'text', "## Định nghĩa\n\nCăn bậc hai của một số a không âm là số x sao cho **x² = a**.\n\n- Số dương a có đúng hai căn bậc hai là √a và −√a\n- Số 0 có đúng một căn bậc hai là 0\n- Số âm không có căn bậc hai\n\n## Căn bậc hai số học\n\nVới a ≥ 0, số √a được gọi là **căn bậc hai số học** của a.\n\nVí dụ: căn bậc hai số học của 16 là 4, căn bậc hai số học của 2 là √2 ≈ 1,414.", 10],
                ['Hằng đẳng thức √(A²) = |A|', 'text', "## Ghi nhớ\n\nVới mọi biểu thức A, ta có **√(A²) = |A|**.\n\n- Nếu A ≥ 0 thì √(A²) = A\n- Nếu A < 0 thì √(A²) = −A\n\nVí dụ: √((−5)²) = |−5| = 5.", 8],
            ]],
            ['Chương 2 · Hệ hai phương trình bậc nhất hai ẩn', [
                ['Giải hệ bằng phương pháp thế', 'video', "Xem video, sau đó tự giải lại ví dụ vào vở:\n\n- Rút x từ phương trình thứ hai\n- Thế vào phương trình thứ nhất\n- Kết luận nghiệm (3; 2)", 6, 'file' => 'uploads/demo/toan9-phuong-phap-the.mp4', 'fname' => 'Giai-he-phuong-phap-the.mp4'],
                ['Phương pháp cộng đại số', 'slide', "Đọc kỹ 5 slide. Chú ý điều kiện để cộng hoặc trừ từng vế.", 12, 'file' => 'uploads/demo/toan9-phuong-phap-cong.pdf', 'fname' => 'Phuong-phap-cong-dai-so.pdf'],
                ['Phiếu bài tập hệ phương trình', 'document', "Tải phiếu, làm vào vở và nộp cho cô vào buổi học sau.", 30, 'file' => 'uploads/demo/toan9-phieu-bai-tap.pdf', 'fname' => 'Phieu-bai-tap-he-phuong-trinh.pdf'],
                ['Giải bài toán bằng cách lập hệ phương trình', 'text', "## Các bước giải\n\n- Bước 1: Chọn ẩn, đặt điều kiện cho ẩn\n- Bước 2: Biểu diễn các đại lượng chưa biết theo ẩn\n- Bước 3: Lập hệ phương trình và giải\n- Bước 4: Đối chiếu điều kiện, trả lời\n\n## Ví dụ\n\nTổng hai số là 25, hiệu của chúng là 7. Gọi hai số là x và y (x > y), ta có hệ x + y = 25 và x − y = 7, suy ra **x = 16, y = 9**.", 15],
            ]],
            ['Chương 3 · Hàm số y = ax²', [
                ['Tính chất của hàm số y = ax²', 'text', "## Tính chất\n\n- Nếu a > 0: hàm số nghịch biến khi x < 0 và đồng biến khi x > 0\n- Nếu a < 0: hàm số đồng biến khi x < 0 và nghịch biến khi x > 0\n\nĐồ thị là một đường cong parabol đi qua gốc tọa độ, nhận trục Oy làm trục đối xứng.", 12],
                ['Vẽ đồ thị hàm số y = ax²', 'video', '', 14, 'status' => 'draft'],
            ]],
        ], [$cToan]);

    $mkCourse('Chuyên đề HSG Toán 9 · Số học', 'Toán', 'Lớp 9', $ha,
        "Chuyên đề nâng cao dành cho đội tuyển học sinh giỏi.\n\n- Chia hết và đồng dư\n- Số nguyên tố, ước chung lớn nhất\n- Phương trình nghiệm nguyên",
        [
            ['Chuyên đề 1 · Chia hết', [
                ['Tính chất chia hết và đồng dư', 'text', "## Đồng dư thức\n\nHai số nguyên a và b được gọi là đồng dư theo mô-đun m nếu **a − b chia hết cho m**, kí hiệu a ≡ b (mod m).\n\n- Có thể cộng, trừ, nhân hai đồng dư thức cùng mô-đun\n- Có thể nâng hai vế lên cùng một lũy thừa\n\nVí dụ: chứng minh 2^100 − 1 chia hết cho 3. Vì 2 ≡ −1 (mod 3) nên 2^100 ≡ 1 (mod 3).", 20],
                ['Bài tập chia hết nâng cao', 'text', "- Bài 1. Chứng minh n³ − n chia hết cho 6 với mọi số nguyên n\n- Bài 2. Tìm số dư khi chia 3^2026 cho 7\n- Bài 3. Chứng minh 7^n + 3n − 1 chia hết cho 9 với mọi n tự nhiên", 40],
            ]],
            ['Chuyên đề 2 · Phương trình nghiệm nguyên', [
                ['Phương pháp phân tích thành nhân tử', 'text', "Đưa phương trình về dạng **A · B = c** với c là hằng số, rồi xét các cặp ước của c.\n\nVí dụ: xy − x − y = 2 ⇔ (x − 1)(y − 1) = 3.", 25],
            ]],
        ], [$cHsg]);

    $mkCourse('Ngữ văn 9 · Truyện ngắn hiện đại', 'Ngữ văn', 'Lớp 9', $chau,
        "Đọc hiểu truyện ngắn Việt Nam hiện đại và rèn kỹ năng viết đoạn văn cảm nhận nhân vật.",
        [
            ['Bài 4 · Truyện ngắn', [
                ['Đặc điểm của truyện ngắn', 'slide', "Ghi lại bốn yếu tố của truyện ngắn vào vở.", 15, 'file' => 'uploads/demo/van9-truyen-ngan.pdf', 'fname' => 'Dac-diem-truyen-ngan.pdf'],
                ['Đọc hiểu văn bản: tình huống truyện', 'text', "## Tình huống truyện là gì?\n\nTình huống truyện là hoàn cảnh đặc biệt mà nhà văn tạo ra, nơi nhân vật bộc lộ rõ nhất tính cách và tâm trạng.\n\n## Câu hỏi gợi ý\n\n- Tình huống chính của truyện là gì?\n- Tình huống ấy có gì bất ngờ?\n- Qua tình huống, nhân vật hiện lên như thế nào?", 20],
                ['Viết đoạn văn cảm nhận nhân vật', 'text', "## Yêu cầu\n\nViết đoạn văn khoảng 200 chữ trình bày cảm nhận của em về một nhân vật trong truyện đã học.\n\n- Mở đoạn: giới thiệu nhân vật, ấn tượng chung\n- Thân đoạn: phân tích **2–3 chi tiết** tiêu biểu\n- Kết đoạn: ý nghĩa, liên hệ bản thân", 30],
            ]],
        ], [$cVan]);

    $mkCourse('Tiếng Anh 9 · Unit 1–3', 'Tiếng Anh', 'Lớp 9', $long,
        "Vocabulary, grammar and practice for Units 1–3 of the Grade 9 English textbook.",
        [
            ['Unit 1 · Local Community', [
                ['Vocabulary: community services', 'text', "## Key words\n\n- **artisan** (n): thợ thủ công\n- **community helper** (n): người phục vụ cộng đồng\n- **handicraft** (n): sản phẩm thủ công\n- **suburb** (n): vùng ngoại ô\n\n## Practice\n\nWrite 5 sentences about the community helpers in your neighbourhood.", 15],
                ['Grammar: phrasal verbs', 'text', "## Common phrasal verbs\n\n- **set up**: thành lập\n- **look around**: tham quan\n- **pass down**: truyền lại\n- **turn down**: từ chối\n\nExample: The craft has been **passed down** from generation to generation.", 15],
            ]],
            ['Unit 2 · City Life', [
                ['Reading: Life in a big city', 'text', "Read the passage and answer the questions.\n\nLiving in a big city has both advantages and disadvantages. There are more job opportunities and better facilities, but people often face **traffic jams** and **noise**.\n\n- What are two advantages of city life?\n- What problems do city residents often face?", 20],
            ]],
        ], [$cAnh]);

    $mkCourse('Tin học 8 · Lập trình Python cơ bản', 'Tin học', 'Lớp 8', $an,
        "Làm quen với ngôn ngữ lập trình Python: biến, câu lệnh điều kiện, vòng lặp.",
        [
            ['Chương 1 · Bắt đầu với Python', [
                ['Biến và kiểu dữ liệu', 'text', "## Biến\n\nBiến dùng để lưu giá trị. Ví dụ: **ten = \"An\"**, **tuoi = 13**.\n\n## Kiểu dữ liệu thường gặp\n\n- int: số nguyên\n- float: số thực\n- str: chuỗi ký tự\n- bool: đúng / sai", 15],
                ['Câu lệnh điều kiện if', 'text', "Cấu trúc:\n\n- **if** điều_kiện: các lệnh khi đúng\n- **else**: các lệnh khi sai\n\nBài tập: nhập điểm, in ra \"Đạt\" nếu điểm từ 5 trở lên.", 20],
                ['Vòng lặp for', 'text', "Vòng lặp **for i in range(1, 6)** lặp với i lần lượt bằng 1, 2, 3, 4, 5.\n\nBài tập: in bảng cửu chương 7.", 20],
            ]],
        ], [$cTin]);

    $mkCourse('Tiếng Việt 4 · Luyện từ và câu', 'Tiếng Việt', 'Lớp 4', $chau,
        "Luyện từ và câu cho học sinh lớp 4: danh từ, động từ, tính từ.",
        [
            ['Chủ điểm 1 · Từ loại', [
                ['Danh từ là gì?', 'text', "## Danh từ\n\nDanh từ là từ chỉ **người, vật, hiện tượng, khái niệm**.\n\n- Chỉ người: bạn, cô giáo, bác sĩ\n- Chỉ vật: bàn, ghế, quyển vở\n- Chỉ hiện tượng: mưa, gió, sấm\n\nEm hãy tìm 5 danh từ chỉ đồ vật trong lớp học.", 10],
                ['Động từ là gì?', 'text', "## Động từ\n\nĐộng từ là từ chỉ **hoạt động, trạng thái** của sự vật.\n\nVí dụ: chạy, nhảy, đọc, viết, vui, buồn.", 10],
            ]],
        ], [$cTv]);

    $mkCourse('Hóa học 11 · Nitơ – Photpho', 'Hóa học', 'Lớp 11', $an,
        "Đang soạn: tính chất của nitơ, amoniac, axit nitric và photpho.",
        [['Chương 2 · Nitơ', [['Tính chất của nitơ', 'text', 'Nội dung đang được cập nhật.', 15, 'status' => 'draft']]]], [$cHoa], 'draft');

    /* ---------- Tiến độ học và chuỗi ngày ---------- */
    $lessonsOf = fn(int $classId) => array_map('intval', array_column(rows(
        "SELECT l.id FROM class_courses cc JOIN courses co ON co.id = cc.course_id AND co.status = 'published' JOIN chapters ch ON ch.course_id = co.id
           JOIN lessons l ON l.chapter_id = ch.id AND l.status = 'published' WHERE cc.class_id = ? ORDER BY co.id, ch.sort_order, l.sort_order", [$classId]), 'id'));
    $complete = function (int $uid, array $lessonIds, float $ratio) {
        $n = (int)round(count($lessonIds) * $ratio);
        foreach (array_slice($lessonIds, 0, $n) as $i => $lid) {
            $when = date('Y-m-d H:i:s', strtotime('-' . max(0, ($n - $i) * 2 - random_int(0, 1)) . ' days -' . random_int(1, 10) . ' hours'));
            q('INSERT IGNORE INTO lesson_progress (user_id, lesson_id, completed_at, last_view_at) VALUES (?, ?, ?, ?)', [$uid, $lid, $when, $when]);
            q('INSERT IGNORE INTO study_days (user_id, day) VALUES (?, DATE(?))', [$uid, $when]);
        }
    };
    foreach ([$cToan => $class9, $cVan => $class9, $cAnh => $class9, $cTin => $class8, $cTv => $class4] as $cl => $sts) {
        $ls = $lessonsOf($cl);
        foreach ($sts as $sid) if ($sid !== $khoa) $complete($sid, $ls, random_int(15, 100) / 100);
    }
    // Minh Khoa: học đều, còn bài để "học tiếp"
    $complete($khoa, $lessonsOf($cToan), 0.5);
    $complete($khoa, $lessonsOf($cVan), 0.67);
    $complete($khoa, $lessonsOf($cAnh), 1.0);
    $complete($khoa, $lessonsOf($cHsg), 0.34);
    for ($d = 0; $d < 12; $d++) q('INSERT IGNORE INTO study_days (user_id, day) VALUES (?, CURDATE() - INTERVAL ? DAY)', [$khoa, $d]);
    // Hoạt động ngẫu nhiên 30 ngày cho biểu đồ quản trị
    foreach (array_merge($class9, $class8, $class4, $class11) as $sid) {
        for ($d = 0; $d < 30; $d++) {
            if (random_int(1, 100) <= 35 + (30 - $d)) q('INSERT IGNORE INTO study_days (user_id, day) VALUES (?, CURDATE() - INTERVAL ? DAY)', [$sid, $d]);
        }
    }

    /* ---------- Thông báo mẫu ---------- */
    $note = function (int $uid, string $kind, string $title, string $body, string $link, int $hoursAgo, int $read = 0) {
        insert('notifications', ['user_id' => $uid, 'kind' => $kind, 'title' => $title, 'body' => $body, 'link' => $link, 'is_read' => $read,
            'created_at' => date('Y-m-d H:i:s', strtotime("-$hoursAgo hours"))]);
    };
    $lesson = fn(string $t) => (int)val('SELECT id FROM lessons WHERE title = ?', [$t]);
    $note($khoa, 'lesson', 'Bài giảng mới: Giải bài toán bằng cách lập hệ phương trình', 'Toán 9 · Đại số · Bài đọc', url('lesson', ['id' => $lesson('Giải bài toán bằng cách lập hệ phương trình')]), 2);
    $note($khoa, 'lesson', 'Bài giảng mới: Viết đoạn văn cảm nhận nhân vật', 'Ngữ văn 9 · Truyện ngắn hiện đại', url('lesson', ['id' => $lesson('Viết đoạn văn cảm nhận nhân vật')]), 20);
    $note($khoa, 'class', 'Bạn đã được thêm vào lớp Bồi dưỡng HSG Toán 9', 'Cô Trần Thu Hà vừa thêm bạn vào đội tuyển.', url('class', ['id' => $cHsg]), 50, 1);
    $note($khoa, 'success', 'Phụ huynh đã liên kết với tài khoản của bạn', 'Nguyễn Văn Bình có thể xem tiến độ học tập của bạn.', url('profile'), 120, 1);
    $note($ha, 'class', 'Trịnh Minh Đức đã vào lớp Toán 9A', 'Tham gia bằng mã lớp.', url('t_class', ['id' => $cToan]), 5);
    $note($ha, 'info', 'Lớp Toán 9A có 3 học sinh chưa học tuần này', 'Xem bảng tiến độ để nhắc các em.', url('t_class', ['id' => $cToan]), 26);
    $note($parent, 'success', 'Minh Khoa vừa giữ chuỗi 12 ngày học liên tiếp', 'Con đang học rất đều đặn.', url('p_child', ['id' => $khoa]), 3);
    $note($admin, 'info', 'Chào mừng đến trang quản trị', 'Bắt đầu bằng việc nhập danh sách học sinh từ Excel.', url('a_import'), 1);
}
