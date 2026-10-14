<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { scheduleWhen, snippet, toDatetimeLocal } from '../format';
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
const showTitle = ref(false);
const showWhen = ref(false);
const showNotes = ref(false);

const titleForm = reactive({ title: '' });
const whenForm = reactive({ start_time: '', end_time: '', all_day: false });
const notesForm = reactive({ description: '' });

const upcoming = computed(() => {
    if (!row.value?.start_time) {
        return true;
    }
    return new Date(row.value.start_time).getTime() >= Date.now() - 60 * 60 * 1000;
});

async function load() {
    const data = await api.get(`/appointments/${route.params.id}`);
    row.value = data;
    easy.setTitle(data.title || '');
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

function openTitle() {
    titleForm.title = row.value?.title || '';
    showTitle.value = true;
}
function openWhen() {
    whenForm.start_time = toDatetimeLocal(row.value?.start_time);
    whenForm.end_time = toDatetimeLocal(row.value?.end_time);
    whenForm.all_day = Boolean(row.value?.all_day);
    showWhen.value = true;
}
function openNotes() {
    notesForm.description = row.value?.description || '';
    showNotes.value = true;
}

async function saveTitle() {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/appointments/${row.value.id}`, { title: titleForm.title });
        await load();
        showTitle.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function saveWhen() {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/appointments/${row.value.id}`, {
            start_time: whenForm.start_time,
            end_time: whenForm.end_time,
            all_day: whenForm.all_day,
        });
        await load();
        showWhen.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function saveNotes() {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/appointments/${row.value.id}`, { description: notesForm.description });
        await load();
        showNotes.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function removeRow() {
    if (!confirm('Delete this appointment?')) {
        return;
    }
    try {
        await api.del(`/appointments/${row.value.id}`);
        router.push('/appointments');
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/appointments">Appointments</RouterLink>
            <h1>{{ row?.title || 'Appointment' }}</h1>
            <p class="rb-muted">{{ row?.description || 'When this is, and any notes.' }}</p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn danger" type="button" :disabled="!row" @click="removeRow">Delete</button>
        </div>
    </div>
    <p v-if="error && !showTitle && !showWhen && !showNotes" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading appointment…" />
    <template v-if="row && !loading">
        <div class="rb-stats">
            <button class="rb-stat" type="button" @click="openTitle">
                <span class="rb-muted">Title</span>
                <strong class="rb-stat-name">{{ row.title }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openWhen">
                <span class="rb-muted">Starts</span>
                <strong class="rb-stat-name">{{ scheduleWhen(row.start_time) }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openWhen">
                <span class="rb-muted">Ends</span>
                <strong class="rb-stat-name">{{ scheduleWhen(row.end_time) }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openNotes">
                <span class="rb-muted">Notes</span>
                <strong class="rb-stat-name">{{ snippet(row.description, 40) || 'Not set' }}</strong>
            </button>
            <div class="rb-stat">
                <span class="rb-muted">When</span>
                <strong>{{ upcoming ? 'upcoming' : 'past' }}</strong>
            </div>
        </div>
    </template>
    <FormModal v-if="showTitle" title="Rename appointment" @close="showTitle = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveTitle">
            <input v-model="titleForm.title" class="rb-input" required autofocus>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
    <FormModal v-if="showWhen" title="When" @close="showWhen = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveWhen">
            <label>Start</label>
            <input v-model="whenForm.start_time" class="rb-input" type="datetime-local" required>
            <label>End</label>
            <input v-model="whenForm.end_time" class="rb-input" type="datetime-local" required>
            <label class="rb-switch"><input v-model="whenForm.all_day" type="checkbox"> All day</label>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
    <FormModal v-if="showNotes" title="Notes" @close="showNotes = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveNotes">
            <textarea v-model="notesForm.description" class="rb-textarea" rows="6" placeholder="Notes"></textarea>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
</template>
