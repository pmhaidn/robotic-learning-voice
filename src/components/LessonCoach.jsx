import { useEffect, useRef, useState } from 'react'
import {
  ArrowRight,
  BookOpenText,
  Calculator,
  Check,
  ChevronRight,
  Cpu,
  Database,
  FlaskConical,
  Info,
  Languages,
  Lightbulb,
  RotateCcw,
  Sparkles,
  Star,
  Target,
  Trophy,
  Volume2,
  VolumeX,
  X,
  Zap,
} from 'lucide-react'
import { QUESTION_BANK, SUBJECT_INFO } from '../data/questionBank.js'
import { LEVEL_LABELS, OPTION_LETTERS } from '../lib/labels.js'

const SUBJECT_ICONS = {
  math: Calculator,
  viet: BookOpenText,
  science: FlaskConical,
  english: Languages,
}

const SUBJECT_TAGLINES = {
  math: 'Phân số & hình học',
  viet: 'Nhân hóa & so sánh',
  science: 'Vòng tuần hoàn nước',
  english: 'Animal Friends',
}

const SUBJECT_THEMES = {
  math: { accent: '#2DD4BF', strong: '#0B877C', soft: '#DDF6F1', ring: 'rgba(45, 212, 191, 0.22)' },
  viet: { accent: '#FF9A62', strong: '#C2562C', soft: '#FDE8DC', ring: 'rgba(255, 154, 98, 0.22)' },
  science: { accent: '#67C8FF', strong: '#256FBF', soft: '#DFEEFF', ring: 'rgba(103, 200, 255, 0.22)' },
  english: { accent: '#BCA4FF', strong: '#6C47CC', soft: '#ECE5FF', ring: 'rgba(188, 164, 255, 0.24)' },
}

const DEFAULT_THEME = SUBJECT_THEMES.math

function themeVars(key) {
  const theme = SUBJECT_THEMES[key] ?? DEFAULT_THEME
  const subjectColor = SUBJECT_INFO.find((info) => info.key === key)?.color ?? '#0B8F80'
  return {
    '--accent': theme.accent,
    '--accent-strong': theme.strong,
    '--accent-soft': theme.soft,
    '--ring': theme.ring,
    '--subj-color': subjectColor,
  }
}

function BootView({ lesson, firmware }) {
  const custom = firmware.source !== 'builtin'
  return (
    <div className="view view-boot">
      <div className="boot-visual">
        <span className="boot-chip">
          <Cpu size={26} />
          <i className="boot-spinner" />
        </span>
        <div>
          <strong>{custom ? 'Firmware tùy chỉnh đang chạy' : 'ATmega328P đang khởi động'}</strong>
          <p>
            {custom
              ? 'Bảng câu hỏi chỉ đồng bộ với firmware RoboGia AVR. Với firmware của bạn, hãy theo dõi LCD, ma trận LED và tab UART để xem vi điều khiển thực thi.'
              : 'Khoảng 2,6 giây đầu tiên: LCD bật đèn nền, buzzer phát 4 nốt chào, ma trận LED mở mắt và hồ sơ điểm cao được nạp từ EEPROM.'}
          </p>
        </div>
      </div>
      {!custom && (
        <div className="boot-steps">
          <div className="boot-step">
            <span><Sparkles size={16} /></span>
            <b>MAX7219</b>
            <small>Mở mắt, nhìn trái phải</small>
          </div>
          <div className="boot-step">
            <span><Volume2 size={16} /></span>
            <b>Timer1 · tone()</b>
            <small>4 nốt chào 523 → 1047 Hz</small>
          </div>
          <div className="boot-step">
            <span><Database size={16} /></span>
            <b>EEPROM</b>
            <small>Đọc kỷ lục 4 môn</small>
          </div>
        </div>
      )}
      <div className="coach-tip">
        <Info size={15} />
        <span>
          {custom
            ? 'Bạn có thể nạp lại firmware RoboGia gốc bất cứ lúc nào trong bảng “Vi mạch & firmware”.'
            : 'Gợi ý: bật âm thanh trình duyệt và chạm vào bàn phím A–D để nghe buzzer phát nhạc bằng Timer1 thật.'}
        </span>
      </div>
    </div>
  )
}

