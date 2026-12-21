import { useCallback, useEffect, useRef, useState } from 'react'
import {
  Check,
  CircleAlert,
  Download,
  Info,
  Mic,
  Play,
  Square,
  Trash2,
  Upload,
  X,
} from 'lucide-react'
import { QUESTION_BANK, SUBJECT_INFO } from '../data/questionBank.js'
import { probeAudioDuration } from '../lib/useVoiceLibrary.js'

const MAX_RECORD_MS = 30000
const AUDIO_FILE_RE = /\.(mp3|wav|m4a|ogg|webm|aac|flac|opus)$/i
const MIME_CANDIDATES = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4', 'audio/ogg;codecs=opus']

const TRACKS = QUESTION_BANK.map((question, index) => ({
  track: index + 1,
  question,
  subject: question.subject,
}))
const GROUPS = SUBJECT_INFO.map((subject) => ({
  subject,
  rows: TRACKS.filter((item) => item.subject === subject.index),
}))

const pad2 = (value) => String(value).padStart(2, '0')

function formatMs(ms) {
  const safe = Math.max(0, Math.round(ms || 0))
  const tenths = Math.floor(safe / 100)
  const minutes = Math.floor(tenths / 600)
  const seconds = (tenths % 600) / 10
  return `${minutes}:${seconds.toFixed(1).padStart(4, '0')}`
}

function clipExtension(clip) {
  const fromName = clip?.sourceName?.includes('.') ? clip.sourceName.split('.').pop().toLowerCase() : ''
  if (/^[a-z0-9]{2,5}$/.test(fromName)) return fromName
  const mime = clip?.mime || ''
  if (mime.includes('webm')) return 'webm'
  if (mime.includes('ogg')) return 'ogg'
  if (mime.includes('mp4') || mime.includes('m4a')) return 'm4a'
  if (mime.includes('mpeg') || mime.includes('mp3')) return 'mp3'
  if (mime.includes('wav')) return 'wav'
  return 'webm'
}

function micErrorMessage(error) {
  switch (error?.name) {
    case 'NotAllowedError':
    case 'SecurityError':
      return 'Quyền truy cập micro bị từ chối. Hãy bấm biểu tượng ổ khóa cạnh thanh địa chỉ, cho phép Micro rồi thử lại — hoặc dùng nút tải tệp âm thanh có sẵn ở mỗi câu.'
    case 'NotFoundError':
    case 'DevicesNotFoundError':
      return 'Không tìm thấy micro trên máy này. Bạn vẫn có thể dùng nút tải tệp (mũi tên lên) ở từng câu để đưa bản ghi có sẵn vào.'
    case 'NotReadableError':
    case 'TrackStartError':
      return 'Micro đang bị ứng dụng khác sử dụng. Hãy đóng ứng dụng đó rồi thử lại.'
    default:
      return `Không thu được âm thanh từ micro${error?.message ? ` (${error.message})` : ''}. Hãy thử lại hoặc tải tệp âm thanh có sẵn.`
  }
}

