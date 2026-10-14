<script setup>
import { onMounted, reactive, ref, computed, watch } from 'vue';
import { RouterLink, useRouter } from 'vue-router';
import { api } from '../api/client';
import { asList, contactName, filterRows, formatPhone, initials } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';
import { useEasyModeStore } from '../stores/easyMode';

const router = useRouter();
const { loading, withLoad } = usePageLoad();
const easy = useEasyModeStore();
const rows = ref([]);
const groups = ref([]);
const error = ref('');
const q = ref('');
const groupFilter = ref(0);
const showCreate = ref(false);
const showGroup = ref(false);
const editing = ref(null);
const form = reactive({ name: '', email: '', phone: '', group_ids: [] });
const editForm = reactive({ name: '', email: '', phone: '' });
const groupForm = reactive({ name: '', description: '' });

async function load() {
    const [data, groupData] = await Promise.all([
        api.get('/contacts'),
        api.get('/contact-groups'),
    ]);
    rows.value = asList(data, ['data', 'contacts']);
    groups.value = Array.isArray(groupData) ? groupData : [];
}

onMounted(async () => {
    try {
        await withLoad(load);
    } catch (e) {
        error.value = e.message;
    }
});

watch(() => easy.revision, () => {
    load().catch((e) => { error.value = e.message; });
});

function groupNames(row) {
    return (row.groups || []).map((item) => item.name).filter(Boolean);
}

function openCreate() {
    error.value = '';
    form.name = '';
    form.email = '';
    form.phone = '';
    form.group_ids = [];
    showCreate.value = true;
}

function openEdit(row) {
    error.value = '';
    editing.value = row;
    editForm.name = contactName(row) === 'Unnamed contact' ? '' : contactName(row);
    if (editForm.name === (row.email || row.phone)) {
        editForm.name = row.name || '';
    }
    editForm.email = row.email || '';
    editForm.phone = row.phone || '';
}

function openGroup() {
    error.value = '';
    groupForm.name = '';
    groupForm.description = '';
    showGroup.value = true;
}

async function saveEdit() {
    error.value = '';
    try {
        await api.put(`/contacts/${editing.value.id}`, { ...editForm });
        editing.value = null;
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : e.message;
    }
}

async function remove(row) {
    const label = contactName(row);
    if (!confirm(`Delete ${label}? This cannot be undone.`)) {
        return;
    }
    try {
        await api.del(`/contacts/${row.id}`);
        await load();
    } catch (e) {
        error.value = e.message;
    }
}

async function create() {
    error.value = '';
    try {
        const created = await api.post('/contacts', {
            name: form.name,
            email: form.email,
            phone: form.phone,
            group_ids: form.group_ids.map(Number),
        });
        showCreate.value = false;
        router.push('/contacts/' + created.id);
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : e.message;
    }
}

async function createGroup() {
    error.value = '';
    try {
        await api.post('/contact-groups', {
            name: groupForm.name,
            description: groupForm.description,
        });
        showGroup.value = false;
        await load();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : e.message;
    }
}

