<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import { api } from '../api/client';
import { asList, relativeTime } from '../format';
import {
    createPcmPlayer,
    grabJpeg,
    playAudioBase64,
    playAudioUrl,
    speakText,
    startJpegLoop,
    startMicPcm,
    stopMedia,
} from '../remoteRichbotMedia';

const DEVICE_KEY = 'rb_remote_device_id';

const deviceUuid = ref('');
const device = ref(null);
const connected = ref(false);
const lastPong = ref('');
const lastCommand = ref('');
const lastTranscript = ref('');
const error = ref('');
const notice = ref('');
const assistants = ref([]);
const assistantId = ref('');
const keywordListen = ref(false);
const micOn = ref(false);
const cameraOn = ref(false);
const screenOn = ref(false);
const speakerOn = ref(true);

const cameraEl = ref(null);
const screenEl = ref(null);

let ws = null;
let pingTimer = 0;
let pollTimer = 0;
let reconnectTimer = 0;
let micHandle = null;
let cameraStream = null;
let screenStream = null;
let stopCameraJpeg = null;
let stopScreenJpeg = null;
let pcmPlayer = createPcmPlayer();
let closedOnPurpose = false;

function mintDeviceId() {
    const existing = localStorage.getItem(DEVICE_KEY);
    if (existing) {
        return existing;
    }
    const id = crypto.randomUUID ? crypto.randomUUID() : `kiosk-${Date.now()}-${Math.random().toString(16).slice(2)}`;
    localStorage.setItem(DEVICE_KEY, id);
    return id;
}

function wsSend(payload) {
    if (ws && ws.readyState === WebSocket.OPEN) {
        ws.send(JSON.stringify(payload));
    }
}

function reply(data, extra = {}) {
    wsSend({
        type: 'device_command_response',
        command: data.command,
        source_fd: data.source_fd,
        ok: true,
        ...extra,
    });
}

async function register() {
    const data = await api.post('/remote-richbots/register', {
        remote_richbot_id: deviceUuid.value,
        name: 'Browser kiosk',
        location: window.location.hostname,
    });
    device.value = data.device || data;
    if (device.value?.remote_richbot_id && device.value.remote_richbot_id !== deviceUuid.value) {
        deviceUuid.value = device.value.remote_richbot_id;
        localStorage.setItem(DEVICE_KEY, deviceUuid.value);
    }
    assistantId.value = device.value?.assistant_id ? String(device.value.assistant_id) : '';
    keywordListen.value = Boolean(device.value?.settings?.keyword_listen);
}

function connectWs() {
    const base = (window.appConfig?.wsUrlAlt || '').replace(/\/$/, '');
    if (!base) {
        error.value = 'WebSocket URL is not configured.';
        return;
    }
    const token = api.getToken();
    ws = new WebSocket(`${base}/remote-richbot/${encodeURIComponent(deviceUuid.value)}?token=${encodeURIComponent(token)}`);
    ws.onopen = () => {
        connected.value = true;
        error.value = '';
        wsSend({
            type: 'device_register',
            device_id: deviceUuid.value,
            capabilities: { audio: true, video: true, screen: true, text: true, speaker: true },
        });
        if (assistantId.value) {
            wsSend({ type: 'attach_assistant', assistant_id: Number(assistantId.value), device_id: deviceUuid.value });
        }
        wsSend({ type: 'ping' });
    };
    ws.onmessage = (event) => {
        let data;
        try {
            data = JSON.parse(event.data);
        } catch {
            return;
        }
        onMessage(data);
    };
    ws.onclose = () => {
        connected.value = false;
        if (!closedOnPurpose) {
            reconnectTimer = window.setTimeout(connectWs, 2500);
        }
    };
    ws.onerror = () => {
        error.value = 'WebSocket error.';
    };
}

async function onMessage(data) {
    const type = data.type || data.event;
    if (type === 'pong') {
        lastPong.value = new Date().toISOString();
        return;
    }
    if (type === 'transcript_complete' || type === 'transcript') {
        lastTranscript.value = data.transcript || data.text || lastTranscript.value;
        return;
    }
    if (type === 'response.audio.delta' || type === 'response.output_audio.delta') {
        if (speakerOn.value && data.delta) {
            pcmPlayer.play(data.delta, data.sample_rate || 24000);
        }
        return;
    }
    if (type === 'device_command') {
        lastCommand.value = data.command || '';
        await honorCommand(data);
    }
}