function MenuView({ profile, locked, send }) {
  const bests = profile?.valid ? profile.bestScores : [0, 0, 0, 0]
  const stars = profile?.valid ? profile.bestStars : [0, 0, 0, 0]

  return (
    <div className="view view-menu">
      <p className="menu-lead">
        Chọn một môn bằng nút <kbd>A</kbd>–<kbd>D</kbd> trên thiết bị, hoặc bấm thẻ bên dưới. Mỗi lượt gồm{' '}
        <b>5 câu</b>; độ khó tự điều chỉnh theo câu trả lời của bạn.
      </p>

      <div className="menu-grid" role="group" aria-label="Chọn môn học">
        {SUBJECT_INFO.map((subject, index) => {
          const Icon = SUBJECT_ICONS[subject.key] ?? BookOpenText
          const best = bests[index] ?? 0
          return (
            <button
              key={subject.key}
              type="button"
              className="menu-option"
              style={{ '--subj-color': subject.color, '--subj-soft': subject.soft, '--subj-ring': subject.ring }}
              onClick={() => send(index)}
              disabled={locked}
            >
              <span className="menu-key">{OPTION_LETTERS[index]}</span>
              <span className="menu-icon">
                <Icon size={20} strokeWidth={2.2} />
              </span>
              <span className="menu-copy">
                <strong>{subject.name}</strong>
                <small>{SUBJECT_TAGLINES[subject.key]}</small>
              </span>
              <span className={`menu-best ${best > 0 ? 'has-best' : ''}`}>
                {best > 0 ? (
                  <>
                    <b>{best}</b> điểm
                    <span className="menu-best-stars">
                      {[0, 1, 2].map((i) => (
                        <Star key={i} size={10} fill={i < (stars[index] ?? 0) ? 'currentColor' : 'none'} />
                      ))}
                    </span>
                  </>
                ) : (
                  'Chưa có kỷ lục'
                )}
              </span>
            </button>
          )
        })}
      </div>

      <div className="coach-tip">
        <Lightbulb size={15} />
        <span>
          Khi làm bài: <b>A / B / C</b> chọn đáp án, <b>D</b> xem gợi ý. Ở màn hình chữa bài: <b>A</b> đi tiếp,{' '}
          <b>B</b> về menu.
        </span>
      </div>
    </div>
  )
}

function QuestionMeta({ lesson, voice }) {
  const level = Math.min(3, Math.max(1, lesson.level ?? 1))
  const track = lesson.questionId === null || lesson.questionId === undefined ? null : lesson.questionId + 1
  const speaking = track !== null && voice?.playback?.track === track ? voice.playback.kind : null
  const speakingLabel = speaking === 'clip' ? 'Bản ghi âm' : 'Giọng máy'

  return (
    <div className="ask-meta">
      <span className="meta-pill">
        <Target size={14} /> Câu {lesson.questionNumber}/{lesson.totalQuestions}
      </span>
      <span className="meta-pill level-pill">
        <span className="level-bars" aria-hidden="true">
          {[1, 2, 3].map((step) => (
            <i key={step} className={step <= level ? 'on' : ''} />
          ))}
        </span>
        Mức {level} · {LEVEL_LABELS[level]}
      </span>
      {track !== null && voice && (
        <button
          type="button"
          className={`meta-pill meta-voice ${speaking ? 'is-speaking' : ''}`}
          onClick={() => (speaking ? voice.stopPlayback() : voice.speakTrack(track))}
          title={speaking ? 'Bấm để dừng phát' : 'Nghe Robo đọc lại đề (bản ghi âm của bạn hoặc giọng máy)'}
          aria-label={speaking ? `Dừng ${speakingLabel.toLowerCase()} đang phát` : 'Nghe lại đề bài'}
        >
          {speaking ? <VolumeX size={14} /> : <Volume2 size={14} />}
          {speaking ? `${speakingLabel} đang phát · Dừng` : 'Nghe đề'}
        </button>
      )}
    </div>
  )
}

