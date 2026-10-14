<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { api } from '../api/client';
import { PAGE_NOTE_TYPES } from '../format';
import FormModal from './FormModal.vue';

const emit = defineEmits(['open']);

const route = useRoute();
const notes = ref([]);
const loading = ref(true);
const addOpen = ref(false);
const saving = ref(false);
const error = ref('');
const form = reactive({
    type: 'note',
    title: '',
    body: '',
});

const count = computed(() => notes.value.length);
const countLabel = computed(() => `${count.value} ${count.value === 1 ? 'note' : 'notes'}`);

async function loadPageNotes() {
    try {
        const params = new URLSearchParams({
            status: 'open',
            page_path: route.path,
        });
        const data = await api.get('/page-notes?' + params.toString());
        notes.value = Array.isArray(data) ? data : [];
    } catch (e) {
        notes.value = [];
    } finally {
        loading.value = false;
    }
}

function startAdd() {
    error.value = '';
    form.type = 'note';
    form.title = '';
    form.body = '';
    addOpen.value = true;
    emit('open');
}

async function submit() {
    error.value = '';
    saving.value = true;
    try {
        await api.post('/page-notes', {
            type: form.type,
            title: form.title,
            body: form.body,
            page_path: route.path,
            page_url: typeof window !== 'undefined' ? window.location.href : '',
        });
        addOpen.value = false;
        await loadPageNotes();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : e.message;
    } finally {
        saving.value = false;
    }
}

watch(() => route.path, loadPageNotes);
onMounted(loadPageNotes);
</script>

<template>
    <button
        class="linkish rb-menu-note"
        type="button"
        :title="loading ? 'Loading notes…' : 'Add a note. ' + countLabel"
        :aria-label="loading ? 'Loading notes' : 'Add a note. ' + countLabel"
        @click="startAdd"
    >
        <span class="rb-menu-note-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24"><path d="M7 3.5h7l5 5V20a1.5 1.5 0 0 1-1.5 1.5H7A1.5 1.5 0 0 1 5.5 20V5A1.5 1.5 0 0 1 7 3.5z" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M14 3.5V9h5.5" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M8.5 13h7M8.5 16.5h5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
        </span>
        <span class="rb-badge">{{ loading ? '…' : count }}</span>
    </button>
    <FormModal v-if="addOpen" title="Add page note" @close="addOpen = false">
        <p class="rb-muted">Leave a feature request, bug, to-do, design idea, or note for this page. Everyone on this workspace can see it.</p>
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="submit">
            <label>Type</label>
            <select v-model="form.type" class="rb-select">
                <option v-for="row in PAGE_NOTE_TYPES" :key="row.value" :value="row.value">{{ row.label }}</option>
            </select>
            <label>Title</label>
            <input v-model="form.title" class="rb-input" placeholder="What needs to happen?" required autofocus>
            <label>Details</label>
            <textarea v-model="form.body" class="rb-textarea" placeholder="Context, expected behavior, or why this matters"></textarea>
            <p class="rb-muted" style="margin:0 0 0.75rem">Page: {{ route.path }}</p>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save note' }}</button>
        </form>
    </FormModal>
</template>
