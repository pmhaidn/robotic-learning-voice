#!/usr/bin/env node
import fs from 'node:fs/promises'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { McpServer } from '@modelcontextprotocol/sdk/server/mcp.js'
import { StdioServerTransport } from '@modelcontextprotocol/sdk/server/stdio.js'
import { z } from 'zod'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const gradesDir = path.join(root, 'public', 'data', 'grades')
const BASE_URL = (process.env.ROBOTIC_WEB_URL || 'http://127.0.0.1:5173').replace(/\/+$/, '')

async function readGradeJson(grade) {
  const g = Math.min(12, Math.max(1, Number(grade) || 9))
  const filePath = path.join(gradesDir, `toan${g}.json`)
  const raw = await fs.readFile(filePath, 'utf8')
  return JSON.parse(raw)
}

async function getUiState() {
  try {
    const resp = await fetch(`${BASE_URL}/api/voice/state`)
    if (!resp.ok) return null
    const data = await resp.json()
    return data.state || null
  } catch {
    return null
  }
}

async function dispatchToUi(toolCalls, replyText = '', speakText = '') {
  try {
    const resp = await fetch(`${BASE_URL}/api/voice/dispatch`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        source: 'mcp',
        toolCalls,
        replyText,
        speakText,
      }),
    })
    const data = await resp.json().catch(() => ({}))
    if (!resp.ok || !data.ok) {
      return {
        ok: false,
        error: data.error || `HTTP ${resp.status} khi gửi lệnh tới Web UI.`,
      }
    }
    return { ok: true, data }
  } catch (err) {
    return {
      ok: false,
      error: `Không kết nối được tới Web UI tại ${BASE_URL} (${err.message}). Hãy đảm bảo đã chạy "npm run dev".`,
    }
  }
}

function textResult(text, isError = false) {
  return {
    content: [{ type: 'text', text }],
    ...(isError ? { isError: true } : {}),
  }
}

const server = new McpServer({
  name: 'robotic-adaptive-learning',
  version: '1.0.0',
})

// 0. robot_select_subject
server.registerTool(
  'robot_select_subject',
  {
    title: 'Chọn môn học (Toán / Tiếng Anh)',
    description: 'Chuyển đổi giữa môn Toán Thích Ứng (math) và Tiếng Anh Thích Ứng (english).',
    inputSchema: {
      subject: z.enum(['math', 'english']).describe('Môn học: math hoặc english'),
    },
    annotations: { readOnlyHint: false, idempotentHint: true },
  },
  async ({ subject }) => {
    const label = subject === 'english' ? 'Tiếng Anh Thích Ứng' : 'Toán Thích Ứng'
    const dispatch = await dispatchToUi(
      [{ name: 'select_subject', args: { subject } }],
      `Đã chuyển sang môn ${label}.`,
    )
    if (!dispatch.ok) return textResult(dispatch.error, true)
    return textResult(`Đã chuyển sang môn ${label}.`)
  },
)

// 1. robot_select_grade
server.registerTool(
  'robot_select_grade',
  {
    title: 'Chọn khối lớp Toán (1–12)',
    description: 'Chuyển giao diện học tập của Robot sang khối lớp Toán từ 1 đến 12 và trả về tóm tắt các chương.',
    inputSchema: {
      grade: z.number().int().min(1).max(12).describe('Khối lớp Toán từ 1 đến 12'),
    },
    annotations: { readOnlyHint: false, idempotentHint: true },
  },
  async ({ grade }) => {
    const curr = await readGradeJson(grade).catch(() => null)
    const dispatch = await dispatchToUi(
      [{ name: 'select_grade', args: { grade } }],
      `Đã chuyển sang chương trình Toán lớp ${grade}.`,
    )
    if (!dispatch.ok) return textResult(dispatch.error, true)
    const chapters = (curr?.chapters || []).map((c, i) => `${i + 1}. ${c.title}`).join('\n')
    return textResult(
      `Đã chuyển sang Toán ${grade} (${curr?.chapters?.length || 0} chương, ${curr?.exams?.length || 0} đề thi).\n${chapters}`,
    )
  },
)

