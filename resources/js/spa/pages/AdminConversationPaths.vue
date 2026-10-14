<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { filterRows, relativeTime, snippet } from '../format';
import { PALETTE, createNode, nodeList } from '../pathNodes';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';

const router = useRouter();
const route = useRoute();
const base = computed(() => (route.path.startsWith('/admin/') ? '/admin/paths' : '/paths'));
const { loading, withLoad } = usePageLoad();
const rows = ref([]);
const error = ref('');
const q = ref('');
const showCreate = ref(false);
const creating = ref(false);
const form = reactive({
    name: '',
    description: '',
    entry: 'root',
});

const entryChoices = PALETTE.find((group) => group.group === 'Entry')?.items || [];
const shown = computed(() => filterRows(rows.value, q.value, ['name', 'description']));

async function load() {
    const data = await api.get('/conversation-paths');
    rows.value = Array.isArray(data) ? data : [];
}

onMounted(async () => {
    try {
        await withLoad(load);
    } catch (e) {
        error.value = e.message;
    }
});

function count(row) {
    return row.node_count ?? nodeList(row.nodes).length;
}

function openCreate() {
    form.name = '';
    form.description = '';
    form.entry = 'root';
    error.value = '';
    showCreate.value = true;
}

function closeCreate() {
    showCreate.value = false;
    error.value = '';
}

async function create() {
    error.value = '';
    const name = form.name.trim();
    if (!name) {
        error.value = 'Name is required.';
        return;
    }
    creating.value = true;
    try {
        const path = await api.post('/conversation-paths', {
            name,
            description: form.description.trim(),
            nodes: [createNode('entry', form.entry || 'root')],
        });
        showCreate.value = false;
        router.push(`${base.value}/${path.id}`);
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        creating.value = false;
    }
}

async function duplicate(row) {
    error.value = '';
    try {
        const path = await api.post('/conversation-paths', {
            name: `${row.name} copy`,
            description: row.description || '',
            nodes: nodeList(row.nodes),
        });
        router.push(`${base.value}/${path.id}`);
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function remove(row) {
    if (!confirm(`Delete path “${row.name}”?`)) {
        return;
    }
    error.value = '';
    try {
        await api.del(`/conversation-paths/${row.id}`);
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Conversation Paths</h1>
            <p class="rb-muted">Linear node graphs for voice, chat, and CronBots. The inbound number on a Twilio inbound entry owns that DID.</p>
        </div>
        <div class="rb-row-actions">
            <a class="rb-btn ghost" href="/webapp">Classic UI</a>
            <button class="rb-btn" type="button" @click="openCreate">New path</button>
        </div>
    </div>
    <p v-if="error && !showCreate" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search paths…">
    <FormModal v-if="showCreate" title="New conversation path" @close="closeCreate">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="create">
            <label class="rb-req">Name</label>
            <input v-model="form.name" class="rb-input" placeholder="After-hours" required autofocus>
            <label>Description</label>
            <textarea v-model="form.description" class="rb-textarea" placeholder="Optional"></textarea>
            <label>Starts with</label>
            <select v-model="form.entry" class="rb-select">
                <option v-for="item in entryChoices" :key="item.subtype" :value="item.subtype">{{ item.label }}</option>
            </select>
            <div class="rb-row-actions">
                <button class="rb-btn ghost" type="button" @click="closeCreate">Cancel</button>
                <button class="rb-btn" type="submit" :disabled="creating">{{ creating ? 'Creating…' : 'Create path' }}</button>
            </div>
        </form>
    </FormModal>
    <LoadingState v-if="loading" label="Loading conversation paths…" />
    <div v-else class="rb-card">
        <table class="rb-table">
            <thead><tr><th>Name</th><th>Inbound</th><th>Nodes</th><th>Chat</th><th>Updated</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in shown" :key="row.id">
                    <td>
                        <RouterLink :to="`${base}/${row.id}`"><strong>{{ row.name }}</strong></RouterLink>
                        <div class="rb-muted rb-clip">{{ snippet(row.description, 80) }}</div>
                    </td>
                    <td>{{ row.inbound_number || '—' }}</td>
                    <td>{{ count(row) }}</td>
                    <td><span class="rb-pill" :class="row.chat_capable ? 'ok' : ''">{{ row.chat_capable ? 'chat' : 'voice' }}</span></td>
                    <td class="rb-nowrap">{{ relativeTime(row.updated_at) }}</td>
                    <td class="rb-row-actions">
                        <RouterLink class="rb-btn sm" :to="`${base}/${row.id}`">Edit</RouterLink>
                        <button class="rb-btn sm ghost" type="button" @click="duplicate(row)">Copy</button>
                        <button class="rb-btn sm danger" type="button" @click="remove(row)">Delete</button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!shown.length" class="rb-empty">{{ q ? 'No paths match.' : 'No conversation paths yet.' }}</p>
    </div>
</template>
