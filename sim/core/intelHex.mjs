// Intel HEX (I8HEX/I32HEX) loader for the ATmega328P 32 KB flash.

export function parseIntelHex(text, flashSize = 32768) {
  const bytes = new Uint8Array(flashSize)
  bytes.fill(0xff)
  let upper = 0
  let maxAddress = -1
  let records = 0
  let sawEof = false

  const lines = String(text).split(/\r?\n/)
  for (const rawLine of lines) {
    const line = rawLine.trim()
    if (!line) continue
    if (!line.startsWith(':')) throw new Error(`Invalid Intel HEX record: ${line.slice(0, 24)}`)
    const hex = line.slice(1)
    if (hex.length < 10 || hex.length % 2 !== 0) throw new Error('Truncated Intel HEX record')

    const data = new Uint8Array(hex.length / 2)
    for (let i = 0; i < data.length; i++) {
      data[i] = parseInt(hex.slice(i * 2, i * 2 + 2), 16)
    }
    if (data.some((value) => Number.isNaN(value))) throw new Error('Non-hex character in Intel HEX')

    const count = data[0]
    if (data.length !== count + 5) throw new Error('Intel HEX byte count mismatch')
    const address = (data[1] << 8) | data[2]
    const type = data[3]
    const checksum = data[data.length - 1]
    let sum = 0
    for (let i = 0; i < data.length; i++) sum += data[i]
    if ((sum & 0xff) !== 0) throw new Error('Intel HEX checksum mismatch')

    records++
    if (type === 0x00) {
      const base = upper + address
      if (base + count > flashSize) throw new Error(`Firmware does not fit ATmega328P flash (32 KB)`)
      for (let i = 0; i < count; i++) {
        bytes[base + i] = data[4 + i]
        if (base + i > maxAddress) maxAddress = base + i
      }
    } else if (type === 0x01) {
      sawEof = true
      break
    } else if (type === 0x02) {
      upper = ((data[4] << 8) | data[5]) << 4
    } else if (type === 0x04) {
      upper = (((data[4] << 8) | data[5]) << 16) >>> 0
    } else if (type === 0x03 || type === 0x05) {
      // Start address records are irrelevant for reset-vector execution.
    } else {
      throw new Error(`Unsupported Intel HEX record type 0x${type.toString(16)}`)
    }
  }

  if (!records) throw new Error('Empty Intel HEX file')
  if (!sawEof) throw new Error('Intel HEX file is missing the end-of-file record')
  if (maxAddress < 0) throw new Error('Intel HEX file contains no code')

  return {
    bytes,
    byteLength: maxAddress + 1,
    program: bytesToProgram(bytes),
  }
}

export function bytesToProgram(bytes) {
  const words = new Uint16Array(bytes.length >> 1)
  words.fill(0xffff)
  for (let i = 0; i < bytes.length; i += 2) {
    words[i >> 1] = bytes[i] | ((bytes[i + 1] ?? 0xff) << 8)
  }
  return words
}
