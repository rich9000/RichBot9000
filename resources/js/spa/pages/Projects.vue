<script setup>
import { onMounted, reactive, ref, computed, watch } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { api } from '../api/client';
import { filterRows, snippet } from '../format';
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
const form = reactive({ name: '', description: '' });

async function load() {
    const data = await api.get('/projects');
    rows.value = Array.isArray(data) ? data : [];
}

onMounted(async () => {
    try { await withLoad(load); } catch (e) { error.value = e.message; }
});

watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.message; });
});

const shown = computed(() => filterRows(rows.value, q.value, ['name', 'description']));

async function create() {
    error.value = '';
    try {
        const created = await api.post('/projects', form);
        form.name = '';
        form.description = '';
        showCreate.value = false;
        router.push('/projects/' + created.id);
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : e.message;
    }
}

async function remove(id) {
    if (!confirm('Delete this project and its tasks?')) {
        return;
    }
    try {
        await api.del(`/projects/${id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Projects</h1>
            <p class="rb-muted">A project is a named pile of tasks. Open one to add steps, or ask Easy mode to build it.</p>
        </div>
        <button class="rb-btn" type="button" @click="showCreate = true">Add project</button>
    </div>
    <p v-if="error && !showCreate" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search projects…">
    <FormModal v-if="showCreate" title="Add project" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="create">
            <input v-model="form.name" class="rb-input" placeholder="Name" required autofocus>
            <textarea v-model="form.description" class="rb-textarea" placeholder="Description"></textarea>
            <button class="rb-btn" type="submit">Add project</button>
        </form>
    </FormModal>
    <LoadingState v-if="loading" label="Loading projects…" />
    <div v-else class="rb-card">
        <table class="rb-table">
            <thead><tr><th>Name</th><th>Tasks</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in shown" :key="row.id">
                    <td>
                        <strong><RouterLink :to="'/projects/' + row.id">{{ row.name }}</RouterLink></strong>
                        <div class="rb-muted rb-clip">{{ snippet(row.description, 80) }}</div>
                    </td>
                    <td><span class="rb-pill">{{ row.tasks_count ?? 0 }}</span></td>
                    <td class="rb-row-actions rb-row-actions-inline">
                        <RouterLink class="rb-btn sm ghost" :to="'/projects/' + row.id">Open</RouterLink>
                        <button class="rb-btn sm danger" type="button" @click="remove(row.id)">Delete</button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!shown.length" class="rb-empty">{{ q ? 'No projects match.' : 'No projects yet.' }}</p>
    </div>
</template>
