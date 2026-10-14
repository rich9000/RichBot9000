<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { asList, relativeTime, snippet } from '../format';
import { useChatStore } from '../stores/chat';
import { useEasyModeStore } from '../stores/easyMode';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';

const route = useRoute();
const router = useRouter();
const chat = useChatStore();
const easy = useEasyModeStore();

const bot = ref(null);
const assistants = ref([]);
const error = ref('');
const loading = ref(true);
const running = ref(false);
const saving = ref(false);
const triggerOut = ref('');
const selectedId = ref('');
const messages = ref([]);
const showStatus = ref(false);
const showAssistant = ref(false);
const showSchedule = ref(false);
const showPrompt = ref(false);
const showPromptInfo = ref(false);

const statusForm = reactive({ is_active: false });
const assistantForm = reactive({ assistant_id: '', type: 'assistant' });
const scheduleForm = reactive({ next_run_at: '', schedule: '', is_repeating: false });
const promptForm = reactive({ name: '', description: '', prompt: '' });

const lastResult = computed(() => bot.value?.last_result || bot.value?.scheduling_metadata?.last_result || null);
const runs = computed(() => bot.value?.runs || []);

const visibleMessages = computed(() => messages.value.filter((m) => {
    const role = String(m.role || '').toLowerCase();
    return role === 'user' || role === 'assistant' || role === 'system';
}));

function toLocalInput(value) {
    if (!value) {
        return '';
    }
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return String(value).slice(0, 16);
    }
    const pad = (n) => String(n).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

async function load() {
    const [data, a] = await Promise.all([
        api.get(`/scheduled-cronbots/${route.params.id}`),
        api.get('/me/assistants').catch(() => ({ assistants: [] })),
    ]);
    bot.value = data;
    assistants.value = asList(a, ['assistants']);
    easy.setTitle(data.name || '');
    const preferred = lastResult.value?.conversation_id || runs.value[0]?.id || '';
    selectedId.value = preferred ? String(preferred) : '';
}

async function loadMessages(id) {
    if (!id) {
        messages.value = [];
        return;
    }
    try {
        const data = await api.get(`/conversations/${id}/messages`);
        messages.value = data.messages || [];
    } catch (e) {
        messages.value = [];
    }
}

onMounted(async () => {
    try {
        await load();
        await loadMessages(selectedId.value);
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        loading.value = false;
    }
});

watch(selectedId, (id) => {
    loadMessages(id);
});

watch(() => easy.revision, () => {
    if (!route.params.id) {
        return;
    }
    load().then(() => loadMessages(selectedId.value)).catch((e) => { error.value = e.data?.message || e.message; });
});

watch(() => String(route.params.id || ''), () => {
    if (!route.params.id) {
        return;
    }
    load().then(() => loadMessages(selectedId.value)).catch((e) => { error.value = e.data?.message || e.message; });
});

async function trigger() {
    error.value = '';
    running.value = true;
    try {
        const data = await api.post(`/scheduled-cronbots/${route.params.id}/trigger`, {});
        triggerOut.value = data.result?.output || JSON.stringify(data, null, 2);
        await load();
        await loadMessages(selectedId.value);
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        running.value = false;
    }
}