export default function VoiceStudio({ open, onClose, library, voice, snapshot }) {
  const [recordingTrack, setRecordingTrack] = useState(null)
  const [elapsedMs, setElapsedMs] = useState(0)
  const [starting, setStarting] = useState(false)
  const [message, setMessage] = useState(null)

  const mediaRef = useRef(null)
  const streamRef = useRef(null)
  const chunksRef = useRef([])
  const startedAtRef = useRef(0)
  const saveRef = useRef(true)
  const tickRef = useRef(0)
  const uploadTrackRef = useRef(null)
  const fileInputRef = useRef(null)
  const openRef = useRef(open)
  openRef.current = open

  const releaseStream = useCallback(() => {
    window.clearInterval(tickRef.current)
    const stream = streamRef.current
    if (stream) stream.getTracks().forEach((track) => track.stop())
    streamRef.current = null
    mediaRef.current = null
  }, [])

  const abortRecording = useCallback(() => {
    window.clearInterval(tickRef.current)
    const recorder = mediaRef.current
    if (recorder && recorder.state !== 'inactive') {
      saveRef.current = false
      try {
        recorder.stop()
      } catch {
        // recorder already stopping
      }
    }
    const stream = streamRef.current
    if (stream) stream.getTracks().forEach((track) => track.stop())
    streamRef.current = null
    mediaRef.current = null
    setStarting(false)
    setRecordingTrack(null)
    setElapsedMs(0)
  }, [])

  const abortRef = useRef(abortRecording)
  abortRef.current = abortRecording

  const handleClose = useCallback(() => {
    abortRecording()
    voice?.stopPlayback?.()
    setMessage(null)
    onClose()
  }, [abortRecording, voice, onClose])

  const closeRef = useRef(handleClose)
  closeRef.current = handleClose

  useEffect(() => {
    if (!open) {
      abortRef.current?.()
      return undefined
    }
    const onKey = (event) => {
      if (event.key === 'Escape') closeRef.current?.()
    }
    window.addEventListener('keydown', onKey)
    return () => window.removeEventListener('keydown', onKey)
  }, [open])

  useEffect(() => {
    if (open) setMessage(null)
  }, [open])

  useEffect(
    () => () => {
      abortRef.current?.()
    },
    [],
  )

  const startRecording = async (track) => {
    if (starting || recordingTrack !== null) return
    voice?.stopPlayback?.()
    if (!navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === 'undefined') {
      setMessage({
        tone: 'bad',
        text: 'Trình duyệt này không hỗ trợ thu âm micro. Bạn vẫn có thể dùng nút tải tệp (mũi tên lên) ở từng câu để đưa bản ghi có sẵn vào.',
      })
      return
    }
    setMessage(null)
    setStarting(true)
    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true })
      if (!openRef.current) {
        stream.getTracks().forEach((entry) => entry.stop())
        return
      }
      let mimeType = ''
      if (typeof MediaRecorder.isTypeSupported === 'function') {
        mimeType = MIME_CANDIDATES.find((type) => MediaRecorder.isTypeSupported(type)) || ''
      }
      const recorder = mimeType ? new MediaRecorder(stream, { mimeType }) : new MediaRecorder(stream)
      streamRef.current = stream
      mediaRef.current = recorder
      chunksRef.current = []
      startedAtRef.current = performance.now()
      saveRef.current = true

      recorder.ondataavailable = (event) => {
        if (event.data && event.data.size > 0) chunksRef.current.push(event.data)
      }
      recorder.onstop = async () => {
        window.clearInterval(tickRef.current)
        const chunks = chunksRef.current
        chunksRef.current = []
        const durationMs = Math.min(MAX_RECORD_MS + 500, performance.now() - startedAtRef.current)
        const blob = new Blob(chunks, { type: recorder.mimeType || mimeType || 'audio/webm' })
        const shouldSave = saveRef.current
        const activeStream = streamRef.current
        if (activeStream) activeStream.getTracks().forEach((entry) => entry.stop())
        streamRef.current = null
        mediaRef.current = null
        setRecordingTrack(null)
        setElapsedMs(0)
        if (!shouldSave) return
        if (!blob.size) {
          setMessage({ tone: 'bad', text: `Bản ghi câu #${pad2(track)} rỗng — chưa nhận được âm thanh từ micro. Hãy thử lại.` })
          return
        }
        const saved = await library.putClip(track, {
          blob,
          mime: blob.type,
          durationMs,
          sourceName: 'micro',
        })
        setMessage({
          tone: 'ok',
          text: `Đã lưu bản ghi ${formatMs(durationMs)} cho câu #${pad2(track)} (DFPlayer track ${pad2(track)}).${
            saved?.persisted === false ? ' Bản ghi chỉ tồn tại trong phiên này vì trình duyệt chặn lưu trữ.' : ''
          }`,
        })
      }

      recorder.start()
      setRecordingTrack(track)
      setElapsedMs(0)
      window.clearInterval(tickRef.current)
      tickRef.current = window.setInterval(() => {
        const elapsed = performance.now() - startedAtRef.current
        setElapsedMs(elapsed)
        if (elapsed >= MAX_RECORD_MS && mediaRef.current && mediaRef.current.state !== 'inactive') {
          saveRef.current = true
          mediaRef.current.stop()
        }
      }, 100)
    } catch (error) {
      releaseStream()
      setMessage({ tone: 'bad', text: micErrorMessage(error) })
    } finally {
      setStarting(false)
    }
  }

  const stopRecording = () => {
    const recorder = mediaRef.current
    if (recorder && recorder.state !== 'inactive') {
      saveRef.current = true
      recorder.stop()
    }
  }

  const chooseUpload = (track) => {
    uploadTrackRef.current = track
    fileInputRef.current?.click()
  }

  const handleFile = async (event) => {
    const file = event.target.files?.[0]
    event.target.value = ''
    const track = uploadTrackRef.current
    uploadTrackRef.current = null
    if (!file || !track) return
    const looksAudio = (file.type || '').startsWith('audio/') || AUDIO_FILE_RE.test(file.name)
    if (!looksAudio) {
      setMessage({ tone: 'bad', text: `Tệp "${file.name}" không phải tệp âm thanh. Hãy chọn mp3, wav, m4a, ogg hoặc webm.` })
      return
    }
    if (file.size > 12 * 1024 * 1024) {
      setMessage({ tone: 'bad', text: `Tệp "${file.name}" quá lớn (tối đa 12 MB cho mỗi câu).` })
      return
    }
    voice?.stopPlayback?.()
    const durationMs = await probeAudioDuration(file)
    const saved = await library.putClip(track, {
      blob: file,
      mime: file.type || 'audio/mpeg',
      durationMs,
      sourceName: file.name,
    })
    setMessage({
      tone: 'ok',
      text: `Đã lưu "${file.name}" cho câu #${pad2(track)} (DFPlayer track ${pad2(track)}).${
        saved?.persisted === false ? ' Tệp chỉ tồn tại trong phiên này vì trình duyệt chặn lưu trữ.' : ''
      }`,
    })
  }

  const downloadClip = (track, clip) => {
    const link = document.createElement('a')
    link.href = clip.url
    link.download = `robogia-track-${pad2(track)}.${clipExtension(clip)}`
    document.body.appendChild(link)
    link.click()
    link.remove()
    setMessage({
      tone: 'ok',
      text: `Đang tải ${link.download}. Trên phần cứng thật, chuyển tệp sang MP3 và đặt tên ${pad2(track).padStart(4, '0')}.mp3 trên thẻ nhớ DFPlayer Mini.`,
    })
  }

  const handleDelete = async (track) => {
    if (voice?.playback?.track === track) voice.stopPlayback?.()
    await library.removeClip(track)
    setMessage({ tone: 'ok', text: `Đã xóa bản ghi của câu #${pad2(track)}.` })
  }

  if (!open) return null

  const voiceState = snapshot?.voice ?? { playing: false, track: 0, volume: 0 }
  const playingTrack = voice?.playback?.kind === 'clip' ? voice.playback.track : 0
  const recordedCount = TRACKS.filter((item) => library.clips[item.track]).length

  return (
    <div
      className="modal-backdrop"
      onMouseDown={(event) => {
        if (event.target === event.currentTarget) handleClose()
      }}
    >
      <div className="voice-modal" role="dialog" aria-modal="true" aria-label="Phòng thu ghi âm đề bài">
        <header className="modal-head">
          <div>
            <span className="eyebrow">
              <span className="eyebrow-dot" /> Phòng thu Robo · DFPlayer Mini · D12 · Track 01–{pad2(TRACKS.length)}
            </span>
            <h2>Ghi âm giọng đọc đề bài</h2>
            <p>
              Thu giọng của bạn cho từng câu hỏi (tối đa 30 giây/câu). Khi firmware gửi lệnh DFPlayer phát track{' '}
              <b>câu + 1</b>, bản ghi tương ứng sẽ được phát trên loa của Robo. Câu chưa ghi âm được đọc bằng giọng máy
              (TTS) để bạn vẫn nghe được khi chưa có micro.
            </p>
          </div>
          <button type="button" className="modal-close" onClick={handleClose} aria-label="Đóng phòng thu ghi âm">
            <X size={20} />
          </button>
        </header>

        <div className="voice-guide">
          <span className="voice-guide-step">
            <b>1</b> Ghi âm hoặc tải tệp cho từng câu
          </span>
          <span className="voice-guide-step">
            <b>2</b> Firmware phát lệnh DFPlayer qua D12 (9600 baud)
          </span>
          <span className="voice-guide-step">
            <b>3</b> Robo tự phát bản ghi khi vào câu hỏi
          </span>
          <span className={`voice-dfplayer ${voiceState.playing ? 'is-playing' : ''}`}>
            <span className="chip-led" /> DFPlayer D12:{' '}
            {voiceState.playing ? `TRACK ${pad2(voiceState.track)}` : 'CHỜ LỆNH'}
          </span>
        </div>

        <input
          ref={fileInputRef}
          type="file"
          accept="audio/*,.mp3,.wav,.m4a,.ogg,.webm,.aac,.flac,.opus"
          className="sr-only"
          onChange={handleFile}
          aria-label="Chọn tệp âm thanh cho câu hỏi"
          tabIndex={-1}
        />

        {message && (
          <div className={`modal-upload-state ${message.tone}`} role="status">
            {message.tone === 'ok' ? <Check size={15} /> : <CircleAlert size={15} />} {message.text}
          </div>
        )}

        {recordingTrack !== null && (
          <div className="voice-rec-bar" role="status" aria-live="polite">
            <span className="voice-rec-dot" aria-hidden="true" />
            <span className="voice-rec-label">
              Đang ghi âm track <b>{pad2(recordingTrack)}</b> — câu {recordingTrack}/{TRACKS.length}
            </span>
            <span className="voice-rec-wave" aria-hidden="true">
              {Array.from({ length: 20 }).map((_, index) => (
                <i key={index} style={{ animationDelay: `${(index % 7) * 0.09}s` }} />
              ))}
            </span>
            <span className="voice-rec-time">
              {formatMs(elapsedMs)} / 0:30.0
            </span>
            <button type="button" className="mini-btn primary" onClick={stopRecording}>
              <Square size={12} fill="currentColor" /> Dừng &amp; lưu
            </button>
          </div>
        )}

        <div className="voice-summary">
          <span>
            <Mic size={13} /> <b>{recordedCount}</b>/{TRACKS.length} câu đã có bản ghi
          </span>
          <span>
            <Info size={13} /> Bản ghi lưu trong IndexedDB của trình duyệt này
          </span>
          <span className="voice-summary-hint">
            Không có micro? Bấm nút <Upload size={12} /> ở mỗi câu để tải tệp âm thanh có sẵn.
          </span>
        </div>

        <div className="voice-list">
          {GROUPS.map(({ subject, rows }) => {
            const recorded = rows.filter((item) => library.clips[item.track]).length
            return (
              <section className="voice-group" key={subject.key}>
                <header className="voice-group-head">
                  <span className="voice-group-dot" style={{ background: subject.color }} />
                  <h3>{subject.name}</h3>
                  <small>
                    {recorded}/{rows.length} bản ghi
                  </small>
                </header>
                {rows.map(({ track, question }) => {
                  const clip = library.clips[track]
                  const isRecording = recordingTrack === track
                  const isPlaying = playingTrack === track
                  const busyOther = recordingTrack !== null && !isRecording
                  return (
                    <div
                      key={track}
                      className={`voice-row ${clip ? 'has-clip' : ''} ${isRecording ? 'is-recording' : ''}`}
                    >
                      <span className="voice-track" title={`DFPlayer track ${pad2(track)} = câu hỏi bank index ${track - 1}`}>
                        #{pad2(track)}
                      </span>
                      <div className="voice-row-copy">
                        <strong>{question.prompt}</strong>
                        <small>
                          Mức {question.level} ·{' '}
                          {clip
                            ? `Đã ghi ${formatMs(clip.durationMs)} · ${
                                clip.sourceName === 'micro' ? 'thu từ micro' : clip.sourceName || 'tệp tải lên'
                              }${clip.updatedAt ? ` · ${new Date(clip.updatedAt).toLocaleString('vi-VN')}` : ''}`
                            : 'Chưa có bản ghi — Robo sẽ đọc đề bằng giọng máy (TTS)'}
                        </small>
                      </div>
                      <div className="voice-row-actions">
                        <button
                          type="button"
                          className="mini-btn"
                          onClick={() => (isPlaying ? voice.stopPlayback() : voice.playClip(track))}
                          disabled={!clip || busyOther}
                          aria-label={isPlaying ? `Dừng phát bản ghi câu ${track}` : `Nghe thử bản ghi câu ${track}`}
                          title={clip ? 'Nghe thử bản ghi' : 'Chưa có bản ghi để nghe'}
                        >
                          {isPlaying ? <Square size={12} fill="currentColor" /> : <Play size={12} fill="currentColor" />}
                          <span>{isPlaying ? 'Dừng' : 'Nghe'}</span>
                        </button>
                        <button
                          type="button"
                          className={`mini-btn ${isRecording ? 'danger' : 'primary'}`}
                          onClick={() => (isRecording ? stopRecording() : startRecording(track))}
                          disabled={starting || busyOther}
                          aria-label={isRecording ? `Dừng và lưu bản ghi câu ${track}` : `Ghi âm câu ${track}`}
                        >
                          {isRecording ? <Square size={12} fill="currentColor" /> : <Mic size={13} />}
                          <span>{isRecording ? 'Dừng' : 'Ghi âm'}</span>
                        </button>
                        <button
                          type="button"
                          className="mini-btn icon-only"
                          onClick={() => chooseUpload(track)}
                          disabled={recordingTrack !== null}
                          aria-label={`Tải tệp âm thanh cho câu ${track}`}
                          title="Tải tệp âm thanh có sẵn (mp3, wav, m4a, webm…)"
                        >
                          <Upload size={13} />
                        </button>
                        {clip && (
                          <button
                            type="button"
                            className="mini-btn icon-only"
                            onClick={() => downloadClip(track, clip)}
                            aria-label={`Tải xuống bản ghi câu ${track}`}
                            title="Tải xuống bản ghi để đưa vào thẻ nhớ DFPlayer"
                          >
                            <Download size={13} />
                          </button>
                        )}
                        {clip && (
                          <button
                            type="button"
                            className="mini-btn danger icon-only"
                            onClick={() => handleDelete(track)}
                            disabled={recordingTrack !== null}
                            aria-label={`Xóa bản ghi câu ${track}`}
                            title="Xóa bản ghi"
                          >
                            <Trash2 size={13} />
                          </button>
                        )}
                      </div>
                    </div>
                  )
                })}
              </section>
            )
          })}
        </div>

        <footer className="modal-foot">
          <span>
            <Info size={14} /> Trên phần cứng thật: chép bản ghi (chuyển sang MP3) vào thẻ nhớ DFPlayer Mini, đặt tên{' '}
            <code>0001.mp3</code> … <code>{String(TRACKS.length).padStart(4, '0')}.mp3</code>; track N = câu hỏi bank index N − 1.
          </span>
          <button type="button" className="mini-btn" onClick={handleClose}>
            Đóng
          </button>
        </footer>
      </div>
    </div>
  )
}
