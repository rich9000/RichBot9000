<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import { api } from '../api/client';
import { relativeTime } from '../format';
import DisplayFrame from '../components/DisplayFrame.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';
import { useEasyModeStore } from '../stores/easyMode';
import { useDisplayStore } from '../stores/display';

const route = useRoute();
const easy = useEasyModeStore();
const displayStore = useDisplayStore();
const { loading, withLoad } = usePageLoad();

const rows = ref([]);
const current = ref(null);
const error = ref('');
const copied = ref(false);
let pollTimer = null;
let lastAudio = '';
let lastStamp = '';

const selectedId = computed(() => Number(route.params.id || 0));
const settings = computed(() => String(route.query.panel || '') === 'settings');
const stale = computed(() => {
    const stamp = current.value?.updated_at;
    if (!stamp) {
        return false;
    }
    const time = new Date(stamp).getTime();
    return Number.isFinite(time) && Date.now() - time > 7 * 24 * 60 * 60 * 1000;
});

async function loadList() {
    const data = await api.get('/displays');
    rows.value = Array.isArray(data) ? data : [];
}

async function loadSelected(id) {
    if (!id) {
        current.value = null;
        return;
    }
    const data = await api.get(`/displays/${id}`);
    current.value = data;
    displayStore.sync(data);
    playAudio(data);
}

function playAudio(data) {
    if (displayStore.muted || !data?.audio_url) {
        return;
    }
    if (data.audio_url === lastAudio && data.updated_at === lastStamp) {
        return;
    }
    lastAudio = data.audio_url;
    lastStamp = data.updated_at || '';
    const audio = new Audio(data.audio_url);
    audio.play().catch(() => {});
}

async function refresh() {
    await loadList();
    if (selectedId.value) {
        await loadSelected(selectedId.value);
        return;
    }
    current.value = null;
}

onMounted(async () => {
    try {
        await withLoad(refresh);
    } catch (e) {
        error.value = e.message;
    }
    pollTimer = setInterval(() => {
        refresh().catch(() => {});
    }, 2500);
});

onBeforeUnmount(() => {
    if (pollTimer) {
        clearInterval(pollTimer);
        pollTimer = null;
    }
});

watch(() => easy.revision, () => {
    refresh().catch((e) => { error.value = e.message; });
});

watch(() => String(route.params.id || ''), () => {
    if (selectedId.value) {
        loadSelected(selectedId.value).catch((e) => { error.value = e.message; });
    }
});

async function copyLink() {
    const url = current.value?.share_url;
    if (!url) {
        return;
    }
    try {
        await navigator.clipboard.writeText(url);
        copied.value = true;
        setTimeout(() => { copied.value = false; }, 1600);
    } catch {
        error.value = 'Could not copy the kiosk link.';
    }
}

function openKiosk() {
    if (current.value?.share_url) {
        window.open(current.value.share_url, '_blank', 'noopener');
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>{{ settings ? 'Display settings' : 'Live display' }}</h1>
            <p class="rb-muted">{{ settings ? 'Name, kiosk link, and sound for this screen.' : 'A screen the assistant can draw on. Put it on a TV with the kiosk link, or keep it here while you talk.' }}</p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn ghost sm" type="button" @click="displayStore.toggleMute()">
                {{ displayStore.muted ? 'Unmute' : 'Mute' }}
            </button>
            <button class="rb-btn ghost sm" type="button" :disabled="!current?.share_url" @click="copyLink">
                {{ copied ? 'Copied' : 'Copy kiosk link' }}
            </button>
            <button class="rb-btn sm" type="button" :disabled="!current?.share_url" @click="openKiosk">Open kiosk</button>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading && !current" label="Loading display…" />
    <div v-else class="rb-display-studio">
        <aside class="rb-display-list">
            <p class="rb-muted" style="margin:0 0 0.5rem">Screens</p>
            <p v-if="!rows.length" class="rb-empty">None yet. Ask Easy mode to put something on the screen.</p>
            <RouterLink
                v-for="row in rows"
                :key="row.id"
                class="rb-display-item"
                :class="{ on: String(row.id) === String(selectedId) }"
                :to="`/displays/${row.id}`"
            >
                <strong>{{ row.name }}</strong>
                <span class="rb-muted">{{ row.empty ? 'Empty' : row.preview }}</span>
                <small class="rb-muted">{{ relativeTime(row.updated_at) }}</small>
            </RouterLink>
        </aside>
        <section class="rb-display-stage">
            <div v-if="current && settings" class="rb-card">
                <h2>{{ current.name }}</h2>
                <p class="rb-muted">This is the settings view. The live picture stays off until you open the screen.</p>
                <p><strong>Kiosk link</strong><br><span class="rb-muted">{{ current.share_url || 'No link yet' }}</span></p>
                <p class="rb-muted">Sound is {{ displayStore.muted ? 'muted' : 'on' }}. {{ current.empty ? 'The screen is empty.' : 'The screen has content.' }}</p>
                <RouterLink class="rb-btn sm" :to="`/displays/${current.id}`">Show the live screen</RouterLink>
            </div>
            <template v-else>
            <div v-if="current" class="rb-display-stage-head">
                <strong>{{ current.name }}</strong>
                <span class="rb-muted">
                    <span v-if="stale" class="rb-pill warn">Stale</span>
                    {{ current.empty ? 'Waiting for content' : 'Updated' }} {{ relativeTime(current.updated_at) }}
                </span>
            </div>
            <DisplayFrame
                v-if="current"
                :html="current.html_document"
                :title="current.name"
            />
            <p v-else class="rb-empty">{{ rows.length ? 'Pick a screen.' : 'Ask Easy mode: “Show a scoreboard” or “Make a checklist for tonight.”' }}</p>
            </template>
        </section>
    </div>
</template>
