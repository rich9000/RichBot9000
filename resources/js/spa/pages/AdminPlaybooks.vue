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
const error = ref('');
const q = ref('');
const showCreate = ref(false);
const form = reactive({
    name: '',
    slug: '',
    description: '',
    match_hints: '',
    is_active: true,
});

async function load() {
    const data = await api.get('/admin/playbooks');
    rows.value = data.playbooks || [];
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
        const created = await api.post('/admin/playbooks', {
            name: form.name,
            slug: form.slug || null,
            description: form.description || null,
            match_hints: form.match_hints,
            is_active: form.is_active,
        });
        showCreate.value = false;
        form.name = '';
        form.slug = '';
        form.description = '';
        form.match_hints = '';
        form.is_active = true;
        const id = created.playbook?.id;
        if (id) {
            router.push(`/admin/playbooks/${id}`);
            return;
        }
        await load();
    } catch (e) {
        error.value = e.data?.message || e.data?.error || e.message;
    }
}

async function remove(row) {
    if (row.is_system) {
        return;
    }
    if (!confirm('Delete this playbook?')) {
        return;
    }
    try {
        await api.del(`/admin/playbooks/${row.id}`);
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Playbooks</h1>
            <p class="rb-muted">Recipes Site Manager expands into a conversation job (task list).</p>
        </div>
        <button class="rb-btn" type="button" @click="showCreate = true">New playbook</button>
    </div>

    <p v-if="error" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading playbooks…" />
    <template v-else>
        <input v-model="q" class="rb-search" placeholder="Search playbooks…">
        <section class="rb-card">
            <table class="rb-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Steps</th>
                        <th>Flags</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in shown" :key="row.id">
                        <td>
                            <RouterLink :to="`/admin/playbooks/${row.id}`">{{ row.name }}</RouterLink>
                            <div class="rb-muted">{{ row.slug }}</div>
                        </td>
                        <td>{{ row.steps_count ?? 0 }}</td>
                        <td>
                            <span v-if="row.is_system" class="rb-pill">System</span>
                            <span v-if="!row.is_active" class="rb-pill">Inactive</span>
                            <span v-if="row.is_active && !row.is_system" class="rb-muted">Active</span>
                        </td>
                        <td class="rb-row-actions">
                            <RouterLink class="rb-btn sm ghost" :to="`/admin/playbooks/${row.id}`">Open</RouterLink>
                            <button
                                v-if="!row.is_system"
                                class="rb-btn sm danger"
                                type="button"
                                @click="remove(row)"
                            >Delete</button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!shown.length" class="rb-empty">No playbooks yet.</p>
        </section>
    </template>

    <FormModal v-if="showCreate" title="New playbook" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="create">
            <label>Name</label>
            <input v-model="form.name" class="rb-input" required autofocus>
            <label>Slug</label>
            <input v-model="form.slug" class="rb-input" placeholder="optional">
            <label>Description</label>
            <textarea v-model="form.description" class="rb-textarea" rows="3"></textarea>
            <label>Match hints</label>
            <input v-model="form.match_hints" class="rb-input" placeholder="survey, send it to, call them">
            <label class="rb-switch" style="padding-left:0;margin-bottom:0.85rem">
                <input v-model="form.is_active" type="checkbox"> Active
            </label>
            <button class="rb-btn" type="submit">Create</button>
        </form>
    </FormModal>
</template>
