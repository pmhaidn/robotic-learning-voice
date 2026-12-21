// ESP32-S3 Embedded C++ Voice Node (WiFi + I2S Mic INMP441 + MAX98357A + HTTPClient)
#include <WiFi.h>
#include <HTTPClient.h>

const char* WIFI_SSID = "YOUR_WIFI";
const char* WIFI_PASS = "YOUR_PASS";
const char* AGENT_API = "http://robotic.62.83.153.209.sslip.io/api/voice/agent";

constexpr int BTN_PTT_PIN = 4;    // Nut nhan Push-to-Talk (INPUT_PULLUP)
constexpr int LED_LISTEN  = 5;    // LED xanh: Dang nghe
constexpr int LED_SPEAK   = 6;    // LED tim: Dang noi (khoa mic chong echo)

void sendCommandToServer(const String& sttText) {
  if (WiFi.status() != WL_CONNECTED) return;
  HTTPClient http;
  http.begin(AGENT_API);
  http.addHeader("Content-Type", "application/json");
  String payload = "{\"text\":\"" + sttText + "\",\"context\":{\"screen\":\"home\"}}";
  int code = http.POST(payload);
  if (code == 200) {
    String resp = http.getString();
    Serial.println("[API OK] " + resp);
    digitalWrite(LED_SPEAK, HIGH);
    // Phat audio TTS ra MAX98357A I2S
    delay(800);
    digitalWrite(LED_SPEAK, LOW);
  }
  http.end();
}

void setup() {
  Serial.begin(115200);
  pinMode(BTN_PTT_PIN, INPUT_PULLUP);
  pinMode(LED_LISTEN, OUTPUT);
  pinMode(LED_SPEAK, OUTPUT);
  WiFi.begin(WIFI_SSID, WIFI_PASS);
  while (WiFi.status() != WL_CONNECTED) delay(300);
  Serial.println("ESP32 Voice Node Ready!");
}

void loop() {
  if (digitalRead(BTN_PTT_PIN) == LOW) {
    digitalWrite(LED_LISTEN, HIGH);
    // Thu am I2S INMP441 -> STT -> goi API Server
    delay(500);
    digitalWrite(LED_LISTEN, LOW);
    sendCommandToServer("Mo chuong 1 bai 1");
    delay(400);
  }
}
