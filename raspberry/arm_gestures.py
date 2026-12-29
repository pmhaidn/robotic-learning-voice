#!/usr/bin/env python3
"""
Điều khiển 2 Servo cánh tay Robot (SG90 / MG996R) trên Raspberry Pi
- Servo Tay Trái: GPIO 12 (Hardware PWM0)
- Servo Tay Phải: GPIO 13 (Hardware PWM1)
Cài đặt: pip install gpiozero
"""
import time

try:
    from gpiozero import AngularServo
except ImportError:
    AngularServo = None

LEFT_SERVO_PIN = 12
RIGHT_SERVO_PIN = 13

# Bảng kịch bản cử chỉ: list các frame (góc_trái, góc_phải, thời_gian_giây)
GESTURES = {
    "idle": [(0, 0, 0.5)],
    "wave": [(-45, 0, 0.25), (-15, 0, 0.25), (-45, 0, 0.25), (-15, 0, 0.25), (0, 0, 0.35)],
    "cheer": [(-55, 55, 0.3), (-35, 35, 0.25), (-55, 55, 0.3), (0, 0, 0.4)],
    "think": [(-25, 10, 0.6), (-30, 10, 0.6)],
    "encourage": [(-30, 30, 0.25), (-10, 10, 0.25), (-30, 30, 0.25), (0, 0, 0.35)],
    "listen": [(-15, 15, 0.4)],
}

def play_gesture(name: str = "wave"):
    frames = GESTURES.get(name, GESTURES["idle"])
    if AngularServo is None:
        print(f"[SIM ARM] Gesture '{name}': {frames}")
        return
    left = AngularServo(LEFT_SERVO_PIN, min_angle=-90, max_angle=90)
    right = AngularServo(RIGHT_SERVO_PIN, min_angle=-90, max_angle=90)
    for l_ang, r_ang, dur in frames:
        left.angle = max(-90, min(90, l_ang))
        right.angle = max(-90, min(90, r_ang))
        time.sleep(dur)

if __name__ == "__main__":
    for g in ("wave", "cheer", "think", "encourage", "idle"):
        print(f"Playing gesture: {g}")
        play_gesture(g)
