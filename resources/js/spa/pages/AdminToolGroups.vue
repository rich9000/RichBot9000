<script setup>
import { onMounted, reactive, ref, computed } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { api } from '../api/client';
import { filterRows, humanLabel } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';

const { loading, withLoad } = usePageLoad();
const router = useRouter();
const groups = ref([]);
const tools = ref([]);
const users = ref([]);
const connections = ref([]);
const error = ref('');
const selected = ref(null);
const q = ref('');
const showCreate = ref(false);
const showMcp = ref(false);
const form = reactive({ name: '', description: '', tool_ids: [] });
const mcpForm = reactive({
    name: '',
    server_url: '',
    auth_type: 'bearer',
    access_token: '',
    oauth_authorize_url: '',
    oauth_token_url: '',
    oauth_client_id: '',
    oauth_client_secret: '',
    oauth_scopes: '',
});

async function load() {
    const [g, t, u, c] = await Promise.all([
        api.get('/tool-groups'),
        api.get('/tools'),
        api.get('/admin/catalog/users').catch(() => []),
        api.get('/admin/mcp-connections').catch(() => []),
    ]);
    groups.value = Array.isArray(g) ? g : [];
    tools.value = Array.isArray(t) ? t : [];
    users.value = Array.isArray(u) ? u : [];
    connections.value = Array.isArray(c) ? c : [];
}

onMounted(async () => {
    try { await withLoad(load); } catch (e) { error.value = e.message; }
});

const shown = computed(() => filterRows(groups.value, q.value, ['name', 'description']));

function open(row) {
    row._tool_ids = (row.tools || []).map((t) => t.id);
    row._user_ids = (row.users || []).map((u) => u.id);
    selected.value = row;
}

