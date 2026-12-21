import test from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'
import { parseIntelHex } from '../core/intelHex.mjs'
import { RobotSim } from '../core/RobotSim.mjs'
import { EEPROMBackend } from '../core/eeprom.mjs'

const firmwareHex = fs.readFileSync(new URL('../../firmware/build/robogia_robot.ino.hex', import.meta.url), 'utf8')
const bank = JSON.parse(fs.readFileSync(new URL('../../content/questions.json', import.meta.url), 'utf8'))
const parsedFirmware = parseIntelHex(firmwareHex)

const pad = (text, width = 20) => text.padEnd(width, ' ').slice(0, width)
const stripTrailing = (rows) => rows.map((row) => row.replace(/\s+$/, ''))

function wrapLines(text, width = 20) {
  const lines = []
  let line = ''
  for (const word of text.split(/\s+/)) {
    if (line && line.length + 1 + word.length > width) {
      lines.push(line)
      line = word
    } else {
      line = line ? `${line} ${word}` : word
    }
  }
  if (line) lines.push(line)
  while (lines.length < 2) lines.push('')
  return lines.map((entry) => pad(entry, width))
}

function place(row, col, text) {
  for (let i = 0; i < text.length && col + i < 20; i++) row[col + i] = text[i]
}

function expectedQuestionRows(question) {
  const lcd = question.lcd
  const [line0, line1] = wrapLines(lcd.prompt)
  const [a, b, c] = lcd.options
  const row2 = Array(20).fill(' ')
  place(row2, 0, `A.${a}`)
  const colB = a.length <= 7 ? 10 : 11
  place(row2, colB, `B.${b}`)
  const row3 = Array(20).fill(' ')
  place(row3, 0, `C.${c}`)
  const colD = Math.max(10, 2 + c.length + 1)
  place(row3, colD, 'D:Goi y')
  return [line0, line1, row2.join(''), row3.join('')]
}

function expectedHintRows(question) {
  const lcd = question.lcd
  const [line0, line1] = wrapLines(lcd.hint)
  return [pad('GOI Y CHO BAN:'), line0, line1, pad('A: Quay lai lam bai')]
}

function expectedFeedbackRows(question, correct, points) {
  const lcd = question.lcd
  const right = question.correct
  const [exp0, exp1] = wrapLines(lcd.explain)
  return [
    pad(correct ? `DUNG ROI! +${points} diem` : 'CHUA DUNG! 0 diem'),
    pad(`Dap an: ${'ABC'[right]}.${lcd.options[right]}`),
    exp0,
    exp1,
  ]
}

function expectedResultRows(subject, correctCount, score, stars, newRecord, best) {
  const short = ['TOAN', 'TVIET', 'KHOA', 'ANH'][subject]
  return [
    pad(`HOAN THANH - ${short}`),
    pad(`Dung ${correctCount}/5  Sao ${stars}/3`),
    pad(newRecord ? `Diem ${score} MOI KY LUC!` : `Diem ${score}  Ki luc ${best}`),
    pad('A:Mon khac B:Lam lai'),
  ]
}

const MENU_ROWS = [
  pad('     CHON MON HOC'),
  pad('A.Toan  B.TiengViet'),
  pad('C.KhoaHoc D.TiengAnh'),
  pad('Chon A-D de bat dau'),
]

function createSim(eepromBackend = new EEPROMBackend()) {
  const sim = new RobotSim({ program: parsedFirmware.program, firmwareBytes: parsedFirmware.byteLength, eepromBackend })
  const events = []
  const serial = []
  sim.onEvent = (event) => events.push(event)
  sim.onSerialLine = (line) => serial.push(line)
  return { sim, events, serial, eepromBackend }
}

function bootToMenu(context) {
  const { sim, events } = context
  const ok = sim.runUntil(() => events.some((event) => event.type === 'MENU'), 4500, 5)
  assert.equal(ok, true, 'firmware should reach the menu after boot')
  sim.runMs(40)
}

function tap(context, button, settleMs = 180, holdMs = 90) {
  context.sim.tapButton(button, holdMs)
  context.sim.runMs(settleMs)
}

function lastEvent(context, type) {
  for (let i = context.events.length - 1; i >= 0; i--) {
    if (context.events[i].type === type) return context.events[i]
  }
  return null
}

function eventsOfType(context, type) {
  return context.events.filter((event) => event.type === type)
}

