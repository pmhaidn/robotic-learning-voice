import { useState } from 'react'
import { Activity, Download, KeyRound, Radio, ShieldCheck, Trash2, Wrench } from 'lucide-react'
import { VOICE_TOOL_SCHEMAS } from '../lib/voiceTools'

function downloadBlob(content, fileName, mimeType) {
  const blob = new Blob([content], { type: mimeType })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = fileName
  a.click()
  URL.revokeObjectURL(url)
}

function LatencyChart({ avg }) {
  const bars = [
    { key: 'STT', val: avg.sttMs || 0, color: '#0ea5e9' },
    { key: 'RAG', val: avg.ragMs || 0, color: '#14b8a6' },
    { key: 'LLM', val: avg.llmMs || 0, color: '#f59e0b' },
    { key: 'UI', val: avg.uiMs || 0, color: '#10b981' },
    { key: 'TTS', val: avg.ttsMs || 0, color: '#8b5cf6' },
  ]
  const maxVal = Math.max(100, ...bars.map((b) => b.val))

  return (
    <div className="vm-chart-card" aria-label="Biểu đồ độ trễ trung bình từng chặng">
      <div className="vm-chart-head">
        <strong>Biểu đồ độ trễ trung bình (ms)</strong>
        <small>Tổng trung bình: {avg.totalMs || 0} ms</small>
      </div>
      <div className="vm-bars">
        {bars.map((b) => {
          const pct = Math.max(b.val > 0 ? 4 : 0, Math.round((b.val / maxVal) * 100))
          return (
            <div key={b.key} className="vm-bar-row">
              <span className="vm-bar-lbl">{b.key}</span>
              <div className="vm-bar-track">
                <div className="vm-bar-fill" style={{ width: `${pct}%`, background: b.color }} />
              </div>
              <strong className="vm-bar-val">{b.val} ms</strong>
            </div>
          )
        })}
      </div>
    </div>
  )
}

