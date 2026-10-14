<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import { api } from '../api/client';
import { asList } from '../format';
import LoadingState from '../components/LoadingState.vue';
import { useEasyModeStore } from '../stores/easyMode';

const route = useRoute();
const easy = useEasyModeStore();
const row = ref(null);
const paths = ref([]);
const status = ref(null);
const error = ref('');
const loading = ref(true);
const busy = ref('');
const pathId = ref('');
const role = ref('inbound');

const roles = computed(() => {
    const direction = row.value?.direction || 'both';
    const options = [];
    if (direction === 'inbound' || direction === 'both') {
        options.push({ value: 'inbound', label: 'Inbound entry' });
    }
    if (direction === 'outbound' || direction === 'both') {
        options.push({ value: 'outbound', label: 'Outbound entry' });
    }
    return options;
});

function providerLabel(value) {
    return value === 'sip_max_uc' ? 'SIP (Max UC)' : 'Twilio';
}

async function load() {
    const [line, pathRows] = await Promise.all([
        api.get(`/phone-numbers/${route.params.id}`),
        api.get('/conversation-paths'),
    ]);
    row.value = line;
    easy.setTitle([line.name, line.number || line.e164].filter(Boolean).join(' · '));
    paths.value = asList(pathRows);
    if (!roles.value.find((item) => item.value === role.value)) {
        role.value = roles.value[0]?.value || 'inbound';
    }
    if (!pathId.value && paths.value[0]) {
        pathId.value = String(paths.value[0].id);
    }
}

async function runTest() {
    busy.value = 'test';
    error.value = '';
    try {
        status.value = await api.post(`/phone-numbers/${route.params.id}/test`, {});
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        busy.value = '';
    }
}

onMounted(async () => {
    try {
        await load();
        await runTest();
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        loading.value = false;
    }
});
watch(() => String(route.params.id || ''), () => {
    if (!route.params.id) {
        return;
    }
    loading.value = true;
    load().then(runTest).catch((e) => {
        error.value = e.data?.message || e.message;
    }).finally(() => {
        loading.value = false;
    });
});

async function setFlag(kind, value) {
    busy.value = kind;
    error.value = '';
    try {
        row.value = await api.post(`/phone-numbers/${row.value.id}/${kind}`, {
            [kind === 'active' ? 'is_active' : 'is_default']: value,
        });
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        busy.value = '';
    }
}

async function assign() {
    if (!pathId.value) {
        error.value = 'Pick a conversation path.';
        return;
    }
    busy.value = 'assign';
    error.value = '';
    try {
        row.value = await api.post(`/phone-numbers/${row.value.id}/assign`, {
            conversation_path_id: Number(pathId.value),
            role: role.value,
        });
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        busy.value = '';
    }
}

async function unassign(item) {
    busy.value = 'assign';
    error.value = '';
    try {
        row.value = await api.post(`/phone-numbers/${row.value.id}/unassign`, {
            conversation_path_id: item.conversation_path_id,
            role: item.role,
        });
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        busy.value = '';
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/admin/phone-numbers">Phone numbers</RouterLink>
            <h1>{{ row?.name || 'Phone number' }}</h1>
            <p class="rb-muted">{{ row ? (row.e164 || row.number) : '' }}</p>
        </div>
        <div v-if="row" class="rb-row-actions">
            <button class="rb-btn ghost" type="button" :disabled="busy === 'active'" @click="setFlag('active', !row.is_active)">
                {{ row.is_active ? 'Disable' : 'Enable' }}
            </button>
            <button class="rb-btn ghost" type="button" :disabled="busy === 'default'" @click="setFlag('default', !row.is_default)">
                {{ row.is_default ? 'Clear default' : 'Set default' }}
            </button>
            <button class="rb-btn" type="button" :disabled="busy === 'test'" @click="runTest">
                {{ busy === 'test' ? 'Testing…' : 'Test' }}
            </button>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading number…" />
    <template v-if="row && !loading">
        <div class="rb-stats">
            <div class="rb-stat">
                <span class="rb-muted">Provider</span>
                <strong class="rb-stat-name">{{ providerLabel(row.provider) }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Direction</span>
                <strong class="rb-stat-name">{{ row.direction }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Access</span>
                <strong class="rb-stat-name">{{ row.access }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Status</span>
                <strong class="rb-stat-name">{{ row.is_active ? 'On' : 'Off' }}{{ row.is_default ? ' · default' : '' }}</strong>
            </div>
        </div>

        <div class="rb-grid">
            <section class="rb-card">
                <div class="rb-card-head"><h2>Status</h2></div>
                <p v-if="!status" class="rb-muted">Run a test to check this line.</p>
                <template v-else>
                    <p :class="status.ok ? 'rb-ok' : 'rb-error'">{{ status.summary }}</p>
                    <dl class="rb-kv">
                        <div v-if="status.twilio">
                            <dt>On Twilio account</dt>
                            <dd>{{ status.twilio.on_account ? 'Yes' : 'No' }}</dd>
                        </div>
                        <div v-if="status.twilio?.voice_url">
                            <dt>Voice URL</dt>
                            <dd><code>{{ status.twilio.voice_url }}</code></dd>
                        </div>
                        <div v-if="status.twilio?.sms_url">
                            <dt>SMS URL</dt>
                            <dd><code>{{ status.twilio.sms_url }}</code></dd>
                        </div>
                        <div v-if="status.sip">
                            <dt>SIP host</dt>
                            <dd>{{ status.sip.host || '—' }}:{{ status.sip.port }} {{ status.sip.transport }}</dd>
                        </div>
                        <div v-if="status.path">
                            <dt>Path that owns the DID</dt>
                            <dd>
                                <RouterLink :to="`/admin/paths/${status.path.id}`">{{ status.path.name }}</RouterLink>
                            </dd>
                        </div>
                        <div>
                            <dt>Websocket</dt>
                            <dd>{{ status.websocket?.note }}</dd>
                        </div>
                    </dl>
                </template>
            </section>

            <section class="rb-card">
                <div class="rb-card-head"><h2>Conversation path</h2></div>
                <p class="rb-muted">Assign this number on a path here, or pick it on the path’s entry node. Both write the same entry.</p>
                <label>Path</label>
                <select v-model="pathId" class="rb-select">
                    <option value="">Select a path</option>
                    <option v-for="path in paths" :key="path.id" :value="String(path.id)">{{ path.name }}</option>
                </select>
                <label>Entry</label>
                <select v-model="role" class="rb-select">
                    <option v-for="item in roles" :key="item.value" :value="item.value">{{ item.label }}</option>
                </select>
                <button class="rb-btn" type="button" :disabled="busy === 'assign'" @click="assign">
                    {{ busy === 'assign' ? 'Saving…' : 'Assign' }}
                </button>
                <p v-if="!row.assignments?.length" class="rb-empty">Not assigned to a path yet.</p>
                <div v-for="item in row.assignments || []" :key="`${item.conversation_path_id}-${item.role}`" class="rb-option-row">
                    <span class="rb-pill">{{ item.role }}</span>
                    <RouterLink :to="`/admin/paths/${item.conversation_path_id}`">{{ item.name }}</RouterLink>
                    <button class="rb-btn sm ghost" type="button" @click="unassign(item)">Remove</button>
                </div>
            </section>
        </div>
    </template>
</template>
