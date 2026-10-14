<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { AUDIO_TYPES, bufferToWav, decodeAudioBlob, formatClock, sliceAudioBuffer } from '../audioWav';
import { snippet } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { useEasyModeStore } from '../stores/easyMode';

const route = useRoute();
const router = useRouter();
const easy = useEasyModeStore();

const row = ref(null);
const error = ref('');
const loading = ref(true);
const saving = ref(false);
const converting = ref(false);
const clipping = ref(false);
const showName = ref(false);
const showType = ref(false);
const showNotes = ref(false);
const showClip = ref(false);
const player = ref(null);
const currentTime = ref(0);
const duration = ref(0);
const clipStart = ref(0);
const clipEnd = ref(0);
const clipName = ref('');
const nameForm = reactive({ name: '' });
const typeForm = reactive({ type: 'general', context: '' });
const notesForm = reactive({ description: '' });
const isAdminShow = computed(() => String(route.path || '').startsWith('/admin/audio'));
const listTo = computed(() => (isAdminShow.value ? '/admin/audio' : '/audio'));

function showTo(id) {
    return (isAdminShow.value ? '/admin/audio/' : '/audio/') + id;
}

function unwrap(data) {
    return data?.data ?? data;
}

function playUrl() {
    return `/api/audio-files/${row.value.id}/serve`;
}

async function load() {
    const data = await api.get(`/audio-files/${route.params.id}`);
    row.value = unwrap(data);
    easy.setTitle(row.value.name || '');
    clipName.value = `${row.value.name || 'Clip'} (clip)`;
}

onMounted(async () => {
    try {
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        loading.value = false;
    }
});
watch(() => easy.revision, () => {
    if (route.params.id) {
        load().catch((e) => { error.value = e.data?.message || e.message; });
    }
});
watch(() => String(route.params.id || ''), () => {
    if (route.params.id) {
        load().catch((e) => { error.value = e.data?.message || e.message; });
    }
});

function onTime() {
    if (!player.value) {
        return;
    }
    currentTime.value = Number.isFinite(player.value.currentTime) ? player.value.currentTime : 0;
    duration.value = Number.isFinite(player.value.duration) ? player.value.duration : 0;
    if (clipEnd.value <= 0 && duration.value) {
        clipEnd.value = duration.value;
    }
}

function setClipStart() {
    clipStart.value = player.value?.currentTime || 0;
}

function setClipEnd() {
    clipEnd.value = player.value?.currentTime || 0;
}

let clipStop = null;

async function playClip() {
    if (!player.value) {
        return;
    }
    if (!(clipEnd.value > clipStart.value)) {
        error.value = 'Set a start and end, with end after start.';
        return;
    }
    if (clipStop) {
        player.value.removeEventListener('timeupdate', clipStop);
        clipStop = null;
    }
    player.value.currentTime = clipStart.value;
    const endAt = clipEnd.value;
    clipStop = () => {
        if (player.value && player.value.currentTime >= endAt) {
            player.value.pause();
            player.value.removeEventListener('timeupdate', clipStop);
            clipStop = null;
        }
    };
    player.value.addEventListener('timeupdate', clipStop);
    await player.value.play();
}

async function saveClip() {
    error.value = '';
    if (!(clipEnd.value > clipStart.value)) {
        error.value = 'Set a start and end, with end after start.';
        return;
    }
    const name = clipName.value.trim();
    if (!name) {
        error.value = 'Name the clip.';
        return;
    }
    clipping.value = true;
    try {
        const response = await fetch(playUrl());
        if (!response.ok) {
            throw new Error('Could not load this audio to clip.');
        }
        const source = await decodeAudioBlob(await response.blob());
        const sliced = sliceAudioBuffer(source, clipStart.value, clipEnd.value);
        const wav = bufferToWav(sliced);
        const body = new FormData();
        body.append('name', name);
        body.append('file', wav, `${name}.wav`);
        body.append('source_type', 'recording');
        body.append('type', row.value.type || 'general');
        const data = await api.post('/audio-files', body);
        const created = data.data || data;
        showClip.value = false;
        if (created.id) {
            router.push(showTo(created.id));
        }
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        clipping.value = false;
    }
}

async function convertUlaw() {
    error.value = '';
    if (!confirm(`Convert “${row.value.name}” to G.711 µ-law for Twilio voice?`)) {
        return;
    }
    converting.value = true;
    try {
        const data = await api.post('/audio-files/convert', {
            audio_file_id: row.value.id,
            name: `${row.value.name} (G.711)`,
            type: row.value.type,
            convert_to: 'ulaw',
        });
        const created = data.data || data;
        if (created.id) {
            router.push(showTo(created.id));
        }
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        converting.value = false;
    }
}

