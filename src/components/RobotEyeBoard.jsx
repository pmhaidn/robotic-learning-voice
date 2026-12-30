import { memo, useEffect, useRef, useState } from 'react'

export const EYE_EXPRESSIONS = [
  { key: 'happy', label: '😊 Vui vẻ', color: '#38f5e0' },
  { key: 'wink', label: '😉 Nháy mắt', color: '#38bdf8' },
  { key: 'encouraging', label: '🥰 Tươi cười', color: '#34d399' },
  { key: 'love', label: '😍 Yêu thích', color: '#fb7185' },
  { key: 'surprised', label: '😮 Ngạc nhiên', color: '#fbbf24' },
  { key: 'thinking', label: '🤔 Suy nghĩ', color: '#f59e0b' },
  { key: 'listening', label: '👂 Đang nghe', color: '#38bdf8' },
  { key: 'speaking', label: '🗣️ Đang nói', color: '#a78bfa' },
  { key: 'sleepy', label: '😴 Buồn ngủ', color: '#818cf8' },
  { key: 'sad', label: '😢 Buồn', color: '#60a5fa' },
]

// Dual LED matrix: 26 columns x 8 rows
// Left eye sits around cols 2..10, right eye sits around cols 15..23
const COLS = 26
const ROWS = 8
const CELL = 9
const PAD_X = 7
const PAD_Y = 7
const CANVAS_W = COLS * CELL + PAD_X * 2 // 248
const CANVAS_H = ROWS * CELL + PAD_Y * 2 // 86

function makeEmptyGrid() {
  return Array.from({ length: ROWS }, () => Array(COLS).fill(0))
}

function setPx(grid, r, c, v = 1) {
  if (r >= 0 && r < ROWS && c >= 0 && c < COLS) {
    grid[r][c] = Math.max(grid[r][c], v)
  }
}

function fillRect(grid, r0, c0, h, w, v = 1) {
  for (let r = r0; r < r0 + h; r++) {
    for (let c = c0; c < c0 + w; c++) {
      setPx(grid, r, c, v)
    }
  }
}

function drawRoundedEye(grid, cx, cy, halfW, halfH, brightness = 1) {
  for (let r = 0; r < ROWS; r++) {
    for (let c = 0; c < COLS; c++) {
      const dx = (c - cx) / Math.max(0.5, halfW)
      const dy = (r - cy) / Math.max(0.5, halfH)
      // Superellipse for cute robotic rounded-rect eyes
      const d = Math.pow(Math.abs(dx), 3) + Math.pow(Math.abs(dy), 3)
      if (d <= 1.05) {
        setPx(grid, r, c, brightness)
      }
    }
  }
}

function drawArcUp(grid, cx, cy, width, thickness = 1.5) {
  const half = Math.floor(width / 2)
  for (let c = cx - half; c <= cx + half; c++) {
    const t = (c - cx) / Math.max(1, half)
    const r = Math.round(cy - (1 - t * t) * 2.4)
    setPx(grid, r, c, 1)
    if (thickness > 1) setPx(grid, r + 1, c, 0.9)
  }
}

function drawHeart(grid, r0, c0) {
  const pattern = [
    '01100110',
    '11111111',
    '11111111',
    '11111111',
    '01111110',
    '00111100',
    '00011000',
  ]
  for (let r = 0; r < pattern.length; r++) {
    for (let c = 0; c < pattern[r].length; c++) {
      if (pattern[r][c] === '1') setPx(grid, r0 + r, c0 + c, 1)
    }
  }
}

function drawWinkLeft(grid, cx, cy) {
  // Cute '>' style wink
  const coords = [
    [-2, -2], [-1, -1], [0, 0], [1, -1], [2, -2],
    [-2, -1], [-1, 0], [0, 1], [1, 0], [2, -1],
  ]
  coords.forEach(([dr, dc]) => setPx(grid, cy + dr, cx + dc, 1))
}

function drawWinkRight(grid, cx, cy) {
  // Cute '<' style wink
  const coords = [
    [-2, 2], [-1, 1], [0, 0], [1, 1], [2, 2],
    [-2, 1], [-1, 0], [0, -1], [1, 0], [2, 1],
  ]
  coords.forEach(([dr, dc]) => setPx(grid, cy + dr, cx + dc, 1))
}

