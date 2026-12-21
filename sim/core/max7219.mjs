// MAX7219 serial 8x8 LED matrix driver emulator (16-bit SPI-like words, latched on CS rising edge).

export class MAX7219 {
  constructor() {
    this.reset()
  }

  reset() {
    this.digits = new Uint8Array(8) // digit 0 = row 0 (top) ... digit 7 = row 7 (bottom)
    this.decodeMode = 0x00
    this.intensity = 0x00
    this.scanLimit = 0x07
    this.shutdown = true
    this.displayTest = false
    this.version = 0
  }

  writesDigit(address, data) {
    return address >= 1 && address <= 8
  }

  writeRegister(address, data) {
    const addr = address & 0x0f
    const value = data & 0xff
    let changed = true
    switch (addr) {
      case 0x01:
      case 0x02:
      case 0x03:
      case 0x04:
      case 0x05:
      case 0x06:
      case 0x07:
      case 0x08:
        changed = this.digits[addr - 1] !== value
        this.digits[addr - 1] = value
        break
      case 0x09:
        changed = this.decodeMode !== value
        this.decodeMode = value
        break
      case 0x0a:
        changed = this.intensity !== value
        this.intensity = value & 0x0f
        break
      case 0x0b:
        changed = this.scanLimit !== (value & 0x07)
        this.scanLimit = value & 0x07
        break
      case 0x0c:
        changed = this.shutdown !== (value === 0)
        this.shutdown = value === 0
        break
      case 0x0f:
        changed = this.displayTest !== (value !== 0)
        this.displayTest = value !== 0
        break
      default:
        return
    }
    if (changed) this.version++
  }

  isLit() {
    return !this.shutdown && !this.displayTest
  }

  getRows() {
    return this.digits
  }
}
