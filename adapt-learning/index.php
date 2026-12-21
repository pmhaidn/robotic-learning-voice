<?php
/**
 * EdTech Việt Nam · Học liệu số
 * Điểm vào duy nhất của ứng dụng: index.php?p=<trang>, hoặc đường dẫn gọn /<trang> khi máy chủ bật viết lại đường dẫn (.htaccess)
 */
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';
// Bản đại học: đổi cách gọi trên giao diện (học sinh → sinh viên, giáo viên → giảng viên)
if (is_uni()) ob_start('uni_ob'); else ob_start('brand_ob');

$routes = [
    // Công khai
    'home'           => 'public/home.php',
    'login'          => 'public/login.php',
    'register'       => 'public/register.php',
    'forgot'         => 'public/forgot.php',
    'reset'          => 'public/reset.php',
    'logout'         => 'public/logout.php',
    'google'         => 'public/google.php',
    'google_cb'      => 'public/google_callback.php',
    // Chung
    'dashboard'      => 'common/dashboard.php',
    'notifications'  => 'common/notifications.php',
    'profile'        => 'common/profile.php',
    // Học sinh
    'classes'        => 'student/classes.php',
    'class'          => 'student/class.php',
    'learn'          => 'student/learn.php',
    'course'         => 'student/course.php',
    'lesson'         => 'student/lesson.php',
    'survey'         => 'student/survey.php',
    't_survey'       => 'teacher/survey.php',
    // Giáo viên
    't_classes'      => 'teacher/classes.php',
    't_class'        => 'teacher/class.php',
    't_levels'       => 'teacher/levels.php',
    't_courses'      => 'teacher/courses.php',
    't_course'       => 'teacher/course.php',
    't_lesson'       => 'teacher/lesson.php',
    't_questions'    => 'teacher/questions.php',
    't_question'     => 'teacher/question.php',
    't_passages'     => 'teacher/passages.php',
    't_passage'      => 'teacher/passage.php',
    'exam_print'     => 'teacher/exam_print.php',
    't_qimport'      => 'teacher/question_import.php',
    't_smartimport'  => 'teacher/smart_import.php',
    't_results'      => 'teacher/results.php',
    't_aigen'        => 'teacher/ai_generate.php',
    't_upload_image' => 'teacher/upload_image.php',
    'quiz'           => 'student/quiz.php',
    'placement'      => 'student/placement.php',
    't_placements'   => 'teacher/placements.php',
    't_placement'    => 'teacher/placement.php',
    'exams'          => 'student/exams.php',
    'exam'           => 'student/exam.php',
    't_exams'        => 'teacher/exams.php',
    't_exam'         => 'teacher/exam.php',
    'leaderboard'    => 'common/leaderboard.php',
    'assignments'    => 'student/assignments.php',
    'assignment'     => 'student/assignment.php',
    't_assignments'  => 'teacher/assignments.php',
    't_assignment'   => 'teacher/assignment.php',
    'hw_file'        => 'common/hw_file.php',
    'answer_photo'   => 'common/answer_photo.php',
    'answer_audio'   => 'common/answer_audio.php',
    'qhelp'          => 'common/qhelp.php',
    't_qreports'     => 'teacher/qreports.php',
    'board'          => 'common/board.php',
    // Phụ huynh
    'p_children'     => 'parent/children.php',
    'p_child'        => 'parent/child.php',
    // Quản trị
    'a_users'        => 'admin/users.php',
    'a_import'       => 'admin/import.php',
    'a_classes'      => 'admin/classes.php',
    'a_catalog'      => 'admin/catalog.php',
    'a_settings'     => 'admin/settings.php',
    'a_system'       => 'admin/system.php',
    'a_ai'           => 'admin/ai.php',
    'a_voice'        => 'admin/voice.php',
    'a_orders'       => 'admin/orders.php',
    't_aicourse'     => 'teacher/aicourse.php',
    'ai_learn'       => 'student/ailearn.php',
    // Trung tâm học online
    'catalog'        => 'public/catalog.php',
    'c'              => 'public/course.php',
    'preview'        => 'public/preview.php',
    'advisor'        => 'public/advisor.php',
    'privacy'        => 'public/privacy.php',
    'practice'       => 'student/practice.php',
    'skills'         => 'student/skills.php',
    'a_learning'     => 'admin/learning.php',
    'pay_hook'       => 'public/pay_hook.php',
    'checkout'       => 'student/checkout.php',
    'orders'         => 'student/orders.php',
    'agent'          => 'common/agent.php',
    'learner'        => 'common/learner.php',
    'schedule'       => 'common/schedule.php',
    'live'           => 'common/live.php',
    'care'           => 'common/care.php',
    'report'         => 'common/report.php',
    // Giấy chứng nhận: xem / in / xác thực (công khai theo mã), danh sách của học viên, bảng xét của giáo viên
    'cert'           => 'public/cert.php',
    'certs'          => 'student/certs.php',
    't_certs'        => 'teacher/certs.php',
];
// Bản đại học: trang chủ giới thiệu đề tài thay cho trang chủ trung tâm
if (is_uni()) $routes['home'] = 'public/home_uni.php';