function sampleAudio(sim, ms, stepMs = 10) {
  const frequencies = []
  for (let t = 0; t < ms; t += stepMs) {
    sim.runMs(stepMs)
    const snapshot = sim.getSnapshot()
    if (snapshot.audio.active) frequencies.push(Math.round(snapshot.audio.frequency))
  }
  return frequencies
}

function hasFrequency(sample, target, tolerance = 4) {
  return sample.some((value) => Math.abs(value - target) <= tolerance)
}

function sampleMatrix(sim, ms, stepMs = 20) {
  const frames = []
  for (let t = 0; t < ms; t += stepMs) {
    sim.runMs(stepMs)
    frames.push(Array.from(sim.getSnapshot().matrix.rows))
  }
  return frames
}

test('Intel HEX parser validates records and rejects corrupted firmware', () => {
  assert.ok(parsedFirmware.byteLength > 10000 && parsedFirmware.byteLength < 32256)
  const tampered = firmwareHex.replace(/:100000000C/, ':100000000D')
  assert.throws(() => parseIntelHex(tampered), /checksum/i)
  assert.throws(() => parseIntelHex('not a hex file'), /Invalid Intel HEX/i)
})

test('boot -> menu: real AVR firmware drives LCD, MAX7219 face, buzzer and status LED', () => {
  const context = createSim()
  const { sim, events } = context

  // LCD init takes ~100 ms; sample the boot melody (523, 659, 784, 1047 Hz) from its start.
  sim.runMs(140)
  const bootTones = sampleAudio(sim, 620, 8)
  assert.ok(
    [523, 659, 784, 1047].every((freq) => hasFrequency(bootTones, freq, 6)),
    `boot melody frequencies missing: sampled ${JSON.stringify([...new Set(bootTones)].slice(0, 12))}`,
  )

  let snapshot = sim.getSnapshot()
  assert.deepEqual(stripTrailing(snapshot.lcd.lines), [
    '      ROBOGIA UBOT',
    '   Gia su ATmega328P',
    '  Dang khoi dong...',
    '    AVR 16MHz - 5V',
  ])
  assert.ok(events.some((event) => event.type === 'BOOT'))
  const profile = events.find((event) => event.type === 'PROFILE')
  assert.deepEqual(profile.values, ['0', '0', '0', '0', '0', '0', '0', '0', '0'])

  // MAX7219 initialised for raw row writes and face frames written
  assert.equal(snapshot.matrix.lit, true)
  assert.equal(snapshot.matrix.intensity, 3)
  assert.ok(snapshot.matrix.rows.some((row) => row !== 0), 'LED matrix should show a face frame')
  assert.equal(snapshot.leds.active, false, 'status LED stays off during boot')
  assert.deepEqual(snapshot.profile, { valid: true, bestScores: [0, 0, 0, 0], bestStars: [0, 0, 0, 0], sessions: 0 })

  // Buzzer is toggled by Timer1 (tone()) at real note frequencies; the melody was verified above.
  const reachedMenu = sim.runUntil(() => events.some((event) => event.type === 'MENU'), 2600, 5)
  assert.equal(reachedMenu, true)
  sim.runMs(60)
  snapshot = sim.getSnapshot()
  assert.deepEqual(snapshot.lcd.lines, MENU_ROWS)
  assert.equal(snapshot.leds.active, true, 'status LED turns on when the robot is ready')
  assert.equal(snapshot.matrix.lit, true)
  assert.ok(snapshot.lcd.lines.every((line) => line.length === 20))
})

