import { useCallback, useEffect, useRef, useState } from 'react'
import defaultHexRaw from '../../firmware/build/robogia_robot.ino.hex?raw'
import buildInfo from '../../firmware/build/build-info.json'
import { parseIntelHex } from '../../sim/core/intelHex.mjs'
import { RobotSim, CPU_HZ } from '../../sim/core/RobotSim.mjs'
import { EEPROMBackend } from '../../sim/core/eeprom.mjs'
import { QUESTIONS_PER_SUBJECT } from '../data/questionBank.js'

export const EEPROM_STORAGE_KEY = 'robogia.eeprom.v1'

const DEFAULT_PARSED = parseIntelHex(defaultHexRaw)

const DEFAULT_FIRMWARE = {
  id: 'builtin',
  source: 'builtin',
  name: buildInfo.title,
  fileName: buildInfo.hexDownloadName,
  version: buildInfo.version,
  fqbn: buildInfo.fqbn,
  toolchain: buildInfo.toolchain,
  compiledAt: buildInfo.compiledAt,
  flashBytes: DEFAULT_PARSED.byteLength,
  byteLength: DEFAULT_PARSED.byteLength,
  flashMax: buildInfo.flashMax ?? 32256,
  flashPercent: Math.round((DEFAULT_PARSED.byteLength / (buildInfo.flashMax ?? 32256)) * 100),
  ramBytes: buildInfo.ramBytes,
  ramPercent: buildInfo.ramPercent,
  ramMax: buildInfo.ramMax,
  hexChars: defaultHexRaw.length,
  sha256: buildInfo.sha256,
  hexText: defaultHexRaw,
  parsed: DEFAULT_PARSED,
}

export function createBootLesson(firmware) {
  return {
    phase: 'boot',
    subject: null,
    questionNumber: 0,
    totalQuestions: 5,
    questionId: null,
    level: 1,
    score: 0,
    answer: null,
    result: null,
    hintUsed: false,
    firmwareVersion: firmware?.version ?? '1.0.0',
    firmwareName: firmware?.source === 'builtin' ? 'ROBOGIA_AVR' : firmware?.fileName ?? 'custom.hex',
    source: firmware?.source ?? 'builtin',
  }
}

export function reduceLesson(state, event) {
  const n = event.values.map(Number)
  switch (event.type) {
    case 'BOOT':
      return {
        ...state,
        phase: 'boot',
        totalQuestions: Number(event.values[3]) || 5,
        firmwareName: event.values[0] || state.firmwareName,
        firmwareVersion: event.values[1] || state.firmwareVersion,
        subject: null,
        answer: null,
        result: null,
      }
    case 'MENU':
      return { ...state, phase: 'menu', answer: null, result: null, hintUsed: false, questionNumber: 0, score: 0 }
    case 'START':
      return {
        ...state,
        phase: 'ask',
        subject: n[0],
        questionNumber: 0,
        score: 0,
        answer: null,
        result: null,
        hintUsed: false,
      }
    case 'ASK':
      return {
        ...state,
        phase: 'ask',
        subject: Math.floor(n[1] / QUESTIONS_PER_SUBJECT),
        questionNumber: n[0],
        questionId: n[1],
        level: n[2],
        score: n[3],
        answer: null,
        hintUsed: false,
      }
    case 'HINT':
      return { ...state, phase: 'hint', hintUsed: true }
    case 'RESUME':
      return { ...state, phase: 'ask', questionId: n[0], score: n[1] }
    case 'ANS': {
      const qid = state.questionId
      const bankSubject = qid === null ? state.subject : Math.floor(qid / QUESTIONS_PER_SUBJECT)
      return {
        ...state,
        subject: bankSubject,
        phase: 'feedback',
        answer: {
          ok: n[0] === 1,
          chosen: n[1],
          right: n[2],
          points: n[3],
          score: n[4],
          correctCount: n[5],
          number: n[6],
          qid,
          hintUsed: state.hintUsed,
        },
      }
    }
    case 'RESULT':
      return {
        ...state,
        phase: 'result',
        subject: n[0],
        result: {
          subject: n[0],
          correct: n[1],
          score: n[2],
          stars: n[3],
          record: n[4] === 1,
          best: n[5],
          sessions: n[6],
        },
        answer: null,
      }
    default:
      return state
  }
}

function readPersistedEeprom() {
  try {
    return window.localStorage.getItem(EEPROM_STORAGE_KEY)
  } catch {
    return null
  }
}

