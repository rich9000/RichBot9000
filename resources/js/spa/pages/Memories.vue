<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { api } from '../api/client';
import { asList, relativeTime, snippet } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { useSessionStore } from '../stores/session';
import { usePageLoad } from '../usePageLoad';

const session = useSessionStore();
const { loading, withLoad } = usePageLoad();
const rows = ref([]);
const assistants = ref([]);
const myAssistants = ref([]);
const accounts = ref([]);
const account = ref(null);
const error = ref('');
const q = ref('');
const searchIn = ref('both');
const scope = ref('all');
const accountId = ref('');
const page = ref(1);
const lastPage = ref(1);
const total = ref(0);
const showForm = ref(false);
const editing = ref(null);
const saving = ref(false);
const form = reactive({ name: '', value: '', assistant_id: '' });
const viewing = ref(null);

const scopeOptions = computed(() => [
    { value: 'all', label: 'All scopes' },
    { value: 'account', label: 'Account (shared)' },
    { value: 'assistant', label: 'Any assistant' },
    ...assistants.value.map((a) => ({ value: 'a:' + a.id, label: a.name })),
]);

async function load() {
    const params = new URLSearchParams({ page: String(page.value), per_page: '25', in: searchIn.value });
    if (q.value.trim()) {
        params.set('q', q.value.trim());
    }
    if (scope.value.startsWith('a:')) {
        params.set('assistant_id', scope.value.slice(2));
    } else {
        params.set('scope', scope.value);
    }
    if (accountId.value) {
        params.set('user_id', accountId.value);
    }
    const data = await api.get('/memories?' + params.toString());
    rows.value = asList(data, ['memories']);
    assistants.value = Array.isArray(data.assistants) ? data.assistants : [];
    account.value = data.account || null;
    total.value = data.pagination?.total || 0;
    lastPage.value = data.pagination?.last_page || 1;
    page.value = data.pagination?.current_page || page.value;
}

async function refresh() {
    error.value = '';
    try {
        await withLoad(load);
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

onMounted(async () => {
    await refresh();
    try {
        myAssistants.value = asList(await api.get('/me/assistants?picker=1'), ['assistants']);
    } catch {
        myAssistants.value = [];
    }
    if (session.isAdmin) {
        try {
            accounts.value = asList(await api.get('/admin/catalog/users'), ['users']);
        } catch {
            accounts.value = [];
        }
    }
});

let timer = null;
watch(q, () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
        page.value = 1;
        refresh();
    }, 300);
});
watch([searchIn, scope, accountId], () => {
    page.value = 1;
    refresh();
});

function go(next) {
    page.value = Math.min(lastPage.value, Math.max(1, next));
    refresh();
}

function openCreate() {
    editing.value = null;
    form.name = '';
    form.value = '';
    form.assistant_id = '';
    error.value = '';
    showForm.value = true;
}

function openEdit(row) {
    editing.value = row;
    form.name = row.name;
    form.value = row.value;
    form.assistant_id = row.assistant ? String(row.assistant.id) : '';
    error.value = '';
    showForm.value = true;
}

async function save() {
    error.value = '';
    saving.value = true;
    try {
        if (editing.value) {
            await api.put('/memories/' + editing.value.id, { name: form.name.trim(), value: form.value });
        } else {
            await api.post('/memories', {
                name: form.name.trim(),
                value: form.value,
                assistant_id: form.assistant_id ? Number(form.assistant_id) : null,
                user_id: accountId.value ? Number(accountId.value) : null,
            });
        }
        showForm.value = false;
        await refresh();
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        saving.value = false;
    }
}

