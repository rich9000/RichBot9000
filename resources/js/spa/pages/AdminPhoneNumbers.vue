<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { RouterLink } from 'vue-router';
import { api } from '../api/client';
import { asList, filterRows, relativeTime } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';

const { loading, withLoad } = usePageLoad();
const rows = ref([]);
const users = ref([]);
const paths = ref([]);
const error = ref('');
const q = ref('');
const showForm = ref(false);
const saving = ref(false);
const editingId = ref(null);

const blank = () => ({
    name: '',
    number: '',
    provider: 'twilio',
    direction: 'both',
    access: 'private',
    user_id: '',
    is_default: false,
    is_active: true,
    description: '',
    secret: '',
    clear_secret: false,
    has_secret: false,
    settings: {
        host: 'perimeta.rainbowtel.net',
        port: 5060,
        transport: 'tcp',
        username: '',
        realm: 'perimeta.rainbowtel.net',
        contact_port: 5070,
        expires: 3600,
        public_did: '',
        account_sid: '',
        voice_url: '',
    },
});

const form = reactive(blank());
const shown = computed(() => filterRows(rows.value, q.value, ['name', 'number', 'e164', 'provider', 'direction', 'access', 'owner.name']));
const answering = computed(() => {
    const out = [];
    for (const path of paths.value) {
        const nums = Array.isArray(path.inbound_numbers) && path.inbound_numbers.length
            ? path.inbound_numbers
            : (path.inbound_number ? [path.inbound_number] : []);
        for (const number of nums) {
            out.push({
                number,
                where: path.name,
                to: `/admin/paths/${path.id}`,
            });
        }
    }
    return filterRows(out, q.value, ['number', 'where']);
});
const isSip = computed(() => form.provider === 'sip_max_uc');

function accessLabel(value) {
    if (value === 'system') return 'system';
    if (value === 'public') return 'public';
    return 'private';
}

function providerLabel(value) {
    return value === 'sip_max_uc' ? 'SIP (Max UC)' : 'Twilio';
}

async function load() {
    const [lines, people, pathRows] = await Promise.all([
        api.get('/phone-numbers'),
        api.get('/users').catch(() => []),
        api.get('/conversation-paths').catch(() => []),
    ]);
    rows.value = asList(lines);
    users.value = asList(people);
    paths.value = asList(pathRows);
}