export function useRobotSim({ voice } = {}) {
  const [firmware, setFirmware] = useState(DEFAULT_FIRMWARE)
  const [resetToken, setResetToken] = useState(0)
  const [lesson, setLesson] = useState(() => createBootLesson(DEFAULT_FIRMWARE))
  const [snapshot, setSnapshot] = useState(null)
  const [soundOn, setSoundOn] = useState(true)

  const simRef = useRef(null)
  const eepromRef = useRef(null)
  const eepromSaveTimer = useRef(null)
  const soundOnRef = useRef(true)
  const audioRef = useRef({ ctx: null, osc: null, gain: null, active: false, freq: 0, failed: false })
  const firmwareRef = useRef(firmware)
  firmwareRef.current = firmware
  const voiceRef = useRef(voice)
  voiceRef.current = voice

  const getEeprom = useCallback(() => {
    if (!eepromRef.current) {
      const saved = readPersistedEeprom()
      const backend = new EEPROMBackend(1024, saved)
      backend.onChange = () => {
        window.clearTimeout(eepromSaveTimer.current)
        eepromSaveTimer.current = window.setTimeout(() => {
          try {
            window.localStorage.setItem(EEPROM_STORAGE_KEY, backend.toHex())
          } catch {
            // Storage can be blocked (private mode); the simulated EEPROM still works in memory.
          }
        }, 80)
      }
      eepromRef.current = backend
    }
    return eepromRef.current
  }, [])

  const ensureAudio = useCallback(() => {
    const audio = audioRef.current
    if (audio.failed) return
    try {
      if (!audio.ctx) {
        const Ctor = window.AudioContext || window.webkitAudioContext
        if (!Ctor) {
          audio.failed = true
          return
        }
        audio.ctx = new Ctor()
      }
      if (audio.ctx.state === 'suspended') audio.ctx.resume().catch(() => {})
    } catch {
      audio.failed = true
    }
  }, [])

  const driveAudio = useCallback((sim) => {
    const audio = audioRef.current
    const ctx = audio.ctx
    if (!ctx) return
    const now = ctx.currentTime
    const want = soundOnRef.current && sim.buzzerActive && sim.buzzerFrequency > 0

    if (want) {
      if (!audio.osc) {
        const osc = ctx.createOscillator()
        const gain = ctx.createGain()
        const filter = ctx.createBiquadFilter()
        filter.type = 'lowpass'
        filter.frequency.value = 4200
        osc.type = 'square'
        osc.frequency.value = sim.buzzerFrequency
        gain.gain.value = 0.0001
        osc.connect(filter)
        filter.connect(gain)
        gain.connect(ctx.destination)
        osc.start()
        audio.osc = osc
        audio.gain = gain
        audio.filter = filter
      }
      if (ctx.state === 'suspended') ctx.resume().catch(() => {})
      if (!audio.active) {
        audio.gain.gain.cancelScheduledValues(now)
        audio.gain.gain.setTargetAtTime(0.035, now, 0.004)
        audio.osc.frequency.setValueAtTime(sim.buzzerFrequency, now)
        audio.freq = sim.buzzerFrequency
        audio.active = true
      } else if (Math.abs(audio.freq - sim.buzzerFrequency) > 0.2) {
        audio.freq = sim.buzzerFrequency
        audio.osc.frequency.setTargetAtTime(sim.buzzerFrequency, now, 0.0015)
      }
    } else if (audio.active) {
      audio.gain.gain.cancelScheduledValues(now)
      audio.gain.gain.setTargetAtTime(0.0001, now, 0.006)
      audio.active = false
    }
  }, [])

  const silenceAudio = useCallback(() => {
    voiceRef.current?.stopPlayback?.()
    const audio = audioRef.current
    if (!audio.ctx || !audio.gain) return
    const now = audio.ctx.currentTime
    audio.gain.gain.cancelScheduledValues(now)
    audio.gain.gain.setTargetAtTime(0.0001, now, 0.004)
    audio.active = false
  }, [])

  // First user gesture unlocks Web Audio (browser autoplay policy).
  useEffect(() => {
    const unlock = () => ensureAudio()
    window.addEventListener('pointerdown', unlock, { passive: true })
    window.addEventListener('keydown', unlock)
    return () => {
      window.removeEventListener('pointerdown', unlock)
      window.removeEventListener('keydown', unlock)
    }
  }, [ensureAudio])

  // Create the real ATmega328P simulation whenever the firmware image changes or the user resets the board.
  useEffect(() => {
    const eeprom = getEeprom()
    const sim = new RobotSim({
      program: firmware.parsed.program,
      firmwareBytes: firmware.parsed.byteLength,
      eepromBackend: eeprom,
    })
    simRef.current = sim
    setLesson(createBootLesson(firmware))
    setSnapshot(sim.getSnapshot())
    sim.onEvent = (event) => setLesson((prev) => reduceLesson(prev, event))
    // DFPlayer frames decoded on D12: PLAY track N -> recorded clip or TTS; STOP -> silence.
    sim.onVoice = (event) => {
      if (event.type === 'STOP') voiceRef.current?.stopPlayback?.()
      else if (soundOnRef.current) voiceRef.current?.handleVoiceEvent?.(event)
    }

    let rafId = 0
    let intervalId = 0
    let lastNow = null
    let carry = 0
    let lastSample = 0
    let stopped = false

    const loop = (now) => {
      if (stopped) return
      if (lastNow === null) lastNow = now
      // If a frame arrives late (heavy load or background tab), catch up up to 120 ms of simulated time.
      const elapsed = Math.min(120, Math.max(0, now - lastNow))
      lastNow = now
      const due = elapsed * (CPU_HZ / 1000) + carry
      const cycles = Math.min(Math.floor(due), (CPU_HZ / 1000) * 120)
      carry = Math.max(0, due - cycles)
      try {
        sim.advanceCycles(cycles)
      } catch (error) {
        console.error('AVR simulation error', error)
        stopped = true
        cancelAnimationFrame(rafId)
        window.clearInterval(intervalId)
        return
      }
      driveAudio(sim)
      if (now - lastSample >= 50 || now < lastSample) {
        lastSample = now
        setSnapshot(sim.getSnapshot())
      }
    }
    const onAnimationFrame = (now) => {
      if (stopped) return
      rafId = requestAnimationFrame(onAnimationFrame)
      loop(now)
    }
    rafId = requestAnimationFrame(onAnimationFrame)
    // A timer fallback keeps simulated time moving even when rAF is throttled.
    intervalId = window.setInterval(() => loop(performance.now()), 16)

    return () => {
      stopped = true
      cancelAnimationFrame(rafId)
      window.clearInterval(intervalId)
      silenceAudio()
      if (simRef.current === sim) simRef.current = null
    }
  }, [firmware, resetToken, getEeprom, driveAudio, silenceAudio])

  // Cancel the EEPROM save timer on unmount.
  useEffect(() => {
    return () => window.clearTimeout(eepromSaveTimer.current)
  }, [])

  const pressButton = useCallback((index, holdMs = 90) => {
    simRef.current?.tapButton(index, holdMs)
  }, [])

  const resetSim = useCallback(() => {
    silenceAudio()
    setResetToken((value) => value + 1)
  }, [silenceAudio])

  const toggleSound = useCallback(() => {
    const next = !soundOnRef.current
    soundOnRef.current = next
    setSoundOn(next)
    if (next) ensureAudio()
    else silenceAudio()
  }, [ensureAudio, silenceAudio])

  const loadFirmwareHex = useCallback(
    (text, meta = {}) => {
      try {
        const parsed = parseIntelHex(text)
        if (parsed.byteLength > 32256) {
          return { ok: false, error: `Firmware chiếm ${parsed.byteLength} byte, vượt quá 32.256 byte flash khả dụng của ATmega328P.` }
        }
        const source = meta.source === 'built' ? 'built' : 'uploaded'
        const flashBytes = parsed.byteLength
        const info = {
          id: `${source}-${Date.now()}`,
          source,
          name: meta.fileName || 'firmware.hex',
          fileName: meta.fileName || 'firmware.hex',
          version: meta.version || 'tùy chỉnh',
          fqbn: meta.fqbn || 'arduino:avr:uno',
          toolchain: meta.toolchain || (source === 'built' ? 'AVR-GCC · arduino-cli' : 'Bạn tải lên'),
          compiledAt: meta.compiledAt || null,
          flashBytes,
          byteLength: flashBytes,
          flashMax: 32256,
          flashPercent: Math.round((flashBytes / 32256) * 100),
          ramBytes: meta.ramBytes ?? null,
          ramPercent: meta.ramBytes != null ? Math.round((meta.ramBytes / 2048) * 100) : null,
          ramMax: 2048,
          hexChars: text.length,
          sha256: meta.sha256 || null,
          hexText: text,
          parsed,
        }
        silenceAudio()
        setFirmware(info)
        return { ok: true, info }
      } catch (error) {
        return { ok: false, error: error?.message || 'Không đọc được file Intel HEX.' }
      }
    },
    [silenceAudio],
  )

  const uploadFirmware = useCallback(
    async (file) => {
      let text
      try {
        text = await file.text()
      } catch (error) {
        return { ok: false, error: error?.message || 'Không đọc được file Intel HEX.' }
      }
      return loadFirmwareHex(text, { fileName: file.name || 'firmware.hex', source: 'uploaded' })
    },
    [loadFirmwareHex],
  )

  const restoreDefaultFirmware = useCallback(() => {
    silenceAudio()
    setFirmware(DEFAULT_FIRMWARE)
  }, [silenceAudio])

  const clearEeprom = useCallback(() => {
    const backend = getEeprom()
    backend.memory.fill(0xff)
    backend.version++
    backend.onChange?.(backend.memory, backend)
    try {
      window.localStorage.removeItem(EEPROM_STORAGE_KEY)
    } catch {
      // ignore storage failures
    }
    resetSim()
  }, [getEeprom, resetSim])

  return {
    firmware,
    defaultFirmware: DEFAULT_FIRMWARE,
    lesson,
    snapshot,
    soundOn,
    toggleSound,
    pressButton,
    resetSim,
    uploadFirmware,
    loadFirmwareHex,
    restoreDefaultFirmware,
    clearEeprom,
    serialLines: simRef.current ? simRef.current.getSerialLines() : [],
    simRef,
  }
}
