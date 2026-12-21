// AUTO-GENERATED from content/questions.json by scripts/build-content.mjs — do not edit by hand.
#include "questions.h"
#include "config.h"
#include <avr/pgmspace.h>

namespace {

/*
 * 24 questions: 4 subjects x 6 questions (2 per difficulty level).
 * Inside a subject: level 1, level 1, level 2, level 2, level 3, level 3.
 * Every string lives in its own PROGMEM array so the 2 KB SRAM stays free for the quiz engine.
 */
static const char Q00_P[] PROGMEM = "2/3 va 3/5: phan so nao lon hon?";
static const char Q00_A[] PROGMEM = "3/5";
static const char Q00_B[] PROGMEM = "2/3";
static const char Q00_C[] PROGMEM = "Bang";
static const char Q00_E[] PROGMEM = "Quy dong: 10/15 > 9/15 nen 2/3 > 3/5.";
static const char Q00_H[] PROGMEM = "Mau so chung nho nhat la 15.";
static const char Q01_P[] PROGMEM = "1/2 + 1/4 bang may?";
static const char Q01_A[] PROGMEM = "2/6";
static const char Q01_B[] PROGMEM = "3/4";
static const char Q01_C[] PROGMEM = "2/4";
static const char Q01_E[] PROGMEM = "1/2 = 2/4, nen 2/4 + 1/4 = 3/4.";
static const char Q01_H[] PROGMEM = "Doi 1/2 thanh 2/4 truoc nhe.";
static const char Q02_P[] PROGMEM = "Dai 8cm, rong 3cm. Dien tich?";
static const char Q02_A[] PROGMEM = "24 cm2";
static const char Q02_B[] PROGMEM = "22 cm2";
static const char Q02_C[] PROGMEM = "11 cm2";
static const char Q02_E[] PROGMEM = "S = dai x rong = 8 x 3 = 24 cm2.";
static const char Q02_H[] PROGMEM = "Nhan chieu dai voi chieu rong.";
static const char Q03_P[] PROGMEM = "Chu vi hinh vuong canh 5cm?";
static const char Q03_A[] PROGMEM = "20 cm";
static const char Q03_B[] PROGMEM = "25 cm";
static const char Q03_C[] PROGMEM = "10 cm";
static const char Q03_E[] PROGMEM = "P = canh x 4 = 5 x 4 = 20 cm.";
static const char Q03_H[] PROGMEM = "Hinh vuong co 4 canh bang nhau.";
static const char Q04_P[] PROGMEM = "5/6 - 1/3 = ?";
static const char Q04_A[] PROGMEM = "4/3";
static const char Q04_B[] PROGMEM = "1/2";
static const char Q04_C[] PROGMEM = "2/3";
static const char Q04_E[] PROGMEM = "5/6 - 2/6 = 3/6 = 1/2.";
static const char Q04_H[] PROGMEM = "Doi 1/3 = 2/6 roi tru tu so.";
static const char Q05_P[] PROGMEM = "12 keo, cho An 1/3. An duoc may?";
static const char Q05_A[] PROGMEM = "3 keo";
static const char Q05_B[] PROGMEM = "4 keo";
static const char Q05_C[] PROGMEM = "6 keo";
static const char Q05_E[] PROGMEM = "1/3 cua 12 la 12 : 3 = 4 keo.";
static const char Q05_H[] PROGMEM = "Lay tong so keo chia cho 3.";
static const char Q06_P[] PROGMEM = "Cau 'Ong Troi cuoi' dung phep gi?";
static const char Q06_A[] PROGMEM = "Nhan hoa";
static const char Q06_B[] PROGMEM = "So sanh";
static const char Q06_C[] PROGMEM = "Diep tu";
static const char Q06_E[] PROGMEM = "Goi Troi la 'ong' nhu nguoi: nhan hoa.";
static const char Q06_H[] PROGMEM = "Tu 'ong' va 'cuoi' la cua con nguoi.";
static const char Q07_P[] PROGMEM = "Hinh anh nao la nhan hoa?";
static const char Q07_A[] PROGMEM = "Mua roi";
static const char Q07_B[] PROGMEM = "Gio hat";
static const char Q07_C[] PROGMEM = "Nang vang";
static const char Q07_E[] PROGMEM = "Gio 'hat' la hoat dong cua con nguoi.";
static const char Q07_H[] PROGMEM = "Hoat dong nao la cua con nguoi?";
static const char Q08_P[] PROGMEM = "Tu nao la dau hieu so sanh?";
static const char Q08_A[] PROGMEM = "Nhu";
static const char Q08_B[] PROGMEM = "Ong";
static const char Q08_C[] PROGMEM = "Cuoi";
static const char Q08_E[] PROGMEM = "Tu 'nhu' dung de so sanh hai su vat.";
static const char Q08_H[] PROGMEM = "Tu dung de vi von hai su vat.";
static const char Q09_P[] PROGMEM = "'Chi May dang tay chao nang' la?";
static const char Q09_A[] PROGMEM = "Diep tu";
static const char Q09_B[] PROGMEM = "So sanh";
static const char Q09_C[] PROGMEM = "Nhan hoa";
static const char Q09_E[] PROGMEM = "May goi la 'chi', biet chao: nhan hoa.";
static const char Q09_H[] PROGMEM = "May duoc goi nhu mot nguoi.";
static const char Q10_P[] PROGMEM = "'Mat hien sang tua vi sao' la?";
static const char Q10_A[] PROGMEM = "Nhan hoa";
static const char Q10_B[] PROGMEM = "So sanh";
static const char Q10_C[] PROGMEM = "Diep tu";
static const char Q10_E[] PROGMEM = "Tu 'tua' so sanh mat hien voi vi sao.";
static const char Q10_H[] PROGMEM = "Chu y tu 'tua' trong cau.";
static const char Q11_P[] PROGMEM = "'Chi Lua cuoi' dung phep gi?";
static const char Q11_A[] PROGMEM = "Diep tu";
static const char Q11_B[] PROGMEM = "So sanh";
static const char Q11_C[] PROGMEM = "Nhan hoa";
static const char Q11_E[] PROGMEM = "Lua goi la 'chi', biet cuoi: nhan hoa.";
static const char Q11_H[] PROGMEM = "Lua biet cuoi nhu con nguoi!";
static const char Q12_P[] PROGMEM = "Nuoc boc hoi nhanh khi gap?";
static const char Q12_A[] PROGMEM = "Mat Troi";
static const char Q12_B[] PROGMEM = "Mua da";
static const char Q12_C[] PROGMEM = "Tuyet roi";
static const char Q12_E[] PROGMEM = "Mat Troi dot nong lam nuoc boc hoi.";
static const char Q12_H[] PROGMEM = "Nguon nhiet tu tren troi.";
static const char Q13_P[] PROGMEM = "May duoc tao ra tu dau?";
static const char Q13_A[] PROGMEM = "Khoi bep";
static const char Q13_B[] PROGMEM = "Bui dat";
static const char Q13_C[] PROGMEM = "Hoi nuoc";
static const char Q13_E[] PROGMEM = "Hoi nuoc gap lanh ngung tu thanh may.";
static const char Q13_H[] PROGMEM = "Nuoc bay hoi len cao gap lanh.";
static const char Q14_P[] PROGMEM = "Nuoc ao ho nong len thanh hoi?";
static const char Q14_A[] PROGMEM = "Ngung tu";
static const char Q14_B[] PROGMEM = "Boc hoi";
static const char Q14_C[] PROGMEM = "Dong bang";
static const char Q14_E[] PROGMEM = "Nuoc nhan nhiet tu Mat Troi va boc hoi.";
static const char Q14_H[] PROGMEM = "Hoi nuoc bay len khoi mat ao.";
static const char Q15_P[] PROGMEM = "Mua roi xuong tu dau?";
static const char Q15_A[] PROGMEM = "Tu may";
static const char Q15_B[] PROGMEM = "Tu dat";
static const char Q15_C[] PROGMEM = "Tu bien";
static const char Q15_E[] PROGMEM = "Hoi nuoc ngung tu thanh may, roi mua.";
static const char Q15_H[] PROGMEM = "Nuoc roi xuong tu nhung dam may.";
static const char Q16_P[] PROGMEM = "Sau khi mua, nuoc chay ve dau?";
static const char Q16_A[] PROGMEM = "Len troi";
static const char Q16_B[] PROGMEM = "Ra bien";
static const char Q16_C[] PROGMEM = "Vao may";
static const char Q16_E[] PROGMEM = "Nuoc theo song suoi chay ra bien.";
static const char Q16_H[] PROGMEM = "Song suoi dua nuoc ve dau?";
static const char Q17_P[] PROGMEM = "Hoi nuoc ngung tu khi nao?";
static const char Q17_A[] PROGMEM = "Nong len";
static const char Q17_B[] PROGMEM = "Lanh di";
static const char Q17_C[] PROGMEM = "Gap nang";
static const char Q17_E[] PROGMEM = "Lanh di lam hoi nuoc ngung tu thanh may.";
static const char Q17_H[] PROGMEM = "Hoi nuoc gap khong khi lanh.";
static const char Q18_P[] PROGMEM = "Which animal says 'meow'?";
static const char Q18_A[] PROGMEM = "dog";
static const char Q18_B[] PROGMEM = "cat";
static const char Q18_C[] PROGMEM = "fish";
static const char Q18_E[] PROGMEM = "'Meow' is the sound a cat makes.";
static const char Q18_H[] PROGMEM = "A small pet that catches mice.";
static const char Q19_P[] PROGMEM = "What color is a banana?";
static const char Q19_A[] PROGMEM = "red";
static const char Q19_B[] PROGMEM = "blue";
static const char Q19_C[] PROGMEM = "yellow";
static const char Q19_E[] PROGMEM = "A banana is yellow.";
static const char Q19_H[] PROGMEM = "It is the color of the sun.";
static const char Q20_P[] PROGMEM = "A ____ can swim and jump.";
static const char Q20_A[] PROGMEM = "dolphin";
static const char Q20_B[] PROGMEM = "rabbit";
static const char Q20_C[] PROGMEM = "tiger";
static const char Q20_E[] PROGMEM = "A dolphin can swim and jump.";
static const char Q20_H[] PROGMEM = "It lives in the sea and is smart.";
static const char Q21_P[] PROGMEM = "Which animal lives in cold places?";
static const char Q21_A[] PROGMEM = "tiger";
static const char Q21_B[] PROGMEM = "penguin";
static const char Q21_C[] PROGMEM = "rabbit";
static const char Q21_E[] PROGMEM = "A penguin lives in very cold places.";
static const char Q21_H[] PROGMEM = "It is black and white, cannot fly.";
static const char Q22_P[] PROGMEM = "My sister ____ milk every day.";
static const char Q22_A[] PROGMEM = "drink";
static const char Q22_B[] PROGMEM = "drinks";
static const char Q22_C[] PROGMEM = "drinking";
static const char Q22_E[] PROGMEM = "She drinks milk. Add -s after he/she/it.";
static const char Q22_H[] PROGMEM = "My sister = she. Add -s to verb.";
static const char Q23_P[] PROGMEM = "How do you say 'con tho' in English?";
static const char Q23_A[] PROGMEM = "rabbit";
static const char Q23_B[] PROGMEM = "tiger";
static const char Q23_C[] PROGMEM = "monkey";
static const char Q23_E[] PROGMEM = "Rabbit means con tho.";
static const char Q23_H[] PROGMEM = "It has long ears, loves carrots.";

static const Question BANK[] PROGMEM = {
  { Q00_P, {Q00_A, Q00_B, Q00_C}, Q00_E, Q00_H, 1, 1 },  // Q00 · subject 0
  { Q01_P, {Q01_A, Q01_B, Q01_C}, Q01_E, Q01_H, 1, 1 },  // Q01 · subject 0
  { Q02_P, {Q02_A, Q02_B, Q02_C}, Q02_E, Q02_H, 0, 2 },  // Q02 · subject 0
  { Q03_P, {Q03_A, Q03_B, Q03_C}, Q03_E, Q03_H, 0, 2 },  // Q03 · subject 0
  { Q04_P, {Q04_A, Q04_B, Q04_C}, Q04_E, Q04_H, 1, 3 },  // Q04 · subject 0
  { Q05_P, {Q05_A, Q05_B, Q05_C}, Q05_E, Q05_H, 1, 3 },  // Q05 · subject 0
  { Q06_P, {Q06_A, Q06_B, Q06_C}, Q06_E, Q06_H, 0, 1 },  // Q06 · subject 1
  { Q07_P, {Q07_A, Q07_B, Q07_C}, Q07_E, Q07_H, 1, 1 },  // Q07 · subject 1
  { Q08_P, {Q08_A, Q08_B, Q08_C}, Q08_E, Q08_H, 0, 2 },  // Q08 · subject 1
  { Q09_P, {Q09_A, Q09_B, Q09_C}, Q09_E, Q09_H, 2, 2 },  // Q09 · subject 1
  { Q10_P, {Q10_A, Q10_B, Q10_C}, Q10_E, Q10_H, 1, 3 },  // Q10 · subject 1
  { Q11_P, {Q11_A, Q11_B, Q11_C}, Q11_E, Q11_H, 2, 3 },  // Q11 · subject 1
  { Q12_P, {Q12_A, Q12_B, Q12_C}, Q12_E, Q12_H, 0, 1 },  // Q12 · subject 2
  { Q13_P, {Q13_A, Q13_B, Q13_C}, Q13_E, Q13_H, 2, 1 },  // Q13 · subject 2
  { Q14_P, {Q14_A, Q14_B, Q14_C}, Q14_E, Q14_H, 1, 2 },  // Q14 · subject 2
  { Q15_P, {Q15_A, Q15_B, Q15_C}, Q15_E, Q15_H, 0, 2 },  // Q15 · subject 2
  { Q16_P, {Q16_A, Q16_B, Q16_C}, Q16_E, Q16_H, 1, 3 },  // Q16 · subject 2
  { Q17_P, {Q17_A, Q17_B, Q17_C}, Q17_E, Q17_H, 1, 3 },  // Q17 · subject 2
  { Q18_P, {Q18_A, Q18_B, Q18_C}, Q18_E, Q18_H, 1, 1 },  // Q18 · subject 3
  { Q19_P, {Q19_A, Q19_B, Q19_C}, Q19_E, Q19_H, 2, 1 },  // Q19 · subject 3
  { Q20_P, {Q20_A, Q20_B, Q20_C}, Q20_E, Q20_H, 0, 2 },  // Q20 · subject 3
  { Q21_P, {Q21_A, Q21_B, Q21_C}, Q21_E, Q21_H, 1, 2 },  // Q21 · subject 3
  { Q22_P, {Q22_A, Q22_B, Q22_C}, Q22_E, Q22_H, 1, 3 },  // Q22 · subject 3
  { Q23_P, {Q23_A, Q23_B, Q23_C}, Q23_E, Q23_H, 0, 3 },  // Q23 · subject 3
};

}  // namespace

uint8_t questionBankSize() {
  return sizeof(BANK) / sizeof(BANK[0]);
}

uint8_t questionBankSubjectCount() {
  return questionBankSize() / QUESTIONS_PER_SUBJECT;
}

void loadQuestionFromBank(uint8_t bankIndex, Question& out) {
  if (bankIndex >= questionBankSize()) {
    bankIndex = 0;
  }
  memcpy_P(&out, &BANK[bankIndex], sizeof(Question));
}
