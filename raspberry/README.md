# Raspberry Pi Thin Client (Tối ưu chi phí phần cứng)

Raspberry Pi trên thân robot **không cần** chạy Web Server, Node.js hay mô hình LLM nặng tại chỗ. Nó chỉ đóng vai trò **Thin Client** kết nối tới **Web & AI Service** đang chạy trên Coolify (`http://robotic.62.83.153.209.sslip.io`):

1. **Màn hình cảm ứng 7"–10.1"**: Mở Chromium ở chế độ Kiosk trỏ thẳng về `$SERVER_URL/#kiosk`.
2. **Module Micro USB / I2S**: Thu âm & gửi STT / text command qua `POST $SERVER_URL/api/voice/agent`.
3. **Module Loa 3W (PAM8403)**: Nhận phản hồi TTS và phát ra loa (tự động khóa mic khi đang phát).

## Khởi chạy Kiosk trên Raspberry Pi OS

```bash
chmod +x raspberry/kiosk-start.sh
SERVER_URL="http://robotic.62.83.153.209.sslip.io/#kiosk" ./raspberry/kiosk-start.sh
```