// 2. robot_list_chapters
server.registerTool(
  'robot_list_chapters',
  {
    title: 'Xem danh sách chương & đề thi',
    description: 'Lấy danh sách chương, số bài học và đề thi của khối lớp (mặc định theo khối lớp đang mở trên Robot).',
    inputSchema: {
      grade: z.number().int().min(1).max(12).optional().describe('Khối lớp muốn xem (1–12), bỏ trống để dùng khối hiện tại'),
    },
    annotations: { readOnlyHint: true },
  },
  async ({ grade }) => {
    const state = await getUiState()
    const targetGrade = grade || state?.grade || 9
    const curr = await readGradeJson(targetGrade).catch(() => null)
    if (!curr) return textResult(`Không tìm thấy dữ liệu Toán ${targetGrade}.`, true)

    const chLines = curr.chapters.map(
      (c, i) => `Chương ${i + 1}: ${c.title} (${c.lessons?.length || 0} bài, ${c.quiz?.length || 0} câu)`,
    )
    const exLines = (curr.exams || []).slice(0, 8).map((e, i) => `Đề ${i + 1}: ${e.title}`)
    return textResult(
      `Toán ${targetGrade}:\n${chLines.join('\n')}\n\nKho đề (${curr.exams?.length || 0} đề, hiển thị tối đa 8):\n${exLines.join('\n')}`,
    )
  },
)

// 3. robot_open_lesson
server.registerTool(
  'robot_open_lesson',
  {
    title: 'Mở bài giảng trên màn hình Robot',
    description: 'Mở một bài giảng cụ thể theo số chương và số bài, trả về mục tiêu bài học để Robot đọc cho học sinh.',
    inputSchema: {
      chapterIndex: z.number().int().min(1).max(20).describe('Số thứ tự chương (bắt đầu từ 1)'),
      lessonIndex: z.number().int().min(1).max(15).default(1).describe('Số thứ tự bài trong chương (bắt đầu từ 1)'),
      viewMode: z.enum(['slide', 'full']).optional().describe('Chế độ xem: slide (tóm tắt) hoặc full (bài đầy đủ)'),
    },
    annotations: { readOnlyHint: false, idempotentHint: true },
  },
  async ({ chapterIndex, lessonIndex, viewMode }) => {
    const state = await getUiState()
    const grade = state?.grade || 9
    const curr = await readGradeJson(grade).catch(() => null)
    const ch = curr?.chapters?.[chapterIndex - 1]
    const ls = ch?.lessons?.[lessonIndex - 1]

    const dispatch = await dispatchToUi(
      [{ name: 'open_lesson', args: { chapterIndex, lessonIndex, ...(viewMode ? { viewMode } : {}) } }],
      ls ? `Đang mở ${ls.title}.` : `Đang mở chương ${chapterIndex} bài ${lessonIndex}.`,
    )
    if (!dispatch.ok) return textResult(dispatch.error, true)
    return textResult(
      ls
        ? `Đã mở: ${ls.title} (Toán ${grade}).\nMục tiêu: ${ls.objectives || 'Nắm vững kiến thức trọng tâm.'}`
        : `Đã gửi lệnh mở Chương ${chapterIndex} Bài ${lessonIndex}.`,
    )
  },
)

// 4. robot_navigate_screen
server.registerTool(
  'robot_navigate_screen',
  {
    title: 'Chuyển màn hình Web UI',
    description: 'Chuyển đổi giữa 6 màn hình của ứng dụng: home, placement, lesson, quiz, exams, score.',
    inputSchema: {
      screen: z.enum(['home', 'placement', 'lesson', 'quiz', 'exams', 'score']).describe('Tên màn hình đích'),
    },
    annotations: { readOnlyHint: false, idempotentHint: true },
  },
  async ({ screen }) => {
    const dispatch = await dispatchToUi([{ name: 'navigate_screen', args: { screen } }], `Đã chuyển sang màn hình ${screen}.`)
    if (!dispatch.ok) return textResult(dispatch.error, true)
    return textResult(`Đã chuyển màn hình Web UI sang "${screen}".`)
  },
)

