<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRouter, RouterLink } from 'vue-router';
import { api } from '../api/client';
import { parseToolMessage, approvalFromTool, spaPath, mergeThreadMessages, messageText, displayFromTool, explainApiError, tokenBudgetMessage } from '../format';
import { useEasyModeStore } from '../stores/easyMode';
import { useApprovalStore } from '../stores/approvals';
import { useCallStore } from '../stores/call';
import { useDisplayStore } from '../stores/display';
import { unlockAudio, startVoice, stopVoice, isVoiceConnected } from '../voiceClient';
import { micErrorMessage } from '../micError';
import ApprovalPrompt from './ApprovalPrompt.vue';
import ChatComposer from './ChatComposer.vue';
import FormModal from './FormModal.vue';
import { confirmCopy } from '../confirmCopy';

const props = defineProps({
    page: { type: String, required: true },
    context: { type: Object, default: () => ({}) },
    sticky: { type: Boolean, default: false },
});

const emit = defineEmits(['done']);
const router = useRouter();
const easy = useEasyModeStore();
const approvals = useApprovalStore();
const call = useCallStore();
const displayStore = useDisplayStore();

const meta = ref(null);
const conversationId = ref(null);
const draft = ref('');
const error = ref('');
const sending = ref(false);
const loading = ref(true);
const callStatus = ref('idle');
const streamStatus = ref('');
const messages = ref([]);
const showInfo = ref(false);
const phone = ref(false);
const bodyOpen = ref(true);
let phoneMedia = null;
let onPhoneChange = null;
const lockedId = ref(null);
const deleteConfirm = ref(null);
const LOCK_KEYS = [
    ['project_id', 'project'],
    ['assistant_id', 'assistant'],
    ['cronbot_id', 'cronbot'],
    ['queue_id', 'queue'],
    ['tool_id', 'tool'],
    ['survey_id', 'survey'],
    ['appointment_id', 'appointment'],
    ['contact_id', 'contact'],
    ['integration_id', 'integration'],
    ['page_note_id', 'note'],
    ['path_id', 'path'],
    ['phone_tree_id', 'phone tree'],
    ['tool_group_id', 'tool group'],
    ['remote_richbot_id', 'device'],
    ['display_id', 'display'],
    ['user_id', 'user'],
    ['script_id', 'script'],
    ['audio_file_id', 'audio'],
    ['document_id', 'document'],
];

const lockKind = computed(() => {
    const ctx = props.context || {};
    const hit = LOCK_KEYS.find(([key]) => ctx[key]);
    return hit ? hit[1] : '';
});

function contextLockId(ctx = props.context) {
    for (const [key] of LOCK_KEYS) {
        if (ctx?.[key]) {
            return Number(ctx[key]) || null;
        }
    }
    return null;
}

let abortCtl = null;
let voicePollTimer = null;
const seenToolIds = new Set();

const placeholder = computed(() => meta.value?.placeholder || 'What should happen on this page?');
const hint = computed(() => meta.value?.hint || '');
const assistantName = computed(() => meta.value?.assistant?.name || 'Easy mode');
const tools = computed(() => meta.value?.tools || []);
const examples = computed(() => Array.isArray(meta.value?.examples) ? meta.value.examples.filter(Boolean) : []);
const infoExamples = computed(() => {
    if (examples.value.length) {
        return examples.value;
    }
    const sample = String(placeholder.value || '').replace(/…+$/, '').trim();
    return sample ? [sample] : ['Describe what you want on this page.'];
});
const needsApproval = computed(() => tools.value.some((row) => row.requires_approval));
const scopeLabel = computed(() => {
    const id = lockedId.value || contextLockId();
    const title = easy.entityTitle || easy.surveyTitle
        || props.context?.survey_title
        || props.context?.project_name
        || props.context?.assistant_name
        || props.context?.tool_name
        || props.context?.cronbot_name
        || props.context?.appointment_title
        || props.context?.contact_name
        || props.context?.integration_name
        || props.context?.page_note_title
        || props.context?.path_name
        || props.context?.remote_richbot_name
        || props.context?.phone_tree_name
        || props.context?.tool_group_name
        || props.context?.user_name
        || props.context?.script_name
        || props.context?.audio_file_name
        || props.context?.document_name;
    if (!id) {
        return '';
    }
    const kind = lockKind.value ? lockKind.value.charAt(0).toUpperCase() + lockKind.value.slice(1) : 'Item';
    return title ? `${title} (#${id})` : `${kind} #${id}`;
});
const ready = computed(() => Boolean(meta.value?.ready && meta.value?.assistant?.id));
const inCall = computed(() => callStatus.value === 'listening' || callStatus.value === 'connecting');

