<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { RouterLink } from 'vue-router';
import { api } from '../api/client';
import { filterRows, snippet } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';

const { loading, withLoad } = usePageLoad();
const rows = ref([]);
const groups = ref([]);
const error = ref('');
const q = ref('');
const showCreate = ref(false);
const saving = ref(false);
const form = reactive({ name: '', summary: '', body: '', skill_group_id: '' });
const shown = computed(() => filterRows(rows.value, q.value, ['name', 'summary', 'body']));

async function load() {
    const [skills, groupRows] = await Promise.all([
        api.get('/skills'),
        api.get('/skill-groups'),
    ]);
    rows.value = Array.isArray(skills) ? skills : [];
    groups.value = Array.isArray(groupRows) ? groupRows : [];
}

onMounted(async () => {
    try { await withLoad(load); } catch (e) { error.value = e.message; }
});

function openCreate() {
    form.name = '';
    form.summary = '';
    form.body = '';
    form.skill_group_id = '';
    error.value = '';
    showCreate.value = true;
}

async function create() {
    error.value = '';
    saving.value = true;
    try {
        await api.post('/skills', {
            name: form.name.trim(),
            summary: form.summary.trim(),
            body: form.body,
            skill_group_id: form.skill_group_id ? Number(form.skill_group_id) : null,
        });
        showCreate.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Skills</h1>
            <p class="rb-muted">Instructions an assistant can follow. Search finds the summary. Fetch loads the full instructions.</p>
        </div>
        <button class="rb-btn" type="button" @click="openCreate">New skill</button>
    </div>
    <p v-if="error && !showCreate" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search skills…">
    <FormModal v-if="showCreate" title="New skill" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="create">
            <label class="rb-req">Name</label>
            <input v-model="form.name" class="rb-input" required>
            <label>Summary</label>
            <input v-model="form.summary" class="rb-input" placeholder="One line so search can find it">
            <label class="rb-req">Instructions</label>
            <textarea v-model="form.body" class="rb-textarea" required></textarea>
            <label>Group</label>
            <select v-model="form.skill_group_id" class="rb-select">
                <option value="">None</option>
                <option v-for="group in groups" :key="group.id" :value="String(group.id)">{{ group.name }}</option>
            </select>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save skill' }}</button>
        </form>
    </FormModal>
    <LoadingState v-if="loading" label="Loading skills…" />
    <div v-else class="rb-card">
        <table class="rb-table">
            <thead><tr><th>Name</th><th>Summary</th><th>Groups</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in shown" :key="row.id">
                    <td><RouterLink :to="'/skills/' + row.id"><strong>{{ row.name }}</strong></RouterLink></td>
                    <td class="rb-muted">{{ snippet(row.summary || row.body, 120) }}</td>
                    <td>{{ (row.groups || []).map((group) => group.name).join(', ') || '—' }}</td>
                    <td><RouterLink class="rb-btn sm ghost" :to="'/skills/' + row.id">Edit</RouterLink></td>
                </tr>
            </tbody>
        </table>
        <p v-if="!shown.length" class="rb-empty">{{ q ? 'No skills match.' : 'No skills yet. Add the instructions an assistant should follow.' }}</p>
    </div>
</template>
