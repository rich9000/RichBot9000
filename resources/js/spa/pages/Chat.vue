<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { asList, annotateMessages, approvalFromTool, displayFromTool, messageSource, messageText, parseToolMessage, prettyJson, renderMarkdown, explainApiError, tokenBudgetMessage } from '../format';
import { useChatStore } from '../stores/chat';
import { useApprovalStore } from '../stores/approvals';
import { useEasyModeStore } from '../stores/easyMode';
import { useSessionStore } from '../stores/session';
import { useDisplayStore } from '../stores/display';
import ChatPicker from '../components/ChatPicker.vue';
import ChatComposer from '../components/ChatComposer.vue';
import ApprovalPrompt from '../components/ApprovalPrompt.vue';
import JobChecklist from '../components/JobChecklist.vue';
import DisplayFrame from '../components/DisplayFrame.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';

const route = useRoute();
const router = useRouter();
const chat = useChatStore();
const session = useSessionStore();
const approvals = useApprovalStore();
const easy = useEasyModeStore();
const display = useDisplayStore();
const isMobile = computed(() => Boolean(route.meta.mobile));
const { loading: listsLoading, withLoad } = usePageLoad();
const assistants = ref([]);
const paths = ref([]);
const recent = ref([]);
const orchestrators = ref([]);
const logEl = ref(null);
const pinned = ref(true);
const interactiveOnly = ref(false);
const abortCtl = ref(null);
const streamStatus = ref('');
const signalBusy = ref(false);
let signalTimer = null;

const visibleMessages = computed(() => (chat.messages || []).filter((m) => {
    const role = String(m.role || '').toLowerCase();
    return role === 'user' || role === 'assistant' || role === 'tool';
}));

const selectedAssistant = computed(() =>
    assistants.value.find((a) => String(a.id) === String(chat.assistantId))
);
const selectedPath = computed(() =>
    paths.value.find((row) => String(row.id) === String(chat.pathId))
);
const selectedOrchestrator = computed(() =>
    orchestrators.value.find((row) => String(row.id) === String(chat.orchestratorId))
);
const roster = computed(() => {
    const orch = selectedOrchestrator.value;
    if (!orch) {
        return [];
    }
    const seen = new Set();
    const rows = [];
    const primary = orch.primary_assistant;
    if (primary?.id) {
        seen.add(String(primary.id));
        rows.push({ id: primary.id, name: primary.name, role: 'main' });
    }
    for (const dept of orch.departments || []) {
        if (!dept?.id || seen.has(String(dept.id))) {
            continue;
        }
        seen.add(String(dept.id));
        rows.push({ id: dept.id, name: dept.name || 'Assistant', role: 'department' });
    }
    return rows;
});
const talkingTo = computed(() => chat.assistantLabel || selectedAssistant.value?.name || 'Assistant');
const talkingToMain = computed(() => {
    const primaryId = selectedOrchestrator.value?.primary_assistant?.id;
    return Boolean(chat.orchestratorId && primaryId && String(chat.assistantId) === String(primaryId));
});
const isReadOnly = computed(() => chat.conversationType === 'teleprompter');
const threadTitle = computed(() => {
    if (isReadOnly.value) {
        return chat.assistantLabel || 'Teleprompter';
    }
    if (chat.orchestratorName) {
        return chat.orchestratorName;
    }
    return chat.assistantLabel || 'Chat';
});
const assistantTools = computed(() => selectedAssistant.value?.tools || []);
const showAllTools = ref(false);
const shownAssistantTools = computed(() => {
    const rows = assistantTools.value;
    if (showAllTools.value || rows.length <= 6) {
        return rows;
    }
    return rows.slice(0, 6);
});
const hiddenToolCount = computed(() => Math.max(0, assistantTools.value.length - shownAssistantTools.value.length));
const threadKind = computed(() => {
    if (isReadOnly.value) {
        return 'Teleprompter transcript · read-only';
    }
    if (chat.voiceStatus === 'listening') {
        return `On a call with ${talkingTo.value}`;
    }
    if (chat.voiceStatus === 'connecting') {
        return 'Connecting microphone…';
    }
    if (chat.orchestratorId) {
        if (talkingToMain.value) {
            return talkingTo.value !== chat.orchestratorName
                ? `Main assistant · ${talkingTo.value}`
                : 'Main assistant';
        }
        return `Talking to ${talkingTo.value}`;
    }
    if (selectedPath.value) {
        return selectedPath.value.chat_capable ? 'Conversation path' : 'Voice-only path';
    }
    if (selectedAssistant.value) {
        return selectedAssistant.value.interactive ? 'Interactive assistant' : 'Assistant';
    }
    return 'Chat';
});
const canCompose = computed(() => Boolean(
    chat.conversationId || chat.orchestratorId || chat.assistantId || chat.pathId,
));

