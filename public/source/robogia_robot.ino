/*
 * RoboGia AVR Tutor Robot
 * Target: Arduino Uno / ATmega328P @ 16 MHz, 5 V
 *
 * A hardware tutor robot:
 *  - 20x4 HD44780 LCD shows questions, hints, feedback and results (Vietnamese without diacritics)
 *  - MAX7219 8x8 LED matrix shows the robot's animated face
 *  - Piezo buzzer plays melodies for correct / wrong / hint / victory events
 *  - DFPlayer Mini on D12 plays the teacher's recorded clip for each question (tracks 1..24)
 *  - 4 push buttons (A, B, C, D) are wired to A0..A3 with internal pull-ups
 *  - EEPROM stores per-subject high scores, best star rating and the number of finished quizzes
 *
 * Quiz flow:
 *  MENU -> A/B/C/D pick subject -> 5 adaptive questions (levels 1..3)
 *  During a question: A/B/C answer, D shows a hint (voice stops, replays on resume)
 *  Feedback: auto-advance after 3.8 s, A skips the wait, B returns to the menu
 *  Result: A picks another subject, B replays the same subject
 *
 * Serial (UART0, 115200 baud) emits machine-readable EVT|... lines for the simulator UI.
 */

#include "config.h"
#include "questions.h"
#include "robot_ui.h"
#include "robot_audio.h"
#include "robot_voice.h"

#include <avr/eeprom.h>
#include <avr/pgmspace.h>

