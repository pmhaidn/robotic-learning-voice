import { useEffect, useRef, useState } from 'react'
import AutismScreen from './AutismScreen'

const STAGE_W = 1040
const STAGE_H = 790

function useFitScale(ref) {
  const [scale, setScale] = useState(1)
  useEffect(() => {
    const node = ref.current
    if (!node) return undefined
    const update = () => {
      const rect = node.getBoundingClientRect()
      if (!rect.width || !rect.height) return
      setScale(Math.min(rect.width / STAGE_W, rect.height / STAGE_H))
    }
    update()
    const observer = new ResizeObserver(update)
    observer.observe(node)
    return () => observer.disconnect()
  }, [ref])
  return scale
}

const GESTURE_PRESETS = [
  { key: 'idle', label: 'Nghỉ' },
  { key: 'wave', label: '👋 Vẫy tay' },
  { key: 'cheer', label: '🎉 Hoan hô' },
  { key: 'think', label: '🤔 Suy nghĩ' },
  { key: 'encourage', label: '💪 Động viên' },
]

export default function AutismBotScene({ pipeline, onOpenKiosk }) {
  const wrapRef = useRef(null)
  const scale = useFitScale(wrapRef)
  const [manualGesture, setManualGesture] = useState(null)
  const manualTimerRef = useRef(null)

  // Map live robotState & expression to arm gesture automatically
  const autoGesture = (() => {
    const st = pipeline?.robotState
    const expr = pipeline?.expression
    if (st === 'listening') return 'listen'
    if (st === 'thinking') return 'think'
    if (st === 'speaking') return expr === 'encouraging' ? 'encourage' : 'wave'
    if (st === 'acting') return 'cheer'
    if (expr === 'surprised') return 'cheer'
    return 'idle'
  })()

  const activeGesture = manualGesture || autoGesture

  const triggerGesture = (key) => {
    window.clearTimeout(manualTimerRef.current)
    setManualGesture(key)
    if (key !== 'idle') {
      manualTimerRef.current = window.setTimeout(() => setManualGesture(null), 2600)
    }
  }

  useEffect(() => () => window.clearTimeout(manualTimerRef.current), [])

  return (
    <section className="ab-bench" aria-label="Mô phỏng robot đồng hành Autism Bot">
      <div className="ab-bench-top">
        <span className="ab-live-badge">
          <span className="ab-live-dot" /> AUTISM BOT · BẢN MÔ PHỎNG TƯƠNG TÁC
        </span>
        <div className="ab-gesture-bar" role="group" aria-label="Cử chỉ cánh tay robot">
          {GESTURE_PRESETS.map((g) => (
            <button
              key={g.key}
              type="button"
              className={`ab-gesture-btn ${activeGesture === g.key ? 'is-active' : ''}`}
              onClick={() => triggerGesture(g.key)}
            >
              {g.label}
            </button>
          ))}
        </div>
      </div>

      <div className="ab-viewport" ref={wrapRef}>
        <div className="ab-scene" style={{ transform: `translate(-50%, -50%) scale(${scale})` }}>
          {/* softly blurred room background, like the real product photo */}
          <div className="ab-room" aria-hidden="true">
            <span className="ab-room-bed" />
            <span className="ab-room-dresser" />
            <span className="ab-room-fan" />
            <span className="ab-room-light" />
          </div>
          <div className="ab-desk" aria-hidden="true" />
          <div className="ab-robot-shadow" aria-hidden="true" />

          {/* two white antennas on top of the head */}
          <span className="ab-antenna ab-antenna-left" aria-hidden="true" />
          <span className="ab-antenna ab-antenna-right" aria-hidden="true" />

          {/* yellow 3D-printed arms (animated by activeGesture) */}
          <svg className={`ab-arms is-gesture-${activeGesture}`} viewBox="0 0 1040 790" aria-hidden="true">
            <defs>
              <linearGradient id="abArmYellow" x1="0" y1="0" x2="0" y2="1">
                <stop offset="0" stopColor="#ffe46b" />
                <stop offset="0.45" stopColor="#f4c927" />
                <stop offset="1" stopColor="#c9970f" />
              </linearGradient>
              <linearGradient id="abArmYellowH" x1="0" y1="0" x2="1" y2="1">
                <stop offset="0" stopColor="#fff08f" />
                <stop offset="0.5" stopColor="#f6cb2e" />
                <stop offset="1" stopColor="#d1a012" />
              </linearGradient>
            </defs>

            {/* left gripper arm (shoulder pivot 198, 498) */}
            <g className="ab-arm-left" style={{ filter: 'drop-shadow(0 16px 12px rgba(0,0,0,.35))' }}>
              <rect x="66" y="471" width="132" height="54" rx="18" fill="url(#abArmYellow)" />
              <rect x="74" y="476" width="118" height="9" rx="4.5" fill="rgba(255,255,255,.35)" />
              <rect x="9" y="438" width="88" height="47" rx="15" fill="url(#abArmYellowH)" />
              <rect x="9" y="497" width="88" height="44" rx="15" fill="url(#abArmYellow)" />
              <rect x="58" y="466" width="42" height="56" rx="13" fill="url(#abArmYellow)" />
              <rect x="18" y="447" width="64" height="8" rx="4" fill="rgba(255,255,255,.38)" />
              <circle cx="198" cy="498" r="24" fill="#23262b" />
              <circle cx="198" cy="498" r="11" fill="#3d424a" />
            </g>

            {/* right support arm (shoulder pivot 850, 468) */}
            <g className="ab-arm-right" style={{ filter: 'drop-shadow(0 18px 14px rgba(0,0,0,.4))' }}>
              <path
                d="M 850 470 C 902 482, 926 532, 936 600 C 942 650, 952 686, 982 702"
                fill="none"
                stroke="#9c760c"
                strokeWidth="54"
                strokeLinecap="round"
              />
              <path
                d="M 850 470 C 902 482, 926 532, 936 600 C 942 650, 952 686, 982 702"
                fill="none"
                stroke="url(#abArmYellow)"
                strokeWidth="46"
                strokeLinecap="round"
              />
              <path
                d="M 836 466 C 870 480, 890 514, 903 562"
                fill="none"
                stroke="rgba(255,255,255,.36)"
                strokeWidth="7"
                strokeLinecap="round"
              />
              <rect x="956" y="684" width="58" height="44" rx="15" fill="url(#abArmYellowH)" transform="rotate(14 985 706)" />
              <circle cx="850" cy="468" r="23" fill="#23262b" />
              <circle cx="850" cy="468" r="10" fill="#3d424a" />
            </g>
          </svg>

          {/* neck + torso + tablet screen */}
          <span className="ab-neck" aria-hidden="true" />

          <div className="ab-torso">
            <div className="ab-tablet">
              <AutismScreen pipeline={pipeline} onOpenKiosk={onOpenKiosk} />
            </div>
          </div>

          {/* head */}
          <div className="ab-head">
            <span className="ab-lens" aria-hidden="true">
              <i className="ab-lens-glass" />
              <i className="ab-lens-led" />
            </span>
            <span className="ab-brow ab-brow-left" aria-hidden="true" />
            <span className="ab-brow ab-brow-right" aria-hidden="true" />
            <span className="ab-wordmark" aria-label="Autism Bot">
              AUTISM BOT
            </span>
            <span className="ab-smile" aria-hidden="true" />
          </div>

          <div className="ab-tip">Chạm hoặc ra lệnh micro trên trang web nhúng · bấm “Quét ngay” để quét tập trung</div>
        </div>
      </div>

      <footer className="ab-bench-foot">
        <span className="ab-foot-left">
          <span className="ab-foot-dot" /> Màn hình nhúng trong thân robot · tương tác trực tiếp
        </span>
        <span className="ab-foot-meta">Web nhúng: iframe ngoài (micro + cảm ứng) · Tập trung & sóng não: mô phỏng</span>
      </footer>
    </section>
  )
}
