<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { api } from '../api/client';
import { annotateMessages, asList, messageSource, messageText, parseToolMessage, approvalFromTool, renderMarkdown } from '../format';
import { useChatStore } from '../stores/chat';
import { useEasyModeStore } from '../stores/easyMode';
import ChatComposer from './ChatComposer.vue';
import ApprovalPrompt from './ApprovalPrompt.vue';
import JobChecklist from './JobChecklist.vue';
import FormModal from './FormModal.vue';
import { confirmCopy } from '../confirmCopy';
import { useCallStore } from '../stores/call';
import { unlockAudio } from '../voiceClient';

const chat = useChatStore();
const easy = useEasyModeStore();
const call = useCallStore();
const logEl = ref(null);
const streamStatus = ref('');
const abortCtl = ref(null);
const starting = ref(false);
const sendConfirm = ref(null);

const visibleMessages = computed(() => (chat.messages || []).filter((m) => {
    const role = String(m.role || '').toLowerCase();
    return role === 'user' || role === 'assistant' || role === 'tool';
}).slice(-12));

const inCall = computed(() => chat.voiceStatus === 'listening' || chat.voiceStatus === 'connecting');

async function scrollToEnd() {
    await nextTick();
    if (logEl.value) {
        logEl.value.scrollTop = logEl.value.scrollHeight;
    }
}

watch(() => chat.messages.length, () => scrollToEnd());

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
        openSendConfirm(event.message);
        if (event.assistant) {
            chat.applyAssistant(event.assistant);
        }
        if (event.layout === 'easy' || event.navigate) {
            chat.setEasyLayout(event.navigate || chat.workspacePath);
        } else if (event.navigate) {
            chat.workspacePath = event.navigate;
        }
        scrollToEnd();
        return assistantIndex;
    }
    if (event.type === 'error') {
        chat.error = event.error || 'Stream failed';
        return assistantIndex;
    }
    if (event.type === 'done' && assistantIndex >= 0) {
        const msgs = chat.messages.slice();
        msgs[assistantIndex] = { ...msgs[assistantIndex], streaming: false };
        chat.messages = msgs;
    }
    return assistantIndex;
}

function stop() {
    abortCtl.value?.abort();
    abortCtl.value = null;
    chat.abort = null;
    chat.sending = false;
    streamStatus.value = '';
}

