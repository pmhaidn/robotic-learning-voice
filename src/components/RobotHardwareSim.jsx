import { useState } from 'react'
import { Check, Cloud, Code2, Copy, Cpu, Download, Mic, Monitor, Play, Radio, ShieldCheck, Volume2, Zap } from 'lucide-react'
import { ROBOT_STATES } from '../lib/useVoicePipeline'

const CIRCUIT_FILES = [
  {
    name: 'voice_edge_client.py',
    title: '1. Voice-to-Action API Client (Python on Pi)',
    lang: 'python',
    code: `#!/usr/bin/env python3
import os, subprocess, time, requests

SERVER_URL = os.getenv("ROBOTIC_SERVER_URL", "http://robotic.62.83.153.209.sslip.io")
AGENT_ENDPOINT = f"{SERVER_URL}/api/voice/agent"

def speak_tts(text: str):
    if not text:
        return
    print(f"[SPEAKER] {text}")
    subprocess.run(["espeak-ng", "-v", "vi", text], check=False)

def send_voice_command(stt_text: str, context: dict | None = None):
    payload = {"text": stt_text, "context": context or {"screen": "home"}}
    t0 = time.time()
    resp = requests.post(AGENT_ENDPOINT, json=payload, timeout=15)
    resp.raise_for_status()
    data = resp.json()
    print(f"[API {int((time.time() - t0) * 1000)}ms] tools={data.get('toolCalls')}")
    speak_tts(data.get("replyText", ""))
    return data`,
  },
  {
    name: 'gpio_led_button.py',
    title: '2. GPIO Nút nhấn & LED Trạng thái (Pi)',
    lang: 'python',
    code: `#!/usr/bin/env python3
# GPIO 17 (Pin 11): Nút nhấn Push-to-Talk (nối GND)
# GPIO 27 (Pin 13): LED Xanh (Đang nghe)
# GPIO 22 (Pin 15): LED Tím (Đang nói - khóa mic chống echo)
import time
from gpiozero import Button, LED

btn = Button(17, pull_up=True, bounce_time=0.08)
led_listen = LED(27)
led_speak = LED(22)

def on_press():
    led_listen.on()
    # Thu âm & gọi send_voice_command(...)
    time.sleep(1.5)
    led_listen.off()
    led_speak.on()
    time.sleep(1.0)
    led_speak.off()

btn.when_pressed = on_press`,
  },
  {
    name: 'arm_gestures.py',
    title: '3. Servo Cánh tay Robot & Cử chỉ (Pi GPIO 12/13)',
    lang: 'python',
    code: `#!/usr/bin/env python3
# Servo Tay Trái: GPIO 12 (PWM0) · Servo Tay Phải: GPIO 13 (PWM1)
import time
from gpiozero import AngularServo

GESTURES = {
    "idle": [(0, 0, 0.5)],
    "wave": [(-45, 0, 0.25), (-15, 0, 0.25), (-45, 0, 0.25), (0, 0, 0.35)],
    "cheer": [(-55, 55, 0.3), (-35, 35, 0.25), (-55, 55, 0.3), (0, 0, 0.4)],
    "think": [(-25, 10, 0.6), (-30, 10, 0.6)],
    "encourage": [(-30, 30, 0.25), (-10, 10, 0.25), (-30, 30, 0.25), (0, 0, 0.35)],
}

def play_gesture(name="wave"):
    left = AngularServo(12, min_angle=-90, max_angle=90)
    right = AngularServo(13, min_angle=-90, max_angle=90)
    for l_ang, r_ang, dur in GESTURES.get(name, GESTURES["idle"]):
        left.angle, right.angle = l_ang, r_ang
        time.sleep(dur)`,
  },
  {
    name: 'kiosk-start.sh',
    title: '4. Kiosk Web Launcher (Raspberry Pi)',
    lang: 'bash',
    code: `#!/usr/bin/env bash
# Raspberry Pi Thin Client -> Remote Coolify Web & AI Server
SERVER_URL="\${SERVER_URL:-https://robotic.edu-tvh.org/#kiosk}"

xset s off || true
xset -dpms || true
xset s noblank || true

exec chromium-browser \\
  --kiosk "$SERVER_URL" \\
  --noerrdialogs \\
  --disable-infobars \\
  --autoplay-policy=no-user-gesture-required \\
  --use-fake-ui-for-media-stream`,
  },
]

