// Live 4-axis Skill Radar SVG updated dynamically as the learner answers questions.
export default function SkillRadarChart({ skills = { nb: 45, th: 38, vd: 28, vdc: 18 } }) {
  const cx = 100
  const cy = 78
  const rMax = 48

  const axes = [
    { key: 'nb', label: 'Nhận biết', angle: -Math.PI / 2, color: '#0ea5e9' },
    { key: 'th', label: 'Thông hiểu', angle: 0, color: '#10b981' },
    { key: 'vd', label: 'Vận dụng', angle: Math.PI / 2, color: '#f59e0b' },
    { key: 'vdc', label: 'Vận dụng cao', angle: Math.PI, color: '#ef4444' },
  ]

  const pointAt = (angle, ratio) => {
    const r = rMax * ratio
    return [cx + r * Math.cos(angle), cy + r * Math.sin(angle)]
  }

  const rings = [0.33, 0.66, 1]
  const dataPoints = axes.map((a) => {
    const val = Math.min(100, Math.max(5, Number(skills[a.key] ?? 30)))
    return { ...a, val, pt: pointAt(a.angle, val / 100) }
  })
  const polygonStr = dataPoints.map((d) => `${d.pt[0].toFixed(1)},${d.pt[1].toFixed(1)}`).join(' ')

  return (
    <div className="al-skill-radar" aria-label="Mô hình kỹ năng của người học">
      <svg viewBox="0 0 200 156" className="al-radar-svg">
        {rings.map((ratio) => {
          const pts = axes.map((a) => pointAt(a.angle, ratio).map((n) => n.toFixed(1)).join(',')).join(' ')
          return <polygon key={ratio} points={pts} fill="none" stroke="#cbd5e1" strokeWidth="1" strokeDasharray="2 2" />
        })}

        {axes.map((a) => {
          const [x2, y2] = pointAt(a.angle, 1)
          return <line key={a.key} x1={cx} y1={cy} x2={x2} y2={y2} stroke="#cbd5e1" strokeWidth="1" />
        })}

        <polygon points={polygonStr} fill="rgba(15, 118, 110, 0.22)" stroke="#0f766e" strokeWidth="2" />

        {dataPoints.map((d) => (
          <circle key={d.key} cx={d.pt[0]} cy={d.pt[1]} r="3.4" fill={d.color} stroke="#ffffff" strokeWidth="1" />
        ))}

        {/* Axis labels */}
        <text x={cx} y="16" textAnchor="middle" className="al-radar-lbl">
          Nhận biết ({Math.round(skills.nb ?? 45)}%)
        </text>
        <text x="154" y={cy + 3} textAnchor="start" className="al-radar-lbl">
          Hiểu ({Math.round(skills.th ?? 38)}%)
        </text>
        <text x={cx} y="144" textAnchor="middle" className="al-radar-lbl">
          Vận dụng ({Math.round(skills.vd ?? 28)}%)
        </text>
        <text x="46" y={cy + 3} textAnchor="end" className="al-radar-lbl">
          VDC ({Math.round(skills.vdc ?? 18)}%)
        </text>
      </svg>
    </div>
  )
}
