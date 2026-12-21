#include "robot_ui.h"

#include <avr/pgmspace.h>
#include <stdio.h>
#include <string.h>

namespace {

/*
 * 8x8 LED matrix frames, one byte per row (bit 7 = leftmost column).
 * The MAX7219 digit registers are wired row-wise: digit 0 = top row, digit 7 = bottom row.
 * 0: idle       1: blink      2: look left   3: look right
 * 4-5: thinking 6-7: happy    8-9: sad       10-13: celebrate dance
 */
static const uint8_t FACE_FRAMES[][8] PROGMEM = {
  {0x00, 0x66, 0x66, 0x66, 0x00, 0x24, 0x18, 0x00},  // 0  idle
  {0x00, 0x00, 0x00, 0x66, 0x00, 0x24, 0x18, 0x00},  // 1  blink
  {0x00, 0xCC, 0xCC, 0xCC, 0x00, 0x24, 0x18, 0x00},  // 2  look left
  {0x00, 0x33, 0x33, 0x33, 0x00, 0x24, 0x18, 0x00},  // 3  look right
  {0x00, 0x60, 0x66, 0x00, 0x00, 0x18, 0x18, 0x00},  // 4  thinking A (one eye squints)
  {0x00, 0x66, 0x60, 0x00, 0x00, 0x18, 0x18, 0x00},  // 5  thinking B
  {0x00, 0x24, 0x5A, 0x00, 0x00, 0x24, 0x18, 0x00},  // 6  happy smile
  {0x00, 0x24, 0x5A, 0x00, 0x3C, 0x3C, 0x18, 0x00},  // 7  happy open mouth
  {0x00, 0x66, 0x66, 0x40, 0x00, 0x18, 0x24, 0x00},  // 8  sad A (tear up)
  {0x00, 0x66, 0x66, 0x00, 0x40, 0x18, 0x24, 0x00},  // 9  sad B (tear falls)
  {0x00, 0x24, 0x5A, 0x00, 0x3C, 0x3C, 0x18, 0x00},  // 10 celebrate A
  {0x00, 0x5A, 0x24, 0x00, 0x3C, 0x7E, 0x3C, 0x00},  // 11 celebrate B
  {0x00, 0x24, 0x5A, 0x00, 0x3C, 0x7E, 0x3C, 0x00},  // 12 celebrate C
  {0x00, 0x5A, 0x24, 0x00, 0x3C, 0x3C, 0x18, 0x00},  // 13 celebrate D
};

void blankRow(char* row) {
  memset(row, ' ', LCD_COLS);
  row[LCD_COLS] = '\0';
}

void placeText(char* row, uint8_t col, const char* text) {
  while (*text && col < LCD_COLS) {
    row[col++] = *text++;
  }
}

void setRowFromFlash(char* row, const char* flashText) {
  blankRow(row);
  uint8_t i = 0;
  while (i < LCD_COLS) {
    const char c = (char)pgm_read_byte(flashText + i);
    if (!c) break;
    row[i++] = c;
  }
}

}  // namespace

RobotUI::RobotUI()
  : lcd(PIN_LCD_RS, PIN_LCD_EN, PIN_LCD_D4, PIN_LCD_D5, PIN_LCD_D6, PIN_LCD_D7),
    faceMode(FACE_BOOT),
    lastFaceFrame(-1) {}

void RobotUI::begin() {
  pinMode(PIN_LED_ACTIVE, OUTPUT);
  digitalWrite(PIN_LED_ACTIVE, LOW);

  lcd.begin(LCD_COLS, LCD_ROWS);
  lcd.clear();
  lcd.noCursor();
  lcd.noBlink();

  maxInit();
  setFace(FACE_BOOT);
}

// --------------------------------------------------------------------------
// HD44780 20x4 LCD helpers
// --------------------------------------------------------------------------

void RobotUI::lcdRow(uint8_t row, const char* text) {
  lcd.setCursor(0, row);
  uint8_t n = 0;
  while (n < LCD_COLS) {
    const char c = text[n] ? text[n] : ' ';
    lcd.write((uint8_t)c);
    n++;
  }
}

void RobotUI::writeRows(const char rows[4][LCD_COLS + 1]) {
  for (uint8_t r = 0; r < LCD_ROWS; r++) {
    lcdRow(r, rows[r]);
  }
}

