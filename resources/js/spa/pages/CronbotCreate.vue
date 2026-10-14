<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter, RouterLink } from 'vue-router';
import { api } from '../api/client';
import LoadingState from '../components/LoadingState.vue';

const route = useRoute();
const router = useRouter();
const error = ref('');
const loading = ref(true);
const assistants = ref([]);
const paths = ref([]);
const tools = ref([]);
const form = reactive({
    name: '',
    description: '',
    type: 'assistant',
    prompt: '',
    assistant_id: '',
    playbook: '',
    conversation_path_id: '',
    tool_name: '',
    tool_arguments: '',
    is_repeating: false,
    is_active: false,
    next_run_at: '',
    schedule: '',
});

const editingId = computed(() => route.params.id || null);
const isEdit = computed(() => Boolean(editingId.value));

function toLocalInput(value) {
    if (!value) {
        return '';
    }
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return String(value).slice(0, 16);
    }
    const pad = (n) => String(n).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

function payload() {
    const row = {
        name: form.name,
        description: form.description,
        type: form.type,
        prompt: form.prompt || null,
        assistant_id: form.type === 'assistant' || form.type === 'playbook' ? Number(form.assistant_id) : null,
        playbook: form.type === 'playbook' ? form.playbook : null,
        conversation_path_id: form.type === 'conversation_path' ? Number(form.conversation_path_id) : null,
        tool_name: form.type === 'tool' ? form.tool_name : null,
        tool_arguments: form.type === 'tool' ? form.tool_arguments : null,
        is_repeating: Boolean(form.is_repeating),
        is_active: Boolean(form.is_active),
        next_run_at: form.next_run_at,
        schedule: form.schedule || null,
    };
    return row;
}

function applyCronbot(row) {
    form.name = row.name || '';
    form.description = row.description || '';
    form.type = ['conversation_path', 'tool', 'playbook'].includes(row.type) ? row.type : 'assistant';
    form.playbook = row.playbook || row.scheduling_metadata?.playbook || '';
    form.prompt = row.prompt || '';
    form.assistant_id = row.assistant_id ? String(row.assistant_id) : '';
    form.conversation_path_id = row.conversation_path_id ? String(row.conversation_path_id) : '';
    form.tool_name = row.tool_name || row.tools?.[0]?.name || '';
    const args = row.tool_arguments || row.tools?.[0]?.arguments || row.tools?.[0]?.parameters;
    form.tool_arguments = args && typeof args === 'object' ? JSON.stringify(args, null, 2) : (args || '');
    form.is_repeating = Boolean(row.is_repeating);
    form.is_active = Boolean(row.is_active);
    form.next_run_at = toLocalInput(row.next_run_at);
    form.schedule = row.schedule || '';
}

