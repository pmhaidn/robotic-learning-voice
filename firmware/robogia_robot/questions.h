#pragma once

#include <Arduino.h>

enum SubjectId : uint8_t {
  SUBJ_MATH = 0,
  SUBJ_VIET = 1,
  SUBJ_SCIENCE = 2,
  SUBJ_ENGLISH = 3,
};

struct Question {
  const char* prompt;      // <= 40 chars (2 LCD lines)
  const char* options[3];  // options A..C, max 8 / 7 / 9 chars
  const char* explain;     // <= 40 chars (2 LCD lines)
  const char* hint;        // <= 40 chars (2 LCD lines)
  uint8_t correct;         // 0 = A, 1 = B, 2 = C
  uint8_t level;           // 1 = easy, 2 = medium, 3 = challenge
};

uint8_t questionBankSize();
uint8_t questionBankSubjectCount();
void loadQuestionFromBank(uint8_t bankIndex, Question& out);