const visible = computed(() => (messages.value || []).filter((m) => {
    const role = String(m.role || '').toLowerCase();
    return role === 'user' || role === 'assistant' || role === 'tool';
}));

async function loadMeta() {
    loading.value = true;
    error.value = '';
    try {
        meta.value = await api.get(`/easy-mode/${props.page}`);
    } catch (e) {
        error.value = e.data?.message || e.message;
        meta.value = null;
    } finally {
        loading.value = false;
    }
}

function resetSession() {
    stopCall();
    abortCtl?.abort();
    abortCtl = null;
    conversationId.value = null;
    messages.value = [];
    streamStatus.value = '';
    draft.value = '';
    seenToolIds.clear();
    deleteConfirm.value = null;
    lockedId.value = contextLockId();
    if (!lockedId.value) {
        easy.setTitle('');
    }
}

async function ensureConversation() {
    const started = await api.post('/easy-mode', {
        page: props.page,
        context: props.context || {},
        conversation_id: conversationId.value,
    });
    conversationId.value = started.conversation_id;
    return conversationId.value;
}

async function sendText(text) {
    const prompt = String(text || '').trim();
    if (!prompt || sending.value || inCall.value || !ready.value) {
        return;
    }
    error.value = '';
    sending.value = true;
    streamStatus.value = 'Starting…';
    messages.value = [...messages.value, { role: 'user', content: prompt }];
    draft.value = '';
    abortCtl = new AbortController();
    let assistantIndex = -1;
    try {
        const id = await ensureConversation();
        await api.streamSse(`/conversations/${id}/messages/stream`, { message: prompt }, {
            signal: abortCtl.signal,
            async onEvent(event) {
                if (event.type === 'status') {
                    streamStatus.value = event.message || 'Working…';
                    return;
                }
                if (event.type === 'delta') {
                    streamStatus.value = '';
                    if (assistantIndex < 0) {
                        messages.value = [...messages.value, {
                            role: 'assistant',
                            content: event.content || '',
                            streaming: true,
                        }];
                        assistantIndex = messages.value.length - 1;
                    } else {
                        const rows = messages.value.slice();
                        rows[assistantIndex] = {
                            ...rows[assistantIndex],
                            content: (rows[assistantIndex].content || '') + (event.content || ''),
                        };
                        messages.value = rows;
                    }
                    return;
                }
                if (event.type === 'confirm_resolved') {
                    if (!event.token || deleteConfirm.value?.token === event.token) {
                        deleteConfirm.value = null;
                    }
                    return;
                }
                if (event.type === 'tool' && event.message) {
                    const parsed = parseToolMessage(event.message.content);
                    const token = parsed.result?.confirm_token;
                    const idx = messages.value.findIndex((row) => {
                        if (event.message.id && String(row.id) === String(event.message.id)) {
                            return true;
                        }
                        return token && parseToolMessage(row.content).result?.confirm_token === token;
                    });
                    if (idx >= 0) {
                        const rows = messages.value.slice();
                        rows[idx] = event.message;
                        messages.value = rows;
                    } else {
                        messages.value = [...messages.value, event.message];
                    }
                    if (token && !parsed.result?.needs_delete_confirm && deleteConfirm.value?.token === token) {
                        deleteConfirm.value = null;
                    }
                    await followTool(event);
                    return;
                }
                if (event.type === 'error') {
                    error.value = tokenBudgetMessage(event) || event.error || 'That did not finish.';
                }
                if (event.type === 'done' && assistantIndex >= 0) {
                    const rows = messages.value.slice();
                    rows[assistantIndex] = { ...rows[assistantIndex], streaming: false };
                    messages.value = rows;
                }
            },
        });
        emit('done');
        easy.bumped();
    } catch (e) {
        if (e.name === 'AbortError') {
            return;
        }
        error.value = explainApiError(e);
        draft.value = prompt;
    } finally {
        abortCtl = null;
        sending.value = false;
        streamStatus.value = '';
    }
}

