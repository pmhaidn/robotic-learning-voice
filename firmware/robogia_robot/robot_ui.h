#pragma once

#include <Arduino.h>
#include <LiquidCrystal.h>
#include "config.h"
#include "questions.h"

/**
 * Physical output layer:
 *  - HD44780 20x4 character LCD (4-bit parallel) on D2..D7
 *  - MAX7219 8x8 LED dot-matrix "face" on D10..D13
 *  - Status LED on D8
 */
class RobotUI {
public:
  RobotUI();

  void begin();
  void setFace(FaceMode mode);
  void updateFace();

  void showBoot();
  void showMenu();
  void showQuestion(const Question& q);
  void showHint(const Question& q);
  void showFeedback(bool correct, uint8_t rightIdx, const Question& q, uint16_t points);
  void showResult(uint8_t subject, uint8_t correctCount, uint16_t score, uint8_t stars, bool newRecord, uint16_t best);

private:
  LiquidCrystal lcd;
  FaceMode faceMode;
  int16_t lastFaceFrame;

  void maxInit();
  void maxWrite(uint8_t addr, uint8_t data);
  void writeFaceRows(const uint8_t rows[8]);

  void writeRows(const char rows[4][LCD_COLS + 1]);
  void lcdRow(uint8_t row, const char* text);
  static uint8_t wrapText(const char* src, char lines[][LCD_COLS + 1], uint8_t maxLines);
  static void copyToken(const char* src, char* dst, uint8_t maxLen);
};
