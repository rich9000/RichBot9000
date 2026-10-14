<script setup>
import { onMounted, reactive, ref, computed, watch } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { api } from '../api/client';
import { filterRows, humanLabel, snippet } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';
import { useEasyModeStore } from '../stores/easyMode';

const { loading, withLoad } = usePageLoad();
const easy = useEasyModeStore();
const router = useRouter();
const groups = ref([]);
const tools = ref([]);
const connections = ref([]);
const error = ref('');
const q = ref('');
const openGroup = ref(null);
const showMcp = ref(false);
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
    const [g, t, c] = await Promise.all([
        api.get('/me/tool-groups'),
        api.get('/me/tools'),
        api.get('/me/mcp-connections'),
    ]);
    groups.value = Array.isArray(g) ? g : [];
    tools.value = Array.isArray(t) ? t : [];
    connections.value = Array.isArray(c) ? c : [];
}

onMounted(async () => {
    try { await withLoad(load); } catch (e) { error.value = e.message; }
});

watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.message; });
});

const shownTools = computed(() => filterRows(tools.value, q.value, ['name', 'description']));

function groupNamesFor(tool) {
    return (tool.groups || []).map((g) => humanLabel(g.name) || g.name).join(', ');
}

async function connectMcp() {
    error.value = '';
    try {
        const created = await api.post('/me/mcp-connections', { ...mcpForm });
        if (mcpForm.auth_type === 'oauth2' && created.id) {
            const start = await api.post(`/me/mcp-connections/${created.id}/oauth-start`, {});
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
        await api.post(`/me/mcp-connections/${row.id}/sync`, {});
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function removeConn(id) {
    if (!confirm('Disconnect this MCP server?')) {
        return;
    }
    try {
        await api.del(`/me/mcp-connections/${id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>My Tools</h1>
            <p class="rb-muted">Tools and groups assigned to you. Catalog tools are created by admins. Connect an outbound MCP server below to pull tools in. To <em>publish</em> your tools, use <RouterLink to="/mcp-servers">MCP servers</RouterLink>.</p>
        </div>
    </div>
    <p v-if="error && !showMcp" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search tools…">

    <LoadingState v-if="loading" label="Loading tools…" />
    <template v-else>
    <div class="rb-card">
        <h2>Your tool groups</h2>
        <p v-if="!groups.length" class="rb-empty">
            No tool groups assigned yet. Ask an admin to assign a group, or connect an MCP server to sync tools for yourself.
        </p>
        <div v-for="group in groups" :key="group.id" class="rb-accordion">
            <button class="rb-btn ghost" type="button" @click="openGroup = openGroup === group.id ? null : group.id">
                {{ humanLabel(group.name) || group.name }} ({{ group.tools?.length || 0 }})
            </button>
            <div v-if="openGroup === group.id" class="rb-muted" style="padding:0.5rem 0">
                <p>{{ group.description }}</p>
                <ul>
                    <li v-for="t in group.tools" :key="t.id">
                        <RouterLink :to="'/tools/' + t.id">{{ t.name }}</RouterLink> — {{ snippet(t.description, 80) }}
                    </li>
                </ul>
            </div>
        </div>
    </div>

    <div class="rb-card">
        <h2>All tools you can use</h2>
        <table class="rb-table">
            <thead><tr><th>Name</th><th>Description</th><th>Groups</th></tr></thead>
            <tbody>
                <tr v-for="row in shownTools" :key="row.id" class="rb-click-row" @click="router.push('/tools/' + row.id)">
                    <td><strong><RouterLink :to="'/tools/' + row.id">{{ row.name }}</RouterLink></strong></td>
                    <td class="rb-clip">{{ snippet(row.description, 100) }}</td>
                    <td class="rb-clip">{{ groupNamesFor(row) }}</td>
                </tr>
            </tbody>
        </table>
        <p v-if="!shownTools.length" class="rb-empty">{{ q ? 'No tools match.' : 'No tools assigned to you. The admin catalog can have many tools that are not on your account.' }}</p>
    </div>

    <div class="rb-card">
        <div class="rb-card-head">
            <h2>MCP servers</h2>
            <button class="rb-btn sm" type="button" @click="showMcp = true">Connect MCP</button>
        </div>
        <p class="rb-muted">Paste a URL and bearer token, or use OAuth. Synced tools appear in a group above.</p>
        <table v-if="connections.length" class="rb-table">
            <thead><tr><th>Name</th><th>Status</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in connections" :key="row.id">
                    <td>{{ row.name }}</td>
                    <td><span class="rb-pill" :class="row.status === 'connected' ? 'ok' : 'warn'">{{ row.status }}</span></td>
                    <td class="rb-row-actions">
                        <button class="rb-btn sm" type="button" @click="syncConn(row)">Sync</button>
                        <button class="rb-btn sm danger" type="button" @click="removeConn(row.id)">Remove</button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-else class="rb-empty">No MCP connections yet.</p>
    </div>
    </template>
    <FormModal v-if="showMcp" title="Connect an MCP server" @close="showMcp = false">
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
                <input v-model="mcpForm.oauth_scopes" class="rb-input" placeholder="Scopes">
            </template>
            <button class="rb-btn" type="submit">Connect</button>
        </form>
    </FormModal>
</template>