test('adaptive math quiz: 5/5 correct path earns 3 stars, 110 XP, stores high score in EEPROM', () => {
  const context = createSim()
  const { sim, events } = context
  bootToMenu(context)
  events.length = 0

  // Menu: A selects Math
  tap(context, 0, 220)
  assert.deepEqual(lastEvent(context, 'START').values, ['0'])
  const firstAsk = lastEvent(context, 'ASK')
  assert.deepEqual(firstAsk.values, ['1', '0', '1', '0'])
  assert.deepEqual(sim.getSnapshot().lcd.lines, expectedQuestionRows(bank[0]))

  // Predicted adaptive route when every answer is correct: bank 0 (L1), 2 (L2), 4 (L3), 5 (L3), 3 (L2)
  const route = [
    { ask: ['1', '0', '1', '0'], button: 1, bank: 0, points: 10, score: 10 },
    { ask: ['2', '2', '2', '10'], button: 0, bank: 2, points: 20, score: 30 },
    { ask: ['3', '4', '3', '30'], button: 1, bank: 4, points: 30, score: 60 },
    { ask: ['4', '5', '3', '60'], button: 1, bank: 5, points: 30, score: 90 },
    { ask: ['5', '3', '2', '90'], button: 0, bank: 3, points: 20, score: 110 },
  ]

  route.forEach((step, index) => {
    if (index > 0) {
      assert.deepEqual(lastEvent(context, 'ASK').values, step.ask, `ask ${index + 1} adaptive selection`)
    }
    assert.deepEqual(sim.getSnapshot().lcd.lines, expectedQuestionRows(bank[step.bank]), `LCD question ${index + 1}`)

    sim.tapButton(step.button, 90)
    const tones = sampleAudio(sim, 420, 8)
    sim.runMs(80)
    const answer = lastEvent(context, 'ANS')
    assert.deepEqual(
      answer.values,
      ['1', String(step.button), String(bank[step.bank].correct), String(step.points), String(step.score), String(index + 1), String(index + 1)],
    )
    assert.deepEqual(
      sim.getSnapshot().lcd.lines,
      expectedFeedbackRows(bank[step.bank], true, step.points),
      `LCD feedback ${index + 1}`,
    )
    assert.ok(hasFrequency(tones, 659, 6) || hasFrequency(tones, 784, 6) || hasFrequency(tones, 1047, 6), 'correct melody should play')

    // Happy face frames on MAX7219 (smile rows or open-mouth rows)
    const frames = sampleMatrix(sim, 180, 20)
    assert.ok(frames.some((frame) => frame[1] === 0x24 && frame[2] === 0x5a), 'happy face frames expected on the matrix')

    if (index < route.length - 1) {
      tap(context, 0, 240) // A: continue to the next question
    } else {
      tap(context, 0, 260) // A: finish the quiz after the last feedback
    }
  })

  const result = lastEvent(context, 'RESULT')
  assert.deepEqual(result.values, ['0', '5', '110', '3', '1', '110', '1'])
  assert.deepEqual(sim.getSnapshot().lcd.lines, expectedResultRows(0, 5, 110, 3, true, 110))

  const profile = sim.readProfile()
  assert.deepEqual(profile, { valid: true, bestScores: [110, 0, 0, 0], bestStars: [3, 0, 0, 0], sessions: 1 })
  assert.deepEqual(Array.from(context.eepromBackend.memory.slice(0, 14)), [
    0x52, 0x47, 0x42, 0x31, // "RGB1"
    110, 0, 0, 0, // best scores
    3, 0, 0, 0, // best stars
    1, 0, // sessions (uint16 LE)
  ])

  // Victory melody + celebrate dance frames
  const resultTones = sampleAudio(sim, 420, 8)
  assert.ok(hasFrequency(resultTones, 523, 6) || hasFrequency(resultTones, 659, 6) || hasFrequency(resultTones, 784, 6))
  sim.runMs(300)
  const celebrateFrames = sampleMatrix(sim, 360, 20)
  assert.ok(
    celebrateFrames.some((frame) => frame[4] === 0x3c && (frame[5] === 0x7e || frame[5] === 0x3c)),
    'celebrate frames should animate on the LED matrix',
  )
})

