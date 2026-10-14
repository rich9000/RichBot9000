<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { api } from '../api/client';
import { filterRows, relativeTime, snippet } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';
import { useEasyModeStore } from '../stores/easyMode';
import { useSessionStore } from '../stores/session';

const router = useRouter();
const session = useSessionStore();
const easy = useEasyModeStore();
const { loading, withLoad } = usePageLoad();
const rows = ref([]);
const roles = ref([]);
const sqlRows = ref([]);
const cliRows = ref([]);
const fileRows = ref([]);
const error = ref('');
const q = ref('');
const showCreate = ref(false);
const saving = ref(false);
const form = reactive({
    name: '',
    email: '',
    password: '',
    phone_number: '',
    role_ids: [],
});

async function load() {
    const [users, roleList, sql, cli, files] = await Promise.all([
        api.get('/users'),
        api.get('/roles'),
        api.get('/sql-requests').catch(() => []),
        api.get('/cli-requests').catch(() => []),
        api.get('/file-change-requests').catch(() => []),
    ]);
    rows.value = Array.isArray(users) ? users : (users.data || []);
    roles.value = Array.isArray(roleList) ? roleList : [];
    sqlRows.value = Array.isArray(sql) ? sql : [];
    cliRows.value = Array.isArray(cli) ? cli : [];
    fileRows.value = Array.isArray(files) ? files : [];
    if (!form.role_ids.length) {
        const userRole = roles.value.find((role) => String(role.name).toLowerCase() === 'user');
        if (userRole) {
            form.role_ids = [userRole.id];
        }
    }
}

onMounted(async () => {
    try { await withLoad(load); } catch (e) { error.value = e.message; }
});
watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.message; });
});

const shown = computed(() => filterRows(rows.value, q.value, ['name', 'email', 'phone_number']));

function roleNames(row) {
    return (row.roles || []).map((role) => role.name).join(', ') || 'none';
}

async function create() {
    error.value = '';
    saving.value = true;
    try {
        const data = await api.post('/users', {
            name: form.name,
            email: form.email,
            password: form.password,
            phone_number: form.phone_number || null,
            roles: form.role_ids,
        });
        const id = data.user?.id || data.id;
        showCreate.value = false;
        form.name = '';
        form.email = '';
        form.password = '';
        form.phone_number = '';
        if (id) {
            router.push('/admin/users/' + id);
            return;
        }
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function remove(row) {
    if ((intId(row.id) === intId(session.user?.id))) {
        error.value = 'You cannot delete your own account from here.';
        return;
    }
    if (!confirm(`Delete user “${row.name}”?`)) {
        return;
    }
    try {
        await api.del(`/users/${row.id}`);
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

function intId(value) {
    return Number(value) || 0;
}

async function decide(kind, id, action) {
    error.value = '';
    try {
        if (kind === 'file') {
            await api.post(`/file-change-requests/${id}/${action}`, {});
        } else {
            await api.patch(`/${kind}-requests/${action}/${id}`, {});
        }
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Users</h1>
            <p class="rb-muted">Accounts, roles, and pending SQL / CLI / file-change approvals.</p>
        </div>
        <button class="rb-btn" type="button" @click="showCreate = true">Add user</button>
    </div>
    <p v-if="error && !showCreate" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search users…">
    <LoadingState v-if="loading" label="Loading users…" />
    <template v-else>
        <div class="rb-card">
            <table class="rb-table">
                <thead><tr><th>User</th><th>Roles</th><th>Joined</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="row in shown" :key="row.id">
                        <td>
                            <strong><RouterLink :to="'/admin/users/' + row.id">{{ row.name }}</RouterLink></strong>
                            <div class="rb-muted">{{ row.email }}</div>
                        </td>
                        <td><span class="rb-pill">{{ roleNames(row) }}</span></td>
                        <td class="rb-nowrap">{{ relativeTime(row.created_at) }}</td>
                        <td class="rb-row-actions">
                            <RouterLink class="rb-btn sm ghost" :to="'/admin/users/' + row.id">Open</RouterLink>
                            <button class="rb-btn sm danger" type="button" @click="remove(row)">Delete</button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!shown.length" class="rb-empty">{{ q ? 'No users match.' : 'No users.' }}</p>
        </div>

        <div class="rb-grid">
            <section class="rb-card">
                <div class="rb-card-head"><h2>Pending SQL</h2></div>
                <table v-if="sqlRows.length" class="rb-table">
                    <thead><tr><th>Query</th><th></th></tr></thead>
                    <tbody>
                        <tr v-for="row in sqlRows" :key="'sql'+row.id">
                            <td><code class="rb-clip">{{ snippet(row.sql_query, 90) }}</code></td>
                            <td class="rb-row-actions">
                                <button class="rb-btn sm" type="button" @click="decide('sql', row.id, 'approve')">Approve</button>
                                <button class="rb-btn sm danger" type="button" @click="decide('sql', row.id, 'reject')">Reject</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <p v-else class="rb-empty">No pending SQL.</p>
            </section>
            <section class="rb-card">
                <div class="rb-card-head"><h2>Pending CLI</h2></div>
                <table v-if="cliRows.length" class="rb-table">
                    <thead><tr><th>Command</th><th></th></tr></thead>
                    <tbody>
                        <tr v-for="row in cliRows" :key="'cli'+row.id">
                            <td><code class="rb-clip">{{ snippet(row.command, 90) }}</code></td>
                            <td class="rb-row-actions">
                                <button class="rb-btn sm" type="button" @click="decide('cli', row.id, 'approve')">Approve</button>
                                <button class="rb-btn sm danger" type="button" @click="decide('cli', row.id, 'reject')">Reject</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <p v-else class="rb-empty">No pending CLI.</p>
            </section>
            <section class="rb-card">
                <div class="rb-card-head"><h2>Pending file changes</h2></div>
                <table v-if="fileRows.length" class="rb-table">
                    <thead><tr><th>Path</th><th></th></tr></thead>
                    <tbody>
                        <tr v-for="row in fileRows" :key="'file'+row.id">
                            <td><code class="rb-clip">{{ snippet(row.file_path, 90) }}</code></td>
                            <td class="rb-row-actions">
                                <button class="rb-btn sm" type="button" @click="decide('file', row.id, 'approve')">Approve</button>
                                <button class="rb-btn sm danger" type="button" @click="decide('file', row.id, 'reject')">Reject</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
                <p v-else class="rb-empty">No pending file changes.</p>
            </section>
        </div>
    </template>
    <FormModal v-if="showCreate" title="Add user" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="create">
            <input v-model="form.name" class="rb-input" placeholder="Name" required autofocus>
            <input v-model="form.email" class="rb-input" type="email" placeholder="Email" required>
            <input v-model="form.password" class="rb-input" type="password" placeholder="Password" required minlength="8">
            <input v-model="form.phone_number" class="rb-input" placeholder="Phone (optional)">
            <p class="rb-muted">Roles</p>
            <div class="rb-check-list">
                <label v-for="role in roles" :key="role.id" class="rb-switch">
                    <input v-model="form.role_ids" type="checkbox" :value="role.id"> {{ role.name }}
                </label>
            </div>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Creating…' : 'Create' }}</button>
        </form>
    </FormModal>
</template>
