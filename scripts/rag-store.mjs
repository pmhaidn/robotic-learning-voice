// Persistent Server Config & Lightweight Vietnamese-Aware RAG Store
// Saves to data/server-rag.json so uploaded learning materials survive restarts.
import crypto from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const dataDir = path.join(root, 'data')
const storePath = path.join(dataDir, 'server-rag.json')

const DEFAULT_CONFIG = {
  defaultViVoice: 'vi-VN-NamMinhNeural',
  defaultEnVoice: 'en-US-AriaNeural',
  llmPriority: 'gemini-first', // 'gemini-first' | 'agnes-first' | 'local-only'
  ragEnabled: true,
  ragTopK: 4,
  tutorSystemPrompt: [
    'Bạn là trợ lý Robot gia sư thông minh (Toán lớp 1-12 & Tiếng Anh) điều khiển giao diện Web bằng giọng nói.',
    'Khi trả lời câu hỏi kiến thức hoặc tư vấn học tập, PHẢI ưu tiên dựa vào các đoạn HỌC LIỆU RAG được cung cấp bên dưới để đảm bảo tính chính xác.',
    'Nếu học liệu RAG không có thông tin cần thiết, hãy nói rõ là dựa trên kiến thức chung hoặc gợi ý học sinh mở đúng bài học.',
    'Phân tích ý định tự nhiên của học sinh, gọi tool phù hợp nếu cần thao tác giao diện, và trả lời ngắn gọn (1-3 câu) bằng tiếng Việt dễ nghe qua loa.',
  ].join(' '),
}

const STOPWORDS = new Set([
  'la', 'va', 'cua', 'cho', 'voi', 'cac', 'mot', 'nhung', 'trong', 'ngoai', 'khong',
  'duoc', 'nay', 'kia', 'khi', 'neu', 'thi', 'nhu', 'the', 'nao', 'sao', 'gi',
  'minh', 'em', 'con', 'toi', 'ban', 'oi', 'hay', 'nhe', 'nha', 'a', 'o', 'de',
  'tu', 'den', 'bang', 'co', 'bi', 'do', 've', 'hoac', 'nhung', 'ma', 'vi',
  'the', 'is', 'are', 'to', 'of', 'in', 'and', 'for', 'with', 'a', 'an', 'on',
])

