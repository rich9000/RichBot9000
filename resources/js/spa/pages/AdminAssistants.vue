<script setup>
import { onMounted, reactive, ref, computed } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { api } from '../api/client';
import { filterRows } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import ToolPicker from '../components/ToolPicker.vue';
import ExpandableText from '../components/ExpandableText.vue';
import ToolChips from '../components/ToolChips.vue';
import { usePageLoad } from '../usePageLoad';
import { modelOptionLabel, usesGlobalBudget } from '../modelLabel';

const { loading, withLoad } = usePageLoad();
const router = useRouter();
const rows = ref([]);
const users = ref([]);
const allTools = ref([]);
const models = ref([]);
const llmDefault = ref({ provider: 'openai', model: 'gpt-4o-mini' });
const error = ref('');
const selected = ref(null);
const q = ref('');
const showCreate = ref(false);
const form = reactive({
    name: '',
    system_message: '',
    model_id: '',
    is_public: false,
    tool_ids: [],
});

async function load() {
    const [a, u, t, m, d] = await Promise.all([
        api.get('/admin/catalog/assistants'),
        api.get('/admin/catalog/users'),
        api.get('/tools'),
        api.get('/models'),
        api.get('/models/default').catch(() => null),
    ]);
    rows.value = a.assistants || [];
    users.value = Array.isArray(u) ? u : [];
    allTools.value = Array.isArray(t) ? t : [];
    models.value = Array.isArray(m) ? m : [];
    if (d?.provider && d?.model) {
        llmDefault.value = d;
    }
    if (!form.model_id && models.value[0]) {
        form.model_id = String(models.value[0].id);
    }
}

onMounted(async () => {
    try { await withLoad(load); } catch (e) { error.value = e.message; }
});

const shown = computed(() => filterRows(rows.value, q.value, ['name', 'user.name', 'system_message']));

function catalogRow(id) {
    return models.value.find((m) => String(m.id) === String(id));
}

function syncCatalogFields(row) {
    const catalog = catalogRow(row.model_id);
    row._provider = catalog?.provider || '';
    row._api_model = catalog?.api_model || '';
}

function open(row) {
    row.model_id = String(row.model_id || row.model?.id || '');
    syncCatalogFields(row);
    row._user_ids = (row.assigned_users || []).map((u) => u.id);
    row._tool_ids = (row.tools || []).map((t) => t.id);
    row._approval_tools = (row.tools || []).filter((t) => {
        const pivot = t.pivot?.requires_approval;
        if (pivot === true || pivot === 1 || pivot === '1') {
            return true;
        }
        if (pivot === false || pivot === 0 || pivot === '0') {
            return false;
        }
        return Boolean(t.requires_approval);
    }).map((t) => t.id);
    selected.value = row;
}

