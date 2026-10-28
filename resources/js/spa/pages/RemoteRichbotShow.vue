<script setup>
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import { api } from '../api/client';
import { asList, filterRows, relativeTime, snippet, statusTone } from '../format';
import LoadingState from '../components/LoadingState.vue';
import RemoteRichbotRecordings from '../components/RemoteRichbotRecordings.vue';
import { useEasyModeStore } from '../stores/easyMode';
import { createPcmPlayer } from '../remoteRichbotMedia';

const route = useRoute();
const easy = useEasyModeStore();

const row = ref(null);
const error = ref('');
const loading = ref(true);
const notice = ref('');
const wsOn = ref(false);
const lastPong = ref('');
const lastTranscript = ref('');
const lastCamera = ref('');
const lastScreen = ref('');
const listening = ref(false);
const looking = ref(false);
const watching = ref(false);
const speakText = ref('');
const assistants = ref([]);
const assistantId = ref('');
const tools = ref([]);
const clips = ref([]);
const clipQ = ref('');
const triggers = ref([]);
const keywordListen = ref(false);
const keywordForm = reactive({
    prompt: '',
    match_mode: 'contains_word',
    target_type: 'tool',
    action: '',
    details: '',
});
const savingKeyword = ref(false);
const matchModeLabels = {
    contains_word: 'In statement',
    starts_with: 'Starts with',
    exact: 'Exact',
    contains: 'Anywhere',
};

let ws = null;
let pingTimer = 0;
let reconnectTimer = 0;
let closedOnPurpose = false;
const pcmPlayer = createPcmPlayer();

const events = computed(() => row.value?.events || []);
const commands = computed(() => row.value?.commands || []);
const shownClips = computed(() => filterRows(clips.value, clipQ.value, ['name', 'description', 'type']));
const keywordHits = computed(() => {
    const map = {};
    for (const item of events.value) {
        if ((item.event_type || item.type) !== 'keyword_hit') {
            continue;
        }
        const details = item.details || {};
        const key = details.trigger_id || details.keyword;
        if (key && !map[key]) {
            map[key] = item;
        }
    }
    return map;
});

function jpegSrc(b64) {
    if (!b64) {
        return '';
    }
    return b64.startsWith('data:') ? b64 : `data:image/jpeg;base64,${b64}`;
}

async function load() {
    const data = await api.get(`/remote-richbots/${route.params.id}`);
    row.value = data;
    assistantId.value = data.assistant_id ? String(data.assistant_id) : '';
    keywordListen.value = Boolean(data.settings?.keyword_listen);
    easy.setTitle(data.name || '');
    loadCatalogs(data.id).catch((e) => {
        error.value = e.message;
    });
}

async function loadCatalogs(deviceId) {
    const [asst, toolList, audio, trig] = await Promise.all([
        api.get('/me/assistants?picker=1').catch(() => ({ assistants: [] })),
        api.get('/me/tools').catch(() => []),
        api.get('/audio-files').catch(() => []),
        api.get(`/remote-richbot/${deviceId}/triggers`).catch(() => []),
    ]);
    assistants.value = asList(asst, ['assistants']);
    tools.value = asList(toolList);
    if (! tools.value.length) {
        const all = await api.get('/tools').catch(() => []);
        tools.value = asList(all);
    }
    clips.value = asList(audio, ['data']);
    triggers.value = (Array.isArray(trig) ? trig : []).filter((t) => t.type === 'audio_keyword');
}

function connectWs() {
    if (!row.value?.remote_richbot_id) {
        return;
    }
    const base = (window.appConfig?.wsUrlAlt || '').replace(/\/$/, '');
    if (!base) {
        return;
    }
    const token = api.getToken();
    const id = row.value.remote_richbot_id;
    ws = new WebSocket(`${base}/remote-richbot-manager/${encodeURIComponent(id)}?token=${encodeURIComponent(token)}`);
    ws.onopen = () => {
        wsOn.value = true;
        ws.send(JSON.stringify({
            type: 'device_register',
            device_id: id,
            capabilities: ['command', 'monitor'],
        }));
        ws.send(JSON.stringify({ type: 'ping' }));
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
        wsOn.value = false;
        if (!closedOnPurpose) {
            reconnectTimer = window.setTimeout(connectWs, 2500);
        }
    };
}

function onMessage(data) {
    const type = data.type;
    if (type === 'pong') {
        lastPong.value = new Date().toISOString();
        return;
    }
    if (type === 'transcript_complete') {
        lastTranscript.value = data.transcript || '';
        return;
    }
    if (type === 'device_media') {
        if (data.media_type === 'audio' && data.data && listening.value) {
            pcmPlayer.play(data.data, data.sample_rate || 24000);
        }
        if (data.media_type === 'image' || data.media_type === 'jpg' || data.media_type === 'jpeg') {
            lastCamera.value = data.data || '';
        }
        if (data.media_type === 'screen') {
            lastScreen.value = data.data || '';
        }
        return;
    }
    if (type === 'device_command_response') {
        notice.value = data.ok === false ? (data.error || 'Command failed') : `Device: ${data.command || 'ok'}`;
    }
}

