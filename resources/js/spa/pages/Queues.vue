<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { api } from '../api/client';
import { filterRows, relativeTime, queueSource } from '../format';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';
import { useEasyModeStore } from '../stores/easyMode';

const router = useRouter();
const easy = useEasyModeStore();
const { loading, withLoad } = usePageLoad();
const rows = ref([]);
const error = ref('');
const q = ref('');
const statusFilter = ref('all');
const steppingId = ref(null);

async function load() {
    const data = await api.get('/queues');
    rows.value = Array.isArray(data) ? data : [];
}

onMounted(async () => {
    try { await withLoad(load); } catch (e) { error.value = e.message; }
});
watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.message; });
});

const shown = computed(() => {
    let list = filterRows(rows.value, q.value, ['name', 'email', 'type_label', 'source_label']);
    if (statusFilter.value === 'active') {
        list = list.filter((row) => row.is_active);
    } else if (statusFilter.value === 'paused') {
        list = list.filter((row) => !row.is_active);
    }
    return list;
});
const activeCount = computed(() => rows.value.filter((row) => row.is_active).length);
const headerHint = computed(() => {
    if (!rows.value.length) {
        return 'Watch a mailbox or POST URL and run each inbound payload through assistants.';
    }
    if (!activeCount.value) {
        return `${rows.value.length} paused · enable one to poll mail or process webhooks`;
    }
    return `${activeCount.value} of ${rows.value.length} running`;
});

function stepCount(row) {
    return Array.isArray(row.steps) ? row.steps.length : 0;
}

function openRow(row) {
    router.push('/queues/' + row.id);
}

async function step(row) {
    error.value = '';
    steppingId.value = row.id;
    try {
        await api.post(`/queues/${row.id}/step`, {});
        router.push('/queues/' + row.id);
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        steppingId.value = null;
    }
}

async function toggle(row) {
    try {
        await api.put(`/queues/${row.id}`, { is_active: !row.is_active });
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function remove(id) {
    if (!confirm('Delete this queue?')) {
        return;
    }
    try {
        await api.del(`/queues/${id}`);
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>My Queue</h1>
            <p class="rb-muted">{{ headerHint }}</p>
        </div>
        <RouterLink class="rb-btn" to="/queues/create">New queue</RouterLink>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search queues…">
    <div v-if="rows.length" class="rb-filter-pills">
        <button class="rb-pill" :class="{ on: statusFilter === 'all' }" type="button" @click="statusFilter = 'all'">All ({{ rows.length }})</button>
        <button class="rb-pill" :class="{ on: statusFilter === 'active' }" type="button" @click="statusFilter = 'active'">On ({{ activeCount }})</button>
        <button class="rb-pill" :class="{ on: statusFilter === 'paused' }" type="button" @click="statusFilter = 'paused'">Off ({{ rows.length - activeCount }})</button>
    </div>
    <LoadingState v-if="loading" label="Loading queues…" />
    <div v-else-if="shown.length" class="rb-cron-list">
        <article
            v-for="row in shown"
            :key="row.id"
            class="rb-cron-card"
            @click="openRow(row)"
        >
            <div class="rb-cron-main">
                <div class="rb-cron-title">
                    <strong><RouterLink :to="'/queues/' + row.id" @click.stop>{{ row.name || ('Queue #' + row.id) }}</RouterLink></strong>
                    <span class="rb-pill" :class="row.is_active ? 'ok' : 'bad'">{{ row.is_active ? 'on' : 'off' }}</span>
                    <span class="rb-pill">{{ row.type_label || 'email' }}</span>
                </div>
                <p class="rb-muted rb-clip">{{ queueSource(row) }} · {{ stepCount(row) }} step{{ stepCount(row) === 1 ? '' : 's' }}</p>
                <p class="rb-muted">
                    {{ row.items_count || 0 }} items
                    <template v-if="row.last_run_at"> · last {{ relativeTime(row.last_run_at) }}</template>
                    <template v-if="row.last_error"> · {{ row.last_error }}</template>
                </p>
            </div>
            <div class="rb-row-actions" @click.stop>
                <button class="rb-btn sm ghost" type="button" :disabled="steppingId === row.id" @click="step(row)">
                    {{ steppingId === row.id ? 'Stepping…' : 'Step' }}
                </button>
                <button class="rb-btn sm" type="button" @click="toggle(row)">{{ row.is_active ? 'Turn off' : 'Turn on' }}</button>
                <button class="rb-btn sm danger" type="button" @click="remove(row.id)">Delete</button>
            </div>
        </article>
    </div>
    <p v-else-if="!loading" class="rb-empty">{{ q ? 'No queues match.' : 'No queues yet. Create one for a mailbox or a webhook URL.' }}</p>
</template>