async function create() {
    error.value = '';
    try {
        const created = await api.post('/assistants', {
            name: form.name,
            system_message: form.system_message,
            model_id: Number(form.model_id),
            is_public: form.is_public,
            tool_ids: form.tool_ids,
        });
        form.name = '';
        form.system_message = '';
        form.tool_ids = [];
        showCreate.value = false;
        const id = created.assistant?.id || created.id;
        if (id) {
            router.push('/assistants/' + id);
            return;
        }
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function save(row) {
    error.value = '';
    try {
        await api.put(`/assistants/${row.id}`, {
            name: row.name,
            system_message: row.system_message,
            model_id: Number(row.model_id),
            is_public: row.is_public,
            tool_ids: row._tool_ids || [],
            tool_approval_ids: row._approval_tools || [],
        });
        const catalog = catalogRow(row.model_id);
        if (catalog) {
            await api.put(`/models/${catalog.id}`, {
                type: catalog.type,
                name: catalog.name,
                provider: row._provider || null,
                api_model: row._api_model || null,
            });
        }
        await api.put(`/admin/catalog/assistants/${row.id}/assign`, {
            user_ids: row._user_ids || [],
            is_public: row.is_public,
        });
        selected.value = null;
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function remove(id) {
    if (!confirm('Delete this assistant?')) return;
    try {
        await api.del(`/assistants/${id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Assistants</h1>
            <p class="rb-muted">Every assistant on this site. Assign users so they can use system assistants.</p>
        </div>
        <button class="rb-btn" type="button" @click="showCreate = true">Add assistant</button>
    </div>
    <p v-if="error && !showCreate && !selected" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search assistants…">
    <FormModal v-if="showCreate" title="Create assistant" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="create">
            <input v-model="form.name" class="rb-input" placeholder="Name" required autofocus>
            <select v-model="form.model_id" class="rb-select" required>
                <option v-for="m in models" :key="m.id" :value="String(m.id)">{{ modelOptionLabel(m) }}</option>
            </select>
            <p class="rb-muted">{{ usesGlobalBudget(models.find((m) => String(m.id) === String(form.model_id))) ? `Uses the global budget model (${llmDefault.provider} / ${llmDefault.model}).` : 'This row forces its provider and API model.' }}</p>
            <textarea v-model="form.system_message" class="rb-textarea" required></textarea>
            <label class="rb-switch"><input v-model="form.is_public" type="checkbox"> Public (everyone)</label>
            <p class="rb-muted">Tools</p>
            <ToolPicker v-model="form.tool_ids" :tools="allTools" />
            <button class="rb-btn" type="submit">Create</button>
        </form>
    </FormModal>
    <FormModal v-if="selected" title="Edit assistant" @close="selected = null">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <input v-model="selected.name" class="rb-input" autofocus>
        <textarea v-model="selected.system_message" class="rb-textarea"></textarea>
        <p class="rb-muted">Model</p>
        <select v-model="selected.model_id" class="rb-select" @change="syncCatalogFields(selected)">
            <option v-for="m in models" :key="m.id" :value="String(m.id)">{{ modelOptionLabel(m) }}</option>
        </select>
        <p class="rb-muted">{{ usesGlobalBudget({ provider: selected._provider, api_model: selected._api_model }) ? `Empty provider and API model keep the global budget (${llmDefault.provider} / ${llmDefault.model}).` : 'Both fields force every assistant that uses this catalog row.' }}</p>
        <input v-model="selected._provider" class="rb-input" placeholder="Provider (openai, cortana, or rich_office)">
        <input v-model="selected._api_model" class="rb-input" placeholder="API model, such as gpt-4o-mini">
        <label class="rb-switch"><input v-model="selected.is_public" type="checkbox"> Public</label>
        <p class="rb-muted">Tools</p>
        <ToolPicker
            v-model="selected._tool_ids"
            v-model:approval-ids="selected._approval_tools"
            :tools="allTools"
            show-approval
        />
        <p class="rb-muted">Assigned users</p>
        <div class="rb-check-list">
            <label v-for="u in users" :key="u.id" class="rb-switch">
                <input v-model="selected._user_ids" type="checkbox" :value="u.id"> {{ u.name }} ({{ u.email }})
            </label>
        </div>
        <button class="rb-btn" type="button" @click="save(selected)">Save</button>
    </FormModal>
    <LoadingState v-if="loading" label="Loading assistants…" />
    <div v-else class="rb-card">
        <table class="rb-table fit">
            <thead>
                <tr>
                    <th>Name</th>
                    <th class="rb-col-owner">Owner</th>
                    <th class="rb-col-flag">Public</th>
                    <th class="rb-col-tools">Tools</th>
                    <th class="rb-col-actions"></th>
                </tr>
            </thead>
            <tbody>
                <template v-for="row in shown" :key="row.id">
                    <tr>
                        <td>
                            <strong><RouterLink :to="'/assistants/' + row.id + '?from=admin'">{{ row.name }}</RouterLink></strong>
                            <ExpandableText class="rb-muted" :text="row.system_message" :limit="80" :lines="1" />
                        </td>
                        <td>{{ row.user?.name || row.user_id }}</td>
                        <td><span class="rb-pill" :class="row.is_public ? 'ok' : ''">{{ row.is_public ? 'public' : 'private' }}</span></td>
                        <td>
                            <ToolChips :tools="row.tools || []" />
                        </td>
                        <td class="rb-row-actions">
                            <button class="rb-btn sm ghost" type="button" @click="open(row)">Edit</button>
                            <button class="rb-btn sm danger" type="button" @click="remove(row.id)">Delete</button>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
        <p v-if="!shown.length" class="rb-empty">{{ q ? 'No assistants match.' : 'No assistants.' }}</p>
    </div>
</template>
