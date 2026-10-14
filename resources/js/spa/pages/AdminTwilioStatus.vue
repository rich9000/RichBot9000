<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import LoadingState from '../components/LoadingState.vue';
import { useEasyModeStore } from '../stores/easyMode';
import AdminSms from './AdminSms.vue';

const easy = useEasyModeStore();
const route = useRoute();
const router = useRouter();
const status = ref(null);
const error = ref('');
const loading = ref(true);

const pageTab = computed(() => {
    const tab = String(route.query.tab || 'account');
    if (tab === 'sms' || tab === 'send' || tab === 'twilio') {
        return tab;
    }
    return 'account';
});
const smsPanel = computed(() => {
    if (pageTab.value === 'send') {
        return 'send';
    }
    if (pageTab.value === 'twilio') {
        return 'twilio';
    }
    return 'log';
});
const pageTitle = computed(() => (pageTab.value === 'sms' ? 'Messages' : 'Twilio'));
const pageLead = computed(() => (
    pageTab.value === 'sms'
        ? 'Texts this app sent and received.'
        : 'Account and numbers, a send test, and Twilio’s own message history.'
));

function setPageTab(next) {
    router.replace({
        path: '/admin/twilio-status',
        query: next === 'account' ? {} : { tab: next },
    });
}

const balanceAmount = computed(() => {
    const n = Number(status.value?.balance);
    return Number.isFinite(n) ? n : null;
});

const balanceLabel = computed(() => {
    if (balanceAmount.value == null) {
        return status.value?.balance ?? '—';
    }
    const currency = status.value?.currency || 'USD';
    try {
        return new Intl.NumberFormat('en-US', { style: 'currency', currency }).format(balanceAmount.value);
    } catch {
        return `$${balanceAmount.value.toFixed(2)}`;
    }
});

const balanceTone = computed(() => {
    if (balanceAmount.value == null) {
        return '';
    }
    if (balanceAmount.value < 5) {
        return 'bad';
    }
    if (balanceAmount.value < 15) {
        return 'warn';
    }
    return '';
});

const balanceHint = computed(() => {
    if (balanceAmount.value == null) {
        return '';
    }
    if (balanceAmount.value < 5) {
        return 'Low — add credit soon';
    }
    if (balanceAmount.value < 15) {
        return 'Running low';
    }
    return '';
});

async function load() {
    status.value = await api.get('/admin/twilio-status');
}

onMounted(async () => {
    try {
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        loading.value = false;
    }
});
watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.data?.message || e.message; });
});
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>{{ pageTitle }}</h1>
            <p class="rb-muted">{{ pageLead }}</p>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>

    <div class="rb-tabs" style="margin-bottom:1rem">
        <button class="rb-tab" :class="{ on: pageTab === 'account' }" type="button" @click="setPageTab('account')">Account</button>
        <button class="rb-tab" :class="{ on: pageTab === 'sms' }" type="button" @click="setPageTab('sms')">Messages</button>
        <button class="rb-tab" :class="{ on: pageTab === 'send' }" type="button" @click="setPageTab('send')">Send</button>
        <button class="rb-tab" :class="{ on: pageTab === 'twilio' }" type="button" @click="setPageTab('twilio')">Twilio log</button>
    </div>

    <AdminSms v-if="pageTab !== 'account'" embedded :panel="smsPanel" @sent="setPageTab('sms')" />

    <template v-else>
        <LoadingState v-if="loading" label="Loading Twilio…" />
        <template v-else-if="status">
            <p v-if="status.error" class="rb-error">{{ status.error }}</p>
            <div class="rb-stats">
                <div class="rb-stat">
                    <span class="rb-muted">Configured</span>
                    <strong>
                        <span class="rb-pill" :class="status.configured ? 'ok' : 'bad'">{{ status.configured ? 'yes' : 'no' }}</span>
                    </strong>
                </div>
                <div class="rb-stat">
                    <span class="rb-muted">From</span>
                    <strong class="rb-stat-name">{{ status.from || '—' }}</strong>
                </div>
                <div class="rb-stat">
                    <span class="rb-muted">Account</span>
                    <strong>{{ status.account_sid || '—' }}</strong>
                </div>
                <div class="rb-stat" :class="balanceTone">
                    <span class="rb-muted">Balance</span>
                    <strong>{{ balanceLabel }}</strong>
                    <span v-if="balanceHint" class="rb-stat-edit">{{ balanceHint }}</span>
                </div>
            </div>
            <section class="rb-card">
                <div class="rb-card-head"><h2>Webhooks this app expects</h2></div>
                <dl class="rb-kv">
                    <div>
                        <dt>Voice inbound</dt>
                        <dd><code>{{ status.voice_incoming }}</code></dd>
                    </div>
                    <div>
                        <dt>Conversation path</dt>
                        <dd><code>{{ status.conversation_path_call }}</code></dd>
                    </div>
                    <div>
                        <dt>SMS inbound</dt>
                        <dd><code>{{ status.sms_incoming }}</code></dd>
                    </div>
                </dl>
                <p class="rb-muted">Point a number at <code>/api/conversation-path-call/start/{pathId}</code>, or keep the shared <code>/voice/incoming</code> URL and set that DID on the path. Shared incoming still uses Survey Gate Keeper unless a path owns the number.</p>
            </section>
            <section class="rb-card">
                <div class="rb-card-head"><h2>Incoming numbers</h2></div>
                <table v-if="status.numbers?.length" class="rb-table">
                    <thead><tr><th>Number</th><th>Name</th><th>Voice</th><th>SMS</th><th>Voice URL</th></tr></thead>
                    <tbody>
                        <tr v-for="row in status.numbers" :key="row.phone_number">
                            <td>{{ row.phone_number }}</td>
                            <td>{{ row.friendly_name }}</td>
                            <td><span class="rb-pill" :class="row.voice ? 'ok' : ''">{{ row.voice ? 'voice' : '—' }}</span></td>
                            <td><span class="rb-pill" :class="row.sms ? 'ok' : ''">{{ row.sms ? 'sms' : '—' }}</span></td>
                            <td class="rb-clip">{{ row.voice_url || '—' }}</td>
                        </tr>
                    </tbody>
                </table>
                <p v-else class="rb-empty">{{ status.configured ? 'No numbers returned.' : 'Twilio is not configured.' }}</p>
            </section>
        </template>
    </template>
</template>
