<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { formatBytes, snippet } from '../format';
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
const showName = ref(false);
const nameForm = reactive({ name: '', description: '' });
const listTo = computed(() => (String(route.path || '').startsWith('/admin/documents') ? '/admin/documents' : '/documents'));

async function load() {
    row.value = await api.get(`/documents/${route.params.id}`);
    easy.setTitle(row.value.name || '');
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
    if (route.params.id) load().catch((e) => { error.value = e.data?.message || e.message; });
});
watch(() => String(route.params.id || ''), () => {
    if (route.params.id) load().catch((e) => { error.value = e.data?.message || e.message; });
});

function openName() {
    nameForm.name = row.value?.name || '';
    nameForm.description = row.value?.description || '';
    showName.value = true;
}

async function saveName() {
    error.value = '';
    saving.value = true;
    try {
        row.value = await api.put(`/documents/${row.value.id}`, {
            name: nameForm.name,
            description: nameForm.description,
        });
        showName.value = false;
        easy.setTitle(row.value.name || '');
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function download() {
    error.value = '';
    try {
        const token = api.getToken() || '';
        const res = await fetch(`/api/documents/${row.value.id}/serve`, {
            headers: { Authorization: token ? `Bearer ${token}` : '', Accept: '*/*' },
        });
        if (!res.ok) {
            throw new Error('Download failed.');
        }
        const blob = await res.blob();
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = row.value.original_name || row.value.name;
        a.click();
        URL.revokeObjectURL(url);
    } catch (e) {
        error.value = e.message;
    }
}

async function destroy() {
    if (!confirm('Delete this document?')) {
        return;
    }
    error.value = '';
    saving.value = true;
    try {
        await api.del(`/documents/${row.value.id}`);
        router.push(listTo.value);
    } catch (e) {
        error.value = e.data?.message || e.message;
        saving.value = false;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" :to="listTo">{{ listTo === '/admin/documents' ? 'All documents' : 'Documents' }}</RouterLink>
            <h1>{{ row?.name || 'Document' }}</h1>
            <p class="rb-muted">{{ row?.source === 'tool' ? 'Live tool output. MCP reads run the tool.' : 'Uploaded file. Extracted text is what assistants and MCP get as context.' }}</p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn ghost" type="button" :disabled="saving" @click="openName">Rename</button>
            <button v-if="row?.source !== 'tool'" class="rb-btn ghost" type="button" @click="download">Download</button>
            <button class="rb-btn danger" type="button" :disabled="saving" @click="destroy">Delete</button>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading document…" />
    <template v-else-if="row">
        <div class="rb-stats">
            <div class="rb-stat" v-if="row.user_name">
                <span class="rb-muted">Owner</span>
                <strong class="rb-stat-name">{{ row.user_name }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Kind</span>
                <strong class="rb-stat-name">{{ row.source === 'tool' ? 'live tool' : 'file' }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">{{ row.source === 'tool' ? 'Tool' : 'File' }}</span>
                <strong class="rb-stat-name">{{ row.tool_name || row.original_name || '—' }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Size</span>
                <strong>{{ row.file_size ? formatBytes(row.file_size) : '—' }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Text</span>
                <strong>{{ row.source === 'tool' ? 'on read' : (row.extracted_text ? 'extracted' : 'none') }}</strong>
            </div>
        </div>
        <section class="rb-card">
            <div class="rb-card-head"><h2>{{ row.source === 'tool' ? 'Live tool' : 'Extracted text' }}</h2></div>
            <p v-if="row.description" class="rb-muted">{{ row.description }}</p>
            <p v-if="row.source === 'tool'" class="rb-muted">Attach this on an MCP server as a document. Clients that read it get a fresh result from {{ row.tool_name || 'the tool' }} instead of calling that tool themselves.</p>
            <pre v-else-if="row.extracted_text" class="rb-debug" style="white-space:pre-wrap;max-height:28rem;overflow:auto">{{ snippet(row.extracted_text, 8000) }}</pre>
            <p v-else class="rb-empty">No text could be extracted from this file. PDFs need pdftotext on the server.</p>
        </section>
    </template>

    <FormModal v-if="showName" title="Rename document" @close="showName = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveName">
            <input v-model="nameForm.name" class="rb-input" required>
            <textarea v-model="nameForm.description" class="rb-textarea"></textarea>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
</template>
