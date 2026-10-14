<script setup>
import { onMounted, reactive, ref } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import { api } from '../api/client';
import LoadingState from '../components/LoadingState.vue';
import { useEasyModeStore } from '../stores/easyMode';
import { usePageLoad } from '../usePageLoad';

const route = useRoute();
const easy = useEasyModeStore();
const { loading, withLoad } = usePageLoad();
const error = ref('');
const saved = ref('');
const saving = ref(false);
const form = reactive({ name: '', summary: '', body: '', status: 'active' });

async function load() {
    const row = await api.get('/skills/' + route.params.id);
    easy.setTitle(row.name || '');
    form.name = row.name || '';
    form.summary = row.summary || '';
    form.body = row.body || '';
    form.status = row.status || 'active';
}

onMounted(async () => {
    try { await withLoad(load); } catch (e) { error.value = e.message; }
});

async function save() {
    error.value = '';
    saved.value = '';
    saving.value = true;
    try {
        await api.put('/skills/' + route.params.id, {
            name: form.name.trim(),
            summary: form.summary.trim(),
            body: form.body,
            status: form.status,
        });
        saved.value = 'Saved.';
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/skills">Skills</RouterLink>
            <h1>{{ form.name || 'Skill' }}</h1>
        </div>
    </div>
    <LoadingState v-if="loading" label="Loading skill…" />
    <form v-else class="rb-card" @submit.prevent="save">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <p v-if="saved" class="rb-muted">{{ saved }}</p>
        <label class="rb-req">Name</label>
        <input v-model="form.name" class="rb-input" required>
        <label>Summary</label>
        <input v-model="form.summary" class="rb-input">
        <label>Status</label>
        <select v-model="form.status" class="rb-select">
            <option value="active">Active</option>
            <option value="draft">Draft</option>
        </select>
        <label class="rb-req">Instructions</label>
        <textarea v-model="form.body" class="rb-textarea" rows="14" required></textarea>
        <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save skill' }}</button>
    </form>
</template>
