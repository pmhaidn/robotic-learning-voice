import { useEffect, useMemo, useRef, useState } from 'react'
import {
  Check,
  CircleAlert,
  Download,
  FileCode2,
  Play,
  RotateCcw,
  Terminal,
} from 'lucide-react'
import { BASELINE_BY_NAME, FIRMWARE_FILES } from '../data/firmwareSources.js'
import { formatBytes } from '../lib/labels.js'

const DRAFT_KEY = 'robogia.code.draft.v1'

function loadDrafts() {
  try {
    const raw = window.localStorage.getItem(DRAFT_KEY)
    if (!raw) return {}
    const parsed = JSON.parse(raw)
    if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) return {}
    const clean = {}
    for (const [name, value] of Object.entries(parsed)) {
      if (name in BASELINE_BY_NAME && typeof value === 'string' && value !== BASELINE_BY_NAME[name]) {
        clean[name] = value
      }
    }
    return clean
  } catch {
    return {}
  }
}

function persistDrafts(drafts) {
  try {
    if (Object.keys(drafts).length === 0) window.localStorage.removeItem(DRAFT_KEY)
    else window.localStorage.setItem(DRAFT_KEY, JSON.stringify(drafts))
  } catch {
    // storage can be blocked (private mode); drafts still work for this session
  }
}

function logLineTone(line) {
  if (/error:|fatal error|exit status 1/i.test(line)) return 'err'
  if (/warning:/i.test(line)) return 'warn'
  return ''
}

