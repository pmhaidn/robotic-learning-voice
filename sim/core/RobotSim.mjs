import {
  AVRUSART,
  AVREEPROM,
  AVRIOPort,
  AVRTimer,
  CPU,
  avrInstruction,
  eepromConfig,
  portBConfig,
  portCConfig,
  portDConfig,
  timer0Config,
  timer1Config,
  timer2Config,
  usart0Config,
} from 'avr8js'
import { EEPROMBackend } from './eeprom.mjs'
import { HD44780 } from './hd44780.mjs'
import { MAX7219 } from './max7219.mjs'
import { bytesToProgram } from './intelHex.mjs'

export const CPU_HZ = 16_000_000

// Wiring shared with firmware/robogia_robot/config.h
const LCD_EN = 1 << 6 // D6
const LCD_RS = 1 << 7 // D7
const MAX_CS = 1 << 2 // D10
const MAX_DIN = 1 << 3 // D11
const MAX_CLK = 1 << 5 // D13
const BUZZER = 1 << 1 // D9
const LED_ACTIVE = 1 << 0 // D8
const VOICE_TX = 1 << 4 // D12 -> DFPlayer Mini RX (soft UART, 9600 baud)
const VOICE_BIT_CYCLES = CPU_HZ / 9600
const DF_CMD_PLAY_TRACK = 0x03
const DF_CMD_SET_VOLUME = 0x06
const DF_CMD_STOP = 0x16

export function parseSerialEvent(line) {
  if (!line.startsWith('EVT|')) return null
  const parts = line.split('|')
  return { type: parts[1], values: parts.slice(2), line }
}

export class RobotSim {
  /**
   * @param {object} options
   * @param {Uint16Array|Uint8Array} options.program  AVR program words (or raw flash bytes)
   * @param {number} [options.firmwareBytes]
   * @param {EEPROMBackend} [options.eepromBackend]
   */
  constructor({ program, firmwareBytes = 0, eepromBackend = new EEPROMBackend() } = {}) {
    if (!program) throw new Error('RobotSim requires a program image')
    this.flashWords = program instanceof Uint8Array ? bytesToProgram(program) : program
    this.firmwareBytes = firmwareBytes
    this.eepromBackend = eepromBackend

    this.lcd = new HD44780(20, 4)
    this.max7219 = new MAX7219()

    this.onEvent = null
    this.onSerialLine = null
    this._initRuntime()
    this._attachCallbacks()
  }

  // ------------------------------------------------------------------ runtime

  _initRuntime() {
    this.cpu = new CPU(this.flashWords)
    this.cpu.reset()

    this.pins = { b: 0, c: 0, d: 0 }
    this.pressedMask = 0
    this._autoReleaseAt = [0, 0, 0, 0]
    this._lastPortB = 0
    this._lastPortD = 0

    // MAX7219 bit-bang parser state
    this._spiShift = 0
    this._spiBitCount = 0

    // DFPlayer Mini voice module: soft-UART receiver on D12 + frame parser
    this._voicePin = false
    this._voiceRx = null
    this._voiceBuf = []
    this.voice = { playing: false, track: 0, volume: 0, version: 0 }

    // Buzzer edge tracker
    this._buzzerLevel = false
    this._buzzerEdges = []
    this._lastBuzzerEdgeCycle = 0
    this.buzzerActive = false
    this.buzzerFrequency = 0
    this.buzzerVersion = 0

    // Serial / UART
    this._serialLine = ''
    this.serialLines = []
    this.serialVersion = 0
    this.serialLineVersion = 0

    // External GPIO ports must exist before the timers (timers override pins by port).
    this.portB = new AVRIOPort(this.cpu, portBConfig)
    this.portC = new AVRIOPort(this.cpu, portCConfig)
    this.portD = new AVRIOPort(this.cpu, portDConfig)

    for (let i = 0; i < 4; i++) this.portC.setPin(i, true) // buttons released, pulled up externally/internally

    this.portB.addListener((value, oldValue) => this._handlePortB(value, oldValue))
    this.portD.addListener((value, oldValue) => this._handlePortD(value, oldValue))
    this.portC.addListener((value) => {
      this.pins.c = value
    })

    // Timers: Timer0 = Arduino millis/micros, Timer1 = tone()/buzzer OC1A, Timer2 = spare PWM.
    this.timer0 = new AVRTimer(this.cpu, timer0Config)
    this.timer1 = new AVRTimer(this.cpu, timer1Config)
    this.timer2 = new AVRTimer(this.cpu, timer2Config)

    this.eepromPeripheral = new AVREEPROM(this.cpu, this.eepromBackend, eepromConfig)

    this.usart = new AVRUSART(this.cpu, usart0Config, CPU_HZ)
    this.usart.onByteTransmit = (value) => this._handleSerialByte(value)
  }

