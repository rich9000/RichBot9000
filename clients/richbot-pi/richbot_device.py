#!/usr/bin/env python3
"""Headless RichBot device.

Runs on a Raspberry Pi or any Linux box with a webcam, mic and speaker. On boot it
enrolls with the RichBot server if it has no identity yet, connects to the websocket
server with its own device secret, and waits with a pairing code until someone claims
it on /app/remote-richbots. After that the owner's assistants can look (camera),
listen (mic) and speak through it.

Config:  /etc/richbot/config.json    (optional, see DEFAULT_CONFIG)
State:   /var/lib/richbot/device.json (device id, secret, last config from the server)
Status:  http://<device>:8080/        (dashboard for the display: pairing code, state, last look)
"""

import asyncio
import base64
import json
import logging
import os
import platform
import re
import shutil
import socket
import ssl
import sys
import threading
import time
import urllib.error
import urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

import websockets

VERSION = "0.1.0"

DEFAULT_CONFIG = {
    "server": "https://richbot9000.com",
    "ws_url": "wss://richbot9000.com:9502",
    # TLS name to check when ws_url uses an IP address (e.g. a test server on the LAN).
    "ws_server_name": None,
    "name": None,
    "camera": "/dev/video0",
    "camera_size": "640x480",
    # ALSA devices. "auto" picks the first USB mic and the first non-HDMI speaker.
    "mic": "auto",
    "speaker": "auto",
    "status_port": 8080,
    "speak_pairing_code": True,
}

CONFIG_PATH = os.environ.get("RICHBOT_CONFIG", "/etc/richbot/config.json")
STATE_DIR = os.environ.get("RICHBOT_STATE_DIR", "/var/lib/richbot")
STATE_PATH = os.path.join(STATE_DIR, "device.json")

MIC_RATE = 24000  # the realtime assistant takes 24 kHz mono PCM16
MIC_CHUNK = MIC_RATE * 2 // 10  # 100 ms

log = logging.getLogger("richbot")


# ---------------------------------------------------------------- config / state

def load_json(path, default):
    try:
        with open(path) as fh:
            return json.load(fh)
    except FileNotFoundError:
        return default
    except (OSError, ValueError) as e:
        log.warning("Could not read %s: %s", path, e)
        return default


def save_state(state):
    os.makedirs(STATE_DIR, exist_ok=True)
    tmp = STATE_PATH + ".tmp"
    with open(tmp, "w") as fh:
        json.dump(state, fh, indent=2)
    os.chmod(tmp, 0o600)
    os.replace(tmp, STATE_PATH)


def alsa_devices(kind):
    """[(card_id, device_number, description)] from `arecord -l` / `aplay -l`."""
    tool = "arecord" if kind == "capture" else "aplay"
    try:
        out = os.popen(f"{tool} -l 2>/dev/null").read()
    except OSError:
        return []
    found = []
    for m in re.finditer(r"^card \d+: (\S+) \[([^\]]*)\], device (\d+): ([^\n]*)", out, re.M):
        found.append((m.group(1), int(m.group(3)), f"{m.group(2)} {m.group(4)}"))
    return found


def pick_alsa(setting, kind):
    if setting and setting != "auto":
        return setting
    devices = alsa_devices(kind)
    if kind == "capture":
        preferred = [d for d in devices if "usb" in d[2].lower()] or devices
    else:
        preferred = [d for d in devices if "hdmi" not in d[2].lower()] or devices
    if not preferred:
        return "default"
    card, dev, _ = preferred[0]
    return f"plughw:CARD={card},DEV={dev}"


# ---------------------------------------------------------------- the device