$page = $_GET['p'] ?? 'home';
if (!is_string($page) || !isset($routes[$page])) {
    http_response_code(404);
    render_error(404, 'Trang bạn tìm không tồn tại hoặc đã được di chuyển.');
    exit;
}

// Đường dẫn cũ "index.php?p=practice&x=1" → đường dẫn gọn "practice?x=1" (chỉ khi máy chủ hỗ trợ, chỉ yêu cầu GET thường)
if (pretty_urls() && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && !is_ajax() && !in_array($page, ['google_cb', 'pay_hook'], true)) {
    $reqUri = (string)($_SERVER['REQUEST_URI'] ?? '');
    parse_str((string)parse_url($reqUri, PHP_URL_QUERY), $origQs);
    if (array_key_exists('p', $origQs) || preg_match('~/index\.php$~i', (string)parse_url($reqUri, PHP_URL_PATH))) {
        unset($origQs['p']);
        header('Location: ' . url($page, $origQs), true, 302);
        exit;
    }
}

try {
    // Kiểm tra CSDL đã sẵn sàng
    db();
    run_migrations();
    packs_check();
    // Chế độ bảo trì: chỉ quản trị viên vào được
    if (setting('maintenance') === '1' && !in_array($page, ['login', 'logout', 'google', 'google_cb', 'forgot', 'reset', 'pay_hook'], true) && (current_user()['role'] ?? '') !== 'admin') {
        http_response_code(503);
        header('Retry-After: 900');
        render_error(503, setting('maintenance_msg') ?: 'Hệ thống đang được nâng cấp, vui lòng quay lại sau ít phút.');
        exit;
    }
    // Tác vụ nền (gửi email, nhắc học) chạy kèm lượt truy cập nếu chưa cài lịch chạy cron.php
    register_shutdown_function(function () {
        try {
            if (is_uni()) while (ob_get_level()) ob_end_flush();
            // Email gấp (vào lớp ngay, đổi/hủy buổi học…): gửi luôn sau khi đã trả trang
            if (!empty($GLOBALS['MAIL_FLUSH'])) {
                // Có fastcgi_finish_request: trả trang trước rồi gửi tiếp; không có thì chỉ gửi vài thư để trang không bị chậm (phần còn lại để lượt cron)
                $bg = bg_finish_request();
                ignore_user_abort(true);
                @set_time_limit(120);
                process_mail_queue($bg ? min(60, (int)$GLOBALS['MAIL_FLUSH'] + 5) : min(4, (int)$GLOBALS['MAIL_FLUSH'] + 1));
            }
            if (time() - (int)setting('cron_external', '0') < 1800) return;
            // Trả trang cho người xem trước (nếu máy chủ hỗ trợ); không hỗ trợ thì cron_tick tự giới hạn ~4 giây để trang không bị treo (tránh lỗi 502/504 trên hosting miễn phí)
            $GLOBALS['CRON_BG'] = bg_finish_request();
            cron_tick();
        } catch (Throwable $e) { log_error($e); }
    });
    // Chuỗi chuyển hướng trước đó (để redirect() phát hiện vòng lặp); trang này hiện ra bình thường thì chuỗi kết thúc
    if (!is_ajax()) { $GLOBALS['RD_PREV'] = $_SESSION['_rd'] ?? null; unset($_SESSION['_rd']); }
    // Toán Thích Ứng chỉ dạy môn Toán: mọi biểu mẫu có ô chọn môn đều tự gắn môn Toán
    if (is_post() && array_key_exists('subject_id', $_POST) && function_exists('math_subject_id') && math_subject_id()) $_POST['subject_id'] = (string)math_subject_id();
    require __DIR__ . '/pages/' . $routes[$page];
} catch (PDOException $ex) {
    log_error($ex);
    http_response_code(500);
    $hint = in_array((int)$ex->getCode(), [1049, 1146, 2002, 1045], true) || str_contains($ex->getMessage(), 'SQLSTATE[HY000]')
        ? 'Không kết nối được cơ sở dữ liệu. Hãy bật MySQL trong XAMPP, hoặc chạy lại trình cài đặt (install.php).'
        : 'Lỗi cơ sở dữ liệu. Chi tiết đã được ghi vào storage/error.log.';
    if (!empty($GLOBALS['CONFIG']['debug'])) $hint .= ' (' . $ex->getMessage() . ')';
    render_error(500, $hint);
} catch (Throwable $ex) {
    log_error($ex);
    http_response_code(500);
    render_error(500, !empty($GLOBALS['CONFIG']['debug']) ? $ex->getMessage() . ' @ ' . basename($ex->getFile()) . ':' . $ex->getLine() : 'Hệ thống gặp sự cố. Chi tiết đã được ghi vào storage/error.log.');
}
