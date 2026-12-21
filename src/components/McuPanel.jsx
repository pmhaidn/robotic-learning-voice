import { useEffect, useRef, useState } from 'react'
import {
  CircuitBoard,
  Code2,
  Database,
  FileCode2,
  RotateCcw,
  Star,
  Terminal,
  Trash2,
} from 'lucide-react'
import { SUBJECT_INFO } from '../data/questionBank.js'

const LEFT_PINS = [
  { group: 'c', bit: 0, port: 'PC0', alias: 'A0', role: 'Nút A' },
  { group: 'c', bit: 1, port: 'PC1', alias: 'A1', role: 'Nút B' },
  { group: 'c', bit: 2, port: 'PC2', alias: 'A2', role: 'Nút C' },
  { group: 'c', bit: 3, port: 'PC3', alias: 'A3', role: 'Nút D' },
  { group: 'd', bit: 2, port: 'PD2', alias: 'D2', role: 'LCD D7' },
  { group: 'd', bit: 3, port: 'PD3', alias: 'D3', role: 'LCD D6' },
  { group: 'd', bit: 4, port: 'PD4', alias: 'D4', role: 'LCD D5' },
  { group: 'd', bit: 5, port: 'PD5', alias: 'D5', role: 'LCD D4' },
  { group: 'd', bit: 6, port: 'PD6', alias: 'D6', role: 'LCD EN' },
  { group: 'd', bit: 7, port: 'PD7', alias: 'D7', role: 'LCD RS' },
]

const RIGHT_PINS = [
  { group: 'b', bit: 0, port: 'PB0', alias: 'D8', role: 'LED trạng thái' },
  { group: 'b', bit: 1, port: 'PB1', alias: 'D9', role: 'Buzzer (OC1A)' },
  { group: 'b', bit: 2, port: 'PB2', alias: 'D10', role: 'MAX7219 CS' },
  { group: 'b', bit: 3, port: 'PB3', alias: 'D11', role: 'MAX7219 DIN' },
  { group: 'b', bit: 4, port: 'PB4', alias: 'D12', role: 'DFPlayer Mini TX (giọng nói)' },
  { group: 'b', bit: 5, port: 'PB5', alias: 'D13', role: 'MAX7219 CLK' },
]

function pinHigh(pin, snapshot) {
  if (pin.group === 'c') {
    const pressed = ((snapshot?.buttons ?? 0) >> pin.bit) & 1
    return !pressed
  }
  const value = pin.group === 'd' ? snapshot?.pins?.d ?? 0 : snapshot?.pins?.b ?? 0
  return ((value >> pin.bit) & 1) === 1
}

function ChipTab({ snapshot, firmware }) {
  const profile = snapshot?.profile ?? { valid: false, bestScores: [0, 0, 0, 0], bestStars: [0, 0, 0, 0], sessions: 0 }
  const pc = snapshot?.cpu?.pc ?? 0

  return (
    <div className="chip-tab">
      <div className="chip-visual" aria-label="Sơ đồ chân ATmega328P trực tiếp">
        <div className="chip-pin-col">
          {LEFT_PINS.map((pin) => {
            const high = pinHigh(pin, snapshot)
            const pressed = pin.group === 'c' && (((snapshot?.buttons ?? 0) >> pin.bit) & 1) === 1
            return (
              <div
                className={`chip-pin-row ${high ? 'is-high' : 'is-low'} ${pressed ? 'is-pressed' : ''}`}
                key={pin.port}
                title={`${pin.port} · Arduino ${pin.alias} · ${pin.role}`}
              >
                <span className="pin-port">{pin.port}</span>
                <span className="pin-pad" />
                <span className="pin-alias">{pin.alias}</span>
              </div>
            )
          })}
        </div>
        <div className="chip-body">
          <span className="chip-notch" aria-hidden="true" />
          <span className="chip-vendor">MICROCHIP</span>
          <strong>
            ATmega
            <br />
            328P
          </strong>
          <small>PU · 16 MHz</small>
          <span className="chip-running">
            <i /> RUN
          </span>
        </div>
        <div className="chip-pin-col right">
          {RIGHT_PINS.map((pin) => {
            const high = pinHigh(pin, snapshot)
            return (
              <div
                className={`chip-pin-row ${high ? 'is-high' : 'is-low'}`}
                key={pin.port}
                title={`${pin.port} · Arduino ${pin.alias} · ${pin.role}`}
              >
                <span className="pin-alias">{pin.alias}</span>
                <span className="pin-pad" />
                <span className="pin-port">{pin.port}</span>
              </div>
            )
          })}
        </div>
      </div>

      <div className="chip-side">
        <div className="chip-side-head">
          <div>
            <strong>EEPROM · 1 KB</strong>
            <small>Hồ sơ lưu trên trình duyệt</small>
          </div>
          <span className="chip-side-pc">
            <CircuitBoard size={13} /> PC 0x{pc.toString(16).padStart(4, '0').toUpperCase()}
          </span>
        </div>

        <div className="eeprom-grid">
          {SUBJECT_INFO.map((subject, index) => {
            const score = profile.bestScores[index] ?? 0
            const stars = profile.bestStars[index] ?? 0
            return (
              <div
                className="eeprom-card"
                key={subject.key}
                style={{ '--subj-color': subject.color, '--subj-soft': subject.soft }}
              >
                <div className="eeprom-top">
                  <span>{subject.name}</span>
                  <code>0x{String(4 + index).padStart(2, '0')}</code>
                </div>
                <strong>
                  {score}
                  <small>điểm</small>
                </strong>
                <div className="eeprom-foot">
                  <span className="eeprom-stars" aria-label={`${stars} trên 3 sao`}>
                    {[0, 1, 2].map((star) => (
                      <Star key={star} size={11} fill={star < stars ? 'currentColor' : 'none'} />
                    ))}
                  </span>
                  <em>{score > 0 ? 'đã lưu' : 'trống'}</em>
                </div>
              </div>
            )
          })}
        </div>

        <div className="chip-side-foot">
          <span>
            <Database size={12} /> {profile.sessions} lượt hoàn thành
          </span>
          <span>
            RAM {firmware.ramBytes ?? '—'}/{firmware.ramMax ?? 2048} B
          </span>
        </div>
      </div>
    </div>
  )
}

