// Local Voice-to-Action Agent & Real-time SSE Bridge (dev + preview server).
// Provider chain:
//   1. Gemini Function Calling (gemini-2.5-flash)
//   2. Agnes 3.0 Flash fallback (https://apihub.agnes-ai.com/v1/chat/completions)
//   3. Local Edge NLU fallback (offline)
import { execFile } from 'node:child_process'
import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { promisify } from 'node:util'
import { VOICE_TOOL_SCHEMAS, validateToolCall, parseVoiceCommandLocal } from '../src/lib/voiceTools.js'
import {
  addRagDoc,
  deleteRagDoc,
  getServerConfig,
  listRagDocs,
  searchRag,
  searchRagHybrid,
  seedDefaultCurriculumDocs,
  updateServerConfig,
} from './rag-store.mjs'

const execFileAsync = promisify(execFile)
const ttsCache = new Map()
const TTS_CACHE_MAX = 80
const DEFAULT_VI_VOICE = 'vi-VN-NamMinhNeural'
const DEFAULT_EN_VOICE = 'en-US-AriaNeural'

async function synthesizeEdgeTts(text, voice) {
  const cacheKey = `${voice}|${text}`
  if (ttsCache.has(cacheKey)) {
    return ttsCache.get(cacheKey)
  }

  const tmpFile = path.join(os.tmpdir(), `robotic-tts-${Date.now()}-${Math.random().toString(36).slice(2, 8)}.mp3`)
  const pythonBin = process.platform === 'win32' ? 'python' : 'python3'
  try {
    await execFileAsync(
      pythonBin,
      ['-m', 'edge_tts', '--voice', voice, '--text', text, '--write-media', tmpFile],
      { timeout: 15000 },
    )
    const buf = await fs.promises.readFile(tmpFile)
    if (!buf || buf.length < 128) {
      throw new Error('Empty Edge TTS output')
    }
    if (ttsCache.size >= TTS_CACHE_MAX) {
      const oldestKey = ttsCache.keys().next().value
      ttsCache.delete(oldestKey)
    }
    ttsCache.set(cacheKey, buf)
    return buf
  } finally {
    fs.promises.unlink(tmpFile).catch(() => {})
  }
}

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const envLocalPath = path.join(root, '.env.local')

function loadEnvLocal() {
  const env = {}
  try {
    const raw = fs.readFileSync(envLocalPath, 'utf8')
    for (const line of raw.split(/\r?\n/)) {
      const trimmed = line.trim()
      if (!trimmed || trimmed.startsWith('#')) continue
      const eq = trimmed.indexOf('=')
      if (eq > 0) {
        env[trimmed.slice(0, eq).trim()] = trimmed.slice(eq + 1).trim()
      }
    }
  } catch {
    // .env.local optional
  }
  return env
}

const sseClients = new Set()
let latestUiState = null

function sendJson(res, status, payload) {
  res.statusCode = status
  res.setHeader('Content-Type', 'application/json; charset=utf-8')
  res.setHeader('Cache-Control', 'no-store')
  res.end(JSON.stringify(payload))
}

function broadcastEvent(eventName, data) {
  const frame = `event: ${eventName}\ndata: ${JSON.stringify(data)}\n\n`
  for (const client of sseClients) {
    try {
      client.write(frame)
    } catch {
      sseClients.delete(client)
    }
  }
}

function readBody(req) {
  return new Promise((resolve, reject) => {
    const chunks = []
    let bytes = 0
    req.on('data', (chunk) => {
      bytes += chunk.length
      if (bytes > 2 * 1024 * 1024) {
        reject(new Error('Payload too large (max 2MB)'))
        req.destroy()
        return
      }
      chunks.push(chunk)
    })
    req.on('end', () => resolve(Buffer.concat(chunks).toString('utf8')))
    req.on('error', reject)
  })
}

