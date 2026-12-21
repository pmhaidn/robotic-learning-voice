#!/usr/bin/env python3
"""
Điều khiển nút nhấn Push-to-Talk & LED trạng thái trên GPIO Raspberry Pi
- GPIO 17 (Pin 11): Nút nhấn Push-to-Talk (nối GND, dùng Pull-Up)
- GPIO 27 (Pin 13): LED Xanh dương (Đang nghe / Listening)
- GPIO 22 (Pin 15): LED Tím (Đang nói / Speaking - khóa mic chống echo)
"""
import time
try:
    from gpiozero import Button, LED
except ImportError:
    Button = LED = None

BTN_PTT_PIN = 17
LED_LISTEN_PIN = 27
LED_SPEAK_PIN = 22

def run_gpio_loop(on_trigger):
    if Button is None:
        print("Cài đặt thư viện trên Pi: pip install gpiozero")
        return

    btn = Button(BTN_PTT_PIN, pull_up=True, bounce_time=0.08)
    led_listen = LED(LED_LISTEN_PIN)
    led_speak = LED(LED_SPEAK_PIN)

    def handle_press():
        led_listen.on()
        try:
            on_trigger()
        finally:
            led_listen.off()
            led_speak.on()
            time.sleep(1.0)
            led_speak.off()

    btn.when_pressed = handle_press
    print(f"GPIO Ready: Button=GPIO{BTN_PTT_PIN}, ListenLED=GPIO{LED_LISTEN_PIN}, SpeakLED=GPIO{LED_SPEAK_PIN}")
    while True:
        time.sleep(1)