export default function CodeWorkspace({ firmware, onApplyBuild, onOpenSim }) {
  const [drafts, setDrafts] = useState(loadDrafts)
  const [activeName, setActiveName] = useState('robogia_robot.ino')
  const [building, setBuilding] = useState(false)
  const [log, setLog] = useState(null)

  const taRef = useRef(null)
  const gutterRef = useRef(null)
  const pendingCaret = useRef(null)

  const activeFile = FIRMWARE_FILES.find((file) => file.name === activeName) ?? FIRMWARE_FILES[0]
  const activeCode = drafts[activeFile.name] ?? activeFile.code
  const activeDirty = activeCode !== activeFile.code
  const dirtyNames = useMemo(
    () => FIRMWARE_FILES.filter((file) => (drafts[file.name] ?? file.code) !== file.code).map((file) => file.name),
    [drafts],
  )
  const lineCount = useMemo(() => activeCode.split('\n').length, [activeCode])
  const lineNumbers = useMemo(() => Array.from({ length: lineCount }, (_, index) => index + 1), [lineCount])

  useEffect(() => {
    if (pendingCaret.current != null && taRef.current) {
      const pos = Math.min(pendingCaret.current, taRef.current.value.length)
      taRef.current.setSelectionRange(pos, pos)
      pendingCaret.current = null
    }
  }, [activeCode])

  const setFileDraft = (name, value) => {
    setDrafts((prev) => {
      const next = { ...prev }
      if (value === BASELINE_BY_NAME[name]) delete next[name]
      else next[name] = value
      persistDrafts(next)
      return next
    })
  }

  const insertAtCursor = (snippet) => {
    const ta = taRef.current
    if (!ta) return
    const start = ta.selectionStart
    const end = ta.selectionEnd
    const next = activeCode.slice(0, start) + snippet + activeCode.slice(end)
    setFileDraft(activeFile.name, next)
    pendingCaret.current = start + snippet.length
  }

  const handleRestoreAll = () => {
    setDrafts({})
    persistDrafts({})
    setLog(null)
  }

  const handleDownload = () => {
    const blob = new Blob([activeCode], { type: 'text/plain;charset=utf-8' })
    const url = URL.createObjectURL(blob)
    const anchor = document.createElement('a')
    anchor.href = url
    anchor.download = activeFile.name
    document.body.appendChild(anchor)
    anchor.click()
    anchor.remove()
    window.setTimeout(() => URL.revokeObjectURL(url), 1000)
  }

  const handleBuild = async () => {
    if (building) return
    setBuilding(true)
    setLog({ tone: 'info', title: 'Đang biên dịch bằng AVR-GCC (arduino-cli)…', lines: [] })
    const started = performance.now()
    try {
      const files = Object.fromEntries(
        FIRMWARE_FILES.map((file) => [file.name, drafts[file.name] ?? file.code]),
      )
      const response = await fetch('/api/firmware/build', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ files }),
      })
      const contentType = response.headers.get('content-type') || ''
      if (!contentType.includes('application/json')) throw new Error('NO_API')
      const data = await response.json()
      const secs = ((performance.now() - started) / 1000).toFixed(1)
      const lines = String(data.log || '')
        .split('\n')
        .map((line) => line.replace(/\s+$/, ''))
        .filter((line) => line.length > 0)

      if (data.ok) {
        setLog({
          tone: 'ok',
          title: `Biên dịch thành công sau ${secs}s · flash ${data.flashBytes.toLocaleString('vi-VN')} B (${data.flashPercent}%) · RAM ${data.ramBytes} B (${data.ramPercent}%)`,
          lines,
        })
        const applied = await onApplyBuild?.(data)
        if (applied && applied.ok === false) {
          setLog({ tone: 'bad', title: applied.error || 'Không nạp được .hex vào mô phỏng.', lines })
        }
      } else {
        setLog({
          tone: 'bad',
          title: `${data.error || 'Biên dịch thất bại'} (${secs}s) — xem chi tiết bên dưới`,
          lines,
        })
      }
    } catch (error) {
      if (error?.message === 'NO_API') {
        setLog({
          tone: 'bad',
          title: 'Máy chủ biên dịch cục bộ chưa bật',
          lines: [
            'Tính năng Biên dịch & chạy cần chạy ứng dụng bằng "npm run dev" hoặc "npm run preview" trên máy này (API /api/firmware/build).',
            'Bản tĩnh chỉ xem/sửa code và tải tệp .ino về máy.',
          ],
        })
      } else {
        setLog({
          tone: 'bad',
          title: 'Không gọi được API biên dịch cục bộ',
          lines: [String(error?.message || error)],
        })
      }
    } finally {
      setBuilding(false)
    }
  }

  const handleEditorKeyDown = (event) => {
    if (event.key === 'Tab') {
      event.preventDefault()
      insertAtCursor('  ')
      return
    }
    if (event.key === 'Enter' && !event.ctrlKey && !event.metaKey && !event.altKey) {
      event.preventDefault()
      const ta = event.currentTarget
      const before = activeCode.slice(0, ta.selectionStart)
      const lineStart = before.lastIndexOf('\n') + 1
      const indent = before.slice(lineStart).match(/^[ \t]*/)
      insertAtCursor(`\n${indent ? indent[0] : ''}`)
      return
    }
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'b') {
      event.preventDefault()
      handleBuild()
      return
    }
    if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') {
      event.preventDefault()
    }
  }

  const handleScroll = (event) => {
    if (gutterRef.current) gutterRef.current.scrollTop = event.target.scrollTop
  }

  return (
    <div className="code-workspace">
      <aside className="ide-side" aria-label="Danh sách tệp firmware">
        <header className="ide-side-head">
          <span className="eyebrow">
            <span className="eyebrow-dot" /> Code · AVR-GCC · arduino:avr:uno
          </span>
          <strong>robogia_robot/</strong>
          <small>{FIRMWARE_FILES.length} tệp C/C++ · nháp tự lưu trên trình duyệt</small>
        </header>

        <div className="ide-files" role="group" aria-label="Tệp nguồn firmware">
          {FIRMWARE_FILES.map((file) => {
            const dirty = (drafts[file.name] ?? file.code) !== file.code
            return (
              <button
                key={file.name}
                type="button"
                className={`ide-file ${file.name === activeFile.name ? 'active' : ''}`}
                onClick={() => setActiveName(file.name)}
                aria-pressed={file.name === activeFile.name}
              >
                <FileCode2 size={15} />
                <span>
                  <strong>{file.name}</strong>
                  <small>{file.note}</small>
                </span>
                {dirty && <i className="ide-dirty" title="Có chỉnh sửa chưa build" />}
              </button>
            )
          })}
        </div>

        <footer className="ide-side-foot">
          <p>
            <b>Sửa code</b> → bấm <b>Biên dịch &amp; chạy</b> → <code>arduino-cli</code> gọi AVR-GCC thật trên máy, trả về
            tệp <code>.hex</code> và tự nạp vào ATmega328P đang chạy ở tab <b>AVR Lab</b>.
          </p>
          <div className="ide-side-actions">
            <button
              type="button"
              className="mini-btn"
              onClick={handleRestoreAll}
              disabled={dirtyNames.length === 0 || building}
            >
              <RotateCcw size={13} /> Khôi phục tất cả
            </button>
            <button type="button" className="mini-btn primary" onClick={onOpenSim} disabled={building}>
              <Play size={12} fill="currentColor" /> Xem mô phỏng
            </button>
          </div>
          {firmware && (
            <p className="ide-running">
              Đang chạy trong mô phỏng: <b>{firmware.fileName}</b> · {formatBytes(firmware.flashBytes)}
            </p>
          )}
        </footer>
      </aside>

      <section className="ide-main" aria-label="Trình soạn thảo và biên dịch firmware">
        <header className="ide-bar">
          <div className="ide-bar-title">
            <FileCode2 size={15} />
            <strong>{activeFile.name}</strong>
            {activeDirty ? <span className="ide-badge is-dirty">Đã sửa · chưa build</span> : <span className="ide-badge">Bản gốc</span>}
            <small>{lineCount} dòng</small>
            <small>C/C++</small>
          </div>
          <div className="ide-bar-actions">
            {activeDirty && (
              <button
                type="button"
                className="mini-btn"
                onClick={() => setFileDraft(activeFile.name, activeFile.code)}
                disabled={building}
              >
                <RotateCcw size={13} /> Khôi phục tệp
              </button>
            )}
            <button type="button" className="mini-btn" onClick={handleDownload} disabled={building}>
              <Download size={13} /> Tải tệp
            </button>
            <button type="button" className="mini-btn primary ide-build" onClick={handleBuild} disabled={building}>
              {building ? (
                <>
                  <span className="ide-spinner" aria-hidden="true" /> Đang biên dịch…
                </>
              ) : (
                <>
                  <Play size={13} fill="currentColor" /> Biên dịch &amp; chạy
                </>
              )}
            </button>
          </div>
        </header>

        <div className="ide-editor" key={activeFile.name}>
          <div className="ide-gutter" ref={gutterRef} aria-hidden="true">
            {lineNumbers.map((line) => (
              <span key={line}>{line}</span>
            ))}
          </div>
          <textarea
            ref={taRef}
            className="ide-textarea"
            value={activeCode}
            onChange={(event) => setFileDraft(activeFile.name, event.target.value)}
            onKeyDown={handleEditorKeyDown}
            onScroll={handleScroll}
            spellCheck={false}
            autoCapitalize="off"
            autoCorrect="off"
            wrap="off"
            aria-label={`Soạn thảo mã nguồn ${activeFile.name}`}
          />
        </div>

        <div className={`ide-output ${log?.tone ?? 'idle'}`}>
          <div className="ide-output-head">
            <span>
              <Terminal size={13} /> CONSOLE BIÊN DỊCH
            </span>
            <span>AVR-GCC 7.3 · ATmega328P · arduino:avr:uno</span>
          </div>
          <div className="ide-output-body" role="log" aria-label="Kết quả biên dịch">
            {log ? (
              <>
                <div className={`ide-log-title ${log.tone}`}>
                  {log.tone === 'ok' ? (
                    <Check size={14} />
                  ) : log.tone === 'bad' ? (
                    <CircleAlert size={14} />
                  ) : (
                    <span className="ide-spinner" aria-hidden="true" />
                  )}
                  <span>{log.title}</span>
                </div>
                {log.lines.map((line, index) => (
                  <div key={index} className={`ide-log-line ${logLineTone(line)}`}>
                    {line}
                  </div>
                ))}
              </>
            ) : (
              <div className="ide-output-empty">
                <p>
                  Sẵn sàng biên dịch. Nhấn <b>Biên dịch &amp; chạy</b> (hoặc <kbd>Ctrl</kbd>+<kbd>B</kbd>) để gọi
                  AVR-GCC thật trên máy này.
                </p>
                <p>
                  Thành công → tệp <code>.hex</code> được nạp ngay vào ATmega328P và tab <b>AVR Lab</b> tự mở. Lỗi →
                  dòng lỗi của trình biên dịch hiện tại đây.
                </p>
              </div>
            )}
          </div>
        </div>
      </section>
    </div>
  )
}