async function remove(row) {
    if (!window.confirm(`Forget "${row.name}"? Assistants will no longer recall it.`)) {
        return;
    }
    try {
        await api.del('/memories/' + row.id);
        if (rows.value.length === 1 && page.value > 1) {
            page.value -= 1;
        }
        await refresh();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

function scopeText(row) {
    return row.assistant ? row.assistant.name : 'Account';
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Memories</h1>
            <p class="rb-muted">
                Facts assistants saved to recall in later conversations, newest first.
                Account memories are shared by every assistant; assistant memories belong to one.
                <template v-if="account"> Showing {{ account.name }}{{ total ? ` · ${total} saved` : '' }}.</template>
            </p>
        </div>
        <button class="rb-btn" type="button" @click="openCreate">New memory</button>
    </div>
    <p v-if="error && !showForm" class="rb-error">{{ error }}</p>
    <div class="rb-toolbar" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        <input v-model="q" class="rb-search" style="flex:1;min-width:220px" placeholder="Search… use * as a wildcard, e.g. customer.*.phone">
        <select v-model="searchIn" class="rb-select" style="width:auto">
            <option value="both">Name and value</option>
            <option value="name">Name only</option>
            <option value="value">Value only</option>
        </select>
        <select v-model="scope" class="rb-select" style="width:auto">
            <option v-for="opt in scopeOptions" :key="opt.value" :value="opt.value">{{ opt.label }}</option>
        </select>
        <select v-if="session.isAdmin && accounts.length" v-model="accountId" class="rb-select" style="width:auto" title="Account">
            <option value="">My account</option>
            <option v-for="user in accounts" :key="user.id" :value="String(user.id)">{{ user.name }}</option>
        </select>
    </div>

    <FormModal v-if="showForm" :title="editing ? 'Edit memory' : 'New memory'" @close="showForm = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="save">
            <label class="rb-req">Name</label>
            <input v-model="form.name" class="rb-input" required maxlength="191" placeholder="customer.ethan.phone">
            <label class="rb-req">Value</label>
            <textarea v-model="form.value" class="rb-textarea" required maxlength="20000"></textarea>
            <template v-if="!editing">
                <label>Scope</label>
                <select v-model="form.assistant_id" class="rb-select">
                    <option value="">Account (every assistant)</option>
                    <option v-for="a in myAssistants" :key="a.id" :value="String(a.id)">Only {{ a.name }}</option>
                </select>
            </template>
            <p v-else class="rb-muted">Scope: {{ scopeText(editing) }}</p>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save memory' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="viewing" :title="viewing.name" @close="viewing = null">
        <p class="rb-muted">{{ scopeText(viewing) }}<template v-if="viewing.saved_by"> · saved by {{ viewing.saved_by }}</template> · {{ relativeTime(viewing.updated_at) }}</p>
        <pre style="white-space:pre-wrap;word-break:break-word">{{ viewing.value }}</pre>
    </FormModal>

    <LoadingState v-if="loading" label="Loading memories…" />
    <div v-else class="rb-card">
        <table class="rb-table">
            <thead><tr><th>Name</th><th>Value</th><th>Scope</th><th>Saved by</th><th>Updated</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in rows" :key="row.id">
                    <td><a href="#" @click.prevent="viewing = row"><strong>{{ row.name }}</strong></a></td>
                    <td class="rb-muted">{{ snippet(row.value, 120) }}</td>
                    <td>{{ scopeText(row) }}</td>
                    <td class="rb-muted">{{ row.saved_by || '—' }}</td>
                    <td class="rb-muted">{{ relativeTime(row.updated_at) }}</td>
                    <td class="rb-row-actions">
                        <button class="rb-btn sm ghost" type="button" @click="openEdit(row)">Edit</button>
                        <button class="rb-btn sm danger" type="button" @click="remove(row)">Delete</button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!rows.length" class="rb-empty">{{ q ? 'No memories match.' : 'Nothing remembered yet. Assistants save memories with memory_save, or add one here.' }}</p>
        <div v-if="lastPage > 1" class="rb-pager">
            <button class="rb-btn sm ghost" type="button" :disabled="page <= 1" @click="go(page - 1)">Previous</button>
            <span class="rb-muted">Page {{ page }} of {{ lastPage }}</span>
            <button class="rb-btn sm ghost" type="button" :disabled="page >= lastPage" @click="go(page + 1)">Next</button>
        </div>
    </div>
</template>
