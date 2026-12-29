import { useCallback, useEffect, useRef, useState } from 'react'
import { parseVoiceCommandLocal } from './voiceTools'

// Robot pipeline states required by spec:
// idle -> listening -> thinking -> acting -> speaking -> idle
export const ROBOT_STATES = {
  idle: { key: 'idle', label: 'Chờ lệnh', color: '#64748b' },
  listening: { key: 'listening', label: 'Đang nghe', color: '#0ea5e9' },
  thinking: { key: 'thinking', label: 'Đang suy nghĩ', color: '#f59e0b' },
  acting: { key: 'acting', label: 'Đang thao tác', color: '#10b981' },
  speaking: { key: 'speaking', label: 'Đang nói', color: '#8b5cf6' },
}

export function useVoicePipeline({ getContext, onExecuteToolCalls }) {
  const [robotState, setRobotState] = useState('idle')
  const [expression, setExpression] = useState('happy')
  const [micLevel, setMicLevel] = useState(0)
  const [liveTranscript, setLiveTranscript] = useState('')
  const [lastReply, setLastReply] = useState('Xin chào! Mình là Robot gia sư thông minh. Hãy bấm Micro hoặc nói lệnh để bắt đầu.')
  const [wakeWordOn, setWakeWordOn] = useState(false)
  const [vadEnabled, setVadEnabled] = useState(true)
  const [soundEnabled, setSoundEnabled] = useState(true)
  const [apiKey, setApiKey] = useState(() => {
    try {
      return window.localStorage.getItem('robotic.openai.key') || ''
    } catch {
      return ''
    }
  })
  const [logs, setLogs] = useState([])
  const [sseConnected, setSseConnected] = useState(false)
  const [micError, setMicError] = useState('')

  const recognitionRef = useRef(null)
  const audioCtxRef = useRef(null)
  const micStreamRef = useRef(null)
  const vadTimerRef = useRef(null)
  const speechStartedAtRef = useRef(0)
  const isSpeakingRef = useRef(false)
  const historyRef = useRef([])
  const executeRef = useRef(onExecuteToolCalls)
  const getContextRef = useRef(getContext)

  useEffect(() => {
    if (onExecuteToolCalls) executeRef.current = onExecuteToolCalls
    if (getContext) getContextRef.current = getContext
  }, [onExecuteToolCalls, getContext])

  const _bindCallbacks = useCallback((ctxFn, execFn) => {
    getContextRef.current = ctxFn
    executeRef.current = execFn
  }, [])

  const updateApiKey = useCallback((val) => {
    setApiKey(val)
    try {
      if (val) window.localStorage.setItem('robotic.openai.key', val)
      else window.localStorage.removeItem('robotic.openai.key')
    } catch {
      // ignore storage errors
    }
  }, [])

  const audioPlayerRef = useRef(null)
  const ttsBlobCacheRef = useRef(new Map())
  const wakeLoopActiveRef = useRef(false)

  const prefetchTts = useCallback((text, lang = 'vi-VN') => {
    if (typeof window === 'undefined' || !text) return
    const isEn = lang?.startsWith('en')
    const url = `/api/voice/tts?lang=${isEn ? 'en' : 'vi'}&text=${encodeURIComponent(String(text).slice(0, 400))}`
    if (ttsBlobCacheRef.current.has(url)) return
    fetch(url)
      .then((r) => (r.ok ? r.blob() : null))
      .then((blob) => {
        if (!blob) return
        if (ttsBlobCacheRef.current.size >= 40) {
          const oldest = ttsBlobCacheRef.current.keys().next().value
          const oldObj = ttsBlobCacheRef.current.get(oldest)
          if (oldObj?.startsWith?.('blob:')) URL.revokeObjectURL(oldObj)
          ttsBlobCacheRef.current.delete(oldest)
        }
        ttsBlobCacheRef.current.set(url, URL.createObjectURL(blob))
      })
      .catch(() => {})
  }, [])

  // Pre-warm common feedback phrases on mount for near-instant (<100ms) TTS playback
  useEffect(() => {
    if (typeof window === 'undefined') return
    const warmPhrases = [
      'Chính xác! Giỏi lắm!',
      'Chưa đúng rồi, bạn thử suy nghĩ thêm nhé!',
      'Đã mở gợi ý trên màn hình.',
      'Bạn ơi, hãy tập trung vào bài học nhé!',
      'Mình đang nghe đây!',
    ]
    const t = window.setTimeout(() => {
      warmPhrases.forEach((p, i) => window.setTimeout(() => prefetchTts(p, 'vi-VN'), i * 350))
    }, 1500)
    return () => window.clearTimeout(t)
  }, [prefetchTts])

  const speak = useCallback(
    (text, lang = 'vi-VN') => {
      return new Promise((resolve) => {
        const t0 = performance.now()
        if (!soundEnabled || typeof window === 'undefined' || !text) {
          resolve(Math.round(performance.now() - t0))
          return
        }

        const cleanupAudio = () => {
          if (audioPlayerRef.current) {
            try {
              audioPlayerRef.current.pause()
              audioPlayerRef.current.src = ''
            } catch {
              // ignore
            }
            audioPlayerRef.current = null
          }
          window.speechSynthesis?.cancel()
        }

        let settled = false
        const done = () => {
          if (settled) return
          settled = true
          window.setTimeout(() => {
            isSpeakingRef.current = false
            setRobotState('idle')
            setExpression('happy')
            resolve(Math.round(performance.now() - t0))
          }, 250)
        }

        try {
          cleanupAudio()
          isSpeakingRef.current = true
          if (recognitionRef.current) {
            try {
              recognitionRef.current.abort()
            } catch {
              // ignore
            }
          }
          setRobotState('speaking')
          setExpression('speaking')

          const isEn = lang?.startsWith('en')
          const ttsUrl = `/api/voice/tts?lang=${isEn ? 'en' : 'vi'}&text=${encodeURIComponent(text.slice(0, 600))}`
          const cachedObjUrl = ttsBlobCacheRef.current.get(ttsUrl)

          // Primary: Backend Microsoft Edge Neural TTS (pre-fetched blob cache -> instant playback!)
          const audio = new Audio(cachedObjUrl || ttsUrl)
          audioPlayerRef.current = audio
          audio.onended = done
          audio.onerror = () => {
            if (!('speechSynthesis' in window)) {
              done()
              return
            }
            try {
              const voices = window.speechSynthesis.getVoices()
              const matched = voices.find((v) => v.lang?.toLowerCase().startsWith(isEn ? 'en' : 'vi'))
              const utter = new SpeechSynthesisUtterance(text)
              utter.lang = isEn ? 'en-US' : 'vi-VN'
              utter.rate = isEn ? 0.96 : 1.02
              if (matched) utter.voice = matched
              utter.onend = done
              utter.onerror = done
              window.speechSynthesis.speak(utter)
            } catch {
              done()
            }
          }
          audio.play().catch(() => done())
          window.setTimeout(done, Math.min(20000, Math.max(4000, text.length * 100)))
        } catch {
          isSpeakingRef.current = false
          setRobotState('idle')
          resolve(Math.round(performance.now() - t0))
        }
      })
    },
    [soundEnabled],
  )

  const runPipeline = useCallback(
    async (text, sttMs = 0, source = 'mic') => {
      const clean = String(text || '').trim()
      if (!clean) return

      const tTotal0 = performance.now()
      setRobotState('thinking')
      setExpression('thinking')
      setLiveTranscript(clean)

      const context = getContextRef.current ? getContextRef.current() : {}
      const tLlm0 = performance.now()
      let agentRes = null

      try {
        const resp = await fetch('/api/voice/agent', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            text: clean,
            context,
            history: historyRef.current.slice(-6),
            apiKey: apiKey || undefined,
          }),
        })
        if (resp.ok) {
          agentRes = await resp.json()
        }
      } catch {
        // Static preview fallback when Vite middleware isn't running
      }

      if (!agentRes) {
        agentRes = {
          ...parseVoiceCommandLocal(clean, context),
          mode: 'client-edge-nlu',
          llmMs: Math.round(performance.now() - tLlm0),
        }
      }

      const llmMs = agentRes.llmMs ?? Math.round(performance.now() - tLlm0)
      const ragMs = agentRes.ragMs ?? 0
      const toolCalls = Array.isArray(agentRes.toolCalls) ? agentRes.toolCalls : []

      // Execute Tool Calls on UI
      setRobotState('acting')
      const tUi0 = performance.now()
      const uiResults = executeRef.current ? await executeRef.current(toolCalls, agentRes) : []
      const uiMs = Math.round(performance.now() - tUi0)

      // Update robot expression if tool requested it
      const exprCall = toolCalls.find((tc) => tc.name === 'set_robot_expression')
      if (exprCall?.args?.expression) {
        setExpression(exprCall.args.expression)
      }

      const replyText = agentRes.replyText || 'Đã xử lý.'
      setLastReply(replyText)

      // Save multi-turn conversation memory
      historyRef.current = [
        ...historyRef.current.slice(-6),
        { role: 'user', content: clean },
        { role: 'assistant', content: replyText },
      ]

      // TTS output (echo-safe)
      const ttsMs = await speak(replyText)
      const totalMs = Math.round(performance.now() - tTotal0 + sttMs)

      const entry = {
        id: `${Date.now()}-${Math.random().toString(36).slice(2, 6)}`,
        ts: new Date().toLocaleTimeString('vi-VN'),
        source,
        mode: agentRes.mode || 'local-edge-nlu',
        sttText: clean,
        sttMs,
        ragMs,
        llmMs,
        toolCalls,
        ragSources: Array.isArray(agentRes.ragSources) ? agentRes.ragSources : [],
        uiResults,
        uiMs,
        ttsText: replyText,
        ttsMs,
        totalMs,
        status: agentRes.outOfScope ? 'out_of_scope' : agentRes.validationErrors?.length ? 'warning' : 'ok',
      }
      setLogs((prev) => [entry, ...prev].slice(0, 50))
      return entry
    },
    [apiKey, speak],
  )

  // Real-time SSE subscription for external backend tool_calls
  useEffect(() => {
    if (typeof window === 'undefined' || typeof EventSource === 'undefined') return
    const es = new EventSource('/api/voice/events')
    es.addEventListener('connected', () => {
      setSseConnected(true)
      if (getContextRef.current) {
        fetch('/api/voice/state', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(getContextRef.current()),
        }).catch(() => {})
      }
    })
    es.addEventListener('tool_calls', async (ev) => {
      try {
        const data = JSON.parse(ev.data)
        setSseConnected(true)
        if (data?.source === 'mcp' && executeRef.current) {
          const t0 = performance.now()
          setRobotState('acting')
          const uiResults = data.toolCalls?.length ? await executeRef.current(data.toolCalls, data) : []
          const uiMs = Math.round(performance.now() - t0)
          const exprCall = data.toolCalls?.find((tc) => tc.name === 'set_robot_expression')
          if (exprCall?.args?.expression) setExpression(exprCall.args.expression)
          const speech = data.speakText || data.replyText || ''
          if (speech) setLastReply(speech)
          const ttsMs = speech ? await speak(speech) : 0
          setLogs((prev) =>
            [
              {
                id: `${Date.now()}-mcp`,
                ts: new Date().toLocaleTimeString('vi-VN'),
                source: 'mcp',
                mode: 'mcp-tool-call',
                sttText: '(MCP Client Call)',
                sttMs: 0,
                llmMs: 0,
                toolCalls: data.toolCalls || [],
                uiResults,
                uiMs,
                ttsText: speech,
                ttsMs,
                totalMs: uiMs + ttsMs,
                status: 'ok',
              },
              ...prev,
            ].slice(0, 50),
          )
        }
      } catch {
        // ignore parse errors
      }
    })
    es.onerror = () => setSseConnected(false)
    return () => es.close()
  }, [])

  const stopMicMonitor = useCallback(() => {
    window.clearInterval(vadTimerRef.current)
    vadTimerRef.current = null
    if (micStreamRef.current) {
      micStreamRef.current.getTracks().forEach((t) => t.stop())
      micStreamRef.current = null
    }
    if (audioCtxRef.current) {
      audioCtxRef.current.close().catch(() => {})
      audioCtxRef.current = null
    }
    setMicLevel(0)
  }, [])

  const stopListening = useCallback(() => {
    if (recognitionRef.current) {
      try {
        recognitionRef.current.stop()
      } catch {
        // ignore
      }
    }
    stopMicMonitor()
    if (!isSpeakingRef.current) {
      setRobotState('idle')
      setExpression('happy')
    }
  }, [stopMicMonitor])

  const startListening = useCallback(async () => {
    setMicError('')
    if (isSpeakingRef.current) {
      window.speechSynthesis?.cancel()
      isSpeakingRef.current = false
    }

    const SR = typeof window !== 'undefined' && (window.SpeechRecognition || window.webkitSpeechRecognition)
    if (!SR) {
      setMicError('Trình duyệt không hỗ trợ Web Speech API (khuyên dùng Chrome/Edge). Bạn vẫn có thể nhập lệnh văn bản bên dưới.')
      return
    }

    // Start Web Audio API VAD & level meter with echoCancellation
    try {
      const stream = await navigator.mediaDevices.getUserMedia({
        audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true },
      })
      micStreamRef.current = stream
      const ctx = new (window.AudioContext || window.webkitAudioContext)()
      audioCtxRef.current = ctx
      const src = ctx.createMediaStreamSource(stream)
      const analyser = ctx.createAnalyser()
      analyser.fftSize = 256
      src.connect(analyser)
      const data = new Uint8Array(analyser.frequencyBinCount)

      let lastVoiceAt = Date.now()
      let heardVoice = false
      vadTimerRef.current = window.setInterval(() => {
        analyser.getByteTimeDomainData(data)
        let sum = 0
        for (let i = 0; i < data.length; i++) {
          const v = (data[i] - 128) / 128
          sum += v * v
        }
        const rms = Math.sqrt(sum / data.length)
        const level = Math.min(100, Math.round(rms * 350))
        setMicLevel(level)
        if (level > 12) {
          heardVoice = true
          lastVoiceAt = Date.now()
        } else if (vadEnabled && heardVoice && Date.now() - lastVoiceAt > 1500) {
          // VAD auto-stop after 1.5s of silence
          stopListening()
        }
      }, 90)
    } catch {
      // Mic level meter is optional; SpeechRecognition may still work or report permission error
    }

    const rec = new SR()
    rec.lang = 'vi-VN'
    rec.interimResults = true
    rec.continuous = false
    recognitionRef.current = rec
    speechStartedAtRef.current = performance.now()

    setRobotState('listening')
    setExpression('listening')
    setLiveTranscript('Đang lắng nghe...')

    let finalText = ''
    rec.onresult = (event) => {
      let interim = ''
      for (let i = event.resultIndex; i < event.results.length; i++) {
        const chunk = event.results[i][0]?.transcript || ''
        if (event.results[i].isFinal) finalText += chunk + ' '
        else interim += chunk
      }
      setLiveTranscript((finalText + interim).trim() || 'Đang lắng nghe...')
    }

    rec.onerror = (ev) => {
      stopMicMonitor()
      setRobotState('idle')
      setExpression('happy')
      if (ev.error === 'not-allowed') {
        setMicError('Micro chưa được cấp quyền. Hãy cho phép micro hoặc gõ lệnh trực tiếp.')
      } else if (ev.error !== 'aborted' && ev.error !== 'no-speech') {
        setMicError(`Lỗi nhận diện giọng nói: ${ev.error}`)
      }
    }

    rec.onend = () => {
      stopMicMonitor()
      const sttMs = Math.round(performance.now() - speechStartedAtRef.current)
      const textToRun = finalText.trim()
      if (textToRun) {
        if (!wakeWordOn || /^(?:hey\s+robo|robot\s+ơi|rô\s*bốt\s+ơi|này\s+robot)/i.test(textToRun)) {
          runPipeline(textToRun, sttMs, 'mic')
        } else {
          setRobotState('idle')
          setLiveTranscript(`(Chờ từ khóa "Robot ơi") Nghe được: "${textToRun}"`)
        }
      } else if (!isSpeakingRef.current) {
        setRobotState('idle')
        setExpression('happy')
      }
    }

    try {
      rec.start()
    } catch (err) {
      stopMicMonitor()
      setRobotState('idle')
      setMicError(err?.message || 'Không thể khởi động micro.')
    }
  }, [runPipeline, stopListening, stopMicMonitor, vadEnabled, wakeWordOn])

  const avgLatencies = logs.length
    ? {
        sttMs: Math.round(logs.reduce((s, l) => s + (l.sttMs || 0), 0) / logs.length),
        ragMs: Math.round(logs.reduce((s, l) => s + (l.ragMs || 0), 0) / logs.length),
        llmMs: Math.round(logs.reduce((s, l) => s + (l.llmMs || 0), 0) / logs.length),
        uiMs: Math.round(logs.reduce((s, l) => s + (l.uiMs || 0), 0) / logs.length),
        ttsMs: Math.round(logs.reduce((s, l) => s + (l.ttsMs || 0), 0) / logs.length),
        totalMs: Math.round(logs.reduce((s, l) => s + (l.totalMs || 0), 0) / logs.length),
      }
    : { sttMs: 0, ragMs: 0, llmMs: 0, uiMs: 0, ttsMs: 0, totalMs: 0 }

  const listenOnce = useCallback(
    (onTranscript, lang = 'vi-VN') => {
      setMicError('')
      const SR = typeof window !== 'undefined' && (window.SpeechRecognition || window.webkitSpeechRecognition)
      if (!SR) {
        setMicError('Trình duyệt không hỗ trợ nhận diện giọng nói.')
        return
      }
      if (isSpeakingRef.current) {
        window.speechSynthesis?.cancel()
        if (audioPlayerRef.current) {
          try {
            audioPlayerRef.current.pause()
          } catch {
            // ignore
          }
        }
        isSpeakingRef.current = false
      }
      const rec = new SR()
      rec.lang = lang || 'vi-VN'
      rec.interimResults = false
      rec.continuous = false
      setRobotState('listening')
      setExpression('listening')
      let finalChunk = ''
      rec.onresult = (ev) => {
        for (let i = ev.resultIndex; i < ev.results.length; i++) {
          if (ev.results[i].isFinal) finalChunk += (ev.results[i][0]?.transcript || '') + ' '
        }
      }
      rec.onerror = () => {
        setRobotState('idle')
        setExpression('happy')
      }
      rec.onend = () => {
        setRobotState('idle')
        setExpression('happy')
        const clean = finalChunk.trim()
        if (clean && onTranscript) onTranscript(clean)
      }
      try {
        rec.start()
      } catch {
        setRobotState('idle')
      }
    },
    [],
  )

  // Hands-free Continuous Wake Word loop: auto-restarts listening after processing when wakeWordOn is active
  useEffect(() => {
    wakeLoopActiveRef.current = wakeWordOn
    if (!wakeWordOn || typeof window === 'undefined') return undefined
    const SR = window.SpeechRecognition || window.webkitSpeechRecognition
    if (!SR) return undefined

    let stopped = false
    let loopTimer = null
    const startLoop = () => {
      if (stopped || !wakeLoopActiveRef.current || isSpeakingRef.current) {
        if (!stopped && wakeLoopActiveRef.current) {
          loopTimer = window.setTimeout(startLoop, 600)
        }
        return
      }
      try {
        const rec = new SR()
        rec.lang = 'vi-VN'
        rec.interimResults = false
        rec.continuous = false
        let heard = ''
        rec.onresult = (ev) => {
          for (let i = ev.resultIndex; i < ev.results.length; i++) {
            if (ev.results[i].isFinal) heard += (ev.results[i][0]?.transcript || '') + ' '
          }
        }
        rec.onend = () => {
          const text = heard.trim()
          if (text && /^(?:hey\s+robo|robot\s+ơi|rô\s*bốt\s+ơi|này\s+robot|trợ\s+lý\s+ơi)/i.test(text)) {
            runPipeline(text, 200, 'wake-word').finally(() => {
              if (!stopped && wakeLoopActiveRef.current) {
                loopTimer = window.setTimeout(startLoop, 500)
              }
            })
          } else if (!stopped && wakeLoopActiveRef.current) {
            loopTimer = window.setTimeout(startLoop, 450)
          }
        }
        rec.onerror = () => {
          if (!stopped && wakeLoopActiveRef.current) {
            loopTimer = window.setTimeout(startLoop, 1200)
          }
        }
        rec.start()
      } catch {
        if (!stopped && wakeLoopActiveRef.current) {
          loopTimer = window.setTimeout(startLoop, 1200)
        }
      }
    }

    loopTimer = window.setTimeout(startLoop, 400)
    return () => {
      stopped = true
      window.clearTimeout(loopTimer)
    }
  }, [wakeWordOn, runPipeline])

  return {
    robotState,
    expression,
    setExpression,
    micLevel,
    liveTranscript,
    lastReply,
    wakeWordOn,
    setWakeWordOn,
    vadEnabled,
    setVadEnabled,
    soundEnabled,
    setSoundEnabled,
    apiKey,
    updateApiKey,
    logs,
    avgLatencies,
    sseConnected,
    micError,
    startListening,
    stopListening,
    listenOnce,
    runPipeline,
    speak,
    prefetchTts,
    clearLogs: () => setLogs([]),
    _bindCallbacks,
  }
}
