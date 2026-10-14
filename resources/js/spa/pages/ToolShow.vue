<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import { api } from '../api/client';
import { humanLabel, snippet } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { useEasyModeStore } from '../stores/easyMode';

const route = useRoute();
const easy = useEasyModeStore();
const isAdminShow = computed(() => route.query.from === 'admin');
const listTo = computed(() => (isAdminShow.value ? '/admin/tools' : '/tools'));

const tool = ref(null);
const error = ref('');
const loading = ref(true);
const tab = ref('about');
const showAbout = ref(false);

const parameters = computed(() => tool.value?.parameters || []);
const groups = computed(() => tool.value?.groups || []);
const assistants = computed(() => tool.value?.assistants || []);
const usableAssistants = computed(() => assistants.value);

async function load() {
    const data = await api.get(`/tools/${route.params.id}`);
    tool.value = data;
    easy.setTitle(data.name || '');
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
    if (!route.params.id) {
        return;
    }
    load().catch((e) => { error.value = e.data?.message || e.message; });
});

watch(() => String(route.params.id || ''), () => {
    if (!route.params.id) {
        return;
    }
    load().catch((e) => { error.value = e.data?.message || e.message; });
});
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" :to="listTo">{{ isAdminShow ? 'Tools' : 'My Tools' }}</RouterLink>
            <h1>{{ tool?.name || 'Tool' }}</h1>
            <p class="rb-muted">{{ tool?.description || 'Parameters, groups, and which of your assistants have this tool.' }}</p>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading tool…" />

    <template v-if="tool && !loading">
        <div class="rb-stats">
            <button class="rb-stat" type="button" @click="showAbout = true">
                <span class="rb-muted">Source</span>
                <strong class="rb-stat-name">{{ tool.source || 'native' }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="tab = 'about'">
                <span class="rb-muted">Groups</span>
                <strong>{{ groups.length }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="tab = 'parameters'">
                <span class="rb-muted">Parameters</span>
                <strong>{{ parameters.length }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="tab = 'assistants'">
                <span class="rb-muted">Assistants</span>
                <strong>{{ assistants.length }}</strong>
            </button>
        </div>

        <div class="rb-tabs">
            <button class="rb-tab" :class="{ on: tab === 'about' }" type="button" @click="tab = 'about'">About</button>
            <button class="rb-tab" :class="{ on: tab === 'parameters' }" type="button" @click="tab = 'parameters'">Parameters</button>
            <button class="rb-tab" :class="{ on: tab === 'assistants' }" type="button" @click="tab = 'assistants'">Assistants</button>
        </div>

        <div v-if="tab === 'about'" class="rb-card" style="border-top-left-radius:0;border-top-right-radius:0">
            <div class="rb-card-head"><h2>About</h2></div>
            <p style="white-space:pre-wrap">{{ tool.description || 'No description.' }}</p>
            <p class="rb-muted">Catalog tools are created by an admin. Connect an MCP server on My Tools to pull in more.</p>
            <p v-if="groups.length"><strong>Groups</strong> {{ groups.map((g) => humanLabel(g.name) || g.name).join(', ') }}</p>
        </div>

        <div v-else-if="tab === 'parameters'" class="rb-card" style="border-top-left-radius:0;border-top-right-radius:0">
            <div class="rb-card-head"><h2>Parameters</h2></div>
            <table class="rb-table">
                <thead><tr><th>Name</th><th>Type</th><th>Required</th><th>Description</th></tr></thead>
                <tbody>
                    <tr v-for="row in parameters" :key="row.id || row.name">
                        <td><code>{{ row.name }}</code></td>
                        <td>{{ row.type }}</td>
                        <td><span class="rb-pill" :class="row.required ? 'warn' : ''">{{ row.required ? 'required' : 'optional' }}</span></td>
                        <td>{{ row.description }}</td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!parameters.length" class="rb-empty">This tool has no parameters.</p>
        </div>

        <div v-else class="rb-card" style="border-top-left-radius:0;border-top-right-radius:0">
            <div class="rb-card-head"><h2>Assistants that have this tool</h2></div>
            <table class="rb-table">
                <thead><tr><th>Assistant</th></tr></thead>
                <tbody>
                    <tr v-for="row in usableAssistants" :key="row.id">
                        <td><RouterLink :to="'/assistants/' + row.id">{{ row.name }}</RouterLink></td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!usableAssistants.length" class="rb-empty">None of the assistants you can see have this tool yet.</p>
        </div>
    </template>

    <FormModal v-if="showAbout" :title="tool?.name || 'Tool'" @close="showAbout = false">
        <p>{{ tool?.description || 'No description.' }}</p>
        <p class="rb-muted">You cannot edit catalog tools here. Ask an admin, or sync an MCP server from My Tools.</p>
        <button class="rb-btn" type="button" @click="showAbout = false">Close</button>
    </FormModal>
</template>
