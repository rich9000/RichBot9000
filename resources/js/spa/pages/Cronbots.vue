<script setup>
import { onMounted, ref, computed, watch } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { api } from '../api/client';
import { filterRows, relativeTime } from '../format';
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
const runningId = ref(null);

async function load() {
    const data = await api.get('/scheduled-cronbots');
    rows.value = Array.isArray(data) ? data : [];
}

onMounted(async () => {
    try { await withLoad(load); } catch (e) { error.value = e.message; }
});

watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.message; });
});

const shown = computed(() => {
    let list = filterRows(rows.value, q.value, ['name', 'prompt', 'schedule', 'type']);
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
        return 'Schedule an assistant, a path, or a tool, then run it on a timer.';
    }
    if (!activeCount.value) {
        return `${rows.value.length} paused · enable one to run on schedule`;
    }
    return `${activeCount.value} of ${rows.value.length} running on schedule`;
});

function targetName(row) {
    return row.assistant?.name || row.conversation_path?.name || '';
}

function typeLabel(row) {
    if (row.type === 'conversation_path') {
        return 'path';
    }
    if (row.type === 'tool') {
        return 'tool';
    }
    return 'assistant';
}

function summaryLine(row) {
    if (row.type === 'tool') {
        return row.tool_name || row.tools?.[0]?.name || row.prompt || 'Scheduled tool';
    }
    return targetName(row) || row.prompt || row.description || 'No assistant or prompt yet';
}

function openRow(row) {
    router.push('/cronbots/' + row.id);
}

async function runNow(row) {
    error.value = '';
    delete row._ran;
    runningId.value = row.id;
    try {
        await api.post(`/scheduled-cronbots/${row.id}/trigger`, {});
        router.push('/cronbots/' + row.id);
    } catch (e) {
        error.value = e.message;
        row._ran = e.message;
    } finally {
        runningId.value = null;
    }
}

async function toggle(row) {
    try {
        await api.put(`/scheduled-cronbots/${row.id}`, { is_active: !row.is_active });
        await load();
    } catch (e) {
        error.value = e.message;
    }
}

async function remove(id) {
    if (!confirm('Delete this CronBot?')) {
        return;
    }
    try {
        await api.del(`/scheduled-cronbots/${id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>CronBots</h1>
            <p class="rb-muted">{{ headerHint }}</p>
        </div>
        <RouterLink class="rb-btn" to="/cronbots/create">New CronBot</RouterLink>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search CronBots…">
    <div v-if="rows.length" class="rb-filter-pills">
        <button class="rb-pill" :class="{ on: statusFilter === 'all' }" type="button" @click="statusFilter = 'all'">All ({{ rows.length }})</button>
        <button class="rb-pill" :class="{ on: statusFilter === 'active' }" type="button" @click="statusFilter = 'active'">Active ({{ activeCount }})</button>
        <button class="rb-pill" :class="{ on: statusFilter === 'paused' }" type="button" @click="statusFilter = 'paused'">Paused ({{ rows.length - activeCount }})</button>
    </div>
    <LoadingState v-if="loading" label="Loading CronBots…" />
    <div v-else-if="shown.length" class="rb-cron-list">
        <article
            v-for="row in shown"
            :key="row.id"
            class="rb-cron-card"
            @click="openRow(row)"
        >
            <div class="rb-cron-main">
                <div class="rb-cron-title">
                    <strong><RouterLink :to="'/cronbots/' + row.id" @click.stop>{{ row.name || ('CronBot #' + row.id) }}</RouterLink></strong>
                    <span class="rb-pill" :class="row.is_active ? 'ok' : 'bad'">{{ row.is_active ? 'active' : 'paused' }}</span>
                    <span class="rb-pill">{{ typeLabel(row) }}</span>
                </div>
                <p class="rb-muted rb-clip">{{ summaryLine(row) }}</p>
                <p class="rb-muted">
                    Next {{ relativeTime(row.next_run_at) }}
                    <template v-if="row.schedule"> · <code>{{ row.schedule }}</code></template>
                    <template v-if="row.last_run_at"> · last {{ relativeTime(row.last_run_at) }}</template>
                </p>
                <p v-if="row._ran" class="rb-error">{{ row._ran }}</p>
            </div>
            <div class="rb-row-actions" @click.stop>
                <button class="rb-btn sm" type="button" :disabled="runningId === row.id" @click="runNow(row)">{{ runningId === row.id ? 'Running…' : 'Run now' }}</button>
                <button class="rb-btn sm ghost" type="button" @click="toggle(row)">{{ row.is_active ? 'Pause' : 'Enable' }}</button>
                <button class="rb-btn sm danger" type="button" @click="remove(row.id)">Delete</button>
            </div>
        </article>
    </div>
    <p v-else class="rb-empty">{{ q || statusFilter !== 'all' ? 'No CronBots match.' : 'No CronBots yet. Create one, test with Run now, then enable it.' }}</p>
</template>
