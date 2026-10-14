<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { api } from '../api/client';
import { asList, filterRows, relativeTime, snippet } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { useEasyModeStore } from '../stores/easyMode';
import { usePageLoad } from '../usePageLoad';

const easy = useEasyModeStore();
const { loading, withLoad } = usePageLoad();
const error = ref('');
const notice = ref('');
const q = ref('');
const data = ref({
    configured: false,
    reachable: false,
    domains: [],
    addresses: [],
    managed_domains: [],
    error: null,
});
const saving = ref(false);
const showCreate = ref(false);
const showReset = ref(false);
const showMail = ref(false);
const mailLoading = ref(false);
const mailAttempted = ref(false);
const messages = ref([]);
const openedMessage = ref(null);
const createForm = reactive({
    domain: '',
    local_part: '',
    name: '',
    password: '',
});
const resetForm = reactive({
    email: '',
    password: '',
});
const mailForm = reactive({
    email: '',
    password: '',
    limit: 25,
});

const domains = computed(() => data.value.domains || []);
const outbound = computed(() => asList(data.value.outbound));
const addresses = computed(() => asList(data.value.addresses));
const shown = computed(() => filterRows(addresses.value, q.value, ['address', 'type', 'name', 'goto']));
const mailboxCount = computed(() => addresses.value.filter((row) => row.type === 'mailbox').length);
const portalOk = computed(() => data.value.configured && data.value.reachable !== false && !data.value.error);
const portalLabel = computed(() => {
    if (!data.value.configured) {
        return 'not configured';
    }
    if (data.value.reachable === false || data.value.error) {
        return 'unreachable';
    }
    return 'configured';
});

async function load() {
    const ctrl = new AbortController();
    const timer = window.setTimeout(() => ctrl.abort(), 12000);
    try {
        const payload = await api.get('/admin/mail', { signal: ctrl.signal });
        data.value = payload;
        error.value = payload.error || '';
        if (!createForm.domain && data.value.managed_domains?.length) {
            createForm.domain = data.value.managed_domains[0];
        }
    } catch (e) {
        if (e.name === 'AbortError') {
            error.value = 'Mail portal did not respond in time. The mail VM may be unreachable.';
            data.value = { ...data.value, reachable: false, error: error.value };
        } else {
            throw e;
        }
    } finally {
        window.clearTimeout(timer);
    }
}

onMounted(async () => {
    try {
        await withLoad(load);
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
});
watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.data?.message || e.message; });
});

function checkTone(status) {
    const value = String(status || '').toLowerCase();
    if (value === 'ok' || value === 'pass') {
        return 'ok';
    }
    if (value === 'warn' || value === 'warning') {
        return 'warn';
    }
    if (!value) {
        return '';
    }
    return 'bad';
}

function checkLabel(row, key) {
    return row.check_status?.[key] || '—';
}

function typeTone(type) {
    if (type === 'mailbox') {
        return 'ok';
    }
    if (type === 'catch_all') {
        return 'warn';
    }
    return '';
}

function openCreate() {
    error.value = '';
    createForm.local_part = '';
    createForm.name = '';
    createForm.password = '';
    if (!createForm.domain && data.value.managed_domains?.length) {
        createForm.domain = data.value.managed_domains[0];
    }
    showCreate.value = true;
}

function openReset(row) {
    error.value = '';
    resetForm.email = row.address || row.email || '';
    resetForm.password = '';
    showReset.value = true;
}

function openMail(row) {
    error.value = '';
    mailForm.email = row.address || row.email || '';
    mailForm.password = '';
    mailForm.limit = 25;
    messages.value = [];
    openedMessage.value = null;
    mailAttempted.value = false;
    mailLoading.value = false;
    showMail.value = true;
}

async function createMailbox() {
    error.value = '';
    notice.value = '';
    saving.value = true;
    try {
        const result = await api.post('/admin/mail/mailboxes', {
            domain: createForm.domain,
            local_part: createForm.local_part,
            name: createForm.name || undefined,
            password: createForm.password || undefined,
        });
        showCreate.value = false;
        const email = result.email || result.mailbox?.email;
        notice.value = result.password_generated
            ? `Created ${email}. Generated password (shown once): ${result.password}`
            : `Created ${email}.`;
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        saving.value = false;
    }
}

async function resetPassword() {
    error.value = '';
    notice.value = '';
    saving.value = true;
    try {
        const result = await api.post('/admin/mail/mailboxes/reset-password', {
            email: resetForm.email,
            password: resetForm.password || undefined,
        });
        showReset.value = false;
        notice.value = result.password_generated
            ? `Password reset for ${result.email}. Generated password (shown once): ${result.password}`
            : `Password reset for ${result.email}.`;
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        saving.value = false;
    }
}

