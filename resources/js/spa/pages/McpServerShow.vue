<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { snippet } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import ToolPicker from '../components/ToolPicker.vue';
import { useEasyModeStore } from '../stores/easyMode';

const route = useRoute();
const router = useRouter();
const easy = useEasyModeStore();

const server = ref(null);
const assistants = ref([]);
const orchestrators = ref([]);
const myTools = ref([]);
const notes = ref([]);
const media = ref([]);
const documents = ref([]);
const error = ref('');
const loading = ref(true);
const saving = ref(false);
const minted = ref(null);
const tab = ref('connect');

const showName = ref(false);
const showAssistants = ref(false);
const showTools = ref(false);
const showDoc = ref(false);
const showMint = ref(false);
const showPrompt = ref(false);

const nameForm = reactive({ name: '', description: '', status: 'active' });
const promptForm = reactive({
    assistant_id: null,
    title: '',
    system_message: '',
    tool_ids: [],
    document_ids: [],
});
const assistantForm = reactive({ orchestrator_id: '', assistant_ids: [] });
const toolForm = reactive({ extra_tool_ids: [] });
const docForm = reactive({
    kind: 'text',
    name: '',
    description: '',
    body: '',
    url: '',
    page_note_id: '',
    media_id: '',
    document_id: '',
    tool_id: '',
});

const extraTools = computed(() => (server.value?.tools || []).filter((t) => t.pivot?.source === 'extra'));
const orchestratorTools = computed(() => (server.value?.tools || []).filter((t) => t.pivot?.source === 'orchestrator'));
const assistantTools = computed(() => (server.value?.tools || []).filter((t) => t.pivot?.source === 'assistant'));

async function load() {
    const [row, a, t, n, m, d, o] = await Promise.all([
        api.get(`/me/mcp-servers/${route.params.id}`),
        api.get('/me/assistants'),
        api.get('/me/tools'),
        api.get('/me/mcp-servers/notes'),
        api.get('/me/mcp-servers/media'),
        api.get('/documents').catch(() => ({ documents: [] })),
        api.get('/orchestrators').catch(() => ({ orchestrators: [] })),
    ]);
    server.value = row;
    assistants.value = a.assistants || [];
    orchestrators.value = (o.orchestrators || []).filter((row) => row.can_attach !== false);
    myTools.value = Array.isArray(t) ? t : [];
    notes.value = Array.isArray(n) ? n : [];
    media.value = Array.isArray(m) ? m : [];
    documents.value = Array.isArray(d) ? d : (d.documents || []);
    easy.setTitle(row.name || '');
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
    if (route.params.id) load().catch((e) => { error.value = e.data?.message || e.message; });
});
watch(() => String(route.params.id || ''), () => {
    if (route.params.id) load().catch((e) => { error.value = e.data?.message || e.message; });
});

function openName() {
    nameForm.name = server.value?.name || '';
    nameForm.description = server.value?.description || '';
    nameForm.status = server.value?.status || 'active';
    showName.value = true;
}
function openAssistants() {
    assistantForm.orchestrator_id = server.value?.orchestrator_id ? String(server.value.orchestrator_id) : '';
    assistantForm.assistant_ids = (server.value?.assistants || []).map((row) => row.id);
    showAssistants.value = true;
}
function openTools() {
    toolForm.extra_tool_ids = extraTools.value.map((row) => row.id);
    showTools.value = true;
}
function ownedPrompt(row) {
    if (!row?.assistant_id || !String(row.description || '').startsWith('System prompt for ')) return null;
    const match = assistants.value.find((item) => Number(item.id) === Number(row.assistant_id));
    if (!match || match.readonly || match.owned === false) return null;
    return match;
}

