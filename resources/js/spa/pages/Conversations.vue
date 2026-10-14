<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { api } from '../api/client';
import { asList, formatTokens, formatAudioDuration, previewText, relativeTime } from '../format';
import { useChatStore } from '../stores/chat';
import { useSessionStore } from '../stores/session';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';

const chat = useChatStore();
const session = useSessionStore();
const { loading, withLoad } = usePageLoad();
const rows = ref([]);
const total = ref(0);
const page = ref(1);
const lastPage = ref(1);
const error = ref('');
const q = ref('');
const type = ref('');
const assistantId = ref('');
const assistants = ref([]);
const mine = ref(true);
const paths = ref([]);
const purgeAssistantId = ref('');
const purgePathId = ref('');
const purgeFrom = ref('');
const purgeTo = ref('');
const purgeYes = ref('');
const purgeResult = ref(null);
const purgeError = ref('');
const purgeBusy = ref(false);
const retentionDays = ref('');
const retentionTarget = ref('assistant');
const retentionMessage = ref('');

const scopeLabel = computed(() => mine.value ? 'Yours' : 'All users');
const pageTokenTotal = computed(() => rows.value.reduce((sum, row) => sum + (Number(row.billed_tokens ?? row.tokens) || 0), 0));

async function load() {
    const params = new URLSearchParams({
        page: String(page.value),
        per_page: '20',
    });
    if (mine.value) {
        params.set('mine', '1');
    }
    if (q.value.trim()) {
        params.set('q', q.value.trim());
    }
    if (type.value) {
        params.set('type', type.value);
    }
    if (assistantId.value) {
        params.set('assistant_id', assistantId.value);
    }
    const data = await api.get('/conversation-list?' + params.toString());
    rows.value = asList(data, ['conversations']);
    total.value = data.pagination?.total || rows.value.length;
    lastPage.value = data.pagination?.last_page || 1;
    page.value = data.pagination?.current_page || page.value;
}

onMounted(async () => {
    try {
        await withLoad(async () => {
            const a = await api.get('/me/assistants');
            assistants.value = a.assistants || [];
            if (session.isAdmin) {
                const pathData = await api.get('/conversation-paths');
                paths.value = asList(pathData, ['paths', 'data']);
            }
            await load();
        });
    } catch (e) {
        error.value = e.message;
    }
});

watch([type, assistantId, mine], async () => {
    page.value = 1;
    error.value = '';
    try {
        await load();
    } catch (e) {
        error.value = e.message;
    }
});

async function search() {
    page.value = 1;
    error.value = '';
    try {
        await load();
    } catch (e) {
        error.value = e.message;
    }
}

function purgeBody(extra = {}) {
    return {
        assistant_id: purgeAssistantId.value ? Number(purgeAssistantId.value) : null,
        path_id: purgePathId.value ? Number(purgePathId.value) : null,
        date_from: purgeFrom.value || null,
        date_to: purgeTo.value || null,
        ...extra,
    };
}

async function countRecords() {
    purgeError.value = '';
    purgeResult.value = null;
    purgeBusy.value = true;
    try {
        const data = await api.post('/admin/call-records/purge', purgeBody({ dry_run: true }));
        purgeResult.value = data.data;
    } catch (e) {
        purgeError.value = e.data?.error || e.data?.message || e.message;
    } finally {
        purgeBusy.value = false;
    }
}

async function deleteRecords() {
    purgeError.value = '';
    if (purgeYes.value.trim().toLowerCase() !== 'yes') {
        purgeError.value = 'Type yes to delete.';
        return;
    }
    purgeBusy.value = true;
    try {
        const data = await api.post('/admin/call-records/purge', purgeBody({ dry_run: false, confirm: true }));
        purgeResult.value = data.data;
        purgeYes.value = '';
        await load();
    } catch (e) {
        purgeError.value = e.data?.error || e.data?.message || e.message;
    } finally {
        purgeBusy.value = false;
    }
}

async function saveRetention() {
    retentionMessage.value = '';
    purgeError.value = '';
    const payload = { days: retentionDays.value === '' ? null : Number(retentionDays.value) };
    if (retentionTarget.value === 'path') {
        if (!purgePathId.value) {
            purgeError.value = 'Pick a path for the retention setting.';
            return;
        }
        payload.path_id = Number(purgePathId.value);
    } else {
        if (!purgeAssistantId.value) {
            purgeError.value = 'Pick an assistant for the retention setting.';
            return;
        }
        payload.assistant_id = Number(purgeAssistantId.value);
    }
    purgeBusy.value = true;
    try {
        const data = await api.put('/admin/call-records/retention', payload);
        const days = data.data?.call_retention_days;
        retentionMessage.value = days ? `Keeping records for ${days} days.` : 'Records are kept until someone deletes them.';
    } catch (e) {
        purgeError.value = e.data?.error || e.data?.message || e.message;
    } finally {
        purgeBusy.value = false;
    }
}