uint8_t RobotUI::wrapText(const char* src, char lines[][LCD_COLS + 1], uint8_t maxLines) {
  for (uint8_t l = 0; l < maxLines; l++) {
    blankRow(lines[l]);
  }

  uint8_t line = 0;
  uint8_t col = 0;
  uint16_t idx = 0;

  while (line < maxLines) {
    char c = (char)pgm_read_byte(src + idx);
    while (c == ' ') {
      idx++;
      c = (char)pgm_read_byte(src + idx);
    }
    if (!c) break;

    char word[LCD_COLS + 1];
    uint8_t wlen = 0;
    while (c && c != ' ') {
      if (wlen < LCD_COLS) word[wlen++] = c;
      idx++;
      c = (char)pgm_read_byte(src + idx);
    }
    word[wlen] = '\0';

    if (col > 0 && col + wlen > LCD_COLS) {
      line++;
      col = 0;
      if (line >= maxLines) break;
    }
    if (col + wlen > LCD_COLS) {
      wlen = LCD_COLS - col;
      word[wlen] = '\0';
    }
    memcpy(&lines[line][col], word, wlen);
    col += wlen;

    if (col >= LCD_COLS) {
      line++;
      col = 0;
    } else if (col < LCD_COLS) {
      lines[line][col++] = ' ';
      if (col >= LCD_COLS) {
        line++;
        col = 0;
      }
    }
  }
  return line;
}

void RobotUI::copyToken(const char* src, char* dst, uint8_t maxLen) {
  uint8_t i = 0;
  while (i < maxLen) {
    const char c = (char)pgm_read_byte(src + i);
    if (!c) break;
    dst[i++] = c;
  }
  dst[i] = '\0';
}

void RobotUI::showBoot() {
  char rows[LCD_ROWS][LCD_COLS + 1];
  setRowFromFlash(rows[0], PSTR("      ROBOGIA UBOT"));
  setRowFromFlash(rows[1], PSTR("   Gia su ATmega328P"));
  setRowFromFlash(rows[2], PSTR("  Dang khoi dong..."));
  setRowFromFlash(rows[3], PSTR("    AVR 16MHz - 5V"));
  writeRows(rows);
  setFace(FACE_BOOT);
}

void RobotUI::showMenu() {
  char rows[LCD_ROWS][LCD_COLS + 1];
  setRowFromFlash(rows[0], PSTR("     CHON MON HOC"));
  setRowFromFlash(rows[1], PSTR("A.Toan  B.TiengViet"));
  setRowFromFlash(rows[2], PSTR("C.KhoaHoc D.TiengAnh"));
  setRowFromFlash(rows[3], PSTR("Chon A-D de bat dau"));
  writeRows(rows);
  setFace(FACE_IDLE);
}

void RobotUI::showQuestion(const Question& q) {
  char rows[LCD_ROWS][LCD_COLS + 1];
  char promptLines[2][LCD_COLS + 1];
  char a[12], b[12], c[12];

  wrapText(q.prompt, promptLines, 2);
  memcpy(rows[0], promptLines[0], LCD_COLS + 1);
  memcpy(rows[1], promptLines[1], LCD_COLS + 1);

  copyToken(q.options[0], a, 11);
  copyToken(q.options[1], b, 11);
  copyToken(q.options[2], c, 11);

  blankRow(rows[2]);
  placeText(rows[2], 0, "A.");
  placeText(rows[2], 2, a);
  const uint8_t lenA = (uint8_t)strlen(a);
  const uint8_t colB = (lenA <= 7) ? 10 : 11;
  placeText(rows[2], colB, "B.");
  placeText(rows[2], colB + 2, b);

  blankRow(rows[3]);
  placeText(rows[3], 0, "C.");
  placeText(rows[3], 2, c);
  const uint8_t lenC = (uint8_t)strlen(c);
  uint8_t colD = (uint8_t)(2 + lenC + 1);
  if (colD < 10) colD = 10;
  if ((uint8_t)(colD + 8) <= LCD_COLS) {
    placeText(rows[3], colD, "D:Goi y");
  }

  writeRows(rows);
  setFace(FACE_IDLE);
}

void RobotUI::showHint(const Question& q) {
  char rows[LCD_ROWS][LCD_COLS + 1];
  char hintLines[2][LCD_COLS + 1];

  setRowFromFlash(rows[0], PSTR("GOI Y CHO BAN:"));
  wrapText(q.hint, hintLines, 2);
  memcpy(rows[1], hintLines[0], LCD_COLS + 1);
  memcpy(rows[2], hintLines[1], LCD_COLS + 1);
  setRowFromFlash(rows[3], PSTR("A: Quay lai lam bai"));
  writeRows(rows);
  setFace(FACE_THINK);
}

void RobotUI::showFeedback(bool correct, uint8_t rightIdx, const Question& q, uint16_t points) {
  char rows[LCD_ROWS][LCD_COLS + 1];
  char expLines[2][LCD_COLS + 1];
  char opt[16];

  blankRow(rows[0]);
  if (correct) {
    snprintf_P(rows[0], LCD_COLS + 1, PSTR("DUNG ROI! +%u diem"), (unsigned int)points);
  } else {
    setRowFromFlash(rows[0], PSTR("CHUA DUNG! 0 diem"));
  }

  copyToken(q.options[rightIdx], opt, 12);
  blankRow(rows[1]);
  snprintf_P(rows[1], LCD_COLS + 1, PSTR("Dap an: %c.%s"), (char)('A' + rightIdx), opt);

  wrapText(q.explain, expLines, 2);
  memcpy(rows[2], expLines[0], LCD_COLS + 1);
  memcpy(rows[3], expLines[1], LCD_COLS + 1);

  writeRows(rows);
  setFace(correct ? FACE_HAPPY : FACE_SAD);
}

