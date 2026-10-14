<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { RouterLink } from 'vue-router';
import { api } from '../api/client';
import { filterRows, relativeTime, statusTone } from '../format';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';
import { useEasyModeStore } from '../stores/easyMode';

const { loading, withLoad } = usePageLoad();
const easy = useEasyModeStore();
const rows = ref([]);
const error = ref('');
const q = ref('');

onMounted(async () => {
    try {
        await withLoad(async () => {
            const data = await api.get('/remote-richbots');
            rows.value = Array.isArray(data) ? data : [];
        });
    } catch (e) {
        error.value = e.message;
    }
});

watch(() => easy.revision, () => {
    api.get('/remote-richbots').then((data) => {
        rows.value = Array.isArray(data) ? data : [];
    }).catch((e) => { error.value = e.message; });
});

const shown = computed(() => filterRows(rows.value, q.value, ['name', 'status', 'location', 'ip_address']));
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Remote Richbots</h1>
            <p class="rb-muted">Devices that pair with this account. Open one to listen, look, and send commands. {{ shown.length }} of {{ rows.length }}</p>
        </div>
        <div class="rb-row-actions">
            <RouterLink class="rb-btn" to="/remote-richbot">Use this browser as a device</RouterLink>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search devices…">
    <LoadingState v-if="loading" label="Loading remote Richbots…" />
    <div v-else class="rb-card">
        <table class="rb-table">
            <thead><tr><th>Name</th><th>Status</th><th>Last seen</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in shown" :key="row.id">
                    <td>
                        <strong><RouterLink :to="'/remote-richbots/' + row.id">{{ row.name }}</RouterLink></strong>
                        <div class="rb-muted">{{ row.location || row.ip_address || '' }}</div>
                    </td>
                    <td><span class="rb-pill" :class="statusTone(row.status)">{{ row.status || 'unknown' }}</span></td>
                    <td class="rb-nowrap">{{ relativeTime(row.last_seen) }}</td>
                    <td class="rb-row-actions">
                        <RouterLink class="rb-btn sm ghost" :to="'/remote-richbots/' + row.id">Open</RouterLink>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!shown.length" class="rb-empty">
            {{ q ? 'No devices match.' : 'No remote Richbots yet. Open “Use this browser as a device” to register this tab as a kiosk.' }}
        </p>
    </div>
</template>
