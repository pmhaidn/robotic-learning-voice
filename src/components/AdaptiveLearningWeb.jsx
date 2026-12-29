import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import {
  Award,
  BookOpen,
  Brain,
  Calendar,
  CheckCircle2,
  ChevronLeft,
  ChevronRight,
  ClipboardList,
  Clock,
  Compass,
  FileText,
  HelpCircle,
  Home,
  Lightbulb,
  Maximize2,
  Mic,
  MicOff,
  Minimize2,
  Play,
  RotateCcw,
  Send,
  Settings,
  Sparkles,
  UserCheck,
  Volume2,
  VolumeX,
  XCircle,
} from 'lucide-react'
import 'katex/dist/katex.min.css'
import defaultToan9 from '../data/adaptCurriculum.json'
import englishCurriculum from '../data/englishCurriculum.json'
import { COG_LEVELS, STUDENT_LEVELS } from '../data/adaptConstants'
import SkillRadarChart from './SkillRadarChart'
import {
  evaluatePlacementLevel,
  formatMathText,
  getCertificateTier,
  loadProgress,
  mathToSpeech,
  pickAdaptiveQuestions,
  pickPlacementQuestions,
  recordQuizCompletion,
  renderMathHtml,
  saveProgress,
  updateSkillScores,
} from '../lib/adaptiveEngine'
import { ROBOT_STATES } from '../lib/useVoicePipeline'

function MathHtml({ text, className = '' }) {
  const html = useMemo(() => renderMathHtml(text), [text])
  return <span className={className} dangerouslySetInnerHTML={{ __html: html }} />
}

function RobotFaceBadge({ expression, state }) {
  const isSpeaking = state === 'speaking'
  const isListening = state === 'listening'
  const isThinking = state === 'thinking'

  return (
    <div className={`al-face-wrap is-${state}`} title={`Biểu cảm: ${expression}`}>
      <svg viewBox="0 0 64 48" className="al-face-svg" aria-hidden="true">
        <rect x="2" y="4" width="60" height="40" rx="12" fill="#0d2229" stroke="#14b8a6" strokeWidth="2" />
        {expression === 'happy' || expression === 'encouraging' ? (
          <>
            <path d="M16 22 Q21 16 26 22" fill="none" stroke="#5eead4" strokeWidth="2.8" strokeLinecap="round" />
            <path d="M38 22 Q43 16 48 22" fill="none" stroke="#5eead4" strokeWidth="2.8" strokeLinecap="round" />
          </>
        ) : expression === 'surprised' ? (
          <>
            <circle cx="21" cy="20" r="4.2" fill="#fbbf24" />
            <circle cx="43" cy="20" r="4.2" fill="#fbbf24" />
          </>
        ) : isThinking ? (
          <>
            <circle cx="21" cy="19" r="3.2" fill="#fbbf24" />
            <line x1="38" y1="20" x2="47" y2="18" stroke="#fbbf24" strokeWidth="2.8" strokeLinecap="round" />
          </>
        ) : (
          <>
            <circle cx="21" cy="20" r={isListening ? 4 : 3.2} fill="#5eead4" />
            <circle cx="43" cy="20" r={isListening ? 4 : 3.2} fill="#5eead4" />
          </>
        )}
        {isSpeaking ? (
          <rect x="24" y="29" width="16" height="6" rx="3" fill="#a7f3d0" className="al-mouth-talk" />
        ) : expression === 'surprised' ? (
          <circle cx="32" cy="32" r="3.5" fill="none" stroke="#fbbf24" strokeWidth="2.2" />
        ) : (
          <path d="M23 30 Q32 36 41 30" fill="none" stroke="#5eead4" strokeWidth="2.4" strokeLinecap="round" />
        )}
      </svg>
    </div>
  )
}

const SAMPLE_COMMANDS = [
  'Mở chương 1 bài 1',
  'Học tiếng Anh',
  'Làm đề giữa kì',
  'Gợi ý cho mình với',
  'Chọn đáp án B rồi qua câu tiếp',
  'Xem điểm',
]

// Thời khóa biểu tuần: Thứ 2-4-6 Toán · Thứ 3-5-7 Tiếng Anh · CN Ôn tập
const DAY_DEFS = [
  { day: 1, short: 'T2', label: 'Thứ 2' },
  { day: 2, short: 'T3', label: 'Thứ 3' },
  { day: 3, short: 'T4', label: 'Thứ 4' },
  { day: 4, short: 'T5', label: 'Thứ 5' },
  { day: 5, short: 'T6', label: 'Thứ 6' },
  { day: 6, short: 'T7', label: 'Thứ 7' },
  { day: 0, short: 'CN', label: 'Chủ nhật' },
]

const SUBJECT_META = {
  math: { label: 'Toán', full: 'Toán Thích Ứng' },
  english: { label: 'Anh', full: 'Tiếng Anh Thích Ứng' },
  review: { label: 'Ôn', full: 'Ôn đề tổng hợp' },
}

const GOALS = ['Củng cố nền tảng', 'Nâng cao điểm số', 'Giao tiếp Tiếng Anh', 'Ôn thi chuyển cấp']

function getTodayScheduledSubject(progressObj) {
  const d = new Date().getDay()
  const raw = progressObj?.schedule?.[d] || (d === 0 ? 'review' : d % 2 === 1 ? 'math' : 'english')
  return raw === 'english' ? 'english' : 'math'
}

