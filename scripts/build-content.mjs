// Generates the AVR PROGMEM question bank and the UI copy from content/questions.json.
// Run: node scripts/build-content.mjs
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const sourcePath = path.join(root, 'content', 'questions.json')
const cppPath = path.join(root, 'firmware', 'robogia_robot', 'questions.cpp')
const jsPath = path.join(root, 'src', 'data', 'questionBank.js')

const questions = JSON.parse(fs.readFileSync(sourcePath, 'utf8'))
const errors = []
const LCD_COLS = 20
const QUIZ_LENGTH = 5

function fail(index, message) {
  errors.push(`Q${String(index).padStart(2, '0')}: ${message}`)
}

function isAsciiPrintable(value) {
  return typeof value === 'string' && /^[\x20-\x7E]+$/.test(value)
}

function wrapWords(text, width = LCD_COLS) {
  const lines = []
  let current = ''
  for (const word of text.split(/\s+/).filter(Boolean)) {
    if (word.length > width) return null
    if (current && current.length + 1 + word.length > width) {
      lines.push(current)
      current = word
    } else {
      current = current ? `${current} ${word}` : word
    }
  }
  if (current) lines.push(current)
  return lines
}

const cEscape = (value) => value.replace(/\\/g, '\\\\').replace(/"/g, '\\"')

if (!Array.isArray(questions) || questions.length !== 24) {
  fail('*', `expected 24 questions, got ${Array.isArray(questions) ? questions.length : typeof questions}`)
}

const generatedCppStrings = []
const generatedCppTable = []
const generatedJs = []

questions.forEach((question, index) => {
  const label = `Q${String(index).padStart(2, '0')}`
  const { subject, level, correct, lcd } = question
  const expectedSubject = Math.floor(index / 6)
  const expectedLevel = [1, 1, 2, 2, 3, 3][index % 6]

  if (subject !== expectedSubject) fail(index, `subject ${subject} must be ${expectedSubject} (grouped 6 per subject)`)
  if (level !== expectedLevel) fail(index, `level ${level} must be ${expectedLevel} for this slot`)
  if (![0, 1, 2].includes(correct)) fail(index, `correct index ${correct} must be 0..2`)

  const ui = question.ui
    ? { prompt: question.ui.prompt, options: question.ui.options, explain: question.ui.explain, hint: question.ui.hint }
    : { prompt: lcd?.prompt, options: lcd?.options, explain: lcd?.explain, hint: lcd?.hint }

  if (!lcd || !Array.isArray(lcd.options) || lcd.options.length !== 3) {
    fail(index, 'lcd.options must contain 3 entries')
    return
  }
  if (!Array.isArray(ui.options) || ui.options.length !== 3) {
    fail(index, 'ui.options must contain 3 entries')
    return
  }

  const lcdStrings = {
    P: lcd.prompt,
    A: lcd.options[0],
    B: lcd.options[1],
    C: lcd.options[2],
    E: lcd.explain,
    H: lcd.hint,
  }

  for (const [field, value] of Object.entries(lcdStrings)) {
    if (!isAsciiPrintable(value)) {
      fail(index, `lcd.${field} must be printable ASCII, got ${JSON.stringify(value)}`)
    }
  }

  const promptLines = wrapWords(lcd.prompt ?? '')
  if (!promptLines || promptLines.length > 2) fail(index, `lcd prompt must wrap into 2 LCD lines: ${JSON.stringify(promptLines)}`)
  if ((lcd.prompt ?? '').length > 40) fail(index, `lcd prompt is ${lcd.prompt.length} chars (max 40)`)

  const optionLimits = [8, 7, 9]
  lcd.options.forEach((option, i) => {
    if (option.length > optionLimits[i]) fail(index, `lcd option ${'ABC'[i]} is ${option.length} chars (max ${optionLimits[i]})`)
  })
  const colB = lcd.options[0].length <= 7 ? 10 : 11
  if (colB + 2 + lcd.options[1].length > LCD_COLS) fail(index, 'A/B option row overflows 20 columns')
  const colD = Math.max(10, 2 + lcd.options[2].length + 1)
  if (colD + 8 > LCD_COLS) fail(index, 'C option + "D:Goi y" row overflows 20 columns')

  for (const field of ['explain', 'hint']) {
    const lines = wrapWords(lcd[field] ?? '')
    if (!lines || lines.length > 2) fail(index, `lcd.${field} must wrap into 2 LCD lines: ${JSON.stringify(lines)}`)
    if ((lcd[field] ?? '').length > 40) fail(index, `lcd.${field} is ${lcd[field].length} chars (max 40)`)
  }

  // ---- C++ PROGMEM definitions ----
  for (const [suffix, value] of Object.entries(lcdStrings)) {
    generatedCppStrings.push(`static const char ${label}_${suffix}[] PROGMEM = "${cEscape(value)}";`)
  }
  generatedCppTable.push(
    `  { ${label}_P, {${label}_A, ${label}_B, ${label}_C}, ${label}_E, ${label}_H, ${correct}, ${level} },  // Q${String(index).padStart(2, '0')} · subject ${subject}`,
  )

  // ---- JS copy for the readable coach panel ----
  generatedJs.push({
    id: index,
    subject,
    level,
    correct,
    prompt: ui.prompt,
    options: ui.options,
    explain: ui.explain,
    hint: ui.hint,
    lcd: {
      prompt: lcd.prompt,
      options: lcd.options,
      explain: lcd.explain,
      hint: lcd.hint,
    },
  })
})

if (errors.length) {
  console.error('Question bank validation failed:')
  for (const error of errors) console.error('  -', error)
  process.exit(1)
}

const cpp = `// AUTO-GENERATED from content/questions.json by scripts/build-content.mjs — do not edit by hand.
#include "questions.h"
#include "config.h"
#include <avr/pgmspace.h>

namespace {

/*
 * 24 questions: 4 subjects x 6 questions (2 per difficulty level).
 * Inside a subject: level 1, level 1, level 2, level 2, level 3, level 3.
 * Every string lives in its own PROGMEM array so the 2 KB SRAM stays free for the quiz engine.
 */
${generatedCppStrings.join('\n')}

static const Question BANK[] PROGMEM = {
${generatedCppTable.join('\n')}
};

}  // namespace

uint8_t questionBankSize() {
  return sizeof(BANK) / sizeof(BANK[0]);
}

uint8_t questionBankSubjectCount() {
  return questionBankSize() / QUESTIONS_PER_SUBJECT;
}

void loadQuestionFromBank(uint8_t bankIndex, Question& out) {
  if (bankIndex >= questionBankSize()) {
    bankIndex = 0;
  }
  memcpy_P(&out, &BANK[bankIndex], sizeof(Question));
}
`

const js = `// AUTO-GENERATED from content/questions.json by scripts/build-content.mjs — do not edit by hand.

export const QUIZ_LENGTH = ${QUIZ_LENGTH}
export const QUESTIONS_PER_SUBJECT = 6

export const SUBJECT_INFO = [
  { index: 0, key: 'math', name: 'Toán', short: 'TOAN', color: '#0B8F80', soft: '#D9F4EE', ring: 'rgba(14,159,142,.2)' },
  { index: 1, key: 'viet', name: 'Tiếng Việt', short: 'TVIET', color: '#D35F36', soft: '#FBE5DB', ring: 'rgba(211,95,54,.2)' },
  { index: 2, key: 'science', name: 'Khoa học', short: 'KHOA', color: '#2F73D9', soft: '#DEEAFF', ring: 'rgba(47,115,217,.2)' },
  { index: 3, key: 'english', name: 'Tiếng Anh', short: 'ANH', color: '#7551D9', soft: '#EAE2FF', ring: 'rgba(117,81,217,.2)' },
]

export const QUESTION_BANK = ${JSON.stringify(generatedJs, null, 2)}
`

fs.writeFileSync(cppPath, cpp, 'utf8')
fs.writeFileSync(jsPath, js, 'utf8')
console.log(`Generated ${questions.length} questions -> firmware/robogia_robot/questions.cpp (${Buffer.byteLength(cpp)} bytes) and src/data/questionBank.js (${Buffer.byteLength(js)} bytes)`)