// 5. robot_start_quiz
server.registerTool(
  'robot_start_quiz',
  {
    title: 'Bắt đầu bài luyện tập / kiểm tra / đề thi',
    description: 'Khởi tạo bài trắc nghiệm thích ứng, kiểm tra đầu vào, bài tập chương hoặc mở đề kiểm tra.',
    inputSchema: {
      mode: z.enum(['adaptive', 'placement', 'chapter', 'exam']).default('adaptive').describe('Chế độ làm bài'),
      level: z.enum(['yeu', 'tb', 'kha', 'gioi']).optional().describe('Cấp độ thích ứng (nếu muốn đặt)'),
      examIndex: z.number().int().min(1).max(50).optional().describe('Số thứ tự đề thi khi mode=exam'),
      keyword: z.string().optional().describe('Từ khóa tìm đề thi (ví dụ: giữa kì, cuối kì)'),
    },
    annotations: { readOnlyHint: false },
  },
  async ({ mode, level, examIndex, keyword }) => {
    const toolCall =
      mode === 'exam'
        ? { name: 'open_exam', args: { ...(examIndex ? { examIndex } : {}), ...(keyword ? { keyword } : {}) } }
        : { name: 'reset_quiz', args: { mode, ...(level ? { level } : {}) } }
    const dispatch = await dispatchToUi([toolCall], 'Đã sẵn sàng bài tập mới cho bạn.')
    if (!dispatch.ok) return textResult(dispatch.error, true)
    return textResult(`Đã khởi tạo bài tập (${mode}${keyword ? ` · "${keyword}"` : ''}).`)
  },
)

// 6. robot_get_current_question
server.registerTool(
  'robot_get_current_question',
  {
    title: 'Đọc câu hỏi đang hiển thị',
    description: 'Lấy nội dung câu hỏi, đáp án A/B/C/D và ngữ cảnh màn hình hiện tại của Robot.',
    inputSchema: {},
    annotations: { readOnlyHint: true },
  },
  async () => {
    const state = await getUiState()
    if (!state) {
      return textResult('Chưa nhận được trạng thái từ Web UI. Hãy mở http://127.0.0.1:5173 trên trình duyệt trước.', true)
    }
    if (!state.currentQuestion) {
      return textResult(
        `Hiện đang ở màn hình "${state.screen}" (Toán ${state.grade}, cấp độ ${state.studentLevelLabel}). Chưa có câu hỏi trắc nghiệm nào đang mở.`,
      )
    }
    const q = state.currentQuestion
    const opts = (q.options || []).map((o, i) => `${['A', 'B', 'C', 'D'][i]}. ${o}`).join('\n')
    return textResult(
      `Câu ${state.questionIndex}/${state.totalQuestions} (Mức ${q.level}): ${q.content}\n${opts}\nGợi ý: ${q.hint}`,
    )
  },
)

// 7. robot_submit_answer
server.registerTool(
  'robot_submit_answer',
  {
    title: 'Nộp đáp án trắc nghiệm',
    description: 'Chọn và nộp đáp án A, B, C hoặc D cho câu hỏi đang hiển thị trên màn hình Robot.',
    inputSchema: {
      choice: z.enum(['A', 'B', 'C', 'D']).describe('Đáp án học sinh chọn'),
    },
    annotations: { readOnlyHint: false },
  },
  async ({ choice }) => {
    const dispatch = await dispatchToUi([{ name: 'submit_answer', args: { choice } }], `Đã chọn đáp án ${choice}.`)
    if (!dispatch.ok) return textResult(dispatch.error, true)
    return textResult(`Đã nộp đáp án ${choice} lên giao diện Web.`)
  },
)

// 8. robot_next_question
server.registerTool(
  'robot_next_question',
  {
    title: 'Chuyển câu hỏi tiếp theo / trước đó',
    description: 'Điều hướng câu hỏi trong bài trắc nghiệm (next, prev, first).',
    inputSchema: {
      direction: z.enum(['next', 'prev', 'first']).default('next').describe('Hướng chuyển câu hỏi'),
    },
    annotations: { readOnlyHint: false },
  },
  async ({ direction }) => {
    const dispatch = await dispatchToUi(
      [{ name: 'next_question', args: { direction } }],
      direction === 'prev' ? 'Quay lại câu trước.' : 'Chuyển sang câu tiếp theo.',
    )
    if (!dispatch.ok) return textResult(dispatch.error, true)
    return textResult(`Đã chuyển câu hỏi (${direction}).`)
  },
)

