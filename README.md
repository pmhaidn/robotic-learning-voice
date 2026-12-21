# Robot Học Tập Tương Tác Điều Khiển Giao Diện Web Bằng Giọng Nói (Voice-to-Action & Phản hồi Giọng Nói)

Hệ thống Robot học tập tương tác tích hợp **Web học tập thích ứng Toán 9** (kế thừa và thiết kế lại từ `adapt-learning/`) chạy trên màn hình nhúng của Robot, kết hợp pipeline **Micro (VAD + Wake Word) → STT → LLM Tool Calling (JSON Schema) → Real-time UI Control (SSE) → TTS → Loa (Chống lặp tiếng/Echo)** và bảng **Giám sát độ trễ từng chặng**.

---

## 1. Kiến trúc phần mềm (Software Architecture)

```mermaid
flowchart LR
    U["Người học (Giọng nói)"] -->|"1. Audio + VAD + Wake Word"| MIC["Micro Module (Web Audio API / I2S-USB)"]
    MIC -->|"2. Echo Cancellation + STT (vi-VN)"| STT["Speech-to-Text"]
    STT -->|"3. Text + Ngữ cảnh bài học"| LLM["LLM / Local Edge NLU (POST /api/voice/agent)"]
    LLM -->|"4. Validate JSON Schema (8 Tools)"| VAL["Parameter Validator & Guardrails"]
    VAL -->|"5. Real-time SSE (/api/voice/events)"| UI["Embedded Adaptive Web UI (5 màn hình)"]
    VAL -->|"6. Reply Text (Short)"| TTS["Text-to-Speech (vi-VN)"]
    TTS -->|"7. Mute Mic khi đang nói"| SPK["Module Loa 3W"]
    UI -->|"8. Telemetry (sttMs, llmMs, uiMs, ttsMs)"| MON["Giám sát Pipeline & Độ trễ"]
```

### Các thành phần chính trong mã nguồn

| Đường dẫn | Vai trò |
| --- | --- |
| `adapt-learning/` | Mã nguồn gốc dự án *Toán Thích Ứng* (chương trình Toán 9, thuật toán ma trận nhận thức `app/adaptive.php`, ngân hàng câu hỏi `database/content/toan9.json`) |
| `scripts/build-adapt-content.mjs` | Trình chuyển đổi dữ liệu từ `adapt-learning` sang `src/data/adaptCurriculum.js` (10 chương, 54 bài giảng, 129 câu hỏi 4 mức NB/TH/VD/VDC) |
| `src/lib/adaptiveEngine.js` | Thuật toán rút đề thích ứng theo cấp độ (`Yếu / TB / Khá / Giỏi`), xếp lớp đầu vào, chuyển đổi công thức toán cho UI & TTS |
| `src/lib/voiceTools.js` | Định nghĩa **8 JSON Schema Tool Calling**, bộ kiểm tra tham số `validateToolCall()` và bộ phân tích NLU tiếng Việt cục bộ (hỗ trợ multi-step) |
| `scripts/voice-agent-api.mjs` | API backend tích hợp Vite (`/api/voice/tools`, `/api/voice/agent`, `/api/voice/events` SSE) hỗ trợ cả **OpenAI Tool Calling** và **Local Edge NLU** |
| `src/lib/useVoicePipeline.js` | Hook điều phối pipeline: STT (`vi-VN`), VAD tự ngắt sau 1.5s im lặng, Wake Word (`"Robot ơi"`), chống echo khi TTS phát, và ghi log độ trễ |
| `src/components/AdaptiveLearningWeb.jsx` | Giao diện Web học tập thích ứng 5 màn hình (`home`, `placement`, `lesson`, `quiz`, `score`) + khuôn mặt robot + thanh điều khiển giọng nói & Kiosk mode |
| `src/components/VoiceMonitorPanel.jsx` | Bảng giám sát độ trễ trung bình (STT/LLM/UI/TTS), lịch sử log từng chặng, danh sách JSON Schema và cấu hình LLM/VAD |
| `src/components/AutismBotScene.jsx` & `AutismScreen.jsx` | Mô hình Robot 3D nhúng trực tiếp giao diện Web học tập thích ứng trên màn hình cảm ứng 10" |

---

## 2. Sơ đồ đấu nối phần cứng (Hardware Wiring)

```mermaid
flowchart TD
    HOST["Bộ xử lý trung tâm (Raspberry Pi 4/5 hoặc Mini PC - Chromium Kiosk)"]
    DISP["Màn hình cảm ứng 10.1 inch (HDMI + USB Touch)"]
    MIC["Module Micro USB / ReSpeaker 2-Mic (có AEC phần cứng)"]
    AMP["Mạch khuếch đại PAM8403 / MAX98357A + Loa 3W 4Ω"]
    MCU["Arduino Uno R3 (ATmega328P - AVR Lab tùy chọn)"]

    HOST <-->|"HDMI (Hình ảnh) + USB (Cảm ứng)"| DISP
    MIC -->|"USB Audio / I2S (Thu âm sạch, lọc nhiễu)"| HOST
    HOST -->|"3.5mm Audio / I2S Out"| AMP
    HOST <-->|"USB Serial 9600 baud (LED/Buzzer/Face)"| MCU
```

