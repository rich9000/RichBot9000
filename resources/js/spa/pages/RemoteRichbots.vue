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
const pairCode = ref('');
const pairName = ref('');
const pairing = ref(false);
const pairNotice = ref('');

async function pairDevice() {
    pairNotice.value = '';
    error.value = '';
    pairing.value = true;
    try {
        const row = await api.post('/remote-richbots/claim', {
            pairing_code: pairCode.value,
            name: pairName.value || undefined,
        });
        rows.value = [row, ...rows.value.filter((r) => r.id !== row.id)];
        pairNotice.value = `Paired “${row.name}”. It picks up its new name in a few seconds.`;
        pairCode.value = '';
        pairName.value = '';
    } catch (e) {
        error.value = e.message;
    } finally {
        pairing.value = false;
    }
}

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
    <form class="rb-card" style="margin-bottom:1rem" @submit.prevent="pairDevice">
        <div class="rb-card-head"><h2>Pair a device</h2></div>
        <p class="rb-muted">A new RichBot device shows a pairing code on its screen, on its status page, or says it out loud. Enter it here to add the device to your account.</p>
        <div class="rb-field-row">
            <input v-model="pairCode" class="rb-input" placeholder="Pairing code, like ABC-234" autocomplete="off" required>
            <input v-model="pairName" class="rb-input" placeholder="Name (optional)">
            <button class="rb-btn" type="submit" :disabled="pairing || !pairCode.trim()">{{ pairing ? 'Pairing…' : 'Pair' }}</button>
        </div>
        <p v-if="pairNotice" class="rb-muted">{{ pairNotice }}</p>
    </form>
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
