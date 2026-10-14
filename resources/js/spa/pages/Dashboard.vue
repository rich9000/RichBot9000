<script setup>
import { computed, onMounted, ref } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { api } from '../api/client';
import { useSessionStore } from '../stores/session';
import { useChatStore } from '../stores/chat';
import { useApprovalStore } from '../stores/approvals';
import { approvalSummary, asList, contactName, filterRows, formatPhone, formatTokens, queueSource, relativeTime, scheduleWhen, snippet, statusTone } from '../format';
import LoadingState from '../components/LoadingState.vue';
import TokenBudgetWidget from '../components/TokenBudgetWidget.vue';
import { usePageLoad } from '../usePageLoad';

const session = useSessionStore();
const chat = useChatStore();
const approvals = useApprovalStore();
const router = useRouter();
const { loading, withLoad } = usePageLoad();

const q = ref('');
const errors = ref([]);
const budget = ref(null);

const assistants = ref([]);
const cronbots = ref([]);
const queues = ref([]);
const conversations = ref([]);
const conversationTotal = ref(0);
const contacts = ref([]);
const appointments = ref([]);
const activity = ref([]);
const remotes = ref([]);
const tools = ref([]);
const surveys = ref([]);
const integrations = ref([]);

function take(result, fallback) {
    if (result.status === 'fulfilled') {
        return result.value;
    }
    errors.value.push(result.reason?.message || 'A section failed to load');
    return fallback;
}

function timed(work, ms = 12000) {
    return new Promise((resolve, reject) => {
        const timer = setTimeout(() => reject(new Error('That section took too long')), ms);
        Promise.resolve(work).then(
            (value) => { clearTimeout(timer); resolve(value); },
            (err) => { clearTimeout(timer); reject(err); },
        );
    });
}

onMounted(async () => {
    await withLoad(async () => {
        const jobs = await Promise.allSettled([
            timed(api.get('/me/assistants')),
            timed(api.get('/scheduled-cronbots')),
            timed(api.get('/queues')),
            timed(api.get('/conversation-list?mine=1')),
            timed(api.get('/contacts?mine=1')),
            timed(api.get('/appointments?mine=1')),
            timed(api.get('/eventlogs?simple=1&user_specific=1')),
            timed(api.get('/me/tools')),
            session.can(['user']) ? timed(api.get('/integrations')) : Promise.resolve([]),
            session.can(['surveys_user']) ? timed(api.get('/surveys')) : Promise.resolve([]),
            timed(api.get('/remote-richbots?mine=1').catch(() => [])),
            timed(approvals.loadQueue()),
            timed(api.get('/usage').catch(() => null)),
        ]);

        const [a, c, qRows, conv, contactData, appts, events, toolData, integ, surveyData, remoteData, approvalJob, usageJob] = jobs;
        assistants.value = asList(take(a, {}), ['assistants']);
        cronbots.value = asList(take(c, []));
        queues.value = asList(take(qRows, []));
        const convPayload = take(conv, {});
        conversations.value = asList(convPayload, ['conversations']);
        conversationTotal.value = convPayload.pagination?.total || conversations.value.length;
        contacts.value = asList(take(contactData, {}), ['data', 'contacts']);
        appointments.value = asList(take(appts, []));
        activity.value = asList(take(events, []));
        tools.value = asList(take(toolData, []));
        integrations.value = asList(take(integ, []));
        surveys.value = asList(take(surveyData, []), ['data']);
        remotes.value = asList(take(remoteData, []));
        take(approvalJob, null);
        const usage = take(usageJob, null);
        budget.value = usage?.budget || null;
    });
});

const firstName = computed(() => {
    const name = String(session.user?.name || '').trim();
    return name.split(/\s+/)[0] || 'there';
});
const greeting = computed(() => {
    const hour = new Date().getHours();
    const part = hour < 12 ? 'Good morning' : hour < 17 ? 'Good afternoon' : 'Good evening';
    return `${part}, ${firstName.value}`;
});