async function go(next) {
    page.value = Math.min(lastPage.value, Math.max(1, next));
    error.value = '';
    try {
        await load();
    } catch (e) {
        error.value = e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Conversations</h1>
            <p class="rb-muted">{{ scopeLabel }} · {{ rows.length }} on this page{{ total ? ` of ${total}` : '' }} · {{ formatTokens(pageTokenTotal) }} billed tokens on this page. Click a row to open it in chat.</p>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <div class="rb-field-row" style="margin-bottom:0.75rem">
        <input v-model="q" class="rb-search" style="margin:0" placeholder="Search title, assistant…" @keydown.enter.prevent="search">
        <select v-model="type" class="rb-select">
            <option value="">All types</option>
            <option value="chat">chat</option>
            <option value="cronbot">cronbot</option>
            <option value="call">call</option>
            <option value="sms">sms</option>
            <option value="teleprompter">teleprompter</option>
        </select>
        <select v-model="assistantId" class="rb-select">
            <option value="">All assistants</option>
            <option v-for="row in assistants" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
        </select>
        <label v-if="session.isAdmin" class="rb-switch" style="white-space:nowrap">
            <input v-model="mine" type="checkbox"> Yours only
        </label>
    </div>
    <div v-if="session.isAdmin" class="rb-card" style="margin-bottom:0.75rem">
        <div class="rb-card-head">
            <h2>Delete call records</h2>
        </div>
        <p class="rb-muted">Count first. This removes conversations, transcripts, caller numbers, and saved recording files for the assistant or path you pick. The 785 and 866 lines are left alone. Blank retention keeps records until you delete them.</p>
        <div class="rb-field-row">
            <select v-model="purgeAssistantId" class="rb-select">
                <option value="">Assistant</option>
                <option v-for="row in assistants" :key="'p'+row.id" :value="String(row.id)">{{ row.name }}</option>
            </select>
            <select v-model="purgePathId" class="rb-select">
                <option value="">Path</option>
                <option v-for="row in paths" :key="'path'+row.id" :value="String(row.id)">{{ row.name }}</option>
            </select>
            <input v-model="purgeFrom" class="rb-input" type="date" aria-label="From date">
            <input v-model="purgeTo" class="rb-input" type="date" aria-label="To date">
        </div>
        <div class="rb-field-row">
            <button class="rb-btn ghost" type="button" :disabled="purgeBusy" @click="countRecords">Count</button>
            <input v-model="purgeYes" class="rb-input" placeholder="Type yes to delete" aria-label="Type yes to delete">
            <button class="rb-btn danger" type="button" :disabled="purgeBusy" @click="deleteRecords">Delete</button>
        </div>
        <div class="rb-field-row">
            <select v-model="retentionTarget" class="rb-select">
                <option value="assistant">Retention on assistant</option>
                <option value="path">Retention on path</option>
            </select>
            <input v-model="retentionDays" class="rb-input" type="number" min="1" max="3650" placeholder="Days, blank keeps forever" aria-label="Retention days">
            <button class="rb-btn ghost" type="button" :disabled="purgeBusy" @click="saveRetention">Save retention</button>
        </div>
        <p v-if="purgeResult" class="rb-muted">{{ purgeResult.dry_run ? 'Count only.' : 'Deleted.' }} {{ purgeResult.counts.conversations }} conversations, {{ purgeResult.counts.messages }} messages, {{ purgeResult.counts.files }} files. Skipped {{ purgeResult.counts.skipped_protected }} protected records.</p>
        <p v-if="retentionMessage" class="rb-muted">{{ retentionMessage }}</p>
        <p v-if="purgeError" class="rb-error">{{ purgeError }}</p>
    </div>
    <LoadingState v-if="loading" label="Loading conversations…" />
    <div v-else class="rb-card">
        <table class="rb-table">
            <thead><tr><th>Conversation</th><th class="rb-col-assistant">Assistant</th><th>Type</th><th>Tokens</th><th>Updated</th></tr></thead>
            <tbody>
                <tr v-for="row in rows" :key="row.id" class="rb-click-row" @click="chat.openConversation(row.id, row.assistant_name, row.type)">
                    <td>
                        <strong>{{ row.title || 'Untitled' }}</strong>
                        <div class="rb-clip rb-muted">{{ previewText(row.last_message?.content) }}</div>
                    </td>
                    <td class="rb-col-assistant">{{ row.assistant_name || '—' }}</td>
                    <td>
                        <span class="rb-pill">{{ row.type || 'chat' }}</span>
                        <span v-if="row.status" class="rb-pill" :class="row.status === 'active' ? 'ok' : ''">{{ row.status }}</span>
                    </td>
                    <td class="rb-nowrap">
                        {{ formatTokens(row.billed_tokens ?? row.tokens) }}
                        <div class="rb-muted">{{ row.messages || 0 }} msg · {{ formatTokens(row.tokens) }} stored</div>
                        <div v-if="row.audio_ms || row.images" class="rb-muted">{{ formatAudioDuration(row.audio_ms) }}{{ row.images ? ` · ${row.images} img` : '' }}</div>
                    </td>
                    <td class="rb-nowrap">{{ relativeTime(row.updated_at) }}</td>
                </tr>
            </tbody>
        </table>
        <p v-if="!rows.length" class="rb-empty">{{ q ? 'No conversations match.' : 'No conversations.' }}</p>
        <div v-if="lastPage > 1" class="rb-pager">
            <button class="rb-btn sm ghost" type="button" :disabled="page <= 1" @click="go(page - 1)">Previous</button>
            <span class="rb-muted">Page {{ page }} of {{ lastPage }}</span>
            <button class="rb-btn sm ghost" type="button" :disabled="page >= lastPage" @click="go(page + 1)">Next</button>
        </div>
    </div>
</template>
