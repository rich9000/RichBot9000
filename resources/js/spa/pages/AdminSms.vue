<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { api } from '../api/client';
import { asList, filterRows, relativeTime, snippet } from '../format';
import { useSessionStore } from '../stores/session';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';

const props = defineProps({
    embedded: { type: Boolean, default: false },
    panel: { type: String, default: 'log' },
});
const emit = defineEmits(['sent']);

const session = useSessionStore();
const { loading, withLoad } = usePageLoad();
const tab = ref('log');
const activeTab = computed(() => (props.embedded ? props.panel : tab.value));
const rows = ref([]);
const twilioRows = ref([]);
const contacts = ref([]);
const fromLines = ref([]);
const status = ref(null);
const error = ref('');
const notice = ref('');
const q = ref('');
const direction = ref('');
const sending = ref(false);
const loadingTwilio = ref(false);
const form = reactive({
    to: '',
    body: '',
    from: '',
});

const shown = computed(() => {
    let list = rows.value;
    if (direction.value) {
        list = list.filter((row) => row.direction === direction.value);
    }
    return filterRows(list, q.value, ['body', 'from_number', 'to_number', 'status', 'user.name', 'direction']);
});

function tone(row) {
    const value = String(row.status || row.direction || '').toLowerCase();
    if (['delivered', 'sent', 'received', 'incoming'].includes(value)) {
        return 'ok';
    }
    if (['failed', 'undelivered', 'error'].includes(value)) {
        return 'bad';
    }
    return '';
}

async function loadLog() {
    const data = await api.get('/sms');
    rows.value = asList(data, ['data']);
}

async function loadLines() {
    try {
        fromLines.value = asList(await api.get('/phone-numbers?pick=1&direction=outbound&provider=twilio'));
    } catch (e) {
        fromLines.value = [];
    }
}

async function loadStatus() {
    status.value = await api.get('/sms/status');
    if (!form.from && status.value?.from) {
        form.from = status.value.from;
    }
    if (!form.to && session.user?.phone_number) {
        form.to = session.user.phone_number;
    }
}

async function loadContacts() {
    try {
        const data = await api.get('/contacts');
        contacts.value = asList(data, ['data', 'contacts']).filter((row) => row.phone);
    } catch (e) {
        contacts.value = [];
    }
}

async function loadTwilio() {
    loadingTwilio.value = true;
    error.value = '';
    try {
        twilioRows.value = asList(await api.get('/sms/twilio'));
    } catch (e) {
        error.value = e.data?.message || e.message;
        twilioRows.value = [];
    } finally {
        loadingTwilio.value = false;
    }
}

async function load() {
    await Promise.all([loadLog(), loadStatus(), loadContacts(), loadLines()]);
    if (fromLines.value.length) {
        form.from = '';
    }
}

async function send() {
    error.value = '';
    notice.value = '';
    sending.value = true;
    try {
        const data = await api.post('/sms/send', {
            to: form.to,
            body: form.body,
            from: form.from || undefined,
        });
        notice.value = data.message || 'SMS sent.';
        form.body = '';
        await loadLog();
        if (props.embedded) {
            emit('sent');
        } else {
            tab.value = 'log';
        }
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        sending.value = false;
    }
}

function useContact(row) {
    form.to = row.phone;
    if (!props.embedded) {
        tab.value = 'send';
    }
}

function setTab(next) {
    tab.value = next;
    error.value = '';
    if (next === 'twilio' && !twilioRows.value.length) {
        loadTwilio();
    }
}

watch(activeTab, (next) => {
    if (next === 'twilio' && !twilioRows.value.length && !loadingTwilio.value) {
        loadTwilio();
    }
}, { immediate: true });

onMounted(async () => {
    try {
        await withLoad(load);
    } catch (e) {
        error.value = e.message;
    }
});
</script>

