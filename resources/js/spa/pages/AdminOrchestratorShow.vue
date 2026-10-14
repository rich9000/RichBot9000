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
const showPrimary = ref(false);
const showRoster = ref(false);
const showAdd = ref(false);

const basicsForm = reactive({
    name: '',
    slug: '',
    description: '',
    is_default: false,
    is_active: true,
});
const primaryForm = reactive({ primary_assistant_id: '' });
const rosterForm = reactive({ rows: [] });
const addForm = reactive({
    assistant_id: '',
    label: '',
    handles: '',
    default_path: '',
});

const roster = computed(() => row.value?.assistants || []);
const availableToAdd = computed(() => {
    const taken = new Set(roster.value.map((a) => Number(a.id)));
    if (row.value?.primary_assistant_id) {
        taken.add(Number(row.value.primary_assistant_id));
    }
    return assistants.value.filter((a) => !taken.has(Number(a.id)));
});

async function load() {
    const [orch, catalog] = await Promise.all([
        api.get(`/admin/orchestrators/${route.params.id}`),
        api.get('/admin/catalog/assistants').catch(() => api.get('/me/assistants')),
    ]);
    row.value = orch;
    assistants.value = catalog.assistants || [];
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

function openBasics() {
    error.value = '';
    basicsForm.name = row.value?.name || '';
    basicsForm.slug = row.value?.slug || '';
    basicsForm.description = row.value?.description || '';
    basicsForm.is_default = Boolean(row.value?.is_default);
    basicsForm.is_active = Boolean(row.value?.is_active);
    showBasics.value = true;
}

function openPrimary() {
    error.value = '';
    primaryForm.primary_assistant_id = row.value?.primary_assistant_id
        ? String(row.value.primary_assistant_id)
        : '';
    showPrimary.value = true;
}

function openRoster() {
    error.value = '';
    rosterForm.rows = roster.value.map((a) => ({
        assistant_id: a.id,
        name: a.name,
        label: a.label || '',
        handles: a.handles || '',
        default_path: a.default_path || '',
        sort_order: a.sort_order ?? 0,
        is_active: a.is_active !== false,
    }));
    showRoster.value = true;
}

function openAdd() {
    error.value = '';
    addForm.assistant_id = availableToAdd.value[0] ? String(availableToAdd.value[0].id) : '';
    addForm.label = '';
    addForm.handles = '';
    addForm.default_path = '';
    showAdd.value = true;
}

async function saveBasics() {
    error.value = '';
    saving.value = true;
    try {
        const data = await api.put(`/admin/orchestrators/${row.value.id}`, { ...basicsForm });
        row.value = data.orchestrator;
        showBasics.value = false;
        message.value = data.message || 'Saved.';
    } catch (e) {
        error.value = e.data?.message || e.data?.error || e.message;
    } finally {
        saving.value = false;
    }
}

async function savePrimary() {
    error.value = '';
    saving.value = true;
    try {
        const data = await api.put(`/admin/orchestrators/${row.value.id}`, {
            primary_assistant_id: primaryForm.primary_assistant_id
                ? Number(primaryForm.primary_assistant_id)
                : null,
        });
        row.value = data.orchestrator;
        showPrimary.value = false;
        message.value = data.message || 'Primary assistant updated.';
    } catch (e) {
        error.value = e.data?.message || e.data?.error || e.message;
    } finally {
        saving.value = false;
    }
}

async function saveRoster(rows) {
    error.value = '';
    saving.value = true;
    try {
        const payload = {
            assistants: rows.map((item, index) => ({
                assistant_id: Number(item.assistant_id),
                label: item.label || null,
                handles: item.handles || null,
                default_path: item.default_path || null,
                sort_order: Number(item.sort_order ?? index),
                is_active: item.is_active !== false,
            })),
        };
        const data = await api.put(`/admin/orchestrators/${row.value.id}/assistants`, payload);
        row.value = data.orchestrator;
        showRoster.value = false;
        showAdd.value = false;
        message.value = data.message || 'Roster updated.';
    } catch (e) {
        error.value = e.data?.message || e.data?.error || e.message;
    } finally {
        saving.value = false;
    }
}

async function saveRosterEdits() {
    await saveRoster(rosterForm.rows);
}

async function addToRoster() {
    if (!addForm.assistant_id) {
        return;
    }
    const assistant = assistants.value.find((a) => String(a.id) === String(addForm.assistant_id));
    const next = [
        ...roster.value.map((a, index) => ({
            assistant_id: a.id,
            label: a.label || '',
            handles: a.handles || '',
            default_path: a.default_path || '',
            sort_order: a.sort_order ?? index,
            is_active: a.is_active !== false,
        })),
        {
            assistant_id: Number(addForm.assistant_id),
            label: addForm.label || assistant?.name || '',
            handles: addForm.handles || '',
            default_path: addForm.default_path || '',
            sort_order: roster.value.length,
            is_active: true,
        },
    ];
    await saveRoster(next);
}

async function removeFromRoster(assistantId) {
    if (!confirm('Remove this department from the roster?')) {
        return;
    }
    const next = roster.value
        .filter((a) => Number(a.id) !== Number(assistantId))
        .map((a, index) => ({
            assistant_id: a.id,
            label: a.label || '',
            handles: a.handles || '',
            default_path: a.default_path || '',
            sort_order: index,
            is_active: a.is_active !== false,
        }));
    await saveRoster(next);
}

async function removeOrchestrator() {
    if (!confirm(`Delete orchestrator “${row.value.name}”?`)) {
        return;
    }
    try {
        await api.del(`/admin/orchestrators/${row.value.id}`);
        router.push('/admin/orchestrators');
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

function moveRoster(index, delta) {
    const next = [...rosterForm.rows];
    const target = index + delta;
    if (target < 0 || target >= next.length) {
        return;
    }
    const tmp = next[index];
    next[index] = next[target];
    next[target] = tmp;
    next.forEach((item, i) => { item.sort_order = i; });
    rosterForm.rows = next;
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/admin/orchestrators">Orchestrators</RouterLink>
            <h1>{{ row?.name || 'Orchestrator' }}</h1>
            <p class="rb-muted">{{ row?.description || 'Primary assistant and department roster.' }}</p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn ghost" type="button" :disabled="!row" @click="openAdd">Add department</button>
            <button class="rb-btn danger" type="button" :disabled="!row" @click="removeOrchestrator">Delete</button>
        </div>
    </div>

    <p v-if="error && !showBasics && !showPrimary && !showRoster && !showAdd" class="rb-error">{{ error }}</p>
    <p v-if="message && !showBasics && !showPrimary && !showRoster && !showAdd" class="rb-ok">{{ message }}</p>
    <LoadingState v-if="loading" label="Loading orchestrator…" />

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
                    <span class="rb-detail-label">Primary</span>
                    <span class="rb-detail-value">{{ row.primary_assistant?.name || '—' }}</span>
                    <span class="rb-detail-actions">
                        <button class="rb-btn sm ghost" type="button" @click="openPrimary">Edit</button>
                    </span>
                </li>
                <li class="rb-detail-row">
                    <span class="rb-detail-label">Flags</span>
                    <span class="rb-detail-value">
                        <span v-if="row.is_default" class="rb-pill">Default</span>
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
                <h2>Department roster</h2>
                <div class="rb-row-actions">
                    <button class="rb-btn sm ghost" type="button" @click="openRoster">Edit all</button>
                    <button class="rb-btn sm" type="button" @click="openAdd">Add</button>
                </div>
            </div>
            <table v-if="roster.length" class="rb-table">
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Assistant</th>
                        <th>Handles</th>
                        <th>Path</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="item in roster" :key="item.id">
                        <td class="rb-nowrap">{{ item.sort_order }}</td>
                        <td>
                            <strong>{{ item.label || item.name }}</strong>
                            <div v-if="item.label && item.label !== item.name" class="rb-muted">{{ item.name }}</div>
                            <span v-if="!item.is_active" class="rb-pill">Off</span>
                        </td>
                        <td class="rb-clip">{{ item.handles || '—' }}</td>
                        <td class="rb-clip">{{ item.default_path || '—' }}</td>
                        <td class="rb-row-actions">
                            <button class="rb-btn sm danger" type="button" @click="removeFromRoster(item.id)">Remove</button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-else class="rb-empty">No departments yet. Add assistants to the roster.</p>
        </section>
    </template>

    <FormModal v-if="showBasics" title="Edit orchestrator" @close="showBasics = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveBasics">
            <label>Name</label>
            <input v-model="basicsForm.name" class="rb-input" required autofocus>
            <label>Slug</label>
            <input v-model="basicsForm.slug" class="rb-input" required>
            <label>Description</label>
            <textarea v-model="basicsForm.description" class="rb-textarea" rows="3"></textarea>
            <label class="rb-switch" style="padding-left:0">
                <input v-model="basicsForm.is_default" type="checkbox"> Default front door
            </label>
            <label class="rb-switch" style="padding-left:0;margin-bottom:0.85rem">
                <input v-model="basicsForm.is_active" type="checkbox"> Active
            </label>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showPrimary" title="Primary assistant" @close="showPrimary = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="savePrimary">
            <label>Primary assistant</label>
            <select v-model="primaryForm.primary_assistant_id" class="rb-select">
                <option value="">None</option>
                <option v-for="a in assistants" :key="a.id" :value="String(a.id)">{{ a.name }}</option>
            </select>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showAdd" title="Add department" @close="showAdd = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="addToRoster">
            <label>Assistant</label>
            <select v-model="addForm.assistant_id" class="rb-select" required>
                <option disabled value="">Select…</option>
                <option v-for="a in availableToAdd" :key="a.id" :value="String(a.id)">{{ a.name }}</option>
            </select>
            <label>Label</label>
            <input v-model="addForm.label" class="rb-input" placeholder="Optional display name">
            <label>Handles</label>
            <textarea v-model="addForm.handles" class="rb-textarea" rows="2" placeholder="What this department covers"></textarea>
            <label>Default path</label>
            <input v-model="addForm.default_path" class="rb-input" placeholder="/admin/users">
            <button class="rb-btn" type="submit" :disabled="saving || !addForm.assistant_id">{{ saving ? 'Saving…' : 'Add' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showRoster" title="Edit roster" @close="showRoster = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveRosterEdits">
            <div v-for="(item, index) in rosterForm.rows" :key="item.assistant_id" style="border-bottom:1px solid var(--rb-border);padding-bottom:0.75rem;margin-bottom:0.75rem">
                <div class="rb-card-head" style="margin-bottom:0.35rem">
                    <strong>{{ item.name }}</strong>
                    <div class="rb-row-actions">
                        <button class="rb-btn sm ghost" type="button" @click="moveRoster(index, -1)">Up</button>
                        <button class="rb-btn sm ghost" type="button" @click="moveRoster(index, 1)">Down</button>
                    </div>
                </div>
                <label>Label</label>
                <input v-model="item.label" class="rb-input">
                <label>Handles</label>
                <textarea v-model="item.handles" class="rb-textarea" rows="2"></textarea>
                <label>Default path</label>
                <input v-model="item.default_path" class="rb-input">
                <label class="rb-switch" style="padding-left:0">
                    <input v-model="item.is_active" type="checkbox"> Active on roster
                </label>
            </div>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save roster' }}</button>
        </form>
    </FormModal>
</template>
