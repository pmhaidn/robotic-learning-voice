import { Cpu, Mic, Monitor, Play, Radio, ShieldCheck, Volume2, Zap } from 'lucide-react'
import { ROBOT_STATES } from '../lib/useVoicePipeline'

export default function RobotHardwareSim({ pipeline }) {
  const st = pipeline?.robotState || 'idle'
  const lastLog = pipeline?.logs?.[0] || null
  const stateInfo = ROBOT_STATES[st] || ROBOT_STATES.idle

  const isMicActive = st === 'listening'
  const isHostActive = st === 'thinking'
  const isDisplayActive = st === 'acting'
  const isSpeakerActive = st === 'speaking'

  const demoRun = (cmd) => {
    pipeline?.runPipeline(cmd, 180, 'hw-sim')
  }

  return (
    <section className="rsim-wrap" aria-label="Mô phỏng phần cứng Robot Voice-to-Action">
      <header className="rsim-top">
        <div className="rsim-title">
          <span className="rsim-dot" style={{ background: stateInfo.color }} />
          <div>
            <h3>Mô phỏng Phần cứng & Luồng Tín hiệu Real-time</h3>
            <p>
              Trạng thái hiện tại: <strong style={{ color: stateInfo.color }}>{stateInfo.label}</strong> · Biểu cảm:{' '}
              <code>{pipeline?.expression || 'happy'}</code>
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

      {/* Hardware Block Diagram */}
      <div className="rsim-board">
        {/* 1. Microphone Module */}
        <article className={`rsim-node is-mic ${isMicActive ? 'is-active' : ''}`}>
          <div className="rsim-node-head">
            <Mic size={18} />
            <span>1. MODULE MICRO</span>
          </div>
          <strong>USB / ReSpeaker 2-Mic (AEC)</strong>
          <p>Thu âm giọng nói, lọc nhiễu & VAD tự ngắt sau 1.5s im lặng.</p>
          <div className="rsim-meter">
            <div className="rsim-meter-fill" style={{ width: `${Math.max(6, pipeline?.micLevel || 0)}%` }} />
          </div>
          <div className="rsim-meta">
            <span>Echo Cancel: ON</span>
            <span>{isSpeakerActive ? 'Đang khóa Mic (Chống Echo)' : isMicActive ? 'Đang thu âm...' : 'Sẵn sàng'}</span>
          </div>
        </article>

        <div className={`rsim-bus ${isMicActive || isHostActive ? 'is-flowing' : ''}`}>
          <span>USB / I2S Audio → STT</span>
        </div>

        {/* 2. Central Host (Raspberry Pi / Mini PC) */}
        <article className={`rsim-node is-host ${isHostActive ? 'is-active' : ''}`}>
          <div className="rsim-node-head">
            <Cpu size={18} />
            <span>2. BỘ XỬ LÝ TRUNG TÂM</span>
          </div>
          <strong>Raspberry Pi 5 / Mini PC (Linux/Win)</strong>
          <p>Chạy Web Server, STT, LLM Tool Calling (Gemini / Agnes / Edge) & SSE.</p>
          <div className="rsim-code-pill">
            {lastLog
              ? `Tool: ${lastLog.toolCalls?.map((t) => t.name).join(', ') || 'none'} (${lastLog.llmMs}ms)`
              : 'Chờ dữ liệu STT...'}
          </div>
          <div className="rsim-meta">
            <span>SSE: {pipeline?.sseConnected ? 'Connected' : 'Local'}</span>
            <span>5V · 3A USB-C</span>
          </div>
        </article>

        <div className="rsim-branch">
          <div className={`rsim-bus ${isDisplayActive ? 'is-flowing' : ''}`}>
            <span>HDMI + USB Touch (SSE UI)</span>
          </div>
          <div className={`rsim-bus ${isSpeakerActive ? 'is-flowing' : ''}`}>
            <span>3.5mm / I2S Audio → TTS</span>
          </div>
        </div>

        {/* 3 & 4. Display + Speaker Stack */}
        <div className="rsim-outputs">
          <article className={`rsim-node is-display ${isDisplayActive ? 'is-active' : ''}`}>
            <div className="rsim-node-head">
              <Monitor size={18} />
              <span>3. MÀN HÌNH CẢM ỨNG 10.1&quot;</span>
            </div>
            <strong>Chromium Kiosk Mode (HDMI + Touch)</strong>
            <p>Hiển thị Web học tập thích ứng Toán 1–12 & Tiếng Anh, cập nhật real-time.</p>
            <div className="rsim-code-pill">
              {lastLog?.uiResults?.length ? lastLog.uiResults.join(' · ') : 'Màn hình Kiosk đang sẵn sàng'}
            </div>
          </article>

          <article className={`rsim-node is-speaker ${isSpeakerActive ? 'is-active' : ''}`}>
            <div className="rsim-node-head">
              <Volume2 size={18} />
              <span>4. MẠCH ÂM THANH & LOA 3W</span>
            </div>
            <strong>PAM8403 Amp + Loa 3W 4Ω</strong>
            <p>Phát phản hồi TTS tiếng Việt / tiếng Anh, cảnh báo mất tập trung.</p>
            <div className="rsim-code-pill">
              “{pipeline?.lastReply?.slice(0, 72) || 'Xin chào!'}”
            </div>
          </article>
        </div>
      </div>

      {/* Hardware Wiring Reference */}
      <footer className="rsim-wiring">
        <div className="rsim-wire-item">
          <Radio size={14} />
          <div>
            <strong>Đấu nối Màn hình 10.1&quot;</strong>
            <span>HDMI → Cổng HDMI Pi/PC · Micro-USB Touch → Cổng USB 2.0</span>
          </div>
        </div>
        <div className="rsim-wire-item">
          <Mic size={14} />
          <div>
            <strong>Đấu nối Module Micro</strong>
            <span>Gắn đỉnh đầu robot, nối USB Audio (hoặc I2S GPIO 18/19/20/21)</span>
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