function sendDeviceCommand(command, parameters = {}) {
    const payload = {
        type: 'device_command',
        device_id: row.value.remote_richbot_id,
        command,
        parameters,
    };
    if (ws && ws.readyState === WebSocket.OPEN) {
        ws.send(JSON.stringify(payload));
        return true;
    }
    api.post(`/remote-richbots/${row.value.id}/command`, { command, parameters }).catch((e) => {
        error.value = e.message;
    });
    notice.value = 'Queued until the kiosk is online.';
    return false;
}

async function toggleListen() {
    listening.value = !listening.value;
    sendDeviceCommand(listening.value ? 'start_audio' : 'stop_audio');
    if (!listening.value) {
        pcmPlayer.reset();
    }
}
async function toggleLook() {
    looking.value = !looking.value;
    sendDeviceCommand(looking.value ? 'start_video' : 'stop_video');
    if (looking.value) {
        window.setTimeout(() => {
            if (looking.value && !lastCamera.value) {
                sendDeviceCommand('capture_image', { media_type: 'image' });
            }
        }, 2000);
    }
}
async function toggleWatch() {
    watching.value = !watching.value;
    sendDeviceCommand(watching.value ? 'start_screen' : 'stop_screen');
    if (watching.value) {
        window.setTimeout(() => {
            if (watching.value && !lastScreen.value) {
                sendDeviceCommand('capture_image', { media_type: 'screen' });
            }
        }, 2000);
    }
}

function captureStill() {
    sendDeviceCommand('capture_image');
}

function speak() {
    if (!speakText.value.trim()) {
        return;
    }
    sendDeviceCommand('speak_text', { text: speakText.value.trim() });
}

async function attachAssistant() {
    try {
        const updated = await api.post(`/remote-richbots/${row.value.id}/attach`, {
            assistant_id: assistantId.value ? Number(assistantId.value) : null,
        });
        row.value = updated;
        if (ws && ws.readyState === WebSocket.OPEN) {
            ws.send(JSON.stringify({
                type: 'attach_assistant',
                device_id: row.value.remote_richbot_id,
                assistant_id: assistantId.value ? Number(assistantId.value) : null,
                replace: true,
            }));
        }
        notice.value = assistantId.value ? 'Assistant attached.' : 'Assistant detached.';
    } catch (e) {
        error.value = e.message;
    }
}

function playClip(clip) {
    sendDeviceCommand('play_url', { url: `/api/audio-files/${clip.id}/serve` });
}

async function saveKeywordListen() {
    try {
        row.value = await api.patch(`/remote-richbots/${row.value.id}/settings`, {
            keyword_listen: keywordListen.value,
        });
    } catch (e) {
        error.value = e.message;
    }
}

function toolName(tool) {
    return tool.executor_method || tool.name;
}

async function addKeyword() {
    const action = keywordForm.target_type === 'assistant'
        ? (keywordForm.action || 'attached')
        : keywordForm.action;
    if (!keywordForm.prompt || !action) {
        return;
    }
    savingKeyword.value = true;
    try {
        const created = await api.post(`/remote-richbot/${row.value.id}/triggers`, {
            type: 'audio_keyword',
            prompt: keywordForm.prompt,
            match_mode: keywordForm.match_mode,
            target_type: keywordForm.target_type,
            action,
            details: keywordForm.details || null,
        });
        triggers.value = [...triggers.value, created];
        keywordForm.prompt = '';
        keywordForm.action = '';
        keywordForm.details = '';
        keywordForm.match_mode = 'contains_word';
        keywordForm.target_type = 'tool';
    } catch (e) {
        error.value = e.message;
    } finally {
        savingKeyword.value = false;
    }
}

function thenLabel(item) {
    if ((item.target_type || 'tool') === 'assistant') {
        if (!item.action || item.action === 'attached') {
            return 'Attached assistant';
        }
        const found = assistants.value.find((a) => String(a.id) === String(item.action));
        return found ? `Assistant: ${found.name}` : `Assistant #${item.action}`;
    }
    return item.action;
}

async function removeKeyword(trigger) {
    try {
        await api.del(`/remote-richbot/${row.value.id}/triggers/${trigger.id}`);
        triggers.value = triggers.value.filter((t) => t.id !== trigger.id);
    } catch (e) {
        error.value = e.message;
    }
}

function lastHitFor(trigger) {
    return keywordHits.value[trigger.id] || keywordHits.value[trigger.prompt];
}