async function removeGroup(row) {
    if (!confirm(`Delete group “${row.name}”? Contacts stay in the directory.`)) {
        return;
    }
    try {
        await api.del(`/contact-groups/${row.id}`);
        if (groupFilter.value === row.id) {
            groupFilter.value = 0;
        }
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

function toggleFormGroup(id) {
    const next = Number(id);
    const idx = form.group_ids.indexOf(next);
    if (idx >= 0) {
        form.group_ids.splice(idx, 1);
    } else {
        form.group_ids.push(next);
    }
}

const filtered = computed(() => {
    let list = filterRows(rows.value, q.value, ['name', 'email', 'phone', 'group_names']);
    if (groupFilter.value) {
        list = list.filter((row) => (row.groups || []).some((item) => Number(item.id) === Number(groupFilter.value)));
    }
    return list;
});
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Contacts</h1>
            <p class="rb-muted">{{ filtered.length }} of {{ rows.length }}. Put people in groups, then open one to edit email, phone, or start an opt-in call.</p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn ghost" type="button" @click="openGroup">Groups</button>
            <button class="rb-btn" type="button" @click="openCreate">Add contact</button>
        </div>
    </div>
    <p v-if="error && !showCreate && !editing && !showGroup" class="rb-error">{{ error }}</p>
    <input v-model="q" class="rb-search" placeholder="Search name, email, phone, group…">
    <div v-if="groups.length" class="rb-filter-pills">
        <button class="rb-pill" :class="{ on: !groupFilter }" type="button" @click="groupFilter = 0">All</button>
        <button
            v-for="group in groups"
            :key="group.id"
            class="rb-pill"
            :class="{ on: groupFilter === group.id }"
            type="button"
            @click="groupFilter = groupFilter === group.id ? 0 : group.id"
        >{{ group.name }} ({{ group.contact_count ?? 0 }})</button>
    </div>
    <FormModal v-if="showCreate" title="Add contact" @close="showCreate = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="create">
            <label class="rb-req">Name</label>
            <input v-model="form.name" class="rb-input" placeholder="Name" required autofocus>
            <label>Email</label>
            <input v-model="form.email" class="rb-input" placeholder="Email" type="email">
            <label>Phone</label>
            <input v-model="form.phone" class="rb-input" placeholder="Phone">
            <label v-if="groups.length">Groups</label>
            <div v-if="groups.length" class="rb-check-list">
                <label v-for="group in groups" :key="group.id">
                    <input type="checkbox" :checked="form.group_ids.includes(group.id)" @change="toggleFormGroup(group.id)">
                    {{ group.name }}
                </label>
            </div>
            <p class="rb-muted">Email or phone is required.</p>
            <button class="rb-btn" type="submit">Add contact</button>
        </form>
    </FormModal>
    <FormModal v-if="showGroup" title="Groups" @close="showGroup = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <ul v-if="groups.length" class="rb-help-list">
            <li v-for="group in groups" :key="group.id">
                {{ group.name }}
                <span class="rb-muted">({{ group.contact_count ?? 0 }})</span>
                <button class="rb-btn sm ghost" type="button" @click="removeGroup(group)">Delete</button>
            </li>
        </ul>
        <p v-else class="rb-muted">No groups yet.</p>
        <form @submit.prevent="createGroup">
            <label class="rb-req">New group</label>
            <input v-model="groupForm.name" class="rb-input" placeholder="VIP" required>
            <label>Description</label>
            <textarea v-model="groupForm.description" class="rb-textarea" placeholder="Optional"></textarea>
            <button class="rb-btn" type="submit">Create group</button>
        </form>
    </FormModal>
    <FormModal v-if="editing" title="Edit contact" @close="editing = null">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="saveEdit">
            <label class="rb-req">Name</label>
            <input v-model="editForm.name" class="rb-input" placeholder="Name" required autofocus>
            <label>Email</label>
            <input v-model="editForm.email" class="rb-input" placeholder="Email" type="email">
            <label>Phone</label>
            <input v-model="editForm.phone" class="rb-input" placeholder="Phone">
            <button class="rb-btn" type="submit">Save contact</button>
        </form>
    </FormModal>
    <LoadingState v-if="loading" label="Loading contacts…" />
    <div v-else class="rb-card">
        <table class="rb-table stack">
            <thead><tr><th>Name</th><th>Email</th><th>Phone</th><th>Groups</th><th></th></tr></thead>
            <tbody>
                <tr v-for="row in filtered" :key="row.id">
                    <td data-label="Name">
                        <span class="rb-avatar" aria-hidden="true">{{ initials(contactName(row)) }}</span>
                        <RouterLink :to="'/contacts/' + row.id">{{ contactName(row) }}</RouterLink>
                    </td>
                    <td data-label="Email" class="rb-clip-cell" :title="row.email || ''">{{ row.email || '—' }}</td>
                    <td data-label="Phone" class="rb-nowrap">{{ formatPhone(row.phone) || '—' }}</td>
                    <td data-label="Groups">
                        <div v-if="groupNames(row).length" class="rb-pills">
                            <span v-for="name in groupNames(row)" :key="name" class="rb-pill">{{ name }}</span>
                        </div>
                        <span v-else class="rb-muted">—</span>
                    </td>
                    <td class="rb-row-actions">
                        <RouterLink class="rb-btn sm ghost" :to="'/contacts/' + row.id">Open</RouterLink>
                        <button class="rb-btn sm danger" type="button" @click="remove(row)">Delete</button>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="!filtered.length" class="rb-empty">{{ q || groupFilter ? 'No contacts match.' : 'No contacts yet.' }}</p>
    </div>
</template>