function toggle() {
    easy.panelOpen = !easy.panelOpen;
    if (!easy.panelOpen) {
        showInfo.value = false;
    }
}

function onBar() {
    if (phone.value) {
        bodyOpen.value = !bodyOpen.value;
        if (!bodyOpen.value) {
            showInfo.value = false;
        }
        return;
    }
    toggle();
}

onMounted(() => {
    phoneMedia = window.matchMedia('(max-width: 900px)');
    onPhoneChange = () => {
        phone.value = phoneMedia.matches;
        if (phone.value) {
            bodyOpen.value = false;
        }
    };
    onPhoneChange();
    if (phoneMedia.addEventListener) {
        phoneMedia.addEventListener('change', onPhoneChange);
    }
});

function stop() {
    abortCtl?.abort();
    abortCtl = null;
    sending.value = false;
    streamStatus.value = '';
}

function toolLine(row) {
    const parsed = parseToolMessage(row.content);
    const pending = Boolean(parsed.result?.pending_approval);
    if (parsed.result?.needs_delete_confirm) {
        return confirmCopy(parsed.name, parsed.args).waiting;
    }
    if (parsed.result?.cancelled) {
        return 'Cancelled';
    }
    if (pending) {
        return `${parsed.name} queued for approval`;
    }
    if (parsed.failed) {
        return `${parsed.name} failed`;
    }
    return `Ran ${parsed.name}`;
}

function openDeleteConfirm(parsed, message) {
    const payload = parsed.result && typeof parsed.result === 'object' ? parsed.result : {};
    const token = payload.confirm_token;
    if (!payload.needs_delete_confirm || !token) {
        return;
    }
    if (deleteConfirm.value?.token === token) {
        return;
    }
    const copy = confirmCopy(parsed.name, parsed.args || {});
    deleteConfirm.value = {
        token,
        name: parsed.name,
        args: parsed.args || {},
        messageId: message?.id || null,
        summary: copy.summary,
        detail: copy.detail,
        title: copy.title,
        label: copy.label,
        hint: copy.hint,
        decision: copy.decision,
        acting: false,
        error: '',
    };
}

function patchToolMessage(messageId, token, nextMessage) {
    if (!nextMessage) {
        return;
    }
    const rows = messages.value.slice();
    const idx = rows.findIndex((row) => {
        if (messageId && String(row.id) === String(messageId)) {
            return true;
        }
        return parseToolMessage(row.content).result?.confirm_token === token;
    });
    if (idx >= 0) {
        rows[idx] = nextMessage;
        messages.value = rows;
    }
}

async function decideDelete(decision) {
    const pending = deleteConfirm.value;
    if (!pending || pending.acting || !conversationId.value) {
        return;
    }
    deleteConfirm.value = { ...pending, acting: true, error: '' };
    try {
        const data = await api.post('/easy-mode/confirm-delete', {
            conversation_id: conversationId.value,
            token: pending.token,
            decision: decision === 'cancel' ? 'cancel' : (pending.decision || 'delete'),
        });
        patchToolMessage(pending.messageId, pending.token, data.message);
        deleteConfirm.value = null;
        if (decision !== 'cancel' && data.message) {
            await followTool({ message: data.message, navigate: data.navigate });
        }
        easy.bumped();
    } catch (e) {
        deleteConfirm.value = {
            ...pending,
            acting: false,
            error: e.data?.message || e.message || 'That confirmation did not finish.',
        };
    }
}

function toolApproval(row) {
    return approvalFromTool(row.content);
}

function onApprovalResolved() {
    easy.bumped();
    approvals.refresh();
}