const composerHint = computed(() => {
    if (isReadOnly.value) {
        return 'This teleprompter session is a transcript. You cannot send messages here.';
    }
    if (!chat.conversationId) {
        return '';
    }
    if (chat.voiceStatus === 'listening' || chat.voiceStatus === 'connecting') {
        return 'Hang up to type.';
    }
    if (!chat.draft.trim()) {
        return 'Type a message to send.';
    }
    return '';
});

function byName(a, b) {
    return String(a.name || '').localeCompare(String(b.name || ''), undefined, { sensitivity: 'base' });
}

async function loadLists() {
    const [a, p, conv, orch] = await Promise.all([
        api.get('/me/assistants?picker=1'),
        api.get('/conversation-paths'),
        api.get('/conversation-list?mine=1'),
        api.get('/orchestrators').catch(() => ({ orchestrators: [] })),
    ]);
    assistants.value = (a.assistants || []).slice().sort(byName);
    paths.value = (Array.isArray(p) ? p : []).map((row) => ({
        id: row.id,
        name: row.name,
        chat_capable: Boolean(row.chat_capable),
    })).sort(byName);
    recent.value = asList(conv, ['conversations']);
    orchestrators.value = asList(orch, ['orchestrators']);
}

function nearBottom(el) {
    return el.scrollHeight - el.scrollTop - el.clientHeight < 64;
}

function onLogScroll() {
    if (!logEl.value) {
        return;
    }
    pinned.value = nearBottom(logEl.value);
}

async function scrollToEnd(force = false) {
    await nextTick();
    if (!logEl.value) {
        return;
    }
    if (force || pinned.value) {
        logEl.value.scrollTop = logEl.value.scrollHeight;
        pinned.value = true;
    }
}

function snapToLatest() {
    pinned.value = true;
    scrollToEnd(true);
}

function defaultOrchestrator() {
    const rows = orchestrators.value || [];
    return rows.find((row) => row.is_default)
        || rows.find((row) => row.slug === 'site-manager')
        || rows[0]
        || null;
}

function mergeOrchestrator(row) {
    if (!row?.id) {
        return;
    }
    const idx = orchestrators.value.findIndex((item) => String(item.id) === String(row.id));
    if (idx >= 0) {
        orchestrators.value.splice(idx, 1, { ...orchestrators.value[idx], ...row });
        return;
    }
    orchestrators.value = [...orchestrators.value, row];
}

let startingDefault = false;
async function startDefaultOrchestrator() {
    if (startingDefault || chat.conversationId || chat.orchestratorId) {
        chat.wantDefaultOrchestrator = false;
        return;
    }
    const row = defaultOrchestrator();
    if (!row) {
        chat.pickerOpen = !isMobile.value;
        chat.pickerTab = 'orchestrators';
        chat.wantDefaultOrchestrator = false;
        if (isMobile.value) {
            chat.error = 'No Site Manager is set up for this account.';
        }
        return;
    }
    startingDefault = true;
    chat.pickerOpen = false;
    chat.wantDefaultOrchestrator = false;
    chat.startOrchestrator(row.id, row.name, row.primary_assistant?.id, row.primary_assistant?.name);
    startingDefault = false;
}

async function openOrchestrator(orchestratorId, orchestratorName) {
    if (!orchestratorId) {
        return;
    }
    chat.error = '';
    chat.loading = true;
    chat.messages = [];
    chat.pathId = null;
    chat.orchestratorId = orchestratorId;
    chat.orchestratorName = orchestratorName || 'Site Manager';
    chat.active = true;
    chat.status = 'starting';
    pinned.value = true;
    try {
        const created = await api.post(`/conversations/orchestrator/${orchestratorId}/start`, {});
        const id = created.conversation_id || created.conversation?.id;
        if (!id) {
            throw new Error('Could not start orchestrator');
        }
        if (created.orchestrator) {
            mergeOrchestrator(created.orchestrator);
            chat.orchestratorName = created.orchestrator.name || orchestratorName || 'Site Manager';
        }
        chat.assistantId = created.assistant?.id || null;
        chat.assistantLabel = created.assistant?.name || orchestratorName || 'Site Manager';
        const loaded = await api.get(`/conversations/${id}/messages`);
        chat.messages = annotateMessages(loaded.messages || []);
        chat.setConversation(id);
        await refreshJob(id);
        chat.status = 'open';
        await scrollToEnd(true);
    } catch (e) {
        chat.error = explainApiError(e);
        chat.status = 'error';
    } finally {
        chat.loading = false;
    }
}