test('replay + wrong answers: 2-star run keeps the old high score, wrong melody and hint flow work', () => {
  const context = createSim()
  const { sim, events } = context
  bootToMenu(context)
  events.length = 0

  // Pick Math, play the 3-star run quickly (same route as the previous test).
  tap(context, 0, 200)
  const perfectPath = [
    [1, 0], [0, 2], [1, 4], [1, 5], [0, 3],
  ]
  perfectPath.forEach(([button], index) => {
    tap(context, button, 220)
    tap(context, 0, index === 4 ? 260 : 220) // feedback -> next / result
  })
  assert.deepEqual(lastEvent(context, 'RESULT').values, ['0', '5', '110', '3', '1', '110', '1'])

  // RESULT: B replays the same subject
  events.length = 0
  tap(context, 1, 240)
  assert.deepEqual(lastEvent(context, 'START').values, ['0'])
  assert.deepEqual(lastEvent(context, 'ASK').values, ['1', '0', '1', '0'])
  assert.equal(sim.readProfile().sessions, 1, 'replay does not touch EEPROM until a quiz completes')

  // Q1: wrong C (correct is B) -> wrong melody, sad face, no points
  sim.tapButton(2, 90)
  const wrongTones = sampleAudio(sim, 520, 8)
  assert.ok(hasFrequency(wrongTones, 392, 6) || hasFrequency(wrongTones, 330, 6) || hasFrequency(wrongTones, 262, 6), 'wrong melody should play')
  assert.deepEqual(lastEvent(context, 'ANS').values, ['0', '2', '1', '0', '0', '0', '1'])
  assert.deepEqual(sim.getSnapshot().lcd.lines, expectedFeedbackRows(bank[0], false, 0))
  const sadFrames = sampleMatrix(sim, 600, 20)
  assert.ok(sadFrames.some((frame) => frame[1] === 0x66 && frame[2] === 0x66 && frame[5] === 0x18 && frame[6] === 0x24), 'sad face with frown expected')
  tap(context, 0, 220)

  // Q2: adaptive engine stays on level 1 and picks the other easy question (bank 1)
  assert.deepEqual(lastEvent(context, 'ASK').values, ['2', '1', '1', '0'])
  assert.deepEqual(sim.getSnapshot().lcd.lines, expectedQuestionRows(bank[1]))
  tap(context, 0, 200) // wrong A (correct B)
  assert.deepEqual(lastEvent(context, 'ANS').values, ['0', '0', '1', '0', '0', '0', '2'])
  tap(context, 0, 220)

  // Q3: no level-1 question left -> moves up to level 2 (bank 2), answered correctly for 20 points
  assert.deepEqual(lastEvent(context, 'ASK').values, ['3', '2', '2', '0'])
  tap(context, 0, 200) // A is correct
  assert.deepEqual(lastEvent(context, 'ANS').values, ['1', '0', '0', '20', '20', '1', '3'])
  tap(context, 0, 220)
  assert.deepEqual(lastEvent(context, 'ASK').values, ['4', '4', '3', '20'])

  // Q4: level 3 (bank 4), B is correct (+30)
  tap(context, 1, 200)
  assert.deepEqual(lastEvent(context, 'ANS').values, ['1', '1', '1', '30', '50', '2', '4'])
  tap(context, 0, 220)

  // Q5: level 3 (bank 5), B is correct (+30) -> 3/5 correct, 80 points, 2 stars, not a record
  assert.deepEqual(lastEvent(context, 'ASK').values, ['5', '5', '3', '50'])
  tap(context, 1, 200)
  assert.deepEqual(lastEvent(context, 'ANS').values, ['1', '1', '1', '30', '80', '3', '5'])
  tap(context, 0, 260)

  const result = lastEvent(context, 'RESULT')
  assert.deepEqual(result.values, ['0', '3', '80', '2', '0', '110', '2'])
  assert.deepEqual(sim.getSnapshot().lcd.lines, expectedResultRows(0, 3, 80, 2, false, 110))
  assert.deepEqual(sim.readProfile(), { valid: true, bestScores: [110, 0, 0, 0], bestStars: [3, 0, 0, 0], sessions: 2 })
  assert.equal(context.eepromBackend.memory[4], 110, 'old best score must be preserved')
  assert.equal(context.eepromBackend.memory[8], 3, 'old best stars must be preserved')
})

