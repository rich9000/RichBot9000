<script setup>
import { computed, onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import { api } from '../api/client';
import { filterRows, formatTokens, queueSource, relativeTime, snippet, statusTone } from '../format';
import LoadingState from '../components/LoadingState.vue';

const q = ref('');
const loading = ref(true);
const error = ref('');
const data = ref({
    stats: {},
    websocket: {},
    users: [],
    conversations: [],
    cronbots: [],
    queues: [],
    remotes: [],
    activity: [],
});

onMounted(async () => {
    try {
        data.value = await api.get('/dashboard/admin');
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
});

const stats = computed(() => {
    const s = data.value.stats || {};
    return [
        { label: 'All users', value: s.users ?? '—', to: '/admin/users' },
        { label: 'All conversations', value: s.conversations ?? '—', to: '/conversations' },
        { label: 'Billed tokens', value: formatTokens(s.usage_tokens ?? s.conversation_tokens), to: '/admin/usage' },
        { label: 'All assistants', value: s.assistants ?? '—', to: '/admin/assistants' },
        { label: 'CronBots running', value: `${s.active_cronbots ?? 0} of ${s.cronbots ?? 0}`, to: '/cronbots' },
        { label: 'Queues running', value: `${s.active_queues ?? 0} of ${s.queues ?? 0}`, to: '/admin/queues' },
        { label: 'All tools', value: s.tools ?? '—', to: '/admin/tools' },
        { label: 'All contacts', value: s.contacts ?? '—', to: '/contacts' },
        { label: 'Surveys', value: s.surveys ?? '—', to: '/surveys' },
        { label: 'Integrations', value: s.integrations ?? '—', to: '/integrations' },
        { label: 'Paths', value: s.paths ?? '—', to: '/admin/paths' },
        { label: 'Remote bots', value: s.remotes ?? '—', to: '/remote-richbots' },
        { label: 'Pending requests', value: `${s.pending_sql ?? 0} SQL, ${s.pending_cli ?? 0} CLI`, to: '/admin/users' },
    ];
});

const users = computed(() => filterRows(data.value.users || [], q.value, ['name', 'email', 'roles']));
const conversations = computed(() => filterRows(data.value.conversations || [], q.value, ['title', 'assistant_name', 'user_name', 'type']));
const conversationTokenTotal = computed(() => conversations.value.reduce((sum, row) => sum + (Number(row.tokens) || 0), 0));
const cronbots = computed(() => filterRows(data.value.cronbots || [], q.value, ['name', 'user_name', 'assistant_name']));
const queues = computed(() => filterRows(data.value.queues || [], q.value, ['name', 'email', 'type_label', 'source_label', 'user_name', 'user_email']));
const remotes = computed(() => filterRows(data.value.remotes || [], q.value, ['name', 'status', 'location']));
const activity = computed(() => filterRows(data.value.activity || [], q.value, ['type', 'description', 'user']));

function roleList(row) {
    return (row.roles || []).join(', ') || 'none';
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Admin dashboard</h1>
            <p class="rb-muted">Site-wide users, conversations, CronBots, queues, and services.</p>
        </div>
        <div class="rb-row-actions">
            <RouterLink class="rb-btn ghost" to="/dashboard">Your dashboard</RouterLink>
            <RouterLink class="rb-btn ghost" to="/admin/pages">App pages</RouterLink>
            <RouterLink class="rb-btn ghost" to="/admin/users">Users</RouterLink>
            <RouterLink class="rb-btn ghost" to="/admin/bare-server">Bare server</RouterLink>
            <RouterLink class="rb-btn ghost" to="/admin/phone-numbers">Phone numbers</RouterLink>
            <RouterLink class="rb-btn ghost" to="/admin/twilio-status">Twilio</RouterLink>
            <RouterLink class="rb-btn ghost" to="/admin/openai-status">OpenAI</RouterLink>
            <RouterLink class="rb-btn ghost" to="/admin/usage">Usage</RouterLink>
            <RouterLink class="rb-btn ghost" to="/admin/email">Email</RouterLink>
        </div>
    </div>

    <input v-model="q" class="rb-search" placeholder="Filter users, conversations, cronbots, queues…">
    <LoadingState v-if="loading" label="Loading admin overview…" />
    <p v-if="error" class="rb-error">{{ error }}</p>

    <template v-if="!loading">
    <div class="rb-stats">
        <div class="rb-stat">
            <span class="rb-muted">bare:server</span>
            <strong>
                <span class="rb-pill" :class="data.websocket?.server ? 'ok' : 'bad'">
                    {{ data.websocket?.server ? 'running' : 'down' }}
                </span>
            </strong>
            <span class="rb-muted">
                pid {{ data.websocket?.server_pid || '—' }}
                · {{ data.websocket?.relay_count || 0 }} relays
                · {{ data.websocket?.keep_alive ? 'systemd keep-alive' : (data.websocket?.supervised ? 'systemd' : 'unsupervised') }}
            </span>
        </div>
        <RouterLink v-for="stat in stats" :key="stat.label" class="rb-stat" :to="stat.to">
            <span class="rb-muted">{{ stat.label }}</span>
            <strong>{{ stat.value }}</strong>
        </RouterLink>
    </div>

    <div class="rb-grid">
        <section class="rb-card">
            <div class="rb-card-head">
                <h2>Users</h2>
                <RouterLink to="/admin/users">Manage</RouterLink>
            </div>
            <table class="rb-table">
                <thead><tr><th>User</th><th>Roles</th><th>Joined</th></tr></thead>
                <tbody>
                    <tr v-for="row in users" :key="row.id">
                        <td>
                            <strong>{{ row.name }}</strong>
                            <div class="rb-muted">{{ row.email }}</div>
                        </td>
                        <td>
                            <span class="rb-pill">{{ roleList(row) }}</span>
                            <span class="rb-pill" :class="row.email_verified_at ? 'ok' : 'warn'">{{ row.email_verified_at ? 'email ok' : 'email' }}</span>
                        </td>
                        <td class="rb-nowrap">{{ relativeTime(row.created_at) }}</td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!users.length" class="rb-empty">{{ q ? 'No users match.' : 'No users.' }}</p>
        </section>

        <section class="rb-card">
            <div class="rb-card-head">
                <h2>All conversations</h2>
                <span class="rb-muted">{{ formatTokens(conversationTokenTotal) }} est. tokens · <RouterLink to="/conversations">View all</RouterLink></span>
            </div>
            <table class="rb-table">
                <thead><tr><th>Conversation</th><th>Tokens</th><th>When</th></tr></thead>
                <tbody>
                    <tr v-for="row in conversations" :key="row.id">
                        <td>
                            <strong>{{ row.title || 'Untitled' }}</strong>
                            <div class="rb-muted">{{ row.user_name || 'no user' }} · {{ row.assistant_name || 'no assistant' }} · {{ row.type || 'chat' }}</div>
                        </td>
                        <td class="rb-nowrap">
                            {{ formatTokens(row.tokens) }}
                            <div class="rb-muted">{{ row.messages || 0 }} msg</div>
                        </td>
                        <td class="rb-nowrap">{{ relativeTime(row.updated_at) }}</td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!conversations.length" class="rb-empty">{{ q ? 'No conversations match.' : 'No conversations.' }}</p>
        </section>

        <section class="rb-card">
            <div class="rb-card-head">
                <h2>All CronBots</h2>
                <RouterLink to="/cronbots">View all</RouterLink>
            </div>
            <table class="rb-table">
                <thead><tr><th>Name</th><th>Owner</th><th>Next run</th></tr></thead>
                <tbody>
                    <tr v-for="row in cronbots" :key="row.id">
                        <td>
                            <strong><RouterLink :to="'/cronbots/' + row.id">{{ row.name }}</RouterLink></strong>
                            <div class="rb-muted rb-clip">{{ snippet(row.prompt, 70) }}</div>
                        </td>
                        <td>{{ row.user_name || '—' }}</td>
                        <td>
                            <span class="rb-pill" :class="row.is_active ? 'ok' : 'bad'">{{ row.is_active ? 'active' : 'paused' }}</span>
                            <div class="rb-nowrap">{{ relativeTime(row.next_run_at) }}</div>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!cronbots.length" class="rb-empty">{{ q ? 'No CronBots match.' : 'No CronBots.' }}</p>
        </section>

        <section class="rb-card">
            <div class="rb-card-head">
                <h2>All queues</h2>
                <RouterLink to="/admin/queues">View all</RouterLink>
            </div>
            <table class="rb-table">
                <thead><tr><th>Name</th><th>Owner</th><th>Last run</th></tr></thead>
                <tbody>
                    <tr v-for="row in queues" :key="row.id">
                        <td>
                            <strong><RouterLink :to="'/queues/' + row.id">{{ row.name }}</RouterLink></strong>
                            <div class="rb-muted rb-clip">{{ queueSource(row) }}</div>
                        </td>
                        <td>{{ row.user_name || '—' }}</td>
                        <td>
                            <span class="rb-pill" :class="row.is_active ? 'ok' : 'bad'">{{ row.is_active ? 'on' : 'off' }}</span>
                            <div class="rb-nowrap">{{ relativeTime(row.last_run_at) }}</div>
                            <div v-if="row.last_error" class="rb-muted rb-clip">{{ snippet(row.last_error, 60) }}</div>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!queues.length" class="rb-empty">{{ q ? 'No queues match.' : 'No queues.' }}</p>
        </section>

        <section class="rb-card">
            <div class="rb-card-head">
                <h2>Remote Richbots</h2>
                <RouterLink to="/remote-richbots">View all</RouterLink>
            </div>
            <table class="rb-table">
                <thead><tr><th>Name</th><th>Status</th><th>Last seen</th></tr></thead>
                <tbody>
                    <tr v-for="row in remotes" :key="row.id">
                        <td>{{ row.name }}</td>
                        <td><span class="rb-pill" :class="statusTone(row.status)">{{ row.status || 'unknown' }}</span></td>
                        <td class="rb-nowrap">{{ relativeTime(row.last_seen) }}</td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!remotes.length" class="rb-empty">{{ q ? 'No devices match.' : 'No remote Richbots.' }}</p>
        </section>
    </div>

    <section class="rb-card">
        <div class="rb-card-head">
            <h2>Site activity</h2>
        </div>
        <table class="rb-table">
            <thead><tr><th>When</th><th>User</th><th>Type</th><th>Detail</th></tr></thead>
            <tbody>
                <tr v-for="row in activity" :key="row.id">
                    <td class="rb-nowrap">{{ relativeTime(row.created_at) }}</td>
                    <td>{{ row.user || 'System' }}</td>
                    <td><span class="rb-pill">{{ row.type || 'event' }}</span></td>
                    <td class="rb-clip">{{ snippet(row.description) }}{{ Number(row.count) > 1 ? ` ×${row.count}` : '' }}</td>
                </tr>
            </tbody>
        </table>
        <p v-if="!activity.length" class="rb-empty">{{ q ? 'No activity matches.' : 'No recent events.' }}</p>
    </section>
    </template>
</template>
