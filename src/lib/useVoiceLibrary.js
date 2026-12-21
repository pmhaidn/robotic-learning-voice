import { useCallback, useEffect, useMemo, useRef, useState } from 'react'

// Teacher voice clips live in IndexedDB as Blobs so they can be several seconds long.
// Track numbers are 1-based DFPlayer tracks: track = question bank index + 1.

const DB_NAME = 'robogia-voice-v1'
const DB_VERSION = 1
const STORE = 'clips'

let dbPromise = null

function openDb() {
  if (!dbPromise) {
    dbPromise = new Promise((resolve, reject) => {
      if (typeof indexedDB === 'undefined') {
        reject(new Error('IndexedDB không khả dụng'))
        return
      }
      const request = indexedDB.open(DB_NAME, DB_VERSION)
      request.onupgradeneeded = () => {
        const db = request.result
        if (!db.objectStoreNames.contains(STORE)) db.createObjectStore(STORE, { keyPath: 'track' })
      }
      request.onsuccess = () => resolve(request.result)
      request.onerror = () => reject(request.error || new Error('Không mở được IndexedDB'))
    }).catch((error) => {
      dbPromise = null
      throw error
    })
  }
  return dbPromise
}

function txDone(tx) {
  return new Promise((resolve, reject) => {
    tx.oncomplete = () => resolve()
    tx.onerror = () => reject(tx.error)
    tx.onabort = () => reject(tx.error)
  })
}

async function idbGetAll() {
  const db = await openDb()
  const request = db.transaction(STORE, 'readonly').objectStore(STORE).getAll()
  return new Promise((resolve, reject) => {
    request.onsuccess = () => resolve(request.result)
    request.onerror = () => reject(request.error)
  })
}

async function idbPut(record) {
  const db = await openDb()
  const tx = db.transaction(STORE, 'readwrite')
  tx.objectStore(STORE).put(record)
  await txDone(tx)
}

async function idbDelete(track) {
  const db = await openDb()
  const tx = db.transaction(STORE, 'readwrite')
  tx.objectStore(STORE).delete(track)
  await txDone(tx)
}

/** Read the duration of a user-picked audio file through an <audio> element (0 when unknown). */
export function probeAudioDuration(blob) {
  return new Promise((resolve) => {
    let url = ''
    let done = false
    const audio = new Audio()
    const finish = (ms) => {
      if (done) return
      done = true
      window.clearTimeout(timer)
      if (url) URL.revokeObjectURL(url)
      resolve(Number.isFinite(ms) && ms > 0 ? Math.round(ms) : 0)
    }
    const timer = window.setTimeout(() => finish(0), 3500)
    try {
      url = URL.createObjectURL(blob)
      audio.preload = 'metadata'
      audio.onloadedmetadata = () => finish(audio.duration * 1000)
      audio.onerror = () => finish(0)
      audio.src = url
    } catch {
      finish(0)
    }
  })
}

export function useVoiceLibrary() {
  const [clips, setClips] = useState({})
  const clipsRef = useRef(clips)
  clipsRef.current = clips

  useEffect(() => {
    let cancelled = false
    idbGetAll()
      .then((records) => {
        if (cancelled || !Array.isArray(records)) return
        setClips((prev) => {
          const merged = { ...prev }
          for (const record of records) {
            if (!record || !record.blob || merged[record.track]) continue
            merged[record.track] = { ...record, url: URL.createObjectURL(record.blob) }
          }
          return merged
        })
      })
      .catch(() => {
        // Private mode or blocked storage: recordings still work for this session in memory.
      })
    return () => {
      cancelled = true
      for (const clip of Object.values(clipsRef.current)) {
        if (clip?.url) URL.revokeObjectURL(clip.url)
      }
    }
  }, [])

  const putClip = useCallback(async (track, { blob, mime, durationMs = 0, sourceName = '' }) => {
    const record = {
      track,
      blob,
      mime: mime || blob.type || 'audio/webm',
      durationMs: Math.max(0, Math.round(durationMs)),
      sourceName,
      updatedAt: Date.now(),
    }
    const url = URL.createObjectURL(blob)
    setClips((prev) => {
      const old = prev[track]
      if (old?.url) URL.revokeObjectURL(old.url)
      return { ...prev, [track]: { ...record, url } }
    })
    try {
      await idbPut(record)
      return { ...record, persisted: true }
    } catch {
      return { ...record, persisted: false }
    }
  }, [])

  const removeClip = useCallback(async (track) => {
    setClips((prev) => {
      if (!prev[track]) return prev
      if (prev[track].url) URL.revokeObjectURL(prev[track].url)
      const next = { ...prev }
      delete next[track]
      return next
    })
    try {
      await idbDelete(track)
    } catch {
      // Ignore: the clip is already removed from the session.
    }
  }, [])

  const getClip = useCallback((track) => clipsRef.current[track] ?? null, [])

  return useMemo(() => ({ clips, getClip, putClip, removeClip }), [clips, getClip, putClip, removeClip])
}