async function followTool(event) {
    const parsed = parseToolMessage(event.message?.content);
    const payload = parsed.result && typeof parsed.result === 'object' ? parsed.result : {};
    const data = payload.data && typeof payload.data === 'object' ? payload.data : payload;
    openDeleteConfirm(parsed, event.message);
    if (['survey_create', 'surveys_create', 'survey_get', 'assistant_create', 'cronbot_create', 'queue_create', 'project_create', 'playbook_create', 'playbook_get', 'appointment_create', 'contact_add', 'integration_create', 'page_note_create', 'path_create', 'tool_create', 'tool_group_create', 'phone_tree_create', 'user_create', 'script_create', 'update_display'].includes(parsed.name)
        && data?.id && payload.success !== false) {
        lockedId.value = Number(data.id);
        easy.setTitle(data.title || data.name || data.service || '');
        easy.panelOpen = true;
    }
    rememberGeneratedImages(parsed.name, data);
    const live = displayFromTool(event.message?.content);
    if (live) {
        displayStore.apply(live);
    }
    if (parsed.name === 'call_start' || parsed.name === 'call_survey_oneshot') {
        if (payload.success !== false) {
            const info = (data.ticket || data.room) ? data : payload;
            if (info.ticket || info.room) {
                try {
                    await unlockAudio();
                    await call.adopt(info, 'Call', {
                        join: info.join !== false && payload.join !== false,
                        talk: Boolean(info.talk || payload.talk),
                        summary: info.summary || payload.summary || 'Call',
                    });
                } catch (e) {
                    error.value = e.message || 'Call started, but this browser could not join.';
                }
            }
            if (router.currentRoute.value.name !== 'bare-call') {
                router.push('/bare-call');
            }
        }
    }
    const to = spaPath(event.navigate || navigateForTool(parsed.name, data));
    if (to && router.currentRoute.value.fullPath !== to) {
        router.push(to);
    }
    if (payload.pending_approval || payload.approval_id) {
        approvals.refresh();
    }
    easy.bumped();
}

function rememberGeneratedImages(name, data) {
    if (name !== 'openai_generate_image') {
        return;
    }
    const list = Array.isArray(data?.data) ? data.data : (Array.isArray(data) ? data : []);
    const prompt = data?.prompt || '';
    const made = list.map((img) => {
        const src = img.url || (img.b64_json ? `data:image/png;base64,${img.b64_json}` : '');
        return src ? { src, prompt, at: new Date().toISOString() } : null;
    }).filter(Boolean);
    if (!made.length) {
        return;
    }
    try {
        const existing = JSON.parse(sessionStorage.getItem('rb_image_gallery') || '[]');
        sessionStorage.setItem('rb_image_gallery', JSON.stringify([...made, ...existing].slice(0, 24)));
    } catch {
        /* ignore */
    }
}

function navigateForTool(name, data) {
    if (!data?.id) {
        return null;
    }
    const map = {
        assistant_create: `/assistants/${data.id}`,
        cronbot_create: `/cronbots/${data.id}`,
        queue_create: `/queues/${data.id}`,
        project_create: `/projects/${data.id}`,
        survey_create: `/surveys/${data.id}`,
        surveys_create: `/surveys/${data.id}`,
        survey_get: `/surveys/${data.id}`,
        appointment_create: `/appointments/${data.id}`,
        contact_add: `/contacts/${data.id}`,
        integration_create: `/integrations/${data.id}`,
        page_note_create: `/page-notes/${data.id}`,
        path_create: `/admin/paths/${data.id}`,
        tool_create: `/tools/${data.id}`,
        tool_group_create: `/admin/tool-groups/${data.id}`,
        phone_tree_create: `/admin/paths/${data.id}`,
        user_create: `/admin/users/${data.id}`,
        script_create: `/admin/scripts/${data.id}`,
        document_create: `/documents/${data.id}`,
        update_display: `/displays/${data.id}`,
        get_display: `/displays/${data.id}`,
        remote_richbot_get: `/remote-richbots/${data.id}`,
    };
    if (name === 'survey_campaign_create' && data.id && (data.survey_id || lockedId.value)) {
        return `/surveys/${data.survey_id || lockedId.value}/campaigns/${data.id}`;
    }
    return map[name] || null;
}

function shouldKeepThread(nextId) {
    const locked = lockedId.value ? Number(lockedId.value) : null;
    const next = nextId ? Number(nextId) : null;
    if (locked && next && locked !== next) {
        return false;
    }
    return true;
}

function seedToolIds() {
    seenToolIds.clear();
    for (const row of messages.value) {
        if (row?.id && String(row.role || '').toLowerCase() === 'tool') {
            seenToolIds.add(String(row.id));
        }
    }
}

function stopVoicePoll() {
    if (voicePollTimer) {
        clearInterval(voicePollTimer);
        voicePollTimer = null;
    }
}