namespace {

RobotUI ui;
RobotAudio audio;
RobotVoice voice;

enum Mode : uint8_t {
  MODE_BOOT = 0,
  MODE_MENU,
  MODE_ASK,
  MODE_HINT,
  MODE_FEEDBACK,
  MODE_RESULT,
};

constexpr uint8_t EE_MAGIC0 = 0;
constexpr uint8_t EE_BEST = 4;
constexpr uint8_t EE_STARS = 8;
constexpr uint8_t EE_SESSIONS = 12;

Mode mode = MODE_BOOT;
uint32_t modeStartMs = 0;

// Active quiz session
uint8_t subject = SUBJ_MATH;
uint8_t targetLevel = 1;
uint8_t usedMask = 0;
uint8_t asked = 0;
uint8_t correctCount = 0;
uint16_t score = 0;
uint8_t bankIndex = 0;
uint8_t currentLevel = 1;
Question currentQ;

// Persistent profile (mirrors EEPROM)
uint16_t bestScore[NUM_SUBJECTS];
uint8_t bestStars[NUM_SUBJECTS];
uint16_t sessions = 0;

// Debounce state
uint8_t lastRawButtons = 0;
uint8_t stableButtons = 0;
uint32_t lastButtonChangeMs = 0;

// ---------------------------------------------------------------------------
// EEPROM profile
// ---------------------------------------------------------------------------

uint8_t readEe(uint8_t address) {
  return eeprom_read_byte(reinterpret_cast<const uint8_t*>(static_cast<uint16_t>(address)));
}

void updateEe(uint8_t address, uint8_t value) {
  eeprom_update_byte(reinterpret_cast<uint8_t*>(static_cast<uint16_t>(address)), value);
}

uint16_t readSessions() {
  return (uint16_t)readEe(EE_SESSIONS) | ((uint16_t)readEe(EE_SESSIONS + 1) << 8);
}

void writeSessions(uint16_t value) {
  updateEe(EE_SESSIONS, (uint8_t)(value & 0xFF));
  updateEe(EE_SESSIONS + 1, (uint8_t)(value >> 8));
}

void loadProfile() {
  const bool valid =
    readEe(EE_MAGIC0) == 'R' && readEe(EE_MAGIC0 + 1) == 'G' &&
    readEe(EE_MAGIC0 + 2) == 'B' && readEe(EE_MAGIC0 + 3) == '1';

  if (!valid) {
    updateEe(EE_MAGIC0, 'R');
    updateEe(EE_MAGIC0 + 1, 'G');
    updateEe(EE_MAGIC0 + 2, 'B');
    updateEe(EE_MAGIC0 + 3, '1');
    for (uint8_t i = 0; i < NUM_SUBJECTS; i++) {
      bestScore[i] = 0;
      bestStars[i] = 0;
      updateEe(EE_BEST + i, 0);
      updateEe(EE_STARS + i, 0);
    }
    sessions = 0;
    writeSessions(0);
    return;
  }

  for (uint8_t i = 0; i < NUM_SUBJECTS; i++) {
    bestScore[i] = readEe(EE_BEST + i);
    if (bestScore[i] > (uint16_t)(QUIZ_LENGTH * 30)) bestScore[i] = 0;
    bestStars[i] = readEe(EE_STARS + i);
    if (bestStars[i] > 3 || bestScore[i] == 0) bestStars[i] = 0;
  }
  sessions = readSessions();
  if (sessions == 0xFFFF) sessions = 0;
}

// ---------------------------------------------------------------------------
// UART events (115200 baud)
// ---------------------------------------------------------------------------

void emitBoot() {
  Serial.print(F("EVT|BOOT|"));
  Serial.print(F(FW_NAME));
  Serial.print('|');
  Serial.print(F(FW_VERSION));
  Serial.print('|');
  Serial.print(QUIZ_LENGTH);
  Serial.print('|');
  Serial.print(NUM_SUBJECTS);
  Serial.print('|');
  Serial.println((unsigned int)(QUIZ_LENGTH * 30));
  Serial.print(F("EVT|PROFILE|"));
  for (uint8_t i = 0; i < NUM_SUBJECTS; i++) {
    Serial.print(bestScore[i]);
    Serial.print('|');
  }
  for (uint8_t i = 0; i < NUM_SUBJECTS; i++) {
    Serial.print(bestStars[i]);
    Serial.print('|');
  }
  Serial.println(sessions);
}

void emitAsk() {
  Serial.print(F("EVT|ASK|"));
  Serial.print(asked);
  Serial.print('|');
  Serial.print(bankIndex);
  Serial.print('|');
  Serial.print(currentLevel);
  Serial.print('|');
  Serial.println(score);
}

void emitHint() {
  Serial.print(F("EVT|HINT|"));
  Serial.println(bankIndex);
}

void emitResume() {
  Serial.print(F("EVT|RESUME|"));
  Serial.print(bankIndex);
  Serial.print('|');
  Serial.println(score);
}

void emitAnswer(bool ok, uint8_t chosen, uint16_t points) {
  Serial.print(F("EVT|ANS|"));
  Serial.print(ok ? 1 : 0);
  Serial.print('|');
  Serial.print(chosen);
  Serial.print('|');
  Serial.print(currentQ.correct);
  Serial.print('|');
  Serial.print(points);
  Serial.print('|');
  Serial.print(score);
  Serial.print('|');
  Serial.print(correctCount);
  Serial.print('|');
  Serial.println(asked);
}

void emitResult(uint8_t stars, bool newRecord, uint16_t best) {
  Serial.print(F("EVT|RESULT|"));
  Serial.print(subject);
  Serial.print('|');
  Serial.print(correctCount);
  Serial.print('|');
  Serial.print(score);
  Serial.print('|');
  Serial.print(stars);
  Serial.print('|');
  Serial.print(newRecord ? 1 : 0);
  Serial.print('|');
  Serial.print(best);
  Serial.print('|');
  Serial.println(sessions);
}

// ---------------------------------------------------------------------------
// Quiz engine
// ---------------------------------------------------------------------------

void enterMenu();
void startSubject(uint8_t newSubject);
void nextQuestion();
void finishQuiz();
void submitAnswer(uint8_t chosen);
void showCurrentHint();

uint8_t slotLevel(uint8_t slot) {
  return (uint8_t)(slot / 2 + 1);  // slots 0,1 -> L1; 2,3 -> L2; 4,5 -> L3
}

int8_t findUnusedSlotAtLevel(uint8_t level) {
  for (uint8_t slot = 0; slot < QUESTIONS_PER_SUBJECT; slot++) {
    if (usedMask & (uint8_t)(1u << slot)) continue;
    if (slotLevel(slot) == level) return (int8_t)slot;
  }
  return -1;
}

// Adaptive selection: closest difficulty to targetLevel, preferring lower over higher.
int8_t pickSlot() {
  int8_t slot = findUnusedSlotAtLevel(targetLevel);
  if (slot >= 0) return slot;

  for (uint8_t dist = 1; dist <= 2; dist++) {
    if (targetLevel > dist) {
      slot = findUnusedSlotAtLevel((uint8_t)(targetLevel - dist));
      if (slot >= 0) return slot;
    }
    if ((uint8_t)(targetLevel + dist) <= 3) {
      slot = findUnusedSlotAtLevel((uint8_t)(targetLevel + dist));
      if (slot >= 0) return slot;
    }
  }
  return -1;
}

void nextQuestion() {
  audio.stop();
  const int8_t slot = pickSlot();
  if (slot < 0) {
    finishQuiz();
    return;
  }

  usedMask |= (uint8_t)(1u << (uint8_t)slot);
  asked++;
  bankIndex = (uint8_t)(subject * QUESTIONS_PER_SUBJECT + (uint8_t)slot);
  loadQuestionFromBank(bankIndex, currentQ);
  currentLevel = currentQ.level;

  ui.showQuestion(currentQ);
  voice.playTrack((uint8_t)(bankIndex + 1));  // DFPlayer tracks are 1-based
  mode = MODE_ASK;
  modeStartMs = millis();
  emitAsk();
}

void startSubject(uint8_t newSubject) {
  audio.stop();
  subject = newSubject & 0x03;
  targetLevel = 1;
  usedMask = 0;
  asked = 0;
  correctCount = 0;
  score = 0;
  bankIndex = 0;
  currentLevel = 1;

  Serial.print(F("EVT|START|"));
  Serial.println(subject);
  nextQuestion();
}

void enterMenu() {
  audio.stop();
  voice.stop();
  digitalWrite(PIN_LED_ACTIVE, HIGH);
  ui.showMenu();
  mode = MODE_MENU;
  modeStartMs = millis();
  Serial.println(F("EVT|MENU"));
}

void showCurrentHint() {
  voice.stop();
  audio.play(MEL_HINT);
  ui.showHint(currentQ);
  mode = MODE_HINT;
  modeStartMs = millis();
  emitHint();
}

void submitAnswer(uint8_t chosen) {
  const bool ok = (chosen == currentQ.correct);
  uint16_t points = 0;

  if (ok) {
    points = (uint16_t)currentQ.level * 10;
    score += points;
    correctCount++;
    targetLevel = (currentQ.level < 3) ? (uint8_t)(currentQ.level + 1) : 3;
  } else {
    targetLevel = (currentQ.level > 1) ? (uint8_t)(currentQ.level - 1) : 1;
  }

  ui.showFeedback(ok, currentQ.correct, currentQ, points);
  audio.play(ok ? MEL_CORRECT : MEL_WRONG);
  mode = MODE_FEEDBACK;
  modeStartMs = millis();
  emitAnswer(ok, chosen, points);
}

void finishQuiz() {
  voice.stop();
  const uint8_t stars = (correctCount >= QUIZ_LENGTH) ? 3 : (correctCount >= 3 ? 2 : 1);
  const uint16_t previousBest = bestScore[subject];
  const bool newRecord = score > previousBest;

  if (newRecord) {
    bestScore[subject] = score;
    bestStars[subject] = stars;
    updateEe((uint8_t)(EE_BEST + subject), (uint8_t)score);
    updateEe((uint8_t)(EE_STARS + subject), stars);
  }
  sessions++;
  writeSessions(sessions);

  const uint16_t best = bestScore[subject];
  ui.showResult(subject, correctCount, score, stars, newRecord, best);
  audio.play(stars >= 2 ? MEL_WIN : MEL_TRY);

  mode = MODE_RESULT;
  modeStartMs = millis();
  emitResult(stars, newRecord, best);
}

// ---------------------------------------------------------------------------
// Input
// ---------------------------------------------------------------------------

uint8_t readButtonEvents(uint32_t now) {
  uint8_t raw = 0;
  for (uint8_t i = 0; i < BTN_COUNT; i++) {
    if (digitalRead(PIN_BTN[i]) == LOW) raw |= (uint8_t)(1u << i);
  }

  if (raw != lastRawButtons) {
    lastRawButtons = raw;
    lastButtonChangeMs = now;
    return 0;
  }

  if ((uint32_t)(now - lastButtonChangeMs) < BTN_DEBOUNCE_MS) return 0;

  const uint8_t events = raw & (uint8_t)~stableButtons;
  stableButtons = raw;
  return events;
}

}  // namespace

