<script setup>
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { AUDIO_TYPES, formatClock } from '../audioWav';
import { asList, filterRows, formatBytes, relativeTime, snippet } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { useMicRecorder } from '../useMicRecorder';
import { usePageLoad } from '../usePageLoad';
import { useEasyModeStore } from '../stores/easyMode';

const router = useRouter();
const route = useRoute();
const easy = useEasyModeStore();
const { loading, withLoad } = usePageLoad();
const {
    recording,
    elapsed,
    previewUrl,
    blob: recordedBlob,
    start: startMic,
    stop: stopMic,
    reset: resetMic,
} = useMicRecorder();
const rows = ref([]);
const error = ref('');
const q = ref('');
const showCreate = ref(false);
const showRecord = ref(false);
const playingId = ref(null);
const player = ref(null);
const saving = ref(false);
const file = ref(null);
const form = reactive({
    name: '',
    description: '',
    type: 'general',
    context: '',
});
const recordForm = reactive({
    name: '',
    type: 'general',
});

const isAdminList = computed(() => Boolean(route.meta.admin));

function showTo(id) {
    return (isAdminList.value ? '/admin/audio/' : '/audio/') + id;
}

async function load() {
    const data = await api.get(isAdminList.value ? '/audio-files?all=1' : '/audio-files');
    rows.value = asList(data, ['data']);
}

onMounted(async () => {
    try { await withLoad(load); } catch (e) { error.value = e.message; }
});
watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.message; });
});
watch(isAdminList, () => {
    load().catch((e) => { error.value = e.message; });
});
watch(showRecord, (open) => {
    if (!open) {
        resetMic();
        recordForm.name = '';
        recordForm.type = 'general';
    }
});

const shown = computed(() => filterRows(rows.value, q.value, ['name', 'description', 'type', 'context', 'user.name']));

const grouped = computed(() => {
    const list = shown.value;
    const names = new Set(list.map((row) => row.name));
    const children = new Map();
    const roots = [];
    for (const row of list) {
        const match = String(row.name || '').match(/^(.*) \(G\.711\)$/);
        if (match && names.has(match[1])) {
            const bucket = children.get(match[1]) || [];
            bucket.push(row);
            children.set(match[1], bucket);
            continue;
        }
        roots.push(row);
    }
    return roots.flatMap((row) => [
        { row, nested: false },
        ...(children.get(row.name) || []).map((child) => ({ row: child, nested: true })),
    ]);
});

function onFile(event) {
    file.value = event.target.files?.[0] || null;
    if (file.value && !form.name) {
        form.name = file.value.name.replace(/\.[^.]+$/, '');
    }
}