async function pollVoiceThread(force = false) {
    const id = conversationId.value;
    if (!id) {
        return;
    }
    if (!force && callStatus.value !== 'listening' && callStatus.value !== 'connecting') {
        return;
    }
    try {
        const loaded = await api.get(`/conversations/${id}/messages`);
        if (conversationId.value !== id) {
            return;
        }
        const incoming = loaded.messages || [];
        for (const row of incoming) {
            if (String(row.role || '').toLowerCase() !== 'tool' || !row.id) {
                continue;
            }
            const key = String(row.id);
            if (seenToolIds.has(key)) {
                continue;
            }
            seenToolIds.add(key);
            await followTool({ message: row });
        }
        if (conversationId.value !== id) {
            return;
        }
        messages.value = mergeThreadMessages(messages.value, incoming);
    } catch {
        /* keep the local thread if the poll fails */
    }
}

function startVoicePoll() {
    if (voicePollTimer) {
        return;
    }
    voicePollTimer = setInterval(() => {
        pollVoiceThread();
    }, 1500);
    pollVoiceThread();
}

async function startCall() {
    if (!ready.value || callStatus.value === 'connecting' || callStatus.value === 'listening') {
        return;
    }
    error.value = '';
    callStatus.value = 'connecting';
    seedToolIds();
    try {
        await unlockAudio();
    } catch {
        /* startVoice still asks for the mic */
    }
    startVoicePoll();
    try {
        const id = await ensureConversation();
        if (!id) {
            throw new Error('Could not start this page chat.');
        }
        await startVoice({
            conversationId: id,
            onTranscript: (row) => {
                if (!row?.content) {
                    return;
                }
                messages.value = [...messages.value, {
                    role: row.role,
                    content: row.content,
                    source: 'voice',
                }];
            },
            onStatus: (status) => {
                if (status === 'ended') {
                    status = 'idle';
                }
                callStatus.value = status;
                if (status === 'listening') {
                    startVoicePoll();
                } else if (status === 'idle') {
                    stopVoicePoll();
                    pollVoiceThread(true);
                }
            },
            onError: (err) => {
                if (isVoiceConnected()) {
                    return;
                }
                error.value = micErrorMessage(err);
                stopVoice();
                stopVoicePoll();
                callStatus.value = 'idle';
            },
        });
    } catch (e) {
        stopVoice();
        stopVoicePoll();
        callStatus.value = 'idle';
        error.value = micErrorMessage(e);
    }
}

function stopCall() {
    stopVoice();
    stopVoicePoll();
    callStatus.value = 'idle';
    pollVoiceThread(true);
}

watch(() => `${props.page}:${contextLockId() ?? ''}`, (next, prev) => {
    loadMeta();
    const id = contextLockId();
    const title = props.context?.survey_title
        || props.context?.project_name
        || props.context?.assistant_name
        || props.context?.tool_name
        || props.context?.cronbot_name
        || props.context?.appointment_title
        || props.context?.contact_name
        || props.context?.integration_name
        || props.context?.page_note_title
        || props.context?.path_name
        || props.context?.remote_richbot_name
        || props.context?.phone_tree_name
        || props.context?.tool_group_name
        || props.context?.user_name
        || props.context?.script_name
        || props.context?.audio_file_name
        || props.context?.document_name;
    if (!prev) {
        lockedId.value = id || lockedId.value;
        return;
    }
    if (!shouldKeepThread(id)) {
        resetSession();
    } else if (id) {
        lockedId.value = Number(id);
        if (title) {
            easy.setTitle(title);
        }
    }
}, { immediate: true });

onBeforeUnmount(() => {
    if (phoneMedia && onPhoneChange && phoneMedia.removeEventListener) {
        phoneMedia.removeEventListener('change', onPhoneChange);
    }
    abortCtl?.abort();
    deleteConfirm.value = null;
    stopCall();
    easy.clear();
});
</script>

