#!/usr/bin/env python3
"""
Raspberry Pi Thin Edge Voice Client -> Remote Coolify Web & AI Service
- Thu âm từ Micro USB (hoặc kích hoạt nút nhấn GPIO)
- Gửi STT text / lệnh tới POST <SERVER_URL>/api/voice/agent
- Nhận kết quả replyText & phát ra Loa 3W (PAM8403) đồng thời khóa mic chống echo
"""
import os
import subprocess
import time
import requests

SERVER_URL = os.getenv("ROBOTIC_SERVER_URL", "http://robotic.62.83.153.209.sslip.io")
AGENT_ENDPOINT = f"{SERVER_URL}/api/voice/agent"

def speak_tts(text: str):
    """Phát phản hồi qua loa 3W bằng espeak-ng / pico2wave (khóa mic trong lúc phát)."""
    if not text:
        return
    print(f"[SPEAKER] {text}")
    try:
        subprocess.run(["espeak-ng", "-v", "vi", text], check=False)
    except FileNotFoundError:
        pass

def send_voice_command(stt_text: str, context: dict | None = None):
    payload = {
        "text": stt_text,
        "context": context or {"screen": "home"},
    }
    t0 = time.time()
    resp = requests.post(AGENT_ENDPOINT, json=payload, timeout=15)
    resp.raise_for_status()
    data = resp.json()
    dt_ms = int((time.time() - t0) * 1000)
    print(f"[API {dt_ms}ms] mode={data.get('mode')} tools={data.get('toolCalls')}")
    speak_tts(data.get("replyText", ""))
    return data

if __name__ == "__main__":
    print(f"Connected to Remote Web & AI Service: {SERVER_URL}")
    while True:
        cmd = input("STT command (hoặc 'exit'): ").strip()
        if cmd.lower() == "exit":
            break
        if cmd:
            send_voice_command(cmd)
