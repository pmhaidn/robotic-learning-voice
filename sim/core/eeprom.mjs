// 1024-byte ATmega328P EEPROM backend with persistence hooks.

const HEX = Array.from({ length: 16 }, (_, i) => i.toString(16))

export class EEPROMBackend {
  constructor(size = 1024, hex = null) {
    this.memory = new Uint8Array(size)
    this.memory.fill(0xff)
    this.version = 0
    this.onChange = null
    if (hex) this.loadHex(hex)
  }

  readMemory(address) {
    return this.memory[address % this.memory.length]
  }

  _touch(address, value) {
    const index = address % this.memory.length
    const next = value & 0xff
    if (this.memory[index] === next) return
    this.memory[index] = next
    this.version++
    this.onChange?.(this.memory, this)
  }

  writeMemory(address, value) {
    this._touch(address, value)
  }

  eraseMemory(address) {
    this._touch(address, 0xff)
  }

  toHex() {
    let out = ''
    for (let i = 0; i < this.memory.length; i++) {
      const value = this.memory[i]
      out += HEX[value >> 4] + HEX[value & 0x0f]
    }
    return out
  }

  loadHex(hex) {
    const clean = String(hex).trim()
    if (!/^[0-9a-fA-F]*$/.test(clean) || clean.length !== this.memory.length * 2) return false
    for (let i = 0; i < this.memory.length; i++) {
      this.memory[i] = parseInt(clean.slice(i * 2, i * 2 + 2), 16)
    }
    this.version++
    return true
  }

  loadBytes(bytes) {
    const length = Math.min(bytes.length, this.memory.length)
    this.memory.fill(0xff)
    this.memory.set(bytes.subarray(0, length))
    this.version++
  }
}