<template>
    <section v-if="easy.panelOpen" class="rb-easy rb-card" :class="{ sticky: sticky, 'rb-easy-compact': phone && !bodyOpen }">
        <div class="rb-easy-bar">
            <button class="rb-easy-toggle" type="button" @click="onBar">
                <span>
                    <strong>Easy mode</strong>
                    <span class="rb-muted"> · {{ ready ? assistantName : (loading ? '…' : 'Page assistant') }}</span>
                    <span v-if="scopeLabel" class="rb-muted"> · {{ scopeLabel }}</span>
                </span>
                <span class="rb-muted">{{ phone ? (bodyOpen ? 'Hide' : 'Show') : 'Hide' }}</span>
            </button>
            <button class="rb-btn sm ghost" type="button" @click="showInfo = !showInfo">{{ showInfo ? 'Close info' : 'Info' }}</button>
        </div>
            <div v-if="showInfo" class="rb-easy-info">
                <p v-if="loading" class="rb-muted">Loading…</p>
                <template v-else>
                    <p><strong>{{ assistantName }}</strong></p>
                    <p v-if="scopeLabel" class="rb-muted">Working on {{ scopeLabel }}.</p>
                    <p>Ask in plain language. For example:</p>
                    <ul>
                        <li v-for="(ex, i) in infoExamples" :key="i">{{ ex }}</li>
                    </ul>
                    <p v-if="needsApproval" class="rb-muted">Some changes wait for approval before they run.</p>
                </template>
            </div>
            <div class="rb-easy-body">
                <p v-if="loading" class="rb-muted">Loading…</p>
                <p v-else-if="!ready" class="rb-muted">{{ meta?.setup || 'This page does not have an assistant yet.' }}</p>
                <template v-else>
                    <div class="rb-card-head" style="padding:0;border:0;margin:0 0 0.5rem">
                        <p class="rb-muted" style="margin:0">{{ scopeLabel ? ('Working on ' + scopeLabel + '. ' + hint) : hint }}</p>
                        <button v-if="conversationId" class="rb-btn sm ghost" type="button" :disabled="sending" @click="resetSession">New</button>
                    </div>
                    <div v-if="visible.length" class="rb-easy-log">
                        <div v-for="(row, i) in visible" :key="i" class="rb-easy-line" :class="row.role">
                            <ApprovalPrompt
                                v-if="row.role === 'tool' && toolApproval(row)"
                                compact
                                :approval-id="toolApproval(row).id"
                                :tool-name="toolApproval(row).tool"
                                :arguments="toolApproval(row).arguments"
                                :message="toolApproval(row).message"
                                @resolved="onApprovalResolved"
                            />
                            <span v-else-if="row.role === 'tool'" class="rb-pill">{{ toolLine(row) }}</span>
                            <span v-else>{{ messageText(row) }}</span>
                        </div>
                    </div>
                    <p v-if="streamStatus" class="rb-muted">{{ streamStatus }}</p>
                    <p v-if="error" class="rb-error">
                        {{ error }}
                        <RouterLink v-if="String(error).includes('paused')" to="/usage">Buy tokens</RouterLink>
                    </p>
                    <FormModal v-if="deleteConfirm" :title="deleteConfirm.title || 'Confirm?'" @close="decideDelete('cancel')">
                        <p>{{ deleteConfirm.summary }}</p>
                        <p v-if="deleteConfirm.detail" class="rb-muted" style="white-space:pre-wrap">{{ deleteConfirm.detail }}</p>
                        <p class="rb-muted">{{ deleteConfirm.hint }}</p>
                        <p v-if="deleteConfirm.error" class="rb-error">{{ deleteConfirm.error }}</p>
                        <div class="rb-row-actions">
                            <button class="rb-btn" :class="{ danger: deleteConfirm.decision === 'delete' }" type="button" :disabled="deleteConfirm.acting" @click="decideDelete(deleteConfirm.decision)">{{ deleteConfirm.label }}</button>
                            <button class="rb-btn ghost" type="button" :disabled="deleteConfirm.acting" @click="decideDelete('cancel')">Cancel</button>
                        </div>
                    </FormModal>
                    <ChatComposer
                        compact
                        v-model="draft"
                        :placeholder="inCall ? 'Hang up to type.' : placeholder"
                        :sending="sending"
                        :can-send="ready"
                        :can-call="ready"
                        :call-status="callStatus"
                        @send="sendText"
                        @stop="stop"
                        @call="startCall"
                        @hangup="stopCall"
                        @error="error = $event"
                    />
                </template>
            </div>
    </section>
</template>
