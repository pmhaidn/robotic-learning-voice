import { useCallback, useEffect, useRef, useState } from 'react'
import {
  Activity,
  BarChart3,
  Bot,
  Code2,
  Cpu,
  FileCode2,
  GraduationCap,
  Mic,
  RotateCcw,
  Settings,
  Upload,
  Volume2,
  VolumeX,
} from 'lucide-react'
import AdaptiveLearningWeb from './components/AdaptiveLearningWeb'
import AdminPanel from './components/AdminPanel'
import AutismBotScene from './components/AutismBotScene'
import CodeWorkspace from './components/CodeWorkspace'
import McuPanel from './components/McuPanel'
import ParentReportPanel from './components/ParentReportPanel'
import RobotHardwareSim from './components/RobotHardwareSim'
import SourceModal from './components/SourceModal'
import VoiceMonitorPanel from './components/VoiceMonitorPanel'
import VoiceStudio from './components/VoiceStudio'
import { useRobotSim } from './lib/useRobotSim'
import { useRobotVoice } from './lib/useRobotVoice'
import { useVoiceLibrary } from './lib/useVoiceLibrary'
import { useVoicePipeline } from './lib/useVoicePipeline'
import { formatBytes } from './lib/labels.js'

const KEY_BUTTONS = {
  a: 0, b: 1, c: 2, d: 3,
  '1': 0, '2': 1, '3': 2, '4': 3,
}

