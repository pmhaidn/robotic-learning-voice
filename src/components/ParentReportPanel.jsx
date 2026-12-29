import { useMemo, useState } from 'react'
import { Award, Calendar, Check, Clock, Focus, Link2, Share2, TrendingUp, UserCheck } from 'lucide-react'
import { STUDENT_LEVELS } from '../data/adaptConstants'
import { getCertificateTier, loadProgress } from '../lib/adaptiveEngine'
import SkillRadarChart from './SkillRadarChart'

const DAY_DEFS = [
  { day: 1, short: 'T2', label: 'Thứ 2' },
  { day: 2, short: 'T3', label: 'Thứ 3' },
  { day: 3, short: 'T4', label: 'Thứ 4' },
  { day: 4, short: 'T5', label: 'Thứ 5' },
  { day: 5, short: 'T6', label: 'Thứ 6' },
  { day: 6, short: 'T7', label: 'Thứ 7' },
  { day: 0, short: 'CN', label: 'Chủ nhật' },
]

const SUBJ_META = {
  math: { label: 'Toán', color: '#0f766e' },
  english: { label: 'Anh', color: '#1d4ed8' },
  review: { label: 'Ôn', color: '#d97706' },
}

function encodeSnapshot(obj) {
  const json = JSON.stringify(obj)
  const bytes = new TextEncoder().encode(json)
  let bin = ''
  for (let i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i])
  return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
}

function decodeSnapshot(b64) {
  try {
    const padded = b64.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((b64.length + 3) % 4)
    const bin = atob(padded)
    const bytes = new Uint8Array(bin.length)
    for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i)
    return JSON.parse(new TextDecoder().decode(bytes))
  } catch {
    return null
  }
}

function readFocusStats() {
  try {
    const raw = window.localStorage.getItem('robotic.focus.stats.v1')
    if (raw) return JSON.parse(raw)
  } catch {
    // ignore
  }
  return { samples: 0, sum: 0, alerts: 0, avg: 78 }
}