async function openAssistant(assistantId, assistantName) {
    if (!assistantId) {
        return;
    }
    chat.error = '';
    chat.loading = true;
    chat.messages = [];
    chat.assistantId = assistantId;
    chat.pathId = null;
    chat.orchestratorId = null;
    chat.orchestratorName = '';
    chat.assistantLabel = assistantName || chat.assistantLabel || 'Assistant';
    chat.active = true;
    chat.status = 'starting';
    pinned.value = true;
    try {
        const created = await api.post(`/conversations/assistant/${assistantId}/start`, {});
        const id = created.conversation_id || created.conversation?.id;
        if (!id) {
            throw new Error('Could not start conversation');
        }
        const loaded = await api.get(`/conversations/${id}/messages`);
        chat.messages = annotateMessages(loaded.messages || []);
        chat.setConversation(id);
        chat.status = 'open';
        await scrollToEnd(true);
    } catch (e) {
        chat.error = explainApiError(e);
        chat.status = 'error';
    } finally {
        chat.loading = false;
    }
}

async function openPath(pathId, pathName) {
    if (!pathId) {
        return;
    }
    const row = paths.value.find((p) => String(p.id) === String(pathId));
    chat.error = '';
    chat.messages = [];
    chat.pathId = pathId;
    chat.assistantId = null;
    chat.orchestratorId = null;
    chat.orchestratorName = '';
    chat.assistantLabel = pathName || row?.name || 'Conversation path';
    chat.active = true;
    pinned.value = true;
    if (row && !row.chat_capable) {
        chat.conversationId = null;
        chat.status = 'idle';
        chat.error = 'This conversation path has no assistant node, so it cannot run as text chat.';
        return;
    }
    chat.loading = true;
    chat.status = 'starting';
    try {
        const created = await api.post(`/conversations/path/${pathId}/start`, {});
        const id = created.conversation_id || created.conversation?.id;
        if (!id) {
            throw new Error('Could not start path chat');
        }
        chat.messages = annotateMessages(created.messages || []);
        if (!chat.messages.length) {
            const loaded = await api.get(`/conversations/${id}/messages`);
            chat.messages = annotateMessages(loaded.messages || []);
        }
        chat.setConversation(id);
        chat.status = 'open';
        await scrollToEnd(true);
    } catch (e) {
        chat.error = explainApiError(e);
        chat.status = 'error';
    } finally {
        chat.loading = false;
    }
}

async function refreshJob(conversationId) {
    if (!conversationId) {
        chat.setAiJob(null);
        return;
    }
    try {
        const detail = await api.get(`/conversations/${conversationId}`);
        chat.setAiJob(detail.ai_job);
    } catch {
        /* job checklist is optional */
    }
}

async function loadConversation(conversationId) {
    if (!conversationId) {
        return;
    }
    chat.error = '';
    chat.loading = true;
    pinned.value = true;
    try {
        const [detail, loaded] = await Promise.all([
            api.get(`/conversations/${conversationId}`),
            api.get(`/conversations/${conversationId}/messages`),
        ]);
        chat.setConversation(conversationId, detail.type);
        chat.signalRelay = Boolean(detail.signal_relay);
        chat.assistantLabel = detail.assistant || (detail.type === 'teleprompter' ? (detail.title || 'Teleprompter') : chat.assistantLabel) || 'Assistant';
        if (detail.conversation_path_id) {
            chat.pathId = detail.conversation_path_id;
        }
        if (detail.assistant_id) {
            chat.assistantId = detail.assistant_id;
        }
        if (detail.orchestrator_id) {
            chat.orchestratorId = detail.orchestrator_id;
            chat.orchestratorName = detail.orchestrator?.name || chat.orchestratorName || 'Site Manager';
            const known = orchestrators.value.find((row) => String(row.id) === String(detail.orchestrator_id));
            if (!known?.departments) {
                try {
                    const orch = await api.get(`/orchestrators/${detail.orchestrator_id}`);
                    mergeOrchestrator(orch);
                } catch {
                    /* roster is optional */
                }
            }
        } else {
            chat.orchestratorId = null;
            chat.orchestratorName = '';
        }
        chat.messages = annotateMessages(loaded.messages || []);
        chat.setAiJob(detail.ai_job);
        if (isMobile.value && (chat.messages || []).some((row) => approvalFromTool(row.content)?.pending)) {
            await approvals.refresh();
            approvals.presentIfNeeded();
        }
        await scrollToEnd(true);
    } catch (e) {
        chat.error = explainApiError(e);
        chat.status = 'error';
    } finally {
        chat.loading = false;
    }
}