async function honorCommand(data) {
    const command = data.command || data.action;
    const params = data.parameters || data;
    try {
        if (command === 'start_audio') {
            await setMic(true);
        } else if (command === 'stop_audio') {
            await setMic(false);
        } else if (command === 'start_video') {
            await setCamera(true);
        } else if (command === 'stop_video') {
            await setCamera(false);
        } else if (command === 'start_screen') {
            await setScreen(true);
        } else if (command === 'stop_screen') {
            await setScreen(false);
        } else if (command === 'capture_image') {
            sendStill(params.media_type === 'screen' ? 'screen' : 'image');
        } else if (command === 'speak_text') {
            const text = params.text || params.speak_text || data.text;
            if (text && speakerOn.value) {
                await speakText(text, api.getToken());
            }
        } else if (command === 'play_url') {
            const url = params.url || params.play_url || data.url;
            if (url && speakerOn.value) {
                playAudioUrl(url);
            }
        } else if (command === 'play_audio') {
            const b64 = params.data || params.audio || data.data;
            if (b64 && speakerOn.value) {
                await playAudioBase64(b64, params.mime || 'audio/mpeg');
            }
        } else if (command === 'attach_assistant' || command === 'detach_assistant') {
            assistantId.value = command === 'detach_assistant' ? '' : String(params.assistant_id || data.assistant_id || '');
            wsSend({
                type: 'attach_assistant',
                assistant_id: assistantId.value ? Number(assistantId.value) : null,
                device_id: deviceUuid.value,
                replace: true,
            });
        }
        reply(data);
    } catch (e) {
        wsSend({
            type: 'device_command_response',
            command,
            source_fd: data.source_fd,
            ok: false,
            error: e.message,
        });
        error.value = e.message;
    }
}

function sendStill(kind) {
    const video = kind === 'screen' ? screenEl.value : cameraEl.value;
    const jpeg = grabJpeg(video);
    if (!jpeg) {
        return;
    }
    wsSend({
        type: 'device_media',
        media_type: kind === 'screen' ? 'screen' : 'image',
        format: 'jpg',
        data: jpeg,
    });
}

async function setMic(on) {
    if (!on) {
        micHandle?.stop();
        micHandle = null;
        micOn.value = false;
        return;
    }
    if (micHandle) {
        micOn.value = true;
        return;
    }
    micHandle = await startMicPcm((chunk) => {
        wsSend({ type: 'input_audio_buffer.append', audio: chunk });
    });
    micOn.value = true;
}

async function setCamera(on) {
    if (!on) {
        stopCameraJpeg?.();
        stopCameraJpeg = null;
        stopMedia(cameraStream);
        cameraStream = null;
        if (cameraEl.value) {
            cameraEl.value.srcObject = null;
        }
        cameraOn.value = false;
        return;
    }
    cameraStream = await navigator.mediaDevices.getUserMedia({ video: { width: 640, facingMode: 'user' }, audio: false });
    if (cameraEl.value) {
        cameraEl.value.srcObject = cameraStream;
        await cameraEl.value.play().catch(() => {});
    }
    stopCameraJpeg = startJpegLoop(cameraEl.value, (jpeg) => {
        wsSend({ type: 'device_media', media_type: 'image', format: 'jpg', data: jpeg });
    }, 1);
    cameraOn.value = true;
}

async function setScreen(on) {
    if (!on) {
        stopScreenJpeg?.();
        stopScreenJpeg = null;
        stopMedia(screenStream);
        screenStream = null;
        if (screenEl.value) {
            screenEl.value.srcObject = null;
        }
        screenOn.value = false;
        return;
    }
    screenStream = await navigator.mediaDevices.getDisplayMedia({ video: true, audio: false });
    screenStream.getVideoTracks()[0]?.addEventListener('ended', () => setScreen(false));
    if (screenEl.value) {
        screenEl.value.srcObject = screenStream;
        await screenEl.value.play().catch(() => {});
    }
    stopScreenJpeg = startJpegLoop(screenEl.value, (jpeg) => {
        wsSend({ type: 'device_media', media_type: 'screen', format: 'jpg', data: jpeg });
    }, 1);
    screenOn.value = true;
}

async function onMicToggle(event) {
    try {
        await setMic(event.target.checked);
    } catch (e) {
        error.value = e.message;
        micOn.value = false;
    }
}
async function onCameraToggle(event) {
    try {
        await setCamera(event.target.checked);
    } catch (e) {
        error.value = e.message;
        cameraOn.value = false;
    }
}
async function onScreenToggle(event) {
    try {
        await setScreen(event.target.checked);
    } catch (e) {
        error.value = e.message;
        screenOn.value = false;
    }
}

async function onKeywordToggle(event) {
    keywordListen.value = event.target.checked;
    if (!device.value?.id) {
        return;
    }
    try {
        const row = await api.patch(`/remote-richbots/${device.value.id}/settings`, {
            keyword_listen: keywordListen.value,
        });
        device.value = row;
    } catch (e) {
        error.value = e.message;
    }
}