### Danh sách linh kiện & chống lặp tiếng (Echo Suppression)
- **Màn hình hiển thị**: Màn hình cảm ứng 10.1" (HDMI/DSI), chạy trình duyệt Chromium ở chế độ `--kiosk http://127.0.0.1:5173/#kiosk`.
- **Module Micro**: Micro USB đa hướng hoặc mạch ReSpeaker (đặt trên đỉnh đầu robot, hướng lên trên, cách ly rung với thân máy).
- **Module Loa**: Loa toàn dải 3W 4Ω gắn phía dưới thân robot, hướng xuống/ra trước.
- **Chống lặp tiếng (Echo Loop)**:
  1. Phần cứng: Đặt micro và loa tách biệt khoảng cách, dùng gioăng cao su chống rung vỏ nhựa.
  2. Phần mềm: Web Audio bật `echoCancellation: true, noiseSuppression: true, autoGainControl: true`, đồng thời `useVoicePipeline.js` **tự động ngắt/tạm dừng STT trong suốt thời gian `speechSynthesis` đang phát** (`robotState === 'speaking'`) + trễ 250ms sau khi kết thúc câu nói.

---

## 3. Danh sách Công cụ (Tool Calling JSON Schema)

| STT | Tên Tool | Tham số (JSON Schema) | Chức năng trên Web UI |
| --- | --- | --- | --- |
| 1 | `open_lesson` | `{ chapterIndex?: 1..10, lessonIndex?: 1..10, lessonTitle?: string }` | Mở chương và bài giảng tương ứng |
| 2 | `navigate_screen` | `{ screen: "home" \| "placement" \| "lesson" \| "quiz" \| "score" }` | Chuyển đổi giữa 5 màn hình chính |
| 3 | `next_question` | `{ direction?: "next" \| "prev" \| "first" }` | Chuyển câu hỏi tiếp theo / trước đó |
| 4 | `submit_answer` | `{ choice: "A" \| "B" \| "C" \| "D" }` | Chọn & nộp đáp án, tự động chấm điểm thích ứng |
| 5 | `show_hint` | `{ visible?: boolean }` | Hiện/ẩn gợi ý và lời giải thích |
| 6 | `reset_quiz` | `{ mode?: "adaptive" \| "placement" \| "chapter", level?: "yeu" \| "tb" \| "kha" \| "gioi" }` | Tạo bộ đề mới hoặc đổi cấp độ thích ứng |
| 7 | `set_robot_expression` | `{ expression: "happy" \| "thinking" \| "listening" \| "speaking" \| "encouraging" \| "surprised" }` | Đổi biểu cảm khuôn mặt robot |
| 8 | `get_score` | `{}` | Mở bảng điểm & thống kê theo 4 mức nhận thức |

---

## 4. Hướng dẫn cài đặt & Chạy thử

```powershell
# 1. Cài đặt thư viện
npm install

# 2. (Tùy chọn) Tạo lại dữ liệu Toán 9 từ adapt-learning/
npm run adapt:content

# 3. Khởi động máy chủ phát triển (Frontend + Voice Agent API + SSE)
npm run dev
```

Mở trình duyệt Chrome/Edge tại `http://127.0.0.1:5173`:
- Tab **Autism Bot**: Robot 3D với màn hình cảm ứng nhúng sẵn Web học tập thích ứng.
- Tab **Kiosk Học Tập**: Giao diện toàn màn hình Kiosk (`http://127.0.0.1:5173/#kiosk`) cho màn hình gắn trên robot.
- Tab **Giám sát Voice**: Xem bảng đo độ trễ trung bình, nhật ký pipeline, 8 JSON Schema và cấu hình OpenAI API Key / VAD / Wake Word.
- Tab **AVR Lab** & **Code**: Mô phỏng vi điều khiển ATmega328P và biên dịch firmware C/C++ (giữ nguyên từ nền tảng RoboGia).

---

## 5. Báo cáo độ trễ & Xử lý lỗi thực tế

### Bảng đo độ trễ tham khảo (Local Edge NLU vs Cloud LLM)

| Chặng xử lý | Local Edge NLU (Offline) | Cloud LLM (`gpt-4o-mini`) | Ghi chú |
| --- | --- | --- | --- |
| **STT** (Web Speech + VAD 1.5s) | ~450 – 900 ms | ~450 – 900 ms | Phụ thuộc độ dài câu nói |
| **LLM / Tool Calling** | **1 – 5 ms** | ~650 – 1400 ms | Tự động fallback về Local nếu mất mạng |
| **UI Update** (React + SSE) | **2 – 8 ms** | ~2 – 8 ms | Cập nhật DOM tức thì |
| **TTS** (Khởi tạo phát loa) | ~80 – 180 ms | ~80 – 180 ms | Phát qua `speechSynthesis` (`vi-VN`) |
| **Tổng độ trễ phản hồi** | **~0.6 – 1.1 giây** | **~1.2 – 2.5 giây** | Đạt ngưỡng giao tiếp tự nhiên |

### Cơ chế xử lý lỗi thực tế
1. **Nghe nhầm / Từ khóa gần đúng**: Bộ NLU hỗ trợ nhiều biến thể tiếng Việt (*"chọn B"*, *"đáp án B"*, *"câu tiếp"*, *"qua câu"*, *"khó quá"*) và cho phép gõ lệnh bổ sung hoặc bấm chip gợi ý.
2. **Gọi sai Tool / Sai tham số**: Mọi `tool_call` (kể cả từ LLM) đều đi qua `validateToolCall()` kiểm tra kiểu dữ liệu, `enum`, `minimum/maximum`; tham số sai bị chặn an toàn, không làm crash UI.
3. **Nói ngoài phạm vi (Out-of-Scope)**: Trả về cờ `outOfScope: true`, biểu cảm `surprised`, và đọc hướng dẫn các lệnh hợp lệ qua loa.
4. **Mất kết nối API / Mất mạng**: `useVoicePipeline` tự động chuyển sang `client-edge-nlu` chạy hoàn toàn trên trình duyệt, đảm bảo robot vẫn vận hành offline.