export default function RobotHardwareSim({ pipeline }) {
  const [activeFileIdx, setActiveFileIdx] = useState(0)
  const [copied, setCopied] = useState(false)

  const st = pipeline?.robotState || 'idle'
  const lastLog = pipeline?.logs?.[0] || null
  const stateInfo = ROBOT_STATES[st] || ROBOT_STATES.idle
  const serverOrigin = typeof window !== 'undefined' ? window.location.origin : 'http://robotic.62.83.153.209.sslip.io'
  const activeFile = CIRCUIT_FILES[activeFileIdx] || CIRCUIT_FILES[0]

  const isMicActive = st === 'listening'
  const isHostActive = st === 'thinking'
  const isDisplayActive = st === 'acting'
  const isSpeakerActive = st === 'speaking'

  const demoRun = (cmd) => {
    pipeline?.runPipeline(cmd, 180, 'hw-sim')
  }

  const copyCode = async () => {
    try {
      await navigator.clipboard.writeText(activeFile.code)
      setCopied(true)
      window.setTimeout(() => setCopied(false), 1600)
    } catch {
      // ignore clipboard errors
    }
  }

  const downloadCode = () => {
    const blob = new Blob([activeFile.code], { type: 'text/plain;charset=utf-8' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = activeFile.name
    a.click()
    URL.revokeObjectURL(url)
  }

  return (
    <section className="rsim-wrap" aria-label="Mô phỏng phần cứng Robot (Thin Client Pi + Cloud Server)">
      <header className="rsim-top">
        <div className="rsim-title">
          <span className="rsim-dot" style={{ background: stateInfo.color }} />
          <div>
            <h3>Kiến trúc Tối ưu Chi phí: Raspberry Pi Thin Client ↔ Cloud Web &amp; AI Service</h3>
            <p>
              Trạng thái: <strong style={{ color: stateInfo.color }}>{stateInfo.label}</strong> · Biểu cảm:{' '}
              <code>{pipeline?.expression || 'happy'}</code> · Server: <code>{serverOrigin}</code>
            </p>
          </div>
        </div>

        <div className="rsim-quick">
          <button
            type="button"
            className={`rsim-btn ${isMicActive ? 'is-live' : ''}`}
            onClick={() => (isMicActive ? pipeline?.stopListening() : pipeline?.startListening())}
          >
            <Mic size={14} /> {isMicActive ? 'Dừng Micro' : 'Bật Micro thật'}
          </button>
          <button type="button" className="rsim-btn" onClick={() => demoRun('Mở chương 1 bài 1')}>
            <Play size={13} /> Test: Mở bài 1
          </button>
          <button type="button" className="rsim-btn" onClick={() => demoRun('Làm đề giữa kì')}>
            <Zap size={13} /> Test: Mở đề thi
          </button>
        </div>
      </header>

      {/* Hardware Block Diagram: Thin Edge (Pi) <-> Remote Web/AI Service */}
      <div className="rsim-board">
        <article className={`rsim-node is-mic ${isMicActive ? 'is-active' : ''}`}>
          <div className="rsim-node-head">
            <Cpu size={18} />
            <span>1. RASPBERRY PI (THIN CLIENT) + MICRO</span>
          </div>
          <strong>Pi Zero 2W / Pi 3B+ + USB Mic (AEC)</strong>
          <p>Không chạy model nặng tại biên; chỉ thu âm VAD, mở Kiosk Web và gọi HTTP API lên Server.</p>
          <div className="rsim-meter">
            <div className="rsim-meter-fill" style={{ width: `${Math.max(6, pipeline?.micLevel || 0)}%` }} />
          </div>
          <div className="rsim-meta">
            <span>Echo Cancel: ON</span>
            <span>{isSpeakerActive ? 'Khóa Mic (Chống Echo)' : isMicActive ? 'Đang thu âm...' : 'Sẵn sàng'}</span>
          </div>
        </article>

        <div className={`rsim-bus ${isMicActive || isHostActive ? 'is-flowing' : ''}`}>
          <span>HTTPS POST /api/voice/agent →</span>
        </div>

        <article className={`rsim-node is-host ${isHostActive ? 'is-active' : ''}`}>
          <div className="rsim-node-head">
            <Cloud size={18} />
            <span>2. WEB &amp; AI SERVER (COOLIFY SERVICE)</span>
          </div>
          <strong>Remote Server (Web UI + LLM + SSE)</strong>
          <p>Xử lý Tool Calling (Gemini 2.5 Flash / Agnes 3.0 Flash), lưu học liệu &amp; đẩy lệnh SSE về Pi.</p>
          <div className="rsim-code-pill">
            {lastLog
              ? `Tool: ${lastLog.toolCalls?.map((t) => t.name).join(', ') || 'none'} (${lastLog.llmMs}ms)`
              : `API: ${serverOrigin}/api/voice/agent`}
          </div>
          <div className="rsim-meta">
            <span>SSE: {pipeline?.sseConnected ? 'Connected' : 'Local'}</span>
            <span>Zero GPU on Pi</span>
          </div>
        </article>

        <div className="rsim-branch">
          <div className={`rsim-bus ${isDisplayActive ? 'is-flowing' : ''}`}>
            <span>← SSE /api/voice/events (UI)</span>
          </div>
          <div className={`rsim-bus ${isSpeakerActive ? 'is-flowing' : ''}`}>
            <span>← TTS Reply → Loa 3W</span>
          </div>
        </div>

        <div className="rsim-outputs">
          <article className={`rsim-node is-display ${isDisplayActive ? 'is-active' : ''}`}>
            <div className="rsim-node-head">
              <Monitor size={18} />
              <span>3. MÀN HÌNH CẢM ỨNG 10.1&quot; (TRÊN PI)</span>
            </div>
            <strong>Chromium Kiosk → Server URL</strong>
            <p>Hiển thị trực tiếp giao diện Web từ Server Coolify ở chế độ toàn màn hình.</p>
            <div className="rsim-code-pill">
              {lastLog?.uiResults?.length ? lastLog.uiResults.join(' · ') : 'Kiosk đang kết nối Server'}
            </div>
          </article>

          <article className={`rsim-node is-speaker ${isSpeakerActive ? 'is-active' : ''}`}>
            <div className="rsim-node-head">
              <Volume2 size={18} />
              <span>4. MẠCH ÂM THANH &amp; LOA 3W (TRÊN PI)</span>
            </div>
            <strong>PAM8403 Amp + Loa 3W 4Ω</strong>
            <p>Phát phản hồi TTS tiếng Việt / tiếng Anh, cảnh báo mất tập trung.</p>
            <div className="rsim-code-pill">
              “{pipeline?.lastReply?.slice(0, 72) || 'Xin chào!'}”
            </div>
          </article>
        </div>
      </div>

      {/* Circuit Code Viewer for Raspberry Pi */}
      <section className="rsim-code-box" aria-label="Mã nguồn cho mạch Raspberry Pi">
        <div className="rsim-code-bar">
          <div className="rsim-code-tabs">
            <span className="rsim-code-label">
              <Code2 size={14} /> Code nạp cho mạch (Raspberry Pi):
            </span>
            {CIRCUIT_FILES.map((f, idx) => (
              <button
                key={f.name}
                type="button"
                className={idx === activeFileIdx ? 'is-active' : ''}
                onClick={() => setActiveFileIdx(idx)}
              >
                {f.name}
              </button>
            ))}
          </div>
          <div className="rsim-code-actions">
            <button type="button" onClick={copyCode}>
              {copied ? <Check size={12} /> : <Copy size={12} />} {copied ? 'Đã chép' : 'Copy'}
            </button>
            <button type="button" onClick={downloadCode}>
              <Download size={12} /> Tải tệp
            </button>
          </div>
        </div>
        <pre className="rsim-code-pre">
          <code>{activeFile.code}</code>
        </pre>
      </section>

      {/* Hardware Wiring & Cost-Optimization Reference */}
      <footer className="rsim-wiring">
        <div className="rsim-wire-item">
          <Radio size={14} />
          <div>
            <strong>Tối ưu chi phí phần cứng</strong>
            <span>Chỉ cần Raspberry Pi Zero 2W / Pi 3 (~15–35$) vì Web &amp; LLM chạy trên Server riêng</span>
          </div>
        </div>
        <div className="rsim-wire-item">
          <Mic size={14} />
          <div>
            <strong>Đấu nối Ngoại vi trên Pi</strong>
            <span>Màn hình HDMI + USB Touch · Micro USB trên đỉnh · Loa 3.5mm qua PAM8403 · GPIO 17/27/22</span>
          </div>
        </div>
        <div className="rsim-wire-item">
          <ShieldCheck size={14} />
          <div>
            <strong>Chống lặp tiếng (Echo)</strong>
            <span>Loa gắn đáy thân cách ly rung + Web Audio AEC + Tự khóa STT khi phát TTS</span>
          </div>
        </div>
      </footer>
    </section>
  )
}
