<script setup>
import { onMounted, reactive, ref, computed, watch } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { api } from '../api/client';
import { filterRows, scheduleWhen } from '../format';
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
const form = reactive({ title: '', description: '', start_time: '', end_time: '' });

async function load() {
    const data = await api.get('/appointments?mine=1');
    rows.value = Array.isArray(data) ? data : [];
}

onMounted(async () => {
    try { await withLoad(load); } catch (e) { error.value = e.message; }
});

watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.message; });
});

const shown = computed(() => filterRows(rows.value, q.value, ['title', 'description']));
const upcoming = computed(() => shown.value.filter((row) => !row.start_time || new Date(row.start_time).getTime() >= Date.now() - 60 * 60 * 1000));
const past = computed(() => shown.value.filter((row) => row.start_time && new Date(row.start_time).getTime() < Date.now() - 60 * 60 * 1000));

async function create() {
    error.value = '';
    try {
        const created = await api.post('/appointments', form);
        form.title = '';
        form.description = '';
        form.start_time = '';
        form.end_time = '';
        showCreate.value = false;
        router.push('/appointments/' + created.id);
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : e.message;
    }
}

async function remove(id) {
    if (!confirm('Delete this appointment?')) {
        return;
    }
    try {
        await api.del(`/appointments/${id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Appointments</h1>
            <p class="rb-muted">{{ upcoming.length }} upcoming · {{ past.length }} past. Open one to change the time, or ask Easy mode.</p>
        </div>
        <button class="rb-btn" type="button" @click="showCreate = true">Add appointment</button>
    </div>
    <p v-if="error && !showCreate" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search appointments…">
    <FormModal v-if="showCreate" title="Add appointment" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="create">
            <input v-model="form.title" class="rb-input" placeholder="Title" required autofocus>
            <textarea v-model="form.description" class="rb-textarea" placeholder="Notes"></textarea>
            <input v-model="form.start_time" class="rb-input" type="datetime-local" required>
            <input v-model="form.end_time" class="rb-input" type="datetime-local" required>
            <button class="rb-btn" type="submit">Add appointment</button>
        </form>
    </FormModal>
    <LoadingState v-if="loading" label="Loading appointments…" />
    <div v-else class="rb-card">
        <h2>Upcoming</h2>
        <table class="rb-table">
            <thead><tr><th>Title</th><th>Start</th><th>End</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in upcoming" :key="row.id">
                    <td>
                        <strong><RouterLink :to="'/appointments/' + row.id">{{ row.title }}</RouterLink></strong>
                    </td>
                    <td class="rb-nowrap">{{ scheduleWhen(row.start_time) }}</td>
                    <td class="rb-nowrap">{{ scheduleWhen(row.end_time) }}</td>
                    <td class="rb-row-actions">
                        <RouterLink class="rb-btn sm ghost" :to="'/appointments/' + row.id">Open</RouterLink>
                        <button class="rb-btn sm danger" type="button" @click="remove(row.id)">Delete</button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!upcoming.length" class="rb-empty">{{ q ? 'No upcoming matches.' : 'Nothing upcoming.' }}</p>
    </div>
    <div v-if="!loading && past.length" class="rb-card">
        <h2>Past</h2>
        <table class="rb-table">
            <thead><tr><th>Title</th><th>Start</th><th>End</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in past" :key="'p-'+row.id">
                    <td>
                        <strong><RouterLink :to="'/appointments/' + row.id">{{ row.title }}</RouterLink></strong>
                    </td>
                    <td class="rb-nowrap">{{ scheduleWhen(row.start_time) }}</td>
                    <td class="rb-nowrap">{{ scheduleWhen(row.end_time) }}</td>
                    <td class="rb-row-actions">
                        <RouterLink class="rb-btn sm ghost" :to="'/appointments/' + row.id">Open</RouterLink>
                        <button class="rb-btn sm danger" type="button" @click="remove(row.id)">Delete</button>
                    </td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