onMounted(async () => {
    try {
        await withLoad(load);
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
});

function openCreate() {
    Object.assign(form, blank());
    editingId.value = null;
    error.value = '';
    showForm.value = true;
}

function openEdit(row) {
    const next = blank();
    next.name = row.name || '';
    next.number = row.number || '';
    next.provider = row.provider || 'twilio';
    next.direction = row.direction || 'both';
    next.access = row.access || 'private';
    next.user_id = row.user_id ? String(row.user_id) : '';
    next.is_default = Boolean(row.is_default);
    next.is_active = row.is_active !== false;
    next.description = row.description || '';
    next.has_secret = Boolean(row.has_secret);
    next.settings = { ...next.settings, ...(row.settings || {}) };
    Object.assign(form, next);
    editingId.value = row.id;
    error.value = '';
    showForm.value = true;
}

function closeForm() {
    showForm.value = false;
    error.value = '';
}

function payload() {
    const body = {
        name: form.name.trim(),
        number: form.number.trim(),
        provider: form.provider,
        direction: form.direction,
        access: form.access,
        user_id: form.access === 'system' || !form.user_id ? null : Number(form.user_id),
        is_default: form.is_default,
        is_active: form.is_active,
        description: form.description.trim(),
        settings: isSip.value
            ? {
                host: form.settings.host,
                port: Number(form.settings.port) || 5060,
                transport: form.settings.transport || 'tcp',
                username: form.settings.username,
                realm: form.settings.realm,
                contact_port: Number(form.settings.contact_port) || 5070,
                expires: Number(form.settings.expires) || 3600,
                public_did: form.settings.public_did,
            }
            : {
                account_sid: form.settings.account_sid,
                voice_url: form.settings.voice_url,
            },
        clear_secret: form.clear_secret,
    };
    if (form.secret) {
        body.secret = form.secret;
    }
    return body;
}

async function save() {
    error.value = '';
    if (!form.name.trim() || !form.number.trim()) {
        error.value = 'Name and number are required.';
        return;
    }
    if (form.access === 'private' && !form.user_id) {
        error.value = 'A private number needs an owner.';
        return;
    }
    saving.value = true;
    try {
        if (editingId.value) {
            await api.put(`/phone-numbers/${editingId.value}`, payload());
        } else {
            await api.post('/phone-numbers', payload());
        }
        showForm.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        saving.value = false;
    }
}

async function remove(row) {
    if (!confirm(`Delete ${row.name}?`)) {
        return;
    }
    error.value = '';
    try {
        await api.del(`/phone-numbers/${row.id}`);
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Phone numbers</h1>
            <p class="rb-muted">Saved lines are Twilio and SIP credentials. The list below shows the number on each conversation path, including numbers that are not saved as a line.</p>
        </div>
        <button class="rb-btn" type="button" @click="openCreate">Add number</button>
    </div>
    <p v-if="error && !showForm" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search numbers…">
    <FormModal v-if="showForm" :title="editingId ? 'Edit number' : 'New number'" @close="closeForm">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="save">
            <label class="rb-req">Name</label>
            <input v-model="form.name" class="rb-input" required autofocus>
            <label class="rb-req">Number</label>
            <input v-model="form.number" class="rb-input" required placeholder="+1785… or SIP line">
            <label>Provider</label>
            <select v-model="form.provider" class="rb-select">
                <option value="twilio">Twilio</option>
                <option value="sip_max_uc">SIP (Max UC)</option>
            </select>
            <label>Direction</label>
            <select v-model="form.direction" class="rb-select">
                <option value="both">Both</option>
                <option value="inbound">Inbound</option>
                <option value="outbound">Outbound</option>
            </select>
            <label>Who can use it</label>
            <select v-model="form.access" class="rb-select">
                <option value="system">System only</option>
                <option value="private">Owner only</option>
                <option value="public">Any user</option>
            </select>
            <label v-if="form.access !== 'system'">Owner</label>
            <select v-if="form.access !== 'system'" v-model="form.user_id" class="rb-select">
                <option value="">Select a user</option>
                <option v-for="user in users" :key="user.id" :value="String(user.id)">{{ user.name }}</option>
            </select>
            <label class="rb-check"><input v-model="form.is_default" type="checkbox"> System default</label>
            <p class="rb-muted">Only an admin can set this. Outbound Twilio calls, surveys, and SMS use it when nothing else is chosen.</p>
            <label class="rb-check"><input v-model="form.is_active" type="checkbox"> Active</label>
            <label>Description</label>
            <textarea v-model="form.description" class="rb-textarea" placeholder="Optional"></textarea>

            <template v-if="isSip">
                <label>Host</label>
                <input v-model="form.settings.host" class="rb-input" placeholder="perimeta.rainbowtel.net">
                <label>Port</label>
                <input v-model.number="form.settings.port" class="rb-input" type="number" min="1">
                <label>Transport</label>
                <select v-model="form.settings.transport" class="rb-select">
                    <option value="tcp">TCP</option>
                    <option value="udp">UDP</option>
                </select>
                <label>Digest username</label>
                <input v-model="form.settings.username" class="rb-input" placeholder="Line number, not user@host">
                <label>Realm</label>
                <input v-model="form.settings.realm" class="rb-input">
                <label>Contact port</label>
                <input v-model.number="form.settings.contact_port" class="rb-input" type="number" min="1">
                <label>Expires</label>
                <input v-model.number="form.settings.expires" class="rb-input" type="number" min="3600">
                <label>Public DID</label>
                <input v-model="form.settings.public_did" class="rb-input" placeholder="Number people dial">
                <label>SIP password</label>
                <input v-model="form.secret" class="rb-input" type="password" autocomplete="new-password" :placeholder="form.has_secret ? 'Saved. Leave blank to keep it.' : 'MetaView SIP password'">
                <label v-if="form.has_secret" class="rb-check"><input v-model="form.clear_secret" type="checkbox"> Clear saved password</label>
            </template>
            <template v-else>
                <label>Account SID <span class="rb-muted">(optional)</span></label>
                <input v-model="form.settings.account_sid" class="rb-input" placeholder="Uses the server Twilio account if empty">
                <label>Voice URL <span class="rb-muted">(optional)</span></label>
                <input v-model="form.settings.voice_url" class="rb-input" placeholder="https://…">
            </template>

            <div class="rb-row-actions">
                <button class="rb-btn ghost" type="button" @click="closeForm">Cancel</button>
                <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
            </div>
        </form>
    </FormModal>
    <LoadingState v-if="loading" label="Loading phone numbers…" />
    <div v-else class="rb-card">
        <table class="rb-table">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Number</th>
                    <th>Provider</th>
                    <th>Direction</th>
                    <th>Access</th>
                    <th>Owner</th>
                    <th>Updated</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="row in shown" :key="row.id">
                    <td>
                        <RouterLink :to="`/admin/phone-numbers/${row.id}`"><strong>{{ row.name }}</strong></RouterLink>
                        <div v-if="row.is_default" class="rb-muted">System default</div>
                        <div v-if="row.is_active === false" class="rb-muted">Off</div>
                    </td>
                    <td>
                        {{ row.e164 || row.number }}
                        <div v-if="row.settings?.public_did" class="rb-muted">DID {{ row.settings.public_did }}</div>
                    </td>
                    <td>{{ providerLabel(row.provider) }}</td>
                    <td>{{ row.direction }}</td>
                    <td><span class="rb-pill" :class="row.access === 'public' ? 'ok' : ''">{{ accessLabel(row.access) }}</span></td>
                    <td>{{ row.owner?.name || '—' }}</td>
                    <td class="rb-nowrap">{{ relativeTime(row.updated_at) }}</td>
                    <td class="rb-row-actions">
                        <button class="rb-btn sm" type="button" @click="openEdit(row)">Edit</button>
                        <button class="rb-btn sm danger" type="button" @click="remove(row)">Delete</button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!shown.length" class="rb-empty">{{ q ? 'No numbers match.' : 'No saved lines yet.' }}</p>
    </div>
    <h2 class="rb-section">Numbers that answer</h2>
    <div class="rb-card">
        <table class="rb-table">
            <thead>
                <tr>
                    <th>Number</th>
                    <th>Conversation path</th>
                </tr>
            </thead>
            <tbody>
                <tr v-for="(row, index) in answering" :key="index">
                    <td>{{ row.number }}</td>
                    <td><RouterLink :to="row.to">{{ row.where }}</RouterLink></td>
                </tr>
            </tbody>
        </table>
        <p v-if="!answering.length" class="rb-empty">{{ q ? 'No path numbers match.' : 'No conversation path has a number yet.' }}</p>
    </div>
</template>
