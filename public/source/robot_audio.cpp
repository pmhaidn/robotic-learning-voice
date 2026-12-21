#include "robot_audio.h"
#include <avr/pgmspace.h>

namespace {

static const RobotAudio::Note NOTE_BOOT[] PROGMEM = {
  {523, 90}, {659, 90}, {784, 90}, {1047, 160}, {0, 0}
};
static const RobotAudio::Note NOTE_CORRECT[] PROGMEM = {
  {659, 80}, {784, 80}, {1047, 170}, {0, 0}
};
static const RobotAudio::Note NOTE_WRONG[] PROGMEM = {
  {392, 130}, {330, 130}, {262, 220}, {0, 0}
};
static const RobotAudio::Note NOTE_HINT[] PROGMEM = {
  {880, 70}, {988, 110}, {0, 0}
};
static const RobotAudio::Note NOTE_WIN[] PROGMEM = {
  {523, 100}, {659, 100}, {784, 100}, {1047, 150}, {784, 90}, {1047, 250}, {0, 0}
};
static const RobotAudio::Note NOTE_TRY[] PROGMEM = {
  {523, 130}, {659, 230}, {0, 0}
};

}  // namespace

void RobotAudio::begin() {
  pinMode(PIN_BUZZER, OUTPUT);
  digitalWrite(PIN_BUZZER, LOW);
  playing = false;
}

void RobotAudio::play(MelodyId melody) {
  switch (melody) {
    case MEL_BOOT:    notes = NOTE_BOOT;    noteCount = 5; break;
    case MEL_CORRECT: notes = NOTE_CORRECT; noteCount = 4; break;
    case MEL_WRONG:   notes = NOTE_WRONG;   noteCount = 4; break;
    case MEL_HINT:    notes = NOTE_HINT;    noteCount = 3; break;
    case MEL_WIN:     notes = NOTE_WIN;     noteCount = 7; break;
    case MEL_TRY:     notes = NOTE_TRY;     noteCount = 3; break;
    default:          notes = nullptr;      noteCount = 0; break;
  }
  noteIndex = 0;
  playing = notes != nullptr && noteCount > 1;
  startNote(millis());
}

void RobotAudio::stop() {
  playing = false;
  noTone(PIN_BUZZER);
}

void RobotAudio::update() {
  if (!playing) return;
  const uint32_t now = millis();
  const uint16_t duration = pgm_read_word(&notes[noteIndex].ms);
  if ((uint32_t)(now - noteStartMs) < duration) return;

  noteIndex++;
  if (noteIndex >= noteCount) {
    stop();
    return;
  }
  startNote(now);
}

void RobotAudio::startNote(uint32_t now) {
  const uint16_t freq = pgm_read_word(&notes[noteIndex].freq);
  noteStartMs = now;
  if (freq == 0) {
    stop();
    return;
  }
  tone(PIN_BUZZER, freq);
}