export default function VoiceMonitorPanel({ pipeline }) {
  const [subTab, setSubTab] = useState('logs') // 'logs' | 'schemas' | 'config'
  const [keyDraft, setKeyDraft] = useState(pipeline?.apiKey || '')

  const avg = pipeline?.avgLatencies || { sttMs: 0, ragMs: 0, llmMs: 0, uiMs: 0, ttsMs: 0, totalMs: 0 }
  const logs = pipeline?.logs || []

  const exportCsv = () => {
    const header = ['timestamp', 'source', 'mode', 'status', 'stt_ms', 'rag_ms', 'llm_ms', 'ui_ms', 'tts_ms', 'total_ms', 'stt_text', 'tool_calls', 'rag_sources']
    const esc = (v) => `"${String(v ?? '').replace(/"/g, '""')}"`
    const rows = logs.map((l) => [
      l.ts,
      l.source,
      l.mode,
      l.status,
      l.sttMs || 0,
      l.ragMs || 0,
      l.llmMs || 0,
      l.uiMs || 0,
      l.ttsMs || 0,
      l.totalMs || 0,
      l.sttText || '',
      (l.toolCalls || []).map((tc) => tc.name).join('; '),
      (l.ragSources || []).map((s) => `${s.title}(${s.score})`).join('; '),
    ])
    const summaryRow = ['AVERAGE', '-', '-', '-', avg.sttMs, avg.ragMs, avg.llmMs, avg.uiMs, avg.ttsMs, avg.totalMs, '-', '-', '-']
    const csv = [header, ...rows, summaryRow].map((r) => r.map(esc).join(',')).join('\n')
    downloadBlob('\uFEFF' + csv, `robot-voice-latency-${Date.now()}.csv`, 'text/csv;charset=utf-8')
  }

  const exportJson = () => {
    const payload = {
      exportedAt: new Date().toISOString(),
      avgLatenciesMs: avg,
      totalRecords: logs.length,
      records: logs,
    }
    downloadBlob(JSON.stringify(payload, null, 2), `robot-voice-latency-${Date.now()}.json`, 'application/json;charset=utf-8')
  }

  return (
    <div className="vm-panel">
      <header className="vm-head">
        <div className="vm-title">
          <Activity size={16} />
          <div>
            <h3>Giám sát Pipeline Voice-to-Action</h3>
            <p>
              STT → RAG → LLM Tool Calling (Gemini / Agnes / Edge) → Real-time UI (SSE{' '}
              <span className={pipeline?.sseConnected ? 'vm-online' : 'vm-offline'}>
                {pipeline?.sseConnected ? 'Online' : 'Offline'}
              </span>
              ) → TTS
            </p>
          </div>
        </div>
        <div className="vm-tabs">
          <button type="button" className={subTab === 'logs' ? 'is-active' : ''} onClick={() => setSubTab('logs')}>
            Nhật ký &amp; Độ trễ ({logs.length})
          </button>
          <button type="button" className={subTab === 'schemas' ? 'is-active' : ''} onClick={() => setSubTab('schemas')}>
            JSON Schema ({VOICE_TOOL_SCHEMAS.length} Tools)
          </button>
          <button type="button" className={subTab === 'config' ? 'is-active' : ''} onClick={() => setSubTab('config')}>
            Cấu hình LLM / VAD
          </button>
        </div>
      </header>

      {/* Average Latency Cards */}
      <section className="vm-metrics" aria-label="Bảng đo độ trễ trung bình">
        <div className="vm-metric-card">
          <span>STT (Thu âm)</span>
          <strong>{avg.sttMs} ms</strong>
        </div>
        <div className="vm-metric-card">
          <span>RAG (Tra cứu)</span>
          <strong>{avg.ragMs || 0} ms</strong>
        </div>
        <div className="vm-metric-card">
          <span>LLM / Tool Call</span>
          <strong>{avg.llmMs} ms</strong>
        </div>
        <div className="vm-metric-card">
          <span>UI Action</span>
          <strong>{avg.uiMs} ms</strong>
        </div>
        <div className="vm-metric-card">
          <span>TTS (Loa)</span>
          <strong>{avg.ttsMs} ms</strong>
        </div>
        <div className="vm-metric-card is-total">
          <span>Tổng TB</span>
          <strong>{avg.totalMs} ms</strong>
        </div>
      </section>

      {subTab === 'logs' && (
        <>
          <LatencyChart avg={avg} />
          <section className="vm-logs">
            <div className="vm-logs-bar">
              <span>Lịch sử thực thi từng chặng</span>
              <div className="vm-export-actions">
                <button type="button" className="vm-export-btn" disabled={!logs.length} onClick={exportCsv}>
                  <Download size={12} /> Xuất CSV
                </button>
                <button type="button" className="vm-export-btn" disabled={!logs.length} onClick={exportJson}>
                  <Download size={12} /> Xuất JSON
                </button>
                {logs.length > 0 && (
                  <button type="button" className="vm-clear-btn" onClick={pipeline.clearLogs}>
                    <Trash2 size={12} /> Xóa log
                  </button>
                )}
              </div>
            </div>
            {!logs.length ? (
              <div className="vm-empty">
                Chưa có dữ liệu. Hãy nói hoặc gửi một lệnh ở giao diện Robot học tập (ví dụ: “Mở chương 1 bài 1” hoặc
                “Chọn đáp án B rồi qua câu tiếp”).
              </div>
            ) : (
              <div className="vm-log-list">
                {logs.map((item) => (
                  <article key={item.id} className={`vm-log-item is-${item.status}`}>
                    <div className="vm-log-top">
                      <span className="vm-log-time">{item.ts}</span>
                      <span className="vm-log-mode">{item.mode}</span>
                      <span className="vm-log-lat">
                        STT {item.sttMs}ms · RAG {item.ragMs || 0}ms · LLM {item.llmMs}ms · UI {item.uiMs}ms · TTS{' '}
                        {item.ttsMs}ms · <strong>Σ {item.totalMs}ms</strong>
                      </span>
                    </div>
                    <div className="vm-log-body">
                      <div>
                        <strong>STT:</strong> “{item.sttText}”
                      </div>
                      <div>
                        <strong>Tool Calls:</strong>{' '}
                        {item.toolCalls?.length ? (
                          <code>{item.toolCalls.map((tc) => `${tc.name}(${JSON.stringify(tc.args)})`).join(' → ')}</code>
                        ) : (
                          <em>Không có (Out of scope)</em>
                        )}
                      </div>
                      {item.uiResults?.length > 0 && (
                        <div>
                          <strong>UI Result:</strong> {item.uiResults.join(' | ')}
                        </div>
                      )}
                      {item.ragSources?.length > 0 && (
                        <div>
                          <strong>RAG Sources:</strong>{' '}
                          {item.ragSources.map((s) => `${s.title} (${s.score})`).join(' · ')}
                        </div>
                      )}
                      <div>
                        <strong>TTS:</strong> “{item.ttsText}”
                      </div>
                    </div>
                  </article>
                ))}
              </div>
            )}
          </section>
        </>
      )}

      {subTab === 'schemas' && (
        <section className="vm-schemas">
          <div className="vm-schema-grid">
            {VOICE_TOOL_SCHEMAS.map((tool) => (
              <div key={tool.name} className="vm-schema-card">
                <div className="vm-schema-head">
                  <Wrench size={13} />
                  <strong>{tool.name}</strong>
                </div>
                <p>{tool.description}</p>
                <pre>{JSON.stringify(tool.parameters, null, 2)}</pre>
              </div>
            ))}
          </div>
        </section>
      )}

      {subTab === 'config' && (
        <section className="vm-config">
          <div className="vm-config-card">
            <h4>
              <KeyRound size={14} /> Kết nối LLM Tool Calling (Tùy chọn)
            </h4>
            <p>
              Hệ thống ưu tiên <strong>Gemini 2.5 Flash</strong> (Function Calling), tự động fallback sang{' '}
              <strong>Agnes 3.0 Flash</strong> và <strong>Local Edge NLU</strong> khi offline. Bạn có thể nhập Gemini API
              Key (<code>AIza...</code>) khác tại đây nếu muốn ghi đè cấu hình <code>.env.local</code>.
            </p>
            <div className="vm-key-row">
              <input
                type="password"
                value={keyDraft}
                onChange={(e) => setKeyDraft(e.target.value)}
                placeholder="AIza... (để trống để dùng key trong .env.local)"
              />
              <button type="button" onClick={() => pipeline?.updateApiKey(keyDraft.trim())}>
                Lưu cấu hình
              </button>
            </div>
          </div>

          <div className="vm-config-card">
            <h4>
              <Radio size={14} /> Thu âm, VAD &amp; Chống lặp tiếng (Echo Suppression)
            </h4>
            <label className="vm-check">
              <input
                type="checkbox"
                checked={Boolean(pipeline?.vadEnabled)}
                onChange={(e) => pipeline?.setVadEnabled(e.target.checked)}
              />
              <span>Bật VAD (Voice Activity Detection): tự động ngắt thu âm sau 1.5s im lặng</span>
            </label>
            <label className="vm-check">
              <input
                type="checkbox"
                checked={Boolean(pipeline?.wakeWordOn)}
                onChange={(e) => pipeline?.setWakeWordOn(e.target.checked)}
              />
              <span>Bật Wake Word: yêu cầu từ khóa “Robot ơi” / “Hey Robo” trước lệnh</span>
            </label>
            <div className="vm-safe-note">
              <ShieldCheck size={14} />
              <span>
                Chống echo phần mềm: Web Audio bật <code>echoCancellation: true</code> và tự động tạm ngắt STT khi loa
                TTS đang phát (<code>robotState === 'speaking'</code>).
              </span>
            </div>
          </div>
        </section>
      )}
    </div>
  )
}
