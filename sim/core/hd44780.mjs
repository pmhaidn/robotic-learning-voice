// Wire-level HD44780 (20x4) character LCD emulator.
// It listens to the E/RS/D4..D7 pins driven by LiquidCrystal (4-bit parallel mode).

const DDRAM_SIZE = 128
const CGRAM_SIZE = 64

export class HD44780 {
  constructor(cols = 20, rows = 4) {
    this.cols = cols
    this.rows = rows
    this.rowOffsets =
      rows >= 4 ? [0x00, 0x40, cols, 0x40 + cols] : rows === 2 ? [0x00, 0x40] : [0x00]
    this.ddram = new Uint8Array(DDRAM_SIZE)
    this.cgram = new Uint8Array(CGRAM_SIZE)
    this.reset()
  }

  reset() {
    this.ddram.fill(0x20)
    this.cgram.fill(0x00)
    this.fourBit = false
    this.pendingHigh = null
    this.ac = 0
    this.cgramAddr = 0
    this.cgramMode = false
    this.entryIncrement = true
    this.entryShift = false
    this.displayOn = false
    this.cursorOn = false
    this.blinkOn = false
    this.twoLine = false
    this.font5x10 = false
    this.shift = 0
    this.version++
  }

  /** One E pulse: rs = RS pin, nibble = D4..D7 (bit0 = D4 ... bit3 = D7). */
  pulse(rs, nibble) {
    const value = nibble & 0x0f
    if (!this.fourBit) {
      // Still in 8-bit init mode: D0..D3 are not wired, so the low nibble is 0.
      this._processByte((value << 4) & 0xff, rs)
    } else {
      if (this.pendingHigh === null) {
        this.pendingHigh = value
        return
      }
      const byte = ((this.pendingHigh & 0x0f) << 4) | value
      this.pendingHigh = null
      this._processByte(byte, rs)
    }
    this.version++
  }

  _processByte(byte, rs) {
    if (rs) {
      if (this.cgramMode) {
        this.cgram[this.cgramAddr & 0x3f] = byte & 0x3f
        this.cgramAddr = (this.cgramAddr + (this.entryIncrement ? 1 : -1)) & 0x3f
      } else {
        this.ddram[this.ac & 0x7f] = byte
        this.ac = (this.ac + (this.entryIncrement ? 1 : -1)) & 0x7f
      }
      return
    }

    if (byte & 0x80) {
      this.cgramMode = false
      this.ac = byte & 0x7f
    } else if (byte & 0x40) {
      this.cgramMode = true
      this.cgramAddr = byte & 0x3f
    } else if (byte & 0x20) {
      // Function set. DL=0 selects the 4-bit interface.
      this.fourBit = (byte & 0x10) === 0
      if (this.fourBit) this.pendingHigh = null
      this.twoLine = (byte & 0x08) !== 0
      this.font5x10 = (byte & 0x04) !== 0
    } else if (byte & 0x10) {
      // Cursor / display shift (rarely used by LiquidCrystal)
      if (byte & 0x08) this.shift = Math.max(-colsLimit(this), Math.min(colsLimit(this), this.shift + ((byte & 0x04) ? 1 : -1)))
    } else if (byte & 0x08) {
      this.displayOn = (byte & 0x04) !== 0
      this.cursorOn = (byte & 0x02) !== 0
      this.blinkOn = (byte & 0x01) !== 0
    } else if (byte & 0x04) {
      this.entryIncrement = (byte & 0x02) !== 0
      this.entryShift = (byte & 0x01) !== 0
    } else if (byte & 0x02) {
      this.ac = 0
      this.cgramMode = false
    } else if (byte & 0x01) {
      this.ddram.fill(0x20)
      this.ac = 0
      this.cgramMode = false
      this.entryIncrement = true
    }
  }

  get address() {
    return this.ac
  }

  getRowAddress(row) {
    return this.rowOffsets[row] ?? 0
  }

  /** Decimal codes of the visible characters for a row (0..cols-1). */
  rowCodes(row) {
    const base = this.getRowAddress(row)
    const codes = []
    for (let col = 0; col < this.cols; col++) {
      codes.push(this.ddram[(base + col) & 0x7f])
    }
    return codes
  }

  /** UTF-8-ish text view: custom glyphs are shown as '#', unknown codes as ' '. */
  rowText(row) {
    return this.rowCodes(row)
      .map((code) => {
        if (code < 0x08) return '#'
        if (code >= 0x20 && code <= 0x7e) return String.fromCharCode(code)
        return ' '
      })
      .join('')
  }

  getLines() {
    const lines = []
    for (let row = 0; row < this.rows; row++) lines.push(this.rowText(row))
    return lines
  }

  /** 5x8 bitmap of a glyph cell, top row first, 5 bits per row (bit4 = leftmost pixel). */
  glyphRows(code, cgramOverride = this.cgram) {
    if (code < 0x08) {
      const out = new Uint8Array(8)
      for (let y = 0; y < 8; y++) out[y] = cgramOverride[code * 8 + y] & 0x1f
      return out
    }
    return null
  }
}

function colsLimit(lcd) {
  return Math.max(0, lcd.cols - 1)
}
