# Headless RichBot device

A RichBot that runs without a browser: a Raspberry Pi (or any Linux box) with a webcam,
mic and speaker. It starts on boot, connects to the RichBot websocket server with its own
device secret, and waits to be paired. A screen is optional.

## Install

Copy this folder to the device and run:

```
sudo ./install.sh
```

The installer sets up `ffmpeg`, `alsa-utils`, `espeak-ng`, a Python venv in `/opt/richbot-device`,
a `richbot` system user, and the `richbot-device` service. Re-run it to upgrade.

## Pairing

1. On first boot the device enrolls with `POST /api/remote-richbots/enroll` and gets an id,
   a secret (kept in `/var/lib/richbot/device.json`) and a pairing code like `ABC-234`.
2. It shows the code at `http://<device>:8080/`, logs it (`journalctl -u richbot-device`),
   and reads it out of the speaker every 10 minutes while it waits.
3. Someone enters the code under **Pair a device** on `/app/remote-richbots`. The device is
   now theirs; the server sends it its name, and the owner's assistants can use it.

Unpaired devices that go quiet are dropped after 7 days; the device enrolls again on its own.
To reset a device, stop the service and delete `/var/lib/richbot/device.json`.

## Config

`/etc/richbot/config.json` (all optional):

| key | default | |
| --- | --- | --- |
| `server` | `https://richbot9000.com` | HTTP API |
| `ws_url` | `wss://richbot9000.com:9502` | websocket server |
| `ws_server_name` | none | TLS name to check when `ws_url` is an IP |
| `camera` | `/dev/video0` | V4L2 camera |
| `camera_size` | `640x480` | |
| `mic`, `speaker` | `auto` | ALSA device, e.g. `plughw:CARD=PCH,DEV=0`. `auto` = first USB mic, first non-HDMI output |
| `status_port` | `8080` | `0` turns the status page off |
| `speak_pairing_code` | `true` | |

## What it answers

Commands from the server (queued by tools like look/listen/say, or sent from the device page):
`capture_image`, `start_video`/`stop_video` (1 JPEG a second), `start_audio`/`stop_audio`
(24 kHz PCM to the attached assistant), `speak_text`, `play_url`, `play_audio`,
`attach_assistant`/`detach_assistant`, and `configure`.

## Not yet

Continuous audio recording, motion clips and on-device transcripts are planned, not built.