function drawFlatLine(grid, cx, r, width) {
  const half = Math.floor(width / 2)
  fillRect(grid, r, cx - half, 1, half * 2 + 1, 1)
}

function buildExpressionFrame(expression, blinkStage, tick) {
  const grid = makeEmptyGrid()
  const leftCx = 6
  const rightCx = 19
  const midY = 3.5

  // Blink override for most open-eye expressions
  if (blinkStage === 2) {
    drawFlatLine(grid, leftCx, 4, 6)
    drawFlatLine(grid, rightCx, 4, 6)
    return grid
  }

  if (blinkStage === 1) {
    drawRoundedEye(grid, leftCx, 4, 3.2, 1.15, 0.95)
    drawRoundedEye(grid, rightCx, 4, 3.2, 1.15, 0.95)
    return grid
  }

  switch (expression) {
    case 'wink': {
      drawRoundedEye(grid, leftCx, midY, 2.8, 2.6, 1)
      // subtle sparkle
      setPx(grid, 2, 5, 0.45)
      drawWinkRight(grid, rightCx, 4)
      break
    }
    case 'love': {
      const pulse = tick % 2 === 0 ? 0 : 1
      drawHeart(grid, pulse === 0 ? 0 : 1, 2)
      drawHeart(grid, pulse === 0 ? 0 : 1, 16)
      break
    }
    case 'encouraging': {
      drawArcUp(grid, leftCx, 5, 6, 2)
      drawArcUp(grid, rightCx, 5, 6, 2)
      break
    }
    case 'surprised': {
      // Big hollow-feeling bright eyes
      drawRoundedEye(grid, leftCx, midY, 3.0, 3.2, 1)
      drawRoundedEye(grid, rightCx, midY, 3.0, 3.2, 1)
      // tiny dark pupil glint inside
      grid[3][leftCx] = 0.15
      grid[3][rightCx] = 0.15
      break
    }
    case 'thinking': {
      const shift = Math.sin(tick * 0.85) > 0.35 ? 1 : Math.sin(tick * 0.85) < -0.35 ? -1 : 0
      // Left eye slightly squinted, right eye glancing
      drawRoundedEye(grid, leftCx + shift, 3.6, 2.6, 1.7, 0.95)
      drawRoundedEye(grid, rightCx + shift, 3.2, 2.7, 2.4, 1)
      // Subtle raised thought dot on top right
      if (tick % 3 !== 0) setPx(grid, 0, 24, 0.9)
      if (tick % 3 === 2) setPx(grid, 1, 25, 0.6)
      break
    }
    case 'listening': {
      const pulseH = 2.6 + (tick % 2 === 0 ? 0.35 : -0.2)
      drawRoundedEye(grid, leftCx, midY, 2.6, pulseH, 1)
      drawRoundedEye(grid, rightCx, midY, 2.6, pulseH, 1)
      // tiny audio equalizer dot between eyes
      if (tick % 2 === 0) {
        setPx(grid, 3, 12, 0.8)
        setPx(grid, 4, 13, 0.8)
      } else {
        setPx(grid, 4, 12, 0.7)
        setPx(grid, 3, 13, 0.7)
      }
      break
    }
    case 'speaking': {
      const bounce = tick % 2 === 0 ? -0.3 : 0.3
      drawRoundedEye(grid, leftCx, midY + bounce, 2.7, 2.4, 1)
      drawRoundedEye(grid, rightCx, midY + bounce, 2.7, 2.4, 1)
      // small animated voice bars in bottom center
      const barH = (tick % 3) + 1
      for (let r = ROWS - barH; r < ROWS; r++) {
        setPx(grid, r, 12, 0.9)
        setPx(grid, r, 13, 0.9)
      }
      break
    }
    case 'sleepy': {
      const droop = tick % 4 === 0 ? 1 : 0
      fillRect(grid, 4 + droop, leftCx - 3, 1, 7, 0.85)
      fillRect(grid, 5 + droop, leftCx - 2, 1, 5, 0.6)
      fillRect(grid, 4 + droop, rightCx - 3, 1, 7, 0.85)
      fillRect(grid, 5 + droop, rightCx - 2, 1, 5, 0.6)
      // tiny floating 'z' dot
      if (tick % 3 === 1) setPx(grid, 1, 24, 0.75)
      if (tick % 3 === 2) setPx(grid, 0, 25, 0.6)
      break
    }
    case 'sad': {
      // Gently drooping eyes slanted downward outward
      drawRoundedEye(grid, leftCx, 4.5, 2.5, 1.9, 0.92)
      drawRoundedEye(grid, rightCx, 4.5, 2.5, 1.9, 0.92)
      // shave top outer corners for expressive sad slope
      grid[2][leftCx - 2] = 0
      grid[2][leftCx - 1] = 0
      grid[3][leftCx - 2] = 0
      grid[2][rightCx + 2] = 0
      grid[2][rightCx + 1] = 0
      grid[3][rightCx + 2] = 0
      // tiny tear dot
      if (tick % 2 === 0) setPx(grid, 6, leftCx - 2, 0.9)
      else setPx(grid, 7, leftCx - 2, 0.7)
      break
    }
    case 'happy':
    default: {
      drawRoundedEye(grid, leftCx, midY, 2.8, 2.6, 1)
      drawRoundedEye(grid, rightCx, midY, 2.8, 2.6, 1)
      break
    }
  }

  return grid
}

