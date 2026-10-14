<script setup>
import { onMounted, reactive, ref, computed, watch } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { api } from '../api/client';
import { filterRows } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';
import { useEasyModeStore } from '../stores/easyMode';

const router = useRouter();
const { loading, withLoad } = usePageLoad();
const easy = useEasyModeStore();
const rows = ref([]);
const error = ref('');
const q = ref('');
const showCreate = ref(false);
const form = reactive({
    scope: 'user',
    service: '',
    service_type: 'api',
    auth_type: 'api_key',
    server_url: '',
    api_key: '',
});

async function load() {
    const data = await api.get('/integrations');
    rows.value = Array.isArray(data) ? data : [];
}

onMounted(async () => {
    try { await withLoad(load); } catch (e) { error.value = e.message; }
});

watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.message; });
});

const shown = computed(() => filterRows(rows.value, q.value, ['service', 'service_type', 'auth_type']));

async function create() {
    error.value = '';
    try {
        const created = await api.post('/integrations', form);
        form.service = '';
        form.server_url = '';
        form.api_key = '';
        showCreate.value = false;
        router.push('/integrations/' + created.id);
    } catch (e) {
        error.value = e.data?.message || e.message;
        if (e.data?.errors) {
            error.value = Object.values(e.data.errors).flat().join(' ');
        }
    }
}

async function remove(id) {
    if (!confirm('Delete this integration?')) {
        return;
    }
    try {
        await api.del(`/integrations/${id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Integrations</h1>
            <p class="rb-muted">Connect an API, webhook, or third-party service. Open one to edit URL and auth without showing the stored key.</p>
        </div>
        <button class="rb-btn" type="button" @click="showCreate = true">Add integration</button>
    </div>
    <p v-if="error && !showCreate" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search integrations…">
    <FormModal v-if="showCreate" title="Add integration" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="create">
            <label>Service</label>
            <input v-model="form.service" class="rb-input" required autofocus>
            <label>Service type</label>
            <input v-model="form.service_type" class="rb-input" required>
            <label>Auth type</label>
            <input v-model="form.auth_type" class="rb-input" required>
            <label>Scope</label>
            <select v-model="form.scope" class="rb-select">
                <option value="user">user</option>
                <option value="system">system</option>
            </select>
            <label>Server URL</label>
            <input v-model="form.server_url" class="rb-input" placeholder="https://...">
            <label>API key</label>
            <input v-model="form.api_key" class="rb-input" type="password">
            <button class="rb-btn" type="submit">Add integration</button>
        </form>
    </FormModal>
    <LoadingState v-if="loading" label="Loading integrations…" />
    <div v-else class="rb-card">
        <table class="rb-table">
            <thead><tr><th>Service</th><th>Type</th><th>Auth</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in shown" :key="row.id">
                    <td>
                        <strong><RouterLink :to="'/integrations/' + row.id">{{ row.service }}</RouterLink></strong>
                    </td>
                    <td>{{ row.service_type }}</td>
                    <td>{{ row.auth_type }}</td>
                    <td class="rb-row-actions">
                        <RouterLink class="rb-btn sm ghost" :to="'/integrations/' + row.id">Open</RouterLink>
                        <button class="rb-btn sm danger" type="button" @click="remove(row.id)">Delete</button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!shown.length" class="rb-empty">{{ q ? 'No integrations match.' : 'No integrations yet. Add a service name, URL, and API key to connect an external system this account can use.' }}</p>
    </div>
</template>
