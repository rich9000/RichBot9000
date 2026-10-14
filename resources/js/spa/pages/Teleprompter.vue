<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import { api } from '../api/client';
import { asList, renderMarkdown } from '../format';
import LoadingState from '../components/LoadingState.vue';
import { createMatcher } from '../teleprompterMatch';
import { startTeleprompterStt } from '../teleprompterStt';
import { teleprompterExamples } from '../teleprompterExamples';
import { openTeleprompterSocket } from '../teleprompterWs';
import { micErrorMessage } from '../micError';

const FONT_MIN = 22;
const FONT_MAX = 72;

const route = useRoute();
const loading = ref(false);
const error = ref('');
const script = ref('');
const scriptName = ref('');
const fileLabel = ref('');
const paste = ref('');
const documents = ref([]);
const documentId = ref('');
const fontSize = ref(40);
const mirrored = ref(false);
try {
    mirrored.value = localStorage.getItem('rb-prompter-reverse') === '1';
} catch {
    /* ignore */
}
const autoFollow = ref(true);
const listening = ref(false);
const starting = ref(false);
const heard = ref('');
const conversationId = ref('');
let listenStartedAt = 0;
let lastUsage = null;
const currentIndex = ref(0);
const showLoad = ref(true);
const showConfig = ref(false);
const capturing = ref('');
const remoteOn = ref(false);
const remoteBusy = ref(false);
const remoteCode = ref('');
const remoteStatus = ref('disconnected');
const remoteCount = ref(0);
const copied = ref(false);
let remoteSocket = null;

const KEYS_STORE = 'rb-prompter-keys';
const DEFAULT_KEYS = {
    next: ['ArrowDown', 'Space', 'PageDown'],
    back: ['ArrowUp', 'PageUp'],
};
const keys = ref(loadKeys());

function loadKeys() {
    try {
        const raw = JSON.parse(localStorage.getItem(KEYS_STORE) || 'null');
        if (raw && Array.isArray(raw.next) && Array.isArray(raw.back)) {
            return {
                next: raw.next.map(normalizeBinding).filter(Boolean),
                back: raw.back.map(normalizeBinding).filter(Boolean),
            };
        }
    } catch {
        /* ignore */
    }
    return { next: [...DEFAULT_KEYS.next], back: [...DEFAULT_KEYS.back] };
}

function persistKeys() {
    try {
        localStorage.setItem(KEYS_STORE, JSON.stringify(keys.value));
    } catch {
        /* ignore */
    }
}

function normalizeBinding(value) {
    const name = String(value || '').trim();
    if (!name || name === 'Unidentified') {
        return '';
    }
    if (name === ' ') {
        return 'Space';
    }
    return name;
}

function keyLabel(value) {
    const name = normalizeBinding(value);
    if (name === ' ') {
        return 'Space';
    }
    return name || 'Key';
}

function bindingFromEvent(event) {
    if (!event || event.repeat) {
        return '';
    }
    const key = String(event.key || '');
    if (['Control', 'Shift', 'Alt', 'Meta', 'Dead'].includes(key)) {
        return '';
    }
    const parts = [];
    if (event.ctrlKey) {
        parts.push('Ctrl');
    }
    if (event.altKey) {
        parts.push('Alt');
    }
    if (event.metaKey) {
        parts.push('Meta');
    }
    if (event.shiftKey && key.length === 1) {
        parts.push('Shift');
    }
    parts.push(key === ' ' ? 'Space' : key);
    return parts.join('+');
}

function assignKey(action, binding) {
    const name = normalizeBinding(binding);
    if (!name || (action !== 'next' && action !== 'back')) {
        return;
    }
    const other = action === 'next' ? 'back' : 'next';
    keys.value[other] = keys.value[other].filter((item) => item !== name);
    if (!keys.value[action].includes(name)) {
        keys.value[action] = [...keys.value[action], name];
    }
    persistKeys();
}

function removeKey(action, binding) {
    keys.value[action] = keys.value[action].filter((item) => item !== binding);
    persistKeys();
}

function resetKeys() {
    keys.value = { next: [...DEFAULT_KEYS.next], back: [...DEFAULT_KEYS.back] };
    persistKeys();
    capturing.value = '';
}

function startCapture(action) {
    capturing.value = action;
}