onMounted(async () => {
    loading.value = true;
    try {
        const [a, p, t] = await Promise.all([
            api.get('/me/assistants'),
            api.get('/conversation-paths'),
            api.get('/me/tools').catch(() => []),
        ]);
        assistants.value = a.assistants || [];
        paths.value = Array.isArray(p) ? p : [];
        const catalog = Array.isArray(t) ? t : (t.tools || []);
        const fromAssistants = (assistants.value || []).flatMap((row) => row.tools || []);
        const seen = new Set();
        tools.value = [...catalog, ...fromAssistants].filter((row) => {
            const name = row?.name;
            if (!name || seen.has(name)) {
                return false;
            }
            seen.add(name);
            return true;
        }).sort((x, y) => String(x.name).localeCompare(y.name));
        if (isEdit.value) {
            const row = await api.get(`/scheduled-cronbots/${editingId.value}`);
            applyCronbot(row);
        } else {
            if (assistants.value[0]) {
                form.assistant_id = String(assistants.value[0].id);
            }
            const chatPath = paths.value.find((row) => row.chat_capable);
            if (chatPath) {
                form.conversation_path_id = String(chatPath.id);
            }
            if (tools.value[0]) {
                form.tool_name = tools.value[0].name;
            }
        }
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
});

watch(() => form.type, (type) => {
    if (type === 'conversation_path' && !form.conversation_path_id) {
        const chatPath = paths.value.find((row) => row.chat_capable);
        if (chatPath) {
            form.conversation_path_id = String(chatPath.id);
        }
    }
});

function cancel() {
    if (isEdit.value) {
        router.push(`/cronbots/${editingId.value}`);
        return;
    }
    router.push('/cronbots');
}

async function save() {
    error.value = '';
    try {
        if (isEdit.value) {
            await api.put(`/scheduled-cronbots/${editingId.value}`, payload());
            router.push(`/cronbots/${editingId.value}`);
        } else {
            const created = await api.post('/scheduled-cronbots', {
                ...payload(),
                is_active: false,
            });
            router.push(`/cronbots/${created.id}`);
        }
    } catch (e) {
        error.value = e.data?.message || e.message;
        if (e.data?.errors) {
            error.value = Object.values(e.data.errors).flat().join(' ');
        }
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" :to="isEdit ? ('/cronbots/' + editingId) : '/cronbots'">{{ isEdit ? (form.name || 'CronBot') : 'CronBots' }}</RouterLink>
            <h1>{{ isEdit ? 'Edit CronBot' : 'New CronBot' }}</h1>
            <p class="rb-muted">
                Schedule an assistant prompt, a conversation path, one tool, or a playbook.
                {{ isEdit ? 'Saving does not enable a paused CronBot unless you check Active.' : 'New CronBots stay paused until you enable them.' }}
            </p>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading CronBot…" />
    <div v-else class="rb-card">
        <form @submit.prevent="save">
            <label class="rb-req">Name</label>
            <input v-model="form.name" class="rb-input" required>
            <label>Description</label>
            <input v-model="form.description" class="rb-input">
            <label>Type</label>
            <select v-model="form.type" class="rb-select">
                <option value="assistant">Assistant + prompt</option>
                <option value="conversation_path">Conversation path</option>
                <option value="tool">Tool</option>
                <option value="playbook">Playbook</option>
            </select>
            <template v-if="form.type === 'assistant'">
                <label class="rb-req">Assistant</label>
                <select v-model="form.assistant_id" class="rb-select" required>
                    <option v-for="a in assistants" :key="a.id" :value="String(a.id)">{{ a.name }}</option>
                </select>
                <label class="rb-req">Prompt</label>
                <textarea v-model="form.prompt" class="rb-textarea" rows="5" required></textarea>
            </template>
            <template v-else-if="form.type === 'conversation_path'">
                <label class="rb-req">Conversation path</label>
                <select v-model="form.conversation_path_id" class="rb-select" required>
                    <option v-for="row in paths" :key="row.id" :value="String(row.id)">
                        {{ row.name }}{{ row.chat_capable ? '' : ' (voice-only)' }}
                    </option>
                </select>
                <label>Prompt for assistant nodes (optional)</label>
                <textarea v-model="form.prompt" class="rb-textarea" rows="4" placeholder="Run this scheduled CronBot."></textarea>
            </template>
            <template v-else-if="form.type === 'playbook'">
                <label class="rb-req">Assistant</label>
                <select v-model="form.assistant_id" class="rb-select" required>
                    <option v-for="a in assistants" :key="'pb-' + a.id" :value="String(a.id)">{{ a.name }}</option>
                </select>
                <label class="rb-req">Playbook slug</label>
                <input v-model="form.playbook" class="rb-input" required placeholder="survey_send">
                <label class="rb-req">Facts</label>
                <textarea v-model="form.prompt" class="rb-textarea" rows="4" required placeholder="The data for this run."></textarea>
            </template>
            <template v-else>
                <label class="rb-req">Tool</label>
                <select v-model="form.tool_name" class="rb-select" required>
                    <option v-for="row in tools" :key="row.id || row.name" :value="row.name">{{ row.name }}</option>
                </select>
                <label>Arguments (JSON object, optional)</label>
                <textarea v-model="form.tool_arguments" class="rb-textarea" rows="4" placeholder='{"survey_id": 1}'></textarea>
            </template>
            <label class="rb-req">Next run</label>
            <input v-model="form.next_run_at" class="rb-input" type="datetime-local" required>
            <label>Cron schedule (optional)</label>
            <input v-model="form.schedule" class="rb-input" placeholder="0 * * * *">
            <label class="rb-switch"><input v-model="form.is_repeating" type="checkbox"> Repeating</label>
            <label v-if="isEdit" class="rb-switch"><input v-model="form.is_active" type="checkbox"> Active</label>
            <p v-else class="rb-muted">Created paused. Enable it from the CronBots list after a test run.</p>
            <div class="rb-row-actions">
                <button class="rb-btn" type="submit">{{ isEdit ? 'Save CronBot' : 'Create CronBot' }}</button>
                <button class="rb-btn ghost" type="button" @click="cancel">Cancel</button>
            </div>
        </form>
    </div>
</template>