function highlightLine(line) {
  if (!line.startsWith('EVT|')) return [{ text: line, cls: '' }]
  const parts = line.split('|')
  const type = parts[1]
  const colors = {
    BOOT: 'evt-boot',
    PROFILE: 'evt-profile',
    MENU: 'evt-menu',
    START: 'evt-start',
    ASK: 'evt-ask',
    HINT: 'evt-hint',
    RESUME: 'evt-resume',
    ANS: 'evt-ans',
    RESULT: 'evt-result',
  }
  return [
    { text: `EVT|${type}`, cls: colors[type] ?? 'evt-plain' },
    { text: parts.length > 2 ? `|${parts.slice(2).join('|')}` : '', cls: 'evt-args' },
  ]
}

function UartTab({ serialLines }) {
  const listRef = useRef(null)
  useEffect(() => {
    const node = listRef.current
    if (node) node.scrollTop = node.scrollHeight
  }, [serialLines.length])

  return (
    <div className="uart-tab">
      <div className="uart-bar">
        <span className="uart-port">
          <Terminal size={13} /> UART0 · TX D1 → USB
        </span>
        <span>115200 baud · 8N1</span>
        <span>{serialLines.length} dòng</span>
      </div>
      <div className="uart-log" ref={listRef} role="log" aria-label="Nhật ký UART từ vi điều khiển">
        {serialLines.length === 0 ? (
          <p className="uart-empty">Chưa có dữ liệu. Firmware sẽ in các dòng EVT|… khi khởi động xong.</p>
        ) : (
          serialLines.map((line, index) => (
            <div className="uart-line" key={`${index}-${line}`}>
              <span className="uart-index">{String(index + 1).padStart(2, '0')}</span>
              <span className="uart-text">
                {highlightLine(line).map((piece, pieceIndex) =>
                  piece.text ? (
                    <span key={pieceIndex} className={piece.cls}>
                      {piece.text}
                    </span>
                  ) : null,
                )}
              </span>
            </div>
          ))
        )}
      </div>
    </div>
  )
}

