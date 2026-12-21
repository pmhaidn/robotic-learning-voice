import { memo, useEffect, useRef } from 'react'

const SIZE = 264
const LED = 33 // 8 * 33 = 264
const ON_COLOR = '#66f5df'

function drawMatrix(canvas, matrix) {
  const ctx = canvas.getContext('2d')
  if (!ctx) return
  ctx.clearRect(0, 0, SIZE, SIZE)

  // dark glass backing
  ctx.fillStyle = '#06121c'
  ctx.beginPath()
  ctx.roundRect(0, 0, SIZE, SIZE, 18)
  ctx.fill()

  const active = matrix.lit
  const brightness = Math.min(1.1, 0.55 + (matrix.intensity ?? 3) / 15)

  for (let row = 0; row < 8; row++) {
    const bits = matrix.rows[row] ?? 0
    for (let col = 0; col < 8; col++) {
      const cx = col * LED + LED / 2
      const cy = row * LED + LED / 2
      // bit 7 = leftmost column (matches firmware face frames)
      const on = active && (bits & (1 << (7 - col))) !== 0

      if (!on) {
        ctx.beginPath()
        ctx.arc(cx, cy, 11.5, 0, Math.PI * 2)
        ctx.fillStyle = '#12222d'
        ctx.fill()
        ctx.strokeStyle = 'rgba(255,255,255,0.05)'
        ctx.lineWidth = 1
        ctx.stroke()
        continue
      }

      ctx.save()
      ctx.shadowColor = ON_COLOR
      ctx.shadowBlur = 16
      const gradient = ctx.createRadialGradient(cx - 3, cy - 3, 1, cx, cy, 13)
      gradient.addColorStop(0, '#e6fffb')
      gradient.addColorStop(0.35, ON_COLOR)
      gradient.addColorStop(1, `rgba(47, 205, 190, ${0.72 * brightness})`)
      ctx.fillStyle = gradient
      ctx.beginPath()
      ctx.arc(cx, cy, 11.5, 0, Math.PI * 2)
      ctx.fill()
      ctx.restore()
    }
  }
}

function LedMatrixFace({ matrix, className = '' }) {
  const canvasRef = useRef(null)
  const drawnVersion = useRef(-1)
  const drawnLit = useRef(null)

  useEffect(() => {
    const canvas = canvasRef.current
    if (!canvas) return
    if (drawnVersion.current === matrix.version && drawnLit.current === matrix.lit) return
    drawnVersion.current = matrix.version
    drawnLit.current = matrix.lit
    drawMatrix(canvas, matrix)
  }, [matrix])

  const label = `Ma trận LED 8x8: ${
    matrix.lit && matrix.rows.some((row) => row !== 0) ? 'robot đang biểu lộ cảm xúc' : 'đang tắt'
  }`

  return <canvas ref={canvasRef} width={SIZE} height={SIZE} className={`matrix-canvas ${className}`} role="img" aria-label={label} />
}

export default memo(
  LedMatrixFace,
  (prev, next) =>
    prev.className === next.className &&
    prev.matrix.version === next.matrix.version &&
    prev.matrix.lit === next.matrix.lit,
)