function AskView({ lesson, locked, send, voice }) {
  const question = QUESTION_BANK[lesson.questionId]
  if (!question) {
    return (
      <div className="view view-ask">
        <div className="coach-tip">
          <Info size={15} /> <span>Đang đồng bộ câu hỏi từ vi điều khiển…</span>
        </div>
      </div>
    )
  }

  return (
    <div className="view view-ask">
      <QuestionMeta lesson={lesson} voice={voice} />
      <h3 className="question-text">{question.prompt}</h3>

      <div className="answer-list" role="group" aria-label="Các đáp án">
        {question.options.map((option, index) => (
          <button
            key={index}
            type="button"
            className="answer-btn"
            onClick={() => send(index)}
            disabled={locked}
          >
            <span className="answer-key">{OPTION_LETTERS[index]}</span>
            <span className="answer-text">{option}</span>
            <ChevronRight className="answer-arrow" size={18} />
          </button>
        ))}
      </div>

      <button type="button" className="hint-action" onClick={() => send(3)} disabled={locked}>
        <span className="hint-key">D</span>
        <Lightbulb size={17} />
        <span className="hint-action-text">Gợi ý cho mình</span>
        <small>Không trừ điểm</small>
      </button>
    </div>
  )
}

function HintView({ lesson, locked, send }) {
  const question = QUESTION_BANK[lesson.hintQid ?? lesson.questionId] ?? QUESTION_BANK[lesson.questionId]
  return (
    <div className="view view-hint">
      <div className="hint-card">
        <span className="hint-card-icon">
          <Lightbulb size={22} />
        </span>
        <div>
          <strong>Mách nhỏ cho bạn</strong>
          <p>{question?.hint ?? 'Hãy đọc kỹ đề bài và loại dần các đáp án chưa hợp lý nhé.'}</p>
        </div>
      </div>

      <div className="auto-meter" aria-hidden="true">
        <span className="auto-meter-fill" style={{ animationDuration: '5.2s' }} />
      </div>
      <p className="auto-caption">Robo sẽ tự quay lại câu hỏi sau vài giây…</p>

      <div className="view-actions">
        <button type="button" className="action-primary" onClick={() => send(0)} disabled={locked}>
          <span className="action-key">A</span>
          <span>Quay lại làm bài</span>
          <ArrowRight size={18} />
        </button>
      </div>
      <p className="view-fineprint">Không trừ điểm khi dùng gợi ý. Sau khi quay lại, bạn vẫn chọn A / B / C như bình thường.</p>
    </div>
  )
}

function FeedbackView({ lesson, locked, send }) {
  const question = QUESTION_BANK[lesson.questionId]
  const answer = lesson.answer
  if (!question || !answer) {
    return (
      <div className="view view-feedback">
        <div className="coach-tip">
          <Info size={15} /> <span>Đang nhận phản hồi từ vi điều khiển…</span>
        </div>
      </div>
    )
  }

  const isLast = answer.number >= lesson.totalQuestions
  const rightLetter = OPTION_LETTERS[answer.right]
  const chosenLetter = OPTION_LETTERS[answer.chosen]

  return (
    <div className={`view view-feedback ${answer.ok ? 'is-ok' : 'is-bad'}`}>
      <div className="fb-banner">
        <span className="fb-icon">{answer.ok ? <Check size={22} strokeWidth={3} /> : <X size={22} strokeWidth={3} />}</span>
        <div className="fb-copy">
          <strong>{answer.ok ? 'Chính xác!' : 'Chưa đúng rồi!'}</strong>
          {answer.ok ? (
            <span>
              +{answer.points} điểm · Tổng điểm {answer.score}
            </span>
          ) : (
            <span>
              Bạn chọn {chosenLetter}. {question.options[answer.chosen]} · Đáp án đúng: {rightLetter}.{' '}
              {question.options[answer.right]}
            </span>
          )}
        </div>
        {answer.ok && <span className="fb-points">+{answer.points}</span>}
      </div>

      <div className="explain-card">
        <span className="explain-label">
          <Info size={14} /> Vì sao?
        </span>
        <p>{question.explain}</p>
        {answer.hintUsed && <small>Bạn đã dùng gợi ý ở câu này — không sao, hiểu bài mới là quan trọng!</small>}
      </div>

      <div className="fb-actions">
        <button type="button" className="action-primary" onClick={() => send(0)} disabled={locked}>
          <span className="action-key">A</span>
          <span>{isLast ? 'Xem kết quả' : 'Câu tiếp theo'}</span>
          <ArrowRight size={18} />
        </button>
        <button type="button" className="action-secondary" onClick={() => send(1)} disabled={locked}>
          <span className="action-key">B</span>
          <span>Về menu</span>
        </button>
      </div>

      <div className="auto-note">
        <span className="auto-meter auto-meter-thin" aria-hidden="true">
          <span className="auto-meter-fill" style={{ animationDuration: '3.8s' }} />
        </span>
        <small>Tự chuyển sau 3,8 giây · nhấn A để đi ngay</small>
      </div>
    </div>
  )
}