class Device:
    def __init__(self, config):
        self.config = config
        self.state = load_json(STATE_PATH, {})
        self.mic = pick_alsa(config["mic"], "capture")
        self.speaker = pick_alsa(config["speaker"], "playback")
        self.ws = None
        self.connected = False
        self.status = {"started": time.time(), "last_command": None, "last_transcript": None, "error": None}
        self.mic_task = None
        self.video_task = None
        self.latest_frame = None
        self.last_look = None  # (jpeg bytes, unix time) of the last image sent to the server
        self.assistant_player = None
        self.last_code_spoken = 0
        self.send_lock = asyncio.Lock()
        self.camera_lock = asyncio.Lock()  # the camera opens once at a time
        self.tasks = set()

    def spawn(self, coro):
        task = asyncio.create_task(coro)
        self.tasks.add(task)
        task.add_done_callback(self.tasks.discard)
        return task

    # --- identity

    @property
    def device_id(self):
        return self.state.get("device_id")

    def headers(self):
        return {"X-Richbot-Device": self.device_id or "", "X-Richbot-Secret": self.state.get("device_secret", "")}

    def http(self, method, path, body=None, headers=None, raw=False, timeout=30):
        url = self.config["server"].rstrip("/") + path
        data = json.dumps(body).encode() if body is not None else None
        req = urllib.request.Request(url, data=data, method=method)
        req.add_header("Accept", "application/json" if not raw else "*/*")
        req.add_header("User-Agent", f"richbot-device/{VERSION}")
        if data is not None:
            req.add_header("Content-Type", "application/json")
        for k, v in (headers or {}).items():
            req.add_header(k, v)
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            payload = resp.read()
        return payload if raw else json.loads(payload or b"{}")

    async def enroll(self):
        delay = 5
        while True:
            try:
                data = await asyncio.to_thread(self.http, "POST", "/api/remote-richbots/enroll", {
                    "name": self.config.get("name") or f"RichBot {socket.gethostname()}",
                    "platform": f"{platform.system()} {platform.machine()}",
                    "version": VERSION,
                    "hostname": socket.gethostname(),
                })
                self.state = {
                    "device_id": data["device_id"],
                    "device_secret": data["device_secret"],
                    "pairing_code": data.get("pairing_code"),
                    "claimed": False,
                    "enrolled_at": time.time(),
                }
                save_state(self.state)
                log.info("Enrolled as %s, pairing code %s", self.device_id, self.state["pairing_code"])
                return
            except (urllib.error.URLError, OSError, ValueError, KeyError) as e:
                self.status["error"] = f"enroll failed: {e}"
                log.warning("Enroll failed (%s); retrying in %ss", e, delay)
                await asyncio.sleep(delay)
                delay = min(delay * 2, 300)

    # --- websocket

    def ssl_context(self):
        return ssl.create_default_context() if self.config["ws_url"].startswith("wss://") else None

    async def run(self):
        delay = 2
        while True:
            if not self.device_id:
                await self.enroll()
            url = f"{self.config['ws_url'].rstrip('/')}/remote-richbot/{self.device_id}?device_secret={self.state['device_secret']}"
            kwargs = {"ping_interval": None, "max_size": None, "open_timeout": 20}
            ctx = self.ssl_context()
            if ctx:
                kwargs["ssl"] = ctx
                if self.config.get("ws_server_name"):
                    kwargs["server_hostname"] = self.config["ws_server_name"]
            try:
                async with websockets.connect(url, **kwargs) as ws:
                    self.ws = ws
                    self.connected = True
                    self.status["error"] = None
                    delay = 2
                    log.info("Connected to %s", self.config["ws_url"])
                    await self.send({
                        "type": "device_register",
                        "device_id": self.device_id,
                        "capabilities": {"audio": True, "video": True, "screen": False, "text": True, "speaker": True},
                        "client": {"kind": "headless", "version": VERSION},
                    })
                    pinger = asyncio.create_task(self.ping_loop())
                    try:
                        async for raw in ws:
                            try:
                                data = json.loads(raw)
                            except ValueError:
                                continue
                            self.spawn(self.on_message(data))
                    except websockets.exceptions.ConnectionClosed:
                        pass
                    finally:
                        pinger.cancel()
                    log.info("Closed by server: %s %s", ws.close_code, ws.close_reason or "")
                    if ws.close_code == 1008 and "Unknown device" in (ws.close_reason or ""):
                        self.forget_identity()
            except websockets.exceptions.InvalidHandshake as e:
                self.status["error"] = f"refused: {e}"
                log.warning("Websocket refused: %s", e)
            except (OSError, asyncio.TimeoutError, websockets.exceptions.WebSocketException) as e:
                self.status["error"] = f"connection: {e}"
                log.warning("Websocket error: %s", e)
            finally:
                if self.connected:
                    log.info("Disconnected")
                self.connected = False
                self.ws = None
                await self.stop_mic()
                await self.stop_video()
                self.stop_assistant_audio()
            await asyncio.sleep(delay)
            delay = min(delay * 2, 60)

    def forget_identity(self):
        log.warning("Server does not know this device any more; enrolling again")
        self.state = {}
        save_state(self.state)

    async def send(self, payload):
        if not self.ws:
            return
        async with self.send_lock:
            try:
                await self.ws.send(json.dumps(payload))
            except websockets.exceptions.ConnectionClosed:
                pass

    async def ping_loop(self):
        while True:
            await self.send({"type": "ping"})
            await asyncio.sleep(30)

    # --- messages

    async def on_message(self, data):
        kind = data.get("type") or data.get("event")
        if kind in ("pong", "welcome", "device_registered"):
            return
        if kind == "device_config":
            await self.apply_config(data)
        elif kind == "device_command":
            await self.on_command(data)
        elif kind in ("response.audio.delta", "response.output_audio.delta"):
            if data.get("delta"):
                await self.play_assistant_audio(data["delta"])
        elif kind in ("transcript_complete", "transcript"):
            text = data.get("transcript") or data.get("text")
            if text:
                self.status["last_transcript"] = text
                log.info("Heard: %s", text)
        elif kind == "assistant_detached":
            self.stop_assistant_audio()
        elif kind == "error":
            self.status["error"] = data.get("message")
            log.warning("Server: %s", data.get("message"))

    async def apply_config(self, config):
        was_claimed = self.state.get("claimed")
        for key in ("claimed", "pairing_code", "name", "location", "owner", "assistant_id", "settings"):
            if key in config:
                self.state[key] = config[key]
        save_state(self.state)
        if not self.state.get("claimed"):
            log.info("Waiting to be paired. Pairing code: %s", self.state.get("pairing_code"))
            await self.announce_pairing_code()
            return
        if not was_claimed:
            log.info("Paired as %r for %s", self.state.get("name"), self.state.get("owner"))
            await self.say_locally(f"Paired. I am {self.state.get('name') or 'ready'}.")
        if self.state.get("assistant_id"):
            await self.send({"type": "attach_assistant", "assistant_id": int(self.state["assistant_id"]), "device_id": self.device_id})

    async def on_command(self, data):
        command = data.get("command") or data.get("action")
        params = data.get("parameters") or data
        self.status["last_command"] = f"{command} at {time.strftime('%H:%M:%S')}"
        log.info("Command: %s", command)
        reply = {"type": "device_command_response", "command": command, "source_fd": data.get("source_fd"),
                 "command_id": data.get("command_id"), "ok": True}
        try:
            if command == "configure":
                await self.apply_config(params)
            elif command == "capture_image":
                frame = await self.grab_frame()
                self.last_look = (base64.b64decode(frame), time.time())
                await self.send({"type": "device_media", "media_type": "image", "format": "jpg", "data": frame})
            elif command == "start_video":
                await self.start_video()
            elif command == "stop_video":
                await self.stop_video()
            elif command == "start_audio":
                await self.start_mic()
            elif command == "stop_audio":
                await self.stop_mic()
            elif command == "speak_text":
                text = params.get("text") or params.get("speak_text") or data.get("text")
                if text:
                    await self.speak(text)
            elif command == "play_url":
                url = params.get("url") or params.get("play_url")
                if url:
                    await self.play_source(url)
            elif command == "play_audio":
                b64 = params.get("data") or params.get("audio")
                if b64:
                    await self.play_source("pipe:0", base64.b64decode(b64))
            elif command in ("attach_assistant", "detach_assistant"):
                assistant = None if command == "detach_assistant" else (params.get("assistant_id") or data.get("assistant_id"))
                self.state["assistant_id"] = assistant
                save_state(self.state)
                await self.send({"type": "attach_assistant", "assistant_id": int(assistant) if assistant else None,
                                 "device_id": self.device_id, "replace": True})
            else:
                reply.update(ok=False, error=f"unsupported command: {command}")
        except Exception as e:  # report every failure back instead of dropping the command
            log.exception("Command %s failed", command)
            reply.update(ok=False, error=str(e))
        await self.send(reply)

    # --- camera

    def camera_input(self):
        return ["-f", "v4l2", "-video_size", self.config["camera_size"], "-i", self.config["camera"]]

    async def grab_frame(self):
        # While video runs it owns the camera: use its next frame.
        if self.video_task:
            for _ in range(40):
                if self.latest_frame:
                    return self.latest_frame
                await asyncio.sleep(0.25)
            raise RuntimeError("camera: video is on but no frame arrived")
        async with self.camera_lock:
            # Skip the first frames: the camera needs a moment to set its exposure.
            proc = await asyncio.create_subprocess_exec(
                "ffmpeg", "-loglevel", "error", *self.camera_input(), "-vf", r"select=gte(n\,30)",
                "-frames:v", "1", "-f", "image2pipe", "-c:v", "mjpeg", "-q:v", "4", "-",
                stdout=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.PIPE)
            out, err = await asyncio.wait_for(proc.communicate(), timeout=20)
        if proc.returncode != 0 or not out:
            raise RuntimeError(f"camera: {err.decode(errors='replace').strip() or 'no frame'}")
        return base64.b64encode(out).decode()

    async def start_video(self):
        if self.video_task:
            return
        self.video_task = asyncio.create_task(self.video_loop())

    async def stop_video(self):
        if self.video_task:
            self.video_task.cancel()
            self.video_task = None
        self.latest_frame = None

    async def video_loop(self):
        """One JPEG a second, like the browser kiosk."""
        async with self.camera_lock:
            await self.stream_video()

    async def stream_video(self):
        proc = await asyncio.create_subprocess_exec(
            "ffmpeg", "-loglevel", "error", *self.camera_input(), "-vf", "fps=1",
            "-f", "image2pipe", "-c:v", "mjpeg", "-q:v", "5", "-",
            stdout=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.DEVNULL)
        buf = b""
        try:
            while True:
                chunk = await proc.stdout.read(65536)
                if not chunk:
                    break
                buf += chunk
                while True:
                    start = buf.find(b"\xff\xd8")
                    end = buf.find(b"\xff\xd9", start + 2)
                    if start < 0 or end < 0:
                        break
                    jpeg, buf = buf[start:end + 2], buf[end + 2:]
                    self.latest_frame = base64.b64encode(jpeg).decode()
                    self.last_look = (jpeg, time.time())
                    await self.send({"type": "device_media", "media_type": "image", "format": "jpg", "data": self.latest_frame})
        finally:
            if proc.returncode is None:
                proc.kill()
                await proc.wait()

    # --- mic

    async def start_mic(self):
        if self.mic_task:
            return
        self.mic_task = asyncio.create_task(self.mic_loop())

    async def stop_mic(self):
        if self.mic_task:
            self.mic_task.cancel()
            self.mic_task = None

    async def mic_loop(self):
        proc = await asyncio.create_subprocess_exec(
            "arecord", "-q", "-D", self.mic, "-f", "S16_LE", "-r", str(MIC_RATE), "-c", "1", "-t", "raw",
            stdout=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.PIPE)
        log.info("Mic on (%s)", self.mic)
        try:
            while True:
                chunk = await proc.stdout.readexactly(MIC_CHUNK)
                await self.send({"type": "input_audio_buffer.append", "audio": base64.b64encode(chunk).decode()})
        except asyncio.IncompleteReadError:
            err = (await proc.stderr.read()).decode(errors="replace").strip()
            self.status["error"] = f"mic stopped: {err}"
            log.warning("Mic stopped: %s", err)
        finally:
            if proc.returncode is None:
                proc.kill()
                await proc.wait()
            log.info("Mic off")
            self.mic_task = None

    # --- speaker

    async def play_source(self, source, data=None):
        proc = await asyncio.create_subprocess_exec(
            "ffmpeg", "-loglevel", "error", "-i", source, "-ac", "2", "-f", "alsa", self.speaker,
            stdin=asyncio.subprocess.PIPE if data is not None else asyncio.subprocess.DEVNULL,
            stderr=asyncio.subprocess.PIPE)
        _, err = await asyncio.wait_for(proc.communicate(data), timeout=300)
        if proc.returncode != 0:
            raise RuntimeError(f"speaker: {err.decode(errors='replace').strip()}")

    async def speak(self, text):
        audio = await asyncio.to_thread(self.http, "POST", "/api/remote-richbots/device/speech",
                                        {"text": text[:1000]}, self.headers(), True, 60)
        await self.play_source("pipe:0", audio)

    async def say_locally(self, text):
        """Offline speech for setup messages (no owner yet to pay for server speech)."""
        if not shutil.which("espeak-ng"):
            return
        try:
            proc = await asyncio.create_subprocess_exec(
                "espeak-ng", "-s", "140", "--stdout", text, stdout=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.DEVNULL)
            wav, _ = await proc.communicate()
            if wav:
                await self.play_source("pipe:0", wav)
        except (OSError, RuntimeError) as e:
            log.warning("Local speech failed: %s", e)

    async def announce_pairing_code(self):
        code = self.state.get("pairing_code")
        if not code or not self.config.get("speak_pairing_code") or time.time() - self.last_code_spoken < 600:
            return
        self.last_code_spoken = time.time()
        spelled = ", ".join(" ".join(part) for part in code.split("-"))
        await self.say_locally(f"RichBot pairing code: {spelled}. Again: {spelled}.")

    async def play_assistant_audio(self, b64):
        if not self.assistant_player or self.assistant_player.returncode is not None:
            self.assistant_player = await asyncio.create_subprocess_exec(
                "aplay", "-q", "-D", self.speaker, "-f", "S16_LE", "-r", "24000", "-c", "1", "-t", "raw",
                stdin=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.DEVNULL)
        try:
            self.assistant_player.stdin.write(base64.b64decode(b64))
            await self.assistant_player.stdin.drain()
        except (BrokenPipeError, ConnectionResetError):
            self.assistant_player = None

    def stop_assistant_audio(self):
        if self.assistant_player and self.assistant_player.returncode is None:
            self.assistant_player.kill()
        self.assistant_player = None

    # --- status page

    def snapshot(self):
        return {
            "version": VERSION,
            "device_id": self.device_id,
            "connected": self.connected,
            "claimed": bool(self.state.get("claimed")),
            "pairing_code": None if self.state.get("claimed") else self.state.get("pairing_code"),
            "name": self.state.get("name"),
            "hostname": socket.gethostname(),
            "ip": local_ip(),
            "last_frame_at": round(self.last_look[1]) if self.last_look else None,
            "owner": self.state.get("owner"),
            "assistant_id": self.state.get("assistant_id"),
            "mic": {"device": self.mic, "on": bool(self.mic_task)},
            "camera": {"device": self.config["camera"], "streaming": bool(self.video_task)},
            "speaker": self.speaker,
            **self.status,
        }


