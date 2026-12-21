import { memo, useEffect, useRef } from 'react'
import { LCD_FONT, LCD_FONT_FIRST, LCD_FONT_LAST } from '../lib/lcdFont.mjs'

const COLS = 20
const ROWS = 4
const CELL_W = 6
const CELL_H = 8
const DOT = 8
const W = COLS * CELL_W * DOT
const H = ROWS * CELL_H * DOT

let dotPatternCache = null

function drawLcd(canvas, lcd) {
  const ctx = canvas.getContext('2d')
  if (!ctx) return

  // Backlit STN LCD background
  const gradient = ctx.createLinearGradient(0, 0, W, H)
  gradient.addColorStop(0, '#b8dc84')
  gradient.addColorStop(0.5, '#a2cf6a')
  gradient.addColorStop(1, '#8ec25c')
  ctx.fillStyle = gradient
  ctx.fillRect(0, 0, W, H)

  // Unlit pixel grid (cheap one-time pattern)
  if (!dotPatternCache) {
    dotPatternCache = document.createElement('canvas')
    dotPatternCache.width = W
    dotPatternCache.height = H
    const pctx = dotPatternCache.getContext('2d')
    pctx.fillStyle = 'rgba(35, 70, 22, 0.13)'
    for (let y = 0; y < ROWS * CELL_H; y++) {
      for (let x = 0; x < COLS * CELL_W; x++) {
        const px = x * DOT + DOT * 0.24
        const py = y * DOT + DOT * 0.24
        const size = DOT * 0.52
        if (typeof pctx.roundRect === 'function') {
          pctx.beginPath()
          pctx.roundRect(px, py, size, size, DOT * 0.16)
          pctx.fill()
        } else {
          pctx.fillRect(px, py, size, size)
        }
      }
    }
  }
  ctx.drawImage(dotPatternCache, 0, 0)

  if (lcd.displayOn) {
    ctx.fillStyle = '#14260e'
    ctx.shadowColor = 'rgba(15, 35, 8, 0.25)'
    ctx.shadowBlur = 2
    ctx.shadowOffsetY = 1

    const drawPixel = (x, y) => {
      ctx.beginPath()
      ctx.roundRect(x * DOT + DOT * 0.12, y * DOT + DOT * 0.12, DOT * 0.76, DOT * 0.76, DOT * 0.18)
      ctx.fill()
    }

    for (let row = 0; row < ROWS; row++) {
      const base = lcd.rowOffsets[row] ?? 0
      for (let col = 0; col < COLS; col++) {
        const code = lcd.ddram[(base + col) & 0x7f]
        if (code < 0x08) {
          // User-defined CGRAM glyph (8 rows x 5 columns, bit 4 = leftmost pixel)
          for (let gy = 0; gy < 8; gy++) {
            const bits = lcd.cgram[code * 8 + gy] & 0x1f
            for (let gx = 0; gx < 5; gx++) {
              if (bits & (1 << (4 - gx))) {
                drawPixel(col * CELL_W + gx, row * CELL_H + gy)
              }
            }
          }
        } else if (code >= LCD_FONT_FIRST && code <= LCD_FONT_LAST) {
          const offset = (code - LCD_FONT_FIRST) * 5
          for (let gx = 0; gx < 5; gx++) {
            const bits = LCD_FONT[offset + gx]
            for (let gy = 0; gy < 8; gy++) {
              if (bits & (1 << gy)) {
                drawPixel(col * CELL_W + gx, row * CELL_H + gy)
              }
            }
          }
        }
      }
    }
    ctx.shadowColor = 'transparent'
    ctx.shadowBlur = 0
    ctx.shadowOffsetY = 0
  }

  // Soft glass reflection
  const gloss = ctx.createLinearGradient(0, 0, 0, H)
  gloss.addColorStop(0, 'rgba(255,255,255,0.18)')
  gloss.addColorStop(0.22, 'rgba(255,255,255,0.02)')
  gloss.addColorStop(1, 'rgba(0,0,0,0.06)')
  ctx.fillStyle = gloss
  ctx.fillRect(0, 0, W, H)
}

function LcdScreen({ lcd, className = '' }) {
  const canvasRef = useRef(null)
  const drawnVersion = useRef(-1)
  const drawnOn = useRef(null)
  const spokenText = lcd.lines.map((line) => line.trim()).filter(Boolean).join(' · ')

  useEffect(() => {
    const canvas = canvasRef.current
    if (!canvas) return
    if (drawnVersion.current === lcd.version && drawnOn.current === lcd.displayOn) return
    drawnVersion.current = lcd.version
    drawnOn.current = lcd.displayOn
    drawLcd(canvas, lcd)
  }, [lcd])

  return (
    <>
      <canvas ref={canvasRef} width={W} height={H} className={`lcd-canvas ${className}`} aria-hidden="true" />
      <span className="sr-only" role="status" aria-live="polite">
        Màn hình LCD 20×4: {spokenText}
      </span>
    </>
  )
}

export default memo(
  LcdScreen,
  (prev, next) =>
    prev.className === next.className &&
    prev.lcd.version === next.lcd.version &&
    prev.lcd.displayOn === next.lcd.displayOn &&
    prev.lcd.lines === next.lcd.lines,
)