<template>
    <div v-if="!embedded" class="rb-header">
        <div>
            <h1>Messages</h1>
            <p class="rb-muted">Twilio outbound tests, the app log, and account status.</p>
        </div>
        <button class="rb-btn" type="button" @click="setTab('send')">Send test</button>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <p v-if="notice" class="rb-ok">{{ notice }}</p>

    <div v-if="!embedded" class="rb-tabs" style="margin-bottom:1rem">
        <button class="rb-tab" :class="{ on: activeTab === 'log' }" type="button" @click="setTab('log')">Log</button>
        <button class="rb-tab" :class="{ on: activeTab === 'send' }" type="button" @click="setTab('send')">Send test</button>
        <button class="rb-tab" :class="{ on: activeTab === 'twilio' }" type="button" @click="setTab('twilio')">Twilio log</button>
    </div>

    <LoadingState v-if="loading" label="Loading SMS…" />

    <template v-else-if="activeTab === 'log'">
        <div class="rb-field-row" style="margin-bottom:0.75rem">
            <select v-model="direction" class="rb-select">
                <option value="">All directions</option>
                <option value="outgoing">Outgoing</option>
                <option value="incoming">Incoming</option>
            </select>
            <input v-model="q" class="rb-search" style="margin:0" placeholder="Search body, numbers…">
        </div>
        <div class="rb-card">
            <table class="rb-table">
                <thead><tr><th>When</th><th>Dir</th><th>From</th><th>To</th><th>Body</th><th>Status</th></tr></thead>
                <tbody>
                    <tr v-for="row in shown" :key="row.id">
                        <td class="rb-nowrap">{{ relativeTime(row.created_at) }}</td>
                        <td><span class="rb-pill" :class="row.direction === 'incoming' ? 'ok' : ''">{{ row.direction }}</span></td>
                        <td>{{ row.from_number }}</td>
                        <td>{{ row.to_number }}</td>
                        <td>
                            <div class="rb-clip">{{ snippet(row.body, 90) }}</div>
                            <div v-if="row.user" class="rb-muted">{{ row.user.name }}</div>
                        </td>
                        <td><span class="rb-pill" :class="tone(row)">{{ row.status || '—' }}</span></td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!shown.length" class="rb-empty">{{ q || direction ? 'No messages match.' : 'No SMS logged yet. Send a test to write the first row.' }}</p>
        </div>
    </template>

    <template v-else-if="activeTab === 'send'">
        <div class="rb-grid">
            <section class="rb-card">
                <div class="rb-card-head"><h2>Send a test SMS</h2></div>
                <form @submit.prevent="send">
                    <label>To</label>
                    <input v-model="form.to" class="rb-input" type="tel" required placeholder="5551234567">
                    <label>From</label>
                    <select v-if="fromLines.length" v-model="form.from" class="rb-select">
                        <option value="">System default</option>
                        <option v-for="row in fromLines" :key="row.id" :value="row.e164 || row.number">
                            {{ row.name }} · {{ row.e164 || row.number }}
                        </option>
                    </select>
                    <select v-else-if="status?.numbers?.length" v-model="form.from" class="rb-select">
                        <option v-for="row in status.numbers" :key="row.phone_number" :value="row.phone_number">
                            {{ row.phone_number }}{{ row.friendly_name ? ` · ${row.friendly_name}` : '' }}
                        </option>
                    </select>
                    <input v-else v-model="form.from" class="rb-input" type="tel" :placeholder="status?.from || 'Twilio from number'">
                    <label>Message</label>
                    <textarea v-model="form.body" class="rb-textarea" required maxlength="1600" placeholder="Test from RichBot"></textarea>
                    <p class="rb-muted">{{ form.body.length }} / 1600</p>
                    <button class="rb-btn" type="submit" :disabled="sending || !status?.configured">
                        {{ sending ? 'Sending…' : 'Send SMS' }}
                    </button>
                    <p v-if="status && !status.configured" class="rb-error">Twilio is not configured. Set TWILIO_SID, TWILIO_TOKEN, and TWILIO_FROM.</p>
                </form>
            </section>
            <section class="rb-card">
                <div class="rb-card-head"><h2>Quick fill</h2></div>
                <p class="rb-muted">Use a saved contact, or your own number.</p>
                <button
                    v-if="session.user?.phone_number"
                    class="rb-btn ghost"
                    type="button"
                    @click="form.to = session.user.phone_number"
                >Me · {{ session.user.phone_number }}</button>
                <p v-if="!contacts.length" class="rb-empty">No contacts with phone numbers.</p>
                <button
                    v-for="row in contacts.slice(0, 12)"
                    :key="row.id"
                    class="rb-btn ghost"
                    type="button"
                    style="margin:0.25rem 0.25rem 0 0"
                    @click="useContact(row)"
                >{{ row.name || row.email || row.phone }} · {{ row.phone }}</button>
            </section>
        </div>
    </template>

    <template v-else-if="activeTab === 'twilio'">
        <div v-if="!embedded" class="rb-stats">
            <div class="rb-stat">
                <span class="rb-muted">Twilio</span>
                <strong><span class="rb-pill" :class="status?.configured ? 'ok' : 'bad'">{{ status?.configured ? 'configured' : 'missing' }}</span></strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">From</span>
                <strong>{{ status?.from || '—' }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Account</span>
                <strong>{{ status?.account_sid || '—' }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Balance</span>
                <strong>{{ status?.balance != null ? status.balance : '—' }}</strong>
            </div>
        </div>
        <section v-if="!embedded" class="rb-card">
            <p class="rb-muted">Inbound webhook</p>
            <p><code>{{ status?.incoming_webhook }}</code></p>
            <p class="rb-muted">Point the Twilio number’s Messaging webhook here so replies land in the Log tab.</p>
        </section>
        <section class="rb-card">
            <div class="rb-card-head">
                <h2>Twilio message history</h2>
                <button class="rb-btn sm ghost" type="button" :disabled="loadingTwilio" @click="loadTwilio">
                    {{ loadingTwilio ? 'Loading…' : 'Refresh' }}
                </button>
            </div>
            <LoadingState v-if="loadingTwilio" label="Loading Twilio messages…" />
            <table v-else class="rb-table">
                <thead><tr><th>When</th><th>Dir</th><th>From</th><th>To</th><th>Body</th><th>Status</th></tr></thead>
                <tbody>
                    <tr v-for="row in twilioRows" :key="row.sid">
                        <td class="rb-nowrap">{{ relativeTime(row.created_at) }}</td>
                        <td><span class="rb-pill">{{ row.direction }}</span></td>
                        <td>{{ row.from }}</td>
                        <td>{{ row.to }}</td>
                        <td class="rb-clip">{{ snippet(row.body, 90) }}</td>
                        <td><span class="rb-pill" :class="tone(row)">{{ row.status }}</span></td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!loadingTwilio && !twilioRows.length" class="rb-empty">No Twilio messages returned.</p>
        </section>
    </template>
</template>
