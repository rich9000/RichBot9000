<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { api } from '../api/client';
import { filterRows } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';

const { loading, withLoad } = usePageLoad();
const router = useRouter();
const rows = ref([]);
const assistants = ref([]);
const error = ref('');
const q = ref('');
const showCreate = ref(false);
const form = reactive({
    name: '',
    description: '',
    primary_assistant_id: '',
    is_default: false,
    is_active: true,
});

async function load() {
    const [orch, catalog] = await Promise.all([
        api.get('/admin/orchestrators'),
        api.get('/admin/catalog/assistants').catch(() => api.get('/me/assistants')),
    ]);
    rows.value = orch.orchestrators || [];
    assistants.value = catalog.assistants || [];
    if (!form.primary_assistant_id && assistants.value[0]) {
        form.primary_assistant_id = String(assistants.value[0].id);
    }
}

onMounted(async () => {
    try {
        await withLoad(load);
    } catch (e) {
        error.value = e.message;
    }
});

const shown = computed(() => filterRows(rows.value, q.value, ['name', 'slug', 'description']));

async function create() {
    error.value = '';
    try {
        const created = await api.post('/admin/orchestrators', {
            name: form.name,
            description: form.description || null,
            primary_assistant_id: form.primary_assistant_id ? Number(form.primary_assistant_id) : null,
            is_default: form.is_default,
            is_active: form.is_active,
        });
        showCreate.value = false;
        form.name = '';
        form.description = '';
        form.is_default = false;
        form.is_active = true;
        const id = created.orchestrator?.id;
        if (id) {
            router.push(`/admin/orchestrators/${id}`);
            return;
        }
        await load();
    } catch (e) {
        error.value = e.data?.message || e.data?.error || e.message;
    }
}

async function remove(id) {
    if (!confirm('Delete this orchestrator?')) {
        return;
    }
    try {
        await api.del(`/admin/orchestrators/${id}`);
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Orchestrators</h1>
            <p class="rb-muted">Front-desk routers with a primary assistant and department roster.</p>
        </div>
        <button class="rb-btn" type="button" @click="showCreate = true">New orchestrator</button>
    </div>

    <p v-if="error" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading orchestrators…" />
    <template v-else>
        <input v-model="q" class="rb-search" placeholder="Search orchestrators…">
        <section class="rb-card">
            <table class="rb-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Primary</th>
                        <th>Roster</th>
                        <th>Flags</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in shown" :key="row.id">
                        <td>
                            <RouterLink :to="`/admin/orchestrators/${row.id}`">{{ row.name }}</RouterLink>
                            <div class="rb-muted">{{ row.slug }}</div>
                        </td>
                        <td>{{ row.primary_assistant?.name || '—' }}</td>
                        <td>{{ row.assistants_count ?? 0 }}</td>
                        <td>
                            <span v-if="row.is_default" class="rb-pill">Default</span>
                            <span v-if="!row.is_active" class="rb-pill">Inactive</span>
                            <span v-if="row.is_active && !row.is_default" class="rb-muted">Active</span>
                        </td>
                        <td class="rb-row-actions">
                            <RouterLink class="rb-btn sm ghost" :to="`/admin/orchestrators/${row.id}`">Open</RouterLink>
                            <button class="rb-btn sm danger" type="button" @click="remove(row.id)">Delete</button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!shown.length" class="rb-empty">No orchestrators yet.</p>
        </section>
    </template>

    <FormModal v-if="showCreate" title="New orchestrator" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="create">
            <label>Name</label>
            <input v-model="form.name" class="rb-input" required autofocus>
            <label>Description</label>
            <textarea v-model="form.description" class="rb-textarea" rows="3"></textarea>
            <label>Primary assistant</label>
            <select v-model="form.primary_assistant_id" class="rb-select">
                <option value="">None</option>
                <option v-for="a in assistants" :key="a.id" :value="String(a.id)">{{ a.name }}</option>
            </select>
            <label class="rb-switch" style="padding-left:0">
                <input v-model="form.is_default" type="checkbox"> Default front door
            </label>
            <label class="rb-switch" style="padding-left:0;margin-bottom:0.85rem">
                <input v-model="form.is_active" type="checkbox"> Active
            </label>
            <button class="rb-btn" type="submit">Create</button>
        </form>
    </FormModal>
</template>