function getExprColor(expression) {
  return EYE_EXPRESSIONS.find((e) => e.key === expression)?.color || '#38f5e0'
}

function hexToRgba(hex, alpha) {
  const clean = hex.replace('#', '')
  const r = parseInt(clean.slice(0, 2), 16)
  const g = parseInt(clean.slice(2, 4), 16)
  const b = parseInt(clean.slice(4, 6), 16)
  return `rgba(${r}, ${g}, ${b}, ${alpha})`
}

function drawEyeMatrix(canvas, grid, color) {
  const ctx = canvas.getContext('2d')
  if (!ctx) return

  ctx.clearRect(0, 0, CANVAS_W, CANVAS_H)

  // Deep matte OLED/LED matrix glass
  ctx.fillStyle = '#060c13'
  ctx.beginPath()
  ctx.roundRect(0, 0, CANVAS_W, CANVAS_H, 10)
  ctx.fill()

  // Subtle horizontal scanline glow background
  const bgGlow = ctx.createRadialGradient(
    CANVAS_W / 2,
    CANVAS_H / 2,
    8,
    CANVAS_W / 2,
    CANVAS_H / 2,
    CANVAS_W * 0.52,
  )
  bgGlow.addColorStop(0, hexToRgba(color, 0.08))
  bgGlow.addColorStop(1, 'rgba(0,0,0,0)')
  ctx.fillStyle = bgGlow
  ctx.fillRect(0, 0, CANVAS_W, CANVAS_H)

  for (let r = 0; r < ROWS; r++) {
    for (let c = 0; c < COLS; c++) {
      const cx = PAD_X + c * CELL + CELL / 2
      const cy = PAD_Y + r * CELL + CELL / 2
      const val = grid[r][c]

      if (val <= 0) {
        ctx.fillStyle = '#121f2b'
        ctx.beginPath()
        ctx.arc(cx, cy, 2.75, 0, Math.PI * 2)
        ctx.fill()
        continue
      }

      ctx.save()
      ctx.shadowColor = color
      ctx.shadowBlur = 7 * val
      const g = ctx.createRadialGradient(cx - 0.6, cy - 0.6, 0.3, cx, cy, 3.6)
      g.addColorStop(0, '#f2fffd')
      g.addColorStop(0.45, hexToRgba(color, Math.min(1, 0.85 * val + 0.15)))
      g.addColorStop(1, hexToRgba(color, 0.65 * val))
      ctx.fillStyle = g
      ctx.beginPath()
      ctx.arc(cx, cy, 3.1, 0, Math.PI * 2)
      ctx.fill()
      ctx.restore()
    }
  }
}

