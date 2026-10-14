<script setup>
import { onMounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import { api } from '../api/client';
import { useSessionStore } from '../stores/session';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';

const route = useRoute();
const session = useSessionStore();
const { loading, withLoad } = usePageLoad();
const error = ref('');
const servers = ref([]);
const serverId = ref('');
const status = ref('Preparing OAuth…');
const username = ref('');
const password = ref('');
const signingIn = ref(false);

function asQuery(value) {
    if (Array.isArray(value)) {
        return value[0] || '';
    }
    return value || '';
}

async function loadServers() {
    const data = await api.get('/me/mcp-servers');
    servers.value = data.servers || [];
    const scoped = String(route.query.scope || '');
    const match = scoped.match(/mcp:server:(\d+)/) || scoped.match(/mcp:assistant:(\d+)/);
    if (scoped.includes('mcp:server:') && match) {
        serverId.value = match[1];
    } else if (servers.value[0]) {
        const wanted = scoped.match(/mcp:server:(\d+)/);
        serverId.value = wanted ? wanted[1] : String(servers.value[0].id);
    }
}

onMounted(async () => {
    if (!session.isLoggedIn) {
        loading.value = false;
        status.value = 'Sign in with your RichBot username and password.';
        return;
    }
    try {
        await withLoad(loadServers);
        status.value = servers.value.length ? 'Choose an MCP server to allow.' : 'Create an MCP server first.';
    } catch (e) {
        error.value = e.message;
        status.value = 'Failed to load MCP servers.';
    }
});

async function signIn() {
    error.value = '';
    signingIn.value = true;
    try {
        const data = await api.post('/mcp/oauth/login', {
            username: username.value,
            password: password.value,
        });
        await session.applyAuth(data);
        status.value = 'Signed in. Choose an MCP server.';
        await loadServers();
    } catch (e) {
        error.value = e.data?.message || e.message || 'Login failed';
    } finally {
        signingIn.value = false;
    }
}

async function complete() {
    error.value = '';
    status.value = 'Completing…';
    try {
        const data = await api.post('/me/mcp-oauth/complete', {
            redirect_uri: asQuery(route.query.redirect_uri),
            state: asQuery(route.query.state),
            scope: asQuery(route.query.scope),
            server_id: serverId.value ? Number(serverId.value) : null,
            code_challenge: asQuery(route.query.code_challenge),
            code_challenge_method: asQuery(route.query.code_challenge_method),
            resource: asQuery(route.query.resource),
            client_id: asQuery(route.query.client_id),
        });
        window.location = data.redirect;
    } catch (e) {
        error.value = e.data?.message || e.message;
        status.value = 'Failed.';
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Connect MCP client</h1>
            <p class="rb-muted">{{ status }}</p>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading…" />

    <div v-else-if="!session.isLoggedIn" class="rb-card">
        <p>Sign in with the same username (or email) and password you use for RichBot. That account’s MCP servers are what this client will reach.</p>
        <form @submit.prevent="signIn">
            <label>Username or email</label>
            <input v-model="username" class="rb-input" required autofocus>
            <label>Password</label>
            <input v-model="password" class="rb-input" type="password" required>
            <button class="rb-btn" type="submit" :disabled="signingIn">{{ signingIn ? 'Signing in…' : 'Sign in' }}</button>
        </form>
    </div>

    <div v-else class="rb-card">
        <p>An external app wants to use one of your MCP servers. Tools, prompts, and docs on that server will be available to the client as you.</p>
        <label>MCP server</label>
        <select v-model="serverId" class="rb-select">
            <option v-for="row in servers" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
        </select>
        <p v-if="!servers.length" class="rb-empty">You have no MCP servers. Create one under MCP servers, then return to this prompt.</p>
        <button class="rb-btn" type="button" :disabled="!serverId || !route.query.redirect_uri" @click="complete">Allow</button>
    </div>
</template>
