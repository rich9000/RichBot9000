<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { api } from '../api/client';
import { filterRows, relativeTime, snippet } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';
import { useEasyModeStore } from '../stores/easyMode';

const router = useRouter();
const easy = useEasyModeStore();
const { loading, withLoad } = usePageLoad();
const rows = ref([]);
const error = ref('');
const q = ref('');
const showCreate = ref(false);
const saving = ref(false);
const form = reactive({
    name: '',
    type: 'php',
    path: '',
    description: '',
});

async function load() {
    const data = await api.get('/scripts');
    rows.value = Array.isArray(data) ? data : [];
}

onMounted(async () => {
    try { await withLoad(load); } catch (e) { error.value = e.message; }
});
watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.message; });
});

const shown = computed(() => filterRows(rows.value, q.value, ['name', 'type', 'path', 'description']));

async function create() {
    error.value = '';
    saving.value = true;
    try {
        const created = await api.post('/scripts', form);
        showCreate.value = false;
        form.name = '';
        form.path = '';
        form.description = '';
        router.push('/admin/scripts/' + created.id);
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function remove(row) {
    if (!confirm(`Delete script “${row.name}”?`)) {
        return;
    }
    try {
        await api.del(`/scripts/${row.id}`);
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Scripts</h1>
            <p class="rb-muted">Named script records. Creating one opens it.</p>
        </div>
        <button class="rb-btn" type="button" @click="showCreate = true">Add script</button>
    </div>
    <p v-if="error && !showCreate" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search scripts…">
    <LoadingState v-if="loading" label="Loading scripts…" />
    <div v-else class="rb-card">
        <table class="rb-table">
            <thead><tr><th>Name</th><th>Type</th><th>Runs</th><th>When</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in shown" :key="row.id">
                    <td>
                        <strong><RouterLink :to="'/admin/scripts/' + row.id">{{ row.name }}</RouterLink></strong>
                        <div class="rb-muted rb-clip">{{ snippet(row.path || row.description, 80) }}</div>
                    </td>
                    <td><span class="rb-pill">{{ row.type }}</span></td>
                    <td>{{ row.execution_count || 0 }}</td>
                    <td class="rb-nowrap">{{ relativeTime(row.updated_at || row.created_at) }}</td>
                    <td class="rb-row-actions">
                        <RouterLink class="rb-btn sm ghost" :to="'/admin/scripts/' + row.id">Open</RouterLink>
                        <button class="rb-btn sm danger" type="button" @click="remove(row)">Delete</button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!shown.length" class="rb-empty">{{ q ? 'No scripts match.' : 'No scripts yet.' }}</p>
    </div>
    <FormModal v-if="showCreate" title="Add script" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="create">
            <input v-model="form.name" class="rb-input" placeholder="Name" required autofocus>
            <input v-model="form.type" class="rb-input" placeholder="Type (php, twiml…)" required>
            <input v-model="form.path" class="rb-input" placeholder="Stored file path" required>
            <textarea v-model="form.description" class="rb-textarea" placeholder="Description"></textarea>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Creating…' : 'Create' }}</button>
        </form>
    </FormModal>
</template>
