import { useEffect, useRef, useState } from 'react'
import {
  Check,
  CircleAlert,
  Code2,
  FileCode2,
  HardDrive,
  RotateCcw,
  Upload,
  X,
} from 'lucide-react'
import mainIno from '../../firmware/robogia_robot/robogia_robot.ino?raw'
import configH from '../../firmware/robogia_robot/config.h?raw'
import questionsH from '../../firmware/robogia_robot/questions.h?raw'
import questionsCpp from '../../firmware/robogia_robot/questions.cpp?raw'
import robotUiH from '../../firmware/robogia_robot/robot_ui.h?raw'
import robotUiCpp from '../../firmware/robogia_robot/robot_ui.cpp?raw'
import robotAudioH from '../../firmware/robogia_robot/robot_audio.h?raw'
import robotAudioCpp from '../../firmware/robogia_robot/robot_audio.cpp?raw'
import robotVoiceH from '../../firmware/robogia_robot/robot_voice.h?raw'
import robotVoiceCpp from '../../firmware/robogia_robot/robot_voice.cpp?raw'
import { formatBytes } from '../lib/labels.js'

const SOURCE_FILES = [
  {
    id: 'ino',
    name: 'robogia_robot.ino',
    note: 'Chương trình chính · state machine, EEPROM, UART',
    code: mainIno,
  },
  {
    id: 'config',
    name: 'config.h',
    note: 'Sơ đồ chân & hằng số phần cứng',
    code: configH,
  },
  {
    id: 'ui-cpp',
    name: 'robot_ui.cpp',
    note: 'HD44780 4-bit, MAX7219 bit-bang, 14 frame mặt LED',
    code: robotUiCpp,
  },
  {
    id: 'ui-h',
    name: 'robot_ui.h',
    note: 'Giao diện lớp RobotUI',
    code: robotUiH,
  },
  {
    id: 'audio-cpp',
    name: 'robot_audio.cpp',
    note: 'Melody không chặn bằng Timer1 tone()',
    code: robotAudioCpp,
  },
  {
    id: 'audio-h',
    name: 'robot_audio.h',
    note: 'Giao diện lớp RobotAudio',
    code: robotAudioH,
  },
  {
    id: 'voice-cpp',
    name: 'robot_voice.cpp',
    note: 'Soft-UART 9600 baud gửi lệnh DFPlayer Mini trên D12',
    code: robotVoiceCpp,
  },
  {
    id: 'voice-h',
    name: 'robot_voice.h',
    note: 'Giao diện lớp RobotVoice',
    code: robotVoiceH,
  },
  {
    id: 'questions-cpp',
    name: 'questions.cpp',
    note: 'Ngân hàng 24 câu hỏi trong PROGMEM (tự sinh)',
    code: questionsCpp,
  },
  {
    id: 'questions-h',
    name: 'questions.h',
    note: 'Cấu trúc Question & bộ môn',
    code: questionsH,
  },
]

