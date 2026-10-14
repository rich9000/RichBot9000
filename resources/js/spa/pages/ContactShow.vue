<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { contactName, formatPhone, relativeTime } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { useEasyModeStore } from '../stores/easyMode';

const route = useRoute();
const router = useRouter();
const easy = useEasyModeStore();

const row = ref(null);
const error = ref('');
const loading = ref(true);
const saving = ref(false);
const showName = ref(false);
const showReach = ref(false);
const showGroups = ref(false);
const notice = ref('');
const groups = ref([]);
const selectedGroupIds = ref([]);

const nameForm = reactive({ name: '' });
const reachForm = reactive({ email: '', phone: '' });
const newGroupName = ref('');

const group = computed(() => (row.value?.contactGroups || [])[0] || null);
const displayName = computed(() => contactName(row.value));
const assignedGroups = computed(() => row.value?.groups || []);

async function load() {
    const [data, groupData] = await Promise.all([
        api.get(`/contacts/${route.params.id}`),
        api.get('/contact-groups'),
    ]);
    row.value = data;
    groups.value = Array.isArray(groupData) ? groupData : [];
    easy.setTitle(contactName(data));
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
    if (route.params.id) {
        load().catch((e) => { error.value = e.data?.message || e.message; });
    }
});
watch(() => String(route.params.id || ''), () => {
    if (route.params.id) {
        load().catch((e) => { error.value = e.data?.message || e.message; });
    }
});

function openName() {
    nameForm.name = displayName.value === 'Unnamed contact' ? '' : displayName.value;
    showName.value = true;
}
function openReach() {
    reachForm.email = row.value?.email || '';
    reachForm.phone = row.value?.phone || '';
    showReach.value = true;
}
function openGroups() {
    error.value = '';
    newGroupName.value = '';
    selectedGroupIds.value = (row.value?.groups || []).map((item) => Number(item.id));
    showGroups.value = true;
}
function toggleGroup(id) {
    const next = Number(id);
    const idx = selectedGroupIds.value.indexOf(next);
    if (idx >= 0) {
        selectedGroupIds.value.splice(idx, 1);
    } else {
        selectedGroupIds.value.push(next);
    }
}

async function saveName() {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/contacts/${row.value.id}`, {
            name: nameForm.name,
            email: row.value.email || '',
            phone: row.value.phone || '',
        });
        await load();
        showName.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function saveReach() {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/contacts/${row.value.id}`, {
            name: displayName.value,
            email: reachForm.email,
            phone: reachForm.phone,
        });
        await load();
        showReach.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function saveGroups() {
    error.value = '';
    saving.value = true;
    try {
        if (newGroupName.value.trim()) {
            const created = await api.post('/contact-groups', { name: newGroupName.value.trim() });
            if (created?.id && !selectedGroupIds.value.includes(created.id)) {
                selectedGroupIds.value.push(created.id);
            }
        }
        await api.put(`/contacts/${row.value.id}`, {
            name: displayName.value,
            email: row.value.email || '',
            phone: row.value.phone || '',
            group_ids: selectedGroupIds.value,
        });
        await load();
        showGroups.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function startOptIn() {
    notice.value = '';
    error.value = '';
    if (!row.value?.phone) {
        error.value = 'This contact needs a phone number first.';
        return;
    }
    try {
        const data = await api.post(`/contacts/${row.value.id}/start-opt-in`);
        notice.value = data.message || 'Opt-in call started.';
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function removeRow() {
    if (!confirm(`Delete ${displayName.value}?`)) {
        return;
    }
    try {
        await api.del(`/contacts/${row.value.id}`);
        router.push('/contacts');
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/contacts">Contacts</RouterLink>
            <h1>{{ displayName || 'Contact' }}</h1>
            <p class="rb-muted">Email or phone, then optional opt-in for calls.</p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn" type="button" :disabled="!row?.phone" @click="startOptIn">Start opt-in call</button>
            <button class="rb-btn danger" type="button" :disabled="!row" @click="removeRow">Delete</button>
        </div>
    </div>
    <p v-if="notice" class="rb-muted">{{ notice }}</p>
    <p v-if="error && !showName && !showReach && !showGroups" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading contact…" />
    <template v-if="row && !loading">
        <div class="rb-stats">
            <button class="rb-stat" type="button" title="Edit name" @click="openName">
                <span class="rb-muted">Name</span>
                <strong class="rb-stat-name">{{ displayName }}</strong>
                <span class="rb-stat-edit">Edit</span>
            </button>
            <button class="rb-stat" type="button" title="Edit email" @click="openReach">
                <span class="rb-muted">Email</span>
                <strong class="rb-stat-name">{{ row.email || 'Not set' }}</strong>
                <span class="rb-stat-edit">Edit</span>
            </button>
            <button class="rb-stat" type="button" title="Edit phone" @click="openReach">
                <span class="rb-muted">Phone</span>
                <strong class="rb-stat-name">{{ formatPhone(row.phone) || 'Not set' }}</strong>
                <span class="rb-stat-edit">Edit</span>
            </button>
            <button class="rb-stat" type="button" title="Edit groups" @click="openGroups">
                <span class="rb-muted">Groups</span>
                <strong class="rb-stat-name">{{ assignedGroups.length ? assignedGroups.map((item) => item.name).join(', ') : 'None' }}</strong>
                <span class="rb-stat-edit">Edit</span>
            </button>
            <div class="rb-stat">
                <span class="rb-muted">Opt-in</span>
                <strong>{{ row.opt_in_at ? relativeTime(row.opt_in_at) : 'not opted in' }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Allowed</span>
                <strong>{{ group?.allowed_to_contact === false ? 'no' : 'yes' }}</strong>
            </div>
        </div>
    </template>
    <FormModal v-if="showName" title="Rename contact" @close="showName = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveName">
            <input v-model="nameForm.name" class="rb-input" required autofocus>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
    <FormModal v-if="showReach" title="Email and phone" @close="showReach = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveReach">
            <label>Email</label>
            <input v-model="reachForm.email" class="rb-input" type="email">
            <label>Phone</label>
            <input v-model="reachForm.phone" class="rb-input">
            <p class="rb-muted">Email or phone is required.</p>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
    <FormModal v-if="showGroups" title="Groups" @close="showGroups = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveGroups">
            <div v-if="groups.length" class="rb-check-list">
                <label v-for="item in groups" :key="item.id" class="rb-switch">
                    <input type="checkbox" :checked="selectedGroupIds.includes(item.id)" @change="toggleGroup(item.id)">
                    {{ item.name }}
                </label>
            </div>
            <p v-else class="rb-muted">No groups yet. Name one below.</p>
            <label>New group</label>
            <input v-model="newGroupName" class="rb-input" placeholder="VIP">
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save groups' }}</button>
        </form>
    </FormModal>
</template>
