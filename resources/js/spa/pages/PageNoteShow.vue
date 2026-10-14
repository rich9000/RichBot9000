<script setup>
import { onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { PAGE_NOTE_TYPES, pageNoteTypeClass, pageNoteTypeLabel, relativeTime } from '../format';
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
const showBody = ref(false);
const showType = ref(false);

const titleForm = reactive({ title: '' });
const bodyForm = reactive({ body: '' });
const typeForm = reactive({ type: 'note', status: 'open' });

async function load() {
    const data = await api.get(`/page-notes/${route.params.id}`);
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
function openBody() {
    bodyForm.body = row.value?.body || '';
    showBody.value = true;
}
function openType() {
    typeForm.type = row.value?.type || 'note';
    typeForm.status = row.value?.status || 'open';
    showType.value = true;
}

async function saveTitle() {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/page-notes/${row.value.id}`, { title: titleForm.title });
        await load();
        showTitle.value = false;
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        saving.value = false;
    }
}

async function saveBody() {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/page-notes/${row.value.id}`, { body: bodyForm.body });
        await load();
        showBody.value = false;
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        saving.value = false;
    }
}

async function saveType() {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/page-notes/${row.value.id}`, { type: typeForm.type, status: typeForm.status });
        await load();
        showType.value = false;
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        saving.value = false;
    }
}

async function setStatus(next) {
    try {
        await api.put(`/page-notes/${row.value.id}`, { status: next });
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/page-notes">Page notes</RouterLink>
            <h1>{{ row?.title || 'Page note' }}</h1>
            <p class="rb-muted">Visible to everyone on this workspace.</p>
        </div>
        <div class="rb-row-actions">
            <button v-if="row?.status !== 'done'" class="rb-btn" type="button" @click="setStatus('done')">Mark done</button>
            <button v-else class="rb-btn ghost" type="button" @click="setStatus('open')">Reopen</button>
        </div>
    </div>
    <p v-if="error && !showTitle && !showBody && !showType" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading note…" />
    <template v-if="row && !loading">
        <div class="rb-stats">
            <button class="rb-stat" type="button" @click="openTitle">
                <span class="rb-muted">Title</span>
                <strong class="rb-stat-name">{{ row.title }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openType">
                <span class="rb-muted">Type</span>
                <strong><span class="rb-pill" :class="pageNoteTypeClass(row.type)">{{ pageNoteTypeLabel(row.type) }}</span></strong>
            </button>
            <button class="rb-stat" type="button" @click="openType">
                <span class="rb-muted">Status</span>
                <strong>{{ row.status }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openBody">
                <span class="rb-muted">Details</span>
                <strong class="rb-stat-name">{{ row.body ? 'Edit' : 'Not set' }}</strong>
            </button>
            <div class="rb-stat">
                <span class="rb-muted">Page</span>
                <strong class="rb-stat-name">
                    <RouterLink v-if="row.page_path" :to="row.page_path">{{ row.page_path }}</RouterLink>
                    <span v-else>—</span>
                </strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">From</span>
                <strong class="rb-stat-name">{{ row.user?.name || row.user?.email || '—' }}</strong>
            </div>
            <div class="rb-stat">
                <span class="rb-muted">When</span>
                <strong>{{ relativeTime(row.created_at) }}</strong>
            </div>
        </div>
        <section v-if="row.body" class="rb-card">
            <h2>Details</h2>
            <p style="white-space:pre-wrap">{{ row.body }}</p>
        </section>
    </template>
    <FormModal v-if="showTitle" title="Title" @close="showTitle = false">
        <form class="rb-form-compact" @submit.prevent="saveTitle">
            <input v-model="titleForm.title" class="rb-input" required autofocus>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
    <FormModal v-if="showBody" title="Details" @close="showBody = false">
        <form class="rb-form-compact" @submit.prevent="saveBody">
            <textarea v-model="bodyForm.body" class="rb-textarea" rows="8"></textarea>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
    <FormModal v-if="showType" title="Type and status" @close="showType = false">
        <form class="rb-form-compact" @submit.prevent="saveType">
            <select v-model="typeForm.type" class="rb-select">
                <option v-for="item in PAGE_NOTE_TYPES" :key="item.value" :value="item.value">{{ item.label }}</option>
            </select>
            <select v-model="typeForm.status" class="rb-select">
                <option value="open">Open</option>
                <option value="done">Done</option>
                <option value="dismissed">Dismissed</option>
            </select>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
</template>
