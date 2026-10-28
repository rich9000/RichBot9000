#!/usr/bin/env python3
"""Headless RichBot device.

Runs on a Raspberry Pi or any Linux box with a webcam, mic and speaker. On boot it
enrolls with the RichBot server if it has no identity yet, connects to the websocket
server with its own device secret, and waits with a pairing code until someone claims
it on /app/remote-richbots. After that the owner's assistants can look (camera),
listen (mic) and speak through it.

When the owner turns recording on, it keeps the speech it hears (silence is skipped) as
Opus files for a number of days, transcribes each piece twice with whisper.cpp (a fast
model right away, so keywords can trigger tools and assistants, then a more accurate one
in the background) and sends the transcripts and audio to the server.

Config:  /etc/richbot/config.json    (optional, see DEFAULT_CONFIG)
State:   /var/lib/richbot/device.json (device id, secret, last config from the server)
Audio:   /var/lib/richbot/recordings/YYYY-MM-DD/<segment>.ogg + .json
Status:  http://<device>:8080/        (dashboard for the display: pairing code, state, last look)
"""

import asyncio
import base64
import collections
import json
import logging
import math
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
import wave
from array import array
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

import websockets

VERSION = "0.2.0"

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
    # The owner turns recording on and off on the website; false here forbids it on this box.
    "allow_recording": True,
    "whisper_cli": "whisper-cli",
    "whisper_models": "/var/lib/whisper/models",
    "live_model": "base.en",          # fast enough to keep up: triggers keywords right away
    "archive_model": "small.en-q5_1",  # more accurate, slower than real time; null to skip
    "vad_min_rms": 200,               # quietest sound that can count as speech
}

CONFIG_PATH = os.environ.get("RICHBOT_CONFIG", "/etc/richbot/config.json")
STATE_DIR = os.environ.get("RICHBOT_STATE_DIR", "/var/lib/richbot")
STATE_PATH = os.path.join(STATE_DIR, "device.json")

