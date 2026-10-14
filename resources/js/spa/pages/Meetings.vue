<script setup>
import { onMounted, reactive, ref, computed, watch } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { api } from '../api/client';
import { filterRows, relativeTime } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';
import { useEasyModeStore } from '../stores/easyMode';

const router = useRouter();
const { loading, withLoad } = usePageLoad();
const easy = useEasyModeStore();
const rows = ref([]);
const error = ref('');
const q = ref('');
const showCreate = ref(false);
const presets = ref([]);
const form = reactive({
    title: '',
    description: '',
    starts_at: '',
    duration_minutes: 60,
    takeaway_preset: 'standup',
    takeaway_prompt: '',
    invite_email: '',
});

async function load() {
    const data = await api.get('/meetings');
    rows.value = Array.isArray(data) ? data : [];
}

onMounted(async () => {
    try {
        await withLoad(async () => {
            const [list, presetRows] = await Promise.all([
                api.get('/meetings'),
                api.get('/meeting-takeaway-presets').catch(() => []),
            ]);
            rows.value = Array.isArray(list) ? list : [];
            presets.value = Array.isArray(presetRows) ? presetRows : [];
        });
    } catch (e) {
        error.value = e.message;
    }
});

watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.message; });
});

const shown = computed(() => filterRows(rows.value, q.value, ['title', 'status']));
const live = computed(() => shown.value.filter((row) => meetingBucket(row) === 'live'));
const upcoming = computed(() => shown.value.filter((row) => meetingBucket(row) === 'upcoming'));
const past = computed(() => shown.value.filter((row) => meetingBucket(row) === 'past'));

function meetingBucket(row) {
    if (row.bucket === 'live' || row.bucket === 'upcoming' || row.bucket === 'past') {
        return row.bucket;
    }
    if (row.status === 'live') {
        return 'live';
    }
    if (row.status === 'ended') {
        return 'past';
    }
    const start = Date.parse(row.starts_at);
    if (!Number.isFinite(start)) {
        return 'upcoming';
    }
    const end = start + (Number(row.duration_minutes) || 60) * 60000;
    return end < Date.now() ? 'past' : 'upcoming';
}

async function create() {
    error.value = '';
    try {
        const payload = {
            title: form.title,
            description: form.description,
            starts_at: form.starts_at,
            duration_minutes: Number(form.duration_minutes) || 60,
            takeaway_preset: form.takeaway_preset,
            takeaway_prompt: form.takeaway_prompt || null,
        };
        if (form.invite_email) {
            payload.members = [{ email: form.invite_email }];
        }
        const created = await api.post('/meetings', payload);
        showCreate.value = false;
        router.push('/meetings/' + created.id);
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : e.message;
    }
}

async function remove(id) {
    if (!confirm('Delete this meeting?')) {
        return;
    }
    try {
        await api.del(`/meetings/${id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Meetings</h1>
            <p class="rb-muted">{{ live.length }} live · {{ upcoming.length }} upcoming · {{ past.length }} past. Invite people; they do not have to log in.</p>
        </div>
        <button class="rb-btn" type="button" @click="showCreate = true">Add meeting</button>
    </div>
    <p v-if="error && !showCreate" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search meetings…">
    <FormModal v-if="showCreate" title="Add meeting" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="create">
            <input v-model="form.title" class="rb-input" placeholder="Title" required autofocus>
            <textarea v-model="form.description" class="rb-textarea" placeholder="Notes"></textarea>
            <input v-model="form.starts_at" class="rb-input" type="datetime-local" required>
            <input v-model="form.duration_minutes" class="rb-input" type="number" min="5" max="720" placeholder="Duration minutes">
            <select v-model="form.takeaway_preset" class="rb-input">
                <option v-for="row in presets" :key="row.id" :value="row.id">{{ row.label }}</option>
            </select>
            <textarea v-model="form.takeaway_prompt" class="rb-textarea" placeholder="Extra takeaway instructions (optional)"></textarea>
            <input v-model="form.invite_email" class="rb-input" type="email" placeholder="Invite email (optional)">
            <button class="rb-btn" type="submit">Add meeting</button>
        </form>
    </FormModal>
    <LoadingState v-if="loading" label="Loading meetings…" />
    <div v-if="!loading && live.length" class="rb-card">
        <h2>Live</h2>
        <table class="rb-table">
            <thead><tr><th>Title</th><th>When</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in live" :key="'l-'+row.id">
                    <td><strong><RouterLink :to="'/meetings/' + row.id">{{ row.title }}</RouterLink></strong></td>
                    <td class="rb-nowrap">Live</td>
                    <td class="rb-row-actions">
                        <RouterLink class="rb-btn sm" :to="'/meetings/' + row.id">{{ row.can_manage ? 'Present' : 'Open' }}</RouterLink>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
    <div v-if="!loading" class="rb-card">
        <h2>Upcoming</h2>
        <table class="rb-table">
            <thead><tr><th>Title</th><th>When</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in upcoming" :key="row.id">
                    <td><strong><RouterLink :to="'/meetings/' + row.id">{{ row.title }}</RouterLink></strong></td>
                    <td class="rb-nowrap">{{ relativeTime(row.starts_at) }}</td>
                    <td class="rb-row-actions">
                        <RouterLink class="rb-btn sm ghost" :to="'/meetings/' + row.id">Open</RouterLink>
                        <button v-if="row.can_manage" class="rb-btn sm danger" type="button" @click="remove(row.id)">Delete</button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!upcoming.length" class="rb-empty">{{ q ? 'No upcoming matches.' : 'Nothing upcoming.' }}</p>
    </div>
    <div v-if="!loading && past.length" class="rb-card">
        <h2>Past</h2>
        <table class="rb-table">
            <thead><tr><th>Title</th><th>When</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in past" :key="'p-'+row.id">
                    <td><strong><RouterLink :to="'/meetings/' + row.id">{{ row.title }}</RouterLink></strong></td>
                    <td class="rb-nowrap">{{ relativeTime(row.starts_at) }}</td>
                    <td class="rb-row-actions">
                        <RouterLink class="rb-btn sm ghost" :to="'/meetings/' + row.id">Takeaway</RouterLink>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
