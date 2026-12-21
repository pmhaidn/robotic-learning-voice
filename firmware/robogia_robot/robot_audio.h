#pragma once

#include <Arduino.h>
#include "config.h"

enum MelodyId : uint8_t {
  MEL_BOOT = 0,
  MEL_CORRECT,
  MEL_WRONG,
  MEL_HINT,
  MEL_WIN,
  MEL_TRY,
};

/** Non-blocking piezo melody player. Uses the Arduino tone() Timer1 engine on D9. */
class RobotAudio {
public:
  struct Note {
    uint16_t freq;
    uint16_t ms;
  };

  void begin();
  void play(MelodyId melody);
  void stop();
  void update();

private:
  const Note* notes = nullptr;
  uint8_t noteCount = 0;
  uint8_t noteIndex = 0;
  uint32_t noteStartMs = 0;
  bool playing = false;

  void startNote(uint32_t now);
};