export default function AdaptiveLearningWeb({
  pipeline,
  compact = false,
  kioskMode = false,
  onToggleKiosk,
}) {
  const [progress, setProgress] = useState(() => loadProgress())
  const [bootPhase, setBootPhase] = useState('standby') // 'standby' | 'onboarding' | 'ready'
  const [onboardStep, setOnboardStep] = useState(0) // 0: name, 1: grade, 2: goal
  const [onboardDraft, setOnboardDraft] = useState({ name: '', grade: 9, goal: GOALS[0] })
  const [editingSchedule, setEditingSchedule] = useState(false)
  const [showChapters, setShowChapters] = useState(false)
  const [clockText, setClockText] = useState(() =>
    new Date().toLocaleTimeString('vi-VN', { hour: '2-digit', minute: '2-digit' }),
  )
  const [subject, setSubject] = useState(() => getTodayScheduledSubject(loadProgress())) // 'math' | 'english'
  const [grade, setGrade] = useState(() => loadProgress().grade || 9)
  const [curriculum, setCurriculum] = useState(() =>
    getTodayScheduledSubject(loadProgress()) === 'english' ? englishCurriculum : defaultToan9,
  )
  const [loadingGrade, setLoadingGrade] = useState(false)

  const [screen, setScreen] = useState('home') // 'home' | 'placement' | 'lesson' | 'quiz' | 'exams' | 'score'
  const [chapterIdx, setChapterIdx] = useState(0)
  const [lessonIdx, setLessonIdx] = useState(0)
  const [slideIdx, setSlideIdx] = useState(0)
  const [lessonView, setLessonView] = useState('slide') // 'slide' | 'full'

  const [quizMode, setQuizMode] = useState('adaptive') // 'adaptive' | 'placement' | 'chapter' | 'exam'
  const [activeExamTitle, setActiveExamTitle] = useState('')
  const [quizQuestions, setQuizQuestions] = useState(() => {
    const p = loadProgress()
    const initialCurr = getTodayScheduledSubject(p) === 'english' ? englishCurriculum : defaultToan9
    return pickAdaptiveQuestions(initialCurr.chapters[0]?.quiz || [], p.studentLevel || 'tb', 6)
  })
  const [qIdx, setQIdx] = useState(0)
  const [selectedChoice, setSelectedChoice] = useState(null)
  const [showHint, setShowHint] = useState(false)
  const [answersMap, setAnswersMap] = useState({})
  const [quizRecorded, setQuizRecorded] = useState(false)
  const [cmdInput, setCmdInput] = useState('')
  const [lastActionBanner, setLastActionBanner] = useState('')
  const [pronunResult, setPronunResult] = useState(null) // { target, spoken, score, words: [{ word, ok }] }

  const studentLevel = progress.studentLevel || 'tb'
  const chapters = curriculum.chapters || []
  const exams = curriculum.exams || []
  const currentChapter = chapters[chapterIdx] || chapters[0]
  const currentLesson = currentChapter?.lessons?.[lessonIdx] || currentChapter?.lessons?.[0]
  const currentQuestion = quizQuestions[qIdx] || null

  useEffect(() => {
    saveProgress(progress)
  }, [progress])

  useEffect(() => {
    const id = window.setInterval(() => {
      setClockText(new Date().toLocaleTimeString('vi-VN', { hour: '2-digit', minute: '2-digit' }))
    }, 15000)
    return () => window.clearInterval(id)
  }, [])

  const loadGradeData = useCallback(async (targetGrade) => {
    const g = Math.min(12, Math.max(1, Number(targetGrade) || 9))
    setSubject('math')
    setGrade(g)
    setProgress((prev) => ({ ...prev, grade: g }))
    if (g === 9) {
      setCurriculum(defaultToan9)
      setChapterIdx(0)
      setLessonIdx(0)
      setSlideIdx(0)
      return defaultToan9
    }
    setLoadingGrade(true)
    try {
      const res = await fetch(`/data/grades/toan${g}.json`)
      if (res.ok) {
        const data = await res.json()
        setCurriculum(data)
        setChapterIdx(0)
        setLessonIdx(0)
        setSlideIdx(0)
        setLoadingGrade(false)
        return data
      }
    } catch {
      // ignore network errors
    }
    setLoadingGrade(false)
    return curriculum
  }, [curriculum])

  const loadSubject = useCallback(
    async (nextSubj, targetGrade = grade) => {
      if (nextSubj === 'english') {
        setSubject('english')
        setCurriculum(englishCurriculum)
        setChapterIdx(0)
        setLessonIdx(0)
        setSlideIdx(0)
        return englishCurriculum
      }
      return loadGradeData(targetGrade)
    },
    [grade, loadGradeData],
  )

  useEffect(() => {
    if (subject === 'math' && grade !== 9) {
      loadGradeData(grade)
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  const stats = useMemo(() => {
    const entries = Object.values(answersMap)
    const total = entries.length
    const correct = entries.filter((e) => e.correct).length
    const byCog = { nb: [0, 0], th: [0, 0], vd: [0, 0], vdc: [0, 0] }
    for (const e of entries) {
      const k = byCog[e.level] ? e.level : 'nb'
      byCog[k][1] += 1
      if (e.correct) byCog[k][0] += 1
    }
    return { total, correct, byCog }
  }, [answersMap])

  // Sync live UI state to /api/voice/state so MCP tools can inspect current context
  useEffect(() => {
    const timer = window.setTimeout(() => {
      fetch('/api/voice/state', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(stateRef.current),
      }).catch(() => { })
    }, 250)
    return () => window.clearTimeout(timer)
  }, [grade, screen, chapterIdx, lessonIdx, qIdx, stats.correct, stats.total, studentLevel])

  const startQuiz = useCallback(
    (mode = 'adaptive', levelOverride = null, chOverride = null, currOverride = null) => {
      const curr = currOverride || curriculum
      const lv = levelOverride || studentLevel
      const ch = chOverride !== null ? curr.chapters?.[chOverride] : curr.chapters?.[chapterIdx] || curr.chapters?.[0]
      let qs = []
      if (mode === 'placement') {
        qs = pickPlacementQuestions(curr, 6)
        setScreen('placement')
        setActiveExamTitle('Kiểm tra đầu vào')
      } else {
        const pool = mode === 'chapter' ? ch?.quiz || [] : (curr.chapters || []).flatMap((c) => c.quiz || [])
        qs = pickAdaptiveQuestions(pool, lv, 6)
        setScreen('quiz')
        setActiveExamTitle('')
      }
      setQuizMode(mode)
      setQuizQuestions(qs)
      setQIdx(0)
      setSelectedChoice(null)
      setShowHint(false)
      setAnswersMap({})
      setQuizRecorded(false)
    },
    [chapterIdx, curriculum, studentLevel],
  )

  const startExam = useCallback((examObj) => {
    if (!examObj?.questions?.length) return
    setQuizMode('exam')
    setActiveExamTitle(examObj.title)
    setQuizQuestions(examObj.questions.slice(0, 12))
    setQIdx(0)
    setSelectedChoice(null)
    setShowHint(false)
    setAnswersMap({})
    setQuizRecorded(false)
    setScreen('quiz')
  }, [])

  const finalizeQuizIfNeeded = useCallback(
    (finalAnswersMap) => {
      if (quizRecorded) return
      const entries = Object.values(finalAnswersMap)
      if (!entries.length) return
      const correctCount = entries.filter((x) => x.correct).length
      setQuizRecorded(true)

      if (quizMode === 'placement') {
        const newLv = evaluatePlacementLevel(correctCount, quizQuestions.length)
        setProgress((prev) => ({
          ...prev,
          placementDone: true,
          studentLevel: newLv,
          xp: (prev.xp || 0) + correctCount * 10,
          levelChangeNotice: `Kết quả kiểm tra đầu vào: xếp vào lớp ${STUDENT_LEVELS[newLv].label}.`,
        }))
      } else {
        setProgress((prev) =>
          recordQuizCompletion(prev, {
            grade,
            mode: quizMode,
            correct: correctCount,
            total: quizQuestions.length,
          }),
        )
      }
    },
    [grade, quizMode, quizQuestions.length, quizRecorded],
  )

  const submitAnswerChoice = useCallback(
    (choiceLetter) => {
      if (!currentQuestion) return { ok: false, note: 'Không có câu hỏi đang mở' }
      const idx = ['A', 'B', 'C', 'D'].indexOf(String(choiceLetter).toUpperCase())
      if (idx < 0 || idx >= currentQuestion.options.length) {
        return { ok: false, note: `Đáp án ${choiceLetter} không hợp lệ` }
      }
      const isCorrect = idx === currentQuestion.answer
      setSelectedChoice(idx)
      setAnswersMap((prev) => {
        const next = {
          ...prev,
          [currentQuestion.id]: {
            choiceIdx: idx,
            correct: isCorrect,
            level: currentQuestion.level || 'nb',
          },
        }
        if (Object.keys(next).length >= quizQuestions.length) {
          finalizeQuizIfNeeded(next)
        }
        return next
      })
      setProgress((prev) => updateSkillScores(prev, currentQuestion.level || 'nb', isCorrect))
      pipeline?.setExpression(isCorrect ? 'happy' : 'encouraging')
      return { ok: true, correct: isCorrect, choice: choiceLetter }
    },
    [currentQuestion, finalizeQuizIfNeeded, pipeline, quizQuestions.length],
  )

  // Expose state context for LLM multi-turn memory
  const stateRef = useRef({})
  stateRef.current = {
    grade,
    screen,
    chapterIndex: chapterIdx,
    chapterTitle: currentChapter?.title,
    lessonIndex: lessonIdx,
    lessonTitle: currentLesson?.title,
    questionIndex: qIdx + 1,
    totalQuestions: quizQuestions.length,
    currentQuestion: currentQuestion
      ? {
        content: formatMathText(currentQuestion.content),
        options: (currentQuestion.options || []).map((o) => formatMathText(o)),
        hint: currentQuestion.hint,
        level: currentQuestion.level,
      }
      : null,
    studentLevel,
    studentLevelLabel: STUDENT_LEVELS[studentLevel]?.label,
    score: stats.correct,
    totalAnswered: stats.total,
  }

  const getContext = useCallback(() => stateRef.current, [])

  const executeToolCalls = useCallback(
    async (toolCalls) => {
      const results = []
      let activeCurr = curriculum
      for (const tc of toolCalls) {
        const { name, args = {} } = tc
        setBootPhase('ready')
        if (name === 'select_subject') {
          activeCurr = await loadSubject(args.subject)
          setScreen('home')
          results.push(`select_subject(${args.subject}) -> OK`)
        } else if (name === 'select_grade') {
          setSubject('math')
          activeCurr = await loadGradeData(args.grade)
          setScreen('home')
          results.push(`select_grade(Toán ${args.grade}) -> OK`)
        } else if (name === 'open_exam') {
          const list = activeCurr.exams || []
          if (!list.length) {
            setScreen('exams')
            results.push('open_exam -> Chưa có đề')
          } else if (args.examIndex) {
            const ex = list[Math.min(list.length - 1, Math.max(0, args.examIndex - 1))]
            startExam(ex)
            results.push(`open_exam(${ex.title}) -> OK`)
          } else if (args.keyword) {
            const kw = args.keyword.toLowerCase()
            const found = list.find((e) => e.title.toLowerCase().includes(kw)) || list[0]
            startExam(found)
            results.push(`open_exam(${found.title}) -> OK`)
          } else {
            setScreen('exams')
            results.push('open_exam -> Mở kho đề')
          }
        } else if (name === 'navigate_screen') {
          if (args.screen === 'placement') startQuiz('placement', null, null, activeCurr)
          else if (args.screen === 'quiz') startQuiz('adaptive', null, null, activeCurr)
          else setScreen(args.screen)
          results.push(`${name}(${args.screen}) -> OK`)
        } else if (name === 'open_lesson') {
          const chList = activeCurr.chapters || []
          const chI = Math.min(chList.length - 1, Math.max(0, (args.chapterIndex || 1) - 1))
          const ch = chList[chI]
          const lsI = Math.min((ch?.lessons?.length || 1) - 1, Math.max(0, (args.lessonIndex || 1) - 1))
          setChapterIdx(chI)
          setLessonIdx(lsI)
          setSlideIdx(0)
          if (args.viewMode === 'full' || args.viewMode === 'slide') setLessonView(args.viewMode)
          setScreen('lesson')
          results.push(`open_lesson(Ch.${chI + 1} Bài ${lsI + 1}) -> OK`)
        } else if (name === 'next_question') {
          const dir = args.direction || 'next'
          if (screen !== 'quiz' && screen !== 'placement') {
            startQuiz('adaptive')
          }
          setQIdx((prev) => {
            if (dir === 'first') return 0
            if (dir === 'prev') return Math.max(0, prev - 1)
            return Math.min(quizQuestions.length - 1, prev + 1)
          })
          setSelectedChoice(null)
          setShowHint(false)
          results.push(`next_question(${dir}) -> OK`)
        } else if (name === 'submit_answer') {
          if (screen !== 'quiz' && screen !== 'placement') {
            startQuiz('adaptive')
          }
          const res = submitAnswerChoice(args.choice)
          results.push(`submit_answer(${args.choice}) -> ${res.ok ? (res.correct ? 'ĐÚNG' : 'SAI') : res.note}`)
        } else if (name === 'show_hint') {
          const vis = args.visible !== undefined ? Boolean(args.visible) : true
          setShowHint(vis)
          results.push(`show_hint(${vis}) -> OK`)
        } else if (name === 'reset_quiz') {
          if (args.level && STUDENT_LEVELS[args.level]) {
            setProgress((prev) => ({ ...prev, studentLevel: args.level }))
          }
          startQuiz(args.mode || 'adaptive', args.level || null)
          results.push(`reset_quiz(${args.mode || 'adaptive'}) -> OK`)
        } else if (name === 'get_score') {
          finalizeQuizIfNeeded(answersMap)
          setScreen('score')
          results.push(`get_score -> OK`)
        } else if (name === 'set_robot_expression') {
          pipeline?.setExpression(args.expression || 'happy')
          results.push(`set_robot_expression(${args.expression}) -> OK`)
        }
      }
      if (results.length) setLastActionBanner(results.join(' · '))
      return results
    },
    [
      answersMap,
      curriculum,
      finalizeQuizIfNeeded,
      loadSubject,
      loadGradeData,
      pipeline,
      quizQuestions.length,
      screen,
      startExam,
      startQuiz,
      submitAnswerChoice,
    ],
  )

  if (pipeline && pipeline._bindCallbacks) {
    pipeline._bindCallbacks(getContext, executeToolCalls)
  }

  const handleManualSubmit = (e) => {
    e.preventDefault()
    const val = cmdInput.trim()
    if (!val) return
    setCmdInput('')
    pipeline?.runPipeline(val, 0, 'text')
  }

  const todayDay = new Date().getDay()
  const weeklySchedule = DAY_DEFS.map((d) => {
    const subj = progress.schedule?.[d.day] || (d.day === 0 ? 'review' : d.day % 2 === 1 ? 'math' : 'english')
    return { ...d, subject: subj, topic: SUBJECT_META[subj]?.full || 'Toán Thích Ứng' }
  })
  const todaySchedule = weeklySchedule.find((d) => d.day === todayDay) || weeklySchedule[0]
  const lvInfo = STUDENT_LEVELS[studentLevel] || STUDENT_LEVELS.tb
  const certTier = getCertificateTier(progress)
  const stateInfo = ROBOT_STATES[pipeline?.robotState || 'idle']

  const handleUnlock = async () => {
    if (!progress.profile) {
      setBootPhase('onboarding')
      setOnboardStep(0)
      pipeline?.speak('Xin chào! Lần đầu gặp bạn, bạn tên là gì?')
    } else {
      const targetSubj = todaySchedule.subject === 'english' ? 'english' : 'math'
      await loadSubject(targetSubj, progress.grade || grade)
      setBootPhase('ready')
      pipeline?.speak(
        `Xin chào ${progress.profile.name}, hôm nay là ${todaySchedule.label}, lịch học là ${todaySchedule.topic}. Hãy cùng học nhé!`,
      )
    }
  }

  const finishOnboarding = async (finalGoal) => {
    const cleanName = onboardDraft.name.trim() || 'Bạn nhỏ'
    const g = Math.min(12, Math.max(1, Number(onboardDraft.grade) || 9))
    const profile = { name: cleanName, grade: g, goal: finalGoal || onboardDraft.goal }
    setProgress((prev) => ({ ...prev, profile, grade: g }))
    setGrade(g)
    const targetSubj = todaySchedule.subject === 'english' ? 'english' : 'math'
    await loadSubject(targetSubj, g)
    setBootPhase('ready')
    pipeline?.speak(
      `Tuyệt vời! Chào mừng ${cleanName} lớp ${g}. Hôm nay là ${todaySchedule.label}, chúng ta sẽ học ${todaySchedule.topic}!`,
    )
  }

  if (bootPhase === 'standby') {
    const todayDate = new Date().toLocaleDateString('vi-VN', { weekday: 'long', day: '2-digit', month: '2-digit' })
    return (
      <div className={`al-shell al-standby ${compact ? 'is-compact' : ''} ${kioskMode ? 'is-kiosk' : ''}`}>
        <div className="al-standby-inner">
          <div className="al-standby-clock">
            <strong>{clockText}</strong>
            <span>{todayDate}</span>
          </div>
          <RobotFaceBadge expression="happy" state={pipeline?.robotState || 'idle'} />
          <div className="al-standby-greet">
            <h2>{progress.profile ? `Xin chào, ${progress.profile.name}!` : 'Xin chào!'}</h2>
            <p>
              {progress.profile
                ? `Lớp ${progress.profile.grade} · Hôm nay (${todaySchedule.label}): ${todaySchedule.topic}`
                : 'Robot gia sư thông minh · Chạm để bắt đầu làm quen'}
            </p>
          </div>
          <button type="button" className="al-standby-btn" onClick={handleUnlock}>
            <Play size={14} /> {progress.profile ? 'Mở khóa & Vào học' : 'Bắt đầu làm quen'}
          </button>
        </div>
      </div>
    )
  }

  if (bootPhase === 'onboarding') {
    const handleOnboardVoice = () => {
      pipeline?.listenOnce((spoken) => {
        const clean = spoken.trim()
        if (onboardStep === 0) {
          const extractedName = clean
            .replace(/^(?:tên\s+(?:mình|em|con|tôi)\s+là|mình\s+tên\s+là|em\s+tên\s+là|mình\s+là|em\s+là)\s+/i, '')
            .trim()
          const finalName = extractedName || clean
          setOnboardDraft((d) => ({ ...d, name: finalName }))
          setOnboardStep(1)
          pipeline?.speak(`Chào ${finalName}! Bạn đang học lớp mấy?`)
        } else if (onboardStep === 1) {
          const wordMap = { một: 1, hai: 2, ba: 3, bốn: 4, tư: 4, năm: 5, sáu: 6, bảy: 7, tám: 8, chín: 9, mười: 10 }
          const m = clean.match(/(\d{1,2}|một|hai|ba|bốn|tư|năm|sáu|bảy|tám|chín|mười)/i)
          let g = 9
          if (m) {
            const tok = m[1].toLowerCase()
            g = wordMap[tok] || Math.min(12, Math.max(1, Number.parseInt(tok, 10) || 9))
          }
          setOnboardDraft((d) => ({ ...d, grade: g }))
          setOnboardStep(2)
          pipeline?.speak('Mục tiêu học tập của bạn là gì?')
        } else {
          const low = clean.toLowerCase()
          const matchedGoal =
            GOALS.find((g) => low.includes(g.toLowerCase().split(' ')[0])) ||
            (low.includes('anh') ? GOALS[2] : low.includes('thi') ? GOALS[3] : GOALS[0])
          finishOnboarding(matchedGoal)
        }
      })
    }

    return (
      <div className={`al-shell al-onboarding ${compact ? 'is-compact' : ''} ${kioskMode ? 'is-kiosk' : ''}`}>
        <div className="al-onboard-card">
          <div className="al-onboard-head">
            <RobotFaceBadge expression="happy" state={pipeline?.robotState || 'idle'} />
            <div style={{ flex: '1 1 auto' }}>
              <span className="al-badge-soft">Thiết lập lần đầu · Bước {onboardStep + 1}/3</span>
              <h3>
                {onboardStep === 0 && 'Bạn tên là gì nhỉ?'}
                {onboardStep === 1 && `Chào ${onboardDraft.name || 'bạn'}! Bạn đang học lớp mấy?`}
                {onboardStep === 2 && 'Mục tiêu học tập chính của bạn là gì?'}
              </h3>
            </div>
            <button
              type="button"
              className={`al-mic-btn ${pipeline?.robotState === 'listening' ? 'is-listening' : ''}`}
              onClick={handleOnboardVoice}
              title="Trả lời trực tiếp bằng giọng nói"
            >
              <Mic size={13} /> {pipeline?.robotState === 'listening' ? 'Đang nghe...' : 'Nói'}
            </button>
          </div>

          {onboardStep === 0 && (
            <form
              className="al-onboard-form"
              onSubmit={(e) => {
                e.preventDefault()
                setOnboardStep(1)
                pipeline?.speak('Bạn đang học lớp mấy?')
              }}
            >
              <input
                type="text"
                autoFocus
                value={onboardDraft.name}
                onChange={(e) => setOnboardDraft((d) => ({ ...d, name: e.target.value }))}
                placeholder="Nhập tên của bạn (vd: Minh Anh)..."
              />
              <button type="submit" className="al-btn-primary">
                Tiếp tục <ChevronRight size={13} />
              </button>
            </form>
          )}

          {onboardStep === 1 && (
            <div className="al-onboard-grid">
              {Array.from({ length: 12 }, (_, i) => i + 1).map((g) => (
                <button
                  key={g}
                  type="button"
                  className={onboardDraft.grade === g ? 'is-active' : ''}
                  onClick={() => {
                    setOnboardDraft((d) => ({ ...d, grade: g }))
                    setOnboardStep(2)
                    pipeline?.speak('Mục tiêu học tập của bạn là gì?')
                  }}
                >
                  Lớp {g}
                </button>
              ))}
            </div>
          )}

          {onboardStep === 2 && (
            <div className="al-onboard-goals">
              {GOALS.map((goal) => (
                <button key={goal} type="button" onClick={() => finishOnboarding(goal)}>
                  <UserCheck size={13} /> {goal}
                </button>
              ))}
            </div>
          )}
        </div>
      </div>
    )
  }

  return (
    <div className={`al-shell ${compact ? 'is-compact' : ''} ${kioskMode ? 'is-kiosk' : ''}`}>
      {/* Top Robot Status & Navigation Bar */}
      <header className="al-topbar">
        <button
          type="button"
          className="al-brand al-brand-btn"
          onClick={() => setScreen('home')}
          title="Quay về Menu chính"
        >
          <RobotFaceBadge expression={pipeline?.expression || 'happy'} state={pipeline?.robotState || 'idle'} />
          <div className="al-brand-text">
            <div className="al-brand-title-row">
              <strong>{subject === 'english' ? 'Tiếng Anh Thích Ứng' : `Toán ${grade} Thích Ứng`}</strong>
              {loadingGrade && <span className="al-loading-tag">Đang tải...</span>}
            </div>
            <span className="al-state-pill" style={{ '--st-color': stateInfo.color }}>
              <span className="al-state-dot" />
              {stateInfo.label}
            </span>
          </div>
        </button>

        <nav className="al-nav" aria-label="Màn hình học tập">
          <button type="button" className={screen === 'home' ? 'is-active' : ''} onClick={() => setScreen('home')}>
            <Home size={12} /> <span>Trang chủ</span>
          </button>
          <button type="button" className={screen === 'lesson' ? 'is-active' : ''} onClick={() => setScreen('lesson')}>
            <BookOpen size={12} /> <span>Bài giảng</span>
          </button>
          <button
            type="button"
            className={screen === 'quiz' || screen === 'placement' ? 'is-active' : ''}
            onClick={() => startQuiz('adaptive')}
          >
            <Brain size={12} /> <span>Luyện tập</span>
          </button>
          <button type="button" className={screen === 'exams' ? 'is-active' : ''} onClick={() => setScreen('exams')}>
            <ClipboardList size={12} /> <span>Kho đề ({exams.length})</span>
          </button>
          <button type="button" className={screen === 'score' ? 'is-active' : ''} onClick={() => setScreen('score')}>
            <Award size={12} /> <span>Điểm ({stats.correct}/{stats.total})</span>
          </button>
        </nav>

        <div className="al-top-actions">
          <select
            className="al-grade-select"
            aria-label="Chọn môn học / khối lớp"
            value={subject === 'english' ? 'en' : String(grade)}
            onChange={(e) => {
              const val = e.target.value
              if (val === 'en') loadSubject('english')
              else loadSubject('math', Number(val))
            }}
          >
            <option value="en">Tiếng Anh</option>
            {Array.from({ length: 12 }, (_, i) => i + 1).map((g) => (
              <option key={g} value={String(g)}>
                Toán {g}
              </option>
            ))}
          </select>
          <button
            type="button"
            className={`al-icon-pill ${pipeline?.soundEnabled ? 'is-on' : ''}`}
            onClick={() => pipeline?.setSoundEnabled((v) => !v)}
            title="Bật/tắt giọng nói TTS"
          >
            {pipeline?.soundEnabled ? <Volume2 size={13} /> : <VolumeX size={13} />}
          </button>
          {onToggleKiosk && (
            <button
              type="button"
              className="al-icon-pill"
              onClick={onToggleKiosk}
              title={kioskMode ? 'Thu nhỏ về mô hình Robot' : 'Mở toàn màn hình Kiosk'}
            >
              {kioskMode ? <Minimize2 size={13} /> : <Maximize2 size={13} />}
            </button>
          )}
        </div>
      </header>

      {/* Main Content Area (6 Screens) */}
      <main className="al-main">
        {progress.levelChangeNotice && (
          <div className="al-level-toast" role="status">
            <span>{progress.levelChangeNotice}</span>
            <button
              type="button"
              onClick={() => setProgress((p) => ({ ...p, levelChangeNotice: '' }))}
              aria-label="Đóng thông báo"
            >
              ×
            </button>
          </div>
        )}

        {screen === 'home' && (
          <div className="al-screen al-home">
            <div className="al-hero-card">
              <div>
                <span className="al-badge-soft">
                  <Sparkles size={11} />{' '}
                  {progress.profile ? `Xin chào, ${progress.profile.name} · Lớp ${grade}` : `Toán ${grade}`} ·{' '}
                  {lvInfo.short} ({progress.xp || 0} XP)
                </span>
                <h2>
                  {progress.profile ? `Xin chào, ${progress.profile.name}!` : 'Menu Chính'} ·{' '}
                  {subject === 'english' ? 'Tiếng Anh' : `Toán ${grade}`}
                </h2>
                <p>
                  Hôm nay ({todaySchedule.label}): {todaySchedule.topic}
                </p>
              </div>
              <div className="al-hero-btns">
                <button
                  type="button"
                  className="al-btn-primary"
                  onClick={async () => {
                    const targetSubj = todaySchedule.subject === 'english' ? 'english' : 'math'
                    await loadSubject(targetSubj)
                    setScreen('lesson')
                  }}
                >
                  <Play size={13} /> Bắt đầu học
                </button>
                {!progress.placementDone && (
                  <button type="button" className="al-btn-secondary" onClick={() => startQuiz('placement')}>
                    <Compass size={13} /> Kiểm tra đầu vào
                  </button>
                )}
              </div>
            </div>

            {/* Lịch học tuần + Thiết lập lịch + Mô hình kỹ năng */}
            <div className="al-dashboard-grid">
              <section className="al-schedule-card" aria-label="Thời khóa biểu học tập tuần">
                <div className="al-schedule-head">
                  <strong>
                    <Calendar size={13} /> Lịch học tuần
                  </strong>
                  <button
                    type="button"
                    className="al-sch-edit-btn"
                    onClick={() => setEditingSchedule((v) => !v)}
                  >
                    <Settings size={11} /> {editingSchedule ? 'Xong' : 'Thiết lập lịch'}
                  </button>
                </div>

                <div className="al-week-strip">
                  {weeklySchedule.map((item) => {
                    const isToday = item.day === todayDay
                    return (
                      <button
                        key={item.short}
                        type="button"
                        className={`al-week-day is-${item.subject} ${isToday ? 'is-today' : ''}`}
                        onClick={async () => {
                          if (editingSchedule) {
                            const order = ['math', 'english', 'review']
                            const nextSubj = order[(order.indexOf(item.subject) + 1) % order.length]
                            setProgress((p) => ({
                              ...p,
                              schedule: { ...(p.schedule || {}), [item.day]: nextSubj },
                            }))
                            return
                          }
                          if (item.subject === 'review') setScreen('exams')
                          else {
                            await loadSubject(item.subject)
                            setScreen('lesson')
                          }
                        }}
                        title={
                          editingSchedule
                            ? `Bấm để đổi môn cho ${item.label}`
                            : `${item.label}: ${item.topic}`
                        }
                      >
                        <strong>{item.short}</strong>
                        <span>{SUBJECT_META[item.subject]?.label}</span>
                        {isToday && <em>Hôm nay</em>}
                      </button>
                    )
                  })}
                </div>
                {editingSchedule && (
                  <p className="al-sch-hint">Bấm vào từng ngày (T2–CN) để đổi giữa Toán / Tiếng Anh / Ôn tập.</p>
                )}
              </section>

              <section className="al-skill-card" aria-label="Mô hình kỹ năng">
                <div className="al-schedule-head">
                  <strong>
                    <Brain size={13} /> Mô hình kỹ năng (tự cập nhật)
                  </strong>
                </div>
                <SkillRadarChart skills={progress.skills} />
                {(() => {
                  const skills = progress.skills || {}
                  const weakest = Object.entries(COG_LEVELS)
                    .map(([k, meta]) => ({ key: k, label: meta.label, val: Math.round(skills[k] ?? 40) }))
                    .sort((a, b) => a.val - b.val)[0]
                  if (!weakest || weakest.val >= 45) return null
                  return (
                    <div className="al-weak-tip">
                      <span>
                        Gợi ý bù lỗ hổng: <strong>{weakest.label}</strong> ({weakest.val}%)
                      </span>
                      <button type="button" onClick={() => startQuiz('adaptive', weakest.key === 'nb' ? 'yeu' : 'tb')}>
                        Luyện ngay →
                      </button>
                    </div>
                  )
                })()}
              </section>
            </div>

            <div className="al-chapters-toggle">
              <button type="button" className="al-btn-outline" onClick={() => setShowChapters((v) => !v)}>
                <BookOpen size={12} /> {showChapters ? 'Ẩn danh sách chương' : `Xem danh sách chương (${chapters.length})`}
              </button>
            </div>

            {showChapters && (
              <div className="al-chapter-list">
                {chapters.map((ch, idx) => (
                  <button
                    key={ch.id}
                    type="button"
                    className={`al-chapter-card ${idx === chapterIdx ? 'is-selected' : ''}`}
                    onClick={() => {
                      setChapterIdx(idx)
                      setLessonIdx(0)
                      setSlideIdx(0)
                      setScreen('lesson')
                    }}
                  >
                    <span className="al-ch-num">Ch.{idx + 1}</span>
                    <div className="al-ch-info">
                      <strong>{ch.title.replace(/^Chương\s+[IVX0-9]+\.\s*/i, '')}</strong>
                      <small>
                        {ch.lessons?.length || 0} bài giảng · {ch.quiz?.length || 0} câu hỏi
                      </small>
                    </div>
                  </button>
                ))}
              </div>
            )}
          </div>
        )}

        {screen === 'lesson' && currentLesson && (
          <div className="al-screen al-lesson">
            <div className="al-lesson-head">
              <div>
                <span className="al-badge-soft">
                  Toán {grade} · Ch.{chapterIdx + 1} Bài {lessonIdx + 1}
                </span>
                <h3>{currentLesson.title}</h3>
              </div>
              <div className="al-lesson-controls">
                <button type="button" className="al-btn-outline" onClick={() => setScreen('home')}>
                  <Home size={12} /> Menu chính
                </button>
                <select
                  aria-label="Chọn bài học"
                  value={lessonIdx}
                  onChange={(e) => {
                    setLessonIdx(Number(e.target.value))
                    setSlideIdx(0)
                  }}
                >
                  {(currentChapter?.lessons || []).map((ls, i) => (
                    <option key={ls.id} value={i}>
                      Bài {i + 1}: {ls.title.slice(0, 34)}
                    </option>
                  ))}
                </select>
                <button
                  type="button"
                  className="al-btn-outline"
                  onClick={() => setLessonView((v) => (v === 'slide' ? 'full' : 'slide'))}
                >
                  <FileText size={12} /> {lessonView === 'slide' ? 'Bài đầy đủ' : 'Xem Slide'}
                </button>
                <button
                  type="button"
                  className="al-btn-secondary"
                  onClick={() => {
                    const sl = currentLesson.slides?.[slideIdx]
                    const speech = sl?.say || currentLesson.objectives
                    const lang = sl?.sayLang || (subject === 'english' ? 'en-US' : 'vi-VN')
                    pipeline?.speak(lang === 'en-US' ? speech : mathToSpeech(speech), lang)
                  }}
                >
                  <Volume2 size={12} /> Đọc
                </button>
                {subject === 'english' && currentLesson.slides?.[slideIdx]?.say && (
                  <button
                    type="button"
                    className="al-btn-outline"
                    onClick={() => {
                      const target = currentLesson.slides[slideIdx].say
                      pipeline?.listenOnce((spoken) => {
                        const clean = (s) =>
                          String(s || '')
                            .toLowerCase()
                            .replace(/[^a-z0-9\s']/g, '')
                            .split(/\s+/)
                            .filter(Boolean)
                        const targetWords = target.split(/\s+/).filter(Boolean)
                        const spokenSet = new Set(clean(spoken))
                        const words = targetWords.map((w) => ({
                          word: w,
                          ok: spokenSet.has(clean(w)[0] || ''),
                        }))
                        const okCount = words.filter((x) => x.ok).length
                        const score = targetWords.length ? Math.round((okCount / targetWords.length) * 100) : 0
                        setPronunResult({ target, spoken, score, words })
                        pipeline?.speak(
                          score >= 75
                            ? `Phát âm rất tốt! Bạn đạt ${score} phần trăm.`
                            : `Bạn đạt ${score} phần trăm. Hãy nghe mình đọc mẫu lại nhé!`,
                          'vi-VN',
                        )
                      }, 'en-US')
                    }}
                  >
                    <Mic size={12} /> Luyện nói
                  </button>
                )}
                <button type="button" className="al-btn-primary" onClick={() => startQuiz('chapter', null, chapterIdx)}>
                  <Brain size={12} /> Bài tập
                </button>
              </div>
            </div>

            {lessonView === 'full' && currentLesson.content ? (
              <div className="al-slide-card al-full-content">
                <MathHtml text={currentLesson.content} />
              </div>
            ) : currentLesson.slides?.length > 0 ? (
              (() => {
                const sl = currentLesson.slides[slideIdx] || currentLesson.slides[0]
                return (
                  <div className="al-slide-card">
                    <div className="al-slide-meta">
                      <span>{sl.badge || 'Nội dung'}</span>
                      <span>
                        Slide {slideIdx + 1} / {currentLesson.slides.length}
                      </span>
                    </div>
                    <h4>
                      <MathHtml text={sl.title} />
                    </h4>
                    {sl.say && (
                      <p className="al-slide-say">
                        “<MathHtml text={sl.say} />”
                      </p>
                    )}
                    {pronunResult && subject === 'english' && pronunResult.target === sl.say && (
                      <div className="al-pronun-box">
                        <div className="al-pronun-head">
                          <strong>Điểm phát âm: {pronunResult.score}%</strong>
                          <small>Bạn đọc: “{pronunResult.spoken}”</small>
                        </div>
                        <div className="al-pronun-words">
                          {pronunResult.words.map((item, idx) => (
                            <span key={idx} className={item.ok ? 'is-ok' : 'is-miss'}>
                              {item.word}
                            </span>
                          ))}
                        </div>
                      </div>
                    )}
                    <ul className="al-slide-parts">
                      {sl.parts.map((p, idx) => (
                        <li key={idx}>
                          <MathHtml text={p.x} />
                        </li>
                      ))}
                    </ul>
                    <div className="al-slide-nav">
                      <button
                        type="button"
                        disabled={slideIdx === 0}
                        onClick={() => setSlideIdx((s) => Math.max(0, s - 1))}
                      >
                        <ChevronLeft size={14} /> Trước
                      </button>
                      <button
                        type="button"
                        disabled={slideIdx >= currentLesson.slides.length - 1}
                        onClick={() => setSlideIdx((s) => Math.min(currentLesson.slides.length - 1, s + 1))}
                      >
                        Tiếp <ChevronRight size={14} />
                      </button>
                    </div>
                  </div>
                )
              })()
            ) : (
              <div className="al-slide-card">
                <h4>Mục tiêu bài học</h4>
                <p>
                  <MathHtml text={currentLesson.objectives} />
                </p>
              </div>
            )}
          </div>
        )}

        {screen === 'exams' && (
          <div className="al-screen al-exams">
            <div className="al-lesson-head">
              <div>
                <span className="al-badge-soft">Kho đề thi Toán {grade}</span>
                <h3>Đề kiểm tra thường xuyên, Giữa kỳ & Cuối kỳ</h3>
              </div>
              <button type="button" className="al-btn-outline" onClick={() => setScreen('home')}>
                <Home size={12} /> Menu chính
              </button>
            </div>
            <div className="al-chapter-list">
              {exams.map((ex, idx) => (
                <button key={ex.id} type="button" className="al-chapter-card" onClick={() => startExam(ex)}>
                  <span className="al-ch-num">Đề {idx + 1}</span>
                  <div className="al-ch-info">
                    <strong>{ex.title}</strong>
                    <small>
                      {ex.kind} · {ex.questions.length} câu · {ex.minutes} phút
                    </small>
                  </div>
                </button>
              ))}
            </div>
          </div>
        )}

        {(screen === 'quiz' || screen === 'placement') && currentQuestion && (
          <div className="al-screen al-quiz">
            <div className="al-quiz-meta">
              <div className="al-quiz-tags">
                <span className="al-badge-soft">
                  {activeExamTitle || (screen === 'placement' ? 'Kiểm tra đầu vào' : `Luyện tập · ${lvInfo.short}`)}
                </span>
                <span
                  className="al-cog-tag"
                  style={{ background: COG_LEVELS[currentQuestion.level]?.color || '#0ea5e9' }}
                >
                  {COG_LEVELS[currentQuestion.level]?.label || 'Nhận biết'}
                </span>
              </div>
              <span className="al-q-progress">
                Câu {qIdx + 1} / {quizQuestions.length}
              </span>
            </div>

            <div className="al-q-card">
              <p className="al-q-text">
                <MathHtml text={currentQuestion.content} />
              </p>

              <div className="al-options">
                {currentQuestion.options.map((opt, idx) => {
                  const letter = ['A', 'B', 'C', 'D'][idx]
                  const isPicked = selectedChoice === idx
                  const isAnswer = idx === currentQuestion.answer
                  const reveal = selectedChoice !== null
                  let cls = 'al-opt'
                  if (reveal && isAnswer) cls += ' is-correct'
                  else if (reveal && isPicked && !isAnswer) cls += ' is-wrong'
                  else if (isPicked) cls += ' is-picked'

                  return (
                    <button key={idx} type="button" className={cls} onClick={() => submitAnswerChoice(letter)}>
                      <span className="al-opt-key">{letter}</span>
                      <span className="al-opt-val">
                        <MathHtml text={opt} />
                      </span>
                      {reveal && isAnswer && <CheckCircle2 size={14} className="al-opt-icon" />}
                      {reveal && isPicked && !isAnswer && <XCircle size={14} className="al-opt-icon" />}
                    </button>
                  )
                })}
              </div>

              {showHint && (
                <div className="al-hint-box">
                  <Lightbulb size={14} />
                  <div>
                    <strong>Gợi ý:</strong> <MathHtml text={currentQuestion.hint} />
                    {selectedChoice !== null && currentQuestion.explanation && (
                      <p className="al-explain">
                        <strong>Giải thích:</strong> <MathHtml text={currentQuestion.explanation} />
                      </p>
                    )}
                  </div>
                </div>
              )}
            </div>

            <div className="al-quiz-actions">
              <button type="button" className="al-btn-outline" onClick={() => setScreen('home')}>
                <Home size={12} /> Menu chính
              </button>
              <button type="button" className="al-btn-outline" onClick={() => setShowHint((v) => !v)}>
                <HelpCircle size={12} /> {showHint ? 'Ẩn gợi ý' : 'Gợi ý'}
              </button>
              <button type="button" className="al-btn-outline" onClick={() => startQuiz(quizMode)}>
                <RotateCcw size={12} /> Làm lại
              </button>
              <div className="al-quiz-spacer" />
              <button
                type="button"
                className="al-btn-outline"
                disabled={qIdx === 0}
                onClick={() => {
                  setQIdx((i) => Math.max(0, i - 1))
                  setSelectedChoice(null)
                  setShowHint(false)
                }}
              >
                <ChevronLeft size={13} /> Trước
              </button>
              <button
                type="button"
                className="al-btn-primary"
                onClick={() => {
                  if (qIdx < quizQuestions.length - 1) {
                    setQIdx((i) => i + 1)
                    setSelectedChoice(null)
                    setShowHint(false)
                  } else {
                    finalizeQuizIfNeeded(answersMap)
                    setScreen('score')
                  }
                }}
              >
                {qIdx < quizQuestions.length - 1 ? 'Câu tiếp' : 'Xem điểm'} <ChevronRight size={13} />
              </button>
            </div>
          </div>
        )}

        {screen === 'score' && (
          <div className="al-screen al-score">
            <div className="al-score-hero">
              <Award size={28} />
              <div>
                <h3>Kết quả học tập thích ứng (Toán {grade})</h3>
                <p>
                  Cấp độ: <strong>{lvInfo.label}</strong> · Phiên này:{' '}
                  <strong>
                    {stats.correct}/{stats.total}
                  </strong>{' '}
                  câu ({stats.total ? Math.round((stats.correct / stats.total) * 100) : 0}%) · Tổng XP:{' '}
                  <strong>{progress.xp || 0}</strong>
                </p>
              </div>
            </div>

            <div className="al-cert-card" style={{ borderColor: certTier.color }}>
              <Award size={20} style={{ color: certTier.color }} />
              <div>
                <strong style={{ color: certTier.color }}>{certTier.title}</strong>
                <small>
                  Đã hoàn thành {progress.quizHistory?.length || 0} bài kiểm tra · Điểm trung bình:{' '}
                  {certTier.avgPct}% (Đạt ≥ 85% liên tiếp 3 bài để tự động lên lớp)
                </small>
              </div>
            </div>

            <div className="al-cog-grid">
              {Object.values(COG_LEVELS).map((c) => {
                const [okCount, totCount] = stats.byCog[c.key] || [0, 0]
                return (
                  <div key={c.key} className="al-cog-card" style={{ '--cog-c': c.color }}>
                    <span>{c.label}</span>
                    <strong>
                      {okCount}/{totCount}
                    </strong>
                    <small>Tỉ lệ đề: {lvInfo.mix[c.key]}%</small>
                  </div>
                )
              })}
            </div>

            <div className="al-level-switcher">
              <button type="button" className="al-btn-outline" onClick={() => setScreen('home')}>
                <Home size={12} /> Về Menu chính
              </button>
              <span>Điều chỉnh cấp độ thích ứng:</span>
              {Object.values(STUDENT_LEVELS).map((lv) => (
                <button
                  key={lv.key}
                  type="button"
                  className={studentLevel === lv.key ? 'is-active' : ''}
                  onClick={() => {
                    setProgress((p) => ({ ...p, studentLevel: lv.key }))
                    startQuiz('adaptive', lv.key)
                  }}
                >
                  {lv.short}
                </button>
              ))}
            </div>
          </div>
        )}
      </main>

      {/* Robot Speech & Voice-to-Action Control Dock */}
      <footer className="al-voice-dock">
        <div className="al-robot-bubble">
          <div className="al-bubble-text">
            <span className="al-bubble-who">Robot:</span> {pipeline?.lastReply}
          </div>
          {lastActionBanner && <div className="al-action-chip">Tool: {lastActionBanner}</div>}
        </div>

        <div className="al-controls-row">
          <button
            type="button"
            className={`al-mic-btn ${pipeline?.robotState === 'listening' ? 'is-listening' : ''}`}
            onClick={() =>
              pipeline?.robotState === 'listening' ? pipeline?.stopListening() : pipeline?.startListening()
            }
          >
            {pipeline?.robotState === 'listening' ? <MicOff size={14} /> : <Mic size={14} />}
            <span>{pipeline?.robotState === 'listening' ? 'Dừng' : 'Nói lệnh'}</span>
            {pipeline?.robotState === 'listening' && (
              <span className="al-mic-meter" style={{ width: `${Math.max(12, pipeline.micLevel)}%` }} />
            )}
          </button>

          <form className="al-cmd-form" onSubmit={handleManualSubmit}>
            <input
              type="text"
              value={cmdInput}
              onChange={(e) => setCmdInput(e.target.value)}
              placeholder='Nhập hoặc nói: "Mở Toán lớp 6", "Làm đề giữa kì", "Chọn đáp án B"...'
            />
            <button type="submit" title="Gửi lệnh tới LLM Tool Calling">
              <Send size={13} />
            </button>
          </form>

          <label className="al-toggle-chip" title="Chỉ nhận lệnh khi có từ khóa 'Robot ơi'">
            <input
              type="checkbox"
              checked={Boolean(pipeline?.wakeWordOn)}
              onChange={(e) => pipeline?.setWakeWordOn(e.target.checked)}
            />
            <span>Wake Word</span>
          </label>
        </div>

        {pipeline?.micError && <p className="al-mic-err">{pipeline.micError}</p>}

        {!compact && (
          <div className="al-sample-chips">
            {SAMPLE_COMMANDS.map((cmd) => (
              <button key={cmd} type="button" onClick={() => pipeline?.runPipeline(cmd, 0, 'quick-chip')}>
                “{cmd}”
              </button>
            ))}
          </div>
        )}
      </footer>
    </div>
  )
}
