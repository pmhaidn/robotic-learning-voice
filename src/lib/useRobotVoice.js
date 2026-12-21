import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { QUESTION_BANK } from '../data/questionBank.js'

// Simulated voice output of the robot:
//  - a teacher's recording (if one exists for the DFPlayer track) plays first
//  - otherwise the browser speech synthesiser reads the question aloud
// The firmware's DFPlayer commands (track N) are the single trigger for both.

const MAX_UTTERANCE_MS = 30000

export function questionSpeechText(track) {
  const question = QUESTION_BANK[track - 1]
  if (!question) return ''
  const options = question.options.map((option, index) => `${'ABC'[index]}: ${option}`).join('. ')
  return `${question.prompt}. ${options}.`
}

export function useRobotVoice(library) {
  const [playback, setPlayback] = useState(null) // { track, kind: 'clip' | 'tts', seq }
  const playbackRef = useRef(playback)
  playbackRef.current = playback
  const libraryRef = useRef(library)
  libraryRef.current = library
  const audioRef = useRef(null)
  const endTimerRef = useRef(0)
  const sequenceRef = useRef(0)

  const stopPlayback = useCallback(() => {
    sequenceRef.current += 1
    window.clearTimeout(endTimerRef.current)
    const audio = audioRef.current
    if (audio) {
      audio.onended = null
      audio.onerror = null
      audio.pause()
      audio.removeAttribute?.('src')
      audioRef.current = null
    }
    if (typeof window !== 'undefined' && 'speechSynthesis' in window) {
      try {
        window.speechSynthesis.cancel()
      } catch {
        // ignore synthesiser errors
      }
    }
    if (playbackRef.current) {
      playbackRef.current = null
      setPlayback(null)
    }
  }, [])

  const startSpeech = useCallback((track, seq, text) => {
    if (typeof window === 'undefined' || !('speechSynthesis' in window) || typeof SpeechSynthesisUtterance === 'undefined') {
      return false
    }
    const content = text || questionSpeechText(track)
    if (!content) return false
    try {
      const synth = window.speechSynthesis
      synth.cancel()
      const utterance = new SpeechSynthesisUtterance(content)
      utterance.lang = track >= 19 ? 'en-US' : 'vi-VN'
      utterance.rate = 0.95
      utterance.pitch = 1.05
      const voices = typeof synth.getVoices === 'function' ? synth.getVoices() : []
      const lang = utterance.lang.toLowerCase()
      const voice =
        voices.find((entry) => (entry.lang || '').toLowerCase() === lang) ||
        voices.find((entry) => (entry.lang || '').toLowerCase().startsWith(lang.slice(0, 2)))
      if (voice) utterance.voice = voice

      const clear = () => {
        if (sequenceRef.current !== seq) return
        window.clearTimeout(endTimerRef.current)
        playbackRef.current = null
        setPlayback(null)
      }
      utterance.onend = clear
      utterance.onerror = clear
      synth.speak(utterance)

      const state = { track, kind: 'tts', seq }
      playbackRef.current = state
      setPlayback(state)
      window.clearTimeout(endTimerRef.current)
      endTimerRef.current = window.setTimeout(clear, Math.min(MAX_UTTERANCE_MS, Math.max(6000, content.length * 110)))
      return true
    } catch {
      return false
    }
  }, [])

  const playTrack = useCallback(
    (track, { clipOnly = false, text = '' } = {}) => {
      stopPlayback()
      const seq = sequenceRef.current
      const clip = libraryRef.current?.getClip(track)
      if (clip?.url) {
        const audio = new Audio(clip.url)
        audioRef.current = audio
        const state = { track, kind: 'clip', seq }
        playbackRef.current = state
        setPlayback(state)
        const clear = () => {
          if (sequenceRef.current !== seq) return
          audioRef.current = null
          playbackRef.current = null
          setPlayback(null)
        }
        audio.onended = clear
        audio.onerror = () => {
          clear()
          if (!clipOnly) startSpeech(track, seq, text)
        }
        const started = audio.play()
        if (started && typeof started.catch === 'function') {
          started.catch(() => {
            clear()
            if (!clipOnly) startSpeech(track, seq, text)
          })
        }
        return 'clip'
      }
      if (clipOnly) return 'none'
      return startSpeech(track, seq, text) ? 'tts' : 'none'
    },
    [startSpeech, stopPlayback],
  )

  const playClip = useCallback((track) => playTrack(track, { clipOnly: true }), [playTrack])
  const speakTrack = useCallback((track, text = '') => playTrack(track, { text }), [playTrack])

  // Called for every decoded DFPlayer frame (PLAY track / STOP) when sound is enabled.
  const handleVoiceEvent = useCallback(
    (event) => {
      if (event.type === 'PLAY') playTrack(event.track)
      else if (event.type === 'STOP') stopPlayback()
    },
    [playTrack, stopPlayback],
  )

  useEffect(() => () => stopPlayback(), [stopPlayback])

  return useMemo(
    () => ({ playback, playTrack, playClip, speakTrack, stopPlayback, handleVoiceEvent }),
    [playback, playTrack, playClip, speakTrack, stopPlayback, handleVoiceEvent],
  )
}