function applyStreamEvent(event, assistantIndex) {
    if (event.job) {
        chat.setAiJob(event.job);
    }
    if (event.type === 'status') {
        streamStatus.value = event.message || 'Working…';
        return assistantIndex;
    }
    if (event.type === 'job') {
        chat.setAiJob(event.job);
        return assistantIndex;
    }
    if (event.type === 'assistant' && event.assistant) {
        chat.applyAssistant(event.assistant);
        if (assistantIndex >= 0) {
            const msgs = chat.messages.slice();
            msgs[assistantIndex] = { ...msgs[assistantIndex], streaming: false };
            chat.messages = msgs;
        }
        return -1;
    }
    if (event.type === 'delta') {
        streamStatus.value = '';
        if (assistantIndex < 0) {
            chat.messages = [...chat.messages, {
                role: 'assistant',
                content: event.content || '',
                streaming: true,
            }];
            assistantIndex = chat.messages.length - 1;
        } else {
            const msgs = chat.messages.slice();
            msgs[assistantIndex] = {
                ...msgs[assistantIndex],
                content: (msgs[assistantIndex].content || '') + (event.content || ''),
            };
            chat.messages = msgs;
        }
        scrollToEnd();
        return assistantIndex;
    }
    if (event.type === 'tool' && event.message) {
        chat.messages = [...chat.messages, event.message];
        notePendingApproval(event.message);
        const live = displayFromTool(event.message.content);
        if (live) {
            display.apply(live);
        }
        if (event.assistant) {
            chat.applyAssistant(event.assistant);
        }
        if (event.layout === 'easy' || event.navigate) {
            chat.setEasyLayout(event.navigate || chat.workspacePath);
        }
        scrollToEnd();
        return assistantIndex;
    }
    if (event.type === 'error') {
        chat.error = tokenBudgetMessage(event) || event.error || 'Stream failed';
        return assistantIndex;
    }
    if (event.type === 'done' && assistantIndex >= 0) {
        const msgs = chat.messages.slice();
        msgs[assistantIndex] = { ...msgs[assistantIndex], streaming: false };
        chat.messages = msgs;
    }
    return assistantIndex;
}

async function beginCall() {
    if (!chat.conversationId) {
        const ok = await ensureLiveConversation();
        if (!ok) {
            return;
        }
    }
    await chat.startCall();
}

async function send(text) {
    const body = String(text ?? chat.draft).trim();
    if (isReadOnly.value || !body || chat.sending || chat.voiceStatus === 'listening' || chat.voiceStatus === 'connecting') {
        return;
    }
    if (!chat.conversationId) {
        const ok = await ensureLiveConversation();
        if (!ok) {
            return;
        }
    }
    chat.error = '';
    chat.sending = true;
    chat.draft = '';
    pinned.value = true;
    streamStatus.value = 'Thinking…';
    chat.messages = [...chat.messages, { role: 'user', content: body }];
    await scrollToEnd(true);
    abortCtl.value = new AbortController();
    chat.abort = abortCtl.value;
    let assistantIndex = -1;
    try {
        await api.streamSse(`/conversations/${chat.conversationId}/messages/stream`, { message: body }, {
            signal: abortCtl.value.signal,
            onEvent(event) {
                assistantIndex = applyStreamEvent(event, assistantIndex);
            },
        });
    } catch (e) {
        if (e.name === 'AbortError') {
            return;
        }
        if (e.status === 404) {
            try {
                const data = await api.post(`/conversations/${chat.conversationId}/messages`, { message: body });
                if (Array.isArray(data.messages)) {
                    chat.messages = annotateMessages(data.messages);
                } else if (data.message) {
                    chat.messages = [...chat.messages, { role: 'assistant', content: data.message }];
                }
            } catch (fallbackError) {
                chat.error = explainApiError(fallbackError);
                chat.draft = body;
            }
        } else {
            chat.error = explainApiError(e);
            chat.draft = body;
        }
    } finally {
        abortCtl.value = null;
        chat.abort = null;
        chat.sending = false;
        streamStatus.value = '';
        await scrollToEnd(true);
    }
}