function buildSystemPrompt(context, ragChunks = []) {
  const cfg = getServerConfig()
  const parts = [
    cfg.tutorSystemPrompt ||
      'Bạn là trợ lý Robot học tập Toán (lớp 1-12) và Tiếng Anh điều khiển giao diện Web bằng giọng nói.',
    'Nếu học sinh nói câu ngoài phạm vi học tập/điều khiển giao diện (như thời tiết, tin tức...), KHÔNG gọi công cụ nào và lịch sự hướng dẫn lại.',
    `Ngữ cảnh màn hình hiện tại: ${JSON.stringify(context || {})}`,
  ]
  if (Array.isArray(ragChunks) && ragChunks.length > 0) {
    const ragBlock = ragChunks
      .map((c, idx) => `[Nguồn ${idx + 1} - ${c.title} (score ${c.score})]: ${c.content}`)
      .join('\n')
    parts.push(`HỌC LIỆU RAG (căn cứ chính để trả lời chính xác):\n${ragBlock}`)
  }
  return parts.join('\n\n')
}

function stripAdditionalProps(schema) {
  if (!schema || typeof schema !== 'object') return schema
  const out = {}
  for (const [k, v] of Object.entries(schema)) {
    if (k === 'additionalProperties') continue
    if (k === 'properties' && v && typeof v === 'object') {
      out.properties = {}
      for (const [pk, pv] of Object.entries(v)) {
        out.properties[pk] = stripAdditionalProps(pv)
      }
    } else {
      out[k] = v
    }
  }
  return out
}

function summarizeValidatedCalls(validated) {
  if (!validated.length) return 'Yêu cầu nằm ngoài phạm vi hỗ trợ.'
  const parts = validated.map((tc) => {
    if (tc.name === 'select_grade') return `Chuyển sang Toán lớp ${tc.args.grade}.`
    if (tc.name === 'open_lesson') return `Mở chương ${tc.args.chapterIndex || 1} bài ${tc.args.lessonIndex || 1}.`
    if (tc.name === 'open_exam') return tc.args.examIndex ? `Mở đề số ${tc.args.examIndex}.` : 'Mở kho đề kiểm tra.'
    if (tc.name === 'submit_answer') return `Đã chọn đáp án ${tc.args.choice}.`
    if (tc.name === 'next_question') return tc.args.direction === 'prev' ? 'Quay lại câu trước.' : 'Chuyển sang câu tiếp theo.'
    if (tc.name === 'show_hint') return tc.args.visible === false ? 'Đã ẩn gợi ý.' : 'Đã mở gợi ý trên màn hình.'
    if (tc.name === 'get_score') return 'Mở bảng điểm và thống kê.'
    if (tc.name === 'reset_quiz') return 'Tạo bài luyện tập mới.'
    return 'Đã thực hiện thao tác.'
  })
  return parts.join(' ')
}

async function callGeminiTools(text, context, history, apiKey, ragChunks = []) {
  const functionDeclarations = VOICE_TOOL_SCHEMAS.map((t) => ({
    name: t.name,
    description: t.description,
    parameters: stripAdditionalProps(t.parameters),
  }))

  const contents = []
  if (Array.isArray(history)) {
    for (const h of history.slice(-6)) {
      if (!h?.content) continue
      contents.push({
        role: h.role === 'assistant' ? 'model' : 'user',
        parts: [{ text: String(h.content) }],
      })
    }
  }
  contents.push({ role: 'user', parts: [{ text }] })

  const resp = await fetch(
    `https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent?key=${encodeURIComponent(apiKey)}`,
    {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        system_instruction: { parts: [{ text: buildSystemPrompt(context, ragChunks) }] },
        contents,
        tools: [{ function_declarations: functionDeclarations }],
        tool_config: { function_calling_config: { mode: 'AUTO' } },
        generationConfig: { temperature: 0.2 },
      }),
    },
  )

  if (!resp.ok) {
    const errText = await resp.text().catch(() => '')
    throw new Error(`Gemini HTTP ${resp.status}: ${errText.slice(0, 120)}`)
  }

  const data = await resp.json()
  const parts = data.candidates?.[0]?.content?.parts || []
  const validated = []
  const validationErrors = []
  const textParts = []

  for (const part of parts) {
    if (part.functionCall) {
      const check = validateToolCall(part.functionCall.name, part.functionCall.args || {})
      if (check.ok) validated.push({ name: check.name, args: check.args })
      else validationErrors.push(check.error)
    } else if (part.text) {
      textParts.push(part.text.trim())
    }
  }

  const replyText = textParts.join(' ').trim() || summarizeValidatedCalls(validated)
  return {
    ok: validated.length > 0 || !validationErrors.length,
    outOfScope: validated.length === 0,
    toolCalls: validated,
    validationErrors,
    replyText,
  }
}