function ResultView({ lesson, locked, send }) {
  const result = lesson.result
  if (!result) return null
  const subject = SUBJECT_INFO[result.subject] ?? SUBJECT_INFO[0]
  const headline = result.stars >= 3 ? 'Xuất sắc!' : result.stars === 2 ? 'Làm tốt lắm!' : 'Cố lên nhé!'
  const message =
    result.stars >= 3
      ? 'Bạn trả lời đúng cả 5 câu — Robo tự hào về bạn!'
      : result.stars === 2
        ? `Bạn đúng ${result.correct}/5 câu. Xem lại phần giải thích để chinh phục 3 sao nhé!`
        : 'Mỗi lần sai là một lần tiến bộ. Thử lại môn này khi đã sẵn sàng nhé!'

  return (
    <div className="view view-result">
      <div className="result-top">
        <span className="result-trophy">
          <Trophy size={28} />
        </span>
        <div>
          <span className="result-eyebrow">
            {subject.name} · Hoàn thành {lesson.totalQuestions} câu
          </span>
          <h3>{headline}</h3>
          <p>{message}</p>
        </div>
      </div>

      <div className="result-stars" aria-label={`${result.stars} trên 3 sao`}>
        <span className="result-star-row">
          {[0, 1, 2].map((index) => (
            <Star
              key={index}
              size={27}
              className={index < result.stars ? 'on' : ''}
              fill={index < result.stars ? 'currentColor' : 'none'}
            />
          ))}
        </span>
        <span className="result-star-label">{result.stars}/3 sao</span>
      </div>

      <div className="result-grid">
        <div>
          <small>Câu đúng</small>
          <strong>
            {result.correct}/{lesson.totalQuestions}
          </strong>
        </div>
        <div>
          <small>Điểm lượt này</small>
          <strong>{result.score}</strong>
        </div>
        <div>
          <small>Kỷ lục môn</small>
          <strong>
            {result.best}
            {result.record && <em>MỚI!</em>}
          </strong>
        </div>
      </div>

      {result.record && (
        <div className="record-banner">
          <Sparkles size={15} /> Kỷ lục mới đã được ghi vào EEPROM (0x04–0x08)!
        </div>
      )}

      <div className="result-actions">
        <button type="button" className="action-primary" onClick={() => send(0)} disabled={locked}>
          <span className="action-key">A</span>
          <span>Chọn môn khác</span>
          <ArrowRight size={18} />
        </button>
        <button type="button" className="action-secondary" onClick={() => send(1)} disabled={locked}>
          <span className="action-key">B</span>
          <RotateCcw size={15} />
          <span>Làm lại môn này</span>
        </button>
      </div>
    </div>
  )
}