CAPTURE_RATE = 48000  # one capture feeds both: 24 kHz for the assistant, 16 kHz for Whisper
CAPTURE_CHUNK = CAPTURE_RATE * 2 // 10  # 100 ms of mono PCM16
REC_RATE = 16000
RECORDINGS_DIR = os.path.join(STATE_DIR, "recordings")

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
        self.capture_task = None
        self.streaming = False  # mic audio goes to the attached assistant
        self.recorder = Recorder(self)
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
        await self.update_capture()  # recording does not wait for the server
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
                await self.stop_mic()  # recording carries on offline; uploads catch up later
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
        await self.update_capture()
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

    def recording_settings(self):
        rec = (self.state.get("settings") or {}).get("recording") or {}
        return {
            "enabled": bool(rec.get("enabled")) and bool(self.state.get("claimed")) and bool(self.config.get("allow_recording")),
            "retention_days": int(rec.get("retention_days") or 30),
            "upload_audio": rec.get("upload_audio", True) is not False,
        }

    async def start_mic(self):
        self.streaming = True
        await self.update_capture()

    async def stop_mic(self):
        self.streaming = False
        await self.update_capture()

    async def update_capture(self):
        """The mic runs while the assistant listens or recording is on, and not otherwise."""
        recording = self.recording_settings()["enabled"]
        self.recorder.set_enabled(recording)
        wanted = self.streaming or recording
        if wanted and not self.capture_task:
            self.capture_task = asyncio.create_task(self.capture_loop())
        elif not wanted and self.capture_task:
            self.capture_task.cancel()
            self.capture_task = None

    async def capture_loop(self):
        while True:
            proc = await asyncio.create_subprocess_exec(
                "arecord", "-q", "-D", self.mic, "-f", "S16_LE", "-r", str(CAPTURE_RATE), "-c", "1", "-t", "raw",
                stdout=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.PIPE)
            log.info("Mic on (%s)", self.mic)
            try:
                while True:
                    chunk = array("h", await proc.stdout.readexactly(CAPTURE_CHUNK))
                    if self.streaming:
                        half = array("h", [(chunk[i] + chunk[i + 1]) >> 1 for i in range(0, len(chunk), 2)])
                        await self.send({"type": "input_audio_buffer.append", "audio": base64.b64encode(half.tobytes()).decode()})
                    if self.recorder.enabled:
                        third = array("h", [(chunk[i] + chunk[i + 1] + chunk[i + 2]) // 3 for i in range(0, len(chunk), 3)])
                        self.recorder.feed(third)
            except asyncio.IncompleteReadError:
                err = (await proc.stderr.read()).decode(errors="replace").strip()
                self.status["error"] = f"mic stopped: {err}"
                log.warning("Mic stopped: %s", err)
            finally:
                if proc.returncode is None:
                    proc.kill()
                    await proc.wait()
                log.info("Mic off")
            await asyncio.sleep(5)  # the mic dropped out (unplugged?): try again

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
            "mic": {"device": self.mic, "on": bool(self.capture_task), "streaming": self.streaming},
            "recording": self.recorder.snapshot(),
            "camera": {"device": self.config["camera"], "streaming": bool(self.video_task)},
            "speaker": self.speaker,
            **self.status,
        }


# ---------------------------------------------------------------- recording

class Recorder:
    """Cuts the mic into speech segments, keeps them as Opus, transcribes and uploads them.

    A segment starts when the sound rises well above the room's noise floor and ends after a
    second of quiet (or at 30 s, Whisper's window). Each one gets a quick transcript from the
    live model, which goes to the server at once so keyword triggers fire, and later a better
    one from the archive model. Pieces Whisper finds no words in are thrown away.
    """

    CHUNK_S = 0.1
    PREROLL = 5        # chunks kept from before the start
    START_CHUNKS = 2   # loud chunks in a row that start a segment
    END_CHUNKS = 15    # quiet chunks in a row that end it
    MAX_CHUNKS = 300   # 30 s
    MIN_VOICED = 4     # shorter bursts (a cough, a door) are dropped
    NOISE_WORDS = {"", "you", "thank you.", "thank you", "bye.", ".", "thanks for watching!"}

    def __init__(self, device):
        self.device = device
        self.enabled = False
        self.noise = 300.0
        self.level = (0, 0, 0)  # (last rms, noise floor, speech threshold): for tuning
        self.preroll = collections.deque(maxlen=self.PREROLL)
        self.segment = None  # list of chunks while speech is going on
        self.started_at = 0.0
        self.loud = self.quiet = self.voiced = 0
        self.live_queue = asyncio.Queue()
        self.archive_queue = asyncio.Queue()
        self.workers = []
        self.stats = {"segments_today": 0, "day": None, "last_segment_at": None, "backlog": 0}

    def set_enabled(self, enabled):
        if enabled == self.enabled:
            return
        self.enabled = enabled
        log.info("Recording %s", "on" if enabled else "off")
        if enabled and not self.workers:
            os.makedirs(RECORDINGS_DIR, exist_ok=True)
            self.requeue_leftovers()
            self.workers = [asyncio.create_task(w()) for w in (self.live_worker, self.archive_worker, self.housekeeping)]
        if not enabled:
            self.segment = None

    def feed(self, samples):
        rms = math.sqrt(sum(x * x for x in samples) / len(samples)) if samples else 0.0
        floor = float(self.device.config.get("vad_min_rms") or 200)
        threshold = max(self.noise * 2.2, floor)  # to start a segment
        keep = max(self.noise * 1.7, floor)       # to keep one going
        self.level = (round(rms), round(self.noise), round(threshold))
        if self.segment is None:
            # The noise floor follows quiet quickly and loud slowly, so talk does not raise it.
            self.noise += (rms - self.noise) * (0.1 if rms < self.noise else 0.005)
            self.preroll.append(samples)
            self.loud = self.loud + 1 if rms >= threshold else 0
            if self.loud >= self.START_CHUNKS:
                self.segment = list(self.preroll)
                self.started_at = time.time() - len(self.segment) * self.CHUNK_S
                self.quiet, self.voiced = 0, self.loud
            return
        self.segment.append(samples)
        if rms >= keep:
            self.quiet = 0
            self.voiced += 1
        else:
            self.quiet += 1
        if self.quiet >= self.END_CHUNKS or len(self.segment) >= self.MAX_CHUNKS:
            self.finish()

    def finish(self):
        segment, voiced = self.segment, self.voiced
        self.segment, self.loud, self.preroll = None, 0, collections.deque(maxlen=self.PREROLL)
        if voiced < self.MIN_VOICED:
            return
        log.info("Speech segment %.1fs", len(segment) * self.CHUNK_S)
        started = self.started_at
        seg_id = time.strftime("%Y%m%dT%H%M%S", time.localtime(started)) + f"_{int(started * 1000) % 1000:03d}"
        folder = os.path.join(RECORDINGS_DIR, time.strftime("%Y-%m-%d", time.localtime(started)))
        os.makedirs(folder, exist_ok=True)
        wav_path = os.path.join(folder, seg_id + ".wav")
        with wave.open(wav_path, "wb") as w:
            w.setnchannels(1)
            w.setsampwidth(2)
            w.setframerate(REC_RATE)
            for chunk in segment:
                w.writeframes(chunk.tobytes())
        meta = {"segment_id": seg_id, "started_at": round(started, 3), "duration_ms": int(len(segment) * self.CHUNK_S * 1000),
                "live_text": None, "text": None, "text_model": None, "uploaded": None}
        self.live_queue.put_nowait((wav_path, meta))

    def requeue_leftovers(self):
        """Segments a restart interrupted: finish the archive pass, or drop ones never transcribed."""
        for day in sorted(os.listdir(RECORDINGS_DIR))[-2:]:
            folder = os.path.join(RECORDINGS_DIR, day)
            for name in sorted(os.listdir(folder)):
                if name.endswith(".wav"):
                    wav_path = os.path.join(folder, name)
                    if os.path.exists(wav_path[:-4] + ".json"):
                        self.archive_queue.put_nowait(wav_path)
                    else:
                        os.remove(wav_path)

    # --- workers

    async def whisper(self, model, wav_path, duration_ms, threads, nice=False):
        cfg = self.device.config
        model_path = os.path.join(cfg["whisper_models"], f"ggml-{model}.bin")
        if not os.path.exists(model_path):
            raise RuntimeError(f"Whisper model missing: {model_path}")
        # Whisper always works on a 30 s window; sizing it to the clip makes short clips 3-4x faster.
        audio_ctx = max(384, min(1500, int((duration_ms / 1000 + 2) * 50) + 100))
        cmd = [cfg["whisper_cli"], "-m", model_path, "-t", str(threads), "-ac", str(audio_ctx),
               "-l", "en", "-nt", "-np", "-f", wav_path]
        if nice:
            cmd = ["nice", "-n", "10", *cmd]
        proc = await asyncio.create_subprocess_exec(*cmd, stdout=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.PIPE)
        out, err = await asyncio.wait_for(proc.communicate(), timeout=600)
        if proc.returncode != 0:
            raise RuntimeError(f"whisper: {err.decode(errors='replace').strip()[-300:]}")
        # Drop sound labels Whisper adds for non-speech: [BLANK_AUDIO], (music), *gasp*.
        text = re.sub(r"\[[^\]]*\]|\([^)]*\)|\*[^*]*\*", " ", out.decode(errors="replace"))
        return re.sub(r"\s+", " ", text).strip()

    def is_noise(self, text):
        return text.lower() in self.NOISE_WORDS

    async def live_worker(self):
        while True:
            wav_path, meta = await self.live_queue.get()
            try:
                text = await self.whisper(self.device.config["live_model"], wav_path, meta["duration_ms"], threads=4)
                if self.is_noise(text):
                    log.info("No words in segment (%r); dropped", text)
                    os.remove(wav_path)
                    continue
                meta["live_text"] = text
                ogg_path = wav_path[:-4] + ".ogg"
                proc = await asyncio.create_subprocess_exec(
                    "ffmpeg", "-loglevel", "error", "-y", "-i", wav_path, "-c:a", "libopus", "-b:a", "16k",
                    "-application", "voip", ogg_path, stderr=asyncio.subprocess.PIPE)
                _, err = await proc.communicate()
                if proc.returncode != 0:
                    raise RuntimeError(f"opus: {err.decode(errors='replace').strip()}")
                self.save_meta(wav_path, meta)
                self.note_segment(meta, text)
                await self.device.send({"type": "device_transcript", "text": text, "segment_id": meta["segment_id"],
                                        "started_at": meta["started_at"], "model": self.device.config["live_model"]})
                await self.upload(wav_path[:-4], meta, with_audio=False)
                if self.device.config.get("archive_model"):
                    self.archive_queue.put_nowait(wav_path)
                else:
                    os.remove(wav_path)
                    await self.upload(wav_path[:-4], meta, with_audio=True)
            except Exception as e:  # keep recording whatever one segment does
                self.device.status["error"] = f"recording: {e}"
                log.warning("Live transcription failed for %s: %s", wav_path, e)
            finally:
                self.stats["backlog"] = self.archive_queue.qsize()

    async def archive_worker(self):
        while True:
            wav_path = await self.archive_queue.get()
            base = wav_path[:-4]
            meta = load_json(base + ".json", None)
            try:
                if meta is None:
                    continue
                # Behind by more than ~10 minutes of speech: keep the live transcript for this one.
                if self.archive_queue.qsize() < 40:
                    model = self.device.config["archive_model"]
                    text = await self.whisper(model, wav_path, meta["duration_ms"], threads=2, nice=True)
                    if text and not self.is_noise(text):
                        meta.update(text=text, text_model=model)
                        self.save_meta(wav_path, meta)
                await self.upload(base, meta, with_audio=True)
            except Exception as e:
                log.warning("Archive transcription failed for %s: %s", wav_path, e)
            finally:
                if os.path.exists(wav_path):
                    os.remove(wav_path)
                self.stats["backlog"] = self.archive_queue.qsize()

    async def housekeeping(self):
        """Hourly: drop days past retention (sooner if the disk gets full) and retry uploads."""
        while True:
            try:
                self.prune()
                await self.retry_uploads()
            except Exception as e:
                log.warning("Recording housekeeping failed: %s", e)
            await asyncio.sleep(3600)

    def prune(self):
        keep = self.device.recording_settings()["retention_days"]
        cutoff = time.strftime("%Y-%m-%d", time.localtime(time.time() - keep * 86400))
        days = sorted(d for d in os.listdir(RECORDINGS_DIR) if re.fullmatch(r"\d{4}-\d{2}-\d{2}", d))
        for day in days:
            usage = shutil.disk_usage(RECORDINGS_DIR)
            if day >= cutoff and usage.free / usage.total > 0.05:
                break
            if day == time.strftime("%Y-%m-%d"):
                break
            shutil.rmtree(os.path.join(RECORDINGS_DIR, day), ignore_errors=True)
            log.info("Deleted recordings from %s", day)

    async def retry_uploads(self):
        for day in sorted(os.listdir(RECORDINGS_DIR))[-3:]:
            folder = os.path.join(RECORDINGS_DIR, day)
            for name in sorted(os.listdir(folder)):
                base = os.path.join(folder, name[:-5])
                if name.endswith(".json") and not os.path.exists(base + ".wav"):
                    meta = load_json(base + ".json", None)
                    if meta and meta.get("uploaded") != "full":
                        await self.upload(base, meta, with_audio=True)

    def save_meta(self, wav_path, meta):
        with open(wav_path[:-4] + ".json", "w") as fh:
            json.dump(meta, fh)

    def note_segment(self, meta, text):
        today = time.strftime("%Y-%m-%d")
        if self.stats["day"] != today:
            self.stats.update(day=today, segments_today=0)
        self.stats["segments_today"] += 1
        self.stats["last_segment_at"] = meta["started_at"]
        self.device.status["last_transcript"] = text
        log.info("Heard (%.1fs): %s", meta["duration_ms"] / 1000, text)

    async def upload(self, base, meta, with_audio):
        if not self.device.recording_settings()["enabled"]:
            return
        body = {k: meta[k] for k in ("segment_id", "started_at", "duration_ms", "live_text", "text", "text_model")}
        if with_audio and self.device.recording_settings()["upload_audio"] and os.path.exists(base + ".ogg"):
            with open(base + ".ogg", "rb") as fh:
                body["audio"] = base64.b64encode(fh.read()).decode()
        try:
            await asyncio.to_thread(self.device.http, "POST", "/api/remote-richbots/device/recordings", body, self.device.headers())
        except (urllib.error.URLError, OSError, ValueError) as e:
            log.info("Upload of %s waits: %s", meta["segment_id"], e)
            return
        meta["uploaded"] = "full" if with_audio else "live"
        with open(base + ".json", "w") as fh:
            json.dump(meta, fh)

    def snapshot(self):
        return {"on": self.enabled, "in_speech": self.segment is not None, "level": self.level, **self.stats}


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
