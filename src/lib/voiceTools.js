// JSON Schema definitions, parameter validation, and local Vietnamese NLU fallback
// for Voice-to-Action Tool Calling on the Embedded Adaptive Learning Web UI.

export const VOICE_TOOL_SCHEMAS = [
  {
    name: 'open_lesson',
    description: 'Mở một bài giảng hoặc chương học cụ thể trong khóa Toán 9 Thích Ứng.',
    parameters: {
      type: 'object',
      properties: {
        chapterIndex: {
          type: 'integer',
          minimum: 1,
          maximum: 10,
          description: 'Số thứ tự chương (1 đến 10).',
        },
        lessonIndex: {
          type: 'integer',
          minimum: 1,
          maximum: 10,
          description: 'Số thứ tự bài học trong chương (1 trở lên).',
        },
        lessonTitle: {
          type: 'string',
          description: 'Từ khóa tên bài học nếu người dùng không nói rõ số bài.',
        },
      },
      additionalProperties: false,
    },
  },
  {
    name: 'navigate_screen',
    description: 'Chuyển đổi giữa 5 màn hình chính của ứng dụng học tập thích ứng.',
    parameters: {
      type: 'object',
      properties: {
        screen: {
          type: 'string',
          enum: ['home', 'placement', 'lesson', 'quiz', 'exams', 'score'],
          description:
            'Tên màn hình: home (trang chủ), placement (kiểm tra đầu vào), lesson (bài giảng), quiz (trắc nghiệm), exams (kho đề thi), score (bảng điểm).',
        },
      },
      required: ['screen'],
      additionalProperties: false,
    },
  },
  {
    name: 'next_question',
    description: 'Chuyển sang câu hỏi tiếp theo, quay lại câu trước hoặc về câu đầu tiên.',
    parameters: {
      type: 'object',
      properties: {
        direction: {
          type: 'string',
          enum: ['next', 'prev', 'first'],
          description: 'Hướng di chuyển câu hỏi (mặc định next).',
        },
      },
      additionalProperties: false,
    },
  },
  {
    name: 'submit_answer',
    description: 'Chọn và nộp đáp án trắc nghiệm (A, B, C hoặc D) cho câu hỏi hiện tại.',
    parameters: {
      type: 'object',
      properties: {
        choice: {
          type: 'string',
          enum: ['A', 'B', 'C', 'D'],
          description: 'Đáp án người học chọn: A, B, C hoặc D.',
        },
      },
      required: ['choice'],
      additionalProperties: false,
    },
  },
  {
    name: 'show_hint',
    description: 'Hiển thị hoặc ẩn gợi ý và lời giải thích cho câu hỏi hiện tại.',
    parameters: {
      type: 'object',
      properties: {
        visible: {
          type: 'boolean',
          description: 'true để hiện gợi ý, false để ẩn.',
        },
      },
      additionalProperties: false,
    },
  },
  {
    name: 'reset_quiz',
    description: 'Làm lại bài kiểm tra hiện tại hoặc bắt đầu bài luyện tập thích ứng theo cấp độ.',
    parameters: {
      type: 'object',
      properties: {
        mode: {
          type: 'string',
          enum: ['adaptive', 'placement', 'chapter'],
          description: 'Chế độ bài tập: adaptive (thích ứng), placement (đầu vào), chapter (theo chương).',
        },
        level: {
          type: 'string',
          enum: ['yeu', 'tb', 'kha', 'gioi'],
          description: 'Cấp độ thích ứng mong muốn (nếu có).',
        },
      },
      additionalProperties: false,
    },
  },
  {
    name: 'set_robot_expression',
    description: 'Điều khiển biểu cảm khuôn mặt và hoạt ảnh của robot trên màn hình.',
    parameters: {
      type: 'object',
      properties: {
        expression: {
          type: 'string',
          enum: ['happy', 'thinking', 'listening', 'speaking', 'encouraging', 'surprised'],
          description: 'Trạng thái biểu cảm của robot.',
        },
      },
      required: ['expression'],
      additionalProperties: false,
    },
  },
  {
    name: 'get_score',
    description: 'Mở màn hình bảng điểm, cấp độ thích ứng hiện tại và đọc kết quả cho người học.',
    parameters: {
      type: 'object',
      properties: {},
      additionalProperties: false,
    },
  },
  {
    name: 'select_subject',
    description: 'Chuyển đổi môn học giữa Toán Thích Ứng (math) và Tiếng Anh Thích Ứng (english).',
    parameters: {
      type: 'object',
      properties: {
        subject: {
          type: 'string',
          enum: ['math', 'english'],
          description: 'Môn học: math (Toán) hoặc english (Tiếng Anh).',
        },
      },
      required: ['subject'],
      additionalProperties: false,
    },
  },
  {
    name: 'select_grade',
    description: 'Chuyển đổi khối lớp học tập từ Toán 1 đến Toán 12.',
    parameters: {
      type: 'object',
      properties: {
        grade: {
          type: 'integer',
          minimum: 1,
          maximum: 12,
          description: 'Khối lớp từ 1 đến 12.',
        },
      },
      required: ['grade'],
      additionalProperties: false,
    },
  },
  {
    name: 'open_exam',
    description: 'Mở kho đề kiểm tra hoặc chọn một đề thi cụ thể (giữa kỳ, cuối kỳ, luyện thi).',
    parameters: {
      type: 'object',
      properties: {
        examIndex: {
          type: 'integer',
          minimum: 1,
          maximum: 50,
          description: 'Số thứ tự đề thi (1 trở lên).',
        },
        keyword: {
          type: 'string',
          description: 'Từ khóa tìm đề (ví dụ: giữa kỳ, cuối kỳ, vào 10).',
        },
      },
      additionalProperties: false,
    },
  },
]

