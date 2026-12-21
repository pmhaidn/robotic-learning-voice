// Adaptive learning engine ported from adapt-learning/app/adaptive.php
// Includes localStorage persistence, 3-quiz auto-leveling, KaTeX math rendering, and certificate tiers.
import katex from 'katex'
import { COG_LEVELS, STUDENT_LEVELS } from '../data/adaptConstants'

const PROGRESS_KEY_PREFIX = 'robotic.adapt.progress.'
const DEVICE_ID_KEY = 'robotic.device.id.v1'
const LEVEL_ORDER = ['yeu', 'tb', 'kha', 'gioi']

export function getDeviceId() {
  try {
    let id = window.localStorage.getItem(DEVICE_ID_KEY)
    if (!id) {
      id = `dev_${Math.random().toString(36).slice(2, 10)}`
      window.localStorage.setItem(DEVICE_ID_KEY, id)
    }
    return id
  } catch {
    return 'dev_default'
  }
}

function shuffleCopy(arr) {
  const copy = [...arr]
  for (let i = copy.length - 1; i > 0; i--) {
    const j = Math.floor(Math.random() * (i + 1))
      ;[copy[i], copy[j]] = [copy[j], copy[i]]
  }
  return copy
}

export function mixCounts(pct, n) {
  const sum = Object.values(pct).reduce((a, b) => a + b, 0) || 1
  const out = {}
  const rem = []
  for (const [c, p] of Object.entries(pct)) {
    const exact = (n * p) / sum
    out[c] = Math.floor(exact)
    rem.push([c, exact - out[c]])
  }
  rem.sort((a, b) => b[1] - a[1])
  let total = Object.values(out).reduce((a, b) => a + b, 0)
  for (const [c] of rem) {
    if (total >= n) break
    out[c] += 1
    total += 1
  }
  return out
}

export function pickAdaptiveQuestions(questions, levelKey = 'tb', count = 6) {
  if (!questions?.length) return []
  const lv = STUDENT_LEVELS[levelKey] || STUDENT_LEVELS.tb
  const n = Math.max(1, Math.min(count, questions.length))
  const by = { nb: [], th: [], vd: [], vdc: [] }
  for (const q of questions) {
    const cog = COG_LEVELS[q.level] ? q.level : 'nb'
    by[cog].push(q)
  }
  for (const k of Object.keys(by)) by[k] = shuffleCopy(by[k])

  const need = mixCounts(lv.mix, n)
  const pick = []
  const keys = ['nb', 'th', 'vd', 'vdc']

  for (const c of keys) {
    const k = need[c] || 0
    const take = by[c].splice(0, k)
    let short = k - take.length
    const idx = keys.indexOf(c)
    const fallbackOrder =
      levelKey === 'yeu' || levelKey === 'tb'
        ? [idx - 1, idx + 1, idx - 2, idx + 2, idx - 3, idx + 3]
        : [idx + 1, idx - 1, idx + 2, idx - 2, idx + 3, idx - 3]
    for (const j of fallbackOrder) {
      if (short <= 0) break
      const fbKey = keys[j]
      if (!fbKey) continue
      const more = by[fbKey].splice(0, short)
      take.push(...more)
      short -= more.length
    }
    pick.push(...take)
  }

  return pick.sort((a, b) => (COG_LEVELS[a.level]?.order ?? 0) - (COG_LEVELS[b.level]?.order ?? 0))
}

export function pickPlacementQuestions(curriculumOrChapters, count = 6) {
  if (Array.isArray(curriculumOrChapters?.placement) && curriculumOrChapters.placement.length > 0) {
    return curriculumOrChapters.placement.slice(0, count)
  }
  const chapters = Array.isArray(curriculumOrChapters) ? curriculumOrChapters : curriculumOrChapters?.chapters || []
  const pool = []
  for (const ch of chapters) {
    if (ch.quiz?.length) pool.push(...ch.quiz.slice(0, 3))
  }
  return pickAdaptiveQuestions(pool, 'tb', count)
}