async function create() {
    error.value = '';
    try {
        const created = await api.post('/tool-groups', {
            name: form.name,
            description: form.description,
            tool_ids: form.tool_ids,
        });
        form.name = '';
        form.description = '';
        form.tool_ids = [];
        showCreate.value = false;
        if (created.id) {
            router.push('/admin/tool-groups/' + created.id);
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
        await api.put(`/tool-groups/${row.id}`, {
            name: row.name,
            description: row.description,
            tool_ids: row._tool_ids || [],
        });
        await api.put(`/tool-groups/${row.id}/users`, { user_ids: row._user_ids || [] });
        selected.value = null;
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function remove(id) {
    if (!confirm('Delete this group?')) return;
    try {
        await api.del(`/tool-groups/${id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}

async function connectMcp() {
    error.value = '';
    try {
        const created = await api.post('/admin/mcp-connections', { ...mcpForm });
        if (mcpForm.auth_type === 'oauth2' && created.id) {
            const start = await api.post(`/admin/mcp-connections/${created.id}/oauth-start`, {});
            if (start.authorize_url) {
                window.location = start.authorize_url;
                return;
            }
        }
        mcpForm.name = '';
        mcpForm.server_url = '';
        mcpForm.access_token = '';
        showMcp.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
        await load();
    }
}

async function syncConn(row) {
    try {
        await api.post(`/admin/mcp-connections/${row.id}/sync`, {});
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function removeConn(id) {
    if (!confirm('Disconnect this system MCP server?')) return;
    try {
        await api.del(`/admin/mcp-connections/${id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Tool Groups</h1>
            <p class="rb-muted">Assign tools to groups and groups to users. System MCP connections live here.</p>
        </div>
        <button class="rb-btn" type="button" @click="showCreate = true">Create group</button>
    </div>
    <p v-if="error && !showCreate && !showMcp && !selected" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search groups…">

    <FormModal v-if="showCreate" title="Create group" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="create">
            <input v-model="form.name" class="rb-input" placeholder="Name" required autofocus>
            <textarea v-model="form.description" class="rb-textarea" placeholder="Description"></textarea>
            <div class="rb-check-list">
                <label v-for="t in tools" :key="t.id" class="rb-switch">
                    <input v-model="form.tool_ids" type="checkbox" :value="t.id"> {{ t.name }}
                </label>
            </div>
            <button class="rb-btn" type="submit">Create group</button>
        </form>
    </FormModal>
    <FormModal v-if="selected" title="Edit group" @close="selected = null">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <input v-model="selected.name" class="rb-input" autofocus>
        <textarea v-model="selected.description" class="rb-textarea"></textarea>
        <p class="rb-muted">Tools</p>
        <div class="rb-check-list">
            <label v-for="t in tools" :key="'t'+t.id" class="rb-switch">
                <input v-model="selected._tool_ids" type="checkbox" :value="t.id"> {{ t.name }}
            </label>
        </div>
        <p class="rb-muted">Users</p>
        <div class="rb-check-list">
            <label v-for="u in users" :key="'u'+u.id" class="rb-switch">
                <input v-model="selected._user_ids" type="checkbox" :value="u.id"> {{ u.name }}
            </label>
        </div>
        <button class="rb-btn" type="button" @click="save(selected)">Save</button>
    </FormModal>

    <LoadingState v-if="loading" label="Loading tool groups…" />
    <template v-else>
    <div class="rb-card">
        <table class="rb-table">
            <thead><tr><th>Name</th><th>Tools</th><th>Users</th><th></th></tr></thead>
            <tbody>
                <template v-for="row in shown" :key="row.id">
                    <tr>
                        <td>
                            <strong><RouterLink :to="'/admin/tool-groups/' + row.id">{{ humanLabel(row.name) || row.name }}</RouterLink></strong>
                            <div class="rb-muted">{{ row.type }}</div>
                        </td>
                        <td>{{ row.tools?.length || 0 }}</td>
                        <td>{{ row.users?.length || 0 }}</td>
                        <td class="rb-row-actions">
                            <RouterLink class="rb-btn sm ghost" :to="'/admin/tool-groups/' + row.id">Open</RouterLink>
                            <button class="rb-btn sm ghost" type="button" @click="open(row)">Edit</button>
                            <button class="rb-btn sm danger" type="button" @click="remove(row.id)">Delete</button>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
        <p v-if="!shown.length" class="rb-empty">{{ q ? 'No groups match.' : 'No tool groups yet.' }}</p>
    </div>

    <div class="rb-card">
        <div class="rb-card-head">
            <h2>System MCP</h2>
            <button class="rb-btn sm" type="button" @click="showMcp = true">Add system MCP</button>
        </div>
        <table v-if="connections.length" class="rb-table">
            <thead><tr><th>Name</th><th>Scope</th><th>Status</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in connections" :key="row.id">
                    <td>{{ row.name }}</td>
                    <td>{{ row.scope }}</td>
                    <td><span class="rb-pill" :class="row.status === 'connected' ? 'ok' : 'warn'">{{ row.status }}</span></td>
                    <td class="rb-row-actions">
                        <button class="rb-btn sm" type="button" @click="syncConn(row)">Sync</button>
                        <button class="rb-btn sm danger" type="button" @click="removeConn(row.id)">Remove</button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-else class="rb-empty">No system MCP connections yet.</p>
    </div>
    </template>
    <FormModal v-if="showMcp" title="Add system MCP" @close="showMcp = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="connectMcp">
            <input v-model="mcpForm.name" class="rb-input" placeholder="Name" required autofocus>
            <input v-model="mcpForm.server_url" class="rb-input" placeholder="https://example.com/mcp" required>
            <select v-model="mcpForm.auth_type" class="rb-select">
                <option value="bearer">Bearer token</option>
                <option value="none">No auth</option>
                <option value="oauth2">OAuth</option>
            </select>
            <input v-if="mcpForm.auth_type === 'bearer'" v-model="mcpForm.access_token" class="rb-input" placeholder="Access token">
            <template v-if="mcpForm.auth_type === 'oauth2'">
                <input v-model="mcpForm.oauth_authorize_url" class="rb-input" placeholder="Authorize URL">
                <input v-model="mcpForm.oauth_token_url" class="rb-input" placeholder="Token URL">
                <input v-model="mcpForm.oauth_client_id" class="rb-input" placeholder="Client ID">
                <input v-model="mcpForm.oauth_client_secret" class="rb-input" placeholder="Client secret">
            </template>
            <button class="rb-btn" type="submit">Add system MCP</button>
        </form>
    </FormModal>
</template>