function openSendConfirm(message) {
    const parsed = parseToolMessage(message?.content);
    const payload = parsed.result && typeof parsed.result === 'object' ? parsed.result : {};
    const token = payload.confirm_token;
    if (!payload.needs_delete_confirm || !token || sendConfirm.value?.token === token) {
        return;
    }
    const copy = confirmCopy(parsed.name, parsed.args || {});
    sendConfirm.value = {
        token,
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

async function decideSend(decision) {
    const pending = sendConfirm.value;
    if (!pending || pending.acting || !chat.conversationId) {
        return;
    }
    sendConfirm.value = { ...pending, acting: true, error: '' };
    try {
        const data = await api.post('/easy-mode/confirm-delete', {
            conversation_id: chat.conversationId,
            token: pending.token,
            decision: decision === 'cancel' ? 'cancel' : (pending.decision || 'send'),
        });
        if (data.message) {
            const rows = chat.messages.slice();
            const idx = rows.findIndex((row) => String(row.id) === String(pending.messageId) || parseToolMessage(row.content).result?.confirm_token === pending.token);
            if (idx >= 0) {
                rows[idx] = data.message;
                chat.messages = rows;
            }
        }
        sendConfirm.value = null;
        if (data.job) {
            chat.setAiJob(data.job);
        }
        if (data.assistant_message) {
            chat.messages = [...chat.messages, data.assistant_message];
        }
        const parsed = parseToolMessage(data.message?.content);
        const startedCall = decision !== 'cancel'
            && (parsed.name === 'call_start' || parsed.name === 'call_survey_oneshot' || parsed.name === 'contact_start_opt_in')
            && parsed.result?.success !== false;
        if (startedCall) {
            await showStartedCall(parsed.result || {});
            return;
        }
        if (decision !== 'cancel') {
            await continueJob();
        }
    } catch (e) {
        sendConfirm.value = {
            ...pending,
            acting: false,
            error: e.data?.message || e.message || 'That confirmation did not finish.',
        };
    }
}

function toolApproval(row) {
    return approvalFromTool(row.content);
}

function toolInfo(row) {
    return parseToolMessage(row.content);
}

async function send(text) {
    const body = String(text ?? chat.draft).trim();
    if (!body || !chat.conversationId || chat.sending || inCall.value) {
        return;
    }
    chat.error = '';
    chat.sending = true;
    chat.draft = '';
    streamStatus.value = 'Thinking…';
    chat.messages = [...chat.messages, { role: 'user', content: body }];
    await scrollToEnd();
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
        chat.error = e.data?.error || e.message;
        chat.draft = body;
    } finally {
        abortCtl.value = null;
        chat.abort = null;
        chat.sending = false;
        streamStatus.value = '';
        await scrollToEnd();
    }
}

async function showStartedCall(payload) {
    const data = payload.data && typeof payload.data === 'object' ? payload.data : payload;
    const info = (data.ticket || data.room) ? data : payload;
    if (!info.ticket && !info.room) {
        return;
    }
    try {
        await unlockAudio();
        await call.adopt(info, 'Call', {
            join: info.join !== false && payload.join !== false,
            talk: Boolean(info.talk || payload.talk),
            summary: info.summary || payload.summary || 'Call',
        });
    } catch (e) {
        chat.error = e.message || 'Call started, but this browser could not join.';
    }
    chat.setEasyLayout('/bare-call');
}

async function continueJob() {
    if (!chat.conversationId || chat.sending || inCall.value) {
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
        chat.error = e.data?.error || e.message;
    } finally {
        abortCtl.value = null;
        chat.abort = null;
        chat.sending = false;
        streamStatus.value = '';
        await scrollToEnd();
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
        chat.error = e.data?.error || e.message;
    }
}

function onApprovalResolved(payload) {
    easy.bumped();
    if (payload?.ai_job) {
        chat.setAiJob(payload.ai_job);
    }
    if (payload?.continue_job && payload.status === 'approved') {
        continueJob();
    }
}

async function ensureSession() {
    if (chat.conversationId) {
        if (!chat.messages.length) {
            try {
                const loaded = await api.get(`/conversations/${chat.conversationId}/messages`);
                chat.messages = annotateMessages(loaded.messages || []);
            } catch {
                /* keep the empty log */
            }
        }
        return;
    }
    if (starting.value) {
        return;
    }
    starting.value = true;
    chat.loading = true;
    chat.error = '';
    try {
        const orch = await api.get('/orchestrators');
        const rows = asList(orch, ['orchestrators']);
        const row = rows.find((item) => item.is_default)
            || rows.find((item) => item.slug === 'site-manager')
            || rows[0]
            || null;
        if (!row?.id) {
            chat.error = 'No Site Manager is set up for this account.';
            return;
        }
        chat.orchestratorId = row.id;
        chat.orchestratorName = row.name || 'Site Manager';
        chat.assistantId = row.primary_assistant?.id || null;
        chat.assistantLabel = row.primary_assistant?.name || row.name || 'Site Manager';
        const created = await api.post(`/conversations/orchestrator/${row.id}/start`, {});
        const id = created.conversation_id || created.conversation?.id;
        if (!id) {
            throw new Error('Could not start orchestrator');
        }
        if (created.orchestrator?.name) {
            chat.orchestratorName = created.orchestrator.name;
        }
        chat.assistantId = created.assistant?.id || chat.assistantId;
        chat.assistantLabel = created.assistant?.name || chat.assistantLabel;
        chat.setConversation(id, created.conversation?.type);
        const loaded = await api.get(`/conversations/${id}/messages`);
        chat.messages = annotateMessages(loaded.messages || []);
    } catch (e) {
        chat.error = e.data?.error || e.message || 'Could not start Easy mode.';
    } finally {
        chat.loading = false;
        starting.value = false;
    }
}

onMounted(() => {
    ensureSession();
});

watch(() => chat.isEasyLayout, (on) => {
    if (on && !chat.conversationId) {
        ensureSession();
    }
});

watch(() => chat.restartKey, (key) => {
    if (key && chat.isEasyLayout) {
        ensureSession();
    }
});
</script>

<template>
    <section class="rb-orch-panel">
        <header class="rb-orch-panel-head">
            <div>
                <strong>{{ chat.orchestratorName || chat.assistantLabel || 'Site Manager' }}</strong>
                <span class="rb-muted">
                    · {{ inCall ? `on a call with ${chat.assistantLabel || 'assistant'}` : (chat.assistantLabel && chat.assistantLabel !== chat.orchestratorName ? `talking to ${chat.assistantLabel}` : 'main assistant') }}
                </span>
            </div>
            <div class="rb-row-actions">
                <button class="rb-btn sm ghost" type="button" @click="chat.setFullLayout()">Full chat</button>
                <button class="rb-btn sm ghost" type="button" @click="chat.minimize()">Minimize</button>
                <button class="rb-btn sm danger" type="button" @click="chat.hangup()">Close</button>
            </div>
        </header>
        <JobChecklist compact :job="chat.aiJob" @cancel="cancelJob" />
        <p v-if="chat.error || chat.voiceError" class="rb-error" style="margin:0.35rem 0.75rem 0">{{ chat.error || chat.voiceError }}</p>
        <div ref="logEl" class="rb-orch-panel-log">
            <div v-for="(row, idx) in visibleMessages" :key="row.id || idx" :class="['rb-bubble', String(row.role).toLowerCase() === 'user' ? 'me' : (String(row.role).toLowerCase() === 'tool' ? 'tool' : 'them')]">
                <small>{{ row.role }}{{ messageSource(row) === 'voice' ? ' · voice' : '' }}</small>
                <ApprovalPrompt
                    v-if="String(row.role).toLowerCase() === 'tool' && toolApproval(row)"
                    compact
                    :approval-id="toolApproval(row).id"
                    :tool-name="toolApproval(row).tool"
                    :arguments="toolApproval(row).arguments"
                    :message="toolApproval(row).message"
                    @resolved="onApprovalResolved"
                />
                <span v-else-if="String(row.role).toLowerCase() === 'tool'" class="rb-pill">{{ toolInfo(row).name }}</span>
                <div v-else class="rb-md" v-html="renderMarkdown(messageText(row))"></div>
            </div>
            <p v-if="chat.loading && !chat.conversationId" class="rb-muted">Starting {{ chat.orchestratorName || 'Site Manager' }}…</p>
            <p v-if="chat.sending && streamStatus" class="rb-muted">{{ streamStatus }}</p>
            <p v-else-if="chat.voiceStatus === 'connecting'" class="rb-muted">Connecting microphone…</p>
            <p v-else-if="chat.voiceStatus === 'listening'" class="rb-muted">Listening… speak now</p>
        </div>
        <FormModal v-if="sendConfirm" :title="sendConfirm.title || 'Confirm?'" @close="decideSend('cancel')">
            <p>{{ sendConfirm.summary }}</p>
            <p v-if="sendConfirm.detail" class="rb-muted" style="white-space:pre-wrap">{{ sendConfirm.detail }}</p>
            <p class="rb-muted">{{ sendConfirm.hint }}</p>
            <p v-if="sendConfirm.error" class="rb-error">{{ sendConfirm.error }}</p>
            <div class="rb-row-actions">
                <button class="rb-btn" type="button" :disabled="sendConfirm.acting" @click="decideSend(sendConfirm.decision)">{{ sendConfirm.label }}</button>
                <button class="rb-btn ghost" type="button" :disabled="sendConfirm.acting" @click="decideSend('cancel')">Cancel</button>
            </div>
        </FormModal>
        <ChatComposer
            compact
            v-model="chat.draft"
            placeholder="Ask Site Manager…"
            :rows="1"
            :sending="chat.sending"
            :can-send="Boolean(chat.conversationId)"
            :can-call="Boolean(chat.conversationId)"
            :call-status="chat.voiceStatus"
            @send="send"
            @stop="stop"
            @call="chat.startCall()"
            @hangup="chat.stopCall()"
            @error="chat.error = $event"
        />
    </section>
</template>