test('other subjects, hint screen, feedback-to-menu, and auto-advance work through the same firmware', () => {
  const context = createSim()
  const { sim, events } = context
  bootToMenu(context)

  // Menu B -> Vietnamese, first question bank 6 (answer A: Nhân hóa)
  events.length = 0
  tap(context, 1, 220)
  assert.deepEqual(lastEvent(context, 'START').values, ['1'])
  assert.deepEqual(lastEvent(context, 'ASK').values, ['1', '6', '1', '0'])
  assert.deepEqual(sim.getSnapshot().lcd.lines, expectedQuestionRows(bank[6]))

  // D -> hint screen, thinking face, hint melody; A -> back to the exact same question
  sim.tapButton(3, 90)
  const hintTones = sampleAudio(sim, 380, 8)
  sim.runMs(40)
  assert.deepEqual(lastEvent(context, 'HINT').values, ['6'])
  assert.deepEqual(sim.getSnapshot().lcd.lines, expectedHintRows(bank[6]))
  assert.ok(hasFrequency(hintTones, 880, 6) || hasFrequency(hintTones, 988, 6), 'hint melody should play')
  const thinkFrames = sampleMatrix(sim, 300, 20)
  assert.ok(
    thinkFrames.some((frame) => frame[5] === 0x18 && frame[6] === 0x18 && (frame[1] === 0x60 || frame[1] === 0x66)),
    'thinking face with squinting eye should animate',
  )
  tap(context, 0, 220)
  assert.deepEqual(lastEvent(context, 'RESUME').values, ['6', '0'])
  assert.deepEqual(sim.getSnapshot().lcd.lines, expectedQuestionRows(bank[6]))

  // A answers correctly, then B in feedback returns to the menu (quiz abandoned, not completed)
  tap(context, 0, 200)
  assert.deepEqual(lastEvent(context, 'ANS').values, ['1', '0', '0', '10', '10', '1', '1'])
  tap(context, 1, 220)
  assert.ok(lastEvent(context, 'MENU'))
  assert.equal(sim.readProfile().sessions, 0)

  // Menu C -> Science (bank 12), D -> hint, then let the hint screen auto-return after 5.2 s
  events.length = 0
  tap(context, 2, 220)
  assert.deepEqual(lastEvent(context, 'START').values, ['2'])
  assert.deepEqual(lastEvent(context, 'ASK').values, ['1', '12', '1', '0'])
  assert.deepEqual(sim.getSnapshot().lcd.lines, expectedQuestionRows(bank[12]))
  tap(context, 3, 220)
  const resumeBefore = eventsOfType(context, 'RESUME').length
  sim.runMs(4700)
  assert.equal(eventsOfType(context, 'RESUME').length, resumeBefore, 'hint should last 5.2 s, not 5.0 s')
  const resumed = sim.runUntil(() => eventsOfType(context, 'RESUME').length > resumeBefore, 700, 5)
  assert.equal(resumed, true)
  sim.runMs(40)
  assert.deepEqual(lastEvent(context, 'RESUME').values, ['12', '0'])
  assert.deepEqual(sim.getSnapshot().lcd.lines, expectedQuestionRows(bank[12]))
  tap(context, 1, 220) // B: "Bốc hơi" is right for bank 12? (correct is A for bank 12) -> wrong, then B to menu
  assert.deepEqual(lastEvent(context, 'ANS').values, ['0', '1', '0', '0', '0', '0', '1'])
  tap(context, 1, 220)
  assert.ok(lastEvent(context, 'MENU'))

  // Menu D -> English (bank 18), correct B -> feedback then auto-advance at 3.8 s (without pressing A)
  events.length = 0
  tap(context, 3, 220)
  assert.deepEqual(lastEvent(context, 'START').values, ['3'])
  assert.deepEqual(lastEvent(context, 'ASK').values, ['1', '18', '1', '0'])
  assert.deepEqual(sim.getSnapshot().lcd.lines, expectedQuestionRows(bank[18]))
  tap(context, 1, 200) // correct: cat
  assert.deepEqual(lastEvent(context, 'ANS').values, ['1', '1', '1', '10', '10', '1', '1'])
  const asksBefore = eventsOfType(context, 'ASK').length
  sim.runMs(3400)
  assert.equal(eventsOfType(context, 'ASK').length, asksBefore, 'auto-advance should wait the full 3.8 s feedback time')
  const advanced = sim.runUntil(() => eventsOfType(context, 'ASK').length > asksBefore, 800, 5)
  assert.equal(advanced, true)
  sim.runMs(40)
  assert.deepEqual(lastEvent(context, 'ASK').values, ['2', '20', '2', '10'], 'English moves up to level 2 (bank 20)')
  assert.deepEqual(sim.getSnapshot().lcd.lines, expectedQuestionRows(bank[20]))

  // Answer A (correct: dolphin, +20) and return to menu with B; no completed session yet
  tap(context, 0, 200)
  assert.deepEqual(lastEvent(context, 'ANS').values, ['1', '0', '0', '20', '30', '2', '2'])
  tap(context, 1, 220)
  assert.ok(lastEvent(context, 'MENU'))
  assert.equal(sim.readProfile().sessions, 0)
})

