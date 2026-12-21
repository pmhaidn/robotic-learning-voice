#pragma once

#include <Arduino.h>

/*
 * RoboGia AVR Tutor Robot - hardware configuration
 * Board: Arduino Uno (ATmega328P, 16 MHz, 5 V)
 *
 * Pin map (Arduino digital/analog numbers):
 *   D2..D7   -> HD44780 20x4 LCD, 4-bit parallel (D7..D2 = LCD D4..D7)
 *   D7,D6    -> LCD RS, EN
 *   D10      -> MAX7219 CS
 *   D11      -> MAX7219 DIN
 *   D13      -> MAX7219 CLK
 *   D12      -> DFPlayer Mini RX (one-way soft-UART 9600 baud, via 1k resistor)
 *   D9       -> piezo buzzer (Timer1 OC1A, tone())
 *   D8       -> status LED (active high)
 *   A0..A3   -> push buttons A, B, C, D (to GND, internal pull-ups)
 */

#define FW_NAME "ROBOGIA_AVR"
#define FW_VERSION "1.1.0"

// HD44780 20x4 LCD (4-bit, RW tied to GND)
constexpr uint8_t PIN_LCD_RS = 7;
constexpr uint8_t PIN_LCD_EN = 6;
constexpr uint8_t PIN_LCD_D4 = 5;
constexpr uint8_t PIN_LCD_D5 = 4;
constexpr uint8_t PIN_LCD_D6 = 3;
constexpr uint8_t PIN_LCD_D7 = 2;

// MAX7219 8x8 LED matrix, 3-wire bit-banged interface
constexpr uint8_t PIN_MAX_CS = 10;
constexpr uint8_t PIN_MAX_DIN = 11;
constexpr uint8_t PIN_MAX_CLK = 13;

// Piezo buzzer on Timer1 A output
constexpr uint8_t PIN_BUZZER = 9;

// DFPlayer Mini voice module, TX-only soft UART (track 1..24 = question bank 0..23)
constexpr uint8_t PIN_VOICE_TX = 12;
constexpr uint32_t VOICE_BAUD = 9600;
constexpr uint8_t VOICE_VOLUME = 24;  // 0..30

// Status LED (on while the tutor is ready for input)
constexpr uint8_t PIN_LED_ACTIVE = 8;

// Push buttons, one side to pin, other side to GND
constexpr uint8_t BTN_A = 0;
constexpr uint8_t BTN_B = 1;
constexpr uint8_t BTN_C = 2;
constexpr uint8_t BTN_D = 3;
constexpr uint8_t BTN_COUNT = 4;
constexpr uint8_t PIN_BTN[BTN_COUNT] = {A0, A1, A2, A3};

constexpr uint32_t SERIAL_BAUD = 115200;
constexpr uint32_t CPU_HZ = 16000000UL;

constexpr uint8_t LCD_COLS = 20;
constexpr uint8_t LCD_ROWS = 4;

constexpr uint8_t NUM_SUBJECTS = 4;
constexpr uint8_t QUIZ_LENGTH = 5;
constexpr uint8_t QUESTIONS_PER_SUBJECT = 6;

constexpr uint32_t BOOT_MS = 2600;
constexpr uint32_t FEEDBACK_MS = 3800;
constexpr uint32_t HINT_MS = 5200;
constexpr uint32_t BTN_DEBOUNCE_MS = 25;

enum FaceMode : uint8_t {
  FACE_BOOT = 0,
  FACE_IDLE,
  FACE_THINK,
  FACE_HAPPY,
  FACE_SAD,
  FACE_CELEBRATE,
};