function stop() {
    abortCtl.value?.abort();
    abortCtl.value = null;
    chat.abort = null;
    chat.sending = false;
    streamStatus.value = '';
}

async function continueJob() {
    if (isReadOnly.value || !chat.conversationId || chat.sending || chat.voiceStatus === 'listening' || chat.voiceStatus === 'connecting') {
        return;
    }
    chat.error = '';
    chat.sending = true;
    streamStatus.value = 'Continuing job…';
    abortCtl.value = new AbortController();
    chat.abort = abortCtl.value;
    let assistantIndex = -1;
    try {
        await api.streamSse(`/conversations/${chat.conversationId}/messages/stream`, { continue_job: true }, {
            signal: abortCtl.value.signal,
            onEvent(event) {
                assistantIndex = applyStreamEvent(event, assistantIndex);
            },
        });
    } catch (e) {
        if (e.name === 'AbortError') {
            return;
        }
        chat.error = explainApiError(e);
    } finally {
        abortCtl.value = null;
        chat.abort = null;
        chat.sending = false;
        streamStatus.value = '';
        await scrollToEnd(true);
    }
}

async function cancelJob() {
    if (!chat.conversationId || !chat.aiJob?.id) {
        return;
    }
    try {
        const data = await api.post(`/conversations/${chat.conversationId}/ai-jobs/${chat.aiJob.id}/cancel`);
        chat.setAiJob(data.data || data.ai_job || chat.aiJob);
    } catch (e) {
        chat.error = explainApiError(e);
    }
}

let lastContinuedApprovalId = null;
function onApprovalResolved(payload) {
    easy.bumped();
    if (payload?.ai_job) {
        chat.setAiJob(payload.ai_job);
    }
    if (!payload?.continue_job || payload.status !== 'approved') {
        return;
    }
    const convId = payload.conversation_id || payload.row?.conversation_id;
    if (convId && chat.conversationId && String(convId) !== String(chat.conversationId)) {
        return;
    }
    if (payload.id != null && lastContinuedApprovalId === payload.id) {
        return;
    }
    if (payload.id != null) {
        lastContinuedApprovalId = payload.id;
    }
    continueJob();
}

function restart() {
    if (chat.sending) {
        stop();
    }
    if (visibleMessages.value.length && !window.confirm('Start a new chat with the same assistant?')) {
        return;
    }
    chat.restart();
}

async function attachFiles(event) {
    const files = [...(event.target.files || [])];
    event.target.value = '';
    if (!files.length) {
        return;
    }
    const chunks = [];
    for (const file of files) {
        if (file.size > 200000) {
            chat.error = `${file.name} is larger than 200 KB.`;
            continue;
        }
        const textLike = /^text\/|json|javascript|csv/.test(file.type)
            || /\.(txt|md|json|csv|php|js|ts|vue|html|css)$/i.test(file.name);
        if (textLike) {
            chunks.push(`\n\n[file: ${file.name}]\n${await file.text()}`);
        } else {
            chunks.push(`\n\n[attached: ${file.name} (${file.type || 'file'}, ${file.size} bytes)]`);
        }
    }
    chat.draft = `${chat.draft || ''}${chunks.join('')}`;
}

function bubbleClass(role, row = {}) {
    const r = String(role || '').toLowerCase();
    const extras = row.streaming ? ' streaming' : '';
    if (r === 'user') {
        return `rb-bubble me${extras}`;
    }
    if (r === 'tool') {
        return `rb-bubble tool${extras}`;
    }
    return `rb-bubble them${extras}`;
}

function displayInfo(row) {
    return displayFromTool(row.content);
}

function toolInfo(row) {
    return parseToolMessage(row.content);
}

function openLiveDisplay(row) {
    const live = displayFromTool(row.content);
    if (live) {
        display.apply(live);
        if (isMobile.value) {
            router.push(`/displays/${live.id}`);
        }
    }
}

function toolApproval(row) {
    return approvalFromTool(row.content);
}

async function notePendingApproval(row) {
    if (!approvalFromTool(row?.content)) {
        return;
    }
    await approvals.refresh();
    if (isMobile.value) {
        approvals.presentIfNeeded();
    }
}

function copyMessage(row) {
    const text = String(row.role).toLowerCase() === 'tool'
        ? prettyJson(parseToolMessage(row.content).result)
        : messageText(row);
    navigator.clipboard?.writeText(text);
}

