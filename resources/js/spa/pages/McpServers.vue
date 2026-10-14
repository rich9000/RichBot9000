<script setup>
import { onMounted, reactive, ref, computed, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { filterRows, snippet } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';
import { useEasyModeStore } from '../stores/easyMode';

const { loading, withLoad } = usePageLoad();
const easy = useEasyModeStore();
const route = useRoute();
const router = useRouter();
const rows = ref([]);
const assistants = ref([]);
const orchestrators = ref([]);
const error = ref('');
const q = ref(typeof route.query.q === 'string' ? route.query.q : '');
const showCreate = ref(false);
let loadSeq = 0;
const form = reactive({
    name: '',
    description: '',
    orchestrator_id: '',
    assistant_ids: [],
});

async function load() {
    const seq = ++loadSeq;
    const s = await api.get('/me/mcp-servers');
    if (seq !== loadSeq) {
        return;
    }
    rows.value = Array.isArray(s.servers) ? s.servers : [];
}

async function loadCreateCatalogs() {
    if (assistants.value.length && orchestrators.value.length) {
        return;
    }
    const [a, o] = await Promise.all([
        api.get('/me/assistants?picker=1'),
        api.get('/orchestrators').catch(() => ({ orchestrators: [] })),
    ]);
    assistants.value = a.assistants || [];
    orchestrators.value = o.orchestrators || [];
}

function openCreate() {
    showCreate.value = true;
    loadCreateCatalogs().catch((e) => { error.value = e.message; });
}

onMounted(async () => {
    try { await withLoad(load); } catch (e) { error.value = e.message; }
});

watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.message; });
});

watch(q, (value) => {
    const next = String(value || '');
    const current = typeof route.query.q === 'string' ? route.query.q : '';
    if (next === current) {
        return;
    }
    const query = { ...route.query };
    if (next) {
        query.q = next;
    } else {
        delete query.q;
    }
    router.replace({ query });
});

const shown = computed(() => {
    const list = rows.value.slice().sort((a, b) => {
        const byName = String(a.name || '').localeCompare(String(b.name || ''), undefined, { sensitivity: 'base' });
        return byName || (Number(a.id) - Number(b.id));
    });
    return filterRows(list, q.value, ['name', 'description', 'slug', 'orchestrator.name', 'assistant_names']);
});

function toggleAssistant(id) {
    const n = Number(id);
    if (form.assistant_ids.includes(n)) {
        form.assistant_ids = form.assistant_ids.filter((x) => x !== n);
        return;
    }
    form.assistant_ids = [...form.assistant_ids, n];
}

async function create() {
    error.value = '';
    try {
        const created = await api.post('/me/mcp-servers', {
            name: form.name,
            description: form.description,
            orchestrator_id: form.orchestrator_id ? Number(form.orchestrator_id) : null,
            assistant_ids: form.assistant_ids,
        });
        form.name = '';
        form.description = '';
        form.orchestrator_id = '';
        form.assistant_ids = [];
        showCreate.value = false;
        if (created.id) {
            router.push('/mcp-servers/' + created.id);
            return;
        }
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    }
}

async function remove(id) {
    if (!confirm('Delete this MCP server? Clients using it will stop working.')) {
        return;
    }
    try {
        await api.del(`/me/mcp-servers/${id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>MCP servers</h1>
            <p class="rb-muted">Publish an orchestrator (primary plus every department), extra assistants, tools, prompts, and docs. Clients connect with a token or your RichBot username and password via OAuth.</p>
        </div>
        <button class="rb-btn" type="button" @click="openCreate">Add MCP server</button>
    </div>
    <p v-if="error && !showCreate" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search MCP servers…">
    <FormModal v-if="showCreate" title="Create MCP server" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="create">
            <input v-model="form.name" class="rb-input" placeholder="Name" required autofocus>
            <textarea v-model="form.description" class="rb-textarea" placeholder="What this server offers"></textarea>
            <label>Orchestrator</label>
            <select v-model="form.orchestrator_id" class="rb-select">
                <option value="">None — pick assistants below</option>
                <option v-for="row in orchestrators" :key="row.id" :value="String(row.id)">
                    {{ row.name }}{{ row.is_default ? ' (default)' : '' }}
                </option>
            </select>
            <p class="rb-muted">Site Manager publishes its primary plus every department: contacts, surveys, CronBots, queues, and the rest.</p>
            <p class="rb-muted">{{ form.orchestrator_id ? 'Additional assistants (optional)' : 'Attach assistants (their tools and prompts come along)' }}</p>
            <div class="rb-check-list">
                <label v-for="row in assistants" :key="row.id" class="rb-switch">
                    <input type="checkbox" :checked="form.assistant_ids.includes(Number(row.id))" @change="toggleAssistant(row.id)">
                    {{ row.name }}
                </label>
                <p v-if="!assistants.length" class="rb-empty">No assistants yet.</p>
            </div>
            <button class="rb-btn" type="submit">Create</button>
        </form>
    </FormModal>
    <LoadingState v-if="loading && !rows.length" label="Loading MCP servers…" />
    <div v-else class="rb-card">
        <table class="rb-table">
                    <thead><tr><th>Name</th><th>Orchestrator</th><th>Assistants</th><th>Tools</th><th>Prompts</th><th>Docs</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in shown" :key="row.id">
                    <td>
                        <strong><RouterLink :to="'/mcp-servers/' + row.id">{{ row.name }}</RouterLink></strong>
                        <div class="rb-muted">{{ row.slug }} · {{ row.status }}</div>
                        <div class="rb-muted rb-clip">{{ snippet(row.description, 80) }}</div>
                    </td>
                    <td>{{ row.orchestrator?.name || '—' }}</td>
                    <td>{{ row.assistants_count ?? (row.assistants || []).length }}</td>
                    <td>{{ row.tools_count ?? (row.tools || []).length }}</td>
                    <td>{{ row.prompts_count ?? (row.prompts || []).length }}</td>
                    <td>{{ row.resources_count ?? (row.resources || []).length }}</td>
                    <td class="rb-row-actions">
                        <RouterLink class="rb-btn sm" :to="'/mcp-servers/' + row.id">Open</RouterLink>
                        <button class="rb-btn sm danger" type="button" @click="remove(row.id)">Delete</button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!shown.length" class="rb-empty">{{ q ? 'No MCP servers match.' : 'No MCP servers yet. Create one to let Cursor or Claude connect to your tools.' }}</p>
    </div>
</template>
