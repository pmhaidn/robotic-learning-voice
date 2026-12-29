import { useState } from 'react'
import { Activity, Cpu, KeyRound, Radio, ShieldCheck, Trash2, Wrench } from 'lucide-react'
import { VOICE_TOOL_SCHEMAS } from '../lib/voiceTools'

export default function VoiceMonitorPanel({ pipeline }) {
  const [subTab, setSubTab] = useState('logs') // 'logs' | 'schemas' | 'config'
  const [keyDraft, setKeyDraft] = useState(pipeline?.apiKey || '')

  const avg = pipeline?.avgLatencies || { sttMs: 0, llmMs: 0, uiMs: 0, ttsMs: 0, totalMs: 0 }

  return (
    <div className="vm-panel">
      <header className="vm-head">
        <div className="vm-title">
          <Activity size={16} />
          <div>
            <h3>Giám sát Pipeline Voice-to-Action</h3>
            <p>
              STT (Web Speech + VAD) → LLM Tool Calling (Gemini 2.5 Flash → Agnes 3.0 Flash → Local Edge) → Real-time UI (SSE{' '}
              <span className={pipeline?.sseConnected ? 'vm-online' : 'vm-offline'}>
                {pipeline?.sseConnected ? 'Online' : 'Offline'}
              </span>
              ) → TTS
            </p>
          </div>
        </div>
        <div className="vm-tabs">
          <button type="button" className={subTab === 'logs' ? 'is-active' : ''} onClick={() => setSubTab('logs')}>
            Nhật ký & Độ trễ ({pipeline?.logs?.length || 0})
          </button>
          <button
            type="button"
            className={subTab === 'schemas' ? 'is-active' : ''}
            onClick={() => setSubTab('schemas')}
          >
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
          <span>STT (Thu âm & Nhận diện)</span>
          <strong>{avg.sttMs} ms</strong>
        </div>
        <div className="vm-metric-card">
          <span>LLM / Tool Calling</span>
          <strong>{avg.llmMs} ms</strong>
        </div>
        <div className="vm-metric-card">
          <span>UI Action (Real-time)</span>
          <strong>{avg.uiMs} ms</strong>
        </div>
        <div className="vm-metric-card">
          <span>TTS (Phát âm thanh)</span>
          <strong>{avg.ttsMs} ms</strong>
        </div>
        <div className="vm-metric-card is-total">
          <span>Tổng độ trễ TB</span>
          <strong>{avg.totalMs} ms</strong>
        </div>
      </section>

      {subTab === 'logs' && (
        <section className="vm-logs">
          <div className="vm-logs-bar">
            <span>Lịch sử thực thi từng chặng</span>
            {pipeline?.logs?.length > 0 && (
              <button type="button" className="vm-clear-btn" onClick={pipeline.clearLogs}>
                <Trash2 size={12} /> Xóa log
              </button>
            )}
          </div>
          {!pipeline?.logs?.length ? (
            <div className="vm-empty">
              Chưa có dữ liệu. Hãy nói hoặc gửi một lệnh ở giao diện Robot học tập (ví dụ: “Mở chương 1 bài 1” hoặc
              “Chọn đáp án B rồi qua câu tiếp”).
            </div>
          ) : (
            <div className="vm-log-list">
              {pipeline.logs.map((item) => (
                <article key={item.id} className={`vm-log-item is-${item.status}`}>
                  <div className="vm-log-top">
                    <span className="vm-log-time">{item.ts}</span>
                    <span className="vm-log-mode">{item.mode}</span>
                    <span className="vm-log-lat">
                      STT {item.sttMs}ms · LLM {item.llmMs}ms · UI {item.uiMs}ms · TTS {item.ttsMs}ms ·{' '}
                      <strong>Σ {item.totalMs}ms</strong>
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
              <Radio size={14} /> Thu âm, VAD & Chống lặp tiếng (Echo Suppression)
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