async function ensureLiveConversation() {
    if (chat.conversationId) {
        return true;
    }
    if (chat.pathId) {
        await openPath(chat.pathId, chat.assistantLabel);
    } else if (chat.orchestratorId) {
        await openOrchestrator(chat.orchestratorId, chat.orchestratorName || chat.assistantLabel);
    } else if (chat.assistantId) {
        await openAssistant(chat.assistantId, chat.assistantLabel);
    } else {
        await startDefaultOrchestrator();
        if (chat.orchestratorId) {
            await openOrchestrator(chat.orchestratorId, chat.orchestratorName || chat.assistantLabel);
        }
    }
    return Boolean(chat.conversationId);
}

async function ensureSession() {
    if (route.query.conversation && route.query.conversation !== chat.conversationId) {
        await loadConversation(route.query.conversation);
        return;
    }
    if (chat.conversationId) {
        if (!chat.messages.length) {
            await loadConversation(chat.conversationId);
        } else {
            await scrollToEnd(true);
        }
        chat.pickerOpen = false;
        return;
    }
    if (chat.orchestratorId || chat.assistantId || chat.pathId) {
        chat.pickerOpen = false;
        chat.status = 'open';
        return;
    }
    await startDefaultOrchestrator();
}

watch(() => chat.assistantId, () => {
    showAllTools.value = false;
});

watch(
    () => chat.conversationId,
    async (conversationId, previous) => {
        if (chat.minimized || chat.layoutMode === 'easy') {
            return;
        }
        if (conversationId && conversationId !== previous && !chat.messages.length) {
            await loadConversation(conversationId);
        }
    }
);

watch(() => chat.restartKey, async (key) => {
    if (!key || chat.minimized) {
        return;
    }
    if (chat.orchestratorId) {
        await openOrchestrator(chat.orchestratorId, chat.orchestratorName || chat.assistantLabel);
        return;
    }
    if (chat.pathId) {
        await openPath(chat.pathId, chat.assistantLabel);
        return;
    }
    if (chat.assistantId) {
        await openAssistant(chat.assistantId, chat.assistantLabel);
    }
});

watch(() => visibleMessages.value.length, () => {
    if (pinned.value) {
        scrollToEnd();
    }
});

watch(() => (chat.messages || []).map((row) => {
    const info = approvalFromTool(row?.content);
    return info?.pending ? info.id : '';
}).filter(Boolean).join(','), async (ids) => {
    if (!isMobile.value || !ids) {
        return;
    }
    await approvals.refresh();
    approvals.presentIfNeeded();
});

watch(() => approvals.lastDecision, (payload) => {
    if (!payload) {
        return;
    }
    onApprovalResolved(payload);
});

onMounted(async () => {
    chat.minimized = false;
    try {
        await withLoad(loadLists);
        await ensureSession();
        if (chat.wantDefaultOrchestrator) {
            chat.wantDefaultOrchestrator = false;
            if (!chat.hasSession) {
                await startDefaultOrchestrator();
            }
        }
    } catch (e) {
        chat.error = e.message;
    }
});

watch(() => chat.wantDefaultOrchestrator, async (want) => {
    if (!want || chat.minimized || chat.layoutMode === 'easy') {
        return;
    }
    if (!orchestrators.value.length) {
        try {
            await loadLists();
        } catch (e) {
            chat.error = e.message;
            return;
        }
    }
    chat.wantDefaultOrchestrator = false;
    if (!chat.hasSession) {
        await startDefaultOrchestrator();
    }
});

function stopSignalPoll() {
    if (signalTimer) {
        clearInterval(signalTimer);
        signalTimer = null;
    }
}

function startSignalPoll() {
    stopSignalPoll();
    if (!chat.signalRelay || !chat.conversationId) {
        return;
    }
    signalTimer = setInterval(() => {
        chat.pollSignalThread();
    }, 3000);
}

watch(() => [chat.signalRelay, chat.conversationId], startSignalPoll);

async function toggleSignal() {
    if (!chat.conversationId || signalBusy.value) {
        return;
    }
    signalBusy.value = true;
    chat.error = '';
    try {
        const data = await api.post(`/conversations/${chat.conversationId}/signal-relay`, {
            attached: !chat.signalRelay,
        });
        chat.signalRelay = Boolean(data.signal_relay);
    } catch (e) {
        chat.error = e.message || 'Could not change the Signal room.';
    } finally {
        signalBusy.value = false;
    }
}

async function signOut() {
    chat.stopCall();
    await session.logout();
    router.push({ name: 'login', query: { redirect: '/mobile' } });
}

