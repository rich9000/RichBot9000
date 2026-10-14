<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { asList, filterRows, formatBytes, relativeTime, snippet } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';
import { useEasyModeStore } from '../stores/easyMode';

const router = useRouter();
const route = useRoute();
const easy = useEasyModeStore();
const { loading, withLoad } = usePageLoad();
const rows = ref([]);
const tools = ref([]);
const error = ref('');
const q = ref('');
const showCreate = ref(false);
const saving = ref(false);
const file = ref(null);
const form = reactive({
    name: '',
    description: '',
    source: 'upload',
    body: '',
    tool_id: '',
});

const isAdminList = computed(() => Boolean(route.meta.admin));
const shown = computed(() => filterRows(rows.value, q.value, ['name', 'description', 'original_name', 'tool_name', 'source', 'user_name']));

function showTo(id) {
    return (isAdminList.value ? '/admin/documents/' : '/documents/') + id;
}

async function load() {
    const [docs, t] = await Promise.all([
        api.get(isAdminList.value ? '/documents?all=1' : '/documents'),
        api.get('/me/tools').catch(() => []),
    ]);
    rows.value = asList(docs, ['documents']);
    let toolRows = Array.isArray(t) ? t : (t.tools || []);
    if (!toolRows.length) {
        const all = await api.get('/tools').catch(() => []);
        toolRows = Array.isArray(all) ? all : [];
    }
    tools.value = toolRows;
}

onMounted(async () => {
    try {
        await withLoad(load);
    } catch (e) {
        error.value = e.message;
    }
});
watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.message; });
});
watch(isAdminList, () => {
    load().catch((e) => { error.value = e.message; });
});

function onFile(event) {
    file.value = event.target.files?.[0] || null;
    if (file.value && !form.name) {
        form.name = file.value.name.replace(/\.[^.]+$/, '');
    }
}

function openCreate(source = 'upload') {
    error.value = '';
    form.name = '';
    form.description = '';
    form.source = source;
    form.body = '';
    form.tool_id = '';
    file.value = null;
    showCreate.value = true;
}

async function create() {
    error.value = '';
    saving.value = true;
    try {
        let created;
        if (form.source === 'tool') {
            created = await api.post('/documents', {
                name: form.name,
                description: form.description,
                source: 'tool',
                tool_id: Number(form.tool_id),
            });
        } else if (form.source === 'text') {
            created = await api.post('/documents', {
                name: form.name,
                description: form.description,
                source: 'upload',
                body: form.body,
            });
        } else {
            if (!file.value) {
                error.value = 'Choose a PDF, Word, or text file.';
                saving.value = false;
                return;
            }
            const body = new FormData();
            body.append('name', form.name);
            body.append('description', form.description);
            body.append('source', 'upload');
            body.append('file', file.value);
            created = await api.post('/documents', body);
        }
        showCreate.value = false;
        if (created.id) {
            router.push(showTo(created.id));
            return;
        }
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

function sourceLabel(row) {
    if (row.source === 'tool') {
        return 'Live tool';
    }
    if (row.source === 'text') {
        return 'Pasted text';
    }
    const mime = String(row.mime || '').toLowerCase();
    const name = String(row.original_name || '');
    const ext = name.includes('.') ? name.split('.').pop().toLowerCase() : '';
    if (mime.includes('pdf') || ext === 'pdf') return 'PDF';
    if (mime.includes('word') || ext === 'docx' || ext === 'doc') return 'Word';
    if (ext === 'md' || mime.includes('markdown')) return 'Markdown';
    if (ext === 'csv') return 'CSV';
    if (ext === 'json') return 'JSON';
    if (ext === 'html') return 'HTML';
    if (ext === 'txt' || mime.startsWith('text/')) return 'Text';
    return 'File';
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>{{ isAdminList ? 'All documents' : 'Documents' }}</h1>
            <p class="rb-muted">{{ isAdminList ? 'Every user’s PDFs, Word, and text on this site. Open one to download or delete it.' : 'Your PDFs, Word, and text for context. A live document is the output of a tool each time MCP reads it.' }}</p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn" type="button" @click="openCreate('upload')">Upload</button>
            <button class="rb-btn ghost" type="button" @click="openCreate('text')">Paste text</button>
            <button class="rb-btn ghost" type="button" @click="openCreate('tool')">Live tool</button>
        </div>
    </div>
    <p v-if="error && !showCreate" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search documents…">
    <LoadingState v-if="loading" label="Loading documents…" />
    <section v-else class="rb-card">
        <table class="rb-table">
            <thead><tr><th>Name</th><th v-if="isAdminList">Owner</th><th>Kind</th><th>When</th></tr></thead>
            <tbody>
                <tr v-for="row in shown" :key="row.id" class="rb-click-row" @click="$router.push(showTo(row.id))">
                    <td>
                        <strong><RouterLink :to="showTo(row.id)" @click.stop>{{ row.name }}</RouterLink></strong>
                        <div class="rb-muted rb-clip">{{ snippet(row.description, 80) }}</div>
                    </td>
                    <td v-if="isAdminList">{{ row.user_name || '—' }}</td>
                    <td>
                        <span class="rb-pill" :class="row.source === 'tool' ? 'ok' : ''" :title="row.original_name || ''">{{ sourceLabel(row) }}</span>
                        <div v-if="row.file_size" class="rb-muted">{{ formatBytes(row.file_size) }}</div>
                    </td>
                    <td class="rb-nowrap">{{ relativeTime(row.created_at) }}</td>
                </tr>
            </tbody>
        </table>
        <p v-if="!shown.length" class="rb-empty">{{ q ? 'No documents match.' : (isAdminList ? 'No documents on this site yet.' : 'No documents yet. Upload a file, paste text, or bind a tool.') }}</p>
    </section>

    <FormModal v-if="showCreate" :title="form.source === 'tool' ? 'Live tool document' : (form.source === 'text' ? 'Paste text' : 'Upload document')" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="create">
            <label>Name</label>
            <input v-model="form.name" class="rb-input" required>
            <label>Description</label>
            <input v-model="form.description" class="rb-input">
            <template v-if="form.source === 'upload'">
                <label>File</label>
                <input class="rb-input" type="file" accept=".pdf,.txt,.md,.csv,.json,.xml,.html,.docx,application/pdf,text/plain" @change="onFile">
                <p class="rb-muted">PDF, Word (.docx), Markdown, or plain text. Max 10 MB.</p>
            </template>
            <template v-else-if="form.source === 'text'">
                <label>Text</label>
                <textarea v-model="form.body" class="rb-textarea" required placeholder="Paste notes, a spec, or any text…"></textarea>
            </template>
            <template v-else>
                <label>Tool</label>
                <select v-model="form.tool_id" class="rb-select" required>
                    <option value="">Pick a tool</option>
                    <option v-for="row in tools" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
                </select>
                <p class="rb-muted">MCP clients that attach this document get a fresh tool result on each read, without calling the tool themselves.</p>
            </template>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
</template>