const shownAssistants = computed(() => filterRows(assistants.value, q.value, ['name', 'model.name']).slice(0, 8));
const shownCronbots = computed(() => {
    const rows = [...cronbots.value].sort((a, b) => String(a.next_run_at || '').localeCompare(String(b.next_run_at || '')));
    return filterRows(rows, q.value, ['name', 'prompt']).slice(0, 6);
});
const shownQueues = computed(() => filterRows(queues.value, q.value, ['name', 'email', 'type_label', 'source_label']).slice(0, 6));
const shownRemotes = computed(() => filterRows(remotes.value, q.value, ['name', 'status', 'location']).slice(0, 6));
const shownConversations = computed(() => filterRows(conversations.value, q.value, ['title', 'assistant_name', 'type', 'last_message.content']).slice(0, 8));
const conversationTokenTotal = computed(() => shownConversations.value.reduce((sum, row) => sum + (Number(row.tokens) || 0), 0));
const shownContacts = computed(() => filterRows(contacts.value, q.value, ['name', 'email', 'phone']).slice(0, 8));
const shownAppointments = computed(() => {
    const now = Date.now();
    const upcoming = appointments.value
        .filter((row) => !row.start_time || new Date(row.start_time).getTime() >= now - 60 * 60 * 1000)
        .sort((a, b) => String(a.start_time || '').localeCompare(String(b.start_time || '')));
    return filterRows(upcoming, q.value, ['title', 'description']).slice(0, 8);
});
const shownActivity = computed(() => filterRows(activity.value, q.value, ['event_type', 'description', 'type', 'message']).slice(0, 8));
const shownApprovals = computed(() => filterRows(approvals.items || [], q.value, ['tool_name', 'assistant_name']).slice(0, 8));
const pendingCount = computed(() => (approvals.items?.length || approvals.pending || 0));

const activeCronbots = computed(() => cronbots.value.filter((row) => row.is_active).length);
const activeQueues = computed(() => queues.value.filter((row) => row.is_active).length);
const onlineRemotes = computed(() => remotes.value.filter((row) => String(row.status || '').toLowerCase() === 'online').length);
const upcomingCount = computed(() => {
    const now = Date.now();
    return appointments.value.filter((row) => !row.start_time || new Date(row.start_time).getTime() >= now - 60 * 60 * 1000).length;
});

function isMineAssistant(row) {
    if (typeof row.owned === 'boolean') {
        return row.owned;
    }
    return !row.readonly;
}

const mineAssistants = computed(() => assistants.value.filter(isMineAssistant).length);
const systemAssistants = computed(() => assistants.value.length - mineAssistants.value);

const focusStats = computed(() => [
    {
        label: 'Assistants',
        value: `${mineAssistants.value}/${systemAssistants.value}`,
        hint: 'mine / system',
        to: '/assistants',
    },
    {
        label: 'CronBots',
        value: `${activeCronbots.value}/${cronbots.value.length || 0}`,
        hint: 'active on schedule',
        to: '/cronbots',
    },
    {
        label: 'My Queue',
        value: `${activeQueues.value}/${queues.value.length || 0}`,
        hint: 'polling mail',
        to: '/queues',
    },
    {
        label: 'Richbots',
        value: `${onlineRemotes.value}/${remotes.value.length || 0}`,
        hint: 'online in the field',
        to: '/remote-richbots',
        tone: onlineRemotes.value ? 'ok' : '',
    },
]);

