<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useRoute } from 'vue-router';
import { extensionFor, recorderOptions, stopRecorder } from '../meetingRecorder';
import LoadingState from '../components/LoadingState.vue';
import { renderMarkdown } from '../format';

const route = useRoute();
const loading = ref(true);
const error = ref('');
const meeting = ref(null);
const recording = ref(false);
const recordingId = ref(null);
let poll = null;
let mediaRecorder = null;
let seq = 0;

const waiting = computed(() => {
    const status = meeting.value?.status;
    return status === 'scheduled' || status === 'draft';
});
const currentItem = computed(() => {
    const items = meeting.value?.agenda || [];
    return items.find((row) => row.id === meeting.value?.current_agenda_item_id) || items[0] || null;
});
const currentSlide = computed(() => {
    const slide = meeting.value?.current_slide;
    if (slide && currentItem.value && slide.agenda_item_id === currentItem.value.id) {
        return slide;
    }
    return (currentItem.value?.slides || [])[0] || null;
});

async function load() {
    const response = await fetch(`/api/meetings/join/${route.params.token}`, { headers: { Accept: 'application/json' } });
    const data = await response.json();
    if (!response.ok) {
        throw new Error(data.message || 'This meeting link is not available.');
    }
    meeting.value = data;
    if (data.recording_id) {
        recordingId.value = data.recording_id;
    }
}

async function beat() {
    await fetch(`/api/meetings/join/${route.params.token}/heartbeat`, {
        method: 'POST',
        headers: { Accept: 'application/json' },
    });
}

onMounted(async () => {
    try {
        await load();
        await beat();
        poll = setInterval(async () => {
            try {
                await beat();
                await load();
            } catch (e) {
                error.value = e.message;
            }
        }, 1500);
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
});

onUnmounted(() => {
    if (poll) {
        clearInterval(poll);
    }
    stopRecord();
});

async function startRecord() {
    error.value = '';
    try {
        const response = await fetch(`/api/meetings/join/${route.params.token}/recordings`, {
            method: 'POST',
            headers: { Accept: 'application/json' },
        });
        const data = await response.json();
        if (!response.ok) {
            throw new Error(data.message || 'Could not start recording.');
        }
        recordingId.value = data.id;
        const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        seq = 0;
        const options = recorderOptions();
        const ext = extensionFor(options);
        mediaRecorder = new MediaRecorder(stream, options);
        mediaRecorder.ondataavailable = async (event) => {
            if (!event.data || event.data.size < 1 || !recordingId.value) {
                return;
            }
            const thisSeq = seq;
            seq += 1;
            const body = new FormData();
            body.append('chunk', event.data, `chunk-${thisSeq}.${ext}`);
            body.append('seq', String(thisSeq));
            await fetch(`/api/meetings/join/${route.params.token}/recordings/${recordingId.value}/chunks`, {
                method: 'POST',
                body,
            });
        };
        mediaRecorder.start(4000);
        recording.value = true;
    } catch (e) {
        error.value = e.message;
    }
}

async function stopRecord() {
    await stopRecorder(mediaRecorder);
    mediaRecorder = null;
    recording.value = false;
}
</script>

<template>
    <div>
        <LoadingState v-if="loading" label="Opening meeting…" />
        <p v-if="error" class="rb-error">{{ error }}</p>
        <template v-if="meeting && !loading">
            <div class="rb-header">
                <div>
                    <h1>{{ meeting.title }}</h1>
                    <p class="rb-muted">{{ meeting.member?.name }} · {{ meeting.status }}</p>
                </div>
                <button
                    v-if="meeting.status === 'live'"
                    class="rb-btn"
                    type="button"
                    @click="recording ? stopRecord() : startRecord()"
                >{{ recording ? 'Stop recording' : 'Record' }}</button>
            </div>
            <div v-if="waiting" class="rb-card">
                <p>Waiting for {{ meeting.presenter?.name || 'the presenter' }}.</p>
            </div>
            <div v-else-if="meeting.status === 'ended' || meeting.status === 'cancelled'" class="rb-card">
                <p>{{ meeting.status === 'cancelled' ? 'This meeting was cancelled.' : 'This meeting has ended. A takeaway will be emailed to participants.' }}</p>
            </div>
            <template v-else>
                <div class="rb-grid">
                    <div class="rb-card">
                        <h2>{{ currentItem?.title || 'Agenda' }}</h2>
                        <p v-if="currentItem?.notes" class="rb-muted">{{ currentItem.notes }}</p>
                        <div v-if="currentItem?.project" class="rb-muted">Project: {{ currentItem.project.name }}</div>
                        <div v-if="currentItem?.task" class="rb-muted">Task: {{ currentItem.task.title }} ({{ currentItem.task.status }}){{ (currentItem.task.assignees || []).length ? ' · ' + currentItem.task.assignees.join(', ') : '' }}</div>
                        <div v-if="currentSlide" style="margin-top:1rem">
                            <h3>{{ currentSlide.title }}</h3>
                            <img v-if="currentSlide.kind === 'image' && currentSlide.image_url" :src="currentSlide.image_url" alt="" style="max-width:100%">
                            <div v-else class="rb-md" v-html="renderMarkdown(currentSlide.body || '')"></div>
                        </div>
                        <p v-if="meeting.live_caption" class="rb-muted" style="margin-top:1rem">{{ meeting.live_caption }}</p>
                    </div>
                    <div class="rb-card">
                        <h2>Agenda</h2>
                        <ol>
                            <li
                                v-for="item in meeting.agenda"
                                :key="item.id"
                                :class="{ on: item.id === meeting.current_agenda_item_id }"
                            >
                                {{ item.title }}
                            </li>
                        </ol>
                        <p v-if="!(meeting.agenda || []).length" class="rb-empty">No agenda yet.</p>
                    </div>
                </div>
            </template>
        </template>
    </div>
</template>
