// Compiles the ATmega328P firmware with arduino-cli (AVR-GCC) and writes build-info.json.
// Run: node scripts/build-firmware.mjs
import { execFileSync } from 'node:child_process'
import crypto from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const cli = path.join(root, 'tools', process.platform === 'win32' ? 'arduino-cli.exe' : 'arduino-cli')
const configFile = path.join(root, 'tools', 'arduino-cli.yaml')
const sketchDir = path.join(root, 'firmware', 'robogia_robot')
const outputDir = path.join(root, 'firmware', 'build')

if (!fs.existsSync(cli)) {
  console.error(`arduino-cli not found at ${cli}. See README.md for setup.`)
  process.exit(1)
}

fs.mkdirSync(outputDir, { recursive: true })

console.log('Compiling firmware for arduino:avr:uno (ATmega328P @ 16 MHz)...')
const args = [
  'compile',
  '--fqbn', 'arduino:avr:uno',
  '--config-file', configFile,
  '--output-dir', outputDir,
  '--warnings', 'default',
  sketchDir,
]

let output = ''
try {
  output = execFileSync(cli, args, { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] })
} catch (error) {
  output = `${error.stdout ?? ''}\n${error.stderr ?? ''}`
  console.error(output)
  process.exit(1)
}

const clean = output.replace(/\x1b\[[0-9;]*m/g, '')
const flashMatch = clean.match(/Sketch uses (\d+) bytes/)
const ramMatch = clean.match(/Global variables use (\d+) bytes/)
if (!flashMatch || !ramMatch) {
  console.error(clean)
  console.error('Could not read flash/RAM usage from arduino-cli output.')
  process.exit(1)
}

const flashBytes = Number(flashMatch[1])
const ramBytes = Number(ramMatch[1])
const flashMax = 32256
const ramMax = 2048
if (flashBytes > flashMax) throw new Error(`Firmware is too large for flash: ${flashBytes}/${flashMax}`)
if (ramBytes > ramMax) throw new Error(`Global RAM usage exceeds ATmega328P SRAM: ${ramBytes}/${ramMax}`)

const hexPath = path.join(outputDir, 'robogia_robot.ino.hex')
const hex = fs.readFileSync(hexPath, 'utf8')
const sourceFiles = fs
  .readdirSync(sketchDir)
  .filter((file) => /\.(ino|cpp|h)$/.test(file))
  .sort()

const info = {
  name: 'ROBOGIA_AVR',
  title: 'RoboGia AVR Tutor Robot',
  version: '1.1.0',
  mcu: 'ATmega328P',
  board: 'Arduino Uno',
  fqbn: 'arduino:avr:uno',
  clockHz: 16000000,
  voltage: '5 V',
  toolchain: 'avr-gcc 7.3.0 · arduino:avr 1.8.8',
  compilerFlags: '-Os -std=gnu++11 -mmcu=atmega328p -DF_CPU=16000000UL -DARDUINO=10819',
  compiledAt: new Date().toISOString(),
  flashBytes,
  flashMax,
  flashPercent: Math.round((flashBytes / flashMax) * 100),
  ramBytes,
  ramMax,
  ramPercent: Math.round((ramBytes / ramMax) * 100),
  hexFile: 'firmware/build/robogia_robot.ino.hex',
  hexDownloadName: 'robogia_robot.ino.hex',
  hexChars: hex.length,
  sha256: crypto.createHash('sha256').update(hex).digest('hex'),
  sourceFiles: sourceFiles.map((file) => `firmware/robogia_robot/${file}`),
  wiring: [
    { pin: 'D2–D7', port: 'PD2–PD7', connects: 'HD44780 LCD 20×4 (4-bit: D4–D7, EN, RS)' },
    { pin: 'D9', port: 'PB1 / OC1A', connects: 'Piezo buzzer (Timer1 tone())' },
    { pin: 'D8', port: 'PB0', connects: 'Status LED (active high)' },
    { pin: 'D10–D13', port: 'PB2, PB3, PB4, PB5', connects: 'MAX7219 8×8 LED matrix (CS, DIN, CLK) + D12 → DFPlayer Mini RX (soft-UART 9600 baud)' },
    { pin: 'A0–A3', port: 'PC0–PC3', connects: 'Buttons A, B, C, D (to GND, INPUT_PULLUP)' },
  ],
}

fs.writeFileSync(
  path.join(outputDir, 'build-info.json'),
  JSON.stringify(info, null, 2) + '\n',
  'utf8',
)
fs.writeFileSync(path.join(root, 'public', 'robogia_robot.ino.hex'), hex, 'utf8')
fs.mkdirSync(path.join(root, 'public', 'source'), { recursive: true })
for (const file of sourceFiles) {
  fs.copyFileSync(path.join(sketchDir, file), path.join(root, 'public', 'source', file))
}

console.log(`OK: flash ${flashBytes}/${flashMax} bytes (${info.flashPercent}%), RAM ${ramBytes}/${ramMax} bytes (${info.ramPercent}%)`)
console.log(`HEX: ${hexPath} (${Buffer.byteLength(hex)} chars), sha256 ${info.sha256.slice(0, 16)}…`)
console.log(`build-info.json written; public/robogia_robot.ino.hex and public/source/*.c* updated.`)