async function attachPicked() {
    if (!device.value?.id) {
        return;
    }
    try {
        const row = await api.post(`/remote-richbots/${device.value.id}/attach`, {
            assistant_id: assistantId.value ? Number(assistantId.value) : null,
        });
        device.value = row;
        wsSend({
            type: 'attach_assistant',
            assistant_id: assistantId.value ? Number(assistantId.value) : null,
            device_id: deviceUuid.value,
            replace: true,
        });
        notice.value = assistantId.value ? 'Assistant attached.' : 'Assistant detached.';
    } catch (e) {
        error.value = e.message;
    }
}

async function pollQueued() {
    if (!deviceUuid.value) {
        return;
    }
    try {
        const data = await api.get(`/remote-richbots/${deviceUuid.value}/commands`);
        for (const cmd of data.commands || []) {
            lastCommand.value = cmd.command;
            await honorCommand({
                command: cmd.command,
                parameters: cmd.parameters || {},
            });
            try {
                await api.put(`/remote-richbot/command/${cmd.id}`, { status: 'completed' });
            } catch {
                /* ignore */
            }
        }
    } catch {
        /* ignore */
    }
}

const statusLabel = computed(() => (connected.value ? 'Connected' : 'Offline'));

onMounted(async () => {
    deviceUuid.value = mintDeviceId();
    try {
        await register();
        const catalog = await api.get('/me/assistants');
        assistants.value = asList(catalog, ['assistants']);
    } catch (e) {
        error.value = e.message;
    }
    connectWs();
    pingTimer = window.setInterval(() => wsSend({ type: 'ping' }), 30000);
    pollTimer = window.setInterval(pollQueued, 10000);
});

onUnmounted(() => {
    closedOnPurpose = true;
    window.clearInterval(pingTimer);
    window.clearInterval(pollTimer);
    window.clearTimeout(reconnectTimer);
    setMic(false);
    setCamera(false);
    setScreen(false);
    ws?.close();
});
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/remote-richbots">Remote Richbots</RouterLink>
            <h1>This browser is a Remote Richbot</h1>
            <p class="rb-muted">Mic, camera, screen, and speaker for this device. Keep this tab open while it is in use.</p>
        </div>
        <span class="rb-pill" :class="connected ? 'ok' : ''">{{ statusLabel }}</span>
    </div>
    <p v-if="notice" class="rb-muted">{{ notice }}</p>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <div class="rb-stats">
        <div class="rb-stat">
            <span class="rb-muted">Device</span>
            <strong class="rb-stat-name">{{ device?.name || 'Kiosk' }}</strong>
        </div>
        <div class="rb-stat">
            <span class="rb-muted">Id</span>
            <strong class="rb-clip">{{ deviceUuid }}</strong>
        </div>
        <div class="rb-stat">
            <span class="rb-muted">Last pong</span>
            <strong>{{ lastPong ? relativeTime(lastPong) : '—' }}</strong>
        </div>
        <div class="rb-stat">
            <span class="rb-muted">Last command</span>
            <strong>{{ lastCommand || '—' }}</strong>
        </div>
    </div>
    <div class="rb-inline-checks">
        <label class="rb-check"><input type="checkbox" :checked="micOn" @change="onMicToggle"> Mic</label>
        <label class="rb-check"><input type="checkbox" :checked="cameraOn" @change="onCameraToggle"> Camera</label>
        <label class="rb-check"><input type="checkbox" :checked="screenOn" @change="onScreenToggle"> Screen</label>
        <label class="rb-check"><input type="checkbox" v-model="speakerOn"> Speaker</label>
        <label class="rb-check"><input type="checkbox" :checked="keywordListen" @change="onKeywordToggle"> Keyword listen</label>
    </div>
    <div class="rb-field-row" style="margin-bottom:1rem">
        <select v-model="assistantId" class="rb-select">
            <option value="">No assistant</option>
            <option v-for="row in assistants" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
        </select>
        <button class="rb-btn" type="button" @click="attachPicked">Attach</button>
    </div>
    <p v-if="keywordListen && !assistantId" class="rb-muted">Keyword listen uses the attached assistant’s transcript.</p>
    <div class="rb-grid">
        <section class="rb-card">
            <div class="rb-card-head"><h2>Camera</h2></div>
            <video ref="cameraEl" class="rb-kiosk-video" autoplay muted playsinline></video>
        </section>
        <section class="rb-card">
            <div class="rb-card-head"><h2>Screen</h2></div>
            <video ref="screenEl" class="rb-kiosk-video" autoplay muted playsinline></video>
        </section>
    </div>
    <section class="rb-card" style="margin-top:1rem">
        <div class="rb-card-head"><h2>Last transcript</h2></div>
        <p>{{ lastTranscript || 'Waiting for speech…' }}</p>
    </section>
</template>
