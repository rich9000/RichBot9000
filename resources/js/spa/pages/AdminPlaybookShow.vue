<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { relativeTime } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';

const route = useRoute();
const router = useRouter();

const row = ref(null);
const assistants = ref([]);
const error = ref('');
const message = ref('');
const loading = ref(true);
const saving = ref(false);

const showBasics = ref(false);
const showSteps = ref(false);
const showAdd = ref(false);

const basicsForm = reactive({
    name: '',
    slug: '',
    description: '',
    match_hints: '',
    slot_schema: '',
    is_active: true,
    publish_as_skill: false,
    enforce_tools: false,
    grant_tools: false,
});
const stepsForm = reactive({ rows: [] });
const addForm = reactive({
    assistant_id: '',
    label: '',
    brief: '',
    suggested_tools: '',
    kind: 'do',
    wave: '0',
    on_fail: 'stop',
    with_previous: false,
});

const steps = computed(() => row.value?.steps || []);

async function loadAssistants() {
    try {
        const catalog = await api.get('/admin/catalog/assistants?picker=1').catch(() => api.get('/me/assistants'));
        assistants.value = catalog.assistants || [];
    } catch {
        assistants.value = [];
    }
}

async function load() {
    row.value = await api.get(`/admin/playbooks/${route.params.id}`);
    loadAssistants();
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

watch(() => String(route.params.id || ''), async () => {
    if (!route.params.id) {
        return;
    }
    loading.value = true;
    try {
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        loading.value = false;
    }
});

function hintsToText(value) {
    if (Array.isArray(value)) {
        return value.join(', ');
    }
    return value ? String(value) : '';
}

function toolsToText(value) {
    if (Array.isArray(value)) {
        return value.join(', ');
    }
    return value ? String(value) : '';
}

function openBasics() {
    error.value = '';
    basicsForm.name = row.value?.name || '';
    basicsForm.slug = row.value?.slug || '';
    basicsForm.description = row.value?.description || '';
    basicsForm.match_hints = hintsToText(row.value?.match_hints);
    basicsForm.slot_schema = row.value?.slot_schema
        ? JSON.stringify(row.value.slot_schema, null, 2)
        : '';
    basicsForm.is_active = Boolean(row.value?.is_active);
    basicsForm.publish_as_skill = Boolean(row.value?.publish_as_skill);
    basicsForm.enforce_tools = Boolean(row.value?.enforce_tools);
    basicsForm.grant_tools = Boolean(row.value?.grant_tools);
    showBasics.value = true;
}

function stepFields(step, index) {
    return {
        assistant_id: step.assistant_id ? String(step.assistant_id) : '',
        label: step.label || '',
        brief: step.brief || '',
        suggested_tools: toolsToText(step.suggested_tools),
        position: step.position ?? index,
        kind: step.kind || 'do',
        wave: String(step.wave ?? index),
        on_fail: step.on_fail || 'stop',
    };
}

function openSteps() {
    error.value = '';
    stepsForm.rows = steps.value.map((step, index) => stepFields(step, index));
    showSteps.value = true;
}

function openAdd() {
    error.value = '';
    addForm.assistant_id = assistants.value[0] ? String(assistants.value[0].id) : '';
    addForm.label = '';
    addForm.brief = '';
    addForm.suggested_tools = '';
    addForm.kind = 'do';
    addForm.wave = String(steps.value.length);
    addForm.on_fail = 'stop';
    addForm.with_previous = false;
    showAdd.value = true;
}

function payloadFromRows(rows) {
    return {
        steps: rows.map((item, index) => ({
            assistant_id: item.assistant_id ? Number(item.assistant_id) : null,
            label: item.label,
            brief: item.brief || null,
            suggested_tools: item.suggested_tools,
            position: Number(item.position ?? index),
            kind: item.kind || 'do',
            wave: Number(item.wave ?? index),
            on_fail: item.on_fail || 'stop',
        })),
    };
}

async function saveBasics() {
    error.value = '';
    saving.value = true;
    try {
        const data = await api.put(`/admin/playbooks/${row.value.id}`, {
            name: basicsForm.name,
            slug: basicsForm.slug,
            description: basicsForm.description,
            match_hints: basicsForm.match_hints,
            slot_schema: basicsForm.slot_schema || null,
            is_active: basicsForm.is_active,
            publish_as_skill: basicsForm.publish_as_skill,
            enforce_tools: basicsForm.enforce_tools,
            grant_tools: basicsForm.grant_tools,
        });
        row.value = data.playbook;
        showBasics.value = false;
        message.value = data.message || 'Saved.';
    } catch (e) {
        error.value = e.data?.message || e.data?.error || e.message;
    } finally {
        saving.value = false;
    }
}

async function saveSteps(rows) {
    error.value = '';
    saving.value = true;
    try {
        const data = await api.put(`/admin/playbooks/${row.value.id}/steps`, payloadFromRows(rows));
        row.value = data.playbook;
        showSteps.value = false;
        showAdd.value = false;
        message.value = data.message || 'Steps updated.';
    } catch (e) {
        error.value = e.data?.message || e.data?.error || e.message;
    } finally {
        saving.value = false;
    }
}

async function saveStepEdits() {
    await saveSteps(stepsForm.rows);
}

async function addStep() {
    if (!addForm.label) {
        return;
    }
    const last = steps.value[steps.value.length - 1];
    const wave = addForm.with_previous && last
        ? (last.wave ?? Math.max(0, steps.value.length - 1))
        : Number(addForm.wave ?? steps.value.length);
    const next = [
        ...steps.value.map((step, index) => stepFields(step, index)),
        {
            assistant_id: addForm.assistant_id,
            label: addForm.label,
            brief: addForm.brief,
            suggested_tools: addForm.suggested_tools,
            position: steps.value.length,
            kind: addForm.with_previous ? 'wave' : addForm.kind,
            wave: String(wave),
            on_fail: addForm.on_fail || 'stop',
        },
    ];
    await saveSteps(next);
}

async function removeStep(index) {
    const next = steps.value
        .filter((_, i) => i !== index)
        .map((step, i) => stepFields(step, i));
    await saveSteps(next);
}

async function removePlaybook() {
    if (row.value?.is_system) {
        return;
    }
    if (!confirm(`Delete playbook “${row.value.name}”?`)) {
        return;
    }
    try {
        await api.del(`/admin/playbooks/${row.value.id}`);
        router.push('/admin/playbooks');
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

function moveStep(index, delta) {
    const next = [...stepsForm.rows];
    const target = index + delta;
    if (target < 0 || target >= next.length) {
        return;
    }
    const tmp = next[index];
    next[index] = next[target];
    next[target] = tmp;
    next.forEach((item, i) => { item.position = i; });
    stepsForm.rows = next;
}

function kindLabel(kind) {
    return ({ do: 'do', wave: 'wave', gate: 'gate', join: 'join' })[kind] || 'do';
}

function assistantName(id) {
    const found = assistants.value.find((a) => String(a.id) === String(id));
    return found?.name || '—';
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/admin/playbooks">Playbooks</RouterLink>
            <h1>{{ row?.name || 'Playbook' }}</h1>
            <p class="rb-muted">{{ row?.description || 'Ordered department steps for a job.' }}</p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn ghost" type="button" :disabled="!row" @click="openAdd">Add step</button>
            <button v-if="row && !row.is_system" class="rb-btn danger" type="button" @click="removePlaybook">Delete</button>
        </div>
    </div>

    <p v-if="error && !showBasics && !showSteps && !showAdd" class="rb-error">{{ error }}</p>
    <p v-if="message && !showBasics && !showSteps && !showAdd" class="rb-ok">{{ message }}</p>
    <LoadingState v-if="loading" label="Loading playbook…" />

    <template v-else-if="row">
        <section class="rb-card">
            <ul class="rb-detail-list">
                <li class="rb-detail-row">
                    <span class="rb-detail-label">Name</span>
                    <span class="rb-detail-value">{{ row.name }}</span>
                    <span class="rb-detail-actions">
                        <button class="rb-btn sm ghost" type="button" @click="openBasics">Edit</button>
                    </span>
                </li>
                <li class="rb-detail-row">
                    <span class="rb-detail-label">Slug</span>
                    <span class="rb-detail-value">{{ row.slug }}</span>
                    <span class="rb-detail-actions"></span>
                </li>
                <li class="rb-detail-row">
                    <span class="rb-detail-label">Description</span>
                    <span class="rb-detail-value">{{ row.description || '—' }}</span>
                    <span class="rb-detail-actions">
                        <button class="rb-btn sm ghost" type="button" @click="openBasics">Edit</button>
                    </span>
                </li>
                <li class="rb-detail-row">
                    <span class="rb-detail-label">Match hints</span>
                    <span class="rb-detail-value">{{ hintsToText(row.match_hints) || '—' }}</span>
                    <span class="rb-detail-actions">
                        <button class="rb-btn sm ghost" type="button" @click="openBasics">Edit</button>
                    </span>
                </li>
                <li class="rb-detail-row">
                    <span class="rb-detail-label">Flags</span>
                    <span class="rb-detail-value">
                        <span v-if="row.is_system" class="rb-pill">System</span>
                        <span class="rb-pill">{{ row.is_active ? 'Active' : 'Inactive' }}</span>
                    </span>
                    <span class="rb-detail-actions">
                        <button class="rb-btn sm ghost" type="button" @click="openBasics">Edit</button>
                    </span>
                </li>
                <li class="rb-detail-row">
                    <span class="rb-detail-label">Updated</span>
                    <span class="rb-detail-value">{{ relativeTime(row.updated_at) }}</span>
                    <span class="rb-detail-actions"></span>
                </li>
            </ul>
        </section>

        <section class="rb-card">
            <div class="rb-card-head">
                <h2>Steps</h2>
                <div class="rb-row-actions">
                    <button class="rb-btn sm ghost" type="button" @click="openSteps">Edit all</button>
                    <button class="rb-btn sm" type="button" @click="openAdd">Add</button>
                </div>
            </div>
            <table v-if="steps.length" class="rb-table">
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Wave</th>
                        <th>Label</th>
                        <th>Department</th>
                        <th>Tools</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(item, index) in steps" :key="item.id || index">
                        <td class="rb-nowrap">{{ item.position }}</td>
                        <td class="rb-nowrap">
                            <span class="rb-pill">{{ kindLabel(item.kind) }} {{ item.wave }}</span>
                            <span v-if="item.on_fail === 'continue'" class="rb-muted"> continue</span>
                        </td>
                        <td>
                            <strong>{{ item.label }}</strong>
                            <div v-if="item.brief" class="rb-muted">{{ item.brief }}</div>
                        </td>
                        <td>{{ item.assistant_name || assistantName(item.assistant_id) }}</td>
                        <td class="rb-clip">{{ toolsToText(item.suggested_tools) || '—' }}</td>
                        <td class="rb-row-actions">
                            <button class="rb-btn sm danger" type="button" @click="removeStep(index)">Remove</button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-else class="rb-empty">No steps yet. Add departments in order.</p>
        </section>
    </template>

    <FormModal v-if="showBasics" title="Edit playbook" @close="showBasics = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveBasics">
            <label>Name</label>
            <input v-model="basicsForm.name" class="rb-input" required autofocus>
            <label>Slug</label>
            <input v-model="basicsForm.slug" class="rb-input" required>
            <label>Description</label>
            <textarea v-model="basicsForm.description" class="rb-textarea" rows="3"></textarea>
            <label>Match hints</label>
            <input v-model="basicsForm.match_hints" class="rb-input" placeholder="Comma-separated keywords">
            <label>Slot schema (JSON)</label>
            <textarea v-model="basicsForm.slot_schema" class="rb-textarea" rows="5" placeholder='{"title":"string"}'></textarea>
            <label class="rb-switch" style="padding-left:0;margin-bottom:0.85rem">
                <input v-model="basicsForm.is_active" type="checkbox"> Active
            </label>
            <label class="rb-switch" style="padding-left:0;margin-bottom:0.85rem">
                <input v-model="basicsForm.publish_as_skill" type="checkbox"> Available as a skill
            </label>
            <p class="rb-muted">Writes the steps out as text. Skill search can find it. Uncheck to hide that skill. It does not start the playbook.</p>
            <label class="rb-switch" style="padding-left:0;margin-bottom:0.85rem">
                <input v-model="basicsForm.enforce_tools" type="checkbox"> Enforce tools
            </label>
            <p class="rb-muted">Do not start a step until that assistant already has every suggested tool.</p>
            <label class="rb-switch" style="padding-left:0;margin-bottom:0.85rem">
                <input v-model="basicsForm.grant_tools" type="checkbox"> Grant tools for this run
            </label>
            <p class="rb-muted">Attach a missing tool when this account already has it. Remove it when the job ends. A tool that waits for approval still waits.</p>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showAdd" title="Add step" @close="showAdd = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="addStep">
            <label>Department</label>
            <select v-model="addForm.assistant_id" class="rb-select">
                <option value="">None</option>
                <option v-for="a in assistants" :key="a.id" :value="String(a.id)">{{ a.name }}</option>
            </select>
            <label>Label</label>
            <input v-model="addForm.label" class="rb-input" required>
            <label>Brief</label>
            <textarea v-model="addForm.brief" class="rb-textarea" rows="3"></textarea>
            <label>Suggested tools</label>
            <input v-model="addForm.suggested_tools" class="rb-input" placeholder="survey_create, survey_get">
            <label>Kind</label>
            <select v-model="addForm.kind" class="rb-select">
                <option value="do">Do (department work)</option>
                <option value="wave">Wave (independent of siblings)</option>
                <option value="gate">Gate (ask the user)</option>
                <option value="join">Join (wait for previous waves)</option>
            </select>
            <label>Wave</label>
            <input v-model="addForm.wave" class="rb-input" type="number" min="0">
            <label class="rb-switch" style="padding-left:0">
                <input v-model="addForm.with_previous" type="checkbox"> Run with previous step (same wave)
            </label>
            <label>On fail</label>
            <select v-model="addForm.on_fail" class="rb-select">
                <option value="stop">Stop the job</option>
                <option value="continue">Continue the wave</option>
            </select>
            <button class="rb-btn" type="submit" :disabled="saving || !addForm.label">{{ saving ? 'Saving…' : 'Add' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showSteps" title="Edit steps" @close="showSteps = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveStepEdits">
            <div v-for="(item, index) in stepsForm.rows" :key="index" style="border-bottom:1px solid var(--rb-border);padding-bottom:0.75rem;margin-bottom:0.75rem">
                <div class="rb-card-head" style="margin-bottom:0.35rem">
                    <strong>Step {{ index + 1 }}</strong>
                    <div class="rb-row-actions">
                        <button class="rb-btn sm ghost" type="button" @click="moveStep(index, -1)">Up</button>
                        <button class="rb-btn sm ghost" type="button" @click="moveStep(index, 1)">Down</button>
                    </div>
                </div>
                <label>Department</label>
                <select v-model="item.assistant_id" class="rb-select">
                    <option value="">None</option>
                    <option v-for="a in assistants" :key="a.id" :value="String(a.id)">{{ a.name }}</option>
                </select>
                <label>Label</label>
                <input v-model="item.label" class="rb-input" required>
                <label>Brief</label>
                <textarea v-model="item.brief" class="rb-textarea" rows="2"></textarea>
                <label>Suggested tools</label>
                <input v-model="item.suggested_tools" class="rb-input">
                <label>Kind</label>
                <select v-model="item.kind" class="rb-select">
                    <option value="do">Do</option>
                    <option value="wave">Wave</option>
                    <option value="gate">Gate</option>
                    <option value="join">Join</option>
                </select>
                <label>Wave</label>
                <input v-model="item.wave" class="rb-input" type="number" min="0">
                <label>On fail</label>
                <select v-model="item.on_fail" class="rb-select">
                    <option value="stop">Stop</option>
                    <option value="continue">Continue</option>
                </select>
            </div>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save steps' }}</button>
        </form>
    </FormModal>
</template>
