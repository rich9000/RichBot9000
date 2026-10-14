<script setup>
import { onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { relativeTime, snippet } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { useEasyModeStore } from '../stores/easyMode';

const route = useRoute();
const router = useRouter();
const easy = useEasyModeStore();

const row = ref(null);
const content = ref('');
const contentLoading = ref(false);
const error = ref('');
const loading = ref(true);
const saving = ref(false);
const running = ref(false);
const showName = ref(false);
const showPath = ref(false);
const showNotes = ref(false);
const nameForm = reactive({ name: '', type: '' });
const pathForm = reactive({ path: '' });
const notesForm = reactive({ description: '' });

async function loadContent() {
    contentLoading.value = true;
    try {
        const file = await api.get(`/scripts/${route.params.id}/content`);
        content.value = file.content || '';
    } catch {
        content.value = '';
    } finally {
        contentLoading.value = false;
    }
}

async function load() {
    const data = await api.get(`/scripts/${route.params.id}`);
    row.value = data;
    easy.setTitle(data.name || '');
    loading.value = false;
    loadContent();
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

async function save(payload, close) {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/scripts/${row.value.id}`, payload);
        await load();
        close();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function run() {
    if (!confirm(`Run script “${row.value.name}”?`)) {
        return;
    }
    error.value = '';
    running.value = true;
    try {
        await api.post(`/scripts/${row.value.id}/execute`, {});
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        running.value = false;
    }
}

async function removeRow() {
    if (!confirm(`Delete script “${row.value.name}”?`)) {
        return;
    }
    try {
        await api.del(`/scripts/${row.value.id}`);
        router.push('/admin/scripts');
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/admin/scripts">Scripts</RouterLink>
            <h1>{{ row?.name || 'Script' }}</h1>
            <p class="rb-muted">{{ row?.description || row?.path }}</p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn ghost" type="button" :disabled="!row || running" @click="run">{{ running ? 'Running…' : 'Run' }}</button>
            <button class="rb-btn danger" type="button" :disabled="!row" @click="removeRow">Delete</button>
        </div>
    </div>
    <p v-if="error && !showName && !showPath && !showNotes" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading script…" />
    <template v-if="row && !loading">
        <div class="rb-stats">
            <button class="rb-stat" type="button" @click="showName = true; nameForm.name = row.name; nameForm.type = row.type">
                <span class="rb-muted">Name</span>
                <strong class="rb-stat-name">{{ row.name }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="showName = true; nameForm.name = row.name; nameForm.type = row.type">
                <span class="rb-muted">Type</span>
                <strong class="rb-stat-name">{{ row.type }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="showPath = true; pathForm.path = row.path">
                <span class="rb-muted">Path</span>
                <strong class="rb-stat-name">{{ snippet(row.path, 40) }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="showNotes = true; notesForm.description = row.description || ''">
                <span class="rb-muted">Notes</span>
                <strong class="rb-stat-name">{{ snippet(row.description, 40) || 'Not set' }}</strong>
            </button>
            <div class="rb-stat">
                <span class="rb-muted">Runs</span>
                <strong>{{ row.execution_count || 0 }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Last run</span>
                <strong class="rb-stat-name">{{ relativeTime(row.last_executed_at) || 'never' }}</strong>
            </div>
        </div>
        <section v-if="contentLoading || content" class="rb-card">
            <div class="rb-card-head"><h2>File contents</h2></div>
            <p v-if="contentLoading" class="rb-muted">Loading file…</p>
            <pre v-else class="rb-debug">{{ content }}</pre>
        </section>
    </template>
    <FormModal v-if="showName" title="Name and type" @close="showName = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="save({ name: nameForm.name, type: nameForm.type }, () => { showName = false; })">
            <input v-model="nameForm.name" class="rb-input" required autofocus>
            <input v-model="nameForm.type" class="rb-input" placeholder="Type">
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
    <FormModal v-if="showPath" title="Path" @close="showPath = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="save({ path: pathForm.path }, () => { showPath = false; })">
            <input v-model="pathForm.path" class="rb-input" required autofocus>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
    <FormModal v-if="showNotes" title="Notes" @close="showNotes = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="save({ description: notesForm.description }, () => { showNotes = false; })">
            <textarea v-model="notesForm.description" class="rb-textarea" rows="6"></textarea>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
</template>
