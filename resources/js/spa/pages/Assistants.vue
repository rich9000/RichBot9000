<script setup>
import { onMounted, reactive, ref, computed, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { useChatStore } from '../stores/chat';
import { asList, filterRows } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import ToolPicker from '../components/ToolPicker.vue';
import ExpandableText from '../components/ExpandableText.vue';
import ToolChips from '../components/ToolChips.vue';
import { usePageLoad } from '../usePageLoad';
import { useEasyModeStore } from '../stores/easyMode';
import { modelOptionLabel, usesGlobalBudget } from '../modelLabel';

const chat = useChatStore();
const route = useRoute();
const router = useRouter();
const { loading, withLoad } = usePageLoad();
const easy = useEasyModeStore();
const rows = ref([]);
const models = ref([]);
const llmDefault = ref({ provider: 'openai', model: 'gpt-4o-mini' });
const myTools = ref([]);
const error = ref('');
const q = ref('');
const scope = ref(route.query.scope === 'system' ? 'system' : 'mine');
const showCreate = ref(false);
const form = reactive({
    name: '',
    system_message: '',
    model_id: '',
    tool_ids: [],
});

async function load() {
    const [a, m, t, d] = await Promise.all([
        api.get('/me/assistants'),
        api.get('/models'),
        api.get('/me/tools'),
        api.get('/models/default').catch(() => null),
    ]);
    rows.value = a.assistants || [];
    models.value = Array.isArray(m) ? m : [];
    if (d?.provider && d?.model) {
        llmDefault.value = d;
    }
    myTools.value = asList(t, ['data', 'tools']);
    if (!form.model_id && models.value[0]) {
        form.model_id = String(models.value[0].id);
    }
}

onMounted(async () => {
    try {
        await withLoad(load);
        const openId = route.query.open;
        if (openId) {
            router.replace('/assistants/' + openId);
        }
    } catch (e) {
        error.value = e.message;
    }
});

watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.message; });
});

function isMine(row) {
    if (typeof row.owned === 'boolean') {
        return row.owned;
    }
    return !row.readonly;
}

const mineCount = computed(() => rows.value.filter(isMine).length);
const systemCount = computed(() => rows.value.filter((row) => !isMine(row)).length);
const shown = computed(() => {
    const scoped = rows.value.filter((row) => (scope.value === 'mine' ? isMine(row) : !isMine(row)));
    return filterRows(scoped, q.value, ['name', 'model.name', 'system_message']);
});

watch(scope, (next) => {
    const query = { ...route.query };
    if (next === 'mine') {
        delete query.scope;
    } else {
        query.scope = next;
    }
    router.replace({ query });
});

function startChat(row) {
    chat.start(row.id, row.name);
}

async function create() {
    error.value = '';
    try {
        const created = await api.post('/assistants', {
            name: form.name,
            system_message: form.system_message,
            model_id: Number(form.model_id),
            tool_ids: form.tool_ids,
        });
        form.name = '';
        form.system_message = '';
        form.tool_ids = [];
        showCreate.value = false;
        const id = created.assistant?.id || created.id;
        if (id) {
            router.push('/assistants/' + id);
            return;
        }
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
        if (e.data?.errors) {
            error.value = Object.values(e.data.errors).flat().join(' ');
        }
    }
}

async function remove(id) {
    if (!confirm('Delete this assistant?')) {
        return;
    }
    try {
        await api.del(`/assistants/${id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>My Assistants</h1>
            <p class="rb-muted">{{ scope === 'mine' ? 'Assistants you own. Create private ones with tools from My Tools.' : 'Assigned system assistants are read-only.' }}</p>
        </div>
        <button class="rb-btn" type="button" @click="showCreate = true">Add assistant</button>
    </div>
    <p v-if="error && !showCreate" class="rb-error">{{ error }}</p>
    <div class="rb-field-row" style="margin-bottom:0.75rem">
        <input v-model="q" class="rb-search" style="margin:0" placeholder="Search assistants…">
        <div class="rb-radio-switch" role="radiogroup" aria-label="Which assistants to show">
            <label>
                <input v-model="scope" type="radio" name="assistant-scope" value="mine">
                Mine ({{ mineCount }})
            </label>
            <label>
                <input v-model="scope" type="radio" name="assistant-scope" value="system">
                System ({{ systemCount }})
            </label>
        </div>
    </div>
    <FormModal v-if="showCreate" title="Create your assistant" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="create">
            <input v-model="form.name" class="rb-input" placeholder="Name" required autofocus>
            <select v-model="form.model_id" class="rb-select" required>
                <option v-for="m in models" :key="m.id" :value="String(m.id)">{{ modelOptionLabel(m) }}</option>
            </select>
            <p class="rb-muted">{{ usesGlobalBudget(models.find((m) => String(m.id) === String(form.model_id))) ? `Uses the global budget model (${llmDefault.provider} / ${llmDefault.model}).` : 'This row forces its provider and API model.' }}</p>
            <textarea v-model="form.system_message" class="rb-textarea" placeholder="System message" required></textarea>
            <p class="rb-muted">Attach tools from My Tools</p>
            <ToolPicker v-model="form.tool_ids" :tools="myTools" />
            <button class="rb-btn" type="submit">Create assistant</button>
        </form>
    </FormModal>
    <LoadingState v-if="loading" label="Loading assistants…" />
    <div v-else class="rb-card">
        <table class="rb-table fit stack">
            <thead>
                <tr>
                    <th>Name</th>
                    <th class="rb-col-access">Access</th>
                    <th class="rb-col-tools">Tools</th>
                    <th class="rb-col-actions"></th>
                </tr>
            </thead>
            <tbody>
                <template v-for="row in shown" :key="row.id">
                    <tr>
                        <td data-label="Name">
                            <strong><RouterLink :to="'/assistants/' + row.id" :title="row.name">{{ row.name }}</RouterLink></strong>
                            <ExpandableText class="rb-muted" :text="row.system_message" :limit="80" :lines="1" />
                        </td>
                        <td data-label="Access" class="rb-nowrap">
                            <span class="rb-pill" :class="row.readonly ? 'warn' : 'ok'">{{ row.readonly ? 'assigned' : 'owned' }}</span>
                        </td>
                        <td data-label="Tools">
                            <ToolChips :tools="row.tools || []" />
                        </td>
                        <td class="rb-row-actions rb-row-actions-inline">
                            <button class="rb-btn sm" type="button" @click="startChat(row)">Chat</button>
                            <RouterLink class="rb-btn sm ghost" :to="'/assistants/' + row.id">{{ row.readonly ? 'View' : 'Open' }}</RouterLink>
                            <button v-if="!row.readonly" class="rb-btn sm danger" type="button" @click="remove(row.id)">Delete</button>
                        </td>
                    </tr>
                </template>
            </tbody>
        </table>
        <p v-if="!shown.length" class="rb-empty">
            {{ q
                ? 'No assistants match.'
                : (scope === 'mine'
                    ? 'No assistants of yours yet. Create one, or switch to System for assigned read-only assistants.'
                    : 'No assigned system assistants.') }}
        </p>
    </div>
</template>
