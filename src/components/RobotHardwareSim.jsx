import { Cloud, Cpu, Mic, Monitor, Play, Radio, ShieldCheck, Volume2, Zap } from 'lucide-react'
import { ROBOT_STATES } from '../lib/useVoicePipeline'

export default function RobotHardwareSim({ pipeline }) {
  const st = pipeline?.robotState || 'idle'
  const lastLog = pipeline?.logs?.[0] || null
  const stateInfo = ROBOT_STATES[st] || ROBOT_STATES.idle
  const serverOrigin = typeof window !== 'undefined' ? window.location.origin : 'http://robotic.62.83.153.209.sslip.io'

  const isMicActive = st === 'listening'
  const isHostActive = st === 'thinking'
  const isDisplayActive = st === 'acting'
  const isSpeakerActive = st === 'speaking'

  const demoRun = (cmd) => {
    pipeline?.runPipeline(cmd, 180, 'hw-sim')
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
        {/* 1. Raspberry Pi Thin Client + Mic */}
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

        {/* 2. Separate Web & AI Server Service (Coolify) */}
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

        {/* 3 & 4. Display + Speaker on Robot */}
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
            <span>Màn hình HDMI + USB Touch · Micro USB trên đỉnh · Loa 3.5mm qua PAM8403</span>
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
