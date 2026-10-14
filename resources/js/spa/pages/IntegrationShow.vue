<script setup>
import { onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { snippet } from '../format';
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
const showService = ref(false);
const showAuth = ref(false);
const showUrl = ref(false);

const serviceForm = reactive({ service: '', service_type: '' });
const authForm = reactive({ auth_type: '', api_key: '', username: '' });
const urlForm = reactive({ server_url: '' });

async function load() {
    const data = await api.get(`/integrations/${route.params.id}`);
    row.value = data;
    easy.setTitle(data.service || '');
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

function openService() {
    serviceForm.service = row.value?.service || '';
    serviceForm.service_type = row.value?.service_type || 'api';
    showService.value = true;
}
function openAuth() {
    authForm.auth_type = row.value?.auth_type || 'api_key';
    authForm.api_key = '';
    authForm.username = row.value?.username || '';
    showAuth.value = true;
}
function openUrl() {
    urlForm.server_url = row.value?.server_url || '';
    showUrl.value = true;
}

async function saveService() {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/integrations/${row.value.id}`, {
            service: serviceForm.service,
            service_type: serviceForm.service_type,
            auth_type: row.value.auth_type,
            scope: row.value.scope,
            server_url: row.value.server_url,
        });
        await load();
        showService.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function saveAuth() {
    error.value = '';
    saving.value = true;
    try {
        const payload = {
            service: row.value.service,
            service_type: row.value.service_type,
            auth_type: authForm.auth_type,
            scope: row.value.scope,
            server_url: row.value.server_url,
            username: authForm.username,
        };
        if (authForm.api_key) {
            payload.api_key = authForm.api_key;
        }
        await api.put(`/integrations/${row.value.id}`, payload);
        await load();
        showAuth.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function saveUrl() {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/integrations/${row.value.id}`, {
            service: row.value.service,
            service_type: row.value.service_type,
            auth_type: row.value.auth_type,
            scope: row.value.scope,
            server_url: urlForm.server_url,
        });
        await load();
        showUrl.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function removeRow() {
    if (!confirm('Delete this integration?')) {
        return;
    }
    try {
        await api.del(`/integrations/${row.value.id}`);
        router.push('/integrations');
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/integrations">Integrations</RouterLink>
            <h1>{{ row?.service || 'Integration' }}</h1>
            <p class="rb-muted">Keys stay on the server. This page never shows the stored secret.</p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn danger" type="button" :disabled="!row" @click="removeRow">Delete</button>
        </div>
    </div>
    <p v-if="error && !showService && !showAuth && !showUrl" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading integration…" />
    <template v-if="row && !loading">
        <div class="rb-stats">
            <button class="rb-stat" type="button" @click="openService">
                <span class="rb-muted">Service</span>
                <strong class="rb-stat-name">{{ row.service }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openService">
                <span class="rb-muted">Type</span>
                <strong>{{ row.service_type || 'api' }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openAuth">
                <span class="rb-muted">Auth</span>
                <strong>{{ row.auth_type || 'api_key' }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openUrl">
                <span class="rb-muted">URL</span>
                <strong class="rb-stat-name">{{ snippet(row.server_url, 36) || 'Not set' }}</strong>
            </button>
            <div class="rb-stat">
                <span class="rb-muted">Scope</span>
                <strong>{{ row.scope || 'user' }}</strong>
            </div>
        </div>
    </template>
    <FormModal v-if="showService" title="Service" @close="showService = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveService">
            <input v-model="serviceForm.service" class="rb-input" placeholder="Service name" required autofocus>
            <input v-model="serviceForm.service_type" class="rb-input" placeholder="api, webhook…">
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
    <FormModal v-if="showAuth" title="Auth" @close="showAuth = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveAuth">
            <input v-model="authForm.auth_type" class="rb-input" placeholder="api_key">
            <input v-model="authForm.username" class="rb-input" placeholder="Username">
            <input v-model="authForm.api_key" class="rb-input" type="password" placeholder="New API key (leave blank to keep)">
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
    <FormModal v-if="showUrl" title="Server URL" @close="showUrl = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveUrl">
            <input v-model="urlForm.server_url" class="rb-input" placeholder="https://…">
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
</template>
