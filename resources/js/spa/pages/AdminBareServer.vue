<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { api } from '../api/client';
import { absoluteTime, snippet } from '../format';
import LoadingState from '../components/LoadingState.vue';
import { useEasyModeStore } from '../stores/easyMode';

const easy = useEasyModeStore();
const status = ref(null);
const error = ref('');
const notice = ref('');
const loading = ref(true);
const busy = ref('');
const checkedAt = ref('');

const running = computed(() => Boolean(status.value?.server?.running));
const relays = computed(() => status.value?.relays || []);
const config = computed(() => status.value?.config || {});
const supervisor = computed(() => status.value?.supervisor || {});

async function load() {
    status.value = await api.get('/bare-websocket/status');
    checkedAt.value = new Date().toISOString();
}

onMounted(async () => {
    try {
        await load();
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
});
watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.message; });
});

async function run(action) {
    if (action === 'stop' && !confirm('Stop the live voice server? Active calls will drop.')) {
        return;
    }
    if (action === 'restart' && !confirm('Restart the live voice server? Active calls will drop.')) {
        return;
    }
    error.value = '';
    notice.value = '';
    busy.value = action;
    try {
        const data = await api.post(`/bare-websocket/${action}`, {});
        status.value = data;
        notice.value = data.message || `${action} complete`;
    } catch (e) {
        error.value = e.data?.message || e.message;
        if (e.data?.server) {
            status.value = e.data;
        }
    } finally {
        busy.value = '';
        try { await load(); } catch { /* keep */ }
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Bare server</h1>
            <p class="rb-muted">
                Live stack is <code>bare:server</code> plus relay <code>bare:assistant-v2</code>.
                Start/stop uses systemd unit <code>richbot-bare-server</code>. Stopping drops live voice graphs.
            </p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn" type="button" :disabled="!!busy || running" :title="running ? 'Already running' : ''" @click="run('start')">{{ busy === 'start' ? 'Starting…' : 'Start' }}</button>
            <button class="rb-btn ghost" type="button" :disabled="!!busy || !running" @click="run('restart')">{{ busy === 'restart' ? 'Restarting…' : 'Restart' }}</button>
            <button class="rb-btn danger" type="button" :disabled="!!busy || !running" @click="run('stop')">{{ busy === 'stop' ? 'Stopping…' : 'Stop' }}</button>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <p v-if="notice" class="rb-ok">{{ notice }}</p>
    <LoadingState v-if="loading" label="Loading bare:server…" />
    <template v-else>
        <div class="rb-stats">
            <div class="rb-stat">
                <span class="rb-muted">bare:server</span>
                <strong>
                    <span class="rb-pill" :class="running ? 'ok' : 'bad'">{{ running ? 'running' : 'down' }}</span>
                </strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">PID</span>
                <strong>{{ status?.server?.pid || '—' }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Uptime</span>
                <strong class="rb-stat-name">{{ status?.server?.uptime || '—' }}</strong>
                <span v-if="checkedAt" class="rb-muted">checked {{ absoluteTime(checkedAt) }}</span>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Keep-alive</span>
                <strong>{{ supervisor.keep_alive ? 'systemd' : (supervisor.active || 'no') }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Relays</span>
                <strong>{{ relays.length }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">Listen</span>
                <strong class="rb-stat-name">{{ config.url || '—' }}</strong>
            </div>
        </div>
        <section class="rb-card">
            <div class="rb-card-head"><h2>Connect paths</h2></div>
            <dl class="rb-kv">
                <div v-for="(path, name) in (config.connect_paths || {})" :key="name">
                    <dt>{{ name }}</dt>
                    <dd><code>{{ path }}</code></dd>
                </div>
            </dl>
        </section>
        <section class="rb-card">
            <div class="rb-card-head"><h2>Relays</h2></div>
            <table v-if="relays.length" class="rb-table">
                <thead><tr><th>PID</th><th>Command</th></tr></thead>
                <tbody>
                    <tr v-for="row in relays" :key="row.pid">
                        <td>{{ row.pid }}</td>
                        <td class="rb-clip">{{ snippet(row.cmd || row.cmdline, 120) }}</td>
                    </tr>
                </tbody>
            </table>
            <p v-else class="rb-empty">No assistant-v2 relays right now.</p>
        </section>
    </template>
</template>