export function stripAccents(str) {
  return String(str || '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/đ/g, 'd')
    .replace(/Đ/g, 'D')
    .toLowerCase()
}

function tokenize(text) {
  const norm = stripAccents(text)
  const raw = norm.match(/[a-z0-9]{2,}/g) || []
  return raw.filter((t) => !STOPWORDS.has(t))
}

function chunkText(text, maxChars = 480, overlap = 80) {
  const clean = String(text || '')
    .replace(/\r\n/g, '\n')
    .replace(/\n{3,}/g, '\n\n')
    .trim()
  if (!clean) return []
  if (clean.length <= maxChars) return [clean]

  const chunks = []
  let start = 0
  while (start < clean.length) {
    let end = Math.min(clean.length, start + maxChars)
    if (end < clean.length) {
      const breakAt = Math.max(
        clean.lastIndexOf('\n\n', end),
        clean.lastIndexOf('. ', end),
        clean.lastIndexOf('\n', end),
      )
      if (breakAt > start + maxChars * 0.45) end = breakAt + 1
    }
    const piece = clean.slice(start, end).trim()
    if (piece) chunks.push(piece)
    if (end >= clean.length) break
    start = Math.max(start + 1, end - overlap)
  }
  return chunks
}

function createEmptyStore() {
  return {
    config: { ...DEFAULT_CONFIG },
    docs: [],
    chunks: [],
    updatedAt: new Date().toISOString(),
  }
}

let cachedStore = null

export function loadRagStore() {
  if (cachedStore) return cachedStore
  try {
    const raw = fs.readFileSync(storePath, 'utf8')
    const parsed = JSON.parse(raw)
    cachedStore = {
      config: { ...DEFAULT_CONFIG, ...(parsed.config || {}) },
      docs: Array.isArray(parsed.docs) ? parsed.docs : [],
      chunks: Array.isArray(parsed.chunks) ? parsed.chunks : [],
      updatedAt: parsed.updatedAt || new Date().toISOString(),
    }
  } catch {
    cachedStore = createEmptyStore()
  }
  return cachedStore
}

function persistStore(store) {
  store.updatedAt = new Date().toISOString()
  cachedStore = store
  try {
    fs.mkdirSync(dataDir, { recursive: true })
    fs.writeFileSync(storePath, JSON.stringify(store, null, 2), 'utf8')
  } catch (err) {
    console.warn('[RAG] Failed to persist store:', err?.message)
  }
}

export function getServerConfig() {
  return { ...loadRagStore().config }
}

export function updateServerConfig(patch = {}) {
  const store = loadRagStore()
  const allowedVoices = ['vi-VN-NamMinhNeural', 'vi-VN-HoaiMyNeural']
  const allowedPriorities = ['gemini-first', 'agnes-first', 'local-only']

  if (patch.defaultViVoice && allowedVoices.includes(patch.defaultViVoice)) {
    store.config.defaultViVoice = patch.defaultViVoice
  }
  if (patch.llmPriority && allowedPriorities.includes(patch.llmPriority)) {
    store.config.llmPriority = patch.llmPriority
  }
  if (patch.ragEnabled !== undefined) {
    store.config.ragEnabled = Boolean(patch.ragEnabled)
  }
  if (patch.ragTopK !== undefined) {
    const k = Number(patch.ragTopK)
    if (Number.isFinite(k)) store.config.ragTopK = Math.min(8, Math.max(1, Math.round(k)))
  }
  if (typeof patch.tutorSystemPrompt === 'string' && patch.tutorSystemPrompt.trim()) {
    store.config.tutorSystemPrompt = patch.tutorSystemPrompt.trim().slice(0, 2000)
  }

  persistStore(store)
  return { ...store.config }
}

export function listRagDocs() {
  const store = loadRagStore()
  return {
    docs: store.docs,
    totalDocs: store.docs.length,
    totalChunks: store.chunks.length,
    updatedAt: store.updatedAt,
  }
}

export function addRagDoc({ title, subject = 'general', grade = 'all', content, source = 'manual' }) {
  const cleanTitle = String(title || '').trim()
  const cleanContent = String(content || '').trim()
  if (!cleanTitle || !cleanContent) {
    return { ok: false, error: 'Thiếu tiêu đề hoặc nội dung học liệu.' }
  }

  const store = loadRagStore()
  const docId = `doc_${crypto.randomBytes(5).toString('hex')}`
  const pieces = chunkText(cleanContent)
  const createdAt = new Date().toISOString()

  const doc = {
    id: docId,
    title: cleanTitle.slice(0, 180),
    subject: ['math', 'english', 'general'].includes(subject) ? subject : 'general',
    grade: String(grade || 'all').slice(0, 12),
    source,
    charCount: cleanContent.length,
    chunkCount: pieces.length,
    createdAt,
  }

  const newChunks = pieces.map((piece, idx) => ({
    id: `${docId}_c${idx + 1}`,
    docId,
    title: doc.title,
    subject: doc.subject,
    grade: doc.grade,
    chunkIndex: idx + 1,
    content: piece,
  }))

  store.docs.unshift(doc)
  store.chunks.push(...newChunks)
  persistStore(store)

  return { ok: true, doc, chunkCount: newChunks.length }
}

export function deleteRagDoc(docId) {
  const store = loadRagStore()
  const idx = store.docs.findIndex((d) => d.id === docId)
  if (idx < 0) return { ok: false, error: 'Không tìm thấy tài liệu.' }
  store.docs.splice(idx, 1)
  store.chunks = store.chunks.filter((c) => c.docId !== docId)
  persistStore(store)
  return { ok: true, deletedId: docId }
}

function cosineSimilarity(a, b) {
  if (!Array.isArray(a) || !Array.isArray(b) || a.length !== b.length || !a.length) return 0
  let dot = 0
  let na = 0
  let nb = 0
  for (let i = 0; i < a.length; i++) {
    dot += a[i] * b[i]
    na += a[i] * a[i]
    nb += b[i] * b[i]
  }
  const denom = Math.sqrt(na) * Math.sqrt(nb)
  return denom > 0 ? dot / denom : 0
}

export async function embedTextGemini(text, apiKey) {
  if (!apiKey || !text) return null
  const clean = String(text).trim().slice(0, 1800)
  if (!clean) return null
  for (const model of ['text-embedding-004', 'gemini-embedding-001']) {
    try {
      const resp = await fetch(
        `https://generativelanguage.googleapis.com/v1beta/models/${model}:embedContent?key=${encodeURIComponent(apiKey)}`,
        {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            content: { parts: [{ text: clean }] },
          }),
        },
      )
      if (!resp.ok) continue
      const data = await resp.json()
      const values = data?.embedding?.values
      if (Array.isArray(values) && values.length > 0) return values
    } catch {
      // try next model
    }
  }
  return null
}