void RobotUI::showResult(uint8_t subject, uint8_t correctCount, uint16_t score, uint8_t stars, bool newRecord, uint16_t best) {
  char rows[LCD_ROWS][LCD_COLS + 1];
  char subjectShort[8];

  switch (subject) {
    case SUBJ_MATH:    copyToken(PSTR("TOAN"), subjectShort, 7); break;
    case SUBJ_VIET:    copyToken(PSTR("TVIET"), subjectShort, 7); break;
    case SUBJ_SCIENCE: copyToken(PSTR("KHOA"), subjectShort, 7); break;
    default:           copyToken(PSTR("ANH"), subjectShort, 7); break;
  }

  blankRow(rows[0]);
  snprintf_P(rows[0], LCD_COLS + 1, PSTR("HOAN THANH - %s"), subjectShort);

  blankRow(rows[1]);
  snprintf_P(rows[1], LCD_COLS + 1, PSTR("Dung %u/5  Sao %u/3"), (unsigned int)correctCount, (unsigned int)stars);

  blankRow(rows[2]);
  if (newRecord) {
    snprintf_P(rows[2], LCD_COLS + 1, PSTR("Diem %u MOI KY LUC!"), (unsigned int)score);
  } else {
    snprintf_P(rows[2], LCD_COLS + 1, PSTR("Diem %u  Ki luc %u"), (unsigned int)score, (unsigned int)best);
  }

  setRowFromFlash(rows[3], PSTR("A:Mon khac B:Lam lai"));
  writeRows(rows);

  if (stars >= 3) setFace(FACE_CELEBRATE);
  else if (stars == 2) setFace(FACE_HAPPY);
  else setFace(FACE_IDLE);
}

// --------------------------------------------------------------------------
// MAX7219 8x8 LED matrix (bit-banged)
// --------------------------------------------------------------------------

void RobotUI::maxInit() {
  pinMode(PIN_MAX_CS, OUTPUT);
  pinMode(PIN_MAX_DIN, OUTPUT);
  pinMode(PIN_MAX_CLK, OUTPUT);
  digitalWrite(PIN_MAX_CS, HIGH);
  digitalWrite(PIN_MAX_CLK, LOW);
  digitalWrite(PIN_MAX_DIN, LOW);

  maxWrite(0x0F, 0x00);  // display test: off
  maxWrite(0x0C, 0x01);  // shutdown register: normal operation
  maxWrite(0x09, 0x00);  // decode mode: no decode (raw rows)
  maxWrite(0x0B, 0x07);  // scan limit: all 8 digits
  maxWrite(0x0A, 0x03);  // intensity: 3/15
  for (uint8_t row = 0; row < 8; row++) {
    maxWrite((uint8_t)(row + 1), 0x00);
  }
}

void RobotUI::maxWrite(uint8_t addr, uint8_t data) {
  digitalWrite(PIN_MAX_CS, LOW);
  shiftOut(PIN_MAX_DIN, PIN_MAX_CLK, MSBFIRST, addr);
  shiftOut(PIN_MAX_DIN, PIN_MAX_CLK, MSBFIRST, data);
  digitalWrite(PIN_MAX_CS, HIGH);
}

void RobotUI::writeFaceRows(const uint8_t rows[8]) {
  for (uint8_t row = 0; row < 8; row++) {
    maxWrite((uint8_t)(row + 1), rows[row]);
  }
}

void RobotUI::setFace(FaceMode mode) {
  if (faceMode != mode) {
    faceMode = mode;
    lastFaceFrame = -1;
  }
}

void RobotUI::updateFace() {
  const uint16_t t = (uint16_t)millis();
  int16_t frame = 0;

  switch (faceMode) {
    case FACE_BOOT: {
      static const uint8_t bootSeq[5] = {0, 2, 0, 3, 6};
      frame = bootSeq[(t / 260) % 5];
      break;
    }
    case FACE_IDLE: {
      const uint16_t phase = t % 4000;
      if (phase < 130) {
        frame = 1;  // blink
      } else {
        const uint8_t step = (uint8_t)((phase - 130) / 720) % 6;
        frame = (step == 1) ? 2 : (step == 3) ? 3 : 0;
      }
      break;
    }
    case FACE_THINK:
      frame = 4 + ((t / 340) & 1);
      break;
    case FACE_HAPPY:
      frame = 6 + ((t / 380) & 1);
      break;
    case FACE_SAD:
      frame = 8 + ((t / 520) & 1);
      break;
    case FACE_CELEBRATE:
      frame = 10 + ((t / 150) & 3);
      break;
    default:
      frame = 0;
      break;
  }

  if (frame == lastFaceFrame) return;
  lastFaceFrame = frame;

  uint8_t rows[8];
  memcpy_P(rows, FACE_FRAMES[frame], 8);
  writeFaceRows(rows);
}
