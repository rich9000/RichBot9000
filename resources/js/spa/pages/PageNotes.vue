<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink } from 'vue-router';
import { api } from '../api/client';
import { PAGE_NOTE_TYPES, filterRows, pageNoteTypeClass, pageNoteTypeLabel, relativeTime } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';
import { useEasyModeStore } from '../stores/easyMode';

const { loading, withLoad } = usePageLoad();
const easy = useEasyModeStore();
const rows = ref([]);
const error = ref('');
const q = ref('');
const status = ref('open');
const type = ref('');
const editing = ref(null);
const saving = ref(false);
const editForm = reactive({ type: 'note', title: '', body: '' });

const shown = computed(() => filterRows(rows.value, q.value, ['title', 'body', 'page_path', 'type', 'status']));

async function load() {
    const params = new URLSearchParams();
    if (status.value) {
        params.set('status', status.value);
    }
    if (type.value) {
        params.set('type', type.value);
    }
    const query = params.toString();
    const data = await api.get('/page-notes' + (query ? '?' + query : ''));
    rows.value = Array.isArray(data) ? data : [];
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

async function setStatus(row, next) {
    error.value = '';
    try {
        const updated = await api.put(`/page-notes/${row.id}`, { status: next });
        rows.value = rows.value.map((item) => (item.id === row.id ? updated : item));
        if (status.value && updated.status !== status.value) {
            rows.value = rows.value.filter((item) => item.id !== row.id);
        }
    } catch (e) {
        error.value = e.message;
    }
}

async function changeFilter() {
    error.value = '';
    try {
        await load();
    } catch (e) {
        error.value = e.message;
    }
}

function openEdit(row) {
    error.value = '';
    editing.value = row;
    editForm.type = row.type === 'issue' ? 'bug' : (row.type || 'note');
    editForm.title = row.title || '';
    editForm.body = row.body || '';
}

async function saveEdit() {
    error.value = '';
    saving.value = true;
    try {
        const updated = await api.put(`/page-notes/${editing.value.id}`, { ...editForm });
        rows.value = rows.value.map((item) => (item.id === updated.id ? updated : item));
        editing.value = null;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : e.message;
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Page notes</h1>
            <p class="rb-muted">Feature requests, bugs, to-dos, design ideas, and notes. Everyone on this workspace can see them.</p>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <div class="rb-field-row" style="margin-bottom:0.75rem">
        <select v-model="status" class="rb-select" @change="changeFilter">
            <option value="open">Open</option>
            <option value="done">Done</option>
            <option value="dismissed">Dismissed</option>
            <option value="">All statuses</option>
        </select>
        <select v-model="type" class="rb-select" @change="changeFilter">
            <option value="">All types</option>
            <option v-for="row in PAGE_NOTE_TYPES" :key="row.value" :value="row.value">{{ row.label }}</option>
        </select>
        <input v-model="q" class="rb-search" style="margin:0" placeholder="Search notes…">
    </div>
    <LoadingState v-if="loading" label="Loading notes…" />
    <div v-else class="rb-card">
        <table class="rb-table">
            <thead><tr><th>Type</th><th>Title</th><th>Page</th><th>From</th><th>When</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in shown" :key="row.id">
                    <td><span class="rb-pill" :class="pageNoteTypeClass(row.type)">{{ pageNoteTypeLabel(row.type) }}</span></td>
                    <td>
                        <strong><RouterLink :to="'/page-notes/' + row.id">{{ row.title }}</RouterLink></strong>
                        <div class="rb-muted rb-clip">{{ row.body }}</div>
                    </td>
                    <td>
                        <RouterLink v-if="row.page_path" :to="row.page_path">{{ row.page_path }}</RouterLink>
                        <span v-else class="rb-muted">—</span>
                    </td>
                    <td>{{ row.user?.name || row.user?.email || '—' }}</td>
                    <td class="rb-nowrap">{{ relativeTime(row.created_at) }}</td>
                    <td class="rb-row-actions">
                        <RouterLink class="rb-btn sm ghost" :to="'/page-notes/' + row.id">Open</RouterLink>
                        <button class="rb-btn sm ghost" type="button" @click="openEdit(row)">Edit</button>
                        <button v-if="row.status !== 'done'" class="rb-btn sm ghost" type="button" @click="setStatus(row, 'done')">Done</button>
                        <button v-if="row.status !== 'open'" class="rb-btn sm ghost" type="button" @click="setStatus(row, 'open')">Reopen</button>
                        <button v-if="row.status === 'open'" class="rb-btn sm danger" type="button" @click="setStatus(row, 'dismissed')">Dismiss</button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!shown.length" class="rb-empty">{{ q ? 'No notes match.' : 'No page notes yet.' }}</p>
    </div>
    <FormModal v-if="editing" title="Edit page note" @close="editing = null">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="saveEdit">
            <label>Type</label>
            <select v-model="editForm.type" class="rb-select">
                <option v-for="row in PAGE_NOTE_TYPES" :key="row.value" :value="row.value">{{ row.label }}</option>
            </select>
            <label class="rb-req">Title</label>
            <input v-model="editForm.title" class="rb-input" required>
            <label>Details</label>
            <textarea v-model="editForm.body" class="rb-textarea"></textarea>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save note' }}</button>
        </form>
    </FormModal>
</template>