onBeforeUnmount(() => {
    stopSignalPoll();
    // Easy layout navigates away from /chat on purpose — keep the panel open.
    if (chat.layoutMode === 'easy' || route.meta.mobile) {
        return;
    }
    if (chat.active && (chat.conversationId || chat.assistantId || chat.pathId || chat.orchestratorId)) {
        chat.minimized = true;
        chat.pickerOpen = false;
    }
});
</script>

<template>
    <div class="rb-chat" :class="{ 'has-display': display.open && display.current && !isMobile }">
        <section class="rb-chat-thread">
            <header class="rb-chat-head">
                <div>
                    <h1>{{ threadTitle }}</h1>
                    <p class="rb-muted">
                        {{ chat.hasSession ? threadKind : (defaultOrchestrator()?.name || 'Site Manager') }}
                    </p>
                    <p v-if="chat.signalRelay" class="rb-muted">RichBot9000Admin is attached to this chat.</p>
                    <p v-if="roster.length" class="rb-roster">
                        <span
                            v-for="row in roster"
                            :key="row.id"
                            class="rb-pill"
                            :class="{ on: String(row.id) === String(chat.assistantId), ok: row.role === 'main' }"
                            :title="row.role === 'main' ? 'Main assistant' : row.name"
                        >{{ row.name }}{{ row.role === 'main' ? ' · main' : '' }}</span>
                    </p>
                    <p v-if="!isMobile && !roster.length && assistantTools.length" class="rb-tool-line">
                        <span v-for="tool in shownAssistantTools" :key="tool.id" class="rb-pill" :title="tool.name">{{ tool.name }}</span>
                        <button
                            v-if="hiddenToolCount"
                            class="rb-btn ghost sm"
                            type="button"
                            @click="showAllTools = true"
                        >+{{ hiddenToolCount }} more</button>
                    </p>
                    <JobChecklist :job="chat.aiJob" @cancel="cancelJob" />
                </div>
                <div class="rb-row-actions">
                    <button
                        v-if="isMobile"
                        class="rb-btn sm"
                        type="button"
                        @click="approvals.showQueue()"
                    >{{ approvals.pending ? `${approvals.pending} approval${approvals.pending === 1 ? '' : 's'}` : 'Approvals' }}</button>
                    <button
                        v-if="chat.conversationId && !isReadOnly"
                        class="rb-btn ghost sm"
                        type="button"
                        :disabled="signalBusy"
                        @click="toggleSignal"
                    >{{ chat.signalRelay ? 'Detach Signal room' : 'Attach Signal room' }}</button>
                    <button v-if="chat.hasSession" class="rb-btn ghost sm" type="button" @click="restart">Restart</button>
                    <button
                        v-if="!isMobile && chat.active && chat.layoutMode !== 'easy'"
                        class="rb-btn ghost sm"
                        type="button"
                        @click="chat.setEasyLayout(chat.workspacePath || '/')"
                    >Easy layout</button>
                    <button
                        v-if="!isMobile && chat.active && chat.layoutMode === 'easy'"
                        class="rb-btn ghost sm"
                        type="button"
                        @click="chat.setFullLayout()"
                    >Full chat</button>
                    <button v-if="!isMobile" class="rb-btn ghost sm" type="button" @click="chat.openPicker()">Switch</button>
                    <button v-if="!isMobile && chat.active" class="rb-btn ghost sm" type="button" @click="chat.minimize()">Minimize</button>
                    <button v-if="!isMobile && chat.active" class="rb-btn ghost sm" type="button" @click="chat.hangup()">Close</button>
                    <button v-if="isMobile" class="rb-btn ghost sm" type="button" @click="signOut">Sign out</button>
                </div>
            </header>
            <p v-if="chat.error || chat.voiceError" class="rb-error" style="margin:0.5rem 1rem 0">
                {{ chat.error || chat.voiceError }}
                <RouterLink
                    v-if="String(chat.error || chat.voiceError).includes('paused')"
                    to="/usage"
                >Buy tokens</RouterLink>
            </p>
            <div ref="logEl" class="rb-chat-log" @scroll.passive="onLogScroll">
                <p v-if="!chat.conversationId && !chat.loading && !chat.error" class="rb-empty">Type a message to start {{ chat.orchestratorName || chat.assistantLabel || defaultOrchestrator()?.name || 'Site Manager' }}.</p>
                <LoadingState v-else-if="chat.loading" label="Starting…" />
                <div v-for="(row, idx) in visibleMessages" :key="row.id || idx" :class="bubbleClass(row.role, row)">
                    <div class="rb-bubble-meta">
                        <small>{{ row.role }}{{ messageSource(row) === 'voice' ? ' · voice' : '' }}</small>
                        <button class="rb-copy" type="button" @click="copyMessage(row)">Copy</button>
                    </div>
                    <template v-if="String(row.role).toLowerCase() === 'tool'">
                        <template v-if="toolApproval(row)">
                            <ApprovalPrompt
                                :approval-id="toolApproval(row).id"
                                :tool-name="toolApproval(row).tool"
                                :arguments="toolApproval(row).arguments"
                                :message="toolApproval(row).message"
                                @resolved="onApprovalResolved"
                            />
                        </template>
                        <template v-else-if="displayInfo(row)">
                            <strong>Live display · {{ displayInfo(row).name }}</strong>
                            <p class="rb-muted" style="margin:0.35rem 0 0.5rem">HTML is on the screen. It is not dumped in this chat.</p>
                            <div class="rb-row-actions">
                                <button class="rb-btn sm" type="button" @click="openLiveDisplay(row)">Show on screen</button>
                                <RouterLink v-if="displayInfo(row).id" class="rb-btn ghost sm" :to="`/displays/${displayInfo(row).id}`">Open page</RouterLink>
                            </div>
                        </template>
                        <template v-else>
                            <strong>{{ toolInfo(row).name }}</strong>
                            <pre class="rb-md-pre">{{ prettyJson(toolInfo(row).result) }}</pre>
                        </template>
                    </template>
                    <div v-else class="rb-md" v-html="renderMarkdown(messageText(row))"></div>
                </div>
                <p v-if="chat.sending && streamStatus" class="rb-muted">{{ streamStatus }}</p>
                <p v-else-if="chat.voiceStatus === 'connecting'" class="rb-muted">Connecting microphone…</p>
                <p v-else-if="chat.voiceStatus === 'listening'" class="rb-muted">Listening… speak now</p>
            </div>
            <button v-if="!pinned && chat.conversationId" class="rb-btn sm rb-jump" type="button" @click="snapToLatest">Latest</button>
            <ChatComposer
                v-if="!isReadOnly"
                v-model="chat.draft"
                :attach="!isMobile"
                :disabled="chat.loading"
                :sending="chat.sending"
                :can-send="canCompose"
                :can-call="canCompose"
                :call-status="chat.voiceStatus"
                :placeholder="chat.voiceStatus === 'listening' ? 'Hang up to type.' : 'Type a message…'"
                @send="send"
                @stop="stop"
                @call="beginCall"
                @hangup="chat.stopCall()"
                @attach="attachFiles"
                @error="chat.error = $event"
            />
            <p v-if="isReadOnly" class="rb-muted" style="margin:0.75rem 1rem">This teleprompter session is a transcript. You cannot send messages here.</p>
            <p v-else-if="composerHint && (!chat.conversationId || chat.voiceStatus === 'listening' || chat.voiceStatus === 'connecting')" class="rb-muted" style="margin:0.35rem 1rem 0">{{ composerHint }}</p>
        </section>
        <aside v-show="display.open && display.current && !isMobile" class="rb-chat-display">
            <div class="rb-display-stage-head">
                <strong>{{ display.current?.name || 'Live display' }}</strong>
                <div class="rb-row-actions">
                    <RouterLink v-if="display.current?.id" class="rb-btn ghost sm" :to="`/displays/${display.current.id}`">Page</RouterLink>
                    <button class="rb-btn ghost sm" type="button" @click="display.dismiss()">Hide</button>
                </div>
            </div>
            <DisplayFrame :html="display.current?.html || ''" :title="display.current?.name || 'Live display'" />
        </aside>
        <ChatPicker
            v-if="chat.pickerOpen && !isMobile"
            :assistants="assistants"
            :paths="paths"
            :recent="recent"
            :orchestrators="orchestrators"
            :loading="listsLoading"
            :tab="chat.pickerTab"
            :interactive-only="interactiveOnly"
            @update:tab="chat.pickerTab = $event"
            @update:interactiveOnly="interactiveOnly = $event"
            @pick-orchestrator="chat.startOrchestrator($event.id, $event.name, $event.primary_assistant?.id, $event.primary_assistant?.name)"
            @pick-assistant="chat.start($event.id, $event.name)"
            @pick-path="chat.startPath($event.id, $event.name)"
            @pick-recent="chat.openConversation($event.id, $event.assistant_name)"
            @dismiss="chat.closePicker()"
        />
    </div>
</template>
