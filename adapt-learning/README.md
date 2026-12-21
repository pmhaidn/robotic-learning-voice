# Toán Thích Ứng

Website học Toán theo mô hình **học tập thích ứng** (tên miền dự kiến: toanthichung.wuaze.com). Bản đầu tiên có khóa **Toán 9 – Học tập thích ứng** (10 chương, 20 bài, 100 câu kiểm tra phân 4 mức nhận thức, bài kiểm tra đầu vào 20 câu).

## Cài trên máy (XAMPP, PHP 8.0 trở lên)

1. Chép thư mục này vào `C:\xampp\htdocs\TOAN-THICH-UNG`.
2. XAMPP Control Panel: **Start** Apache và MySQL.
3. Mở `http://localhost/TOAN-THICH-UNG/install.php`, điền thông tin CSDL (mặc định `toan_thich_ung`, user `root`, không mật khẩu) và tài khoản quản trị của thầy cô.
4. Đăng nhập. Lần tải trang đầu tiên, hệ thống tự nạp khóa Toán 9, lớp **Toán 9** (mã lớp `TOAN9`), bài **Kiểm tra đầu vào Toán 9** và 4 lớp cấp độ **Yếu / Trung bình / Khá / Giỏi**.

## Cài lên hosting

Tải toàn bộ thư mục lên `htdocs` của hosting, tạo CSDL MySQL trên trang quản lý hosting, rồi mở `https://<tên miền>/install.php` và điền thông tin CSDL hosting cấp. Mật khẩu CSDL, FTP, Gmail do thầy cô tự nhập, không lưu trong mã nguồn.

## Thiết lập sau khi cài (Quản trị → Cài đặt)

- **Nguồn AI** (khóa Gemini miễn phí): bật để AI tự phân loại câu hỏi theo Nhận biết / Thông hiểu / Vận dụng / Vận dụng cao và đánh dấu bài toán thực tiễn; chưa bật thì hệ thống phân loại tạm theo từ khóa.
- **Email**: Gmail + mật khẩu ứng dụng để gửi thông báo, nhắc học.
- **Tác vụ định kỳ**: đặt cron gọi `cron.php` mỗi 5–15 phút (tự phân loại câu mới, giao bài luyện tập hằng tuần, chuyển lớp, cấp giấy khen khi hết khóa).

## Cách hệ thống thích ứng

1. Học sinh vào lớp Toán 9 → làm **Kiểm tra đầu vào** → tự được xếp vào lớp Yếu / TB / Khá / Giỏi.
2. Giáo viên đăng câu hỏi → hệ thống (AI) tự phân loại mức nhận thức.
3. Đề kiểm tra và bài luyện tập của mỗi lớp rút câu theo **ma trận nhận thức** (sửa được ở trang Lớp học → Toán 9), luôn xếp **từ dễ đến khó**:

| Lớp | Nhận biết | Thông hiểu | Vận dụng | Vận dụng cao |
|---|---|---|---|---|
| Yếu | 50% | 35% | 15% | 0% |
| Trung bình | 35% | 40% | 20% | 5% |
| Khá | 20% | 35% | 35% | 10% |
| Giỏi | 10% | 25% | 40% | 25% |

4. Làm tốt 3 bài liên tiếp (từ 85%) được lên lớp; 3 bài dưới 40% xuống lớp để củng cố.
5. Hết thời gian khóa học, hệ thống chốt điểm và cấp **giấy khen / giấy chứng nhận** nhiều hạng màu (Bằng khen, Xuất sắc, Giỏi ★★, Giỏi ★, Khá, Trung bình, Ghi nhận nỗ lực), có mã và QR xác thực.
