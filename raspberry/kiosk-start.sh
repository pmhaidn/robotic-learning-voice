#!/usr/bin/env bash
# Lightweight Raspberry Pi Kiosk Launcher (Thin Client -> Remote Coolify Web & AI Server)
# Usage: SERVER_URL="http://robotic.62.83.153.209.sslip.io/#kiosk" ./kiosk-start.sh

SERVER_URL="${SERVER_URL:-http://robotic.62.83.153.209.sslip.io/#kiosk}"

xset s off || true
xset -dpms || true
xset s noblank || true

exec chromium-browser \
  --kiosk "$SERVER_URL" \
  --noerrdialogs \
  --disable-infobars \
  --autoplay-policy=no-user-gesture-required \
  --use-fake-ui-for-media-stream \
  --check-for-update-interval=31536000
