<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { asList, humanLabel, snippet } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import ToolPicker from '../components/ToolPicker.vue';
import ExpandableText from '../components/ExpandableText.vue';
import { useChatStore } from '../stores/chat';
import { useEasyModeStore } from '../stores/easyMode';
import { modelOptionLabel, usesGlobalBudget } from '../modelLabel';

const route = useRoute();
const router = useRouter();
const chat = useChatStore();
const easy = useEasyModeStore();
const isAdminShow = computed(() => route.query.from === 'admin');
const listTo = computed(() => (isAdminShow.value ? '/admin/assistants' : '/assistants'));

const assistant = ref(null);
const models = ref([]);
const llmDefault = ref({ provider: 'openai', model: 'gpt-4o-mini' });
const myTools = ref([]);
const error = ref('');
const loading = ref(true);
const tab = ref('prompt');
const minted = ref(null);
const saving = ref(false);
const showName = ref(false);
const showPrompt = ref(false);
const showPromptInfo = ref(false);
const showModel = ref(false);
const showInteractive = ref(false);
const showTools = ref(false);
const showMcp = ref(false);

const nameForm = reactive({ name: '' });
const promptForm = reactive({ system_message: '' });
const modelForm = reactive({ model_id: '', provider: '', api_model: '' });
const interactiveForm = reactive({ interactive: true });
const toolForm = reactive({ tool_ids: [], approval_ids: [] });

const readonly = computed(() => Boolean(assistant.value?.readonly));
const tools = computed(() => assistant.value?.tools || []);
const groupedTools = computed(() => {
    const map = new Map();
    for (const tool of tools.value) {
        const key = tool.groups?.[0]?.name || 'Ungrouped';
        if (!map.has(key)) {
            map.set(key, []);
        }
        map.get(key).push(tool);
    }
    return [...map.entries()]
        .sort((a, b) => (humanLabel(a[0]) || a[0]).localeCompare(humanLabel(b[0]) || b[0]))
        .map(([name, items]) => ({
            name: humanLabel(name) || name,
            items: items.slice().sort((a, b) => String(a.name).localeCompare(String(b.name))),
        }));
});

function pickerTools() {
    const map = new Map();
    for (const tool of myTools.value) {
        map.set(Number(tool.id), tool);
    }
    for (const tool of tools.value) {
        map.set(Number(tool.id), tool);
    }
    return [...map.values()];
}

function approvalIdsFrom(row) {
    return (row?.tools || []).filter((t) => {
        const pivot = t.pivot?.requires_approval;
        if (pivot === true || pivot === 1 || pivot === '1') {
            return true;
        }
        if (pivot === false || pivot === 0 || pivot === '0') {
            return false;
        }
        return Boolean(t.requires_approval);
    }).map((t) => t.id);
}

function paramList(tool) {
    const params = tool.parameters || [];
    if (!params.length) {
        return '';
    }
    return params.map((p) => p.name + (p.required ? '*' : '')).join(', ');
}

async function load() {
    const [a, m, t, d] = await Promise.all([
        api.get(`/assistants/${route.params.id}`),
        api.get('/models').catch(() => []),
        api.get('/me/tools').catch(() => []),
        api.get('/models/default').catch(() => null),
    ]);
    assistant.value = a;
    models.value = Array.isArray(m) ? m : [];
    if (d?.provider && d?.model) {
        llmDefault.value = d;
    }
    myTools.value = asList(t, ['data', 'tools']);
    easy.setTitle(a.name || '');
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
    if (!route.params.id) {
        return;
    }
    load().catch((e) => { error.value = e.data?.message || e.message; });
});

watch(() => String(route.params.id || ''), () => {
    if (!route.params.id) {
        return;
    }
    load().catch((e) => { error.value = e.data?.message || e.message; });
});

function startChat() {
    chat.start(assistant.value.id, assistant.value.name);
}

function openName() {
    nameForm.name = assistant.value?.name || '';
    showName.value = true;
}