const stats = computed(() => [
    pendingCount.value ? { label: 'Approvals waiting', value: pendingCount.value, to: '/approvals', tone: 'warn' } : null,
    { label: 'Assistants', value: `${mineAssistants.value} mine · ${systemAssistants.value} system`, to: '/assistants' },
    { label: 'Your conversations', value: conversationTotal.value, to: '/conversations' },
    { label: 'Your tools', value: tools.value.length, to: '/tools' },
    session.can(['user']) ? { label: 'Your contacts', value: contacts.value.length, to: '/contacts' } : null,
    session.can(['user']) ? { label: 'Upcoming', value: upcomingCount.value, to: '/appointments' } : null,
    session.can(['surveys_user']) ? { label: 'Surveys', value: surveys.value.length, to: '/surveys' } : null,
    session.can(['user']) ? { label: 'Integrations', value: integrations.value.length, to: '/integrations' } : null,
].filter(Boolean));

function startChat(row) {
    chat.start(row.id, row.name);
}

function lastMessage(row) {
    return snippet(row.last_message?.content || row.last_message || '');
}

function activityLabel(row) {
    return row.event_type || row.type || 'event';
}

function activityText(row) {
    return snippet(row.description || row.message || '');
}

function approvalDetail(row) {
    return approvalSummary(row);
}

async function approveRow(row) {
    try {
        await approvals.approve(row.id);
    } catch (e) {
        row._ran = e.data?.message || e.message;
    }
}

async function rejectRow(row) {
    try {
        await approvals.reject(row.id);
    } catch (e) {
        row._ran = e.data?.message || e.message;
    }
}

async function runCronbot(row) {
    try {
        await api.post(`/scheduled-cronbots/${row.id}/trigger`, {});
        router.push('/cronbots/' + row.id);
    } catch (e) {
        row._ran = e.message;
    }
}

async function stepQueue(row) {
    try {
        await api.post(`/queues/${row.id}/step`, {});
        router.push('/queues/' + row.id);
    } catch (e) {
        row._ran = e.data?.message || e.message;
    }
}

function goChatWith(id) {
    const assistant = assistants.value.find((row) => String(row.id) === String(id)) || assistants.value[0];
    if (assistant) {
        startChat(assistant);
        router.push('/chat');
    } else {
        router.push('/chat');
    }
}

function cronSummary(row) {
    return row.assistant?.name || row.conversation_path?.name || snippet(row.prompt, 70) || 'No assistant or prompt yet';
}

function queueSteps(row) {
    const steps = row.normalized_steps || row.steps || [];
    return Array.isArray(steps) ? steps.length : 0;
}

function openCronbot(row) {
    router.push('/cronbots/' + row.id);
}

function openQueue(row) {
    router.push('/queues/' + row.id);
}

