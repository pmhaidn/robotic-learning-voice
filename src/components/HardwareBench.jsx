import { useEffect, useRef, useState } from 'react'
import LcdScreen from './LcdScreen'
import LedMatrixFace from './LedMatrixFace'
import { formatBytes, PHASE_LABELS } from '../lib/labels.js'

const CANVAS_W = 900
const CANVAS_H = 720
const KEYS = ['A', 'B', 'C', 'D']

function useFitScale(ref) {
  const [scale, setScale] = useState(1)
  useEffect(() => {
    const node = ref.current
    if (!node) return
    const update = () => {
      const rect = node.getBoundingClientRect()
      if (!rect.width || !rect.height) return
      setScale(Math.min(rect.width / CANVAS_W, rect.height / CANVAS_H))
    }
    update()
    const observer = new ResizeObserver(update)
    observer.observe(node)
    return () => observer.disconnect()
  }, [ref])
  return scale
}

export default function HardwareBench({ snapshot, lesson, firmware, onButton, speaking = false }) {
  const wrapRef = useRef(null)
  const scale = useFitScale(wrapRef)

  const pins = snapshot?.pins ?? { b: 0, c: 0, d: 0 }
  const pressed = snapshot?.buttons ?? 0
  const leds = snapshot?.leds ?? { active: false }
  const lcd = snapshot?.lcd
  const matrix = snapshot?.matrix
  const cycles = snapshot?.cpu?.cycles ?? 0
  const timeMs = snapshot?.cpu?.timeMs ?? 0
  const audio = snapshot?.audio ?? { active: false, frequency: 0 }
  const voice = snapshot?.voice ?? { playing: false, track: 0 }

  return (
    <section className="bench" aria-label="Bàn mô phỏng phần cứng robot gia sư">
      <div className="bench-top">
        <span className="bench-live">
          <span className="bench-live-dot" /> BÀN MẠCH 3D · MÔ PHỎNG PHẦN CỨNG
        </span>
        <span className="bench-top-chips">
          <span className={`bench-chip ${audio.active ? 'hot' : ''}`}>
            <span className="chip-led" /> {audio.active ? `${Math.round(audio.frequency)} Hz` : 'BUZZER D9'}
          </span>
          <span
            className={`bench-chip ${voice.playing ? 'hot' : ''}`}
            title="DFPlayer Mini nhận lệnh qua D12 (soft-UART 9600 baud). Track N = câu hỏi bank index N − 1."
          >
            <span className="chip-led" /> {voice.playing ? `DFPLAYER · #${String(voice.track).padStart(2, '0')}` : 'VOICE D12'}
          </span>
          <span className="bench-chip">ATmega328P · 16 MHz · 5 V</span>
        </span>
      </div>

      <div className="bench-viewport" ref={wrapRef}>
        {!snapshot || !lcd || !matrix ? (
          <div className="bench-loading">
            <span className="bench-spinner" />
            Đang cấp nguồn 5 V cho ATmega328P…
          </div>
        ) : (
          <div className="bench-canvas" style={{ transform: `translate(-50%, -50%) scale(${scale})` }}>
            <div className="bench-floor-grid" aria-hidden="true" />
            <div className="bench-halo" aria-hidden="true" />

            {/* Jumper loom between the robot modules and the Uno headers */}
            <svg className="bench-wires" viewBox={`0 0 ${CANVAS_W} ${CANVAS_H}`} aria-hidden="true">
              <path d="M446 386 C 498 354, 524 428, 566 440" stroke="#ff9a62" />
              <path d="M448 428 C 506 418, 522 486, 570 478" stroke="#ffd166" />
              <path d="M446 506 C 500 534, 520 514, 572 510" stroke="#2dd4bf" />
              <path d="M444 552 C 496 600, 526 562, 584 548" stroke="#a78bfa" />
              <path d="M452 470 C 504 466, 526 452, 566 458" stroke="#e2e8f0" opacity="0.45" />
              <circle cx="446" cy="386" r="5" fill="#ff9a62" />
              <circle cx="448" cy="428" r="5" fill="#ffd166" />
              <circle cx="446" cy="506" r="5" fill="#2dd4bf" />
              <circle cx="444" cy="552" r="5" fill="#a78bfa" />
              {/* D12 (PB4) -> DFPlayer Mini RX: one-way soft UART 9600 baud */}
              <path d="M 642 194 C 634 276, 588 332, 618 430" stroke="#ffd166" />
              <circle cx="642" cy="194" r="5" fill="#ffd166" />
              <circle cx="618" cy="430" r="5" fill="#ffd166" />
            </svg>

            {/* Labeled probes */}
            <span className="bench-probe probe-face">
              <i /> MAX7219 · LED MATRIX
            </span>
            <span className="bench-probe probe-lcd">
              <i /> HD44780 · 4-BIT BUS
            </span>
            <span className="bench-probe probe-keys">
              <i /> A0–A3 · PULL-UP
            </span>
            <span className="bench-probe probe-voice">
              <i /> DFPLAYER MINI · SOFT-UART D12
            </span>

            {/* ---------------- DFPlayer Mini + speaker ---------------- */}
            <div className="voice-cluster" aria-label="Module phát giọng nói DFPlayer Mini và loa 3W">
              <svg className="dfp-wires" viewBox="0 0 286 228" aria-hidden="true">
                <path d="M 162 80 C 174 77, 184 78, 198 80" stroke="#ef6c57" />
                <path d="M 160 94 C 174 98, 186 97, 198 96" stroke="#94a3b8" />
              </svg>

              <div
                className={`dfp-board ${voice.playing ? 'is-playing' : ''}`}
                role="img"
                aria-label={`Module DFPlayer Mini trên D12${voice.playing ? `, đang phát track ${String(voice.track).padStart(2, '0')}` : ', chờ lệnh'}`}
              >
                <span className="dfp-sd" aria-hidden="true">
                  <i />
                </span>
                <span className="dfp-main-chip" aria-hidden="true">
                  DFPLAYER
                  <em>MINI · YX5200</em>
                </span>
                <span className="dfp-amp" aria-hidden="true" />
                <span className="dfp-led" aria-hidden="true" />
                <span className="dfp-silk" aria-hidden="true">
                  TF · MP3 · 3W
                </span>
                <span className="dfp-pins" aria-hidden="true">
                  {['VCC', 'RX', 'TX', 'GND', 'SPK1', 'SPK2'].map((pin) => (
                    <i key={pin}>{pin}</i>
                  ))}
                </span>
              </div>

              <div
                className={`dfp-speaker ${speaking ? 'is-sounding' : ''}`}
                role="img"
                aria-label={`Loa 3W 4Ω${speaking ? ', đang phát âm thanh' : ''}`}
              >
                <span className="speaker-cone" aria-hidden="true" />
                <span className="speaker-screw s1" aria-hidden="true" />
                <span className="speaker-screw s2" aria-hidden="true" />
                <span className="speaker-screw s3" aria-hidden="true" />
                <span className="speaker-screw s4" aria-hidden="true" />
                <span className="speaker-wave w1" aria-hidden="true" />
                <span className="speaker-wave w2" aria-hidden="true" />
                <span className="speaker-wave w3" aria-hidden="true" />
              </div>

              <span className="dfp-caption dfp-caption-left">DFPLAYER MINI · 3W AMP</span>
              <span className="dfp-caption dfp-caption-right">SPEAKER 3W · 4Ω</span>
            </div>

            {/* ---------------- Robot rig ---------------- */}
            <div className="robot-rig" aria-label="Robot gia sư RoboGia">
              <span className="rig-shadow" aria-hidden="true" />

              <div className="robot-antenna" aria-hidden="true">
                <span className="antenna-tip" />
                <span className="antenna-stem" />
              </div>

              <div className="robot-head">
                <span className="ear ear-left" aria-hidden="true" />
                <span className="ear ear-right" aria-hidden="true" />
                <span className="head-screw screw-left" aria-hidden="true" />
                <span className="head-screw screw-right" aria-hidden="true" />
                <div className="face-bezel">
                  <LedMatrixFace matrix={matrix} />
                  <span className="face-bezel-label">MAX7219</span>
                  <span className="face-bezel-dot" aria-hidden="true" />
                </div>
              </div>

              <div className="robot-neck" aria-hidden="true">
                <span />
                <span />
                <span />
                <span />
              </div>

              <div className="robot-body">
                <span className="body-screw body-screw-tl" aria-hidden="true" />
                <span className="body-screw body-screw-tr" aria-hidden="true" />
                <span className="body-screw body-screw-bl" aria-hidden="true" />
                <span className="body-screw body-screw-br" aria-hidden="true" />

                <div className="lcd-bezel">
                  <div className="lcd-bezel-head">
                    <span>HD44780</span>
                    <span>20×4 CHARACTER LCD · 5V</span>
                  </div>
                  <div className="lcd-glass">
                    <LcdScreen lcd={lcd} />
                  </div>
                  <div className="lcd-pins" aria-hidden="true">
                    <span>1</span>
                    <span>2</span>
                    <span>3</span>
                    <span>4</span>
                    <span>5</span>
                    <span>6</span>
                    <span>7</span>
                    <span>8</span>
                    <span>9</span>
                    <span>10</span>
                    <span>11</span>
                    <span>12</span>
                    <span>13</span>
                    <span>14</span>
                    <span>15</span>
                    <span>16</span>
                  </div>
                </div>

                <div className="body-status-row">
                  <div className={`piezo-grille ${audio.active ? 'buzzing' : ''}`} aria-hidden="true">
                    {Array.from({ length: 12 }).map((_, index) => (
                      <i key={index} />
                    ))}
                  </div>
                  <span className="body-module-label">
                    PIEZO <b>D9</b>
                  </span>
                  <span className="body-status-spacer" />
                  <span className={`status-led ${leds.active ? 'on' : ''}`} title="LED trạng thái nối với D8" />
                  <span className="body-module-label">
                    STATUS <b>D8</b>
                  </span>
                </div>
              </div>

              <div className="robot-base">
                <div className="base-screw-row" aria-hidden="true">
                  <span />
                  <span />
                </div>
                <span className="base-title">BÀN PHÍM TRẢ LỜI</span>
                <div className="key-row">
                  {KEYS.map((label, index) => {
                    const isDown = (pressed & (1 << index)) !== 0
                    return (
                      <div className="key-slot" key={label}>
                        <button
                          type="button"
                          className={`hw-key hw-key-${index} ${isDown ? 'is-down' : ''}`}
                          aria-label={`Nút ${label}`}
                          aria-pressed={isDown}
                          onPointerDown={(event) => {
                            event.preventDefault()
                            onButton(index)
                          }}
                        >
                          <span className="hw-key-cap">{label}</span>
                        </button>
                        <span className="key-pin-label">A{index}</span>
                      </div>
                    )
                  })}
                </div>
                <span className="base-foot-label">D2–D7 → LCD · D10/D11/D13 → MATRIX · D12 → DFPLAYER</span>
              </div>

              <div className="rig-feet" aria-hidden="true">
                <span />
                <span />
              </div>
            </div>

            {/* ---------------- Arduino Uno board ---------------- */}
            <div className="uno-board" aria-label="Bo mạch Arduino Uno với vi điều khiển ATmega328P">
              <div className="uno-pcb">
                <span className="uno-screw uno-screw-1" aria-hidden="true" />
                <span className="uno-screw uno-screw-2" aria-hidden="true" />
                <span className="uno-screw uno-screw-3" aria-hidden="true" />
                <span className="uno-screw uno-screw-4" aria-hidden="true" />

                <div className="uno-usb" aria-hidden="true">
                  <span />
                </div>
                <div className="uno-jack" aria-hidden="true">
                  <span />
                </div>

                <div className="uno-brand">
                  <strong>ARDUINO</strong>
                  <span>UNO · ROBOGIA LAB</span>
                </div>

                <div className="uno-chip" aria-label="ATmega328P">
                  <span className="uno-chip-notch" aria-hidden="true" />
                  <span className="uno-chip-mark" aria-hidden="true" />
                  <span className="uno-chip-text">
                    ATMEGA328P
                    <em>PU · 16 MHz</em>
                  </span>
                  <span className="uno-chip-pins" aria-hidden="true" />
                </div>

                <div className="uno-crystal" aria-hidden="true">
                  <span>16.000</span>
                </div>

                <span className="uno-reset-btn" aria-hidden="true" />
                <span className="uno-led uno-led-on" aria-hidden="true" />
                <span className="uno-led uno-led-tx" aria-hidden="true" />
                <span className="uno-led uno-led-rx" aria-hidden="true" />

                <div className="uno-pin-row pin-row-top" aria-hidden="true">
                  {['D13', 'D12', 'D11', 'D10', 'D9', 'D8'].map((pin) => (
                    <i key={pin}>{pin}</i>
                  ))}
                </div>
                <div className="uno-pin-row pin-row-bottom" aria-hidden="true">
                  {['A0', 'A1', 'A2', 'A3', 'D2', 'D3', 'D4', 'D5', 'D6', 'D7'].map((pin) => (
                    <i key={pin}>{pin}</i>
                  ))}
                </div>

                <span className="uno-tag">ICSP · 5V · GND</span>
              </div>
              <div className="uno-caption">
                <span className="uno-power-dot" /> MẠCH ĐIỀU KHIỂN · nguồn 5 V qua USB
              </div>
            </div>
          </div>
        )}
      </div>

      <footer className="bench-footer">
        <div className="bench-footer-status">
          <span className={`live-dot ${lesson.phase === 'boot' ? 'amber' : ''}`} />
          <b>{PHASE_LABELS[lesson.phase] ?? 'Đang chạy'}</b>
        </div>
        <div className="bench-footer-meta">
          <span>
            <small>FLASH</small> {firmware.flashBytes ? formatBytes(firmware.flashBytes) : '—'}
          </span>
          <span>
            <small>CHU KỲ CPU</small> {cycles.toLocaleString('vi-VN')}
          </span>
          <span>
            <small>t</small> {(timeMs / 1000).toFixed(2)} s
          </span>
        </div>
      </footer>
    </section>
  )
}
