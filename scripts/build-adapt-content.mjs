// Generates public/data/grades/toan{1..12}.json AND src/data/adaptCurriculum.json (default Grade 9)
// from adapt-learning/database/content/toan{1..12}.json
import fs from 'node:fs/promises'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const contentDir = path.join(root, 'adapt-learning', 'database', 'content')
const gradesOutDir = path.join(root, 'public', 'data', 'grades')
const outJson = path.join(root, 'src', 'data', 'adaptCurriculum.json')
const outConst = path.join(root, 'src', 'data', 'adaptConstants.js')

await fs.mkdir(gradesOutDir, { recursive: true })

function normalizeQuestion(q, idPrefix, idx, chIdx = 0) {
  return {
    id: `${idPrefix}_q${idx + 1}`,
    chapterIndex: chIdx,
    content: q.content || '',
    options: Array.isArray(q.options) ? q.options.slice(0, 4) : [],
    answer: typeof q.answer === 'number' ? q.answer : 0,
    level: ['nb', 'th', 'vd', 'vdc'].includes(q.level) ? q.level : 'nb',
    difficulty: q.difficulty || 'easy',
    hint: q.hint || 'Hãy đọc kĩ đề bài và nhớ lại kiến thức trọng tâm của bài học.',
    explanation: q.explanation || '',
  }
}

function transformGrade(raw, gradeNum) {
  const chapters = (raw.chapters || []).map((ch, chIdx) => {
    const lessons = (ch.lessons || []).map((ls, lsIdx) => {
      const slides = (ls.lecture?.slides || []).slice(0, 6).map((sl) => ({
        kind: sl.kind || 'content',
        badge: sl.badge || '',
        title: sl.title || ls.title,
        say: sl.say || '',
        parts: (sl.parts || []).slice(0, 5).map((p) => ({
          k: p.k || 'p',
          x: p.x || '',
          say: p.say || '',
        })),
      }))
      return {
        id: `g${gradeNum}_c${chIdx + 1}_l${lsIdx + 1}`,
        chapterIndex: chIdx,
        lessonIndex: lsIdx,
        title: ls.title,
        minutes: ls.minutes || 30,
        objectives: ls.objectives || '',
        content: ls.content || '',
        slides,
      }
    })

    const quiz = (ch.quiz || []).map((q, qIdx) => normalizeQuestion(q, `g${gradeNum}_c${chIdx + 1}`, qIdx, chIdx))

    return {
      id: `ch_${chIdx + 1}`,
      index: chIdx,
      title: ch.title,
      lessons,
      quiz,
    }
  })

  const placement = Array.isArray(raw.placement)
    ? raw.placement.map((q, idx) => normalizeQuestion(q, `g${gradeNum}_pl`, idx, 0))
    : []

  const exams = Array.isArray(raw.exams)
    ? raw.exams.map((ex, exIdx) => ({
        id: `g${gradeNum}_ex${exIdx + 1}`,
        index: exIdx,
        title: ex.title || `Đề kiểm tra số ${exIdx + 1}`,
        kind: ex.kind || 'Đề kiểm tra',
        minutes: ex.minutes || 45,
        questions: (ex.questions || ex.quiz || []).map((q, qIdx) =>
          normalizeQuestion(q, `g${gradeNum}_ex${exIdx + 1}`, qIdx, 0),
        ),
      })).filter((ex) => ex.questions.length > 0)
    : []

  return {
    title: raw.title || `Toán ${gradeNum} – Học tập thích ứng`,
    subject: raw.subject || 'Toán',
    grade: gradeNum,
    description: raw.description || '',
    chapters,
    placement,
    exams,
  }
}

let summary = []
for (let g = 1; g <= 12; g++) {
  const srcPath = path.join(contentDir, `toan${g}.json`)
  try {
    const raw = JSON.parse(await fs.readFile(srcPath, 'utf8'))
    const transformed = transformGrade(raw, g)
    const destPath = path.join(gradesOutDir, `toan${g}.json`)
    await fs.writeFile(destPath, JSON.stringify(transformed), 'utf8')
    if (g === 9) {
      await fs.writeFile(outJson, JSON.stringify(transformed), 'utf8')
    }
    summary.push(`Toán ${g}: ${transformed.chapters.length} ch, ${transformed.exams.length} đề`)
  } catch (err) {
    console.warn(`Skipped toan${g}.json: ${err.message}`)
  }
}

await fs.writeFile(
  outConst,
  `export const COG_LEVELS = {
  nb: { key: 'nb', label: 'Nhận biết', short: 'NB', order: 0, color: '#0ea5e9' },
  th: { key: 'th', label: 'Thông hiểu', short: 'TH', order: 1, color: '#10b981' },
  vd: { key: 'vd', label: 'Vận dụng', short: 'VD', order: 2, color: '#f59e0b' },
  vdc: { key: 'vdc', label: 'Vận dụng cao', short: 'VDC', order: 3, color: '#ef4444' },
}

export const STUDENT_LEVELS = {
  yeu: { key: 'yeu', label: 'Cần củng cố (Yếu)', short: 'Yếu', mix: { nb: 50, th: 35, vd: 15, vdc: 0 } },
  tb: { key: 'tb', label: 'Trung bình', short: 'TB', mix: { nb: 35, th: 40, vd: 20, vdc: 5 } },
  kha: { key: 'kha', label: 'Khá', short: 'Khá', mix: { nb: 20, th: 35, vd: 35, vdc: 10 } },
  gioi: { key: 'gioi', label: 'Giỏi', short: 'Giỏi', mix: { nb: 10, th: 25, vd: 40, vdc: 25 } },
}
`,
  'utf8',
)

console.log(`Built ${summary.length} grades -> ${gradesOutDir}\n` + summary.join(' | '))