export function evaluatePlacementLevel(correct, total) {
  const ratio = total > 0 ? correct / total : 0
  if (ratio >= 0.85) return 'gioi'
  if (ratio >= 0.65) return 'kha'
  if (ratio >= 0.4) return 'tb'
  return 'yeu'
}

export const DEFAULT_WEEKLY_SCHEDULE = {
  1: 'math',
  2: 'english',
  3: 'math',
  4: 'english',
  5: 'math',
  6: 'english',
  0: 'review',
}

export function loadProgress() {
  const deviceId = getDeviceId()
  const fallback = {
    deviceId,
    profile: null, // null -> first-time onboarding; else { name, grade, goal }
    placementDone: false,
    grade: 9,
    studentLevel: 'tb',
    xp: 0,
    completedLessons: [],
    quizHistory: [], // [{ ts, grade, mode, correct, total, pct }]
    skills: { nb: 45, th: 38, vd: 28, vdc: 18 },
    schedule: { ...DEFAULT_WEEKLY_SCHEDULE },
    levelChangeNotice: '',
  }
  try {
    const raw = window.localStorage.getItem(`${PROGRESS_KEY_PREFIX}${deviceId}`)
    if (!raw) return fallback
    const parsed = JSON.parse(raw)
    return {
      ...fallback,
      ...parsed,
      deviceId,
      skills: { ...fallback.skills, ...(parsed.skills || {}) },
      schedule: { ...fallback.schedule, ...(parsed.schedule || {}) },
    }
  } catch {
    return fallback
  }
}

export function updateSkillScores(progress, cogLevel, isCorrect) {
  const key = ['nb', 'th', 'vd', 'vdc'].includes(cogLevel) ? cogLevel : 'nb'
  const current = progress.skills?.[key] ?? 40
  const delta = isCorrect ? 6 : -2
  const nextVal = Math.min(100, Math.max(10, current + delta))
  return {
    ...progress,
    skills: {
      ...(progress.skills || { nb: 45, th: 38, vd: 28, vdc: 18 }),
      [key]: nextVal,
    },
  }
}

export function saveProgress(progress) {
  try {
    const deviceId = progress?.deviceId || getDeviceId()
    window.localStorage.setItem(`${PROGRESS_KEY_PREFIX}${deviceId}`, JSON.stringify(progress))
  } catch {
    // ignore storage quota / privacy mode errors
  }
}

// Auto-promote after 3 consecutive quizzes >= 85%, or demote after 3 consecutive < 40%
export function recordQuizCompletion(progress, { grade, mode, correct, total }) {
  const pct = total > 0 ? Math.round((correct / total) * 100) : 0
  const entry = { ts: Date.now(), grade, mode, correct, total, pct }
  const history = [...(progress.quizHistory || []), entry].slice(-20)
  let nextLevel = progress.studentLevel || 'tb'
  let notice = ''

  if (history.length >= 3) {
    const last3 = history.slice(-3)
    const idx = LEVEL_ORDER.indexOf(nextLevel)
    if (last3.every((h) => h.pct >= 85) && idx < LEVEL_ORDER.length - 1) {
      nextLevel = LEVEL_ORDER[idx + 1]
      notice = `Chúc mừng! Bạn đạt ≥ 85% trong 3 bài liên tiếp và được lên lớp ${STUDENT_LEVELS[nextLevel].label}.`
    } else if (last3.every((h) => h.pct < 40) && idx > 0) {
      nextLevel = LEVEL_ORDER[idx - 1]
      notice = `Hệ thống điều chỉnh xuống lớp ${STUDENT_LEVELS[nextLevel].label} để bạn củng cố kiến thức vững hơn.`
    }
  }

  return {
    ...progress,
    studentLevel: nextLevel,
    xp: (progress.xp || 0) + correct * 10 + 5,
    quizHistory: history,
    levelChangeNotice: notice,
  }
}