test('EEPROM high scores survive a full power cycle (new ATmega328P instance, same EEPROM)', () => {
  const first = createSim()
  bootToMenu(first)
  tap(first, 0, 200) // Math
  // 4 correct, then finish with 2 stars is impossible (4 correct = 2 stars): use all correct for 3 stars / 110 XP.
  const perfectPath = [[1, 0], [0, 2], [1, 4], [1, 5], [0, 3]]
  perfectPath.forEach(([button], index) => {
    tap(first, button, 220)
    tap(first, 0, index === 4 ? 260 : 220)
  })
  assert.deepEqual(first.sim.readProfile(), { valid: true, bestScores: [110, 0, 0, 0], bestStars: [3, 0, 0, 0], sessions: 1 })

  // Power off / on: brand-new CPU and peripherals, but the EEPROM chip keeps its bytes.
  const savedEeprom = first.eepromBackend.toHex()
  const second = createSim(new EEPROMBackend(1024, savedEeprom))
  bootToMenu(second)
  const profileEvent = second.events.find((event) => event.type === 'PROFILE')
  assert.deepEqual(profileEvent.values, ['110', '0', '0', '0', '3', '0', '0', '0', '1'])
  assert.deepEqual(second.sim.getSnapshot().lcd.lines, MENU_ROWS)

  // A Math replay must see the stored record: a 2-star run cannot overwrite it.
  tap(second, 0, 220)
  // 4 correct answers (10+20+30+30 = 90 points) then one wrong answer on the last question.
  // 4/5 correct -> 2 stars, not a new record (90 < 110).
  const replayPath = [
    { button: 1, correct: true },
    { button: 0, correct: true },
    { button: 1, correct: true },
    { button: 1, correct: true },
    { button: 2, correct: false }, // Q5 bank 3, correct A, choose C
  ]
  replayPath.forEach((step, index) => {
    tap(second, step.button, 220)
    if (index === 0) {
      assert.deepEqual(second.sim.readProfile().bestScores, [110, 0, 0, 0])
    }
    tap(second, 0, index === 4 ? 260 : 220)
  })
  const result = lastEvent(second, 'RESULT')
  assert.deepEqual(result.values, ['0', '4', '90', '2', '0', '110', '2'])
  assert.deepEqual(second.sim.getSnapshot().lcd.lines, expectedResultRows(0, 4, 90, 2, false, 110))
  assert.deepEqual(second.sim.readProfile(), { valid: true, bestScores: [110, 0, 0, 0], bestStars: [3, 0, 0, 0], sessions: 2 })
})

test('voice module: firmware drives a real DFPlayer Mini frame stream over soft-UART on D12', () => {
  const context = createSim()
  const { sim, events } = context
  const voiceLog = []
  sim.onVoice = (event) => voiceLog.push(event)

  bootToMenu(context)
  // setup() sends "set volume 24" during boot; enterMenu() then sends STOP before any track played.
  assert.deepEqual(voiceLog, [{ type: 'VOLUME', volume: 24 }, { type: 'STOP' }])
  assert.deepEqual(sim.getSnapshot().voice, { playing: false, track: 0, volume: 24, version: 2 })

  // Menu A -> Math question bank 0 -> DFPlayer track 1
  events.length = 0
  voiceLog.length = 0
  tap(context, 0, 240)
  assert.deepEqual(lastEvent(context, 'ASK').values, ['1', '0', '1', '0'])
  assert.deepEqual(voiceLog.at(-1), { type: 'PLAY', track: 1 })
  assert.equal(sim.getSnapshot().voice.playing, true)
  assert.equal(sim.getSnapshot().voice.track, 1)

  // D (hint) stops the clip; A (resume) replays the same question track.
  tap(context, 3, 240)
  assert.deepEqual(voiceLog.at(-1), { type: 'STOP' })
  assert.equal(sim.getSnapshot().voice.playing, false)
  tap(context, 0, 240)
  assert.deepEqual(voiceLog.at(-1), { type: 'PLAY', track: 1 })

  // Answer B (correct) -> feedback, then A -> next question bank 2 -> track 3
  tap(context, 1, 240)
  tap(context, 0, 300)
  assert.deepEqual(lastEvent(context, 'ASK').values, ['2', '2', '2', '10'])
  assert.deepEqual(voiceLog.at(-1), { type: 'PLAY', track: 3 })

  // B (wrong on bank 2) -> feedback; B again in feedback -> menu, which stops the voice module.
  tap(context, 1, 300)
  assert.deepEqual(lastEvent(context, 'ANS').values, ['0', '1', '0', '0', '10', '1', '2'])
  tap(context, 1, 300)
  assert.ok(lastEvent(context, 'MENU'))
  assert.deepEqual(voiceLog.at(-1), { type: 'STOP' })
  assert.deepEqual(sim.getSnapshot().voice, { playing: false, track: 0, volume: 24, version: 7 })
})