async function create() {
    error.value = '';
    if (!file.value) {
        error.value = 'Choose an mp3, wav, or ogg file.';
        return;
    }
    saving.value = true;
    try {
        const body = new FormData();
        body.append('name', form.name);
        body.append('description', form.description);
        body.append('file', file.value);
        body.append('source_type', 'upload');
        body.append('type', form.type);
        body.append('context', form.context);
        const data = await api.post('/audio-files', body);
        const created = data.data || data;
        showCreate.value = false;
        form.name = '';
        form.description = '';
        form.context = '';
        file.value = null;
        if (created.id) {
            router.push(showTo(created.id));
            return;
        }
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function toggleRecord() {
    error.value = '';
    try {
        if (recording.value) {
            await stopMic();
            if (!recordForm.name) {
                recordForm.name = `Recording ${new Date().toLocaleString()}`;
            }
            return;
        }
        await startMic();
    } catch (e) {
        error.value = e.message || 'Could not use the microphone.';
    }
}

async function saveRecording() {
    error.value = '';
    if (!recordedBlob.value) {
        error.value = 'Record a clip first.';
        return;
    }
    if (!recordForm.name.trim()) {
        error.value = 'Name the recording.';
        return;
    }
    saving.value = true;
    try {
        const body = new FormData();
        body.append('name', recordForm.name.trim());
        body.append('file', recordedBlob.value, `${recordForm.name.trim()}.wav`);
        body.append('source_type', 'recording');
        body.append('type', recordForm.type);
        const data = await api.post('/audio-files', body);
        const created = data.data || data;
        showRecord.value = false;
        if (created.id) {
            router.push(showTo(created.id));
            return;
        }
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

function lengthLabel(row) {
    const time = Number(row.duration) > 0 ? formatClock(row.duration) : '';
    const size = formatBytes(row.file_size);
    if (time && size) {
        return `${time} · ${size}`;
    }
    return time || size || '—';
}

async function togglePlay(row) {
    error.value = '';
    if (playingId.value === row.id) {
        player.value?.pause();
        playingId.value = null;
        return;
    }
    playingId.value = row.id;
    await nextTick();
    try {
        await player.value?.play();
    } catch (e) {
        playingId.value = null;
        error.value = e.message || 'Could not play this file.';
    }
}

function onPlayMeta() {
    const seconds = player.value?.duration;
    if (!Number.isFinite(seconds) || seconds <= 0) {
        return;
    }
    const row = rows.value.find((item) => item.id === playingId.value);
    if (row && !(Number(row.duration) > 0)) {
        row.duration = Math.round(seconds);
    }
}

function onPlayEnded() {
    playingId.value = null;
}

async function remove(row) {
    if (!confirm(`Delete audio “${row.name}”?`)) {
        return;
    }
    try {
        await api.del(`/audio-files/${row.id}`);
        if (playingId.value === row.id) {
            playingId.value = null;
        }
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>{{ isAdminList ? 'All audio' : 'Audio' }}</h1>
            <p class="rb-muted">{{ isAdminList ? 'Every user’s recordings and clips. Open one to play, clip, or convert it.' : 'Your recordings and clips. Record, upload, then convert for the phone.' }}</p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn ghost" type="button" @click="showRecord = true">Record</button>
            <button class="rb-btn" type="button" @click="showCreate = true">Upload</button>
        </div>
    </div>
    <p v-if="error && !showCreate && !showRecord" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search audio…">
    <LoadingState v-if="loading" label="Loading audio…" />
    <div v-else class="rb-card">
        <table class="rb-table">
                <thead><tr><th>Name</th><th v-if="isAdminList">Owner</th><th>Type</th><th>Length</th><th>When</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="item in grouped" :key="item.row.id">
                        <td :style="item.nested ? 'padding-left:1.4rem' : ''">
                            <strong class="rb-clip"><RouterLink :to="showTo(item.row.id)">{{ item.row.name }}</RouterLink></strong>
                            <div class="rb-muted rb-clip">{{ item.nested ? 'Phone copy' : snippet(item.row.description, 80) }}</div>
                        </td>
                        <td v-if="isAdminList">{{ item.row.user?.name || '—' }}</td>
                        <td><span class="rb-pill">{{ item.row.type }}</span></td>
                        <td class="rb-nowrap">{{ lengthLabel(item.row) }}</td>
                        <td class="rb-nowrap">{{ relativeTime(item.row.created_at) }}</td>
                        <td class="rb-row-actions">
                            <button class="rb-btn sm ghost" type="button" @click="togglePlay(item.row)">
                                {{ playingId === item.row.id ? 'Pause' : 'Play' }}
                            </button>
                            <RouterLink class="rb-btn sm ghost" :to="showTo(item.row.id)">Open</RouterLink>
                            <button class="rb-btn sm danger" type="button" @click="remove(item.row)">Delete</button>
                        </td>
                    </tr>
                </tbody>
        </table>
        <audio
            v-if="playingId"
            :key="playingId"
            ref="player"
            :src="'/api/audio-files/' + playingId + '/serve'"
            @ended="onPlayEnded"
            @loadedmetadata="onPlayMeta"
            @durationchange="onPlayMeta"
        ></audio>
        <p v-if="!shown.length" class="rb-empty">{{ q ? 'No audio matches.' : (isAdminList ? 'No audio on this site yet.' : 'No audio yet. Record or upload a clip.') }}</p>
    </div>
    <FormModal v-if="showCreate" title="Upload audio" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="create">
            <input v-model="form.name" class="rb-input" placeholder="Name" required autofocus>
            <input class="rb-input" type="file" accept="audio/mpeg,audio/wav,audio/ogg,.mp3,.wav,.ogg" @change="onFile">
            <select v-model="form.type" class="rb-select">
                <option v-for="type in AUDIO_TYPES" :key="type" :value="type">{{ type }}</option>
            </select>
            <input v-model="form.context" class="rb-input" placeholder="Context (optional)">
            <textarea v-model="form.description" class="rb-textarea" placeholder="Description"></textarea>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Uploading…' : 'Upload' }}</button>
        </form>
    </FormModal>
    <FormModal v-if="showRecord" title="Record audio" @close="showRecord = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <div class="rb-form-compact">
            <div class="rb-row-actions" style="margin-bottom:0.75rem">
                <button class="rb-btn" type="button" :class="{ danger: recording }" @click="toggleRecord">
                    {{ recording ? 'Stop' : 'Start recording' }}
                </button>
                <span v-if="recording" class="rb-rec-live">{{ elapsed }}</span>
            </div>
            <audio v-if="previewUrl" :src="previewUrl" controls style="width:100%;margin-bottom:0.75rem"></audio>
            <input v-model="recordForm.name" class="rb-input" placeholder="Name" :disabled="recording">
            <select v-model="recordForm.type" class="rb-select" :disabled="recording">
                <option v-for="type in AUDIO_TYPES" :key="type" :value="type">{{ type }}</option>
            </select>
            <button class="rb-btn" type="button" :disabled="saving || recording || !recordedBlob" @click="saveRecording">
                {{ saving ? 'Saving…' : 'Save recording' }}
            </button>
        </div>
    </FormModal>
</template>