def local_ip():
    try:
        with socket.socket(socket.AF_INET, socket.SOCK_DGRAM) as sock:
            sock.connect(("192.0.2.1", 9))  # no traffic is sent; this just picks the outgoing interface
            return sock.getsockname()[0]
    except OSError:
        return None


DISPLAY_PAGE = os.path.join(os.path.dirname(os.path.abspath(__file__)), "display.html")


def serve_status(device, port):
    class Handler(BaseHTTPRequestHandler):
        def log_message(self, *args):
            pass

        def reply(self, status, body, kind):
            self.send_response(status)
            self.send_header("Content-Type", kind)
            self.send_header("Content-Length", str(len(body)))
            self.send_header("Cache-Control", "no-store")
            # The display may load this from the local web server on another port.
            self.send_header("Access-Control-Allow-Origin", "*")
            self.end_headers()
            self.wfile.write(body)

        def do_GET(self):
            path = self.path.split("?", 1)[0]
            if path == "/status.json":
                self.reply(200, json.dumps(device.snapshot(), indent=2).encode(), "application/json")
            elif path == "/frame.jpg" and device.last_look:
                self.reply(200, device.last_look[0], "image/jpeg")
            elif path == "/":
                try:
                    with open(DISPLAY_PAGE, "rb") as fh:
                        self.reply(200, fh.read(), "text/html; charset=utf-8")
                except OSError:
                    self.reply(200, json.dumps(device.snapshot(), indent=2).encode(), "application/json")
            else:
                self.reply(404, b"not found", "text/plain")

    server = ThreadingHTTPServer(("0.0.0.0", port), Handler)
    threading.Thread(target=server.serve_forever, daemon=True).start()
    log.info("Status page on port %s", port)


async def main():
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s", stream=sys.stdout)
    config = {**DEFAULT_CONFIG, **load_json(CONFIG_PATH, {})}
    device = Device(config)
    log.info("RichBot device %s starting; mic=%s speaker=%s camera=%s", VERSION, device.mic, device.speaker, config["camera"])
    if config.get("status_port"):
        serve_status(device, int(config["status_port"]))
    await device.run()


if __name__ == "__main__":
    try:
        asyncio.run(main())
    except KeyboardInterrupt:
        pass
