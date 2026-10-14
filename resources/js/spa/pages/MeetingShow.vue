<script setup>
import { computed, onMounted, onUnmounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { asList, relativeTime, renderMarkdown } from '../format';
import { extensionFor, recorderOptions, stopRecorder } from '../meetingRecorder';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { useEasyModeStore } from '../stores/easyMode';

const route = useRoute();
const router = useRouter();
const easy = useEasyModeStore();
const row = ref(null);
const error = ref('');
const loading = ref(true);
const tab = ref('agenda');
const presets = ref([]);
const assistants = ref([]);
const projects = ref([]);
const contacts = ref([]);
const copied = ref('');
const showMember = ref(false);
const showAgenda = ref(false);
const showSlide = ref(false);
const slideItemId = ref(null);
const recording = ref(false);
let mediaRecorder = null;
let seq = 0;
let recordingId = null;
let poll = null;

const memberForm = reactive({ name: '', email: '', contact_id: '' });
const agendaForm = reactive({ title: '', notes: '', project_id: '', task_id: '' });
const slideForm = reactive({ kind: 'markdown', title: '', body: '', image: null });
const actionForm = reactive({ title: '', assignee_name: '', assignee_email: '', due_on: '' });
const takeawayForm = reactive({
    takeaway_preset: 'standup',
    takeaway_prompt: '',
    minutes: '',
    after_assistant_id: '',
    after_prompt: '',
    after_playbook_id: '',
});
const playbooks = ref([]);
const canManage = computed(() => Boolean(row.value?.can_manage));
const canPresent = computed(() => Boolean(row.value?.can_present));
const projectTasks = ref([]);

const agenda = computed(() => row.value?.agenda || []);
const currentItem = computed(() => agenda.value.find((item) => item.id === row.value?.current_agenda_item_id) || agenda.value[0] || null);
const slides = computed(() => currentItem.value?.slides || []);
const currentSlide = computed(() => {
    if (row.value?.current_slide) {
        return row.value.current_slide;
    }
    return slides.value.find((s) => s.id === row.value?.current_slide_id) || slides.value[0] || null;
});

async function load(refresh = false) {
    const data = await api.get(`/meetings/${route.params.id}`);
    row.value = data;
    easy.setTitle(data.title || '');
    if (!refresh || tab.value !== 'takeaway') {
        takeawayForm.takeaway_preset = data.takeaway_preset || 'standup';
        takeawayForm.takeaway_prompt = data.takeaway_prompt || '';
        takeawayForm.minutes = data.minutes || '';
        takeawayForm.after_assistant_id = data.after_assistant?.id ? String(data.after_assistant.id) : '';
        takeawayForm.after_prompt = data.after_prompt || '';
        takeawayForm.after_playbook_id = data.after_playbook?.id ? String(data.after_playbook.id) : '';
    }
}

onMounted(async () => {
    try {
        const [presetRows, mine, projectRows, contactRows, books] = await Promise.all([
            api.get('/meeting-takeaway-presets').catch(() => []),
            api.get('/me/assistants').catch(() => ({ assistants: [] })),
            api.get('/projects').catch(() => []),
            api.get('/contacts?mine=1').catch(() => []),
            api.get('/admin/playbooks').catch(() => ({ playbooks: [] })),
        ]);
        presets.value = Array.isArray(presetRows) ? presetRows : [];
        playbooks.value = books.playbooks || [];
        assistants.value = mine.assistants || (Array.isArray(mine) ? mine : []);
        projects.value = Array.isArray(projectRows) ? projectRows : [];
        contacts.value = asList(contactRows).filter((row) => row.email);
        await load();
        poll = setInterval(() => {
            if (row.value?.status === 'live') {
                load(true).catch(() => {});
            }
        }, 2500);
    } catch (e) {
        error.value = e.data?.message || e.message;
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

watch(() => easy.revision, () => {
    if (route.params.id) {
        load().catch((e) => { error.value = e.data?.message || e.message; });
    }
});

watch(() => agendaForm.project_id, async (id) => {
    agendaForm.task_id = '';
    projectTasks.value = [];
    if (!id) {
        return;
    }
    try {
        const project = await api.get(`/projects/${id}`);
        projectTasks.value = project.tasks || [];
    } catch (e) {
        projectTasks.value = [];
    }
});

async function start() {
    error.value = '';
    try {
        await api.post(`/meetings/${row.value.id}/start`);
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function endMeeting() {
    if (!confirm('End this meeting and process the takeaway?')) {
        return;
    }
    await stopRecord();
    try {
        await api.post(`/meetings/${row.value.id}/end`);
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

function allSlides() {
    return agenda.value.flatMap((item) => (item.slides || []).map((slide) => ({ item, slide })));
}

async function setCursor(agendaItemId, slideId) {
    try {
        await api.post(`/meetings/${row.value.id}/cursor`, {
            agenda_item_id: agendaItemId ?? null,
            slide_id: slideId ?? null,
        });
        await load(true);
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function nextSlide() {
    const list = allSlides();
    const idx = list.findIndex((row) => row.slide.id === currentSlide.value?.id);
    const next = list[idx + 1];
    if (next) {
        await setCursor(next.item.id, next.slide.id);
    }
}

async function prevSlide() {
    const list = allSlides();
    const idx = list.findIndex((row) => row.slide.id === currentSlide.value?.id);
    const prev = idx > 0 ? list[idx - 1] : null;
    if (prev) {
        await setCursor(prev.item.id, prev.slide.id);
    }
}

async function nextItem() {
    const idx = agenda.value.findIndex((item) => item.id === currentItem.value?.id);
    const next = agenda.value[idx + 1];
    if (next) {
        const slide = (next.slides || [])[0];
        await setCursor(next.id, slide?.id || null);
    }
}

async function prevItem() {
    const idx = agenda.value.findIndex((item) => item.id === currentItem.value?.id);
    const prev = idx > 0 ? agenda.value[idx - 1] : null;
    if (prev) {
        const slide = (prev.slides || [])[0];
        await setCursor(prev.id, slide?.id || null);
    }
}

function pickContact() {
    const contact = contacts.value.find((row) => String(row.id) === String(memberForm.contact_id));
    if (!contact) {
        return;
    }
    memberForm.name = contact.name || memberForm.name;
    memberForm.email = contact.email || memberForm.email;
}

async function moveAgenda(item, dir) {
    const list = agenda.value;
    const idx = list.findIndex((row) => item.id === row.id);
    const swap = list[idx + dir];
    if (!swap) {
        return;
    }
    try {
        await api.put(`/meetings/${row.value.id}/agenda/${item.id}`, { order: swap.order });
        await api.put(`/meetings/${row.value.id}/agenda/${swap.id}`, { order: item.order });
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function addAction() {
    error.value = '';
    try {
        await api.post(`/meetings/${row.value.id}/action-items`, { ...actionForm });
        actionForm.title = '';
        actionForm.assignee_name = '';
        actionForm.assignee_email = '';
        actionForm.due_on = '';
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function removeAction(item) {
    if (!confirm('Delete this action item?')) {
        return;
    }
    await mutate(() => api.del(`/meetings/${row.value.id}/action-items/${item.id}`));
}

async function addMember() {
    error.value = '';
    try {
        await api.post(`/meetings/${row.value.id}/members`, {
            name: memberForm.name,
            email: memberForm.email,
            contact_id: memberForm.contact_id ? Number(memberForm.contact_id) : null,
            invite: true,
        });
        memberForm.name = '';
        memberForm.email = '';
        memberForm.contact_id = '';
        showMember.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function invite(member) {
    try {
        await api.post(`/meetings/${row.value.id}/members/${member.id}/invite`);
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function addAgenda() {
    error.value = '';
    try {
        await api.post(`/meetings/${row.value.id}/agenda`, {
            title: agendaForm.title,
            notes: agendaForm.notes,
            project_id: agendaForm.project_id ? Number(agendaForm.project_id) : null,
            task_id: agendaForm.task_id ? Number(agendaForm.task_id) : null,
        });
        agendaForm.title = '';
        agendaForm.notes = '';
        agendaForm.project_id = '';
        agendaForm.task_id = '';
        showAgenda.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

function openSlide(itemId) {
    slideItemId.value = itemId;
    slideForm.kind = 'markdown';
    slideForm.title = '';
    slideForm.body = '';
    slideForm.image = null;
    showSlide.value = true;
}

async function addSlide() {
    error.value = '';
    try {
        const body = new FormData();
        body.append('kind', slideForm.kind);
        body.append('title', slideForm.title);
        body.append('body', slideForm.body);
        if (slideForm.image) {
            body.append('image', slideForm.image);
            body.append('kind', 'image');
        }
        await api.post(`/meetings/${row.value.id}/agenda/${slideItemId.value}/slides`, body);
        showSlide.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

function onSlideFile(event) {
    slideForm.image = event.target.files?.[0] || null;
}

async function saveTakeaway() {
    error.value = '';
    try {
        await api.put(`/meetings/${row.value.id}`, {
            takeaway_preset: takeawayForm.takeaway_preset,
            takeaway_prompt: takeawayForm.takeaway_prompt,
            minutes: takeawayForm.minutes,
            after_assistant_id: takeawayForm.after_assistant_id ? Number(takeawayForm.after_assistant_id) : null,
            after_prompt: takeawayForm.after_prompt || null,
            after_playbook_id: takeawayForm.after_assistant_id && takeawayForm.after_playbook_id ? Number(takeawayForm.after_playbook_id) : null,
        });
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function startRecord() {
    try {
        const created = await api.post(`/meetings/${row.value.id}/recordings`, { kind: 'presenter_audio' });
        recordingId = created.id;
        const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        seq = 0;
        const options = recorderOptions();
        const ext = extensionFor(options);
        mediaRecorder = new MediaRecorder(stream, options);
        mediaRecorder.ondataavailable = async (event) => {
            if (!event.data || event.data.size < 1 || !recordingId) {
                return;
            }
            const thisSeq = seq;
            seq += 1;
            const body = new FormData();
            body.append('chunk', event.data, `chunk-${thisSeq}.${ext}`);
            body.append('seq', String(thisSeq));
            try {
                await api.post(`/meetings/${row.value.id}/recordings/${recordingId}/chunks`, body);
            } catch (e) {
                error.value = e.data?.message || e.message;
            }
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

async function copyLink(url) {
    try {
        await navigator.clipboard.writeText(url);
        copied.value = url;
        setTimeout(() => { copied.value = ''; }, 2000);
    } catch (e) {
        error.value = 'Could not copy the link.';
    }
}

async function mutate(action) {
    try {
        await action();
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function removeMember(member) {
    if (!confirm('Remove this person?')) {
        return;
    }
    await mutate(() => api.del(`/meetings/${row.value.id}/members/${member.id}`));
}

async function removeAgenda(item) {
    if (!confirm('Delete this agenda item?')) {
        return;
    }
    await mutate(() => api.del(`/meetings/${row.value.id}/agenda/${item.id}`));
}

async function removeSlide(item, slide) {
    await mutate(() => api.del(`/meetings/${row.value.id}/agenda/${item.id}/slides/${slide.id}`));
}

async function toggleAction(item) {
    await mutate(() => api.put(`/meetings/${row.value.id}/action-items/${item.id}`, {
        status: item.status === 'done' ? 'open' : 'done',
    }));
}

async function runTakeaway(email = false) {
    error.value = '';
    try {
        await api.post(`/meetings/${row.value.id}/process`, { email });
        await load();
        tab.value = 'takeaway';
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function uploadAudio(event) {
    const file = event.target.files?.[0];
    if (!file) {
        return;
    }
    const body = new FormData();
    body.append('audio', file);
    body.append('kind', 'upload');
    try {
        await api.post(`/meetings/${row.value.id}/recordings`, body);
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
    event.target.value = '';
}

async function removeRow() {
    if (!confirm('Delete this meeting?')) {
        return;
    }
    try {
        await api.del(`/meetings/${row.value.id}`);
        router.push('/meetings');
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/meetings">Meetings</RouterLink>
            <h1>{{ row?.title || 'Meeting' }}</h1>
            <p class="rb-muted">{{ row?.status }} · {{ row?.status === 'live' ? 'now' : relativeTime(row?.starts_at) }} · {{ row?.duration_minutes }} min</p>
        </div>
        <div class="rb-row-actions">
            <button v-if="canManage && row?.guest_url" class="rb-btn sm ghost" type="button" @click="copyLink(row.guest_url)">{{ copied === row.guest_url ? 'Copied' : 'Copy guest view' }}</button>
            <button v-if="canPresent && row?.status !== 'live' && row?.status !== 'ended'" class="rb-btn" type="button" @click="start">Start presenting</button>
            <button v-if="canPresent && row?.status === 'live'" class="rb-btn" type="button" @click="endMeeting">End meeting</button>
            <button v-if="canManage" class="rb-btn danger" type="button" :disabled="!row" @click="removeRow">Delete</button>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading meeting…" />
    <template v-if="row && !loading">
        <div v-if="row.status === 'live'" class="rb-card">
            <div v-if="canPresent" class="rb-row-actions">
                <button class="rb-btn sm" type="button" @click="prevItem">Prev agenda</button>
                <button class="rb-btn sm" type="button" @click="prevSlide">Back</button>
                <button class="rb-btn sm" type="button" @click="nextSlide">Next slide</button>
                <button class="rb-btn sm" type="button" @click="nextItem">Next agenda</button>
                <button class="rb-btn sm" type="button" @click="recording ? stopRecord() : startRecord()">{{ recording ? 'Stop recording' : 'Record' }}</button>
            </div>
            <h2>{{ currentItem?.title }}</h2>
            <div v-if="currentSlide">
                <img v-if="currentSlide.kind === 'image' && currentSlide.image_url" :src="currentSlide.image_url" alt="" style="max-width:100%">
                <div v-else class="rb-md" v-html="renderMarkdown(currentSlide.body || '')"></div>
            </div>
        </div>
        <div class="rb-tabs">
            <button class="rb-tab" :class="{ on: tab === 'agenda' }" type="button" @click="tab = 'agenda'">Agenda</button>
            <button class="rb-tab" :class="{ on: tab === 'people' }" type="button" @click="tab = 'people'">People</button>
            <button class="rb-tab" :class="{ on: tab === 'takeaway' }" type="button" @click="tab = 'takeaway'">Takeaway</button>
            <button class="rb-tab" :class="{ on: tab === 'recordings' }" type="button" @click="tab = 'recordings'">Recordings</button>
        </div>
        <div v-if="tab === 'agenda'" class="rb-card" style="border-top-left-radius:0">
            <div class="rb-card-head">
                <h2>Agenda</h2>
                <button v-if="canManage" class="rb-btn sm" type="button" @click="showAgenda = true">Add item</button>
            </div>
            <div v-for="item in agenda" :key="item.id" class="rb-page-note-item-head" style="margin-bottom:1rem">
                <strong>{{ item.title }}</strong>
                <p v-if="item.notes" class="rb-muted">{{ item.notes }}</p>
                <p v-if="item.project" class="rb-muted">Project: {{ item.project.name }}</p>
                <p v-if="item.task" class="rb-muted">Task: {{ item.task.title }} ({{ item.task.status }}){{ (item.task.assignees || []).length ? ' · ' + item.task.assignees.join(', ') : '' }}</p>
                <div class="rb-row-actions">
                    <button v-if="canManage" class="rb-btn sm ghost" type="button" @click="moveAgenda(item, -1)">Up</button>
                    <button v-if="canManage" class="rb-btn sm ghost" type="button" @click="moveAgenda(item, 1)">Down</button>
                    <button v-if="canManage" class="rb-btn sm ghost" type="button" @click="openSlide(item.id)">Add slide</button>
                    <button v-if="canPresent && row.status === 'live'" class="rb-btn sm" type="button" @click="setCursor(item.id, item.slides?.[0]?.id ?? null)">Go here</button>
                    <button v-if="canManage" class="rb-btn sm ghost" type="button" @click="removeAgenda(item)">Delete</button>
                </div>
                <ul>
                    <li v-for="slide in item.slides" :key="slide.id" class="rb-slide-row">
                        <span>{{ slide.title || slide.kind }}</span>
                        <button v-if="canManage" class="rb-btn sm ghost" type="button" @click="removeSlide(item, slide)">Remove</button>
                    </li>
                </ul>
            </div>
            <p v-if="!agenda.length" class="rb-empty">No agenda items yet.</p>
        </div>
        <div v-if="tab === 'people'" class="rb-card" style="border-top-left-radius:0">
            <div class="rb-card-head">
                <h2>People</h2>
                <button v-if="canManage" class="rb-btn sm" type="button" @click="showMember = true">Invite</button>
            </div>
            <table class="rb-table">
                <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Seen</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="member in row.members" :key="member.id">
                        <td>{{ member.name }}</td>
                        <td>{{ member.email }}</td>
                        <td>{{ member.role }}</td>
                        <td>{{ member.last_seen_at ? relativeTime(member.last_seen_at) : (member.joined_at ? relativeTime(member.joined_at) : '—') }}</td>
                        <td class="rb-row-actions">
                            <button v-if="member.invite_url" class="rb-btn sm ghost" type="button" @click="copyLink(member.invite_url)">{{ copied === member.invite_url ? 'Copied' : 'Copy link' }}</button>
                            <button v-if="canManage" class="rb-btn sm ghost" type="button" @click="invite(member)">Resend</button>
                            <button v-if="canManage && member.role !== 'presenter'" class="rb-btn sm ghost" type="button" @click="removeMember(member)">Remove</button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div v-if="tab === 'takeaway'" class="rb-card" style="border-top-left-radius:0">
            <h2>Takeaway</h2>
            <p class="rb-muted">One Meeting Takeaway assistant. Pick an angle, then add extra instructions if you need them.</p>
            <p v-if="row.takeaway_assistant" class="rb-muted">Takeaway assistant: {{ row.takeaway_assistant.name }}</p>
            <form v-if="canManage" @submit.prevent="saveTakeaway">
                <select v-model="takeawayForm.takeaway_preset" class="rb-input">
                    <option v-for="preset in presets" :key="preset.id" :value="preset.id">{{ preset.label }}</option>
                </select>
                <textarea v-model="takeawayForm.takeaway_prompt" class="rb-textarea" placeholder="Extra prompt"></textarea>
                <textarea v-model="takeawayForm.minutes" class="rb-textarea" placeholder="Minutes"></textarea>
                <select v-model="takeawayForm.after_assistant_id" class="rb-input">
                    <option value="">No extra after-assistant</option>
                    <option v-for="assistant in assistants" :key="assistant.id" :value="String(assistant.id)">{{ assistant.name }}</option>
                </select>
                <textarea v-if="takeawayForm.after_assistant_id" v-model="takeawayForm.after_prompt" class="rb-textarea" placeholder="Instructions for the extra assistant"></textarea>
                <select v-if="takeawayForm.after_assistant_id" v-model="takeawayForm.after_playbook_id" class="rb-input">
                    <option value="">No playbook — one follow-up turn</option>
                    <option v-for="book in playbooks" :key="book.id" :value="String(book.id)">{{ book.name }}</option>
                </select>
                <div class="rb-row-actions">
                    <button class="rb-btn" type="submit">Save</button>
                    <button v-if="row.status === 'ended'" class="rb-btn ghost" type="button" @click="runTakeaway(false)">Re-run takeaway</button>
                    <button v-if="row.status === 'ended'" class="rb-btn ghost" type="button" @click="runTakeaway(true)">Re-run and email</button>
                </div>
            </form>
            <p v-else class="rb-muted" style="white-space:pre-wrap">{{ row.minutes || 'Minutes appear after the meeting is processed.' }}</p>
            <p v-if="row.takeaway_conversation_id" class="rb-muted">
                <RouterLink :to="{ path: '/chat', query: { conversation: row.takeaway_conversation_id } }">Open takeaway chat</RouterLink>
                <span v-if="row.takeaway_run_at"> · ran {{ relativeTime(row.takeaway_run_at) }}</span>
            </p>
            <p v-if="row.after_conversation_id" class="rb-muted">
                <RouterLink :to="{ path: '/chat', query: { conversation: row.after_conversation_id } }">Open after-assistant chat</RouterLink>
            </p>
            <div v-if="row.report_body" class="rb-page-note-item-head" style="margin-top:1rem;white-space:pre-wrap">{{ row.report_body }}</div>
            <h3>Action items</h3>
            <table class="rb-table">
                <thead><tr><th>Item</th><th>Owner</th><th>Due</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="item in row.action_items" :key="item.id">
                        <td>{{ item.title }}</td>
                        <td>{{ item.assignee_name || '—' }}</td>
                        <td>{{ item.due_on || '—' }}</td>
                        <td>
                            <button v-if="canManage" class="rb-btn sm ghost" type="button" @click="toggleAction(item)">{{ item.status === 'done' ? 'Reopen' : 'Done' }}</button>
                            <button v-if="canManage" class="rb-btn sm ghost" type="button" @click="removeAction(item)">Delete</button>
                            <span v-else>{{ item.status }}</span>
                        </td>
                    </tr>
                </tbody>
            </table>
            <form v-if="canManage" class="rb-row-actions" style="margin-top:0.75rem;flex-wrap:wrap" @submit.prevent="addAction">
                <input v-model="actionForm.title" class="rb-input" placeholder="Action item" required>
                <input v-model="actionForm.assignee_name" class="rb-input" placeholder="Owner">
                <input v-model="actionForm.due_on" class="rb-input" type="date">
                <button class="rb-btn sm" type="submit">Add</button>
            </form>
            <p v-if="!(row.action_items || []).length" class="rb-empty">No action items yet. They appear after the meeting is processed.</p>
            <p v-if="row.takeaway_error" class="rb-error">{{ row.takeaway_error }}</p>
            <p v-if="row.after_error" class="rb-error">{{ row.after_error }}</p>
        </div>
        <div v-if="tab === 'recordings'" class="rb-card" style="border-top-left-radius:0">
            <div class="rb-card-head">
                <h2>Recordings</h2>
                <label v-if="canManage" class="rb-btn sm">
                    Upload audio
                    <input type="file" accept="audio/*" hidden @change="uploadAudio">
                </label>
            </div>
            <table class="rb-table">
                <thead><tr><th>Who</th><th>Kind</th><th>Status</th><th>Transcript</th></tr></thead>
                <tbody>
                    <tr v-for="rec in row.recordings" :key="rec.id">
                        <td>{{ rec.recorder || rec.user_id }}</td>
                        <td>{{ rec.kind }}</td>
                        <td>{{ rec.status }}</td>
                        <td class="rb-muted">{{ (rec.transcription || rec.live_transcript || '').slice(0, 140) || '—' }}</td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!(row.recordings || []).length" class="rb-empty">No recordings yet.</p>
        </div>
    </template>
    <FormModal v-if="showMember" title="Invite someone" @close="showMember = false">
        <form @submit.prevent="addMember">
            <select v-model="memberForm.contact_id" class="rb-input" @change="pickContact">
                <option value="">Pick a contact (optional)</option>
                <option v-for="contact in contacts" :key="contact.id" :value="String(contact.id)">{{ contact.name }} · {{ contact.email }}</option>
            </select>
            <input v-model="memberForm.name" class="rb-input" placeholder="Name">
            <input v-model="memberForm.email" class="rb-input" type="email" placeholder="Email" required>
            <button class="rb-btn" type="submit">Send invite</button>
        </form>
    </FormModal>
    <FormModal v-if="showAgenda" title="Agenda item" @close="showAgenda = false">
        <form @submit.prevent="addAgenda">
            <input v-model="agendaForm.title" class="rb-input" placeholder="Title" required>
            <textarea v-model="agendaForm.notes" class="rb-textarea" placeholder="Notes"></textarea>
            <select v-model="agendaForm.project_id" class="rb-input">
                <option value="">No project</option>
                <option v-for="project in projects" :key="project.id" :value="String(project.id)">{{ project.name }}</option>
            </select>
            <select v-model="agendaForm.task_id" class="rb-input">
                <option value="">No task</option>
                <option v-for="task in projectTasks" :key="task.id" :value="String(task.id)">{{ task.title }}</option>
            </select>
            <button class="rb-btn" type="submit">Add item</button>
        </form>
    </FormModal>
    <FormModal v-if="showSlide" title="Slide" @close="showSlide = false">
        <form @submit.prevent="addSlide">
            <select v-model="slideForm.kind" class="rb-input">
                <option value="markdown">Markdown</option>
                <option value="image">Image</option>
            </select>
            <input v-model="slideForm.title" class="rb-input" placeholder="Title">
            <textarea v-if="slideForm.kind === 'markdown'" v-model="slideForm.body" class="rb-textarea" placeholder="Slide body"></textarea>
            <input v-else type="file" accept="image/*" class="rb-input" @change="onSlideFile">
            <button class="rb-btn" type="submit">Add slide</button>
        </form>
    </FormModal>
</template>
