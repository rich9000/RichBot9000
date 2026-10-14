<script setup>
import { onMounted, ref, watch } from 'vue';
import { api } from '../api/client';
import { relativeTime, snippet } from '../format';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';
import { useEasyModeStore } from '../stores/easyMode';

const { loading, withLoad } = usePageLoad();
const easy = useEasyModeStore();
const rows = ref([]);
const error = ref('');

async function load() {
    const data = await api.get('/eventlogs?simple=1&user_specific=1');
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
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Notifications</h1>
            <p class="rb-muted">Recent events for your account.</p>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading notifications…" />
    <div v-else class="rb-card">
        <table class="rb-table">
            <thead><tr><th>Type</th><th>Description</th><th>When</th></tr></thead>
            <tbody>
                <tr v-for="row in rows" :key="row.id">
                    <td><span class="rb-pill">{{ row.event_type }}</span></td>
                    <td>{{ snippet(row.description, 120) }}</td>
                    <td class="rb-nowrap">{{ relativeTime(row.created_at) }}</td>
                </tr>
            </tbody>
        </table>
        <p v-if="!rows.length" class="rb-empty">No recent events.</p>
    </div>
</template>
