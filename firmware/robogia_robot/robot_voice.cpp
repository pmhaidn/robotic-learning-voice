#include "robot_voice.h"

#include <avr/interrupt.h>
#include <avr/io.h>
#include <util/delay.h>

namespace {

constexpr uint8_t DF_START = 0x7E;
constexpr uint8_t DF_VERSION = 0xFF;
constexpr uint8_t DF_LENGTH = 0x06;
constexpr uint8_t DF_END = 0xEF;
constexpr uint8_t DF_NO_FEEDBACK = 0x00;

constexpr uint8_t CMD_PLAY_TRACK = 0x03;
constexpr uint8_t CMD_SET_VOLUME = 0x06;
constexpr uint8_t CMD_STOP = 0x16;

// D12 = PB4 on Arduino Uno. 9600 baud -> one bit = 104.17 us.
constexpr uint8_t VOICE_BIT = 1u << 4;
constexpr uint16_t VOICE_BIT_US = 104;

void voicePin(bool high) {
  if (high) {
    PORTB |= VOICE_BIT;
  } else {
    PORTB &= (uint8_t)~VOICE_BIT;
  }
}

}  // namespace

void RobotVoice::begin() {
  pinMode(PIN_VOICE_TX, OUTPUT);
  digitalWrite(PIN_VOICE_TX, HIGH);  // UART idle level
  sendCommand(CMD_SET_VOLUME, VOICE_VOLUME);
}

void RobotVoice::playTrack(uint8_t track) {
  sendCommand(CMD_PLAY_TRACK, track);
}

void RobotVoice::stop() {
  sendCommand(CMD_STOP, 0);
}

void RobotVoice::sendCommand(uint8_t command, uint16_t param) {
  uint8_t frame[10] = {
    DF_START,
    DF_VERSION,
    DF_LENGTH,
    command,
    DF_NO_FEEDBACK,
    (uint8_t)(param >> 8),
    (uint8_t)(param & 0xFF),
    0,
    0,
    DF_END,
  };

  uint16_t sum = 0;
  for (uint8_t i = 1; i <= 6; i++) sum += frame[i];
  const uint16_t checksum = (uint16_t)(0u - sum);
  frame[7] = (uint8_t)(checksum >> 8);
  frame[8] = (uint8_t)(checksum & 0xFF);

  for (uint8_t i = 0; i < sizeof(frame); i++) sendByte(frame[i]);
}

void RobotVoice::sendByte(uint8_t value) {
  // 8N1, LSB first. Interrupts are masked for the ~1.04 ms frame so Timer0
  // (millis) cannot stretch a data bit; an overflow that happens meanwhile
  // stays pending and is served right after this byte.
  const uint8_t savedSreg = SREG;
  cli();

  voicePin(false);  // start bit
  _delay_us(VOICE_BIT_US);
  for (uint8_t i = 0; i < 8; i++) {
    voicePin((value & (uint8_t)(1u << i)) != 0);
    _delay_us(VOICE_BIT_US);
  }
  voicePin(true);  // stop bit
  _delay_us(VOICE_BIT_US);

  SREG = savedSreg;
}
