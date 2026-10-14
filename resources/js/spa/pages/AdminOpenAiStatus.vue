<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { filterRows, formatBytes, formatTokens, formatAudioDuration, relativeTime, snippet } from '../format';
import LoadingState from '../components/LoadingState.vue';
import { useEasyModeStore } from '../stores/easyMode';

const TABS = ['status', 'models', 'files', 'logs', 'activity'];
const LOG_CHANNELS = [
    { id: 'incoming', label: 'Incoming' },
    { id: 'outgoing', label: 'Outgoing' },
    { id: 'tools', label: 'Tools' },
    { id: 'relay', label: 'Relay' },
];

const easy = useEasyModeStore();
const route = useRoute();
const router = useRouter();
const status = ref(null);
const logs = ref(null);
const error = ref('');
const loading = ref(true);
const logsLoading = ref(false);
const modelQ = ref('');
const family = ref('');
const logChannel = ref('incoming');

const pageTab = computed(() => (TABS.includes(route.query.tab) ? route.query.tab : 'status'));

function setPageTab(next) {
    router.replace({
        path: '/admin/openai-status',
        query: next === 'status' ? {} : { tab: next },
    });
}

const apiModels = computed(() => status.value?.api_models || []);
const shownModels = computed(() => {
    let rows = apiModels.value;
    if (family.value) {
        rows = rows.filter((row) => row.family === family.value);
    }
    return filterRows(rows, modelQ.value, ['id', 'owned_by', 'family']);
});

const families = computed(() => status.value?.families || {});
const activityTokenTotal = computed(() => (status.value?.conversations || []).reduce((sum, row) => sum + (Number(row.billed_tokens ?? row.tokens) || 0), 0));

function unixLabel(value) {
    if (!value) {
        return '—';
    }
    const ms = Number(value) > 1e12 ? Number(value) : Number(value) * 1000;
    return relativeTime(new Date(ms).toISOString());
}

function lineText(row) {
    if (!row || typeof row !== 'object') {
        return String(row || '');
    }
    if (row.raw) {
        return row.raw;
    }
    return JSON.stringify(row);
}

async function load() {
    status.value = await api.get('/admin/openai-status');
}

async function loadLogs(channel = logChannel.value) {
    logsLoading.value = true;
    try {
        logs.value = await api.get(`/admin/openai-logs?channel=${encodeURIComponent(channel)}`);
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        logsLoading.value = false;
    }
}

function setLogChannel(id) {
    logChannel.value = id;
    loadLogs(id);
}