export default function App() {
  const voiceLibrary = useVoiceLibrary()
  const robotVoice = useRobotVoice(voiceLibrary)
  const voicePipeline = useVoicePipeline({})
  const {
    firmware,
    defaultFirmware,
    lesson,
    snapshot,
    soundOn,
    toggleSound,
    pressButton,
    resetSim,
    uploadFirmware,
    loadFirmwareHex,
    restoreDefaultFirmware,
    clearEeprom,
    serialLines,
  } = useRobotSim({ voice: robotVoice })

  const [tab, setTab] = useState(() => {
    if (typeof window === 'undefined') return 'bot'
    const hash = window.location.hash
    if (hash.startsWith('#report')) return 'report'
    if (hash === '#kiosk') return 'kiosk'
    if (hash === '#monitor') return 'monitor'
    if (hash === '#admin') return 'admin'
    if (hash === '#code') return 'code'
    if (hash === '#avr' || hash === '#sim') return 'avr'
    return 'bot'
  })
  const [sourceOpen, setSourceOpen] = useState(false)
  const [voiceOpen, setVoiceOpen] = useState(false)
  const [toast, setToast] = useState(null)
  const fileInputRef = useRef(null)
  const toastTimerRef = useRef(null)
  const toastSeq = useRef(0)

  const switchTab = useCallback(
    (next) => {
      if (next !== 'avr') robotVoice.stopPlayback?.()
      setTab(next)
      try {
        window.history.replaceState(null, '', `#${next}`)
      } catch {
        // hash updates are cosmetic only
      }
    },
    [robotVoice],
  )

  const showToast = useCallback((text, tone = 'ok') => {
    toastSeq.current += 1
    const seq = toastSeq.current
    setToast({ text, tone, seq })
    window.clearTimeout(toastTimerRef.current)
    toastTimerRef.current = window.setTimeout(() => {
      setToast((current) => (current?.seq === seq ? null : current))
    }, 4800)
  }, [])

  useEffect(() => {
    return () => window.clearTimeout(toastTimerRef.current)
  }, [])

  // Physical-feeling keyboard controls: A/B/C/D (or 1/2/3/4) send a real button pulse to the AVR.
  useEffect(() => {
    const onKeyDown = (event) => {
      if (event.repeat || event.ctrlKey || event.metaKey || event.altKey) return
      if (sourceOpen || voiceOpen || tab !== 'avr') return
      const target = event.target
      if (target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA' || target.isContentEditable)) return
      const index = KEY_BUTTONS[event.key.toLowerCase()]
      if (index === undefined) return
      event.preventDefault()
      pressButton(index)
    }
    window.addEventListener('keydown', onKeyDown)
    return () => window.removeEventListener('keydown', onKeyDown)
  }, [pressButton, sourceOpen, voiceOpen, tab])

  const handleCodeBuild = useCallback(
    async (data) => {
      if (!data?.hex) return { ok: false, error: 'Máy chủ biên dịch không trả về tệp .hex.' }
      const result = loadFirmwareHex(data.hex, {
        fileName: 'ban-build-robogia.ino.hex',
        source: 'built',
        fqbn: 'arduino:avr:uno',
        toolchain: 'AVR-GCC 7.3 · arduino-cli (local)',
        compiledAt: new Date().toISOString(),
        ramBytes: data.ramBytes,
        sha256: data.sha256 || null,
      })
      if (result.ok) {
        showToast(
          `Build thành công: flash ${formatBytes(result.info.flashBytes)} · RAM ${data.ramBytes} B — đã nạp vào ATmega328P ở tab AVR Lab.`,
          'ok',
        )
        switchTab('avr')
      } else {
        showToast(result.error || 'Không nạp được .hex vào mô phỏng.', 'bad')
      }
      return result
    },
    [loadFirmwareHex, showToast, switchTab],
  )

  const handleFileChange = async (event) => {
    const file = event.target.files?.[0]
    event.target.value = ''
    if (!file) return
    const result = await uploadFirmware(file)
    if (result.ok) {
      setSourceOpen(false)
      switchTab('avr')
      showToast(`Đã nạp ${file.name} (${formatBytes(result.info.flashBytes)}) và reset ATmega328P.`, 'ok')
    } else {
      showToast(result.error || 'Không đọc được file firmware.', 'bad')
    }
  }

  const handleRestoreDefault = () => {
    restoreDefaultFirmware()
    showToast('Đã khôi phục firmware RoboGia AVR gốc và reset vi điều khiển.', 'ok')
  }

  const handleClearEeprom = () => {
    clearEeprom()
    showToast('Đã xóa hồ sơ EEPROM mô phỏng (0x000–0x3FF = 0xFF) và khởi động lại ATmega328P.', 'ok')
  }

  const handleDownloadHex = () => {
    if (!firmware.hexText) return
    const blob = new Blob([firmware.hexText], { type: 'text/plain;charset=utf-8' })
    const url = URL.createObjectURL(blob)
    const anchor = document.createElement('a')
    anchor.href = url
    anchor.download = firmware.fileName || 'robogia_robot.ino.hex'
    document.body.appendChild(anchor)
    anchor.click()
    anchor.remove()
    window.setTimeout(() => URL.revokeObjectURL(url), 1000)
    showToast(`Đang tải ${anchor.download} — nạp được bằng avrdude hoặc bất kỳ trình mô phỏng AVR nào.`, 'ok')
  }

  const handleReset = () => {
    resetSim()
    showToast('Đã nhấn RESET: ATmega328P khởi động lại từ vector 0x0000, EEPROM được giữ nguyên.', 'ok')
  }

  return (
    <div className="lab-shell">
      <div className="lab-frame">
        <header className="lab-header">
          <div className="lab-brand">
            <span className="lab-brand-mark" aria-hidden="true">
              <svg viewBox="0 0 40 40" width="28" height="28" fill="none">
                <path d="M20 7v-4" stroke="#FF9A62" strokeWidth="2.4" strokeLinecap="round" />
                <circle cx="20" cy="2.6" r="2" fill="#FF9A62" />
                <rect x="7" y="8" width="26" height="23" rx="9" fill="#5FF3DD" />
                <rect x="11" y="14" width="18" height="11" rx="5" fill="#0B1D2B" />
                <circle cx="16" cy="19.5" r="1.9" fill="#5FF3DD" />
                <circle cx="24" cy="19.5" r="1.9" fill="#5FF3DD" />
                <path d="M17.5 23c1.6 1.3 3.4 1.3 5 0" stroke="#5FF3DD" strokeWidth="1.5" strokeLinecap="round" />
                <rect x="2.5" y="15" width="4.5" height="9" rx="2.2" fill="#FF8450" />
                <rect x="33" y="15" width="4.5" height="9" rx="2.2" fill="#FF8450" />
              </svg>
            </span>
            <span className="lab-brand-text">
              <strong>
                robogia<span>.</span>
              </strong>
              <small>Robot đồng hành · Autism Bot</small>
            </span>
            <span className="lab-tag">BOT LAB</span>
          </div>

          <nav className="lab-tabs" role="tablist" aria-label="Chế độ làm việc">
            <button
              type="button"
              role="tab"
              id="lab-tab-bot"
              aria-selected={tab === 'bot'}
              aria-controls="lab-panel-bot"
              className={`lab-tab ${tab === 'bot' ? 'active' : ''}`}
              onClick={() => switchTab('bot')}
            >
              <Bot size={15} />
              <span>Autism Bot</span>
            </button>
            <button
              type="button"
              role="tab"
              id="lab-tab-kiosk"
              aria-selected={tab === 'kiosk'}
              aria-controls="lab-panel-kiosk"
              className={`lab-tab ${tab === 'kiosk' ? 'active' : ''}`}
              onClick={() => switchTab('kiosk')}
            >
              <GraduationCap size={15} />
              <span>Kiosk Học Tập</span>
            </button>
            <button
              type="button"
              role="tab"
              id="lab-tab-monitor"
              aria-selected={tab === 'monitor'}
              aria-controls="lab-panel-monitor"
              className={`lab-tab ${tab === 'monitor' ? 'active' : ''}`}
              onClick={() => switchTab('monitor')}
            >
              <Activity size={15} />
              <span>Giám sát Voice</span>
            </button>
            <button
              type="button"
              role="tab"
              id="lab-tab-avr"
              aria-selected={tab === 'avr'}
              aria-controls="lab-panel-avr"
              className={`lab-tab ${tab === 'avr' ? 'active' : ''}`}
              onClick={() => switchTab('avr')}
            >
              <Cpu size={15} />
              <span>Phần cứng</span>
            </button>
            <button
              type="button"
              role="tab"
              id="lab-tab-report"
              aria-selected={tab === 'report'}
              aria-controls="lab-panel-report"
              className={`lab-tab ${tab === 'report' ? 'active' : ''}`}
              onClick={() => switchTab('report')}
            >
              <BarChart3 size={15} />
              <span>Báo cáo</span>
            </button>
            <button
              type="button"
              role="tab"
              id="lab-tab-admin"
              aria-selected={tab === 'admin'}
              aria-controls="lab-panel-admin"
              className={`lab-tab ${tab === 'admin' ? 'active' : ''}`}
              onClick={() => switchTab('admin')}
            >
              <Settings size={15} />
              <span>Admin</span>
            </button>
          </nav>

          <div className="lab-status" aria-label="Trạng thái mô phỏng">
            <span className={`lab-status-dot ${tab === 'code' ? 'is-code' : tab === 'bot' ? 'is-bot' : ''}`} />
            <b>
              {tab === 'bot'
                ? 'Mô phỏng Autism Bot'
                : tab === 'kiosk'
                  ? 'Kiosk Web Học Tập'
                  : tab === 'monitor'
                    ? 'Giám sát Voice Pipeline'
                    : tab === 'report'
                      ? 'Báo cáo Phụ huynh / Giáo viên'
                      : tab === 'admin'
                        ? 'Quản trị Server & RAG'
                        : 'Phần cứng Robot (Pi + Display + Mic + Loa)'}
            </b>
            <span className="lab-status-sep" />
            <code>
              {tab === 'bot' ? 'autism_bot · bản xem trước' : tab === 'avr' ? firmware.fileName : 'robogia_robot/ · 10 tệp'}
            </code>
          </div>

          {tab !== 'bot' && tab !== 'kiosk' && tab !== 'monitor' && tab !== 'avr' && tab !== 'admin' && tab !== 'report' && (
          <div className="lab-actions" role="group" aria-label="Điều khiển bàn lab">
            <button
              type="button"
              className={`lab-btn lab-btn-voice ${Object.keys(voiceLibrary.clips).length > 0 ? 'has-clips' : ''}`}
              onClick={() => setVoiceOpen(true)}
              aria-label="Mở phòng thu ghi âm đề bài"
              title="Ghi âm giọng đọc đề bài cho DFPlayer Mini (D12)"
            >
              <Mic size={16} />
              <span>Ghi âm</span>
            </button>
            <button
              type="button"
              className={`lab-btn ${soundOn ? 'is-on' : ''}`}
              onClick={toggleSound}
              aria-pressed={soundOn}
              aria-label={soundOn ? 'Tắt âm thanh buzzer' : 'Bật âm thanh buzzer'}
              title={soundOn ? 'Tắt tiếng buzzer (oscillator mô phỏng)' : 'Bật tiếng buzzer'}
            >
              {soundOn ? <Volume2 size={16} /> : <VolumeX size={16} />}
              <span>{soundOn ? 'Âm thanh' : 'Đang tắt'}</span>
            </button>
            <button
              type="button"
              className="lab-btn"
              onClick={() => fileInputRef.current?.click()}
              aria-label="Nạp firmware .hex khác"
              title="Nạp firmware Intel HEX khác vào ATmega328P mô phỏng"
            >
              <Upload size={16} />
              <span>Nạp .hex</span>
            </button>
            <button type="button" className="lab-btn" onClick={() => setSourceOpen(true)} aria-label="Xem mã nguồn firmware" title="Xem mã nguồn C/C++ của firmware">
              <FileCode2 size={16} />
              <span>Mã nguồn</span>
            </button>
            <button type="button" className="lab-btn lab-btn-reset" onClick={handleReset} aria-label="Reset vi điều khiển" title="Reset vi điều khiển (giữ nguyên EEPROM)">
              <RotateCcw size={16} />
              <span>Reset MCU</span>
            </button>
            <input
              ref={fileInputRef}
              type="file"
              accept=".hex,.ihx,.h86,text/plain"
              className="sr-only"
              onChange={handleFileChange}
              aria-label="Chọn tệp firmware Intel HEX"
              tabIndex={-1}
            />
          </div>
          )}
        </header>

        <main
          id={`lab-panel-${tab}`}
          role="tabpanel"
          aria-labelledby={`lab-tab-${tab}`}
          className="lab-main is-full"
        >
          {tab === 'bot' && <AutismBotScene pipeline={voicePipeline} onOpenKiosk={() => switchTab('kiosk')} />}

          {tab === 'kiosk' && (
            <AdaptiveLearningWeb
              pipeline={voicePipeline}
              kioskMode
              onToggleKiosk={() => switchTab('bot')}
            />
          )}

          {tab === 'monitor' && <VoiceMonitorPanel pipeline={voicePipeline} />}

          {tab === 'avr' && <RobotHardwareSim pipeline={voicePipeline} />}

          {tab === 'report' && <ParentReportPanel />}

          {tab === 'admin' && <AdminPanel />}

          {tab === 'code' && (
            <CodeWorkspace firmware={firmware} onApplyBuild={handleCodeBuild} onOpenSim={() => switchTab('avr')} />
          )}
        </main>
      </div>

      {toast && (
        <div className={`lab-toast ${toast.tone === 'bad' ? 'is-bad' : ''}`} role="status" aria-live="polite">
          {toast.tone === 'bad' ? <Code2 size={16} /> : <FileCode2 size={16} />}
          <span>{toast.text}</span>
          <button type="button" className="lab-toast-close" onClick={() => setToast(null)} aria-label="Đóng thông báo">
            ×
          </button>
        </div>
      )}

      <VoiceStudio
        open={voiceOpen}
        onClose={() => setVoiceOpen(false)}
        library={voiceLibrary}
        voice={robotVoice}
        snapshot={snapshot}
      />

      <SourceModal
        open={sourceOpen}
        onClose={() => setSourceOpen(false)}
        firmware={firmware}
        defaultFirmware={defaultFirmware}
        onUploadFirmware={uploadFirmware}
        onRestoreDefault={handleRestoreDefault}
        onDownloadHex={handleDownloadHex}
      />
    </div>
  )
}