async function save(payload, close) {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/audio-files/${row.value.id}`, {
            name: payload.name ?? row.value.name,
            description: payload.description ?? row.value.description,
            type: payload.type ?? row.value.type,
            context: payload.context ?? row.value.context,
            is_active: row.value.is_active,
        });
        await load();
        close();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function removeRow() {
    if (!confirm(`Delete audio “${row.value.name}”?`)) {
        return;
    }
    try {
        await api.del(`/audio-files/${row.value.id}`);
        router.push(listTo.value);
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" :to="listTo">{{ isAdminShow ? 'All audio' : 'Audio' }}</RouterLink>
            <h1>{{ row?.name || 'Audio' }}</h1>
            <p class="rb-muted">{{ row?.description || 'Play it, clip a section, or convert for the phone.' }}</p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn ghost" type="button" :disabled="!row || converting" @click="convertUlaw">
                {{ converting ? 'Converting…' : 'Convert to G.711' }}
            </button>
            <button class="rb-btn danger" type="button" :disabled="!row" @click="removeRow">Delete</button>
        </div>
    </div>
    <p v-if="error && !showName && !showType && !showNotes" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading audio…" />
    <template v-if="row && !loading">
        <div class="rb-stats">
            <button class="rb-stat" type="button" @click="showName = true; nameForm.name = row.name">
                <span class="rb-muted">Name</span>
                <strong class="rb-stat-name">{{ row.name }}</strong>
            </button>
            <div class="rb-stat" v-if="isAdminShow">
                <span class="rb-muted">Owner</span>
                <strong class="rb-stat-name">{{ row.user?.name || '—' }}</strong>
            </div>
            <button class="rb-stat" type="button" @click="showType = true; typeForm.type = row.type; typeForm.context = row.context || ''">
                <span class="rb-muted">Type</span>
                <strong class="rb-stat-name">{{ row.type }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="showNotes = true; notesForm.description = row.description || ''">
                <span class="rb-muted">Notes</span>
                <strong class="rb-stat-name">{{ snippet(row.description, 40) || 'Not set' }}</strong>
            </button>
            <div class="rb-stat">
                <span class="rb-muted">Source</span>
                <strong class="rb-stat-name">{{ row.source_type || '—' }}</strong>
            </div>
        </div>
        <section class="rb-card">
            <audio
                ref="player"
                :src="playUrl()"
                controls
                style="width:100%"
                @timeupdate="onTime"
                @loadedmetadata="onTime"
            ></audio>
            <div class="rb-row-actions" style="margin-top:0.85rem">
                <button class="rb-btn ghost" type="button" @click="showClip = !showClip">
                    {{ showClip ? 'Hide clip tools' : 'Clip / trim' }}
                </button>
            </div>
            <div v-if="showClip" style="margin-top:0.85rem">
                <p class="rb-muted">Mark start and end on the player, then save a new file.</p>
                <p>Now {{ formatClock(currentTime) }} — start {{ formatClock(clipStart) }} — end {{ formatClock(clipEnd) }}</p>
                <div class="rb-row-actions" style="margin:0.6rem 0">
                    <button class="rb-btn ghost sm" type="button" @click="setClipStart">Set start</button>
                    <button class="rb-btn ghost sm" type="button" @click="setClipEnd">Set end</button>
                    <button class="rb-btn ghost sm" type="button" @click="playClip">Play clip</button>
                </div>
                <form class="rb-form-compact" @submit.prevent="saveClip">
                    <input v-model="clipName" class="rb-input" placeholder="New clip name" required>
                    <button class="rb-btn" type="submit" :disabled="clipping">{{ clipping ? 'Saving clip…' : 'Save clip as new file' }}</button>
                </form>
            </div>
        </section>
    </template>
    <FormModal v-if="showName" title="Rename audio" @close="showName = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="save({ name: nameForm.name }, () => { showName = false; })">
            <input v-model="nameForm.name" class="rb-input" required autofocus>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
    <FormModal v-if="showType" title="Type" @close="showType = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="save({ type: typeForm.type, context: typeForm.context }, () => { showType = false; })">
            <select v-model="typeForm.type" class="rb-select">
                <option v-for="type in AUDIO_TYPES" :key="type" :value="type">{{ type }}</option>
            </select>
            <input v-model="typeForm.context" class="rb-input" placeholder="Context">
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
    <FormModal v-if="showNotes" title="Notes" @close="showNotes = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="save({ description: notesForm.description }, () => { showNotes = false; })">
            <textarea v-model="notesForm.description" class="rb-textarea" rows="6"></textarea>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
</template>