function bindingMatches(event, list) {
    const name = bindingFromEvent(event);
    return Boolean(name && list.includes(name));
}

const matcher = createMatcher('');
const paragraphs = ref([]);
let stt = null;
let stageObserver = null;
let scrollRaf = 0;
let scrollTarget = null;

function followPrompt() {
    const text = String(script.value || '').trim();
    if (text.length <= 800) {
        return text;
    }
    return `${text.slice(0, 360)}\n…\n${text.slice(-360)}`;
}
const hasScript = computed(() => paragraphs.value.length > 0);
function displayCopy(raw) {
    return renderMarkdown(String(raw || '').replace(/^#{1,6}\s+/gm, ''));
}
const currentId = computed(() => paragraphs.value[currentIndex.value]?.id ?? 0);

function applyIndex(next, behavior) {
    currentIndex.value = next;
    scrollCurrent(behavior);
    sendRemoteState();
}

const remotePath = '/app/teleprompter/remote';
const remoteLink = computed(() => {
    if (!remoteCode.value) {
        return `${window.location.origin}${remotePath}`;
    }
    return `${window.location.origin}${remotePath}?code=${encodeURIComponent(remoteCode.value)}`;
});
const remoteStatusLabel = computed(() => {
    if (remoteStatus.value === 'connected') {
        if (remoteCount.value === 1) {
            return '1 remote connected';
        }
        if (remoteCount.value > 1) {
            return `${remoteCount.value} remotes connected`;
        }
        return 'Waiting for a remote';
    }
    if (remoteStatus.value === 'connecting') {
        return 'Connecting…';
    }
    return 'Remote disconnected';
});

function countControls(members) {
    return (members || []).filter((row) => String(row?.type || '').replace(/\0/g, '').trim() === 'teleprompter_control').length;
}

function sendRemoteState() {
    if (!remoteOn.value || !remoteSocket?.isOpen()) {
        return;
    }
    remoteSocket.send({
        type: 'teleprompter_state',
        index: currentIndex.value,
        total: paragraphs.value.length,
        name: scriptName.value || 'Teleprompter',
        listening: listening.value,
        starting: starting.value,
        auto_follow: autoFollow.value,
        has_script: hasScript.value,
        error: error.value || '',
    });
}

function onRemoteMessage(data) {
    const type = data?.type || data?.event;
    if (type === 'joined') {
        remoteCount.value = countControls(data.members);
        sendRemoteState();
        return;
    }
    if (type === 'user_joined' && String(data.member_type || '').replace(/\0/g, '').trim() === 'teleprompter_control') {
        remoteCount.value += 1;
        sendRemoteState();
        return;
    }
    if (type === 'user_left' && String(data.member_type || '').replace(/\0/g, '').trim() === 'teleprompter_control') {
        remoteCount.value = Math.max(0, remoteCount.value - 1);
        return;
    }
    if (type === 'teleprompter_control') {
        if (data.action === 'next') {
            nextPara();
            return;
        }
        if (data.action === 'back') {
            backPara();
            return;
        }
        if (data.action === 'listen') {
            toggleListen();
            return;
        }
        if (data.action === 'auto_follow') {
            autoFollow.value = typeof data.on === 'boolean' ? Boolean(data.on) : !autoFollow.value;
            sendRemoteState();
            return;
        }
        if (data.action === 'sync') {
            sendRemoteState();
        }
    }
}

function stopRemoteSocket() {
    try {
        remoteSocket?.close();
    } catch {
        /* ignore */
    }
    remoteSocket = null;
    remoteStatus.value = 'disconnected';
    remoteCount.value = 0;
}

async function startRemote(refresh = false) {
    remoteBusy.value = true;
    error.value = '';
    try {
        const data = await api.post('/teleprompter/room', {
            refresh: Boolean(refresh),
            name: scriptName.value || 'Teleprompter',
            replace_code: refresh ? (remoteCode.value || null) : null,
        });
        remoteCode.value = data.code || '';
        stopRemoteSocket();
        remoteSocket = openTeleprompterSocket({
            ticket: data.ticket,
            onMessage: onRemoteMessage,
            onStatus(status) {
                remoteStatus.value = status;
                if (status === 'connected') {
                    sendRemoteState();
                }
            },
            shouldReconnect: () => remoteOn.value,
        });
    } catch (e) {
        error.value = e.data?.message || e.message || 'Could not start remote control.';
        remoteOn.value = false;
        stopRemoteSocket();
        remoteCode.value = '';
    } finally {
        remoteBusy.value = false;
    }
}

async function unlockMic() {
    if (!navigator.mediaDevices?.getUserMedia) {
        return;
    }
    const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
    stream.getTracks().forEach((track) => track.stop());
}

async function toggleRemote() {
    if (remoteBusy.value) {
        return;
    }
    if (remoteOn.value) {
        remoteOn.value = false;
        stopRemoteSocket();
        return;
    }
    remoteOn.value = true;
    try {
        await unlockMic();
    } catch (e) {
        error.value = micErrorMessage(e) || 'Allow the microphone on this computer so the remote can use Listen.';
    }
    await startRemote(false);
}

async function refreshRemoteCode() {
    if (!remoteOn.value || remoteBusy.value) {
        return;
    }
    await startRemote(true);
}

async function copyRemoteLink() {
    try {
        await navigator.clipboard.writeText(remoteLink.value);
        copied.value = true;
        window.setTimeout(() => {
            copied.value = false;
        }, 1600);
    } catch {
        error.value = 'Could not copy that link.';
    }
}

function loadText(text, name = '') {
    stopListening();
    script.value = String(text || '');
    scriptName.value = name;
    matcher.reload(script.value);
    paragraphs.value = matcher.paragraphs;
    applyIndex(0, 'auto');
    showLoad.value = !paragraphs.value.length;
    heard.value = '';
    error.value = '';
}

function sizePads() {
    const stage = document.querySelector('.rb-prompter-stage');
    if (!stage) {
        return;
    }
    const height = `${Math.max(0, Math.round(stage.clientHeight / 2))}px`;
    stage.querySelectorAll('.rb-prompter-pad').forEach((pad) => {
        pad.style.height = height;
    });
}

function observeStage() {
    const stage = document.querySelector('.rb-prompter-stage');
    if (!stage) {
        return;
    }
    if (!stageObserver) {
    stageObserver = new ResizeObserver(() => {
            sizePads();
            scrollCurrent('auto');
        });
    }
    stageObserver.disconnect();
    stageObserver.observe(stage);
}

async function scrollCurrent(behavior) {
    await nextTick();
    const el = document.querySelector('.rb-prompter-para.on');
    const stage = document.querySelector('.rb-prompter-stage');
    if (!el || !stage) {
        return;
    }
    const elRect = el.getBoundingClientRect();
    const stRect = stage.getBoundingClientRect();
    const delta = (elRect.top + elRect.height / 2) - (stRect.top + stRect.height / 2);
    const target = stage.scrollTop + delta;
    if (behavior === 'auto') {
        stopScrollAnim();
        if (Math.abs(delta) >= 1) {
            stage.scrollTop = target;
        }
        return;
    }
    if (Math.abs(delta) < 0.5) {
        return;
    }
    scrollTarget = target;
    if (!scrollRaf) {
        scrollRaf = requestAnimationFrame(tickScroll);
    }
}

function stopScrollAnim() {
    if (scrollRaf) {
        cancelAnimationFrame(scrollRaf);
        scrollRaf = 0;
    }
    scrollTarget = null;
}

function tickScroll() {
    const stage = document.querySelector('.rb-prompter-stage');
    if (!stage || scrollTarget == null) {
        scrollRaf = 0;
        return;
    }
    const dist = scrollTarget - stage.scrollTop;
    if (Math.abs(dist) < 0.6) {
        stage.scrollTop = scrollTarget;
        scrollRaf = 0;
        scrollTarget = null;
        return;
    }
    stage.scrollTop += dist * 0.16;
    scrollRaf = requestAnimationFrame(tickScroll);
}

function nextPara() {
    applyIndex(matcher.next());
}

function backPara() {
    applyIndex(matcher.back());
}

function goTo(id) {
    applyIndex(matcher.goTo(id));
}

async function onFile(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) {
        return;
    }
    fileLabel.value = file.name;
    try {
        const text = await file.text();
        loadText(text, file.name);
    } catch (e) {
        error.value = e.message || 'Could not read that file.';
    }
}

function usePaste() {
    loadText(paste.value, 'Pasted copy');
}

function useExample(example) {
    loadText(example.body, example.name);
}

async function loadDocuments() {
    const data = await api.get('/documents');
    documents.value = asList(data, ['documents']).filter((row) => row.has_text);
}

async function loadDocument(id) {
    const idNum = Number(id);
    if (!idNum) {
        return;
    }
    loading.value = true;
    error.value = '';
    try {
        const row = await api.get(`/documents/${idNum}`);
        documentId.value = String(row.id || idNum);
        loadText(row.extracted_text || '', row.name || row.original_name || 'Document');
        if (!script.value.trim()) {
            error.value = 'That document has no extracted text.';
        }
    } catch (e) {
        error.value = e.message || 'Could not load that document.';
    } finally {
        loading.value = false;
    }
}

async function pickDocument() {
    if (documentId.value) {
        await loadDocument(documentId.value);
    }
}

async function stopListening() {
    starting.value = false;
    listening.value = false;
    try { stt?.stop(); } catch { /* ignore */ }
    stt = null;
    const id = conversationId.value;
    const audioMs = listenStartedAt ? Math.max(0, Date.now() - listenStartedAt) : null;
    const usage = lastUsage;
    conversationId.value = '';
    listenStartedAt = 0;
    lastUsage = null;
    if (!id) {
        return;
    }
    try {
        await api.post(`/teleprompter/session/${id}/stop`, {
            audio_ms: audioMs,
            usage,
        });
    } catch {
        /* ignore */
    }
}

async function startListening() {
    if (listening.value || starting.value || !hasScript.value) {
        return;
    }
    error.value = '';
    heard.value = '';
    starting.value = true;
    try {
        const session = await api.post('/teleprompter/session', {
            prompt: followPrompt(),
            name: scriptName.value || 'Teleprompter',
        });
        conversationId.value = session.conversation_id || '';
        lastUsage = null;
        listenStartedAt = Date.now();
        stt = await startTeleprompterStt({
            clientSecret: session.client_secret,
            sessionId: session.session_id,
            prompt: followPrompt(),
            onDelta(_piece, partial) {
                heard.value = partial;
                if (autoFollow.value) {
                    applyIndex(matcher.ingestPartial(partial));
                }
            },
            onComplete(text) {
                heard.value = text;
                if (autoFollow.value) {
                    applyIndex(matcher.ingest(text));
                }
                if (conversationId.value && String(text || '').trim()) {
                    api.post(`/teleprompter/session/${conversationId.value}/hear`, { text }).catch(() => {});
                }
            },
            onUsage(usage) {
                lastUsage = usage;
            },
            onError(message) {
                error.value = message;
                stopListening();
            },
        });
        listening.value = true;
    } catch (e) {
        error.value = e.data?.message || e.message || 'Could not start listening.';
        await stopListening();
        return;
    } finally {
        starting.value = false;
    }
}

function toggleListen() {
    if (listening.value || starting.value) {
        stopListening();
        return;
    }
    startListening();
}

function bumpFont(delta) {
    fontSize.value = Math.max(FONT_MIN, Math.min(FONT_MAX, fontSize.value + delta));
    scrollCurrent('auto');
}

function toggleReverse() {
    mirrored.value = !mirrored.value;
    try {
        localStorage.setItem('rb-prompter-reverse', mirrored.value ? '1' : '0');
    } catch {
        /* ignore */
    }
}

function onKey(event) {
    if (capturing.value) {
        event.preventDefault();
        event.stopPropagation();
        if (event.key === 'Escape') {
            capturing.value = '';
            return;
        }
        const binding = bindingFromEvent(event);
        if (!binding) {
            return;
        }
        assignKey(capturing.value, binding);
        capturing.value = '';
        return;
    }
    const tag = String(event.target?.tagName || '').toLowerCase();
    if (tag === 'input' || tag === 'textarea' || tag === 'select' || event.target?.isContentEditable) {
        return;
    }
    if (event.key === 'Escape') {
        if (showConfig.value) {
            event.preventDefault();
            showConfig.value = false;
            return;
        }
        if (listening.value || starting.value) {
            event.preventDefault();
            stopListening();
        }
        return;
    }
    if (showConfig.value) {
        return;
    }
    if (bindingMatches(event, keys.value.next)) {
        event.preventDefault();
        nextPara();
        return;
    }
    if (bindingMatches(event, keys.value.back)) {
        event.preventDefault();
        backPara();
    }
}

onMounted(async () => {
    document.addEventListener('keydown', onKey, true);
    try {
        await loadDocuments();
    } catch {
        documents.value = [];
    }
    const fromRoute = route.params.documentId;
    if (fromRoute) {
        await loadDocument(fromRoute);
    } else {
        showLoad.value = true;
    }
});

onUnmounted(() => {
    document.removeEventListener('keydown', onKey, true);
    stageObserver?.disconnect();
    stageObserver = null;
    stopScrollAnim();
    stopListening();
    remoteOn.value = false;
    stopRemoteSocket();
});

watch(() => String(route.params.documentId || ''), (id, prev) => {
    if (id && id !== prev) {
        loadDocument(id);
    }
});

watch(hasScript, async (on) => {
    if (!on) {
        stageObserver?.disconnect();
        stageObserver = null;
        return;
    }
    await nextTick();
    observeStage();
    sizePads();
    scrollCurrent('auto');
});

watch(showLoad, () => {
    if (hasScript.value) {
        scrollCurrent('auto');
    }
});

watch(scriptName, () => {
    sendRemoteState();
});

watch([listening, starting, autoFollow, hasScript], () => {
    sendRemoteState();
});
</script>

<template>
    <div class="rb-prompter" :style="{ '--prompter-size': fontSize + 'px' }">
        <header class="rb-prompter-bar">
            <RouterLink class="rb-btn sm ghost" to="/dashboard">Exit</RouterLink>
            <button class="rb-btn sm ghost" type="button" @click="showLoad = !showLoad">
                {{ showLoad ? 'Hide load' : 'Load copy' }}
            </button>
            <strong class="rb-prompter-title">{{ scriptName || 'Teleprompter' }}</strong>
            <span class="rb-muted rb-prompter-meta" v-if="hasScript">
                {{ currentIndex + 1 }} / {{ paragraphs.length }}
            </span>
            <span class="rb-spacer"></span>
            <label class="rb-check rb-prompter-auto">
                <input v-model="autoFollow" type="checkbox">
                Auto-follow
            </label>
            <button class="rb-btn sm ghost" type="button" :disabled="!hasScript" @click="backPara">Back</button>
            <button class="rb-btn sm" type="button" :disabled="!hasScript" @click="nextPara">Next</button>
            <button class="rb-btn sm ghost" type="button" @click="bumpFont(-4)">A−</button>
            <button class="rb-btn sm ghost" type="button" @click="bumpFont(4)">A+</button>
            <button
                class="rb-btn sm ghost"
                :class="{ on: mirrored }"
                type="button"
                title="Mirror the copy for a reversed teleprompter glass"
                @click="toggleReverse"
            >{{ mirrored ? 'Unreverse' : 'Reverse' }}</button>
            <button
                class="rb-btn sm ghost"
                :class="{ on: remoteOn }"
                type="button"
                :disabled="remoteBusy"
                @click="toggleRemote"
            >{{ remoteOn ? 'Remote on' : 'Remote' }}</button>
            <button
                class="rb-btn sm ghost"
                :class="{ on: showConfig }"
                type="button"
                @click="showConfig = !showConfig; capturing = ''"
            >Configure</button>
            <button
                class="rb-btn sm"
                :class="{ danger: listening }"
                type="button"
                :disabled="!hasScript || starting"
                @click="toggleListen"
            >
                {{ starting ? 'Starting…' : (listening ? 'Stop' : 'Listen') }}
            </button>
        </header>

        <section v-if="remoteOn" class="rb-prompter-remote">
            <strong class="rb-prompter-code">{{ remoteCode || '……' }}</strong>
            <span class="rb-muted">{{ remotePath }}</span>
            <button class="rb-btn sm ghost" type="button" :disabled="!remoteCode" @click="copyRemoteLink">
                {{ copied ? 'Copied' : 'Copy link' }}
            </button>
            <button class="rb-btn sm ghost" type="button" :disabled="remoteBusy" @click="refreshRemoteCode">New code</button>
            <span class="rb-muted">{{ remoteStatusLabel }}</span>
        </section>

        <section v-if="showLoad" class="rb-prompter-load">
            <div class="rb-card">
                <h2>Load copy</h2>
                <p class="rb-muted">Plain text or markdown. Next / Back always work. Listen follows along as you speak.</p>
                <p v-if="error" class="rb-error">{{ error }}</p>
                <label>Examples</label>
                <div class="rb-prompter-examples">
                    <button
                        v-for="example in teleprompterExamples"
                        :key="example.id"
                        class="rb-btn sm ghost"
                        type="button"
                        @click="useExample(example)"
                    >{{ example.name }}</button>
                </div>
                <div class="rb-field-row">
                    <label class="rb-btn sm ghost rb-file">
                        Choose a text file
                        <input class="rb-file-input" type="file" accept=".txt,.md,text/plain,text/markdown" @change="onFile">
                    </label>
                    <span class="rb-muted rb-file-name">{{ fileLabel || 'No file chosen' }}</span>
                    <select v-model="documentId" class="rb-select" @change="pickDocument">
                        <option value="">Pick a document…</option>
                        <option v-for="row in documents" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
                    </select>
                </div>
                <label>Paste</label>
                <textarea v-model="paste" class="rb-textarea" placeholder="Paste a speech, notes, or markdown…"></textarea>
                <button class="rb-btn" type="button" :disabled="!paste.trim()" @click="usePaste">Use pasted text</button>
            </div>
        </section>

        <p v-else-if="error" class="rb-error rb-prompter-error">{{ error }}</p>
        <LoadingState v-if="loading" label="Loading document…" />

        <div v-if="hasScript" class="rb-prompter-stage" :class="{ reverse: mirrored }">
            <div class="rb-prompter-stage-inner">
                <div class="rb-prompter-pad" aria-hidden="true"></div>
                <p
                    v-for="row in paragraphs"
                    :key="row.id"
                    class="rb-prompter-para rb-md"
                    :class="{ on: row.id === currentId, nearby: Math.abs(row.id - currentId) === 1 }"
                    @click="goTo(row.id)"
                    v-html="displayCopy(row.raw)"
                ></p>
                <div class="rb-prompter-pad" aria-hidden="true"></div>
            </div>
        </div>
        <p v-else-if="!loading && !showLoad" class="rb-empty">Load a .txt or .md file to start.</p>
        <p v-if="heard" class="rb-prompter-heard">{{ heard }}</p>

        <div v-if="showConfig" class="rb-prompter-config-back" @click.self="showConfig = false; capturing = ''">
            <div class="rb-prompter-config" role="dialog" aria-modal="true" aria-label="Configure keys">
                <header class="rb-prompter-config-head">
                    <h2>Configure keys</h2>
                    <button class="rb-btn sm ghost" type="button" @click="showConfig = false; capturing = ''">Done</button>
                </header>
                <p class="rb-muted">Map a keyboard or clicker key to Next and Back. Click Add, then press the key.</p>
                <div class="rb-prompter-key-row">
                    <strong>Next</strong>
                    <div class="rb-prompter-key-list">
                        <span v-for="item in keys.next" :key="'next-'+item" class="rb-prompter-key">
                            {{ keyLabel(item) }}
                            <button class="rb-prompter-key-x" type="button" :aria-label="'Remove '+keyLabel(item)" @click="removeKey('next', item)">×</button>
                        </span>
                        <button class="rb-btn sm ghost" type="button" @click="startCapture('next')">
                            {{ capturing === 'next' ? 'Press a key…' : 'Add key' }}
                        </button>
                    </div>
                </div>
                <div class="rb-prompter-key-row">
                    <strong>Back</strong>
                    <div class="rb-prompter-key-list">
                        <span v-for="item in keys.back" :key="'back-'+item" class="rb-prompter-key">
                            {{ keyLabel(item) }}
                            <button class="rb-prompter-key-x" type="button" :aria-label="'Remove '+keyLabel(item)" @click="removeKey('back', item)">×</button>
                        </span>
                        <button class="rb-btn sm ghost" type="button" @click="startCapture('back')">
                            {{ capturing === 'back' ? 'Press a key…' : 'Add key' }}
                        </button>
                    </div>
                </div>
                <p v-if="capturing" class="rb-ok">Press a key for {{ capturing }}. Esc cancels.</p>
                <div class="rb-row-actions" style="margin-top:0.85rem">
                    <button class="rb-btn sm ghost" type="button" @click="resetKeys">Reset defaults</button>
                </div>
            </div>
        </div>
    </div>
</template>