function FirmwareTab({ firmware, onOpenSource, onUploadClick, clearEeprom, onDownloadHex }) {
  const isBuiltin = firmware.source === 'builtin'
  const compiled = firmware.compiledAt ? new Date(firmware.compiledAt).toLocaleString('vi-VN') : '—'

  return (
    <div className="fw-tab">
      <div className="fw-summary">
        <div className="fw-file">
          <span className="fw-file-icon">
            <FileCode2 size={20} />
          </span>
          <div>
            <strong>{firmware.fileName}</strong>
            <small>
              {isBuiltin
                ? `RoboGia AVR v${firmware.version} · ${firmware.fqbn}`
                : firmware.source === 'built'
                  ? 'Bản build từ tab Code · AVR-GCC · Intel HEX'
                  : 'Firmware do bạn tải lên · Intel HEX'}
            </small>
          </div>
        </div>

        <div className="fw-usage">
          <div className="fw-usage-row">
            <span>Flash</span>
            <div className="fw-bar">
              <i style={{ width: `${Math.min(100, firmware.flashPercent ?? 0)}%` }} />
            </div>
            <b>
              {firmware.flashBytes?.toLocaleString('vi-VN')}/{firmware.flashMax?.toLocaleString('vi-VN')} B
            </b>
          </div>
          <div className="fw-usage-row">
            <span>SRAM</span>
            <div className="fw-bar">
              <i
                className="ram"
                style={{
                  width: `${firmware.ramPercent != null ? Math.min(100, firmware.ramPercent) : isBuiltin ? 16 : 0}%`,
                }}
              />
            </div>
            <b>{firmware.ramBytes != null ? `${firmware.ramBytes}/2048 B` : 'không rõ'}</b>
          </div>
        </div>
      </div>

      <dl className="fw-facts">
        <div>
          <dt>Vi điều khiển</dt>
          <dd>{isBuiltin ? 'ATmega328P @ 16 MHz' : 'ATmega328P (giả định)'}</dd>
        </div>
        <div>
          <dt>Biên dịch</dt>
          <dd>{isBuiltin ? firmware.toolchain : firmware.source === 'built' ? firmware.toolchain || 'AVR-GCC · arduino-cli' : 'Tệp .hex tải lên'}</dd>
        </div>
        <div>
          <dt>Thời điểm</dt>
          <dd>{compiled}</dd>
        </div>
        <div>
          <dt>SHA-256</dt>
          <dd className="mono">{firmware.sha256 ? `${firmware.sha256.slice(0, 16)}…` : '—'}</dd>
        </div>
      </dl>

      <div className="fw-actions">
        {isBuiltin && (
          <button type="button" className="mini-btn primary" onClick={onOpenSource}>
            <Code2 size={14} /> Xem mã nguồn C++
          </button>
        )}
        <button type="button" className="mini-btn" onClick={onDownloadHex}>
          <RotateCcw size={14} className="flip-icon" /> Tải tệp .hex
        </button>
        <button type="button" className="mini-btn" onClick={onUploadClick}>
          <FileCode2 size={14} /> Nạp .hex khác
        </button>
        {clearEeprom && (
          <button type="button" className="mini-btn danger" onClick={clearEeprom} title="Xóa toàn bộ hồ sơ EEPROM mô phỏng và khởi động lại">
            <Trash2 size={14} /> Xóa EEPROM
          </button>
        )}
      </div>
    </div>
  )
}

export default function McuPanel({
  snapshot,
  firmware,
  serialLines,
  onOpenSource,
  onUploadClick,
  onClearEeprom,
  onDownloadHex,
}) {
  const [tab, setTab] = useState('chip')
  const eventCount = serialLines.filter((line) => line.startsWith('EVT|')).length

  return (
    <section className="mcu-panel" aria-label="Vi mạch, UART và firmware">
      <div className="mcu-tabs" role="tablist" aria-label="Thông tin vi điều khiển">
        <button
          type="button"
          role="tab"
          aria-selected={tab === 'chip'}
          className={`mcu-tab ${tab === 'chip' ? 'active' : ''}`}
          onClick={() => setTab('chip')}
        >
          <CircuitBoard size={15} /> Vi mạch
        </button>
        <button
          type="button"
          role="tab"
          aria-selected={tab === 'uart'}
          className={`mcu-tab ${tab === 'uart' ? 'active' : ''}`}
          onClick={() => setTab('uart')}
        >
          <Terminal size={15} /> UART <span className="mcu-tab-count">{eventCount}</span>
        </button>
        <button
          type="button"
          role="tab"
          aria-selected={tab === 'fw'}
          className={`mcu-tab ${tab === 'fw' ? 'active' : ''}`}
          onClick={() => setTab('fw')}
        >
          <FileCode2 size={15} /> Firmware
        </button>
        <span className="mcu-tab-spacer" />
        <button type="button" className="mcu-source-btn" onClick={onOpenSource} title="Mở toàn bộ mã nguồn firmware">
          <Code2 size={15} /> <span>Mã nguồn</span>
        </button>
      </div>

      <div className="mcu-body">
        {tab === 'chip' && <ChipTab snapshot={snapshot} firmware={firmware} />}
        {tab === 'uart' && <UartTab serialLines={serialLines} />}
        {tab === 'fw' && (
          <FirmwareTab
            firmware={firmware}
            onOpenSource={onOpenSource}
            onUploadClick={onUploadClick}
            onClearEeprom={onClearEeprom}
            onDownloadHex={onDownloadHex}
          />
        )}
      </div>
    </section>
  )
}