function openPrompt() {
    promptForm.system_message = assistant.value?.system_message || '';
    showPrompt.value = true;
}

function catalogRow(id) {
    return models.value.find((row) => String(row.id) === String(id));
}

function syncModelForm() {
    const row = catalogRow(modelForm.model_id);
    modelForm.provider = row?.provider || '';
    modelForm.api_model = row?.api_model || '';
}

function openModel() {
    modelForm.model_id = String(assistant.value?.model_id || assistant.value?.model?.id || '');
    syncModelForm();
    showModel.value = true;
}

const modelStatLabel = computed(() => {
    const row = catalogRow(assistant.value?.model_id || assistant.value?.model?.id);
    if (row?.provider && row?.api_model) {
        return `${row.provider} / ${row.api_model}`;
    }
    return `Global ${llmDefault.value.provider} / ${llmDefault.value.model}`;
});

function openInteractive() {
    interactiveForm.interactive = Boolean(assistant.value?.interactive);
    showInteractive.value = true;
}

function openTools() {
    toolForm.tool_ids = tools.value.map((t) => t.id);
    toolForm.approval_ids = approvalIdsFrom(assistant.value);
    showTools.value = true;
}

async function saveModel() {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/assistants/${assistant.value.id}`, { model_id: Number(modelForm.model_id) });
        if (isAdminShow.value) {
            const row = catalogRow(modelForm.model_id);
            if (row) {
                await api.put(`/models/${row.id}`, {
                    type: row.type,
                    name: row.name,
                    provider: modelForm.provider || null,
                    api_model: modelForm.api_model || null,
                });
            }
        }
        await load();
        showModel.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function patch(payload) {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/assistants/${assistant.value.id}`, payload);
        await load();
        showName.value = false;
        showPrompt.value = false;
        showModel.value = false;
        showInteractive.value = false;
        showTools.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function mintToken() {
    error.value = '';
    minted.value = null;
    try {
        minted.value = await api.post(`/me/assistants/${assistant.value.id}/mcp-token`, {
            name: `mcp-${assistant.value.name}`,
        });
        showMcp.value = false;
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function remove() {
    if (!confirm('Delete this assistant?')) {
        return;
    }
    try {
        await api.del(`/assistants/${assistant.value.id}`);
        router.push('/assistants');
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" :to="listTo">{{ isAdminShow ? 'Assistants' : 'My Assistants' }}</RouterLink>
            <h1>{{ assistant?.name || 'Assistant' }}</h1>
            <p class="rb-muted">{{ readonly ? 'Assigned system assistant — read-only.' : 'Prompt, tools, model, and MCP for this assistant.' }}</p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn" type="button" :disabled="!assistant" @click="startChat">Chat</button>
            <button class="rb-btn ghost" type="button" :disabled="!assistant" @click="showMcp = true">MCP</button>
            <button v-if="assistant && !readonly" class="rb-btn danger" type="button" @click="remove">Delete</button>
        </div>
    </div>
    <p v-if="error && !showName && !showPrompt && !showPromptInfo && !showModel && !showInteractive && !showTools && !showMcp && !minted" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading assistant…" />

    <template v-if="assistant && !loading">
        <div class="rb-stats">
            <button class="rb-stat" type="button" @click="readonly ? null : openName()">
                <span class="rb-muted">Access</span>
                <strong class="rb-stat-name"><span class="rb-pill" :class="readonly ? 'warn' : 'ok'">{{ readonly ? 'assigned' : 'owned' }}</span></strong>
            </button>
            <button class="rb-stat" type="button" @click="readonly ? null : openModel()">
                <span class="rb-muted">Model</span>
                <strong class="rb-stat-name">{{ modelStatLabel }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="tab = 'tools'">
                <span class="rb-muted">Tools</span>
                <strong>{{ tools.length }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="tab = 'prompt'; openPrompt()">
                <span class="rb-muted">Prompt</span>
                <strong class="rb-stat-name">{{ snippet(assistant.system_message, 40) || 'Empty' }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="readonly ? null : openInteractive()">
                <span class="rb-muted">Interactive</span>
                <strong class="rb-stat-name">{{ assistant.interactive ? 'Yes' : 'No' }}</strong>
            </button>
        </div>

        <div class="rb-tabs">
            <button class="rb-tab" :class="{ on: tab === 'prompt' }" type="button" @click="tab = 'prompt'">Prompt</button>
            <button class="rb-tab" :class="{ on: tab === 'tools' }" type="button" @click="tab = 'tools'">Tools</button>
        </div>

        <div v-if="tab === 'prompt'" class="rb-card" style="border-top-left-radius:0;border-top-right-radius:0">
            <div class="rb-card-head">
                <h2>System prompt</h2>
                <div class="rb-row-actions">
                    <button class="rb-btn sm ghost" type="button" @click="showPromptInfo = true">Info</button>
                    <button v-if="!readonly" class="rb-btn sm" type="button" @click="openPrompt">Edit prompt</button>
                </div>
            </div>
            <p v-if="!assistant.system_message" class="rb-empty">No prompt yet.</p>
            <ExpandableText v-else :text="assistant.system_message" :limit="360" :lines="6" />
        </div>

        <div v-else class="rb-card" style="border-top-left-radius:0;border-top-right-radius:0">
            <div class="rb-card-head">
                <h2>Tools</h2>
                <button v-if="!readonly" class="rb-btn sm" type="button" @click="openTools">Edit tools</button>
            </div>
            <p class="rb-muted">Grouped by catalog group. Approval means that tool queues before it runs for this assistant.</p>
            <div v-for="group in groupedTools" :key="group.name" style="margin:0 0 1rem">
                <h3>{{ group.name }}</h3>
                <table class="rb-table">
                    <thead><tr><th>Tool</th><th>Parameters</th><th></th></tr></thead>
                    <tbody>
                        <tr v-for="row in group.items" :key="row.id">
                            <td>
                                <strong><RouterLink :to="'/tools/' + row.id">{{ row.name }}</RouterLink></strong>
                                <ExpandableText class="rb-muted" :text="row.description" :limit="90" />
                            </td>
                            <td>
                                <span v-if="!(row.parameters || []).length" class="rb-muted">no parameters</span>
                                <ExpandableText v-else class="rb-muted" :text="paramList(row)" :limit="60" />
                            </td>
                            <td>
                                <span v-if="row.pivot?.requires_approval === true || row.pivot?.requires_approval === 1 || row.requires_approval" class="rb-pill warn">approval</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-if="!tools.length" class="rb-empty">No tools attached.</p>
        </div>
    </template>

    <FormModal v-if="showName && !readonly" title="Rename assistant" @close="showName = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="patch({ name: nameForm.name })">
            <input v-model="nameForm.name" class="rb-input" required autofocus>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showPrompt" :title="readonly ? 'System prompt' : 'Edit prompt'" @close="showPrompt = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <div class="rb-card-head" style="padding:0;margin:0 0 0.6rem">
            <p class="rb-muted" style="margin:0">This is the assistant’s system message. It is sent on every chat, call, and CronBot run that uses this assistant.</p>
            <button class="rb-btn sm ghost" type="button" @click="showPromptInfo = true">Info</button>
        </div>
        <form v-if="!readonly" class="rb-form-compact" @submit.prevent="patch({ system_message: promptForm.system_message })">
            <textarea v-model="promptForm.system_message" class="rb-textarea" rows="10" required></textarea>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
        <p v-else style="white-space:pre-wrap">{{ assistant.system_message }}</p>
    </FormModal>

    <FormModal v-if="showPromptInfo" title="System prompt" @close="showPromptInfo = false">
        <p>The system prompt is the standing instruction for this assistant. Tools do the work; the prompt says how to talk and when to use them.</p>
        <p class="rb-muted">Keep it short. Name the tools it should prefer. Assigned assistants cannot be edited here.</p>
        <p><strong>Examples</strong></p>
        <ul class="rb-help-list">
            <li>You plan dinners. Ask about dietary limits, then email a short menu.</li>
            <li>You are a concise office helper. Use email tools only after they confirm the recipient.</li>
            <li>Stay under 80 words unless they ask for more detail.</li>
        </ul>
        <button class="rb-btn" type="button" @click="showPromptInfo = false">Close</button>
    </FormModal>

    <FormModal v-if="showModel && !readonly" title="Model" @close="showModel = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveModel">
            <select v-model="modelForm.model_id" class="rb-select" required @change="syncModelForm">
                <option v-for="row in models" :key="row.id" :value="String(row.id)">{{ modelOptionLabel(row) }}</option>
            </select>
            <p class="rb-muted">{{ usesGlobalBudget({ provider: modelForm.provider, api_model: modelForm.api_model }) ? `Uses the global budget model (${llmDefault.provider} / ${llmDefault.model}).` : `Forces ${modelForm.provider} / ${modelForm.api_model}.` }}</p>
            <template v-if="isAdminShow">
                <input v-model="modelForm.provider" class="rb-input" placeholder="Provider (openai, cortana, or rich_office)">
                <input v-model="modelForm.api_model" class="rb-input" placeholder="API model, such as gpt-4o-mini">
                <p class="rb-muted">Set both fields to force every assistant on this catalog row. Leave both empty to keep the global budget.</p>
            </template>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showInteractive && !readonly" title="Interactive" @close="showInteractive = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="patch({ interactive: interactiveForm.interactive })">
            <label class="rb-switch"><input v-model="interactiveForm.interactive" type="checkbox"> Interactive chat assistant</label>
            <p class="rb-muted">Turn this off for assistants that should only run as CronBots or hooks, not in Chat.</p>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showTools && !readonly" title="Edit tools" @close="showTools = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <p class="rb-muted">Attach tools from My Tools. Approval queues that tool before it runs.</p>
        <ToolPicker
            v-model="toolForm.tool_ids"
            v-model:approval-ids="toolForm.approval_ids"
            :tools="pickerTools()"
            show-approval
        />
        <button class="rb-btn" type="button" :disabled="saving" @click="patch({ tool_ids: toolForm.tool_ids, tool_approval_ids: toolForm.approval_ids })">
            {{ saving ? 'Saving…' : 'Save tools' }}
        </button>
    </FormModal>

    <FormModal v-if="showMcp" title="MCP token" @close="showMcp = false">
        <p class="rb-muted">Mints a token for an MCP server built from this assistant (its tools and prompt). Prefer username and password OAuth when the client supports it. You can add more assistants, extra tools, and docs on the MCP server page.</p>
        <p v-if="error" class="rb-error">{{ error }}</p>
        <button class="rb-btn" type="button" @click="mintToken">Mint token</button>
        <p class="rb-muted" style="margin-top:0.75rem"><RouterLink to="/mcp-servers">Manage MCP servers</RouterLink></p>
    </FormModal>

    <FormModal v-if="minted" title="MCP token (shown once)" @close="minted = null">
        <p class="rb-muted">URL: {{ minted.mcp_url }}</p>
        <p class="rb-muted">Scope: {{ minted.scope || minted.ability }}</p>
        <pre class="rb-debug" style="margin:0 0 0.75rem">{{ minted.token }}</pre>
        <p v-if="minted.server" class="rb-muted">Server: <RouterLink :to="'/mcp-servers/' + minted.server.id">{{ minted.server.name }}</RouterLink></p>
        <p class="rb-muted">OAuth: sign in with your RichBot username and password. Authorize {{ minted.oauth_authorize_url }} — token {{ minted.oauth_token_url }}</p>
    </FormModal>
</template>
