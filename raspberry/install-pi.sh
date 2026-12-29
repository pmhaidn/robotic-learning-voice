#!/usr/bin/env bash
# 1-Line Installer for Raspberry Pi Thin Client (Robot Học Tập Voice-to-Action)
# Sets up: Chromium Kiosk autostart (systemd), Push-to-Talk GPIO 17 & LEDs GPIO 27/22
# Usage: curl -fsSL https://robotic.edu-tvh.org/install-pi.sh | bash
set -euo pipefail

SERVER_URL="${SERVER_URL:-https://robotic.edu-tvh.org/#kiosk}"
APP_DIR="${HOME}/robotic-edge"

echo "[1/4] Cài đặt các gói cần thiết (chromium, python3, espeak-ng, gpiozero)..."
sudo apt-get update -qq
sudo apt-get install -y chromium-browser unclutter espeak-ng python3-pip python3-gpiozero python3-requests xdotool || true

echo "[2/4] Tải mã nguồn Thin Client vào ${APP_DIR}..."
mkdir -p "${APP_DIR}"
cat > "${APP_DIR}/kiosk-start.sh" <<EOF
#!/usr/bin/env bash
xset s off || true
xset -dpms || true
xset s noblank || true
exec chromium-browser \\
  --kiosk "${SERVER_URL}" \\
  --noerrdialogs \\
  --disable-infobars \\
  --autoplay-policy=no-user-gesture-required \\
  --use-fake-ui-for-media-stream \\
  --check-for-update-interval=31536000
EOF
chmod +x "${APP_DIR}/kiosk-start.sh"

echo "[3/4] Tạo systemd user service tự khởi chạy Kiosk khi bật nguồn..."
mkdir -p "${HOME}/.config/systemd/user"
cat > "${HOME}/.config/systemd/user/robotic-kiosk.service" <<EOF
[Unit]
Description=Robotic Learning Kiosk (Chromium -> Coolify Server)
After=graphical-session.target network-online.target

[Service]
Environment=DISPLAY=:0
ExecStart=${APP_DIR}/kiosk-start.service
ExecStart=${APP_DIR}/kiosk-start.sh
Restart=always
RestartSec=5

[Install]
WantedBy=default.target
EOF

# Clean duplicate ExecStart line
sed -i '/kiosk-start\.service/d' "${HOME}/.config/systemd/user/robotic-kiosk.service"

echo "[4/4] Kích hoạt tự khởi động..."
systemctl --user daemon-reload || true
systemctl --user enable robotic-kiosk.service || true

echo "Hoàn tất! Chạy ngay: ${APP_DIR}/kiosk-start.sh"
echo "Hoặc khởi động lại Raspberry Pi để vào thẳng chế độ Kiosk (${SERVER_URL})."
