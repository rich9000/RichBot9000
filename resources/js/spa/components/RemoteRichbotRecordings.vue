<script setup>
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue';
import { api } from '../api/client';

// Recording settings and the recorded speech of one headless RichBot, by day or by search.
const props = defineProps({
    device: { type: Object, required: true },
});
const emit = defineEmits(['updated']);

const tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
const settings = reactive({ enabled: false, upload_audio: true, retention_days: 30, server_retention_days: 30 });
const days = ref({});
const recordings = ref([]);
const day = ref(new Date().toLocaleDateString('en-CA'));
const query = ref('');
const loading = ref(false);
const saving = ref(false);
const error = ref('');
const playing = ref(null);
let audio = null;
let audioUrl = null;

const dayOptions = computed(() => {
    const list = Object.entries(days.value);
    if (!list.some(([d]) => d === day.value)) list.unshift([day.value, 0]);
    return list;
});

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const params = new URLSearchParams({ tz });
        if (query.value.trim()) params.set('q', query.value.trim());
        else params.set('date', day.value);
        const data = await api.get(`/remote-richbots/${props.device.id}/recordings?${params}`);
        Object.assign(settings, data.recording);
        days.value = Array.isArray(data.days) ? {} : data.days;
        recordings.value = data.recordings;
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
}

async function save() {
    saving.value = true;
    error.value = '';
    try {
        const updated = await api.patch(`/remote-richbots/${props.device.id}/settings`, {
            recording: {
                enabled: settings.enabled,
                upload_audio: settings.upload_audio,
                retention_days: Number(settings.retention_days),
                server_retention_days: Number(settings.server_retention_days),
            },
        });
        emit('updated', updated);
    } catch (e) {
        error.value = e.message;
    } finally {
        saving.value = false;
    }
}

function stopAudio() {
    audio?.pause();
    if (audioUrl) URL.revokeObjectURL(audioUrl);
    audio = audioUrl = null;
    playing.value = null;
}

async function play(item) {
    if (playing.value === item.id) return stopAudio();
    stopAudio();
    try {
        // <audio src> cannot send the API token, so fetch the file first.
        const response = await fetch(`/api/remote-richbots/${props.device.id}/recordings/${item.id}/audio`, {
            headers: { Authorization: `Bearer ${api.getToken()}` },
        });
        if (!response.ok) throw new Error(`Audio not available (${response.status})`);
        audioUrl = URL.createObjectURL(await response.blob());
        audio = new Audio(audioUrl);
        audio.onended = stopAudio;
        playing.value = item.id;
        await audio.play();
    } catch (e) {
        stopAudio();
        error.value = e.message;
    }
}

async function remove(item) {
    if (!window.confirm('Delete this recording and its transcript?')) return;
    try {
        await api.del(`/remote-richbots/${props.device.id}/recordings/${item.id}`);
        recordings.value = recordings.value.filter((r) => r.id !== item.id);
    } catch (e) {
        error.value = e.message;
    }
}

function timeOf(item) {
    const at = new Date(item.started_at);
    const opts = { hour: 'numeric', minute: '2-digit', second: '2-digit' };
    return query.value.trim() ? at.toLocaleString([], { month: 'short', day: 'numeric', ...opts }) : at.toLocaleTimeString([], opts);
}

function seconds(ms) {
    return `${Math.max(1, Math.round(ms / 1000))}s`;
}

let searchTimer = null;
watch(query, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(load, 350);
});
watch(day, load);
onMounted(load);
onUnmounted(stopAudio);
</script>

<template>
    <section class="rb-card" style="margin-top:1rem">
        <div class="rb-card-head">
            <h2>Recordings</h2>
            <label class="rb-check">
                <input type="checkbox" v-model="settings.enabled" @change="save"> Record speech
            </label>
        </div>
        <p class="rb-muted">
            The device keeps the speech it hears (silence is skipped), transcribes it with Whisper on the device,
            and sends transcripts here. Keyword rules above run on these transcripts.
        </p>
        <form class="rb-form-compact" @submit.prevent="save">
            <div class="rb-field-row">
                <label>Keep on device
                    <input v-model="settings.retention_days" class="rb-input" type="number" min="1" max="365" style="width:5rem"> days
                </label>
                <label>Keep here
                    <input v-model="settings.server_retention_days" class="rb-input" type="number" min="1" max="365" style="width:5rem"> days
                </label>
                <label class="rb-check"><input type="checkbox" v-model="settings.upload_audio"> Upload audio, not just text</label>
                <button class="rb-btn sm" type="submit" :disabled="saving">Save</button>
            </div>
        </form>

        <div class="rb-field-row" style="margin-top:.75rem">
            <select v-model="day" class="rb-select" :disabled="Boolean(query.trim())">
                <option v-for="[d, count] in dayOptions" :key="d" :value="d">{{ d }} ({{ count }})</option>
            </select>
            <input v-model="query" class="rb-input" type="search" placeholder="Search all transcripts">
            <button class="rb-btn sm ghost" type="button" @click="load" :disabled="loading">Refresh</button>
        </div>
        <p v-if="error" class="rb-error">{{ error }}</p>

        <table class="rb-table">
            <thead><tr><th>Time</th><th>Length</th><th>Heard</th><th></th></tr></thead>
            <tbody>
                <tr v-for="item in recordings" :key="item.id">
                    <td class="rb-nowrap">{{ timeOf(item) }}</td>
                    <td class="rb-nowrap">{{ seconds(item.duration_ms) }}</td>
                    <td>
                        {{ item.text || item.live_text }}
                        <div v-if="!item.text" class="rb-muted">Quick transcript; the accurate one is still coming.</div>
                    </td>
                    <td class="rb-row-actions">
                        <button v-if="item.has_audio" class="rb-btn sm" type="button" @click="play(item)">{{ playing === item.id ? 'Stop' : 'Play' }}</button>
                        <button class="rb-btn sm ghost" type="button" @click="remove(item)">Delete</button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!loading && !recordings.length" class="rb-empty">
            {{ query.trim() ? 'No transcripts match.' : settings.enabled ? 'Nothing recorded this day.' : 'Recording is off.' }}
        </p>
    </section>
</template>