onMounted(async () => {
    try {
        await load();
        connectWs();
        pingTimer = window.setInterval(() => {
            if (ws && ws.readyState === WebSocket.OPEN) {
                ws.send(JSON.stringify({ type: 'ping' }));
            }
        }, 30000);
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        loading.value = false;
    }
});

watch(() => easy.revision, () => {
    if (route.params.id) {
        load().catch((e) => { error.value = e.data?.message || e.message; });
    }
});
watch(() => String(route.params.id || ''), async () => {
    if (route.params.id) {
        closedOnPurpose = true;
        ws?.close();
        closedOnPurpose = false;
        try {
            await load();
            connectWs();
        } catch (e) {
            error.value = e.data?.message || e.message;
        }
    }
});

onUnmounted(() => {
    closedOnPurpose = true;
    window.clearInterval(pingTimer);
    window.clearTimeout(reconnectTimer);
    ws?.close();
});
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/remote-richbots">Remote Richbots</RouterLink>
            <h1>{{ row?.name || 'Remote Richbot' }}</h1>
            <p class="rb-muted">{{ row?.location || 'Operator console for the kiosk or hardware device.' }}</p>
        </div>
        <div class="rb-row-actions">
            <span class="rb-pill" :class="wsOn ? 'ok' : ''">{{ wsOn ? 'Live' : 'Waiting' }}</span>
        </div>
    </div>
    <p v-if="notice" class="rb-muted">{{ notice }}</p>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading device…" />
    <template v-if="row && !loading">
        <div class="rb-stats">
            <div class="rb-stat">
                <span class="rb-muted">Status</span>
                <strong><span class="rb-pill" :class="statusTone(row.status)">{{ row.status || 'unknown' }}</span></strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Last seen</span>
                <strong>{{ relativeTime(row.last_seen) }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">WS pong</span>
                <strong>{{ lastPong ? relativeTime(lastPong) : '—' }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Assistant</span>
                <strong>{{ row.assistant?.name || 'None' }}</strong>
            </div>
        </div>
        <section class="rb-card">
            <div class="rb-card-head"><h2>Listen / Look / Watch</h2></div>
            <div class="rb-row-actions">
                <button class="rb-btn" type="button" :class="{ ghost: !listening }" @click="toggleListen">{{ listening ? 'Stop listen' : 'Listen' }}</button>
                <button class="rb-btn" type="button" :class="{ ghost: !looking }" @click="toggleLook">{{ looking ? 'Stop look' : 'Look' }}</button>
                <button class="rb-btn" type="button" :class="{ ghost: !watching }" @click="toggleWatch">{{ watching ? 'Stop watch' : 'Watch' }}</button>
                <button class="rb-btn ghost" type="button" @click="captureStill">Capture still</button>
            </div>
            <div class="rb-grid" style="margin-top:1rem">
                <div>
                    <h3>Camera</h3>
                    <img v-if="lastCamera" class="rb-preview" :src="jpegSrc(lastCamera)" alt="Camera">
                    <p v-else class="rb-empty">No camera frame yet.</p>
                </div>
                <div>
                    <h3>Screen</h3>
                    <img v-if="lastScreen" class="rb-preview" :src="jpegSrc(lastScreen)" alt="Screen">
                    <p v-else class="rb-empty">No screen frame yet.</p>
                </div>
            </div>
            <p style="margin-top:0.75rem"><strong>Transcript</strong> {{ lastTranscript || 'No live transcript yet.' }}</p>
        </section>
        <div class="rb-grid" style="margin-top:1rem">
            <section class="rb-card">
                <div class="rb-card-head"><h2>Speak</h2></div>
                <form class="rb-form-compact" @submit.prevent="speak">
                    <input v-model="speakText" class="rb-input" placeholder="Text for the kiosk speaker">
                    <button class="rb-btn" type="submit">Speak</button>
                </form>
                <div class="rb-field-row" style="margin-top:0.75rem">
                    <select v-model="assistantId" class="rb-select">
                        <option value="">No assistant</option>
                        <option v-for="item in assistants" :key="item.id" :value="String(item.id)">{{ item.name }}</option>
                    </select>
                    <button class="rb-btn" type="button" @click="attachAssistant">Attach</button>
                </div>
                <div class="rb-row-actions" style="margin-top:0.75rem">
                    <button class="rb-btn ghost" type="button" @click="sendDeviceCommand('start_audio')">Start audio</button>
                    <button class="rb-btn ghost" type="button" @click="sendDeviceCommand('stop_audio')">Stop audio</button>
                    <button class="rb-btn ghost" type="button" @click="sendDeviceCommand('start_video')">Start video</button>
                    <button class="rb-btn ghost" type="button" @click="sendDeviceCommand('stop_video')">Stop video</button>
                    <button class="rb-btn ghost" type="button" @click="sendDeviceCommand('start_screen')">Start screen</button>
                    <button class="rb-btn ghost" type="button" @click="sendDeviceCommand('stop_screen')">Stop screen</button>
                </div>
            </section>
            <section class="rb-card">
                <div class="rb-card-head"><h2>Play from library</h2></div>
                <input v-model="clipQ" class="rb-search" placeholder="Search clips…">
                <table class="rb-table">
                    <tbody>
                        <tr v-for="clip in shownClips.slice(0, 12)" :key="clip.id">
                            <td>{{ clip.name }}</td>
                            <td class="rb-row-actions">
                                <button class="rb-btn sm" type="button" @click="playClip(clip)">Play on device</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <p v-if="!shownClips.length" class="rb-empty">No audio files yet.</p>
            </section>
        </div>
        <section class="rb-card" style="margin-top:1rem">
            <div class="rb-card-head">
                <h2>Words → tools or assistant</h2>
                <label class="rb-check">
                    <input type="checkbox" v-model="keywordListen" @change="saveKeywordListen"> Keyword listen
                </label>
            </div>
            <form class="rb-form-compact" @submit.prevent="addKeyword">
                <div class="rb-field-row">
                    <input v-model="keywordForm.prompt" class="rb-input" placeholder="Word or phrase" required>
                    <select v-model="keywordForm.match_mode" class="rb-select">
                        <option value="contains_word">In statement (whole word)</option>
                        <option value="starts_with">Starts with</option>
                        <option value="exact">Exact phrase</option>
                        <option value="contains">Anywhere</option>
                    </select>
                    <select v-model="keywordForm.target_type" class="rb-select" @change="keywordForm.action = keywordForm.target_type === 'assistant' ? 'attached' : ''">
                        <option value="tool">Then: tool</option>
                        <option value="assistant">Then: assistant</option>
                    </select>
                </div>
                <div class="rb-field-row">
                    <select v-if="keywordForm.target_type === 'tool'" v-model="keywordForm.action" class="rb-select" required>
                        <option value="" disabled>Tool</option>
                        <option v-for="tool in tools" :key="tool.id" :value="toolName(tool)">{{ tool.name }}</option>
                    </select>
                    <select v-else v-model="keywordForm.action" class="rb-select">
                        <option value="attached">Attached assistant</option>
                        <option v-for="item in assistants" :key="item.id" :value="String(item.id)">{{ item.name }}</option>
                    </select>
                    <input v-model="keywordForm.details" class="rb-input" placeholder="Note (optional)">
                    <button class="rb-btn" type="submit" :disabled="savingKeyword">Add</button>
                </div>
            </form>
            <table class="rb-table">
                <thead><tr><th>Word</th><th>Match</th><th>Then</th><th>Last hit</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="item in triggers" :key="item.id">
                        <td>{{ item.prompt }}</td>
                        <td>{{ matchModeLabels[item.match_mode] || matchModeLabels.contains_word }}</td>
                        <td>{{ thenLabel(item) }}<div v-if="item.details" class="rb-muted">{{ item.details }}</div></td>
                        <td class="rb-nowrap">{{ lastHitFor(item) ? relativeTime(lastHitFor(item).created_at) : '—' }}</td>
                        <td class="rb-row-actions">
                            <button class="rb-btn sm ghost" type="button" @click="removeKeyword(item)">Delete</button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!triggers.length" class="rb-empty">No keyword rules yet. First matching row wins.</p>
        </section>
        <!-- Headless devices (paired with a code) record and transcribe on their own. -->
        <RemoteRichbotRecordings v-if="row.claimed_at" :device="row" @updated="row = { ...row, settings: $event.settings }" />
        <section class="rb-card" style="margin-top:1rem">
            <div class="rb-card-head"><h2>Recent commands</h2></div>
            <table class="rb-table">
                <thead><tr><th>Command</th><th>Status</th><th>When</th></tr></thead>
                <tbody>
                    <tr v-for="item in commands.slice(0, 12)" :key="item.id">
                        <td>{{ item.command }}</td>
                        <td><span class="rb-pill">{{ item.status || 'queued' }}</span></td>
                        <td class="rb-nowrap">{{ relativeTime(item.created_at) }}</td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!commands.length" class="rb-empty">No commands yet.</p>
        </section>
        <section v-if="events.length" class="rb-card" style="margin-top:1rem">
            <div class="rb-card-head"><h2>Events</h2></div>
            <table class="rb-table">
                <thead><tr><th>Event</th><th>When</th></tr></thead>
                <tbody>
                    <tr v-for="item in events.slice(0, 12)" :key="item.id">
                        <td>{{ snippet(item.event_type || item.type || item.details, 80) }}</td>
                        <td class="rb-nowrap">{{ relativeTime(item.created_at) }}</td>
                    </tr>
                </tbody>
            </table>
        </section>
    </template>
</template>