export function getCertificateTier(progress) {
  const hist = progress?.quizHistory || []
  const avgPct = hist.length ? Math.round(hist.reduce((s, h) => s + h.pct, 0) / hist.length) : 0
  if (hist.length >= 3 && avgPct >= 90) return { title: 'Bằng khen Xuất sắc', color: '#d97706', avgPct }
  if (hist.length >= 2 && avgPct >= 80) return { title: 'Giấy khen Giỏi', color: '#0f766e', avgPct }
  if (hist.length >= 1 && avgPct >= 65) return { title: 'Giấy khen Khá', color: '#0284c7', avgPct }
  return { title: 'Ghi nhận nỗ lực', color: '#64748b', avgPct }
}

export function formatMathText(raw) {
  if (!raw) return ''
  return String(raw)
    .replace(/\$\$/g, '')
    .replace(/\$/g, '')
    .replace(/\\dfrac\{([^}]+)\}\{([^}]+)\}/g, '($1)/($2)')
    .replace(/\\frac\{([^}]+)\}\{([^}]+)\}/g, '($1)/($2)')
    .replace(/\\sqrt\{([^}]+)\}/g, '√($1)')
    .replace(/\\cdot/g, '·')
    .replace(/\\times/g, '×')
    .replace(/\\ne/g, '≠')
    .replace(/\\le/g, '≤')
    .replace(/\\ge/g, '≥')
    .replace(/\\pm/g, '±')
    .replace(/\\alpha/g, 'α')
    .replace(/\\beta/g, 'β')
    .replace(/\\Delta/g, 'Δ')
    .replace(/\\pi/g, 'π')
    .replace(/\\begin\{cases\}/g, '{ ')
    .replace(/\\end\{cases\}/g, ' }')
    .replace(/\\\\/g, ' ; ')
    .replace(/\^2/g, '²')
    .replace(/\^3/g, '³')
    .replace(/\s+/g, ' ')
    .trim()
}

function escapeHtml(str) {
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
}

// Render inline/display LaTeX ($...$ and $$...$$) via KaTeX + simple bold/newlines
export function renderMathHtml(raw) {
  if (!raw) return ''
  let text = String(raw)
  const mathTokens = []

  text = text.replace(/\$\$([\s\S]+?)\$\$/g, (_, tex) => {
    const idx = mathTokens.length
    try {
      mathTokens.push(katex.renderToString(tex.trim(), { displayMode: true, throwOnError: false }))
    } catch {
      mathTokens.push(escapeHtml(formatMathText(tex)))
    }
    return `@@MATH_${idx}@@`
  })

  text = text.replace(/\$([^$]+?)\$/g, (_, tex) => {
    const idx = mathTokens.length
    try {
      mathTokens.push(katex.renderToString(tex.trim(), { displayMode: false, throwOnError: false }))
    } catch {
      mathTokens.push(escapeHtml(formatMathText(tex)))
    }
    return `@@MATH_${idx}@@`
  })

  let html = escapeHtml(text)
    .replace(/^##\s+(.+)$/gm, '<h5>$1</h5>')
    .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
    .replace(/\*([^*]+)\*/g, '<em>$1</em>')
    .replace(/\n/g, '<br/>')

  html = html.replace(/@@MATH_(\d+)@@/g, (_, idx) => mathTokens[Number(idx)] || '')
  return html
}

export function mathToSpeech(raw) {
  return formatMathText(raw)
    .replace(/√\(([^)]+)\)/g, 'căn bậc hai của $1')
    .replace(/²/g, ' bình phương')
    .replace(/³/g, ' lập phương')
    .replace(/≠/g, ' khác ')
    .replace(/≤/g, ' nhỏ hơn hoặc bằng ')
    .replace(/≥/g, ' lớn hơn hoặc bằng ')
    .replace(/·/g, ' nhân ')
    .replace(/\+/g, ' cộng ')
    .replace(/=/g, ' bằng ')
}
