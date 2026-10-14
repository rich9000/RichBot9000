<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { api } from '../api/client';
import LoadingState from '../components/LoadingState.vue';
import { useEasyModeStore } from '../stores/easyMode';

const easy = useEasyModeStore();
const loading = ref(true);
const saving = ref(false);
const error = ref('');
const notice = ref('');
const servers = ref([]);
const pages = ref([]);
const assistants = ref([]);
const paths = ref([]);
const form = reactive(blank());

const selected = computed(() => servers.value.find((row) => row.id === form.id) || null);

function blank() {
    return {
        id: null,
        name: '',
        audience: 'admin',
        group_name: '',
        group_id: '',
        listener: 'easy_mode',
        easy_mode_page: 'admin-dashboard',
        assistant_id: '',
        conversation_path_id: '',
        sender_name: 'Easy mode',
        status: 'active',
    };
}

function fill(row) {
    form.id = row.id;
    form.name = row.name || '';
    form.audience = row.audience || 'admin';
    form.group_name = row.group_name || '';
    form.group_id = row.group_id || '';
    form.listener = row.listener || 'easy_mode';
    form.easy_mode_page = row.easy_mode_page || 'admin-dashboard';
    form.assistant_id = row.assistant_id || '';
    form.conversation_path_id = row.conversation_path_id || '';
    form.sender_name = row.sender_name || 'Easy mode';
    form.status = row.status || 'active';
}

async function load() {
    const [data, assistantData, pathData] = await Promise.all([
        api.get('/admin/signal-servers'),
        api.get('/me/assistants?picker=1'),
        api.get('/conversation-paths'),
    ]);
    servers.value = data.servers || [];
    pages.value = data.easy_pages || [];
    assistants.value = assistantData.assistants || [];
    paths.value = pathData.paths || pathData || [];
    if (!form.id && servers.value[0]) {
        fill(servers.value[0]);
    }
}

onMounted(async () => {
    try {
        await load();
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
});

watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.message; });
});

function payload() {
    return {
        name: form.name,
        audience: form.audience,
        group_name: form.group_name,
        group_id: form.group_id,
        listener: form.listener,
        easy_mode_page: form.listener === 'easy_mode' ? form.easy_mode_page : null,
        assistant_id: form.listener === 'assistant' ? (form.assistant_id || null) : null,
        conversation_path_id: form.listener === 'path' ? (form.conversation_path_id || null) : null,
        sender_name: form.sender_name,
        status: form.status,
    };
}

async function save() {
    error.value = '';
    notice.value = '';
    saving.value = true;
    try {
        const saved = form.id
            ? await api.put(`/admin/signal-servers/${form.id}`, payload())
            : await api.post('/admin/signal-servers', payload());
        notice.value = 'Saved.';
        await load();
        fill(saved);
    } catch (e) {
        error.value = e.message;
    } finally {
        saving.value = false;
    }
}

function createNew() {
    Object.assign(form, blank());
    notice.value = '';
    error.value = '';
}
</script>

<template>
    <div>
        <div class="rb-header">
            <div>
                <h1>Signal</h1>
                <p class="rb-muted">A room can listen with Easy mode, an assistant, or a conversation path. The admin room is RichBot9000Admin.</p>
            </div>
            <button class="rb-btn" type="button" @click="createNew">New room</button>
        </div>
        <p v-if="error" class="rb-error">{{ error }}</p>
        <p v-if="notice" class="rb-ok">{{ notice }}</p>
        <LoadingState v-if="loading" />
        <div v-else class="rb-split">
            <section class="rb-card">
                <button
                    v-for="row in servers"
                    :key="row.id"
                    type="button"
                    class="rb-btn"
                    :class="{ sm: row.id !== form.id }"
                    style="display:block;width:100%;margin-bottom:0.5rem;text-align:left"
                    @click="fill(row)"
                >
                    {{ row.name }}
                    <span class="rb-muted"> · {{ row.audience }} · {{ row.listener === 'easy_mode' ? 'Easy mode' : row.listener }}</span>
                </button>
                <p v-if="!servers.length" class="rb-empty">No Signal rooms yet.</p>
            </section>
            <form class="rb-card" @submit.prevent="save">
                <h2>{{ selected ? form.name : 'New room' }}</h2>
                <label>Name</label>
                <input v-model="form.name" required>
                <label>Who it is for</label>
                <select v-model="form.audience">
                    <option value="admin">Admin</option>
                    <option value="user">User</option>
                </select>
                <label>Group name</label>
                <input v-model="form.group_name" required>
                <label>Group id</label>
                <input v-model="form.group_id" required>
                <label>Listens with</label>
                <select v-model="form.listener">
                    <option value="easy_mode">Easy mode</option>
                    <option value="assistant">Assistant</option>
                    <option value="path">Conversation path</option>
                </select>
                <template v-if="form.listener === 'easy_mode'">
                    <label>Easy mode page</label>
                    <select v-model="form.easy_mode_page">
                        <option v-for="page in pages" :key="page.key" :value="page.key">{{ page.title }}</option>
                    </select>
                </template>
                <template v-else-if="form.listener === 'assistant'">
                    <label>Assistant</label>
                    <select v-model="form.assistant_id">
                        <option value="">Choose</option>
                        <option v-for="row in assistants" :key="row.id" :value="row.id">{{ row.name }}</option>
                    </select>
                </template>
                <template v-else>
                    <label>Conversation path</label>
                    <select v-model="form.conversation_path_id">
                        <option value="">Choose</option>
                        <option v-for="row in paths" :key="row.id" :value="row.id">{{ row.name }}</option>
                    </select>
                </template>
                <label>Sender name</label>
                <input v-model="form.sender_name">
                <label>Status</label>
                <select v-model="form.status">
                    <option value="active">Active</option>
                    <option value="paused">Paused</option>
                </select>
                <p class="rb-row-actions" style="margin-top:1rem">
                    <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
                </p>
            </form>
        </div>
    </div>
</template>