// 9. robot_show_hint
server.registerTool(
  'robot_show_hint',
  {
    title: 'Hiện / ẩn gợi ý câu hỏi',
    description: 'Bật hoặc tắt khung gợi ý và lời giải thích cho câu hỏi hiện tại.',
    inputSchema: {
      visible: z.boolean().default(true).describe('true để hiện gợi ý, false để ẩn'),
    },
    annotations: { readOnlyHint: false, idempotentHint: true },
  },
  async ({ visible }) => {
    const state = await getUiState()
    const hint = state?.currentQuestion?.hint
    const dispatch = await dispatchToUi(
      [
        { name: 'show_hint', args: { visible } },
        ...(visible ? [{ name: 'set_robot_expression', args: { expression: 'encouraging' } }] : []),
      ],
      visible && hint ? `Gợi ý cho bạn: ${hint}` : visible ? 'Đã mở gợi ý.' : 'Đã ẩn gợi ý.',
    )
    if (!dispatch.ok) return textResult(dispatch.error, true)
    return textResult(visible ? `Đã bật gợi ý${hint ? `: ${hint}` : '.'}` : 'Đã ẩn gợi ý.')
  },
)

// 10. robot_set_expression
server.registerTool(
  'robot_set_expression',
  {
    title: 'Đổi biểu cảm khuôn mặt Robot',
    description: 'Thay đổi biểu cảm khuôn mặt Robot trên màn hình.',
    inputSchema: {
      expression: z.enum(['happy', 'thinking', 'listening', 'speaking', 'encouraging', 'surprised']),
    },
    annotations: { readOnlyHint: false, idempotentHint: true },
  },
  async ({ expression }) => {
    const dispatch = await dispatchToUi([{ name: 'set_robot_expression', args: { expression } }])
    if (!dispatch.ok) return textResult(dispatch.error, true)
    return textResult(`Đã đổi biểu cảm Robot sang "${expression}".`)
  },
)

// 11. robot_speak
server.registerTool(
  'robot_speak',
  {
    title: 'Phát giọng nói qua loa Robot (TTS)',
    description: 'Đọc một câu thông báo hoặc giải thích ngắn bằng tiếng Việt qua loa của Robot (tự động chống echo).',
    inputSchema: {
      text: z.string().min(1).max(400).describe('Nội dung tiếng Việt cần phát qua loa'),
    },
    annotations: { readOnlyHint: false },
  },
  async ({ text }) => {
    const dispatch = await dispatchToUi([], text, text)
    if (!dispatch.ok) return textResult(dispatch.error, true)
    return textResult(`Đã gửi lệnh phát loa TTS: "${text}"`)
  },
)

// 12. robot_get_progress
server.registerTool(
  'robot_get_progress',
  {
    title: 'Xem điểm số & tiến độ thích ứng',
    description: 'Mở màn hình bảng điểm trên Robot và trả về cấp độ, số câu đúng, XP hiện tại.',
    inputSchema: {},
    annotations: { readOnlyHint: false, idempotentHint: true },
  },
  async () => {
    const state = await getUiState()
    const dispatch = await dispatchToUi(
      [{ name: 'get_score', args: {} }],
      state
        ? `Bạn đang ở cấp độ ${state.studentLevelLabel}, đúng ${state.score}/${state.totalAnswered} câu.`
        : 'Đang mở bảng điểm.',
    )
    if (!dispatch.ok) return textResult(dispatch.error, true)
    return textResult(
      state
        ? `Toán ${state.grade} · Cấp độ: ${state.studentLevelLabel} · Điểm phiên này: ${state.score}/${state.totalAnswered}`
        : 'Đã mở màn hình bảng điểm.',
    )
  },
)

const transport = new StdioServerTransport()
await server.connect(transport)