async function openPrompt(row) {
    const owned = ownedPrompt(row);
    if (!owned) return;
    error.value = '';
    saving.value = true;
    try {
        const assistant = await api.get(`/assistants/${owned.id}`);
        promptForm.assistant_id = owned.id;
        promptForm.title = owned.name;
        promptForm.system_message = assistant.system_message || '';
        promptForm.tool_ids = (assistant.tools || []).map((tool) => tool.id);
        promptForm.document_ids = (server.value?.resources || [])
            .filter((resource) => resource.kind === 'document' && resource.document_id)
            .map((resource) => Number(resource.document_id));
        showPrompt.value = true;
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        saving.value = false;
    }
}

function togglePromptDocument(id) {
    const n = Number(id);
    if (promptForm.document_ids.includes(n)) {
        promptForm.document_ids = promptForm.document_ids.filter((value) => value !== n);
        return;
    }
    promptForm.document_ids = [...promptForm.document_ids, n];
}

async function savePrompt() {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/assistants/${promptForm.assistant_id}`, {
            system_message: promptForm.system_message,
            tool_ids: promptForm.tool_ids,
        });
        const current = (server.value?.resources || []).filter((resource) => resource.kind === 'document' && resource.document_id);
        const wanted = new Set(promptForm.document_ids.map(Number));
        for (const resource of current) {
            if (!wanted.has(Number(resource.document_id))) {
                await api.del(`/me/mcp-servers/${server.value.id}/resources/${resource.id}`);
            }
        }
        const have = new Set(current.map((resource) => Number(resource.document_id)));
        for (const id of promptForm.document_ids) {
            if (have.has(Number(id))) continue;
            const doc = documents.value.find((row) => Number(row.id) === Number(id));
            await api.post(`/me/mcp-servers/${server.value.id}/resources`, {
                kind: 'document',
                name: doc?.name || 'Document',
                document_id: Number(id),
            });
        }
        server.value = await api.post(`/me/mcp-servers/${server.value.id}/sync-tools`, {});
        showPrompt.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

function toggleAssistant(id) {
    const n = Number(id);
    if (assistantForm.assistant_ids.includes(n)) {
        assistantForm.assistant_ids = assistantForm.assistant_ids.filter((x) => x !== n);
        return;
    }
    assistantForm.assistant_ids = [...assistantForm.assistant_ids, n];
}

async function patch(payload, close) {
    error.value = '';
    saving.value = true;
    try {
        server.value = await api.put(`/me/mcp-servers/${server.value.id}`, payload);
        if (close) close.value = false;
        showName.value = false;
        showAssistants.value = false;
        showTools.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function syncTools() {
    error.value = '';
    try {
        server.value = await api.post(`/me/mcp-servers/${server.value.id}/sync-tools`, {});
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function mintToken() {
    error.value = '';
    minted.value = null;
    try {
        minted.value = await api.post(`/me/mcp-servers/${server.value.id}/tokens`, {
            name: `mcp-${server.value.name}`,
        });
        showMint.value = false;
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function addDoc() {
    error.value = '';
    saving.value = true;
    try {
        const payload = { ...docForm };
        ['page_note_id', 'media_id', 'tool_id', 'document_id'].forEach((key) => {
            payload[key] = payload[key] ? Number(payload[key]) : null;
        });
        await api.post(`/me/mcp-servers/${server.value.id}/resources`, payload);
        docForm.kind = 'text';
        docForm.name = '';
        docForm.description = '';
        docForm.body = '';
        docForm.url = '';
        docForm.page_note_id = '';
        docForm.media_id = '';
        docForm.document_id = '';
        docForm.tool_id = '';
        showDoc.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function removeDoc(id) {
    try {
        await api.del(`/me/mcp-servers/${server.value.id}/resources/${id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}

async function remove() {
    if (!confirm('Delete this MCP server?')) return;
    try {
        await api.del(`/me/mcp-servers/${server.value.id}`);
        router.push('/mcp-servers');
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

const cursorSnippet = computed(() => {
    if (!server.value) return '';
    return JSON.stringify({
        mcpServers: {
            [server.value.slug || 'richbot']: {
                url: server.value.mcp_url,
                headers: { Authorization: 'Bearer YOUR_TOKEN' },
            },
        },
    }, null, 2);
});
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/mcp-servers">MCP servers</RouterLink>
            <h1>{{ server?.name || 'MCP server' }}</h1>
            <p class="rb-muted">Clients connect here with a minted token, or with your RichBot username and password through OAuth.{{ server?.orchestrator ? ' Orchestrator: ' + server.orchestrator.name + '.' : '' }}</p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn" type="button" :disabled="!server" @click="showMint = true">Mint token</button>
            <button class="rb-btn danger" type="button" :disabled="!server" @click="remove">Delete</button>
        </div>
    </div>
    <p v-if="error && !showName && !showAssistants && !showTools && !showDoc && !showMint && !minted" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading MCP server…" />

    <template v-if="server && !loading">
        <div class="rb-stats">
            <button class="rb-stat" type="button" @click="openName">
                <span class="rb-muted">Status</span>
                <strong class="rb-stat-name"><span class="rb-pill" :class="server.status === 'active' ? 'ok' : 'warn'">{{ server.status }}</span></strong>
            </button>
            <button class="rb-stat" type="button" @click="tab = 'assistants'; openAssistants()">
                <span class="rb-muted">Orchestrator</span>
                <strong class="rb-stat-name">{{ server.orchestrator?.name || 'None' }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="tab = 'assistants'; openAssistants()">
                <span class="rb-muted">Assistants</span>
                <strong>{{ (server.assistants || []).length }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="tab = 'tools'">
                <span class="rb-muted">Tools</span>
                <strong>{{ (server.tools || []).length }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="tab = 'prompts'">
                <span class="rb-muted">Prompts</span>
                <strong>{{ (server.prompts || []).length }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="tab = 'docs'">
                <span class="rb-muted">Docs</span>
                <strong>{{ (server.resources || []).length }}</strong>
            </button>
        </div>

        <div class="rb-tabs">
            <button class="rb-tab" :class="{ on: tab === 'connect' }" type="button" @click="tab = 'connect'">Connect</button>
            <button class="rb-tab" :class="{ on: tab === 'assistants' }" type="button" @click="tab = 'assistants'">Assistants</button>
            <button class="rb-tab" :class="{ on: tab === 'tools' }" type="button" @click="tab = 'tools'">Tools</button>
            <button class="rb-tab" :class="{ on: tab === 'prompts' }" type="button" @click="tab = 'prompts'">Prompts</button>
            <button class="rb-tab" :class="{ on: tab === 'docs' }" type="button" @click="tab = 'docs'">Docs</button>
        </div>

        <div v-if="tab === 'connect'" class="rb-card" style="border-top-left-radius:0;border-top-right-radius:0">
            <h2>How to connect</h2>
            <p class="rb-muted">URL: {{ server.mcp_url }}</p>
            <p class="rb-muted">Scope: {{ server.scope }}</p>
            <p><strong>Username and password (OAuth)</strong></p>
            <p>Use your RichBot email or username and password. Authorize URL: {{ server.oauth_authorize_url }} — Token URL: {{ server.oauth_token_url }} — scope <code>{{ server.scope }}</code>.</p>
            <p class="rb-muted">Password grant: POST the token URL with grant_type=password, username, password, and that scope. Browser clients open the authorize URL and sign in the same way.</p>
            <p><strong>Bearer token</strong></p>
            <p class="rb-muted">Mint a token for clients that cannot do OAuth. It is shown once.</p>
            <pre class="rb-debug">{{ cursorSnippet }}</pre>
            <button class="rb-btn sm" type="button" @click="showMint = true">Mint token</button>
        </div>

        <div v-else-if="tab === 'assistants'" class="rb-card" style="border-top-left-radius:0;border-top-right-radius:0">
            <div class="rb-card-head">
                <h2>Assistants</h2>
                <button class="rb-btn sm" type="button" @click="openAssistants">Edit assistants</button>
            </div>
            <p class="rb-muted">{{ server.orchestrator ? ('From ' + server.orchestrator.name + '. Their tools and system prompts are published. Sync after you change a department.') : 'Their tools and system prompts are published on this server. Sync after you change an assistant’s tools.' }}</p>
            <table v-if="(server.assistants || []).length" class="rb-table">
                <thead><tr><th>Name</th></tr></thead>
                <tbody>
                    <tr v-for="row in server.assistants" :key="row.id">
                        <td><RouterLink :to="'/assistants/' + row.id">{{ row.name }}</RouterLink></td>
                    </tr>
                </tbody>
            </table>
            <p v-else class="rb-empty">No assistants attached.</p>
        </div>

        <div v-else-if="tab === 'tools'" class="rb-card" style="border-top-left-radius:0;border-top-right-radius:0">
            <div class="rb-card-head">
                <h2>Published tools</h2>
                <div class="rb-row-actions">
                    <button class="rb-btn sm ghost" type="button" @click="syncTools">Sync roster</button>
                    <button class="rb-btn sm" type="button" @click="openTools">Extra tools</button>
                </div>
            </div>
            <h3>From orchestrator</h3>
            <table v-if="orchestratorTools.length" class="rb-table">
                <thead><tr><th>Tool</th><th>From</th></tr></thead>
                <tbody>
                    <tr v-for="row in orchestratorTools" :key="row.id">
                        <td><RouterLink :to="'/tools/' + row.id">{{ row.name }}</RouterLink></td>
                        <td class="rb-muted">{{ server.orchestrator?.name || 'orchestrator' }}</td>
                    </tr>
                </tbody>
            </table>
            <p v-else class="rb-empty">{{ server.orchestrator ? 'No tools on this orchestrator yet.' : 'No orchestrator attached.' }}</p>
            <h3>From extra assistants</h3>
            <table v-if="assistantTools.length" class="rb-table">
                <thead><tr><th>Tool</th><th>From</th></tr></thead>
                <tbody>
                    <tr v-for="row in assistantTools" :key="row.id">
                        <td><RouterLink :to="'/tools/' + row.id">{{ row.name }}</RouterLink></td>
                        <td class="rb-muted">assistant {{ row.pivot?.assistant_id }}</td>
                    </tr>
                </tbody>
            </table>
            <p v-else class="rb-empty">None yet.</p>
            <h3>Extra tools</h3>
            <table v-if="extraTools.length" class="rb-table">
                <thead><tr><th>Tool</th></tr></thead>
                <tbody>
                    <tr v-for="row in extraTools" :key="row.id">
                        <td><RouterLink :to="'/tools/' + row.id">{{ row.name }}</RouterLink></td>
                    </tr>
                </tbody>
            </table>
            <p v-else class="rb-empty">No extra tools. Attach any tool you can use, even if it is not on an assistant.</p>
        </div>

        <div v-else-if="tab === 'prompts'" class="rb-card" style="border-top-left-radius:0;border-top-right-radius:0">
            <div class="rb-card-head">
                <h2>Published prompts</h2>
            </div>
            <p class="rb-muted">{{ server.orchestrator ? (server.orchestrator.name + '’s front-desk prompt, a combined all_prompts pack, and every department system prompt. MCP clients load these with prompts/list and prompts/get; they are also files under resources.') : 'Each attached assistant’s system prompt is published. MCP clients load them with prompts/list and prompts/get.' }}</p>
            <p class="rb-muted">Edit a prompt you own to change its text, attach tools to that assistant, and put documents on this server.</p>
            <table v-if="(server.prompts || []).length" class="rb-table">
                <thead><tr><th>Name</th><th>From</th><th>Description</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="row in server.prompts" :key="row.name">
                        <td>
                            <strong><code>{{ row.name }}</code></strong>
                            <div class="rb-muted rb-clip">{{ snippet(row.body, 120) }}</div>
                        </td>
                        <td class="rb-muted">{{ row.source === 'orchestrator' ? (server.orchestrator?.name || 'orchestrator') : 'assistant' }}</td>
                        <td class="rb-muted">{{ row.description }}</td>
                        <td>
                            <button v-if="ownedPrompt(row)" class="rb-btn sm" type="button" @click="openPrompt(row)">Edit</button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-else class="rb-empty">No prompts yet. Attach an orchestrator or assistants.</p>
        </div>

        <div v-else class="rb-card" style="border-top-left-radius:0;border-top-right-radius:0">
            <div class="rb-card-head">
                <h2>Docs and resources</h2>
                <button class="rb-btn sm" type="button" @click="showDoc = true">Add doc</button>
            </div>
            <p class="rb-muted">Static notes, library documents (PDFs and live tool output), plus dynamic docs that run a tool when a client reads them. Tool-call schemas are always published automatically.</p>
            <table v-if="(server.resources || []).length" class="rb-table">
                <thead><tr><th>Name</th><th>Kind</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="row in server.resources" :key="row.id">
                        <td>
                            <strong>{{ row.name }}</strong>
                            <div class="rb-muted">{{ snippet(row.description, 80) }}</div>
                        </td>
                        <td>{{ row.kind }}</td>
                        <td><button class="rb-btn sm danger" type="button" @click="removeDoc(row.id)">Remove</button></td>
                    </tr>
                </tbody>
            </table>
            <p v-else class="rb-empty">No extra docs yet. Tool schemas are still available to MCP clients.</p>
        </div>
    </template>

    <FormModal v-if="showName" title="Edit MCP server" @close="showName = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="patch({ name: nameForm.name, description: nameForm.description, status: nameForm.status })">
            <input v-model="nameForm.name" class="rb-input" required>
            <textarea v-model="nameForm.description" class="rb-textarea"></textarea>
            <select v-model="nameForm.status" class="rb-select">
                <option value="active">Active</option>
                <option value="disabled">Disabled</option>
            </select>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showAssistants" title="Orchestrator and assistants" @close="showAssistants = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <label>Orchestrator</label>
        <select v-model="assistantForm.orchestrator_id" class="rb-select">
            <option value="">None — pick assistants below</option>
            <option v-for="row in orchestrators" :key="row.id" :value="String(row.id)">
                {{ row.name }}{{ row.is_default ? ' (default)' : '' }}
            </option>
        </select>
        <p class="rb-muted">An orchestrator publishes its primary plus every department.</p>
        <p class="rb-muted">{{ assistantForm.orchestrator_id ? 'Additional assistants' : 'Assistants' }}</p>
        <div class="rb-check-list">
            <label v-for="row in assistants" :key="row.id" class="rb-switch">
                <input type="checkbox" :checked="assistantForm.assistant_ids.includes(Number(row.id))" @change="toggleAssistant(row.id)">
                {{ row.name }}
            </label>
        </div>
        <button class="rb-btn" type="button" :disabled="saving" @click="patch({ orchestrator_id: assistantForm.orchestrator_id ? Number(assistantForm.orchestrator_id) : null, assistant_ids: assistantForm.assistant_ids })">
            {{ saving ? 'Saving…' : 'Save' }}
        </button>
    </FormModal>

    <FormModal v-if="showTools" title="Extra tools" @close="showTools = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <p class="rb-muted">These are added on top of tools that come from attached assistants.</p>
        <ToolPicker v-model="toolForm.extra_tool_ids" :tools="myTools" />
        <button class="rb-btn" type="button" :disabled="saving" @click="patch({ extra_tool_ids: toolForm.extra_tool_ids })">
            {{ saving ? 'Saving…' : 'Save extra tools' }}
        </button>
    </FormModal>

    <FormModal v-if="showDoc" title="Add doc" @close="showDoc = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="addDoc">
            <select v-model="docForm.kind" class="rb-select">
                <option value="text">Static text</option>
                <option value="document">Library document</option>
                <option value="page_note">Page note</option>
                <option value="media">Uploaded file</option>
                <option value="url">URL</option>
                <option value="dynamic">Dynamic (tool call)</option>
            </select>
            <input v-model="docForm.name" class="rb-input" placeholder="Name">
            <input v-model="docForm.description" class="rb-input" placeholder="Description">
            <textarea v-if="docForm.kind === 'text'" v-model="docForm.body" class="rb-textarea" placeholder="Document body"></textarea>
            <input v-if="docForm.kind === 'url'" v-model="docForm.url" class="rb-input" placeholder="https://…">
            <select v-if="docForm.kind === 'page_note'" v-model="docForm.page_note_id" class="rb-select">
                <option value="">Pick a page note</option>
                <option v-for="row in notes" :key="row.id" :value="String(row.id)">{{ row.title }}</option>
            </select>
            <select v-if="docForm.kind === 'media'" v-model="docForm.media_id" class="rb-select">
                <option value="">Pick a file</option>
                <option v-for="row in media" :key="row.id" :value="String(row.id)">{{ row.file_path || ('media #' + row.id) }}</option>
            </select>
            <template v-if="docForm.kind === 'document'">
                <select v-model="docForm.document_id" class="rb-select">
                    <option value="">Pick a document</option>
                    <option v-for="row in documents" :key="row.id" :value="String(row.id)">{{ row.name }}{{ row.source === 'tool' ? ' (live tool)' : '' }}</option>
                </select>
                <p class="rb-muted">Uploaded files send extracted text. Live tool documents run that tool on each MCP read.</p>
            </template>
            <select v-if="docForm.kind === 'dynamic'" v-model="docForm.tool_id" class="rb-select">
                <option value="">Pick a tool to run on read</option>
                <option v-for="row in (server.tools || myTools)" :key="row.id" :value="String(row.id)">{{ row.name }}</option>
            </select>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Add' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showPrompt" :title="'Prompt: ' + promptForm.title" @close="showPrompt = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <p class="rb-muted">This prompt is the assistant’s system message. Tools selected here are attached to that assistant and published on this server. Documents are published as docs on this server.</p>
        <textarea v-model="promptForm.system_message" class="rb-textarea" rows="8"></textarea>
        <p class="rb-muted">Tools</p>
        <ToolPicker v-model="promptForm.tool_ids" :tools="myTools" />
        <p class="rb-muted">Documents</p>
        <div class="rb-check-list">
            <label v-for="row in documents" :key="row.id" class="rb-switch">
                <input type="checkbox" :checked="promptForm.document_ids.includes(Number(row.id))" @change="togglePromptDocument(row.id)">
                {{ row.name }}
            </label>
            <p v-if="!documents.length" class="rb-muted">No documents on this account yet.</p>
        </div>
        <button class="rb-btn" type="button" :disabled="saving" @click="savePrompt">{{ saving ? 'Saving…' : 'Save prompt' }}</button>
    </FormModal>

    <FormModal v-if="showMint" title="Mint MCP token" @close="showMint = false">
        <p class="rb-muted">Shown once. Prefer OAuth with username and password when the client supports it.</p>
        <p v-if="error" class="rb-error">{{ error }}</p>
        <button class="rb-btn" type="button" @click="mintToken">Mint token</button>
    </FormModal>

    <FormModal v-if="minted" title="MCP token (shown once)" @close="minted = null">
        <p class="rb-muted">URL: {{ minted.mcp_url }}</p>
        <p class="rb-muted">Scope: {{ minted.scope || minted.ability }}</p>
        <pre class="rb-debug" style="margin:0 0 0.75rem">{{ minted.token }}</pre>
        <p class="rb-muted">OAuth authorize: {{ minted.oauth_authorize_url }}</p>
        <p class="rb-muted">OAuth token: {{ minted.oauth_token_url }}</p>
    </FormModal>
</template>