function openRemote(row) {
    router.push('/remote-richbots/' + row.id);
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>{{ greeting }}</h1>
            <p class="rb-muted rb-dash-sub">Token use, scheduled assistants (CronBots), incoming mail (queues), and field devices (Richbots).</p>
        </div>
        <div class="rb-row-actions">
            <RouterLink class="rb-btn" to="/cronbots/create">New CronBot</RouterLink>
            <RouterLink class="rb-btn ghost" to="/queues/create">New queue</RouterLink>
            <button class="rb-btn ghost" type="button" @click="goChatWith()">Start chat</button>
        </div>
    </div>

    <input v-model="q" class="rb-search" placeholder="Filter CronBots, queues, Richbots, conversations…">
    <LoadingState v-if="loading" label="Loading your dashboard…" />
    <p v-for="(err, i) in errors" :key="i" class="rb-error">{{ err }}</p>

    <template v-if="!loading">
    <TokenBudgetWidget v-if="budget" :budget="budget" />

    <div class="rb-stats rb-stats-focus">
        <RouterLink v-for="stat in focusStats" :key="stat.label" class="rb-stat" :class="stat.tone" :to="stat.to">
            <span class="rb-focus-kicker">{{ stat.label }}</span>
            <strong>{{ stat.value }}</strong>
            <span class="rb-muted">{{ stat.hint }}</span>
        </RouterLink>
    </div>

    <div class="rb-focus-grid">
        <section class="rb-focus-card">
            <div class="rb-card-head">
                <h2>CronBots</h2>
                <RouterLink to="/cronbots">View all</RouterLink>
            </div>
            <p class="rb-muted" style="margin:0 0 0.75rem">Scheduled assistants. Run now, or wait for the hour.</p>
            <article
                v-for="row in shownCronbots"
                :key="row.id"
                class="rb-cron-card"
                @click="openCronbot(row)"
            >
                <div class="rb-cron-main">
                    <div class="rb-cron-title">
                        <strong><RouterLink :to="'/cronbots/' + row.id" @click.stop>{{ row.name }}</RouterLink></strong>
                        <span class="rb-pill" :class="row.is_active ? 'ok' : 'bad'">{{ row.is_active ? 'active' : 'paused' }}</span>
                    </div>
                    <p class="rb-muted rb-clip">{{ cronSummary(row) }}</p>
                    <p class="rb-muted">Next {{ relativeTime(row.next_run_at) }}</p>
                    <p v-if="row._ran" class="rb-muted">{{ row._ran }}</p>
                </div>
                <div class="rb-row-actions" @click.stop>
                    <button class="rb-btn sm" type="button" @click="runCronbot(row)">Run</button>
                </div>
            </article>
            <div v-if="!shownCronbots.length" class="rb-empty">
                <p>{{ q ? 'No CronBots match.' : 'Nothing on a timer yet.' }}</p>
                <div v-if="!q" class="rb-empty-actions">
                    <RouterLink class="rb-btn sm" to="/cronbots/create">New CronBot</RouterLink>
                </div>
            </div>
        </section>

        <section class="rb-focus-card">
            <div class="rb-card-head">
                <h2>My Queue</h2>
                <RouterLink to="/queues">View all</RouterLink>
            </div>
            <p class="rb-muted" style="margin:0 0 0.75rem">Mailbox or webhook in, assistants out. Step one to test, then leave it on.</p>
            <article
                v-for="row in shownQueues"
                :key="row.id"
                class="rb-cron-card"
                @click="openQueue(row)"
            >
                <div class="rb-cron-main">
                    <div class="rb-cron-title">
                        <strong><RouterLink :to="'/queues/' + row.id" @click.stop>{{ row.name }}</RouterLink></strong>
                        <span class="rb-pill" :class="row.is_active ? 'ok' : 'bad'">{{ row.is_active ? 'on' : 'off' }}</span>
                    </div>
                    <p class="rb-muted rb-clip">{{ queueSource(row) }} · {{ queueSteps(row) }} step{{ queueSteps(row) === 1 ? '' : 's' }}</p>
                    <p class="rb-muted">{{ row.items_count || 0 }} items<template v-if="row.last_run_at"> · last {{ relativeTime(row.last_run_at) }}</template></p>
                    <p v-if="row._ran" class="rb-muted">{{ row._ran }}</p>
                </div>
                <div class="rb-row-actions" @click.stop>
                    <button class="rb-btn sm" type="button" @click="stepQueue(row)">Step</button>
                </div>
            </article>
            <div v-if="!shownQueues.length" class="rb-empty">
                <p>{{ q ? 'No queues match.' : 'No queues yet.' }}</p>
                <div v-if="!q" class="rb-empty-actions">
                    <RouterLink class="rb-btn sm" to="/queues/create">New queue</RouterLink>
                </div>
            </div>
        </section>

        <section class="rb-focus-card">
            <div class="rb-card-head">
                <h2>Richbots</h2>
                <RouterLink to="/remote-richbots">View all</RouterLink>
            </div>
            <p class="rb-muted" style="margin:0 0 0.75rem">Devices that check in, take orders, and send what they saw.</p>
            <article
                v-for="row in shownRemotes"
                :key="row.id"
                class="rb-cron-card"
                @click="openRemote(row)"
            >
                <div class="rb-cron-main">
                    <div class="rb-cron-title">
                        <strong><RouterLink :to="'/remote-richbots/' + row.id" @click.stop>{{ row.name }}</RouterLink></strong>
                        <span class="rb-pill" :class="statusTone(row.status)">{{ row.status || 'unknown' }}</span>
                    </div>
                    <p class="rb-muted rb-clip">{{ row.location || row.ip_address || 'No location' }}</p>
                    <p class="rb-muted">Last seen {{ relativeTime(row.last_seen) }}</p>
                </div>
                <div class="rb-row-actions" @click.stop>
                    <RouterLink class="rb-btn sm ghost" :to="'/remote-richbots/' + row.id">Open</RouterLink>
                </div>
            </article>
            <div v-if="!shownRemotes.length" class="rb-empty">
                <p>{{ q ? 'No devices match.' : 'No remote Richbots yet.' }}</p>
                <div v-if="!q" class="rb-empty-actions">
                    <RouterLink class="rb-btn sm ghost" to="/remote-richbots">Set one up</RouterLink>
                </div>
            </div>
        </section>
    </div>

    <section v-if="shownApprovals.length || pendingCount" class="rb-card">
        <div class="rb-card-head">
            <h2>Approvals</h2>
            <RouterLink to="/approvals">View all</RouterLink>
        </div>
        <table class="rb-table">
            <thead><tr><th>Tool</th><th>When</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in shownApprovals" :key="row.id">
                    <td>
                        <strong>{{ row.tool_name }}</strong>
                        <div class="rb-muted">#{{ row.id }} {{ row.assistant_name || '' }}</div>
                        <div class="rb-clip">{{ approvalDetail(row) }}</div>
                        <div v-if="row._ran" class="rb-muted">{{ row._ran }}</div>
                    </td>
                    <td class="rb-nowrap">{{ relativeTime(row.created_at) }}</td>
                    <td class="rb-row-actions">
                        <button class="rb-btn sm" type="button" :disabled="approvals.acting" @click="approveRow(row)">Approve</button>
                        <button class="rb-btn sm danger" type="button" :disabled="approvals.acting" @click="rejectRow(row)">Reject</button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!shownApprovals.length" class="rb-empty">{{ q ? 'No approvals match.' : 'Nothing waiting.' }}</p>
    </section>

    <div v-if="stats.length" class="rb-stats rb-dash-secondary">
        <RouterLink v-for="stat in stats" :key="stat.label" class="rb-stat" :class="stat.tone" :to="stat.to">
            <span class="rb-muted">{{ stat.label }}</span>
            <strong>{{ stat.value }}</strong>
        </RouterLink>
    </div>

    <div class="rb-grid">
        <section class="rb-card">
            <div class="rb-card-head">
                <h2>Assistants</h2>
                <RouterLink to="/assistants">View all</RouterLink>
            </div>
            <table class="rb-table">
                <thead><tr><th>Name</th><th>Model</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="row in shownAssistants" :key="row.id">
                        <td>
                            <strong>{{ row.name }}</strong>
                            <div class="rb-muted rb-clip">{{ snippet(row.system_message, 70) }}</div>
                        </td>
                        <td>
                            {{ row.model?.name || '—' }}
                            <span class="rb-pill" :class="row.is_public ? 'ok' : ''">{{ row.is_public ? 'public' : 'private' }}</span>
                        </td>
                        <td class="rb-row-actions">
                            <button class="rb-btn sm" type="button" @click="startChat(row)">Chat</button>
                            <RouterLink class="rb-btn sm ghost" :to="'/assistants/' + row.id">{{ row.readonly ? 'Details' : 'Edit' }}</RouterLink>
                        </td>
                    </tr>
                </tbody>
            </table>
            <div v-if="!shownAssistants.length" class="rb-empty">
                <p>{{ q ? 'No assistants match.' : 'No assistants yet.' }}</p>
                <div v-if="!q" class="rb-empty-actions">
                    <RouterLink class="rb-btn sm" to="/assistants">Browse assistants</RouterLink>
                    <button class="rb-btn sm ghost" type="button" @click="goChatWith()">Start chat</button>
                </div>
            </div>
        </section>

        <section class="rb-card">
            <div class="rb-card-head">
                <h2>Recent conversations</h2>
                <span class="rb-muted">{{ formatTokens(conversationTokenTotal) }} stored · <RouterLink to="/conversations">View all</RouterLink></span>
            </div>
            <table class="rb-table">
                <thead><tr><th>Conversation</th><th>Tokens</th><th>When</th></tr></thead>
                <tbody>
                    <tr v-for="row in shownConversations" :key="row.id" class="rb-click-row" @click="chat.openConversation(row.id, row.assistant_name)">
                        <td>
                            <strong>{{ row.title || 'Untitled' }}</strong>
                            <div class="rb-muted">{{ row.assistant_name || 'No assistant' }} · {{ row.type || 'chat' }}</div>
                            <div class="rb-clip">{{ lastMessage(row) }}</div>
                        </td>
                        <td class="rb-nowrap">
                            {{ formatTokens(row.tokens) }}
                            <div class="rb-muted">{{ row.messages || 0 }} msg</div>
                        </td>
                        <td class="rb-nowrap">{{ relativeTime(row.updated_at) }}</td>
                    </tr>
                </tbody>
            </table>
            <div v-if="!shownConversations.length" class="rb-empty">
                <p>{{ q ? 'No conversations match.' : 'No conversations yet.' }}</p>
                <div v-if="!q" class="rb-empty-actions">
                    <button class="rb-btn sm" type="button" @click="goChatWith()">Start chat</button>
                </div>
            </div>
        </section>

        <section v-if="session.can(['user'])" class="rb-card">
            <div class="rb-card-head">
                <h2>Upcoming appointments</h2>
                <RouterLink to="/appointments">View all</RouterLink>
            </div>
            <table class="rb-table">
                <thead><tr><th>Title</th><th>Start</th></tr></thead>
                <tbody>
                    <tr v-for="row in shownAppointments" :key="row.id">
                        <td><RouterLink :to="'/appointments/' + row.id">{{ row.title }}</RouterLink></td>
                        <td class="rb-nowrap">{{ scheduleWhen(row.start_time) }}</td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!shownAppointments.length" class="rb-empty">{{ q ? 'No appointments match.' : 'Nothing upcoming.' }}</p>
        </section>

        <section v-if="session.can(['user'])" class="rb-card">
            <div class="rb-card-head">
                <h2>Contacts</h2>
                <RouterLink to="/contacts">View all</RouterLink>
            </div>
            <table class="rb-table">
                <thead><tr><th>Name</th><th>Reach</th></tr></thead>
                <tbody>
                    <tr v-for="row in shownContacts" :key="row.id">
                        <td><RouterLink :to="'/contacts/' + row.id">{{ contactName(row) }}</RouterLink></td>
                        <td>
                            <div>{{ row.email || '—' }}</div>
                            <div class="rb-muted rb-nowrap">{{ formatPhone(row.phone) }}</div>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!shownContacts.length" class="rb-empty">{{ q ? 'No contacts match.' : 'No contacts yet.' }}</p>
        </section>
    </div>

    <section class="rb-card">
        <div class="rb-card-head">
            <h2>Recent activity</h2>
            <RouterLink to="/notifications">Notifications</RouterLink>
        </div>
        <table class="rb-table">
            <thead><tr><th>When</th><th>Type</th><th>Detail</th></tr></thead>
            <tbody>
                <tr v-for="row in shownActivity" :key="row.id">
                    <td class="rb-nowrap">{{ relativeTime(row.created_at) }}</td>
                    <td><span class="rb-pill">{{ activityLabel(row) }}</span></td>
                    <td class="rb-clip">{{ activityText(row) }}</td>
                </tr>
            </tbody>
        </table>
        <p v-if="!shownActivity.length" class="rb-empty">{{ q ? 'No activity matches.' : 'No recent events.' }}</p>
    </section>
    </template>
</template>