  _attachCallbacks() {}

  reset() {
    // Power-cycle the board: CPU, LCD controller, MAX7219 and UART restart; EEPROM survives.
    this.lcd.reset()
    this.max7219.reset()
    this._initRuntime()
    this.serialVersion++
  }

  // --------------------------------------------------------------- GPIO ports

  _handlePortD(value) {
    this.pins.d = value
    const prevEn = (this._lastPortD & LCD_EN) !== 0
    const en = (value & LCD_EN) !== 0
    if (prevEn && !en) {
      // E falling edge: latch the 4-bit bus
      const rs = (value & LCD_RS) !== 0
      const nibble =
        ((value >> 5) & 1) |
        (((value >> 4) & 1) << 1) |
        (((value >> 3) & 1) << 2) |
        (((value >> 2) & 1) << 3)
      this.lcd.pulse(rs, nibble)
    }
    this._lastPortD = value
  }

  _handlePortB(value) {
    this.pins.b = value
    const prev = this._lastPortB

    // --- DFPlayer Mini soft-UART: falling edge = start bit, then sample each bit at its centre ---
    const voiceNow = (value & VOICE_TX) !== 0
    if (this._voicePin && !voiceNow && !this._voiceRx) {
      this._voiceRx = {
        nextSample: this.cpu.cycles + Math.round(VOICE_BIT_CYCLES * 0.5),
        bit: 0,
        value: 0,
      }
    }
    this._voicePin = voiceNow

    // --- Buzzer / Timer1 OC1A edge tracking (D9 = PB1) ---
    const buz = (value & BUZZER) !== 0
    if (buz !== this._buzzerLevel) {
      if (buz) this._buzzerRisingEdge()
      this._buzzerLevel = buz
    }

    // --- MAX7219 bit-bang decoder: CS=D10, DIN=D11, CLK=D13 ---
    const cs = (value & MAX_CS) !== 0
    const prevCs = (prev & MAX_CS) !== 0
    const clk = (value & MAX_CLK) !== 0
    const prevClk = (prev & MAX_CLK) !== 0
    const din = (value & MAX_DIN) !== 0

    if (prevCs && !cs) {
      this._spiShift = 0
      this._spiBitCount = 0
    }
    if (!cs && !prevClk && clk) {
      this._spiShift = ((this._spiShift << 1) | (din ? 1 : 0)) & 0xffff
      this._spiBitCount++
    }
    if (!prevCs && cs) {
      if (this._spiBitCount >= 16) {
        const word = this._spiShift & 0xffff
        this.max7219.writeRegister((word >> 8) & 0x0f, word & 0xff)
      }
      this._spiBitCount = 0
      this._spiShift = 0
    }

    this._lastPortB = value
  }

  _buzzerRisingEdge() {
    const cycle = this.cpu.cycles
    const edges = this._buzzerEdges
    if (edges.length >= 1) {
      const last = edges[edges.length - 1]
      const delta = cycle - last
      if (delta <= 0) return
      if (edges.length >= 2) {
        const previousDelta = last - edges[edges.length - 2]
        // A large period jump means a new note started: restart the averaging window.
        if (delta > previousDelta * 1.3 || delta < previousDelta * 0.7) {
          edges.length = 0
          edges.push(last)
        }
      }
      edges.push(cycle)
      if (edges.length > 5) edges.shift()
      if (edges.length >= 2) {
        const average = (edges[edges.length - 1] - edges[0]) / (edges.length - 1)
        const frequency = CPU_HZ / average
        if (frequency >= 60 && frequency <= 8000) {
          if (!this.buzzerActive || Math.abs(frequency - this.buzzerFrequency) > 0.5) {
            this.buzzerVersion++
          }
          this.buzzerFrequency = frequency
          this.buzzerActive = true
        }
      }
    } else {
      edges.push(cycle)
    }
    this._lastBuzzerEdgeCycle = cycle
  }

