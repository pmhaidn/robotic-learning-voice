// Local compiler bridge for the "Code" tab (dev + preview server only).
// POST /api/firmware/build { files: { "robogia_robot.ino": "...", ... } }
// Compiles the edited sketch with the bundled arduino-cli (AVR-GCC) in a temp dir
// and returns { ok, hex, flashBytes, ramBytes, log }.
import { execFile } from 'node:child_process'
import crypto from 'node:crypto'
import fs from 'node:fs/promises'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { promisify } from 'node:util'

const execFileAsync = promisify(execFile)
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const cli = path.join(root, 'tools', process.platform === 'win32' ? 'arduino-cli.exe' : 'arduino-cli')
const configFile = path.join(root, 'tools', 'arduino-cli.yaml')
const firmwareDir = path.join(root, 'firmware', 'robogia_robot')
const MAX_BODY_BYTES = 512 * 1024
const MAX_FILE_CHARS = 200_000
const SOURCE_NAME_RE = /^[A-Za-z0-9_][A-Za-z0-9_.-]{0,60}\.(ino|cpp|h)$/

function sendJson(res, status, payload) {
  const body = JSON.stringify(payload)
  res.statusCode = status
  res.setHeader('Content-Type', 'application/json; charset=utf-8')
  res.setHeader('Cache-Control', 'no-store')
  res.end(body)
}

function readBody(req) {
  return new Promise((resolve, reject) => {
    let size = 0
    const chunks = []
    req.on('data', (chunk) => {
      size += chunk.length
      if (size > MAX_BODY_BYTES) {
        reject(new Error('Dữ liệu gửi lên quá lớn.'))
        req.destroy()
        return
      }
      chunks.push(chunk)
    })
    req.on('end', () => resolve(Buffer.concat(chunks).toString('utf8')))
    req.on('error', reject)
  })
}

async function compileSketch(files) {
  const hasCli = await fs
    .access(cli)
    .then(() => true)
    .catch(() => false)
  if (!hasCli) return { ok: false, error: 'Không tìm thấy tools/arduino-cli.exe trên máy.', log: '' }

  let tmpRoot = ''
  try {
    tmpRoot = await fs.mkdtemp(path.join(os.tmpdir(), 'robogia-build-'))
    const sketchDir = path.join(tmpRoot, 'robogia_robot')
    const outputDir = path.join(tmpRoot, 'build')
    await fs.mkdir(sketchDir, { recursive: true })

    // Start from the baseline sketch, then overlay the edited files.
    const baseline = await fs.readdir(firmwareDir)
    for (const name of baseline) {
      if (!SOURCE_NAME_RE.test(name)) continue
      await fs.copyFile(path.join(firmwareDir, name), path.join(sketchDir, name))
    }
    for (const [name, content] of Object.entries(files)) {
      await fs.writeFile(path.join(sketchDir, name), content, 'utf8')
    }

    const args = [
      'compile',
      '--fqbn',
      'arduino:avr:uno',
      '--config-file',
      configFile,
      '--output-dir',
      outputDir,
      '--warnings',
      'default',
      sketchDir,
    ]

    const started = Date.now()
    let stdout = ''
    let stderr = ''
    let failed = false
    let friendlyError = ''
    try {
      const result = await execFileAsync(cli, args, {
        cwd: root,
        encoding: 'utf8',
        timeout: 90_000,
        maxBuffer: 4 * 1024 * 1024,
        windowsHide: true,
      })
      stdout = result.stdout || ''
      stderr = result.stderr || ''
    } catch (error) {
      failed = true
      stdout = typeof error.stdout === 'string' ? error.stdout : error.stdout?.toString?.() || ''
      stderr = typeof error.stderr === 'string' ? error.stderr : error.stderr?.toString?.() || ''
      friendlyError =
        error.killed
          ? 'Biên dịch quá thời gian (90 giây).'
          : error.code === 'ENOENT'
            ? 'Không chạy được arduino-cli trên máy này.'
            : 'Biên dịch thất bại — AVR-GCC báo lỗi.'
    }

    const log = `${stdout}\n${stderr}`.replace(/\x1b\[[0-9;]*m/g, '').trim()
    if (failed) return { ok: false, error: friendlyError, log }

    const flashMatch = log.match(/Sketch uses (\d+) bytes/)
    const ramMatch = log.match(/Global variables use (\d+) bytes/)
    const flashBytes = flashMatch ? Number(flashMatch[1]) : 0
    const ramBytes = ramMatch ? Number(ramMatch[1]) : 0
    const hex = await fs.readFile(path.join(outputDir, 'robogia_robot.ino.hex'), 'utf8')

    return {
      ok: true,
      hex,
      flashBytes,
      ramBytes,
      flashPercent: Math.round((flashBytes / 32256) * 100),
      ramPercent: Math.round((ramBytes / 2048) * 100),
      log,
      durationMs: Date.now() - started,
      sha256: crypto.createHash('sha256').update(hex).digest('hex'),
    }
  } catch (error) {
    return { ok: false, error: error?.message || 'Lỗi không xác định khi biên dịch.', log: '' }
  } finally {
    if (tmpRoot) await fs.rm(tmpRoot, { recursive: true, force: true }).catch(() => {})
  }
}

async function handleBuild(req, res) {
  let payload
  try {
    const raw = await readBody(req)
    payload = JSON.parse(raw)
  } catch (error) {
    sendJson(res, 400, { ok: false, error: `Yêu cầu không hợp lệ: ${error?.message || 'JSON lỗi'}`, log: '' })
    return
  }

  const files = payload?.files
  if (!files || typeof files !== 'object' || Array.isArray(files)) {
    sendJson(res, 400, { ok: false, error: 'Thiếu danh sách tệp nguồn.', log: '' })
    return
  }
  const entries = Object.entries(files)
  let total = 0
  for (const [name, content] of entries) {
    if (!SOURCE_NAME_RE.test(name) || name.includes('..')) {
      sendJson(res, 400, { ok: false, error: `Tên tệp không hợp lệ: ${name}`, log: '' })
      return
    }
    if (typeof content !== 'string' || content.length > MAX_FILE_CHARS) {
      sendJson(res, 400, { ok: false, error: `Nội dung tệp ${name} không hợp lệ hoặc quá dài.`, log: '' })
      return
    }
    total += content.length
  }
  if (entries.length > 64 || total > MAX_BODY_BYTES) {
    sendJson(res, 400, { ok: false, error: 'Gói mã nguồn quá lớn để biên dịch.', log: '' })
    return
  }

  const result = await compileSketch(files)
  sendJson(res, 200, result)
}

export function firmwareBuildPlugin() {
  const middleware = (req, res, next) => {
    const url = (req.url || '').split('?')[0]
    if (url !== '/api/firmware/build') {
      next()
      return
    }
    if (req.method !== 'POST') {
      sendJson(res, 405, { ok: false, error: 'Chỉ hỗ trợ POST.', log: '' })
      return
    }
    handleBuild(req, res).catch((error) => {
      sendJson(res, 500, { ok: false, error: error?.message || 'Lỗi máy chủ biên dịch.', log: '' })
    })
  }

  return {
    name: 'robogia-firmware-build-api',
    configureServer(server) {
      server.middlewares.use(middleware)
    },
    configurePreviewServer(server) {
      server.middlewares.use(middleware)
    },
  }
}
