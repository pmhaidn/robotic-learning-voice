import { useCallback, useEffect, useRef, useState } from 'react'
import {
  BookOpen,
  CheckCircle2,
  Database,
  FileUp,
  Plus,
  Search,
  Settings,
  ShieldCheck,
  Sparkles,
  Trash2,
} from 'lucide-react'

const SUBJECT_LABELS = {
  math: 'Toán học',
  english: 'Tiếng Anh',
  general: 'Chung',
}

export default function AdminPanel() {
  const [subTab, setSubTab] = useState('rag') // 'rag' | 'search' | 'server'
  const [docs, setDocs] = useState([])
  const [totalChunks, setTotalChunks] = useState(0)
  const [updatedAt, setUpdatedAt] = useState('')
  const [keysConfigured, setKeysConfigured] = useState({ gemini: false, agnes: false })
  const [config, setConfig] = useState({
    defaultViVoice: 'vi-VN-NamMinhNeural',
    llmPriority: 'gemini-first',
    ragEnabled: true,
    ragTopK: 4,
    tutorSystemPrompt: '',
  })

  // Add doc form
  const [title, setTitle] = useState('')
  const [subject, setSubject] = useState('math')
  const [grade, setGrade] = useState('9')
  const [content, setContent] = useState('')
  const [statusMsg, setStatusMsg] = useState(null)
  const [busy, setBusy] = useState(false)
  const fileInputRef = useRef(null)

  // Search tester
  const [query, setQuery] = useState('')
  const [searchSubject, setSearchSubject] = useState('all')
  const [searchResults, setSearchResults] = useState(null)

  const flashStatus = useCallback((text, tone = 'ok') => {
    setStatusMsg({ text, tone })
    window.setTimeout(() => setStatusMsg(null), 4500)
  }, [])

  const loadAll = useCallback(async () => {
    try {
      const [cfgResp, docsResp] = await Promise.all([
        fetch('/api/admin/config'),
        fetch('/api/admin/rag/docs'),
      ])
      if (cfgResp.ok) {
        const cfgData = await cfgResp.json()
        if (cfgData.config) setConfig(cfgData.config)
        if (cfgData.keysConfigured) setKeysConfigured(cfgData.keysConfigured)
      }
      if (docsResp.ok) {
        const d = await docsResp.json()
        setDocs(d.docs || [])
        setTotalChunks(d.totalChunks || 0)
        setUpdatedAt(d.updatedAt || '')
      }
    } catch {
      flashStatus('Không kết nối được tới Admin API trên server.', 'bad')
    }
  }, [flashStatus])

  useEffect(() => {
    loadAll()
  }, [loadAll])

  const handleAddDoc = async (e) => {
    e.preventDefault()
    if (!title.trim() || !content.trim()) {
      flashStatus('Vui lòng nhập đầy đủ tiêu đề và nội dung học liệu.', 'bad')
      return
    }
    setBusy(true)
    try {
      const resp = await fetch('/api/admin/rag/docs', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ title, subject, grade, content }),
      })
      const data = await resp.json()
      if (!resp.ok || !data.ok) {
        flashStatus(data.error || 'Không nạp được tài liệu.', 'bad')
      } else {
        setDocs(data.docs || [])
        setTotalChunks(data.totalChunks || 0)
        setUpdatedAt(data.updatedAt || '')
        setTitle('')
        setContent('')
        flashStatus(`Đã nạp "${data.doc.title}" (${data.chunkCount} chunks).`, 'ok')
      }
    } catch {
      flashStatus('Lỗi mạng khi nạp học liệu.', 'bad')
    } finally {
      setBusy(false)
    }
  }

  const handleFileUpload = async (e) => {
    const file = e.target.files?.[0]
    e.target.value = ''
    if (!file) return
    const lower = file.name.toLowerCase()
    try {
      let text = ''
      if (lower.endsWith('.pdf') || lower.endsWith('.docx')) {
        setBusy(true)
        const arrBuf = await file.arrayBuffer()
        const bytes = new Uint8Array(arrBuf)
        let bin = ''
        for (let i = 0; i < bytes.length; i += 0x8000) {
          bin += String.fromCharCode(...bytes.subarray(i, i + 0x8000))
        }
        const base64 = btoa(bin)
        const resp = await fetch('/api/admin/rag/parse-file', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ fileName: file.name, base64 }),
        })
        const data = await resp.json()
        setBusy(false)
        if (!resp.ok || !data.ok) {
          flashStatus(data.error || 'Không trích xuất được nội dung PDF/DOCX.', 'bad')
          return
        }
        text = data.text || ''
      } else {
        text = await file.text()
      }
      if (!title.trim()) {
        setTitle(file.name.replace(/\.(txt|md|json|csv|pdf|docx)$/i, ''))
      }
      setContent(text.slice(0, 100000))
      flashStatus(`Đã đọc file "${file.name}" (${text.length} ký tự). Bấm "Nạp vào RAG" để lưu.`, 'ok')
    } catch {
      setBusy(false)
      flashStatus('Không đọc được tệp đã chọn.', 'bad')
    }
  }

  const handleSeed = async () => {
    setBusy(true)
    try {
      const resp = await fetch('/api/admin/rag/seed', { method: 'POST' })
      const data = await resp.json()
      if (resp.ok && data.ok) {
        setDocs(data.docs || [])
        setTotalChunks(data.totalChunks || 0)
        setUpdatedAt(data.updatedAt || '')
        flashStatus(
          data.added > 0
            ? `Đã nạp nhanh ${data.added} tài liệu học liệu mẫu (Toán 9 & Tiếng Anh).`
            : 'Học liệu mẫu đã có sẵn trong kho RAG.',
          'ok',
        )
      }
    } catch {
      flashStatus('Lỗi khi nạp học liệu mẫu.', 'bad')
    } finally {
      setBusy(false)
    }
  }

  const handleDelete = async (docId) => {
    try {
      const resp = await fetch(`/api/admin/rag/docs/${encodeURIComponent(docId)}`, { method: 'DELETE' })
      const data = await resp.json()
      if (resp.ok && data.ok) {
        setDocs(data.docs || [])
        setTotalChunks(data.totalChunks || 0)
        setUpdatedAt(data.updatedAt || '')
        flashStatus('Đã xóa tài liệu khỏi kho RAG.', 'ok')
      }
    } catch {
      flashStatus('Lỗi khi xóa tài liệu.', 'bad')
    }
  }

  const handleSearchTest = async (e) => {
    e.preventDefault()
    if (!query.trim()) return
    setBusy(true)
    try {
      const resp = await fetch('/api/admin/rag/search', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ query, subject: searchSubject, topK: config.ragTopK }),
      })
      const data = await resp.json()
      if (resp.ok && data.ok) {
        setSearchResults(data.results || [])
      }
    } catch {
      flashStatus('Lỗi khi truy vấn thử RAG.', 'bad')
    } finally {
      setBusy(false)
    }
  }

  const handleSaveConfig = async (e) => {
    e.preventDefault()
    setBusy(true)
    try {
      const resp = await fetch('/api/admin/config', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(config),
      })
      const data = await resp.json()
      if (resp.ok && data.ok) {
        setConfig(data.config)
        flashStatus('Đã lưu cấu hình Server thành công! (Áp dụng ngay cho AI Tutor & TTS)', 'ok')
      } else {
        flashStatus(data.error || 'Không lưu được cấu hình.', 'bad')
      }
    } catch {
      flashStatus('Lỗi mạng khi lưu cấu hình.', 'bad')
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="adm-panel">
      <header className="adm-head">
        <div className="adm-title">
          <ShieldCheck size={18} />
          <div>
            <h3>Quản trị Server &amp; Kho tri thức RAG</h3>
            <p>Nạp học liệu chuẩn xác để gia sư AI có căn cứ phản hồi, và cấu hình giọng đọc / LLM phía server.</p>
          </div>
        </div>
        <div className="adm-tabs">
          <button type="button" className={subTab === 'rag' ? 'is-active' : ''} onClick={() => setSubTab('rag')}>
            <Database size={13} /> Kho học liệu RAG ({docs.length})
          </button>
          <button type="button" className={subTab === 'search' ? 'is-active' : ''} onClick={() => setSubTab('search')}>
            <Search size={13} /> Kiểm thử RAG
          </button>
          <button type="button" className={subTab === 'server' ? 'is-active' : ''} onClick={() => setSubTab('server')}>
            <Settings size={13} /> Cấu hình Server
          </button>
        </div>
      </header>

      {statusMsg && (
        <div className={`adm-status ${statusMsg.tone === 'bad' ? 'is-bad' : ''}`} role="status">
          <CheckCircle2 size={14} /> <span>{statusMsg.text}</span>
        </div>
      )}

      <section className="adm-stats">
        <div className="adm-stat-card">
          <span>Tài liệu RAG</span>
          <strong>{docs.length}</strong>
        </div>
        <div className="adm-stat-card">
          <span>Số đoạn (Chunks)</span>
          <strong>{totalChunks}</strong>
        </div>
        <div className="adm-stat-card">
          <span>Trạng thái RAG</span>
          <strong className={config.ragEnabled ? 'adm-on' : 'adm-off'}>
            {config.ragEnabled ? `BẬT (Top-${config.ragTopK})` : 'TẮT'}
          </strong>
        </div>
        <div className="adm-stat-card">
          <span>API Keys Server</span>
          <strong>
            {keysConfigured.gemini ? 'Gemini ✓' : 'Gemini ✗'} · {keysConfigured.agnes ? 'Agnes ✓' : 'Agnes ✗'}
          </strong>
        </div>
      </section>

      {subTab === 'rag' && (
        <div className="adm-grid">
          <form className="adm-card" onSubmit={handleAddDoc}>
            <div className="adm-card-head">
              <h4>
                <Plus size={14} /> Nạp học liệu mới vào RAG
              </h4>
              <div className="adm-card-actions">
                <button type="button" className="adm-btn-outline" onClick={() => fileInputRef.current?.click()}>
                  <FileUp size={13} /> Tải tệp (.pdf/.docx/.txt/.md)
                </button>
                <button type="button" className="adm-btn-secondary" disabled={busy} onClick={handleSeed}>
                  <Sparkles size={13} /> Nạp mẫu Toán 9 &amp; Anh
                </button>
                <input
                  ref={fileInputRef}
                  type="file"
                  accept=".txt,.md,.json,.csv,.pdf,.docx"
                  className="sr-only"
                  onChange={handleFileUpload}
                />
              </div>
            </div>

            <div className="adm-form-row">
              <label>
                Tiêu đề tài liệu
                <input
                  type="text"
                  value={title}
                  onChange={(e) => setTitle(e.target.value)}
                  placeholder="VD: Toán 9 - Định lý Viète và ứng dụng"
                />
              </label>
              <label>
                Môn học
                <select value={subject} onChange={(e) => setSubject(e.target.value)}>
                  <option value="math">Toán học</option>
                  <option value="english">Tiếng Anh</option>
                  <option value="general">Chung</option>
                </select>
              </label>
              <label>
                Khối lớp
                <input
                  type="text"
                  value={grade}
                  onChange={(e) => setGrade(e.target.value)}
                  placeholder="9 / EN / all"
                />
              </label>
            </div>

            <label className="adm-block">
              Nội dung kiến thức (tự động chia đoạn / chunking)
              <textarea
                rows={7}
                value={content}
                onChange={(e) => setContent(e.target.value)}
                placeholder="Dán nội dung bài giảng, công thức chuẩn, quy tắc ngữ pháp, câu hỏi mẫu và lời giải..."
              />
            </label>

            <div className="adm-form-foot">
              <small>Dữ liệu được lưu bền vững tại <code>data/server-rag.json</code> trên server.</small>
              <button type="submit" className="adm-btn-primary" disabled={busy}>
                <Database size={13} /> {busy ? 'Đang xử lý...' : 'Nạp vào RAG'}
              </button>
            </div>
          </form>

          <div className="adm-card">
            <div className="adm-card-head">
              <h4>
                <BookOpen size={14} /> Tài liệu đã nạp ({docs.length})
              </h4>
              {updatedAt && <small>Cập nhật: {new Date(updatedAt).toLocaleString('vi-VN')}</small>}
            </div>

            {!docs.length ? (
              <div className="adm-empty">
                Kho tri thức RAG đang trống. Bấm <strong>“Nạp mẫu Toán 9 &amp; Anh”</strong> hoặc tự nhập tài liệu bên
                trái để gia sư AI có căn cứ trả lời chính xác.
              </div>
            ) : (
              <div className="adm-doc-list">
                {docs.map((doc) => (
                  <article key={doc.id} className="adm-doc-item">
                    <div>
                      <strong>{doc.title}</strong>
                      <div className="adm-doc-meta">
                        <span className={`adm-pill is-${doc.subject}`}>{SUBJECT_LABELS[doc.subject] || doc.subject}</span>
                        <span>Lớp: {doc.grade}</span>
                        <span>{doc.chunkCount} chunks</span>
                        <span>{doc.charCount} ký tự</span>
                      </div>
                    </div>
                    <button
                      type="button"
                      className="adm-del-btn"
                      onClick={() => handleDelete(doc.id)}
                      title="Xóa tài liệu này"
                    >
                      <Trash2 size={13} />
                    </button>
                  </article>
                ))}
              </div>
            )}
          </div>
        </div>
      )}

      {subTab === 'search' && (
        <div className="adm-card">
          <h4>
            <Search size={14} /> Kiểm thử truy xuất RAG (Grounding Preview)
          </h4>
          <p className="adm-hint">
            Nhập thử một câu hỏi của học sinh để xem chính xác các đoạn học liệu nào sẽ được đưa vào prompt cho Gia sư
            AI.
          </p>
          <form className="adm-search-row" onSubmit={handleSearchTest}>
            <input
              type="text"
              value={query}
              onChange={(e) => setQuery(e.target.value)}
              placeholder='VD: "Điều kiện loại 1 trong tiếng Anh dùng như thế nào?" hoặc "Phương trình bậc nhất hai ẩn"'
            />
            <select value={searchSubject} onChange={(e) => setSearchSubject(e.target.value)}>
              <option value="all">Tất cả môn</option>
              <option value="math">Toán học</option>
              <option value="english">Tiếng Anh</option>
            </select>
            <button type="submit" className="adm-btn-primary" disabled={busy}>
              <Search size={13} /> Truy vấn
            </button>
          </form>

          {searchResults !== null && (
            <div className="adm-results">
              {!searchResults.length ? (
                <div className="adm-empty">Không tìm thấy đoạn học liệu phù hợp. Hãy nạp thêm tài liệu RAG.</div>
              ) : (
                searchResults.map((chunk, i) => (
                  <article key={chunk.id} className="adm-chunk-card">
                    <div className="adm-chunk-top">
                      <strong>
                        #{i + 1} · {chunk.title} (Đoạn {chunk.chunkIndex})
                      </strong>
                      <span className="adm-score-pill">Score: {chunk.score}</span>
                    </div>
                    <p>{chunk.content}</p>
                  </article>
                ))
              )}
            </div>
          )}
        </div>
      )}

      {subTab === 'server' && (
        <form className="adm-card" onSubmit={handleSaveConfig}>
          <h4>
            <Settings size={14} /> Cấu hình hành vi AI Tutor &amp; TTS phía Server
          </h4>

          <div className="adm-form-row">
            <label>
              Giọng đọc TTS tiếng Việt mặc định
              <select
                value={config.defaultViVoice}
                onChange={(e) => setConfig((c) => ({ ...c, defaultViVoice: e.target.value }))}
              >
                <option value="vi-VN-NamMinhNeural">Nam Minh (vi-VN-NamMinhNeural)</option>
                <option value="vi-VN-HoaiMyNeural">Hoài My (vi-VN-HoaiMyNeural)</option>
              </select>
            </label>

            <label>
              Ưu tiên mô hình LLM
              <select
                value={config.llmPriority}
                onChange={(e) => setConfig((c) => ({ ...c, llmPriority: e.target.value }))}
              >
                <option value="gemini-first">Gemini 2.5 Flash → Agnes 3.0 Flash → Edge</option>
                <option value="agnes-first">Agnes 3.0 Flash → Gemini 2.5 Flash → Edge</option>
                <option value="local-only">Chỉ dùng Local Edge NLU (Offline)</option>
              </select>
            </label>

            <label>
              Số đoạn RAG đính kèm (Top-K)
              <input
                type="number"
                min={1}
                max={8}
                value={config.ragTopK}
                onChange={(e) => setConfig((c) => ({ ...c, ragTopK: Number(e.target.value) }))}
              />
            </label>
          </div>

          <label className="adm-check">
            <input
              type="checkbox"
              checked={Boolean(config.ragEnabled)}
              onChange={(e) => setConfig((c) => ({ ...c, ragEnabled: e.target.checked }))}
            />
            <span>Bật RAG Grounding: tự động tra cứu kho học liệu khi học sinh hỏi đáp qua giọng nói / AI Tutor</span>
          </label>

          <label className="adm-block">
            System Prompt hướng dẫn Gia sư AI
            <textarea
              rows={5}
              value={config.tutorSystemPrompt}
              onChange={(e) => setConfig((c) => ({ ...c, tutorSystemPrompt: e.target.value }))}
            />
          </label>

          <div className="adm-form-foot">
            <small>Thay đổi được lưu trực tiếp lên Server và áp dụng cho mọi thiết bị Robot đang kết nối.</small>
            <button type="submit" className="adm-btn-primary" disabled={busy}>
              <ShieldCheck size={13} /> Lưu cấu hình Server
            </button>
          </div>
        </form>
      )}
    </div>
  )
}