export async function searchRagHybrid(query, { subject = null, topK = null, apiKey = '' } = {}) {
  const store = loadRagStore()
  const qClean = String(query || '').trim()
  if (!qClean || !store.chunks.length) return []

  const k = topK ?? store.config.ragTopK ?? 4
  const bm25Hits = searchRag(qClean, { subject, topK: Math.max(k * 2, 12) })

  if (!apiKey) return bm25Hits.slice(0, k)

  const qVec = await embedTextGemini(qClean, apiKey)
  if (!qVec) return bm25Hits.slice(0, k)

  // Compute missing embeddings lazily for up to 24 chunks per search to stay fast
  let embeddedCount = 0
  let dirty = false
  const candidates = store.chunks.filter(
    (ch) => !subject || subject === 'all' || ch.subject === 'general' || ch.subject === subject,
  )

  const bm25Map = new Map(bm25Hits.map((h) => [h.id, h.score]))
  const maxBm25 = bm25Hits.length ? Math.max(...bm25Hits.map((h) => h.score), 1) : 1

  const scored = []
  for (const ch of candidates) {
    if (!Array.isArray(ch.embedding) && embeddedCount < 24) {
      const vec = await embedTextGemini(`${ch.title}\n${ch.content}`, apiKey)
      if (vec) {
        ch.embedding = vec
        embeddedCount += 1
        dirty = true
      }
    }
    const sem = Array.isArray(ch.embedding) ? Math.max(0, cosineSimilarity(qVec, ch.embedding)) : 0
    const kwNorm = (bm25Map.get(ch.id) || 0) / maxBm25
    const hybrid = Number((sem * 0.65 + kwNorm * 0.35).toFixed(3))
    if (hybrid > 0.22 || kwNorm > 0) {
      scored.push({
        id: ch.id,
        docId: ch.docId,
        title: ch.title,
        subject: ch.subject,
        grade: ch.grade,
        chunkIndex: ch.chunkIndex,
        content: ch.content,
        score: hybrid,
        mode: 'hybrid-semantic',
      })
    }
  }

  if (dirty) persistStore(store)
  scored.sort((a, b) => b.score - a.score)
  return scored.length ? scored.slice(0, k) : bm25Hits.slice(0, k)
}