const SCHEMA_MAP = Object.fromEntries(VOICE_TOOL_SCHEMAS.map((t) => [t.name, t]))

export function validateToolCall(name, rawArgs = {}) {
  const schema = SCHEMA_MAP[name]
  if (!schema) {
    return { ok: false, error: `Công cụ "${name}" không nằm trong danh sách được phép.` }
  }
  const args = rawArgs && typeof rawArgs === 'object' && !Array.isArray(rawArgs) ? rawArgs : {}
  const props = schema.parameters.properties || {}
  const required = schema.parameters.required || []

  for (const reqKey of required) {
    if (args[reqKey] === undefined || args[reqKey] === null || args[reqKey] === '') {
      return { ok: false, error: `Thiếu tham số bắt buộc "${reqKey}" cho ${name}.` }
    }
  }

  const sanitized = {}
  for (const [k, v] of Object.entries(args)) {
    const def = props[k]
    if (!def) continue
    if (def.type === 'integer') {
      const num = Number(v)
      if (!Number.isInteger(num)) return { ok: false, error: `Tham số "${k}" phải là số nguyên.` }
      if (def.minimum !== undefined && num < def.minimum) return { ok: false, error: `Tham số "${k}" phải >= ${def.minimum}.` }
      if (def.maximum !== undefined && num > def.maximum) return { ok: false, error: `Tham số "${k}" phải <= ${def.maximum}.` }
      sanitized[k] = num
    } else if (def.type === 'boolean') {
      sanitized[k] = Boolean(v)
    } else if (def.type === 'string') {
      const str = String(v).trim()
      if (def.enum && !def.enum.includes(str)) {
        return { ok: false, error: `Tham số "${k}"="${str}" không hợp lệ (chấp nhận: ${def.enum.join(', ')}).` }
      }
      sanitized[k] = str
    }
  }

  return { ok: true, name, args: sanitized }
}

export function stripWakeWord(text) {
  return String(text || '')
    .trim()
    .replace(/^(?:hey\s+robo(?:t)?|robot\s+ơi|rô\s*bốt\s+ơi|này\s+robot|trợ\s+lý\s+ơi|ê\s+robot)[,!.\s]*/i, '')
    .trim()
}

const NUM_WORDS = {
  'một': 1, 'mot': 1, '1': 1,
  'hai': 2, '2': 2,
  'ba': 3, '3': 3,
  'bốn': 4, 'bon': 4, 'tư': 4, '4': 4,
  'năm': 5, 'nam': 5, 'lăm': 5, '5': 5,
  'sáu': 6, 'sau': 6, '6': 6,
  'bảy': 7, 'bay': 7, '7': 7,
  'tám': 8, 'tam': 8, '8': 8,
  'chín': 9, 'chin': 9, '9': 9,
  'mười': 10, 'muoi': 10, '10': 10,
}

function parseNumberToken(tok) {
  if (!tok) return null
  const clean = tok.toLowerCase().trim()
  if (NUM_WORDS[clean] !== undefined) return NUM_WORDS[clean]
  const n = Number.parseInt(clean, 10)
  return Number.isFinite(n) ? n : null
}

