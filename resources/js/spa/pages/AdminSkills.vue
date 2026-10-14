<script setup>
import { computed, onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import { api } from '../api/client';
import { filterRows, snippet } from '../format';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';

const { loading, withLoad } = usePageLoad();
const rows = ref([]);
const error = ref('');
const q = ref('');
const shown = computed(() => filterRows(rows.value, q.value, ['name', 'summary', 'user.name', 'user.email']));

async function load() {
    const data = await api.get('/skills');
    rows.value = Array.isArray(data) ? data : [];
}

onMounted(async () => {
    try { await withLoad(load); } catch (e) { error.value = e.message; }
});
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Skills</h1>
            <p class="rb-muted">Every account's instruction sheets. Open one to read or edit it.</p>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search skills…">
    <LoadingState v-if="loading" label="Loading skills…" />
    <div v-else class="rb-card">
        <table class="rb-table">
            <thead><tr><th>Name</th><th>Owner</th><th>Summary</th><th>Status</th></tr></thead>
            <tbody>
                <tr v-for="row in shown" :key="row.id">
                    <td><RouterLink :to="'/skills/' + row.id"><strong>{{ row.name }}</strong></RouterLink></td>
                    <td>{{ row.user?.name || row.user?.email || '—' }}</td>
                    <td class="rb-muted">{{ snippet(row.summary || row.body, 100) }}</td>
                    <td>{{ row.status }}</td>
                </tr>
            </tbody>
        </table>
        <p v-if="!shown.length" class="rb-empty">{{ q ? 'No skills match.' : 'No skills yet.' }}</p>
    </div>
</template>
