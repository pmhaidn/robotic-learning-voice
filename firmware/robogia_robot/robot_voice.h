#pragma once

#include "config.h"

/*
 * DFPlayer Mini voice playback over a one-way software UART on D12 (PB4).
 * The teacher's recordings for the 24 questions are stored as tracks 1..24 on
 * the module's microSD card; track N+1 belongs to question bank index N.
 */
class RobotVoice {
 public:
  void begin();
  void playTrack(uint8_t track);
  void stop();

 private:
  void sendCommand(uint8_t command, uint16_t param);
  void sendByte(uint8_t value);
};