async function removeMailbox(row) {
    const email = row.address || row.email;
    if (!email || row.type !== 'mailbox') {
        return;
    }
    if (!confirm(`Delete mailbox ${email}? This applies immediately on the mail server.`)) {
        return;
    }
    error.value = '';
    notice.value = '';
    try {
        await api.del('/admin/mail/mailboxes', { email });
        notice.value = `Deleted ${email}.`;
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function loadMessages() {
    error.value = '';
    mailLoading.value = true;
    mailAttempted.value = true;
    openedMessage.value = null;
    try {
        const result = await api.post('/admin/mail/messages', {
            email: mailForm.email,
            password: mailForm.password,
            limit: mailForm.limit || 25,
        });
        messages.value = asList(result, ['messages', 'data']);
    } catch (e) {
        error.value = e.data?.message || e.message;
        messages.value = [];
    } finally {
        mailLoading.value = false;
    }
}

async function openMessage(row) {
    const id = row.id ?? row.uid;
    if (id == null || id === '') {
        openedMessage.value = row;
        return;
    }
    error.value = '';
    mailLoading.value = true;
    try {
        const result = await api.post('/admin/mail/messages', {
            email: mailForm.email,
            password: mailForm.password,
            id: String(id),
        });
        openedMessage.value = result.message || result;
    } catch (e) {
        error.value = e.data?.message || e.message;
        openedMessage.value = row;
    } finally {
        mailLoading.value = false;
    }
}

function messageFrom(row) {
    return row.from || row.raw?.from || '—';
}

function messageBody(row) {
    return row.body || row.snippet || row.raw?.body || row.raw?.text || '';
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Email</h1>
            <p class="rb-muted">Managed domains and mailboxes on the mail server. Create, delete, and password reset apply immediately.</p>
        </div>
        <button class="rb-btn" type="button" @click="openCreate">Add mailbox</button>
    </div>
    <p v-if="error && !showCreate && !showReset && !showMail" class="rb-error">{{ error }}</p>
    <p v-if="notice" class="rb-ok">{{ notice }}</p>
    <LoadingState v-if="loading" label="Loading mail portal…" />
    <template v-else>
        <div class="rb-stats">
            <div class="rb-stat">
                <span class="rb-muted">Portal</span>
                <strong>
                    <span class="rb-pill" :class="portalOk ? 'ok' : 'bad'">{{ portalLabel }}</span>
                </strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Managed domains</span>
                <strong>{{ domains.length }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Mailboxes</span>
                <strong>{{ mailboxCount }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Addresses</span>
                <strong>{{ addresses.length }}</strong>
            </div>
        </div>

        <section class="rb-card">
            <div class="rb-card-head"><h2>Outbound log</h2></div>
            <table v-if="outbound.length" class="rb-table">
                <thead>
                    <tr>
                        <th>Recipient</th>
                        <th>Subject</th>
                        <th>When</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in outbound" :key="row.id">
                        <td>{{ row.to || '—' }}</td>
                        <td>{{ row.subject || '(no subject)' }}</td>
                        <td class="rb-muted">{{ relativeTime(row.at) }}</td>
                    </tr>
                </tbody>
            </table>
            <p v-else class="rb-empty">No outbound mail yet.</p>
        </section>

        <section class="rb-card">
            <div class="rb-card-head"><h2>Managed domains</h2></div>
            <table v-if="domains.length" class="rb-table">
                <thead>
                    <tr>
                        <th>Domain</th>
                        <th>Status</th>
                        <th>MX</th>
                        <th>SPF</th>
                        <th>DKIM</th>
                        <th>DMARC</th>
                        <th>Boxes</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in domains" :key="row.domain">
                        <td>
                            <strong>{{ row.domain }}</strong>
                            <div class="rb-muted">{{ row.description || (row.visible_on_mail_server ? 'on mail server' : 'not visible on mail server') }}</div>
                        </td>
                        <td>
                            <span class="rb-pill" :class="row.health_ok ? 'ok' : 'bad'">{{ row.health_ok ? 'healthy' : (row.visible_on_mail_server ? 'unhealthy' : 'unreachable') }}</span>
                            <span v-if="row.active" class="rb-pill ok">active</span>
                        </td>
                        <td><span class="rb-pill" :class="checkTone(checkLabel(row, 'mx'))">{{ checkLabel(row, 'mx') }}</span></td>
                        <td><span class="rb-pill" :class="checkTone(checkLabel(row, 'spf'))">{{ checkLabel(row, 'spf') }}</span></td>
                        <td><span class="rb-pill" :class="checkTone(checkLabel(row, 'dkim_dns'))">{{ checkLabel(row, 'dkim_dns') }}</span></td>
                        <td><span class="rb-pill" :class="checkTone(checkLabel(row, 'dmarc'))">{{ checkLabel(row, 'dmarc') }}</span></td>
                        <td>{{ row.mailboxes }}</td>
                    </tr>
                </tbody>
            </table>
            <p v-else class="rb-empty">{{ data.configured ? (data.error || 'No managed domains. Set MAIL_PORTAL_DOMAINS.') : 'Mail portal is not configured.' }}</p>
        </section>

        <input v-model="q" class="rb-search" placeholder="Search addresses…">
        <section class="rb-card">
            <div class="rb-card-head"><h2>Addresses</h2></div>
            <table v-if="shown.length" class="rb-table">
                <thead>
                    <tr>
                        <th>Address</th>
                        <th>Type</th>
                        <th>Name</th>
                        <th>Delivers to</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in shown" :key="row.address + row.type">
                        <td>
                            <strong>{{ row.address }}</strong>
                            <div class="rb-muted">{{ relativeTime(row.modified || row.created) }}</div>
                        </td>
                        <td><span class="rb-pill" :class="typeTone(row.type)">{{ row.type }}</span></td>
                        <td>{{ row.name || '—' }}</td>
                        <td class="rb-clip">{{ row.goto || '—' }}</td>
                        <td class="rb-row-actions">
                            <template v-if="row.type === 'mailbox'">
                                <button class="rb-btn sm ghost" type="button" @click="openMail(row)">Mail</button>
                                <button class="rb-btn sm ghost" type="button" @click="openReset(row)">Reset password</button>
                                <button class="rb-btn sm danger" type="button" @click="removeMailbox(row)">Delete</button>
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-else class="rb-empty">{{ q ? 'No addresses match.' : 'No addresses on managed domains.' }}</p>
        </section>
    </template>

    <FormModal v-if="showCreate" title="Add mailbox" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="createMailbox">
            <label>Domain</label>
            <select v-model="createForm.domain" class="rb-select" required>
                <option v-for="name in data.managed_domains" :key="name" :value="name">{{ name }}</option>
            </select>
            <label>Local part</label>
            <input v-model="createForm.local_part" class="rb-input" placeholder="info" required autofocus>
            <label>Display name</label>
            <input v-model="createForm.name" class="rb-input" placeholder="Optional">
            <label>Password</label>
            <input v-model="createForm.password" class="rb-input" type="password" placeholder="Leave blank to generate" minlength="8">
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Creating…' : 'Create mailbox' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showReset" title="Reset password" @close="showReset = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="resetPassword">
            <label>Mailbox</label>
            <input v-model="resetForm.email" class="rb-input" type="email" required>
            <label>New password</label>
            <input v-model="resetForm.password" class="rb-input" type="password" placeholder="Leave blank to generate" minlength="8">
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Resetting…' : 'Reset password' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showMail" title="Mailbox messages" @close="showMail = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="loadMessages">
            <label>Mailbox</label>
            <input v-model="mailForm.email" class="rb-input" type="email" required>
            <label>Password</label>
            <input v-model="mailForm.password" class="rb-input" type="password" required>
            <label>Limit</label>
            <input v-model.number="mailForm.limit" class="rb-input" type="number" min="1" max="100">
            <button class="rb-btn" type="submit" :disabled="mailLoading">{{ mailLoading ? 'Loading…' : 'List mail' }}</button>
        </form>
        <table v-if="messages.length" class="rb-table">
            <thead><tr><th>From</th><th>Subject</th><th>When</th></tr></thead>
            <tbody>
                <tr v-for="row in messages" :key="row.id || row.uid || row.subject" @click="openMessage(row)" style="cursor:pointer">
                    <td>{{ messageFrom(row) }}</td>
                    <td>
                        <div class="rb-clip">{{ row.subject || '(no subject)' }}</div>
                        <div class="rb-muted">{{ snippet(row.snippet || '', 80) }}</div>
                    </td>
                    <td class="rb-nowrap">{{ relativeTime(row.date) }}</td>
                </tr>
            </tbody>
        </table>
        <p v-else-if="!mailLoading" class="rb-empty">{{ mailAttempted ? 'No messages in this mailbox.' : 'Enter the mailbox password to list messages.' }}</p>
        <div v-if="openedMessage" class="rb-card" style="margin-top:0.75rem">
            <div class="rb-card-head"><h2>{{ openedMessage.subject || 'Message' }}</h2></div>
            <p class="rb-muted">{{ messageFrom(openedMessage) }} · {{ relativeTime(openedMessage.date) }}</p>
            <pre style="white-space:pre-wrap;font-size:13px">{{ messageBody(openedMessage) || snippet(JSON.stringify(openedMessage.raw || openedMessage, null, 2), 2000) }}</pre>
        </div>
    </FormModal>
</template>