async function callOpenAiCompatTools({ endpoint, model, text, context, history, apiKey, ragChunks = [] }) {
  const tools = VOICE_TOOL_SCHEMAS.map((t) => ({
    type: 'function',
    function: {
      name: t.name,
      description: t.description,
      parameters: t.parameters,
    },
  }))

  const messages = [
    { role: 'system', content: buildSystemPrompt(context, ragChunks) },
    ...(Array.isArray(history) ? history.slice(-6) : []),
    { role: 'user', content: text },
  ]

  const resp = await fetch(endpoint, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      Authorization: `Bearer ${apiKey}`,
    },
    body: JSON.stringify({
      model,
      messages,
      tools,
      tool_choice: 'auto',
      temperature: 0.2,
    }),
  })

  if (!resp.ok) {
    const errText = await resp.text().catch(() => '')
    throw new Error(`${model} HTTP ${resp.status}: ${errText.slice(0, 120)}`)
  }

  const data = await resp.json()
  const msg = data.choices?.[0]?.message || {}
  const rawCalls = Array.isArray(msg.tool_calls) ? msg.tool_calls : []

  const validated = []
  const validationErrors = []
  for (const tc of rawCalls) {
    const fnName = tc.function?.name
    let fnArgs = {}
    try {
      fnArgs = tc.function?.arguments ? JSON.parse(tc.function.arguments) : {}
    } catch {
      validationErrors.push(`JSON tham số không hợp lệ cho ${fnName}`)
      continue
    }
    const check = validateToolCall(fnName, fnArgs)
    if (check.ok) validated.push({ name: check.name, args: check.args })
    else validationErrors.push(check.error)
  }

  return {
    ok: validated.length > 0 || !validationErrors.length,
    outOfScope: validated.length === 0,
    toolCalls: validated,
    validationErrors,
    replyText: msg.content?.trim() || summarizeValidatedCalls(validated),
  }
}