export default function SourceModal({
  open,
  onClose,
  firmware,
  defaultFirmware,
  onUploadFirmware,
  onRestoreDefault,
  onDownloadHex,
}) {
  const [selectedId, setSelectedId] = useState('ino')
  const [uploadState, setUploadState] = useState(null) // { ok, text }
  const dialogRef = useRef(null)
  const uploadRef = useRef(null)

  const selected = SOURCE_FILES.find((file) => file.id === selectedId) ?? SOURCE_FILES[0]
  const lines = selected.code.replace(/\n$/, '').split('\n')
  const runningCustom = firmware.source !== 'builtin'

  useEffect(() => {
    if (!open) return
    setUploadState(null)
    const onKey = (event) => {
      if (event.key === 'Escape') onClose()
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [open, onClose])

  if (!open) return null

  const handleUpload = async (event) => {
    const file = event.target.files?.[0]
    event.target.value = ''
    if (!file) return
    const result = await onUploadFirmware(file)
    if (result.ok) {
      setUploadState({ ok: true, text: `Đã nạp ${file.name} (${formatBytes(result.info.flashBytes)}) và reset ATmega328P.` })
    } else {
      setUploadState({ ok: false, text: result.error })
    }
  }

  return (
    <div
      className="modal-backdrop"
      onMouseDown={(event) => {
        if (event.target === event.currentTarget) onClose()
      }}
    >
      <div className="source-modal" role="dialog" aria-modal="true" aria-label="Mã nguồn firmware RoboGia AVR" ref={dialogRef}>
        <header className="modal-head">
          <div>
            <span className="eyebrow">
              <span className="eyebrow-dot" /> Firmware · AVR-GCC · arduino:avr:uno
            </span>
            <h2>Mã nguồn RoboGia AVR</h2>
            <p>
              {SOURCE_FILES.length} tệp C/C++ biên dịch cho ATmega328P. Bản đang chạy: <b>{firmware.fileName}</b>
              {runningCustom ? (firmware.source === 'built' ? ' (build từ tab Code)' : ' (bạn tải lên)') : ` · v${firmware.version}`}.
            </p>
          </div>
          <button type="button" className="modal-close" onClick={onClose} aria-label="Đóng cửa sổ mã nguồn">
            <X size={20} />
          </button>
        </header>

        <div className="modal-firmware-bar">
          <div className="modal-fw-meta">
            <span>
              <HardDrive size={14} /> Flash <b>{firmware.flashBytes.toLocaleString('vi-VN')} B</b>
            </span>
            <span>
              <Code2 size={14} /> {firmware.fqbn}
            </span>
            <span>{firmware.toolchain}</span>
            {runningCustom && <span className="modal-custom-tag">Firmware tùy chỉnh đang chạy</span>}
          </div>
          <div className="modal-fw-actions">
            <input
              ref={uploadRef}
              type="file"
              accept=".hex,.ihx,.h86,text/plain"
              className="sr-only"
              onChange={handleUpload}
              tabIndex={-1}
            />
            <button type="button" className="mini-btn primary" onClick={() => uploadRef.current?.click()}>
              <Upload size={14} /> Nạp tệp .hex
            </button>
            {runningCustom && (
              <button
                type="button"
                className="mini-btn"
                onClick={() => {
                  onRestoreDefault()
                  setUploadState({ ok: true, text: 'Đã khôi phục firmware RoboGia AVR gốc.' })
                }}
              >
                <RotateCcw size={14} /> Firmware gốc
              </button>
            )}
            <button type="button" className="mini-btn" onClick={() => onDownloadHex()}>
              <FileCode2 size={14} /> Tải .hex
            </button>
          </div>
        </div>
        {uploadState && (
          <div className={`modal-upload-state ${uploadState.ok ? 'ok' : 'bad'}`} role="status">
            {uploadState.ok ? <Check size={15} /> : <CircleAlert size={15} />} {uploadState.text}
          </div>
        )}

        <div className="modal-content">
          <nav className="source-list" aria-label="Danh sách tệp firmware">
            <p className="source-list-title">robogia_robot/</p>
            {SOURCE_FILES.map((file) => (
              <button
                key={file.id}
                type="button"
                className={`source-file ${selected.id === file.id ? 'active' : ''}`}
                onClick={() => setSelectedId(file.id)}
              >
                <FileCode2 size={15} />
                <span>
                  <strong>{file.name}</strong>
                  <small>{file.note}</small>
                </span>
              </button>
            ))}
            <p className="source-list-foot">
              Ngân hàng câu hỏi được sinh tự động từ <code>content/questions.json</code> bởi{' '}
              <code>scripts/build-content.mjs</code>.
            </p>
          </nav>

          <div className="code-pane">
            <div className="code-pane-head">
              <span className="code-file-name">{selected.name}</span>
              <span className="code-file-meta">
                {lines.length} dòng · {formatBytes(new Blob([selected.code]).size)}
              </span>
            </div>
            <div className="code-scroll" tabIndex={0} aria-label={`Nội dung tệp ${selected.name}`}>
              <pre className="code-block">
                {lines.map((line, index) => (
                  <div className="code-row" key={index}>
                    <span className="code-ln" aria-hidden="true">
                      {index + 1}
                    </span>
                    <span className="code-src">{line || ' '}</span>
                  </div>
                ))}
              </pre>
            </div>
          </div>
        </div>

        <footer className="modal-foot">
          <span>
            <Check size={14} /> Firmware mặc định: {defaultFirmware.fileName} · {formatBytes(defaultFirmware.flashBytes)} · RAM{' '}
            {defaultFirmware.ramBytes} B
          </span>
          <button type="button" className="mini-btn" onClick={onClose}>
            Đóng
          </button>
        </footer>
      </div>
    </div>
  )
}