export function searchRag(query, { subject = null, topK = null } = {}) {
  const store = loadRagStore()
  const qClean = String(query || '').trim()
  if (!qClean || !store.chunks.length) return []

  const k = topK ?? store.config.ragTopK ?? 4
  const qTokens = tokenize(qClean)
  const qNorm = stripAccents(qClean)
  if (!qTokens.length) return []

  const N = store.chunks.length
  // Precompute document frequency for query terms
  const df = {}
  for (const qt of new Set(qTokens)) {
    let count = 0
    for (const ch of store.chunks) {
      if (stripAccents(`${ch.title} ${ch.content}`).includes(qt)) count += 1
    }
    df[qt] = count
  }

  const scored = []
  for (const ch of store.chunks) {
    if (subject && subject !== 'all' && ch.subject !== 'general' && ch.subject !== subject) {
      continue
    }
    const haystack = stripAccents(`${ch.title} ${ch.content}`)
    const titleNorm = stripAccents(ch.title)
    const chTokens = tokenize(`${ch.title} ${ch.content}`)
    if (!chTokens.length) continue

    let score = 0
    for (const qt of new Set(qTokens)) {
      const idf = Math.log(1 + (N - (df[qt] || 0) + 0.5) / ((df[qt] || 0) + 0.5))
      const tf = chTokens.filter((t) => t === qt).length
      if (tf > 0) {
        score += idf * ((tf * 2.2) / (tf + 1.2))
      } else if (haystack.includes(qt)) {
        score += idf * 0.45
      }
      if (titleNorm.includes(qt)) {
        score += idf * 0.65
      }
    }

    // Bonus for exact phrase substring match
    if (qNorm.length >= 6 && haystack.includes(qNorm)) {
      score += 2.5
    }

    if (score > 0.25) {
      scored.push({
        id: ch.id,
        docId: ch.docId,
        title: ch.title,
        subject: ch.subject,
        grade: ch.grade,
        chunkIndex: ch.chunkIndex,
        content: ch.content,
        score: Number(score.toFixed(2)),
      })
    }
  }

  scored.sort((a, b) => b.score - a.score)
  return scored.slice(0, k)
}

export function seedDefaultCurriculumDocs() {
  const store = loadRagStore()
  let added = 0
  const existingTitles = new Set(store.docs.map((d) => d.title))

  // 1. Seed English Curriculum
  try {
    const enRaw = fs.readFileSync(path.join(root, 'src', 'data', 'englishCurriculum.json'), 'utf8')
    const en = JSON.parse(enRaw)
    for (const ch of en.chapters || []) {
      for (const ls of ch.lessons || []) {
        const title = `Tiếng Anh · ${ch.title} — ${ls.title}`
        if (existingTitles.has(title)) continue
        const body = [
          `Mục tiêu: ${ls.objectives || ''}`,
          ls.content || '',
          ...(ch.quiz || []).slice(0, 4).map((q) => `Câu hỏi: ${q.content} | Giải thích: ${q.explanation || q.hint || ''}`),
        ]
          .filter(Boolean)
          .join('\n')
        const res = addRagDoc({ title, subject: 'english', grade: 'EN', content: body, source: 'seed' })
        if (res.ok) added += 1
      }
    }
  } catch (err) {
    console.warn('[RAG] Seed English skipped:', err?.message)
  }

  // 2. Seed Math 9 core lessons (first 6 chapters)
  try {
    const mRaw = fs.readFileSync(path.join(root, 'public', 'data', 'grades', 'toan9.json'), 'utf8')
    const m9 = JSON.parse(mRaw)
    for (const ch of (m9.chapters || []).slice(0, 6)) {
      const ls = ch.lessons?.[0]
      if (!ls) continue
      const title = `Toán 9 · ${ch.title} — ${ls.title}`
      if (existingTitles.has(title)) continue
      const body = [
        `Mục tiêu: ${ls.objectives || ''}`,
        ls.content ? ls.content.slice(0, 1200) : '',
        ...(ch.quiz || []).slice(0, 3).map((q) => `Ví dụ câu hỏi: ${q.content} | Giải thích: ${q.explanation || ''}`),
      ]
        .filter(Boolean)
        .join('\n')
      const res = addRagDoc({ title, subject: 'math', grade: '9', content: body, source: 'seed' })
      if (res.ok) added += 1
    }
  } catch (err) {
    console.warn('[RAG] Seed Math 9 skipped:', err?.message)
  }

  return { ok: true, added, ...listRagDocs() }
}