  // ------------------------------------------------------------- DFPlayer Mini

  _voiceSample() {
    const rx = this._voiceRx
    if (!rx || this.cpu.cycles < rx.nextSample) return
    const level = this._voicePin

    if (rx.bit === 0) {
      if (level) {
        this._voiceRx = null // a real start bit is LOW
        return
      }
      rx.bit = 1
    } else if (rx.bit <= 8) {
      if (level) rx.value |= 1 << (rx.bit - 1) // UART is LSB first
      rx.bit++
    } else {
      this._voiceRx = null
      if (!level) return // framing error: stop bit must be HIGH
      this._voiceByte(rx.value)
      return
    }
    rx.nextSample += VOICE_BIT_CYCLES
  }

  _voiceByte(byte) {
    const buf = this._voiceBuf
    if (buf.length === 0) {
      if (byte === 0x7e) buf.push(byte)
      return
    }
    buf.push(byte)
    if (buf.length < 10) return
    const frame = buf.splice(0, 10)
    if (frame[9] !== 0xef || frame[2] !== 0x06) return // 7E FF 06 CMD FEEDBACK PARAM_H PARAM_L CHK_H CHK_L EF
    let sum = 0
    for (let i = 1; i <= 6; i++) sum += frame[i]
    if (((sum + ((frame[7] << 8) | frame[8])) & 0xffff) !== 0) return // checksum = 0 - sum(version..param low) as uint16
    this._handleDfCommand(frame[3], (frame[5] << 8) | frame[6])
  }

  _handleDfCommand(command, param) {
    if (command === DF_CMD_SET_VOLUME) {
      this.voice.volume = param
      this.voice.version++
      this.onVoice?.({ type: 'VOLUME', volume: param })
    } else if (command === DF_CMD_PLAY_TRACK) {
      this.voice.playing = true
      this.voice.track = param
      this.voice.version++
      this.onVoice?.({ type: 'PLAY', track: param })
    } else if (command === DF_CMD_STOP) {
      this.voice.playing = false
      this.voice.track = 0
      this.voice.version++
      this.onVoice?.({ type: 'STOP' })
    }
  }

  // ----------------------------------------------------------------- buttons

  _setButtonState(index, pressed) {
    if (index < 0 || index > 3) return
    const bit = 1 << index
    const wasPressed = (this.pressedMask & bit) !== 0
    if (pressed === wasPressed) return
    if (pressed) this.pressedMask |= bit
    else {
      this.pressedMask &= ~bit
      this._autoReleaseAt[index] = 0
    }
    // Buttons short to GND with pull-ups: pressed = external LOW.
    this.portC.setPin(index, !pressed)
  }

  /** Press and hold a button for holdMs of simulated time (auto-released by the runtime). */
  tapButton(index, holdMs = 90) {
    if (index < 0 || index > 3) return
    this._setButtonState(index, true)
    this._autoReleaseAt[index] = this.cpu.cycles + Math.round((holdMs * CPU_HZ) / 1000)
  }

  /** Direct control (Node tests): hold until the next call with pressed=false. */
  setButton(index, pressed) {
    this._setButtonState(index, Boolean(pressed))
  }

  // ------------------------------------------------------------------ serial

  _handleSerialByte(value) {
    const ch = String.fromCharCode(value & 0xff)
    if (ch === '\n') {
      const line = this._serialLine.replace(/\r$/, '')
      this._serialLine = ''
      if (!line) return
      this.serialLines.push(line)
      if (this.serialLines.length > 300) this.serialLines.shift()
      this.serialVersion++
      this.serialLineVersion++
      const event = parseSerialEvent(line)
      if (event) this.onEvent?.(event)
      this.onSerialLine?.(line, event)
    } else if (ch !== '\r' && this._serialLine.length < 220) {
      this._serialLine += ch
    }
  }