// Local deterministic Vietnamese NLU supporting multi-step commands and context memory
export function parseVoiceCommandLocal(rawText, context = {}) {
  const cleaned = stripWakeWord(rawText)
  if (!cleaned) {
    return {
      ok: true,
      outOfScope: false,
      toolCalls: [{ name: 'set_robot_expression', args: { expression: 'listening' } }],
      replyText: 'Mình đang nghe đây, bạn muốn mở bài học hay làm trắc nghiệm nào?',
    }
  }

  // Split multi-step utterances by connectors ("và", "rồi", "sau đó")
  const segments = cleaned
    .split(/\s+(?:và|rồi|sau\s+đó|xong\s+rồi)\s+|[,;]+/i)
    .map((s) => s.trim())
    .filter(Boolean)

  const toolCalls = []
  const replyParts = []

  for (const seg of segments) {
    const low = seg.toLowerCase()

    // 1. Submit answer (A/B/C/D or 1/2/3/4 or "đáp án a", "chọn b")
    const ansMatch = low.match(/(?:chọn|đáp\s*án|trả\s*lời|câu\s*trả\s*lời|phương\s*án)?\s*\b([abcd])\b(?:\s|$|\.)/i)
    if (ansMatch && (low.includes('chọn') || low.includes('đáp án') || low.includes('trả lời') || low.length <= 4)) {
      const choice = ansMatch[1].toUpperCase()
      toolCalls.push({ name: 'submit_answer', args: { choice } })
      replyParts.push(`Đã chọn đáp án ${choice}.`)
      continue
    }

    // 2. Hint / explanation ("gợi ý", "khó quá", "giải thích", "giúp mình")
    if (/(gợi\s*ý|khó\s*quá|không\s*biết|giúp\s*mình|giải\s*thích|hướng\s*dẫn)/i.test(low)) {
      const hide = /(ẩn|tắt|đóng)\s*gợi\s*ý/i.test(low)
      toolCalls.push({ name: 'show_hint', args: { visible: !hide } })
      if (!hide) {
        toolCalls.push({ name: 'set_robot_expression', args: { expression: 'encouraging' } })
        const hint = context?.currentQuestion?.hint
        replyParts.push(hint ? `Gợi ý cho bạn: ${hint}` : 'Mình đã mở gợi ý trên màn hình rồi nhé!')
      } else {
        replyParts.push('Đã ẩn gợi ý.')
      }
      continue
    }

    // 3. Next / Prev / First question
    if (/(câu\s*(?:tiếp|sau|kế)|tiếp\s*theo|qua\s*câu|next)/i.test(low)) {
      toolCalls.push({ name: 'next_question', args: { direction: 'next' } })
      replyParts.push('Chuyển sang câu tiếp theo.')
      continue
    }
    if (/(câu\s*(?:trước|lại)|quay\s*lại|trở\s*lại|prev)/i.test(low)) {
      toolCalls.push({ name: 'next_question', args: { direction: 'prev' } })
      replyParts.push('Quay lại câu trước.')
      continue
    }

    // 3a. Switch subject (Toán / Tiếng Anh)
    if (/(tiếng\s*anh|english|anh\s*văn)/i.test(low) && /(học|mở|đổi|chuyển|môn|vào)/i.test(low)) {
      toolCalls.push({ name: 'select_subject', args: { subject: 'english' } })
      replyParts.push('Đang chuyển sang môn Tiếng Anh Thích Ứng.')
      continue
    }
    if (/(môn\s*toán|học\s*toán|chuyển\s*(?:sang|về)\s*toán)/i.test(low) && !/lớp/i.test(low)) {
      toolCalls.push({ name: 'select_subject', args: { subject: 'math' } })
      replyParts.push('Đang chuyển sang môn Toán Thích Ứng.')
      continue
    }

    // 3b. Switch grade (Toán 1..12)
    const gradeMatch = low.match(/(?:toán\s*(?:lớp\s*)?|lớp\s+)(\d{1,2}|một|hai|ba|bốn|năm|sáu|bảy|tám|chín|mười)/i)
    if (gradeMatch && /(?:mở|đổi|chuyển|học|chọn)\s+(?:toán|lớp)/i.test(low)) {
      const g = Math.min(12, Math.max(1, parseNumberToken(gradeMatch[1]) || 9))
      toolCalls.push({ name: 'select_grade', args: { grade: g } })
      replyParts.push(`Đang chuyển sang chương trình Toán lớp ${g}.`)
      continue
    }

    // 3c. Open exam / Kho đề
    if (/(kho\s*đề|đề\s*thi|giữa\s*k[ìỳ]|cuối\s*k[ìỳ]|vào\s*10|đề\s*kiểm\s*tra)/i.test(low)) {
      const exNum = low.match(/đề\s*(?:số\s*)?(\d+)/i)
      const args = {}
      if (exNum) args.examIndex = Math.max(1, Number.parseInt(exNum[1], 10))
      else if (/giữa\s*k[ìỳ]/i.test(low)) args.keyword = 'giữa kì'
      else if (/cuối\s*k[ìỳ]/i.test(low)) args.keyword = 'cuối kì'
      else if (/vào\s*10/i.test(low)) args.keyword = '10'
      toolCalls.push({ name: 'open_exam', args })
      replyParts.push(args.examIndex ? `Đang mở đề số ${args.examIndex}.` : 'Đang mở kho đề kiểm tra.')
      continue
    }

    // 4. Open lesson / chapter
    const chMatch = low.match(/chương\s+(\d+|một|hai|ba|bốn|tư|năm|sáu|bảy|tám|chín|mười)/i)
    const lsMatch = low.match(/bài\s+(\d+|một|hai|ba|bốn|tư|năm|sáu|bảy|tám|chín|mười)/i)
    if (chMatch || lsMatch || /(mở\s+bài|học\s+bài|vào\s+bài|bài\s+giảng)/i.test(low)) {
      const args = {}
      if (chMatch) args.chapterIndex = Math.min(10, Math.max(1, parseNumberToken(chMatch[1]) || 1))
      if (lsMatch) args.lessonIndex = Math.min(10, Math.max(1, parseNumberToken(lsMatch[1]) || 1))
      if (!chMatch && !lsMatch) {
        args.chapterIndex = context?.chapterIndex ? context.chapterIndex + 1 : 1
        args.lessonIndex = 1
      }
      toolCalls.push({ name: 'open_lesson', args })
      replyParts.push(
        `Đang mở${args.chapterIndex ? ` chương ${args.chapterIndex}` : ''}${args.lessonIndex ? ` bài ${args.lessonIndex}` : ''}.`,
      )
      continue
    }

    // 5. Reset quiz / Start placement / Start adaptive quiz
    if (/(làm\s*lại|bắt\s*đầu\s*lại|reset|chơi\s*lại|tạo\s*đề\s*mới)/i.test(low)) {
      const mode = low.includes('đầu vào') ? 'placement' : 'adaptive'
      toolCalls.push({ name: 'reset_quiz', args: { mode } })
      replyParts.push(mode === 'placement' ? 'Bắt đầu lại bài kiểm tra đầu vào.' : 'Đã tạo bộ câu hỏi luyện tập mới.')
      continue
    }

    // 6. Navigate screens
    if (/(trang\s*chủ|về\s*nhà|home|menu)/i.test(low)) {
      toolCalls.push({ name: 'navigate_screen', args: { screen: 'home' } })
      replyParts.push('Quay về trang chủ.')
      continue
    }
    if (/(kiểm\s*tra\s*đầu\s*vào|xếp\s*lớp|placement)/i.test(low)) {
      toolCalls.push({ name: 'navigate_screen', args: { screen: 'placement' } })
      replyParts.push('Mở bài kiểm tra đầu vào xếp lớp.')
      continue
    }
    if (/(trắc\s*nghiệm|làm\s*bài\s*tập|luyện\s*tập|quiz)/i.test(low)) {
      toolCalls.push({ name: 'navigate_screen', args: { screen: 'quiz' } })
      replyParts.push('Mở màn hình trắc nghiệm thích ứng.')
      continue
    }

    // 7. Score / Progress
    if (/(điểm|kết\s*quả|xếp\s*hạng|tiến\s*độ|cấp\s*độ|thống\s*kê)/i.test(low)) {
      toolCalls.push({ name: 'get_score', args: {} })
      const sc = context?.score ?? 0
      const tot = context?.totalAnswered ?? 0
      const lv = context?.studentLevelLabel || 'Trung bình'
      replyParts.push(`Bạn đang ở cấp độ ${lv}, trả lời đúng ${sc} trên ${tot} câu.`)
      continue
    }

    // 8. Robot expression
    if (/(vui\s*lên|cười|biểu\s*cảm|nhảy|chào|hello|xin\s*chào)/i.test(low)) {
      toolCalls.push({ name: 'set_robot_expression', args: { expression: 'happy' } })
      replyParts.push('Xin chào! Mình luôn sẵn sàng học Toán cùng bạn!')
      continue
    }
  }

  // Validate all extracted tool calls
  const validated = []
  const validationErrors = []
  for (const tc of toolCalls) {
    const res = validateToolCall(tc.name, tc.args)
    if (res.ok) validated.push({ name: res.name, args: res.args })
    else validationErrors.push(res.error)
  }

  if (validated.length === 0) {
    return {
      ok: false,
      outOfScope: true,
      toolCalls: [{ name: 'set_robot_expression', args: { expression: 'surprised' } }],
      validationErrors,
      replyText:
        'Xin lỗi, yêu cầu này nằm ngoài phạm vi điều khiển bài học. Bạn có thể nói: "Mở bài 1", "Làm trắc nghiệm", "Chọn đáp án B", "Gợi ý" hoặc "Xem điểm".',
    }
  }

  return {
    ok: true,
    outOfScope: false,
    toolCalls: validated,
    validationErrors,
    replyText: replyParts.join(' '),
  }
}
