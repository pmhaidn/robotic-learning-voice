import { useCallback, useEffect, useRef, useState } from 'react'
import {
  Focus,
  RefreshCw,
} from 'lucide-react'
import AdaptiveLearningWeb from './AdaptiveLearningWeb'

const DEFAULT_EMBED_URL = 'companion-web.html'
const EMBED_STORAGE_KEY = 'autismbot.embed.url.v1'

function resolveEmbedUrl(value) {
  const raw = String(value ?? '').trim()
  if (!raw) return DEFAULT_EMBED_URL
  try {
    const parsed = new URL(raw, window.location.href)
    if (parsed.protocol !== 'http:' && parsed.protocol !== 'https:') return null
    return parsed.href
  } catch {
    return null
  }
}

function readStoredEmbedUrl() {
  try {
    const saved = window.localStorage.getItem(EMBED_STORAGE_KEY)
    return saved ? resolveEmbedUrl(saved) || DEFAULT_EMBED_URL : DEFAULT_EMBED_URL
  } catch {
    return DEFAULT_EMBED_URL
  }
}

// ------------------------------------------------------- embedded web page

function EmbedPanel({ onScanRequest, pipeline, onOpenKiosk }) {
  const [mode, setMode] = useState('adapt') // 'adapt' (built-in Toán Thích Ứng) | 'iframe'
  const [url, setUrl] = useState(readStoredEmbedUrl)
  const [draft, setDraft] = useState('')
  const [editing, setEditing] = useState(false)
  const [formError, setFormError] = useState('')
  const [frameKey, setFrameKey] = useState(0)
  const [lastCommand, setLastCommand] = useState('')
  const iframeRef = useRef(null)

  const applyUrl = (value) => {
    const resolved = resolveEmbedUrl(value)
    if (!resolved) {
      setFormError('Địa chỉ không hợp lệ — chỉ hỗ trợ URL http(s) hoặc đường dẫn tương đối như companion-web.html.')
      return
    }
    setUrl(resolved)
    setMode('iframe')
    setEditing(false)
    setFormError('')
    setFrameKey((key) => key + 1)
    setLastCommand('')
    try {
      window.localStorage.setItem(EMBED_STORAGE_KEY, resolved)
    } catch {
      // storage can be blocked; the embedded URL still works for this session
    }
  }

  useEffect(() => {
    const onMessage = (event) => {
      const frame = iframeRef.current
      if (!frame || event.source !== frame.contentWindow) return
      const data = event.data
      if (!data || data.source !== 'autismbot-companion' || data.type !== 'command') return
      setLastCommand(String(data.raw || data.command || ''))
      if (data.command === 'scan') onScanRequest?.()
    }
    window.addEventListener('message', onMessage)
    return () => window.removeEventListener('message', onMessage)
  }, [onScanRequest])

  const openForm = () => {
    setDraft(url)
    setFormError('')
    setEditing((value) => !value)
  }

  return (
    <section className="ab-panel ab-embed" aria-label="Trang web học tập nhúng">
      <div className="ab-embed-frame">
        {mode === 'adapt' ? (
          <AdaptiveLearningWeb pipeline={pipeline} compact onToggleKiosk={onOpenKiosk} />
        ) : (
          <iframe
            key={frameKey}
            ref={iframeRef}
            src={url}
            className="ab-iframe"
            title="Trang web học tập nhúng"
            allow="microphone; camera; autoplay; clipboard-read; clipboard-write"
          />
        )}

        {editing && (
          <form
            className="ab-embed-form"
            onSubmit={(event) => {
              event.preventDefault()
              applyUrl(draft)
            }}
          >
            <label htmlFor="ab-embed-url">Địa chỉ trang web nhúng (URL)</label>
            <input
              id="ab-embed-url"
              value={draft}
              onChange={(event) => setDraft(event.target.value)}
              placeholder="https://... hoặc companion-web.html"
              spellCheck={false}
              autoFocus
            />
            {formError && (
              <p className="ab-embed-error" role="alert">
                {formError}
              </p>
            )}
            <p className="ab-embed-note">
              Mặc định dùng Web Toán Thích Ứng tích hợp. Hoặc nhập URL trang ngoài (nhấn nút mở tab mới nếu trang chặn iframe).
            </p>
            <div className="ab-embed-form-actions">
              <button type="submit" className="ab-btn-primary">
                Áp dụng
              </button>
              <button
                type="button"
                className="ab-btn-outline"
                onClick={() => {
                  setMode('adapt')
                  setEditing(false)
                }}
              >
                Toán Thích Ứng
              </button>
              <button type="button" className="ab-btn-clear" onClick={() => setEditing(false)}>
                Đóng
              </button>
            </div>
          </form>
        )}
      </div>

      <p className="ab-embed-foot" title={url}>
        {lastCommand
          ? `Nhận lệnh từ web nhúng: “${lastCommand}”`
          : mode === 'adapt'
            ? 'Toán Thích Ứng · điều khiển giọng nói + cảm ứng'
            : 'iframe · micro + cảm ứng · gửi lệnh tới robot'}
      </p>
    </section>
  )
}

