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
const form = reactive({ title: '', description: '', status: 'draft' });

async function load() {
    const data = await api.get('/surveys');
    rows.value = Array.isArray(data) ? data : (data.data || []);
}

onMounted(async () => {
    try { await withLoad(load); } catch (e) { error.value = e.message; }
});

watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.message; });
});

const shown = computed(() => filterRows(rows.value, q.value, ['title', 'description', 'status']));

async function create() {
    error.value = '';
    try {
        const created = await api.post('/surveys', form);
        form.title = '';
        form.description = '';
        form.status = 'draft';
        showCreate.value = false;
        router.push('/surveys/' + created.id);
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : e.message;
    }
}

async function publish(row) {
    error.value = '';
    try {
        await api.put(`/surveys/${row.id}`, {
            title: row.title,
            description: row.description || '',
            status: 'active',
        });
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : e.message;
    }
}

async function remove(id) {
    if (!confirm('Delete this survey?')) {
        return;
    }
    try {
        await api.del(`/surveys/${id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Surveys</h1>
            <p class="rb-muted">Build a questionnaire, then run it as a web form, a phone call, or both through a campaign.</p>
        </div>
        <button class="rb-btn" type="button" @click="showCreate = true">Create survey</button>
    </div>
    <p v-if="error && !showCreate" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search surveys…">
    <FormModal v-if="showCreate" title="Create survey" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="create">
            <input v-model="form.title" class="rb-input" placeholder="Title" required autofocus>
            <textarea v-model="form.description" class="rb-textarea" placeholder="Description"></textarea>
            <select v-model="form.status" class="rb-select">
                <option value="draft">draft</option>
                <option value="active">active</option>
                <option value="archived">archived</option>
            </select>
            <button class="rb-btn" type="submit">Create survey</button>
        </form>
    </FormModal>
    <LoadingState v-if="loading" label="Loading surveys…" />
    <div v-else class="rb-card">
        <table class="rb-table stack">
            <thead><tr><th>Title</th><th>Status</th><th>Questions</th><th>Campaigns</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in shown" :key="row.id">
                    <td data-label="Title">
                        <strong><RouterLink :to="'/surveys/' + row.id" :title="row.title">{{ row.title }}</RouterLink></strong>
                        <div class="rb-muted rb-clip" :title="row.description">{{ row.description }}</div>
                    </td>
                    <td data-label="Status" class="rb-nowrap">
                        <span class="rb-pill" :class="row.status === 'active' ? 'ok' : ''">{{ row.status }}</span>
                        <span v-if="row.status === 'draft' && (row.campaigns_count || 0) > 0" class="rb-pill warn">live campaigns</span>
                    </td>
                    <td data-label="Questions" class="rb-nowrap">{{ row.questions_count ?? row.questions?.length ?? 0 }}</td>
                    <td data-label="Campaigns" class="rb-nowrap">{{ row.campaigns_count ?? 0 }}</td>
                    <td class="rb-row-actions">
                        <RouterLink class="rb-btn sm" :to="'/surveys/' + row.id">Open</RouterLink>
                        <button v-if="row.status === 'draft'" class="rb-btn sm ghost" type="button" @click="publish(row)">Publish</button>
                        <button class="rb-btn sm danger" type="button" @click="remove(row.id)">Delete</button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!shown.length" class="rb-empty">{{ q ? 'No surveys match.' : 'No surveys yet.' }}</p>
    </div>
</template>