void setup() {
  Serial.begin(SERIAL_BAUD);

  loadProfile();

  pinMode(PIN_LED_ACTIVE, OUTPUT);
  digitalWrite(PIN_LED_ACTIVE, LOW);

  ui.begin();
  audio.begin();
  voice.begin();

  ui.showBoot();
  audio.play(MEL_BOOT);

  mode = MODE_BOOT;
  modeStartMs = millis();
  emitBoot();
}

void loop() {
  const uint32_t now = millis();

  audio.update();
  ui.updateFace();
  const uint8_t pressed = readButtonEvents(now);

  switch (mode) {
    case MODE_BOOT:
      if ((uint32_t)(now - modeStartMs) >= BOOT_MS) {
        enterMenu();
      }
      break;

    case MODE_MENU:
      if (pressed & 0x0F) {
        uint8_t chosenSubject = SUBJ_ENGLISH;
        if (pressed & (1u << BTN_A)) chosenSubject = SUBJ_MATH;
        else if (pressed & (1u << BTN_B)) chosenSubject = SUBJ_VIET;
        else if (pressed & (1u << BTN_C)) chosenSubject = SUBJ_SCIENCE;
        startSubject(chosenSubject);
      }
      break;

    case MODE_ASK:
      if (pressed & (1u << BTN_D)) {
        showCurrentHint();
      } else if (pressed & (1u << BTN_A)) {
        submitAnswer(0);
      } else if (pressed & (1u << BTN_B)) {
        submitAnswer(1);
      } else if (pressed & (1u << BTN_C)) {
        submitAnswer(2);
      }
      break;

    case MODE_HINT:
      if ((pressed & (1u << BTN_A)) || ((uint32_t)(now - modeStartMs) >= HINT_MS)) {
        ui.showQuestion(currentQ);
        voice.playTrack((uint8_t)(bankIndex + 1));
        mode = MODE_ASK;
        modeStartMs = now;
        emitResume();
      }
      break;

    case MODE_FEEDBACK:
      if (pressed & (1u << BTN_B)) {
        enterMenu();
      } else if ((pressed & (1u << BTN_A)) || ((uint32_t)(now - modeStartMs) >= FEEDBACK_MS)) {
        if (asked >= QUIZ_LENGTH) finishQuiz();
        else nextQuestion();
      }
      break;

    case MODE_RESULT:
      if (pressed & (1u << BTN_A)) {
        enterMenu();
      } else if (pressed & (1u << BTN_B)) {
        startSubject(subject);
      }
      break;
  }
}