// --------------------------------------------------- 1-line focus strip + real webcam tracker + speaker alert

function FocusStrip({ scanToken, pipeline }) {
  const [percent, setPercent] = useState(78)
  const [scanning, setScanning] = useState(false)
  const [alerting, setAlerting] = useState(false)
  const [camActive, setCamActive] = useState(false)
  const [camLabel, setCamLabel] = useState('Mô phỏng')
  const lastAlertAtRef = useRef(0)
  const videoRef = useRef(null)
  const canvasRef = useRef(null)
  const streamRef = useRef(null)
  const prevLumaRef = useRef(null)
  const absentCountRef = useRef(0)

  const triggerDistractionAlert = useCallback(() => {
    setAlerting(true)
    const now = Date.now()
    if (now - lastAlertAtRef.current > 12000) {
      lastAlertAtRef.current = now
      try {
        const prev = JSON.parse(window.localStorage.getItem('robotic.focus.stats.v1') || '{"samples":0,"sum":0,"alerts":0,"avg":78}')
        prev.alerts = (prev.alerts || 0) + 1
        window.localStorage.setItem('robotic.focus.stats.v1', JSON.stringify(prev))
      } catch {
        // ignore
      }
      pipeline?.setExpression('encouraging')
      pipeline?.speak('Bạn ơi, hãy tập trung vào bài học nhé!')
    }
    window.setTimeout(() => setAlerting(false), 3500)
  }, [pipeline])

  const stopCamera = useCallback(() => {
    if (streamRef.current) {
      streamRef.current.getTracks().forEach((t) => t.stop())
      streamRef.current = null
    }
    if (videoRef.current) videoRef.current.srcObject = null
    setCamActive(false)
    setCamLabel('Mô phỏng')
    absentCountRef.current = 0
  }, [])

  const toggleCamera = useCallback(async () => {
    if (camActive) {
      stopCamera()
      return
    }
    if (!navigator.mediaDevices?.getUserMedia) {
      setCamLabel('Không hỗ trợ cam')
      return
    }
    try {
      const stream = await navigator.mediaDevices.getUserMedia({ video: { width: 320, height: 240 }, audio: false })
      streamRef.current = stream
      if (videoRef.current) {
        videoRef.current.srcObject = stream
        await videoRef.current.play().catch(() => {})
      }
      setCamActive(true)
      setCamLabel('Webcam AI')
    } catch {
      setCamLabel('Từ chối cam')
      setCamActive(false)
    }
  }, [camActive, stopCamera])

  useEffect(() => () => stopCamera(), [stopCamera])

  // Real webcam face-presence tracking (FaceDetector API when available, else frame presence/luma heuristic)
  useEffect(() => {
    if (!camActive) return undefined
    let detector = null
    if (typeof window !== 'undefined' && 'FaceDetector' in window) {
      try {
        detector = new window.FaceDetector({ fastMode: true, maxDetectedFaces: 1 })
      } catch {
        detector = null
      }
    }

    const id = window.setInterval(async () => {
      const video = videoRef.current
      if (!video || video.readyState < 2) return
      let detected = true
      let score = 82

      if (detector) {
        try {
          const faces = await detector.detect(video)
          detected = faces.length > 0
          score = detected ? 88 : 28
        } catch {
          detected = true
        }
      } else if (canvasRef.current) {
        const ctx = canvasRef.current.getContext('2d')
        if (ctx) {
          ctx.drawImage(video, 0, 0, 64, 48)
          const img = ctx.getImageData(16, 8, 32, 32).data
          let lumaSum = 0
          for (let i = 0; i < img.length; i += 4) {
            lumaSum += img[i] * 0.299 + img[i + 1] * 0.587 + img[i + 2] * 0.114
          }
          const avgLuma = lumaSum / (img.length / 4)
          const diff = prevLumaRef.current !== null ? Math.abs(avgLuma - prevLumaRef.current) : 0
          prevLumaRef.current = avgLuma
          // Very dark frame (lens covered / left seat) or sudden huge shift -> lower attention
          if (avgLuma < 22) {
            detected = false
            score = 26
          } else if (diff > 28) {
            score = 52
          } else {
            score = 84
          }
        }
      }

      if (!detected) {
        absentCountRef.current += 1
        setPercent(score)
        if (absentCountRef.current >= 2) triggerDistractionAlert()
      } else {
        absentCountRef.current = 0
        setPercent((prev) => Math.round(prev * 0.4 + score * 0.6))
      }
    }, 1500)
    return () => window.clearInterval(id)
  }, [camActive, triggerDistractionAlert])

  // Gentle simulated drift when webcam is off
  useEffect(() => {
    if (camActive) return undefined
    const id = window.setInterval(() => {
      setPercent((prev) => {
        const delta = (Math.random() - 0.45) * 6
        const next = Math.round(Math.min(92, Math.max(46, prev + delta)))
        return next
      })
    }, 3000)
    return () => window.clearInterval(id)
  }, [camActive])

  const runScan = useCallback(() => {
    setScanning(true)
    window.setTimeout(() => {
      const next = Math.round(68 + Math.random() * 24)
      setPercent(next)
      setScanning(false)
    }, 700)
  }, [])

  useEffect(() => {
    if (scanToken > 0) runScan()
  }, [scanToken, runScan])

  const statusText = percent >= 70 ? 'Tốt' : percent >= 45 ? 'Trung bình' : 'Mất tập trung!'
  const toneClass = percent >= 70 ? 'is-good' : percent >= 45 ? 'is-mid' : 'is-low'

  return (
    <div className={`ab-focus-strip ${toneClass} ${alerting ? 'is-alerting' : ''}`} role="status">
      <video ref={videoRef} muted playsInline style={{ display: 'none' }} />
      <canvas ref={canvasRef} width={64} height={48} style={{ display: 'none' }} />
      <div className="ab-focus-strip-left">
        <Focus size={12} />
        <span>
          Tập trung: <strong>{percent}%</strong> ({statusText}) · <em>{camLabel}</em>
        </span>
        <div className="ab-focus-mini-bar" aria-hidden="true">
          <span style={{ width: `${percent}%` }} />
        </div>
      </div>
      <div className="ab-focus-strip-actions">
        <button type="button" className={camActive ? 'is-on' : ''} onClick={toggleCamera} title="Bật/tắt đo tập trung bằng Webcam thật">
          {camActive ? 'Tắt Cam' : 'Webcam'}
        </button>
        <button type="button" onClick={runScan} title="Quét lại độ tập trung">
          <RefreshCw size={10} className={scanning ? 'ab-spin' : ''} /> {scanning ? 'Đang quét' : 'Quét'}
        </button>
      </div>
    </div>
  )
}

// ------------------------------------------------------------------ screen

export default function AutismScreen({ pipeline, onOpenKiosk }) {
  const [scanToken, setScanToken] = useState(0)
  const requestScan = useCallback(() => setScanToken((value) => value + 1), [])

  return (
    <div className="ab-screen" role="group" aria-label="Giao diện màn hình cảm ứng của Autism Bot">
      <div className="ab-app ab-app-full">
        <FocusStrip scanToken={scanToken} pipeline={pipeline} />
        <EmbedPanel onScanRequest={requestScan} pipeline={pipeline} onOpenKiosk={onOpenKiosk} />
      </div>
    </div>
  )
}