onMounted(async () => {
    try {
        await load();
        if (pageTab.value === 'logs') {
            await loadLogs();
        }
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        loading.value = false;
    }
});
watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.data?.message || e.message; });
    if (pageTab.value === 'logs') {
        loadLogs().catch((e) => { error.value = e.data?.message || e.message; });
    }
});
watch(pageTab, (tab) => {
    if (tab === 'logs' && !logs.value) {
        loadLogs();
    }
});
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>OpenAI</h1>
            <p class="rb-muted">Key, models this account can see, files, realtime logs, and recent conversations. Only the last four characters of the key are shown.</p>
        </div>
        <div class="rb-row-actions">
            <RouterLink class="rb-btn ghost" to="/admin/usage">Usage</RouterLink>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>

    <div class="rb-tabs" style="margin-bottom:1rem">
        <button class="rb-tab" :class="{ on: pageTab === 'status' }" type="button" @click="setPageTab('status')">Status</button>
        <button class="rb-tab" :class="{ on: pageTab === 'models' }" type="button" @click="setPageTab('models')">Models</button>
        <button class="rb-tab" :class="{ on: pageTab === 'files' }" type="button" @click="setPageTab('files')">Files</button>
        <button class="rb-tab" :class="{ on: pageTab === 'logs' }" type="button" @click="setPageTab('logs')">Logs</button>
        <button class="rb-tab" :class="{ on: pageTab === 'activity' }" type="button" @click="setPageTab('activity')">Activity</button>
    </div>

    <LoadingState v-if="loading" label="Checking OpenAI…" />
    <template v-else-if="status">
        <p v-if="status.error" class="rb-error">{{ status.error }}</p>

        <template v-if="pageTab === 'status'">
            <div class="rb-stats">
                <div class="rb-stat">
                    <span class="rb-muted">Key</span>
                    <strong>
                        <span class="rb-pill" :class="status.configured ? 'ok' : 'bad'">{{ status.configured ? 'set' : 'missing' }}</span>
                    </strong>
                    <span class="rb-muted">{{ status.key_suffix || '' }}</span>
                </div>
                <div class="rb-stat">
                    <span class="rb-muted">API</span>
                    <strong>
                        <span class="rb-pill" :class="status.ok ? 'ok' : 'bad'">{{ status.ok ? 'reachable' : 'down' }}</span>
                    </strong>
                </div>
                <div class="rb-stat">
                    <span class="rb-muted">Service</span>
                    <strong class="rb-stat-name">{{ status.service_name || '—' }}</strong>
                </div>
                <div class="rb-stat">
                    <span class="rb-muted">Models</span>
                    <strong>{{ status.model_count ?? 0 }}</strong>
                </div>
                <div class="rb-stat">
                    <span class="rb-muted">Conversations</span>
                    <strong>{{ status.conversation_tokens?.conversations ?? 0 }}</strong>
                </div>
                <div class="rb-stat">
                    <span class="rb-muted">Billed tokens</span>
                    <strong>{{ formatTokens(status.usage_events?.tokens) }}</strong>
                    <span class="rb-muted">{{ status.usage_events?.events ?? 0 }} ledger events</span>
                </div>
                <div class="rb-stat">
                    <span class="rb-muted">Audio</span>
                    <strong>{{ formatAudioDuration(status.usage_events?.audio_ms) }}</strong>
                </div>
                <div class="rb-stat">
                    <span class="rb-muted">Images</span>
                    <strong>{{ status.usage_events?.images ?? 0 }}</strong>
                </div>
                <div class="rb-stat">
                    <span class="rb-muted">Stored text (est.)</span>
                    <strong>{{ formatTokens(status.conversation_tokens?.tokens) }}</strong>
                    <span class="rb-muted">from {{ status.conversation_tokens?.messages ?? 0 }} stored messages</span>
                </div>
            </div>
            <section class="rb-card">
                <div class="rb-card-head"><h2>This key</h2></div>
                <dl class="rb-kv">
                    <div>
                        <dt>Organization header</dt>
                        <dd>{{ status.organization_set ? 'set' : 'not set' }}</dd>
                    </div>
                    <div>
                        <dt>Chat models</dt>
                        <dd>{{ families.chat || 0 }}</dd>
                    </div>
                    <div>
                        <dt>Realtime</dt>
                        <dd>{{ families.realtime || 0 }}</dd>
                    </div>
                    <div>
                        <dt>Image</dt>
                        <dd>{{ families.image || 0 }}</dd>
                    </div>
                    <div>
                        <dt>Audio</dt>
                        <dd>{{ families.audio || 0 }}</dd>
                    </div>
                    <div>
                        <dt>Embeddings</dt>
                        <dd>{{ families.embedding || 0 }}</dd>
                    </div>
                    <div>
                        <dt>Files on OpenAI</dt>
                        <dd>{{ (status.files || []).length }}</dd>
                    </div>
                </dl>
                <p v-if="status.usage_error" class="rb-muted" style="margin-top:0.85rem">Organization costs API: {{ status.usage_error }} Per-user numbers come from this app’s usage ledger.</p>
                <p class="rb-muted" style="margin-top:0.85rem">Billed tokens, audio, and images are recorded on each provider call. Stored text (est.) is chars/4 on saved messages, not spend.</p>
                <table v-if="status.usage_events?.by_kind?.length" class="rb-table" style="margin-top:0.85rem">
                    <thead><tr><th>Kind</th><th>Tokens</th><th>Audio</th><th>Images</th><th>Events</th></tr></thead>
                    <tbody>
                        <tr v-for="item in status.usage_events.by_kind" :key="item.kind">
                            <td><span class="rb-pill">{{ item.kind }}</span></td>
                            <td class="rb-nowrap">{{ formatTokens(item.tokens) }}</td>
                            <td class="rb-nowrap">{{ formatAudioDuration(item.audio_ms) }}</td>
                            <td>{{ item.images || 0 }}</td>
                            <td>{{ item.events || 0 }}</td>
                        </tr>
                    </tbody>
                </table>
            </section>
            <section class="rb-card">
                <div class="rb-card-head"><h2>Catalog models on this app</h2></div>
                <table v-if="status.local_models?.length" class="rb-table">
                    <thead><tr><th>Name</th><th>Type</th><th>Assistants</th></tr></thead>
                    <tbody>
                        <tr v-for="row in status.local_models" :key="row.id">
                            <td><strong>{{ row.name }}</strong></td>
                            <td>{{ row.type }}</td>
                            <td>{{ row.assistants }}</td>
                        </tr>
                    </tbody>
                </table>
                <p v-else class="rb-empty">No local model records.</p>
            </section>
            <section class="rb-card">
                <div class="rb-card-head"><h2>Highlighted models</h2></div>
                <p v-if="status.models?.length">
                    <span v-for="id in status.models" :key="id" class="rb-pill" style="margin:0 0.35rem 0.35rem 0;display:inline-block">{{ id }}</span>
                </p>
                <p v-else class="rb-empty">{{ status.configured ? 'No GPT or realtime models listed.' : 'Set OPENAI_API_KEY to ping the API.' }}</p>
            </section>
        </template>

        <template v-else-if="pageTab === 'models'">
            <div class="rb-row-actions" style="margin-bottom:0.75rem">
                <input v-model="modelQ" class="rb-search" placeholder="Search models…">
                <select v-model="family" class="rb-select" style="max-width:12rem">
                    <option value="">All families</option>
                    <option value="chat">Chat</option>
                    <option value="realtime">Realtime</option>
                    <option value="image">Image</option>
                    <option value="audio">Audio</option>
                    <option value="embedding">Embedding</option>
                    <option value="other">Other</option>
                </select>
            </div>
            <section class="rb-card">
                <table v-if="shownModels.length" class="rb-table">
                    <thead><tr><th>Id</th><th>Family</th><th>Owned by</th><th>Created</th></tr></thead>
                    <tbody>
                        <tr v-for="row in shownModels" :key="row.id">
                            <td><strong>{{ row.id }}</strong></td>
                            <td><span class="rb-pill">{{ row.family }}</span></td>
                            <td class="rb-muted">{{ row.owned_by || '—' }}</td>
                            <td class="rb-nowrap">{{ unixLabel(row.created) }}</td>
                        </tr>
                    </tbody>
                </table>
                <p v-else class="rb-empty">{{ modelQ || family ? 'No models match.' : 'No models returned.' }}</p>
            </section>
        </template>

        <template v-else-if="pageTab === 'files'">
            <section class="rb-card">
                <div class="rb-card-head"><h2>Files</h2></div>
                <table v-if="status.files?.length" class="rb-table">
                    <thead><tr><th>Name</th><th>Purpose</th><th>Size</th><th>When</th></tr></thead>
                    <tbody>
                        <tr v-for="row in status.files" :key="row.id">
                            <td>
                                <strong>{{ row.filename }}</strong>
                                <div class="rb-muted">{{ row.id }}</div>
                            </td>
                            <td>{{ row.purpose || '—' }}</td>
                            <td>{{ row.bytes ? formatBytes(row.bytes) : '—' }}</td>
                            <td class="rb-nowrap">{{ unixLabel(row.created_at) }}</td>
                        </tr>
                    </tbody>
                </table>
                <p v-else class="rb-empty">No files on this OpenAI account.</p>
            </section>
            <section class="rb-card">
                <div class="rb-card-head"><h2>Vector stores</h2></div>
                <table v-if="status.vector_stores?.length" class="rb-table">
                    <thead><tr><th>Name</th><th>Status</th><th>When</th></tr></thead>
                    <tbody>
                        <tr v-for="row in status.vector_stores" :key="row.id">
                            <td><strong>{{ row.name || row.id }}</strong></td>
                            <td>{{ row.status || '—' }}</td>
                            <td class="rb-nowrap">{{ unixLabel(row.created_at) }}</td>
                        </tr>
                    </tbody>
                </table>
                <p v-else class="rb-empty">No vector stores.</p>
            </section>
            <section class="rb-card">
                <div class="rb-card-head"><h2>Batches</h2></div>
                <table v-if="status.batches?.length" class="rb-table">
                    <thead><tr><th>Id</th><th>Status</th><th>Endpoint</th><th>When</th></tr></thead>
                    <tbody>
                        <tr v-for="row in status.batches" :key="row.id">
                            <td>{{ row.id }}</td>
                            <td>{{ row.status || '—' }}</td>
                            <td class="rb-muted">{{ row.endpoint || '—' }}</td>
                            <td class="rb-nowrap">{{ unixLabel(row.created_at) }}</td>
                        </tr>
                    </tbody>
                </table>
                <p v-else class="rb-empty">No batches.</p>
            </section>
            <section class="rb-card">
                <div class="rb-card-head"><h2>Fine-tunes</h2></div>
                <table v-if="status.fine_tunes?.length" class="rb-table">
                    <thead><tr><th>Id</th><th>Base</th><th>Status</th><th>Result</th></tr></thead>
                    <tbody>
                        <tr v-for="row in status.fine_tunes" :key="row.id">
                            <td>{{ row.id }}</td>
                            <td>{{ row.model || '—' }}</td>
                            <td>{{ row.status || '—' }}</td>
                            <td class="rb-muted">{{ row.fine_tuned_model || '—' }}</td>
                        </tr>
                    </tbody>
                </table>
                <p v-else class="rb-empty">No fine-tune jobs.</p>
            </section>
        </template>

        <template v-else-if="pageTab === 'logs'">
            <div class="rb-row-actions" style="margin-bottom:0.75rem">
                <button
                    v-for="row in LOG_CHANNELS"
                    :key="row.id"
                    class="rb-btn sm"
                    :class="logChannel === row.id ? '' : 'ghost'"
                    type="button"
                    @click="setLogChannel(row.id)"
                >{{ row.label }}</button>
                <button class="rb-btn sm ghost" type="button" :disabled="logsLoading" @click="loadLogs()">Refresh</button>
            </div>
            <LoadingState v-if="logsLoading && !logs" label="Loading logs…" />
            <section v-else class="rb-card">
                <div class="rb-card-head">
                    <h2>{{ logChannel }} log</h2>
                    <span v-if="logs?.bytes" class="rb-muted">{{ formatBytes(logs.bytes) }}{{ logs.truncated ? ' · last slice' : '' }}</span>
                </div>
                <p v-if="!logs?.exists" class="rb-empty">No log file yet for this channel.</p>
                <p v-else-if="!logs.lines?.length" class="rb-empty">Log file is empty.</p>
                <pre v-else class="rb-debug" style="white-space:pre-wrap;max-height:32rem;overflow:auto">{{ logs.lines.map(lineText).join('\n') }}</pre>
            </section>
        </template>

        <template v-else>
            <section class="rb-card">
                <div class="rb-card-head">
                    <h2>Recent conversations</h2>
                    <span class="rb-muted">{{ formatTokens(activityTokenTotal) }} billed tokens on this list</span>
                </div>
                <table v-if="status.conversations?.length" class="rb-table">
                    <thead><tr><th>Title</th><th>Type</th><th>Model</th><th>Tokens</th><th>When</th></tr></thead>
                    <tbody>
                        <tr v-for="row in status.conversations" :key="row.id">
                            <td>
                                <strong>{{ row.title || row.assistant || 'Conversation' }}</strong>
                                <div class="rb-muted rb-clip">{{ snippet(row.assistant, 60) }}</div>
                            </td>
                            <td><span class="rb-pill">{{ row.type || '—' }}</span></td>
                            <td class="rb-muted">{{ row.model || '—' }}</td>
                            <td class="rb-nowrap">
                                {{ formatTokens(row.billed_tokens ?? row.tokens) }}
                                <div class="rb-muted">{{ row.messages || 0 }} msg · {{ formatTokens(row.tokens) }} stored</div>
                            </td>
                            <td class="rb-nowrap">{{ relativeTime(row.created_at) }}</td>
                        </tr>
                    </tbody>
                </table>
                <p v-else class="rb-empty">No conversations yet.</p>
                <p class="rb-muted" style="margin-top:0.75rem">Primary totals are billed usage from the ledger. Stored text (est.) is chars/4 on saved messages.</p>
            </section>
        </template>
    </template>
</template>
