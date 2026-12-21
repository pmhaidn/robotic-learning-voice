<?php
/** Chính sách quyền riêng tư & điều khoản sử dụng (công khai) */
$contact = setting('mail_from') ?: setting('smtp_user');
$name = site_name();
public_start('Chính sách & điều khoản', 'store');
site_header();
?>
<main class="wrap" style="max-width:820px;padding-top:32px;padding-bottom:64px">
  <article class="card notes" style="padding:clamp(20px,4vw,40px)">
    <h1 style="font-size:clamp(26px,4vw,34px);margin-bottom:6px">Chính sách quyền riêng tư</h1>
    <p class="muted small">Áp dụng cho <?= e($name) ?> · Cập nhật ngày 20/10/2026</p>

    <h3>1. Thông tin chúng tôi thu thập</h3>
    <ul>
      <li><b>Thông tin tài khoản:</b> họ tên, email, mật khẩu (được mã hóa, không ai đọc được), vai trò (học viên, giáo viên, phụ huynh).</li>
      <li><b>Khi đăng nhập bằng Google:</b> chỉ nhận họ tên, email và ảnh đại diện từ Google. Chúng tôi không đọc thư, danh bạ hay bất kỳ dữ liệu nào khác trong tài khoản Google của bạn.</li>
      <li><b>Dữ liệu học tập:</b> tiến độ bài học, bài làm, điểm số, ảnh bài làm bạn tự gửi lên, câu hỏi bạn gửi cho trợ lý AI.</li>
    </ul>

    <h3>2. Chúng tôi dùng thông tin để làm gì</h3>
    <ul>
      <li>Tạo và quản lý tài khoản, cho bạn đăng nhập.</li>
      <li>Lưu tiến độ, chấm bài, gửi thông báo và email nhắc học, báo kết quả cho phụ huynh đã liên kết.</li>
      <li>Trợ lý AI dùng nội dung bài học và câu hỏi của bạn để giảng bài, gợi ý và chấm thử. Nội dung này được gửi tới nhà cung cấp AI chỉ để tạo câu trả lời.</li>
    </ul>

    <h3>3. Chia sẻ thông tin</h3>
    <p>Chúng tôi <b>không bán</b> và không cho thuê thông tin cá nhân. Thông tin chỉ được chia sẻ với giáo viên của lớp bạn tham gia, phụ huynh đã liên kết với tài khoản của bạn, và các dịch vụ kỹ thuật cần thiết để vận hành trang (máy chủ, gửi email, trợ lý AI).</p>

    <h3>4. Lưu trữ và bảo mật</h3>
    <p>Dữ liệu được lưu trên máy chủ của trang, có sao lưu định kỳ. Mật khẩu được mã hóa một chiều. Trang dùng kết nối HTTPS để bảo vệ dữ liệu khi truyền đi.</p>

    <h3>5. Quyền của bạn</h3>
    <p>Bạn có thể xem và sửa thông tin cá nhân trong trang Hồ sơ. Muốn xóa tài khoản và toàn bộ dữ liệu, hãy liên hệ chúng tôi theo địa chỉ bên dưới.</p>

    <h3>6. Trẻ em</h3>
    <p>Học sinh dưới 16 tuổi nên sử dụng trang với sự đồng ý và theo dõi của phụ huynh hoặc giáo viên.</p>

    <h2 id="dieu-khoan" style="margin-top:36px;font-size:clamp(22px,3.4vw,28px)">Điều khoản sử dụng</h2>
    <ul>
      <li>Bạn chịu trách nhiệm giữ bí mật mật khẩu và mọi hoạt động trên tài khoản của mình.</li>
      <li>Không đăng nội dung vi phạm pháp luật, xúc phạm người khác hoặc vi phạm bản quyền.</li>
      <li>Nội dung bài giảng chỉ dùng cho mục đích học tập cá nhân. Video bài giảng thuộc quyền của kênh YouTube gốc.</li>
      <li>Câu trả lời của trợ lý AI chỉ mang tính tham khảo, có thể chưa chính xác hoàn toàn. Khi cần, hãy hỏi lại giáo viên.</li>
      <li>Chúng tôi có thể cập nhật chính sách và điều khoản này; thay đổi sẽ được đăng trên trang này.</li>
    </ul>

    <h3>Liên hệ</h3>
    <p><?= e($name) ?><?php if ($contact): ?> · Email: <a href="mailto:<?= e($contact) ?>"><?= e($contact) ?></a><?php endif; ?></p>
  </article>
</main>
<?php site_footer(); public_end();