async function patch(payload) {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/scheduled-cronbots/${route.params.id}`, payload);
        await load();
        showStatus.value = false;
        showAssistant.value = false;
        showSchedule.value = false;
        showPrompt.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

function openStatus() {
    statusForm.is_active = Boolean(bot.value?.is_active);
    showStatus.value = true;
}

function openAssistant() {
    if (bot.value?.type === 'tool' || bot.value?.type === 'conversation_path') {
        router.push(`/cronbots/${route.params.id}/edit`);
        return;
    }
    assistantForm.type = bot.value?.type === 'conversation_path' ? 'conversation_path' : 'assistant';
    assistantForm.assistant_id = bot.value?.assistant_id ? String(bot.value.assistant_id) : '';
    showAssistant.value = true;
}
function openTarget() {
    return openAssistant();
}

function openSchedule() {
    scheduleForm.next_run_at = toLocalInput(bot.value?.next_run_at);
    scheduleForm.schedule = bot.value?.schedule || '';
    scheduleForm.is_repeating = Boolean(bot.value?.is_repeating);
    showSchedule.value = true;
}

function openPrompt() {
    promptForm.name = bot.value?.name || '';
    promptForm.description = bot.value?.description || '';
    promptForm.prompt = bot.value?.prompt || '';
    showPrompt.value = true;
}

async function saveStatus() {
    return patch({ is_active: statusForm.is_active });
}

async function saveAssistant() {
    return patch({
        assistant_id: assistantForm.assistant_id ? Number(assistantForm.assistant_id) : null,
        type: 'assistant',
        prompt: bot.value.prompt,
        next_run_at: bot.value.next_run_at,
        is_repeating: Boolean(bot.value.is_repeating),
        name: bot.value.name,
    });
}

async function saveSchedule() {
    return patch({
        next_run_at: scheduleForm.next_run_at,
        schedule: scheduleForm.schedule || null,
        is_repeating: scheduleForm.is_repeating,
        name: bot.value.name,
        prompt: bot.value.prompt,
        assistant_id: bot.value.assistant_id,
        type: bot.value.type,
    });
}

async function savePrompt() {
    return patch({
        name: promptForm.name,
        description: promptForm.description,
        prompt: promptForm.prompt,
        next_run_at: bot.value.next_run_at,
        assistant_id: bot.value.assistant_id,
        type: bot.value.type,
        is_repeating: Boolean(bot.value.is_repeating),
    });
}

async function remove() {
    if (!confirm('Delete this CronBot?')) {
        return;
    }
    try {
        await api.del(`/scheduled-cronbots/${route.params.id}`);
        router.push('/cronbots');
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

function bubbleClass(role) {
    const r = String(role || '').toLowerCase();
    if (r === 'user') {
        return 'rb-bubble me';
    }
    if (r === 'system') {
        return 'rb-bubble them';
    }
    return 'rb-bubble them';
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/cronbots">CronBots</RouterLink>
            <h1>
                {{ bot?.name || 'CronBot' }}
                <span v-if="bot" class="rb-pill" :class="bot.is_active ? 'ok' : 'bad'">{{ bot.is_active ? 'active' : 'paused' }}</span>
            </h1>
            <p class="rb-muted">{{ bot?.description || 'Prompt, schedule, and run history.' }}</p>
        </div>
        <div class="rb-row-actions">
            <RouterLink v-if="bot" class="rb-btn ghost" :to="'/cronbots/' + bot.id + '/edit'">Edit</RouterLink>
            <button class="rb-btn ghost" type="button" :disabled="!bot" @click="openStatus">{{ bot?.is_active ? 'Pause' : 'Enable' }}</button>
            <button class="rb-btn" type="button" :disabled="running" @click="trigger">{{ running ? 'Running…' : 'Run now' }}</button>
            <button class="rb-btn danger" type="button" @click="remove">Delete</button>
        </div>
    </div>

    <p v-if="error && !showStatus && !showAssistant && !showSchedule && !showPrompt && !showPromptInfo" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading CronBot…" />

    <template v-if="bot && !loading">
        <div class="rb-stats">
            <button class="rb-stat" type="button" @click="openStatus">
                <span class="rb-muted">Status</span>
                <strong><span class="rb-pill" :class="bot.is_active ? 'ok' : 'bad'">{{ bot.is_active ? 'active' : 'paused' }}</span></strong>
                <span class="rb-stat-edit">{{ bot.is_active ? 'Pause' : 'Enable' }}</span>
            </button>
            <button class="rb-stat" type="button" @click="openTarget">
                <span class="rb-muted">{{ bot.type === 'conversation_path' ? 'Path' : (bot.type === 'tool' ? 'Tool' : 'Assistant') }}</span>
                <strong class="rb-stat-name">{{ bot.assistant?.name || bot.conversation_path?.name || bot.tool_name || bot.tools?.[0]?.name || 'Not set' }}</strong>
                <span class="rb-stat-edit">Edit</span>
            </button>
            <button class="rb-stat" type="button" @click="openSchedule">
                <span class="rb-muted">Next run</span>
                <strong class="rb-stat-name">{{ relativeTime(bot.next_run_at) }}</strong>
                <span class="rb-stat-edit">{{ bot.schedule || (bot.is_repeating ? 'repeating' : 'one-time') }}</span>
            </button>
            <button class="rb-stat" type="button" @click="openPrompt">
                <span class="rb-muted">Prompt</span>
                <strong class="rb-stat-name">{{ snippet(bot.prompt, 40) || 'Empty' }}</strong>
                <span class="rb-stat-edit">Edit</span>
            </button>
            <div class="rb-stat">
                <span class="rb-muted">Runs</span>
                <strong>{{ runs.length }}</strong>
            </div>
        </div>

        <div class="rb-grid">
            <section class="rb-card">
                <div class="rb-card-head">
                    <h2>Prompt</h2>
                    <button class="rb-btn sm" type="button" @click="openPrompt">Edit</button>
                </div>
                <p v-if="bot.schedule" class="rb-muted">Schedule <code>{{ bot.schedule }}</code>{{ bot.is_repeating ? ' · repeating' : '' }}</p>
                <p v-else class="rb-muted">{{ bot.is_repeating ? 'Repeating, no cron expression' : 'One-time' }} · last run {{ relativeTime(bot.last_run_at) }}</p>
                <p v-if="bot.prompt" style="white-space:pre-wrap">{{ bot.prompt }}</p>
                <p v-else class="rb-empty">No prompt yet.</p>
            </section>
            <section class="rb-card">
                <div class="rb-card-head"><h2>Last result</h2></div>
                <p v-if="!lastResult" class="rb-empty">No runs recorded yet. Use Run now to test.</p>
                <template v-else>
                    <p>
                        <span class="rb-pill" :class="lastResult.ok ? 'ok' : 'bad'">{{ lastResult.ok ? 'ok' : 'failed' }}</span>
                        <span class="rb-muted"> {{ relativeTime(lastResult.at) }}</span>
                    </p>
                    <p v-if="lastResult.error" class="rb-error">{{ lastResult.error }}</p>
                    <p v-if="lastResult.conversation_id" class="rb-muted">
                        Conversation {{ lastResult.conversation_id }}
                    </p>
                </template>
                <pre v-if="triggerOut" class="rb-debug" style="margin:0.75rem 0 0">{{ triggerOut }}</pre>
            </section>
        </div>

        <section class="rb-card">
            <div class="rb-card-head">
                <h2>Latest transcript</h2>
                <button
                    v-if="selectedId"
                    class="rb-btn sm ghost"
                    type="button"
                    @click="chat.openConversation(selectedId, bot.assistant?.name || bot.name)"
                >Open in chat</button>
            </div>
            <p v-if="!selectedId" class="rb-empty">No conversation for this CronBot yet.</p>
            <div v-else class="rb-run-log">
                <p v-if="!visibleMessages.length" class="rb-muted">No messages in this run.</p>
                <div
                    v-for="(m, i) in visibleMessages"
                    :key="m.id || i"
                    :class="bubbleClass(m.role)"
                >
                    <small>{{ m.role }}</small>
                    {{ m.content }}
                </div>
            </div>
        </section>

        <section class="rb-card">
            <div class="rb-card-head"><h2>Run history</h2></div>
            <table class="rb-table">
                <thead><tr><th>When</th><th>Output</th><th></th></tr></thead>
                <tbody>
                    <tr
                        v-for="row in runs"
                        :key="row.id"
                        class="rb-click-row"
                        :class="{ 'rb-row-on': String(row.id) === selectedId }"
                        @click="selectedId = String(row.id)"
                    >
                        <td class="rb-nowrap">{{ relativeTime(row.created_at) }}</td>
                        <td>
                            <span class="rb-pill">{{ row.last_message?.role || row.status || 'run' }}</span>
                            <div class="rb-muted rb-clip">{{ snippet(row.last_message?.content, 120) }}</div>
                        </td>
                        <td>
                            <button class="rb-btn sm ghost" type="button" @click.stop="chat.openConversation(row.id, row.assistant_name || bot.name)">Open</button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!runs.length" class="rb-empty">No run conversations yet.</p>
        </section>
    </template>

    <FormModal v-if="showStatus" title="Status" @close="showStatus = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveStatus">
            <label class="rb-switch"><input v-model="statusForm.is_active" type="checkbox"> Active (runs on schedule)</label>
            <p class="rb-muted">New CronBots stay paused until you enable them.</p>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showAssistant" title="Assistant" @close="showAssistant = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveAssistant">
            <select v-model="assistantForm.assistant_id" class="rb-select" required>
                <option v-for="row in assistants" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
            </select>
            <p class="rb-muted">This assistant receives the CronBot prompt on each run.</p>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showSchedule" title="Schedule" @close="showSchedule = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveSchedule">
            <label>Next run</label>
            <input v-model="scheduleForm.next_run_at" class="rb-input" type="datetime-local" required>
            <label>Cron expression</label>
            <input v-model="scheduleForm.schedule" class="rb-input" placeholder="0 8 * * *">
            <label class="rb-switch"><input v-model="scheduleForm.is_repeating" type="checkbox"> Repeating</label>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showPrompt" title="Prompt" @close="showPrompt = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <div class="rb-card-head" style="padding:0;margin:0 0 0.6rem">
            <p class="rb-muted" style="margin:0">Sent to the assistant each time this CronBot runs.</p>
            <button class="rb-btn sm ghost" type="button" @click="showPromptInfo = true">Info</button>
        </div>
        <form class="rb-form-compact" @submit.prevent="savePrompt">
            <label>Name</label>
            <input v-model="promptForm.name" class="rb-input" required>
            <label>Description</label>
            <input v-model="promptForm.description" class="rb-input">
            <label>Prompt</label>
            <textarea v-model="promptForm.prompt" class="rb-textarea" rows="8" required></textarea>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showPromptInfo" title="CronBot prompt" @close="showPromptInfo = false">
        <p>The prompt is the user message the assistant sees on each run. Pair it with the assistant’s system prompt and tools.</p>
        <p class="rb-muted">Leave the CronBot paused until you are ready. Run now tests without waiting for the schedule.</p>
        <p><strong>Examples</strong></p>
        <ul class="rb-help-list">
            <li>Email me today’s weather for Chicago in three sentences.</li>
            <li>Summarize unread approvals and list anything waiting more than a day.</li>
            <li>Check my dinner survey campaign and tell me who has not answered.</li>
        </ul>
        <button class="rb-btn" type="button" @click="showPromptInfo = false">Close</button>
    </FormModal>
</template>