function attachVoiceMiddleware(middlewares) {
  middlewares.use((req, res, next) => {
    const urlPath = (req.url || '').split('?')[0]

    if (req.method === 'GET' && urlPath === '/api/voice/tools') {
      sendJson(res, 200, { ok: true, count: VOICE_TOOL_SCHEMAS.length, tools: VOICE_TOOL_SCHEMAS })
      return
    }

    if (req.method === 'GET' && urlPath === '/api/admin/config') {
      const envLocal = loadEnvLocal()
      sendJson(res, 200, {
        ok: true,
        config: getServerConfig(),
        keysConfigured: {
          gemini: Boolean(process.env.GEMINI_API_KEY || envLocal.GEMINI_API_KEY),
          agnes: Boolean(process.env.AGNES_API_KEY || envLocal.AGNES_API_KEY),
        },
        ragStats: listRagDocs(),
      })
      return
    }

    if (req.method === 'POST' && urlPath === '/api/admin/config') {
      ;(async () => {
        try {
          const raw = await readBody(req)
          const patch = raw ? JSON.parse(raw) : {}
          const updated = updateServerConfig(patch)
          sendJson(res, 200, { ok: true, config: updated })
        } catch (err) {
          sendJson(res, 400, { ok: false, error: err?.message || 'Cấu hình không hợp lệ.' })
        }
      })()
      return
    }

    if (req.method === 'GET' && urlPath === '/api/admin/rag/docs') {
      sendJson(res, 200, { ok: true, ...listRagDocs() })
      return
    }

    if (req.method === 'POST' && urlPath === '/api/admin/rag/docs') {
      ;(async () => {
        try {
          const raw = await readBody(req)
          const body = raw ? JSON.parse(raw) : {}
          const resAdd = addRagDoc(body)
          if (!resAdd.ok) {
            sendJson(res, 400, resAdd)
            return
          }
          sendJson(res, 200, { ...resAdd, ...listRagDocs() })
        } catch (err) {
          sendJson(res, 500, { ok: false, error: err?.message || 'Lỗi nạp tài liệu RAG.' })
        }
      })()
      return
    }

    if (req.method === 'DELETE' && urlPath.startsWith('/api/admin/rag/docs/')) {
      const docId = decodeURIComponent(urlPath.slice('/api/admin/rag/docs/'.length))
      const resDel = deleteRagDoc(docId)
      sendJson(res, resDel.ok ? 200 : 404, { ...resDel, ...listRagDocs() })
      return
    }

    if (req.method === 'POST' && urlPath === '/api/admin/rag/seed') {
      const seeded = seedDefaultCurriculumDocs()
      sendJson(res, 200, seeded)
      return
    }

    if (req.method === 'POST' && urlPath === '/api/admin/rag/parse-file') {
      ;(async () => {
        try {
          const raw = await readBody(req)
          const body = raw ? JSON.parse(raw) : {}
          const fileName = String(body.fileName || '').toLowerCase()
          const base64 = String(body.base64 || '')
          if (!base64) {
            sendJson(res, 400, { ok: false, error: 'Thiếu dữ liệu file base64.' })
            return
          }
          const buf = Buffer.from(base64, 'base64')
          let extractedText = ''
          if (fileName.endsWith('.docx')) {
            const mammothMod = await import('mammoth')
            const mammoth = mammothMod.default || mammothMod
            const out = await mammoth.extractRawText({ buffer: buf })
            extractedText = String(out.value || '').trim()
          } else if (fileName.endsWith('.pdf')) {
            const pdfMod = await import('pdf-parse/lib/pdf-parse.js')
            const pdfParse = pdfMod.default || pdfMod
            const out = await pdfParse(buf)
            extractedText = String(out.text || '').trim()
          } else {
            extractedText = buf.toString('utf8').trim()
          }
          sendJson(res, 200, { ok: true, fileName, text: extractedText.slice(0, 120000), length: extractedText.length })
        } catch (err) {
          sendJson(res, 500, { ok: false, error: `Không trích xuất được nội dung file: ${err?.message}` })
        }
      })()
      return
    }

    if (req.method === 'POST' && urlPath === '/api/admin/rag/search') {
      ;(async () => {
        try {
          const raw = await readBody(req)
          const body = raw ? JSON.parse(raw) : {}
          const envLocal = loadEnvLocal()
          const geminiKey = process.env.GEMINI_API_KEY || envLocal.GEMINI_API_KEY || ''
          const results = await searchRagHybrid(body.query || '', {
            subject: body.subject || null,
            topK: body.topK ? Number(body.topK) : null,
            apiKey: geminiKey,
          })
          sendJson(res, 200, {
            ok: true,
            query: body.query || '',
            mode: results[0]?.mode || 'bm25-keyword',
            count: results.length,
            results,
          })
        } catch (err) {
          sendJson(res, 500, { ok: false, error: err?.message || 'Lỗi truy vấn RAG.' })
        }
      })()
      return
    }

    if (req.method === 'GET' && urlPath === '/api/voice/tts') {
      ;(async () => {
        try {
          const parsedUrl = new URL(req.url || '', 'http://localhost')
          const text = String(parsedUrl.searchParams.get('text') || '').trim().slice(0, 600)
          const isEn = Boolean(parsedUrl.searchParams.get('lang')?.startsWith('en'))
          const voiceParam = String(parsedUrl.searchParams.get('voice') || '').trim()
          const cfg = getServerConfig()
          const voice =
            /^[a-zA-Z]{2,3}-[a-zA-Z]{2,4}-[a-zA-Z0-9]+Neural$/.test(voiceParam)
              ? voiceParam
              : isEn
                ? cfg.defaultEnVoice || DEFAULT_EN_VOICE
                : cfg.defaultViVoice || DEFAULT_VI_VOICE

          if (!text) {
            res.statusCode = 400
            res.end('Missing text')
            return
          }

          // Primary: Microsoft Edge Neural TTS (vi-VN-NamMinhNeural)
          try {
            const buf = await synthesizeEdgeTts(text, voice)
            res.statusCode = 200
            res.setHeader('Content-Type', 'audio/mpeg')
            res.setHeader('X-TTS-Provider', `edge-tts:${voice}`)
            res.setHeader('Cache-Control', 'public, max-age=86400')
            res.end(buf)
            return
          } catch (edgeErr) {
            console.warn('[TTS] Edge TTS failed, falling back to Google TTS:', edgeErr?.message)
          }

          // Fallback: Google Translate TTS
          const shortText = text.slice(0, 200)
          const ttsUrl = `https://translate.google.com/translate_tts?ie=UTF-8&q=${encodeURIComponent(shortText)}&tl=${isEn ? 'en' : 'vi'}&client=tw-ob`
          const upstream = await fetch(ttsUrl, {
            headers: { 'User-Agent': 'Mozilla/5.0' },
          })
          if (!upstream.ok) {
            res.statusCode = 502
            res.end('TTS upstream error')
            return
          }
          const buf = Buffer.from(await upstream.arrayBuffer())
          res.statusCode = 200
          res.setHeader('Content-Type', 'audio/mpeg')
          res.setHeader('X-TTS-Provider', 'google-tts-fallback')
          res.setHeader('Cache-Control', 'public, max-age=3600')
          res.end(buf)
        } catch {
          res.statusCode = 500
          res.end('TTS error')
        }
      })()
      return
    }

    if (req.method === 'GET' && urlPath === '/api/voice/state') {
      sendJson(res, 200, { ok: true, state: latestUiState })
      return
    }

    if (req.method === 'POST' && urlPath === '/api/voice/state') {
      ;(async () => {
        try {
          const raw = await readBody(req)
          latestUiState = raw ? JSON.parse(raw) : null
          sendJson(res, 200, { ok: true })
        } catch (err) {
          sendJson(res, 400, { ok: false, error: err?.message || 'Invalid state JSON' })
        }
      })()
      return
    }

    if (req.method === 'POST' && urlPath === '/api/voice/dispatch') {
      ;(async () => {
        try {
          const raw = await readBody(req)
          const body = raw ? JSON.parse(raw) : {}
          const rawCalls = Array.isArray(body.toolCalls) ? body.toolCalls : []
          const validated = []
          const validationErrors = []
          for (const tc of rawCalls) {
            const check = validateToolCall(tc.name, tc.args || {})
            if (check.ok) validated.push({ name: check.name, args: check.args })
            else validationErrors.push(check.error)
          }
          if (validationErrors.length && !validated.length) {
            sendJson(res, 400, { ok: false, error: validationErrors.join('; ') })
            return
          }
          broadcastEvent('tool_calls', {
            source: body.source || 'mcp',
            toolCalls: validated,
            replyText: body.replyText || '',
            speakText: body.speakText || '',
            ts: Date.now(),
          })
          sendJson(res, 200, { ok: true, dispatched: validated.length, toolCalls: validated })
        } catch (err) {
          sendJson(res, 500, { ok: false, error: err?.message || 'Dispatch error' })
        }
      })()
      return
    }

    if (req.method === 'GET' && urlPath === '/api/voice/events') {
      res.writeHead(200, {
        'Content-Type': 'text/event-stream; charset=utf-8',
        'Cache-Control': 'no-cache, no-transform',
        Connection: 'keep-alive',
      })
      res.write(`event: connected\ndata: ${JSON.stringify({ ts: Date.now() })}\n\n`)
      sseClients.add(res)
      const keepAlive = setInterval(() => {
        try {
          res.write(': ping\n\n')
        } catch {
          clearInterval(keepAlive)
          sseClients.delete(res)
        }
      }, 25000)
      req.on('close', () => {
        clearInterval(keepAlive)
        sseClients.delete(res)
      })
      return
    }

    if (req.method === 'POST' && urlPath === '/api/voice/agent') {
      ;(async () => {
        const t0 = Date.now()
        try {
          const raw = await readBody(req)
          const body = raw ? JSON.parse(raw) : {}
          const text = String(body.text || '').trim()
          const context = body.context || {}
          if (context && typeof context === 'object') latestUiState = context
          const history = body.history || []
          const envLocal = loadEnvLocal()
          const userKey = String(body.apiKey || '').trim()

          const geminiKey =
            (userKey.startsWith('AIza') ? userKey : '') ||
            process.env.GEMINI_API_KEY ||
            envLocal.GEMINI_API_KEY ||
            ''
          const agnesKey = process.env.AGNES_API_KEY || envLocal.AGNES_API_KEY || ''

          if (!text) {
            sendJson(res, 400, { ok: false, error: 'Thiếu văn bản đầu vào (STT text).' })
            return
          }

          const cfg = getServerConfig()
          const tRag0 = Date.now()
          const ragChunks = cfg.ragEnabled
            ? await searchRagHybrid(text, { topK: cfg.ragTopK, apiKey: geminiKey })
            : []
          const ragMs = Date.now() - tRag0
          const ragSources = ragChunks.map((c) => ({
            title: c.title,
            subject: c.subject,
            score: c.score,
          }))

          const tLlmStart = Date.now()

          let result = null
          let mode = 'local-edge-nlu'
          const errors = []

          const tryGemini = async () => {
            if (!geminiKey) return
            try {
              result = await callGeminiTools(text, context, history, geminiKey, ragChunks)
              mode = 'gemini-2.5-flash'
            } catch (err) {
              errors.push(err.message)
            }
          }

          const tryAgnes = async () => {
            if (!agnesKey) return
            try {
              result = await callOpenAiCompatTools({
                endpoint: 'https://apihub.agnes-ai.com/v1/chat/completions',
                model: 'agnes-3.0-flash',
                text,
                context,
                history,
                apiKey: agnesKey,
                ragChunks,
              })
              mode = 'agnes-3.0-flash'
            } catch (err) {
              errors.push(err.message)
            }
          }

          if (cfg.llmPriority === 'agnes-first') {
            await tryAgnes()
            if (!result) await tryGemini()
          } else if (cfg.llmPriority !== 'local-only') {
            await tryGemini()
            if (!result) await tryAgnes()
          }

          // Fallback: Local Edge NLU
          if (!result) {
            result = parseVoiceCommandLocal(text, context)
            if (errors.length) result.fallbackReason = errors.join(' | ')
            mode = errors.length ? 'local-fallback' : 'local-edge-nlu'
          }

          const llmMs = Date.now() - tLlmStart
          const payload = {
            ...result,
            ragSources,
            ragMs,
            mode,
            llmMs,
            timestamp: new Date().toISOString(),
            inputText: text,
          }

          if (payload.toolCalls?.length) {
            broadcastEvent('tool_calls', {
              toolCalls: payload.toolCalls,
              replyText: payload.replyText,
              mode,
              ts: Date.now(),
            })
          }

          sendJson(res, 200, payload)
        } catch (err) {
          sendJson(res, 500, { ok: false, error: err?.message || 'Lỗi xử lý Voice Agent.' })
        }
      })()
      return
    }

    next()
  })
}

export function voiceAgentPlugin() {
  return {
    name: 'voice-agent-api',
    configureServer(server) {
      attachVoiceMiddleware(server.middlewares)
    },
    configurePreviewServer(server) {
      attachVoiceMiddleware(server.middlewares)
    },
  }
}