  // -------------------------------------------------------------- simulation

  _service() {
    const cycle = this.cpu.cycles
    for (let i = 0; i < 4; i++) {
      const at = this._autoReleaseAt[i]
      if (at && cycle >= at) this._setButtonState(i, false)
    }
    if (this.buzzerActive && cycle - this._lastBuzzerEdgeCycle > (CPU_HZ * 28) / 1000) {
      this.buzzerActive = false
      this.buzzerFrequency = 0
      this._buzzerEdges = []
      this.buzzerVersion++
    }
  }

  /** Execute a precise number of CPU clock cycles. */
  advanceCycles(cycles) {
    if (!(cycles > 0)) return
    const target = this.cpu.cycles + cycles
    let guard = 0
    while (this.cpu.cycles < target && guard++ < 100000) {
      this._voiceSample()
      // Run at most 4096 instructions per chunk, but stop at the next soft-UART bit centre.
      // The check also runs after every instruction so a start edge seen mid-chunk is honoured.
      let limit = Math.min(target, this.cpu.cycles + 12000)
      const rx = this._voiceRx
      if (rx) {
        const deadline = Math.ceil(rx.nextSample)
        if (deadline < limit) limit = deadline
      }
      let ran = 0
      while (this.cpu.cycles < limit && ran++ < 4096) {
        avrInstruction(this.cpu)
        this.cpu.tick()
        if (this._voiceRx && this.cpu.cycles >= this._voiceRx.nextSample) break
      }
      this._voiceSample()
      this._service()
    }
  }

  runMs(ms) {
    this.advanceCycles(Math.round((ms * CPU_HZ) / 1000))
  }

  /** Run simulated time until predicate returns truthy or timeout (for tests). */
  runUntil(predicate, timeoutMs = 5000, stepMs = 2) {
    const deadline = this.cpu.cycles + Math.round((timeoutMs * CPU_HZ) / 1000)
    while (this.cpu.cycles < deadline) {
      if (predicate(this)) return true
      this.runMs(stepMs)
    }
    return Boolean(predicate(this))
  }

  // ------------------------------------------------------------- profile/UI

  readProfile() {
    const m = this.eepromBackend.memory
    const valid = m[0] === 0x52 && m[1] === 0x47 && m[2] === 0x42 && m[3] === 0x31 // "RGB1"
    if (!valid) {
      return { valid: false, bestScores: [0, 0, 0, 0], bestStars: [0, 0, 0, 0], sessions: 0 }
    }
    return {
      valid: true,
      bestScores: [m[4], m[5], m[6], m[7]],
      bestStars: [m[8], m[9], m[10], m[11]],
      sessions: m[12] | (m[13] << 8),
    }
  }

  getSerialLines() {
    return this.serialLines.slice()
  }

  getSnapshot() {
    const p = this.readProfile()
    return {
      cpu: {
        cycles: this.cpu.cycles,
        timeMs: this.cpu.cycles / (CPU_HZ / 1000),
        pc: this.cpu.pc,
        frequency: CPU_HZ,
      },
      lcd: {
        version: this.lcd.version,
        lines: this.lcd.getLines(),
        ddram: this.lcd.ddram.slice(),
        cgram: this.lcd.cgram.slice(),
        rowOffsets: this.lcd.rowOffsets,
        cols: this.lcd.cols,
        rows: this.lcd.rows,
        displayOn: this.lcd.displayOn,
      },
      matrix: {
        version: this.max7219.version,
        rows: this.max7219.digits.slice(),
        lit: this.max7219.isLit(),
        intensity: this.max7219.intensity,
      },
      pins: { b: this.pins.b, c: this.pins.c, d: this.pins.d },
      leds: { active: (this.pins.b & LED_ACTIVE) !== 0 },
      buttons: this.pressedMask,
      audio: { active: this.buzzerActive, frequency: this.buzzerFrequency, version: this.buzzerVersion },
      voice: { ...this.voice },
      profile: p,
      eepromVersion: this.eepromBackend.version,
      serialVersion: this.serialVersion,
    }
  }
}