export default function ParentReportPanel() {
  const [copied, setCopied] = useState(false)

  // Check if opened via shared link (#report?data=...)
  const sharedSnapshot = useMemo(() => {
    if (typeof window === 'undefined') return null
    const hash = window.location.hash || ''
    const idx = hash.indexOf('?data=')
    if (idx < 0) return null
    return decodeSnapshot(hash.slice(idx + 6))
  }, [])

  const localProgress = useMemo(() => loadProgress(), [])
  const focusStats = useMemo(() => readFocusStats(), [])

  const data = sharedSnapshot || {
    name: localProgress.profile?.name || 'Học sinh',
    grade: localProgress.grade || 9,
    goal: localProgress.profile?.goal || 'Học tập thích ứng',
    level: localProgress.studentLevel || 'tb',
    xp: localProgress.xp || 0,
    skills: localProgress.skills || { nb: 45, th: 38, vd: 28, vdc: 18 },
    schedule: localProgress.schedule || { 1: 'math', 2: 'english', 3: 'math', 4: 'english', 5: 'math', 6: 'english', 0: 'review' },
    quizHistory: localProgress.quizHistory || [],
    avgFocus: focusStats.avg || 78,
    alerts: focusStats.alerts || 0,
    generatedAt: new Date().toISOString(),
  }

  const lvInfo = STUDENT_LEVELS[data.level] || STUDENT_LEVELS.tb
  const certTier = getCertificateTier({ quizHistory: data.quizHistory || [] })

  // Compute daily study minutes from quiz history (each quiz ~ 8–12 min, baseline display for today's active day)
  const dayMinutes = useMemo(() => {
    const map = { 0: 0, 1: 0, 2: 0, 3: 0, 4: 0, 5: 0, 6: 0 }
    for (const q of data.quizHistory || []) {
      const d = q.ts ? new Date(q.ts).getDay() : new Date().getDay()
      map[d] = (map[d] || 0) + Math.max(5, Math.round((q.total || 6) * 2))
    }
    return map
  }, [data.quizHistory])

  const totalMinutes = Object.values(dayMinutes).reduce((a, b) => a + b, 0)
  const maxMin = Math.max(20, ...Object.values(dayMinutes))

  const handleCopyShareLink = async () => {
    const compactPayload = {
      name: data.name,
      grade: data.grade,
      goal: data.goal,
      level: data.level,
      xp: data.xp,
      skills: data.skills,
      schedule: data.schedule,
      quizHistory: (data.quizHistory || []).slice(-10),
      avgFocus: data.avgFocus,
      alerts: data.alerts,
      generatedAt: new Date().toISOString(),
    }
    const url = `${window.location.origin}/#report?data=${encodeSnapshot(compactPayload)}`
    try {
      await navigator.clipboard.writeText(url)
      setCopied(true)
      window.setTimeout(() => setCopied(false), 2200)
    } catch {
      window.prompt('Sao chép link báo cáo gửi Phụ huynh / Giáo viên:', url)
    }
  }

  return (
    <div className="pr-panel">
      <header className="pr-head">
        <div className="pr-title">
          <UserCheck size={18} />
          <div>
            <h3>
              Báo cáo Học tập · {data.name} (Lớp {data.grade})
              {sharedSnapshot && <span className="pr-shared-badge">Bản chia sẻ</span>}
            </h3>
            <p>
              Mục tiêu: {data.goal} · Cấp độ: <strong>{lvInfo.label}</strong> · Hạng:{' '}
              <strong style={{ color: certTier.color }}>{certTier.title}</strong>
            </p>
          </div>
        </div>

        <button type="button" className="pr-share-btn" onClick={handleCopyShareLink}>
          {copied ? <Check size={14} /> : <Share2 size={14} />}
          {copied ? 'Đã sao chép link!' : 'Chia sẻ link Phụ huynh / GV'}
        </button>
      </header>

      <section className="pr-stats">
        <div className="pr-stat-card">
          <span>
            <Clock size={12} /> Thời gian học (Tuần)
          </span>
          <strong>{totalMinutes} phút</strong>
        </div>
        <div className="pr-stat-card">
          <span>
            <Focus size={12} /> Độ tập trung TB
          </span>
          <strong>{data.avgFocus}%</strong>
          <small>{data.alerts || 0} lần nhắc tập trung</small>
        </div>
        <div className="pr-stat-card">
          <span>
            <Award size={12} /> Điểm XP tích lũy
          </span>
          <strong>{data.xp} XP</strong>
        </div>
        <div className="pr-stat-card">
          <span>
            <TrendingUp size={12} /> Bài kiểm tra
          </span>
          <strong>{(data.quizHistory || []).length} bài</strong>
          <small>TB điểm: {certTier.avgPct}%</small>
        </div>
      </section>

      <div className="pr-grid">
        <section className="pr-card">
          <div className="pr-card-head">
            <h4>
              <Calendar size={14} /> Thời gian học &amp; Lịch 2-4-6 / 3-5-7
            </h4>
            <small>Theo dõi cả tuần (T2–CN)</small>
          </div>
          <div className="pr-week-bars">
            {DAY_DEFS.map((d) => {
              const mins = dayMinutes[d.day] || 0
              const subjKey = data.schedule?.[d.day] || (d.day === 0 ? 'review' : d.day % 2 === 1 ? 'math' : 'english')
              const meta = SUBJ_META[subjKey] || SUBJ_META.math
              const hPct = Math.max(mins > 0 ? 12 : 4, Math.round((mins / maxMin) * 100))
              return (
                <div key={d.short} className="pr-day-col">
                  <small className="pr-day-min">{mins}p</small>
                  <div className="pr-day-track">
                    <div className="pr-day-fill" style={{ height: `${hPct}%`, background: meta.color }} />
                  </div>
                  <strong>{d.short}</strong>
                  <span className="pr-day-subj" style={{ color: meta.color }}>
                    {meta.label}
                  </span>
                </div>
              )
            })}
          </div>
        </section>

        <section className="pr-card">
          <div className="pr-card-head">
            <h4>
              <TrendingUp size={14} /> Tiến bộ 4 mức nhận thức
            </h4>
          </div>
          <SkillRadarChart skills={data.skills} />
        </section>
      </div>

      <section className="pr-card">
        <div className="pr-card-head">
          <h4>
            <Link2 size={14} /> Lịch sử bài kiểm tra gần đây
          </h4>
          {data.generatedAt && <small>Cập nhật: {new Date(data.generatedAt).toLocaleString('vi-VN')}</small>}
        </div>
        {!(data.quizHistory || []).length ? (
          <div className="pr-empty">Chưa có bài kiểm tra nào được hoàn thành trên thiết bị này.</div>
        ) : (
          <div className="pr-table-wrap">
            <table className="pr-table">
              <thead>
                <tr>
                  <th>Thời gian</th>
                  <th>Chế độ</th>
                  <th>Khối</th>
                  <th>Điểm đúng</th>
                  <th>Tỉ lệ</th>
                </tr>
              </thead>
              <tbody>
                {[...(data.quizHistory || [])].reverse().slice(0, 8).map((q, idx) => (
                  <tr key={idx}>
                    <td>{q.ts ? new Date(q.ts).toLocaleString('vi-VN') : '-'}</td>
                    <td>{q.mode || 'adaptive'}</td>
                    <td>Toán {q.grade || data.grade}</td>
                    <td>
                      {q.correct}/{q.total}
                    </td>
                    <td>
                      <strong className={q.pct >= 80 ? 'pr-good' : q.pct < 50 ? 'pr-bad' : ''}>{q.pct}%</strong>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </div>
  )
}
