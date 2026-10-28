#!/usr/bin/env bash
# Install the headless RichBot device client as a boot service.
# Works on Raspberry Pi OS (Bookworm or later) and Ubuntu 22.04+. Run as root from this folder:
#   sudo ./install.sh
# Re-running it upgrades the client and keeps the device's identity and config.
set -euo pipefail

if [[ $EUID -ne 0 ]]; then
    echo "Run as root: sudo $0" >&2
    exit 1
fi

HERE="$(cd "$(dirname "$0")" && pwd)"
APP=/opt/richbot-device

apt-get update -qq
DEBIAN_FRONTEND=noninteractive apt-get install -y -qq python3 python3-venv ffmpeg alsa-utils v4l-utils espeak-ng >/dev/null

if ! id richbot >/dev/null 2>&1; then
    useradd --system --home-dir /var/lib/richbot --shell /usr/sbin/nologin richbot
fi
usermod -aG audio,video richbot

install -d -m 755 "$APP" /etc/richbot
install -d -m 700 -o richbot -g richbot /var/lib/richbot
install -m 644 "$HERE/richbot_device.py" "$HERE/display.html" "$HERE/requirements.txt" "$APP/"

if [[ ! -x "$APP/venv/bin/python" ]]; then
    python3 -m venv "$APP/venv"
fi
"$APP/venv/bin/pip" install -q --upgrade pip
"$APP/venv/bin/pip" install -q -r "$APP/requirements.txt"

if [[ ! -f /etc/richbot/config.json ]]; then
    install -m 644 "$HERE/config.example.json" /etc/richbot/config.json
fi

install -m 644 "$HERE/richbot-device.service" /etc/systemd/system/richbot-device.service
systemctl daemon-reload
systemctl enable richbot-device.service >/dev/null
systemctl restart richbot-device.service

sleep 3
systemctl --no-pager --lines=15 status richbot-device.service || true
echo
echo "Status page: http://$(hostname -I | awk '{print $1}'):8080/"
echo "Logs:        journalctl -u richbot-device -f"