export default function LessonCoach({ lesson, firmware, profile, onButton, voice }) {
  const [locked, setLocked] = useState(false)
  const lockTimer = useRef(null)

  useEffect(() => {
    window.clearTimeout(lockTimer.current)
    setLocked(false)
    return () => window.clearTimeout(lockTimer.current)
  }, [lesson.phase, lesson.questionId, lesson.questionNumber, lesson.result?.score])

  const send = (index) => {
    if (locked) return
    setLocked(true)
    onButton(index)
    window.clearTimeout(lockTimer.current)
    lockTimer.current = window.setTimeout(() => setLocked(false), 480)
  }

  const subject = lesson.subject !== null ? SUBJECT_INFO[lesson.subject] : null
  const themeKey = subject?.key ?? 'math'
  const style = {
    ...themeVars(themeKey),
    '--subj-soft': subject?.soft ?? '#D9F4EE',
  }

  const headerByPhase = {
    boot: firmware.source !== 'builtin' ? 'Đang chạy firmware tùy chỉnh' : 'Đang khởi động Robo',
    menu: 'Hôm nay mình học gì nhỉ?',
    ask: 'Bạn chọn đáp án nào?',
    hint: 'Gợi ý của Robo',
    feedback: lesson.answer?.ok ? 'Chính xác! Robo vui quá' : 'Chưa đúng, mình cùng xem nhé',
    result: 'Hoàn thành bài học',
  }

  let eyebrow = 'Gia sư RoboGia'
  if (lesson.phase === 'boot') eyebrow = 'Gia sư RoboGia · Khởi động'
  else if (lesson.phase === 'menu') eyebrow = 'Gia sư RoboGia · Sẵn sàng'
  else if (lesson.phase === 'result') eyebrow = `${subject?.name ?? 'Môn học'} · Tổng kết lượt học`
  else if (subject) {
    const suffix =
      lesson.phase === 'ask'
        ? `Câu ${lesson.questionNumber}/${lesson.totalQuestions}`
        : lesson.phase === 'hint'
          ? 'Gợi ý'
          : 'Phản hồi'
    eyebrow = `${subject.name} · ${suffix}`
  }

  const showScore = ['ask', 'hint', 'feedback', 'result'].includes(lesson.phase)
  const dotPhase = ['ask', 'hint', 'feedback'].includes(lesson.phase)
  const currentNumber = lesson.phase === 'feedback' ? lesson.answer?.number ?? lesson.questionNumber : lesson.questionNumber
  const doneCount = lesson.phase === 'feedback' ? currentNumber : Math.max(0, currentNumber - 1)

  return (
    <section className="coach" style={style} aria-label="Bảng bài học đọc được từ vi điều khiển">
      <header className="coach-head">
        <div className="coach-title">
          <span className="eyebrow">
            <span className="eyebrow-dot" />
            {eyebrow}
          </span>
          <h2>{headerByPhase[lesson.phase] ?? 'RoboGia'}</h2>
        </div>
        {showScore && (
          <span className="score-pill" title="Điểm hiện tại do firmware tính">
            <Zap size={15} fill="currentColor" /> {lesson.phase === 'result' ? lesson.result?.score ?? 0 : lesson.score} điểm
          </span>
        )}
        {lesson.phase === 'menu' && (
          <span className="score-pill ghost">
            <Database size={15} /> {profile?.sessions ?? 0} lượt học
          </span>
        )}
      </header>

      {dotPhase && (
        <div className="quiz-progress" aria-label={`Câu ${currentNumber} trên ${lesson.totalQuestions}`}>
          <div className="q-dots" aria-hidden="true">
            {Array.from({ length: lesson.totalQuestions }).map((_, index) => (
              <span
                key={index}
                className={`q-dot ${index < doneCount ? 'done' : ''} ${
                  index === currentNumber - 1 ? 'current' : ''
                }`}
              />
            ))}
          </div>
          <span className="q-progress-label">
            Câu {currentNumber}/{lesson.totalQuestions}
          </span>
        </div>
      )}

      <div className="coach-body">
        {lesson.phase === 'boot' && <BootView lesson={lesson} firmware={firmware} />}
        {lesson.phase === 'menu' && <MenuView profile={profile} locked={locked} send={send} />}
        {lesson.phase === 'ask' && <AskView lesson={lesson} locked={locked} send={send} voice={voice} />}
        {lesson.phase === 'hint' && <HintView lesson={lesson} locked={locked} send={send} />}
        {lesson.phase === 'feedback' && <FeedbackView lesson={lesson} locked={locked} send={send} />}
        {lesson.phase === 'result' && <ResultView lesson={lesson} locked={locked} send={send} />}
      </div>
    </section>
  )
}
