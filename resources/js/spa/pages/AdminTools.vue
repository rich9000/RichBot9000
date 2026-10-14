<script setup>
import { onMounted, reactive, ref, computed } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { api } from '../api/client';
import { filterRows, snippet, humanLabel } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';

const { loading, withLoad } = usePageLoad();
const router = useRouter();
const rows = ref([]);
const error = ref('');
const testId = ref('');
const testResult = ref('');
const q = ref('');
const showCreate = ref(false);
const form = reactive({
    name: '',
    description: '',
    strict: false,
    param_name: 'query',
    param_type: 'string',
    param_description: '',
    param_required: true,
});

async function load() {
    const data = await api.get('/tools');
    rows.value = Array.isArray(data) ? data : [];
}

onMounted(async () => {
    try { await withLoad(load); } catch (e) { error.value = e.message; }
});

const shown = computed(() => filterRows(rows.value, q.value, ['name', 'description', 'executor_class']));

async function create() {
    error.value = '';
    try {
        const created = await api.post('/tools', {
            name: form.name,
            description: form.description,
            strict: form.strict,
            parameters: [{
                name: form.param_name,
                type: form.param_type,
                description: form.param_description,
                required: form.param_required,
            }],
        });
        form.name = '';
        form.description = '';
        showCreate.value = false;
        const id = created.tool?.id || created.id;
        if (id) {
            router.push('/tools/' + id);
            return;
        }
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function remove(id) {
    if (!confirm('Delete this tool?')) return;
    try {
        await api.del(`/tools/${id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}

async function toggleApproval(row) {
    error.value = '';
    try {
        await api.put(`/tools/${row.id}`, { requires_approval: !row.requires_approval });
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function test(row) {
    error.value = '';
    testId.value = row.id;
    try {
        const data = await api.post(`/tools/${row.id}/test`, { parameters: {} });
        testResult.value = JSON.stringify(data, null, 2);
    } catch (e) {
        testResult.value = e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Tools</h1>
            <p class="rb-muted">Site catalog. Native handlers bind via <code>php artisan tools:check</code>.</p>
        </div>
        <button class="rb-btn" type="button" @click="showCreate = true">Create tool</button>
    </div>
    <p v-if="error && !showCreate" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search tools…">
    <FormModal v-if="showCreate" title="Create tool" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="create">
            <input v-model="form.name" class="rb-input" placeholder="Name" required autofocus>
            <textarea v-model="form.description" class="rb-textarea" placeholder="Description" required></textarea>
            <label class="rb-switch"><input v-model="form.strict" type="checkbox"> Strict</label>
            <input v-model="form.param_name" class="rb-input" placeholder="Parameter name">
            <input v-model="form.param_description" class="rb-input" placeholder="Parameter description">
            <button class="rb-btn" type="submit">Create</button>
        </form>
    </FormModal>
    <LoadingState v-if="loading" label="Loading tools…" />
    <div v-else class="rb-card">
        <table class="rb-table">
            <thead><tr><th>Name</th><th>Source</th><th>Gate</th><th>Handler</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in shown" :key="row.id">
                    <td>
                        <strong><RouterLink :to="'/tools/' + row.id + '?from=admin'">{{ row.name }}</RouterLink></strong>
                        <div class="rb-muted rb-clip">{{ snippet(row.description, 80) }}</div>
                    </td>
                    <td><span class="rb-pill">{{ row.source || 'native' }}</span></td>
                    <td>
                        <label class="rb-check">
                            <input type="checkbox" :checked="row.requires_approval" @change="toggleApproval(row)">
                            Approval
                        </label>
                    </td>
                    <td class="rb-clip">{{ humanLabel(row.executor_class) || '—' }}</td>
                    <td class="rb-row-actions">
                        <button class="rb-btn sm" type="button" @click="test(row)">Test</button>
                        <button class="rb-btn sm danger" type="button" @click="remove(row.id)">Delete</button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!shown.length" class="rb-empty">No tools.</p>
        <pre v-if="testResult" class="rb-debug">{{ testResult }}</pre>
    </div>
</template>