function RobotEyeBoard({ expression = 'happy', onClick }) {
  const canvasRef = useRef(null)
  const [blinkStage, setBlinkStage] = useState(0) // 0 open, 1 half, 2 closed
  const [tick, setTick] = useState(0)
  const blinkTimersRef = useRef([])

  const clearBlinkTimers = () => {
    blinkTimersRef.current.forEach((id) => window.clearTimeout(id))
    blinkTimersRef.current = []
  }

  const runBlink = (doubleBlink = false) => {
    clearBlinkTimers()
    setBlinkStage(1)
    blinkTimersRef.current.push(window.setTimeout(() => setBlinkStage(2), 45))
    blinkTimersRef.current.push(window.setTimeout(() => setBlinkStage(1), 155))
    blinkTimersRef.current.push(window.setTimeout(() => setBlinkStage(0), 215))

    if (doubleBlink) {
      blinkTimersRef.current.push(window.setTimeout(() => setBlinkStage(1), 360))
      blinkTimersRef.current.push(window.setTimeout(() => setBlinkStage(2), 405))
      blinkTimersRef.current.push(window.setTimeout(() => setBlinkStage(1), 500))
      blinkTimersRef.current.push(window.setTimeout(() => setBlinkStage(0), 560))
    }
  }

  // Natural randomized blinking loop
  useEffect(() => {
    let nextTimer = null
    const schedule = () => {
      const delay = expression === 'sleepy' ? 2100 + Math.random() * 1400 : 2500 + Math.random() * 2800
      nextTimer = window.setTimeout(() => {
        // Don't interrupt closed/wink/encouraging arcs as aggressively
        if (expression !== 'wink' && expression !== 'encouraging') {
          const isDouble = Math.random() < 0.25
          runBlink(isDouble)
        }
        schedule()
      }, delay)
    }
    schedule()
    return () => {
      window.clearTimeout(nextTimer)
      clearBlinkTimers()
    }
  }, [expression])

  // Subtle animation tick for live expressions (thinking, speaking, listening, love, sad, sleepy)
  useEffect(() => {
    const id = window.setInterval(() => setTick((t) => (t + 1) % 120), 420)
    return () => window.clearInterval(id)
  }, [])

  const color = getExprColor(expression)

  useEffect(() => {
    const canvas = canvasRef.current
    if (!canvas) return
    const grid = buildExpressionFrame(expression, blinkStage, tick)
    drawEyeMatrix(canvas, grid, color)
  }, [expression, blinkStage, tick, color])

  const exprMeta = EYE_EXPRESSIONS.find((e) => e.key === expression) || EYE_EXPRESSIONS[0]

  const handleBoardClick = () => {
    runBlink(false)
    if (onClick) onClick()
  }

  return (
    <button
      type="button"
      className="ab-eye-pcb"
      onClick={handleBoardClick}
      aria-label={`Màn hình LED đôi mắt robot: ${exprMeta.label}. Nhấn để chớp mắt hoặc đổi biểu cảm`}
      title={`LED Eye PCB · ${exprMeta.label} (nhấn để chớp mắt / đổi biểu cảm)`}
    >
      {/* PCB corner mounting screws */}
      <span className="ab-pcb-screw s-tl" aria-hidden="true" />
      <span className="ab-pcb-screw s-tr" aria-hidden="true" />
      <span className="ab-pcb-screw s-bl" aria-hidden="true" />
      <span className="ab-pcb-screw s-br" aria-hidden="true" />

      {/* Top silkscreen & power LED */}
      <span className="ab-pcb-top" aria-hidden="true">
        <span className="ab-pcb-silk">LED-EYE · 26×8 · I2C</span>
        <span className="ab-pcb-pwr">
          <i className="ab-pcb-pwr-led" style={{ background: color, boxShadow: `0 0 6px ${color}` }} />
          PWR
        </span>
      </span>

      {/* Subtle decorative SMD solder pads / header pins on the sides */}
      <span className="ab-pcb-pads is-left" aria-hidden="true">
        <i />
        <i />
        <i />
        <i />
      </span>
      <span className="ab-pcb-pads is-right" aria-hidden="true">
        <i />
        <i />
        <i />
        <i />
      </span>

      {/* Embedded LED matrix glass */}
      <span className="ab-eye-glass">
        <canvas ref={canvasRef} width={CANVAS_W} height={CANVAS_H} className="ab-eye-canvas" />
      </span>

      {/* Bottom pinout silkscreen */}
      <span className="ab-pcb-bottom" aria-hidden="true">
        <span>VCC</span>
        <span>GND</span>
        <span>SDA</span>
        <span>SCL</span>
      </span>
    </button>
  )
}

export default memo(RobotEyeBoard)
