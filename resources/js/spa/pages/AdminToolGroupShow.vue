<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { snippet } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { useEasyModeStore } from '../stores/easyMode';

const route = useRoute();
const router = useRouter();
const easy = useEasyModeStore();

const row = ref(null);
const tools = ref([]);
const users = ref([]);
const error = ref('');
const loading = ref(true);
const saving = ref(false);
const showName = ref(false);
const showTools = ref(false);
const showUsers = ref(false);
const nameForm = reactive({ name: '', description: '' });
const toolForm = reactive({ tool_ids: [] });
const userForm = reactive({ user_ids: [] });

async function load() {
    const [group, catalog, people] = await Promise.all([
        api.get(`/tool-groups/${route.params.id}`),
        api.get('/tools'),
        api.get('/admin/catalog/users').catch(() => []),
    ]);
    row.value = group;
    tools.value = Array.isArray(catalog) ? catalog : [];
    users.value = Array.isArray(people) ? people : [];
    easy.setTitle(group.name || '');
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
    if (route.params.id) {
        load().catch((e) => { error.value = e.data?.message || e.message; });
    }
});
watch(() => String(route.params.id || ''), () => {
    if (route.params.id) {
        load().catch((e) => { error.value = e.data?.message || e.message; });
    }
});

const toolNames = computed(() => (row.value?.tools || []).map((tool) => tool.name).join(', ') || 'None');
const userNames = computed(() => (row.value?.users || []).map((user) => user.name).join(', ') || 'None');

function openName() {
    nameForm.name = row.value?.name || '';
    nameForm.description = row.value?.description || '';
    showName.value = true;
}
function openTools() {
    toolForm.tool_ids = (row.value?.tools || []).map((tool) => tool.id);
    showTools.value = true;
}
function openUsers() {
    userForm.user_ids = (row.value?.users || []).map((user) => user.id);
    showUsers.value = true;
}

async function saveGroup(payload, close) {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/tool-groups/${row.value.id}`, {
            name: payload.name ?? row.value.name,
            description: payload.description ?? row.value.description,
            tool_ids: payload.tool_ids ?? (row.value.tools || []).map((tool) => tool.id),
        });
        await load();
        close();
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function saveUsers() {
    error.value = '';
    saving.value = true;
    try {
        await api.put(`/tool-groups/${row.value.id}/users`, { user_ids: userForm.user_ids });
        await load();
        showUsers.value = false;
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        saving.value = false;
    }
}

async function removeRow() {
    if (!confirm(`Delete group “${row.value.name}”?`)) {
        return;
    }
    try {
        await api.del(`/tool-groups/${row.value.id}`);
        router.push('/admin/tool-groups');
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/admin/tool-groups">Tool Groups</RouterLink>
            <h1>{{ row?.name || 'Tool group' }}</h1>
            <p class="rb-muted">{{ row?.description || 'Tools in this group, and which users get them.' }}</p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn danger" type="button" :disabled="!row" @click="removeRow">Delete</button>
        </div>
    </div>
    <p v-if="error && !showName && !showTools && !showUsers" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading tool group…" />
    <template v-if="row && !loading">
        <div class="rb-stats">
            <button class="rb-stat" type="button" @click="openName">
                <span class="rb-muted">Name</span>
                <strong class="rb-stat-name">{{ row.name }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openName">
                <span class="rb-muted">Notes</span>
                <strong class="rb-stat-name">{{ snippet(row.description, 40) || 'Not set' }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openTools">
                <span class="rb-muted">Tools</span>
                <strong>{{ row.tools?.length || 0 }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openUsers">
                <span class="rb-muted">Users</span>
                <strong>{{ row.users?.length || 0 }}</strong>
            </button>
        </div>
        <div class="rb-grid">
            <section class="rb-card">
                <div class="rb-card-head">
                    <h2>Tools</h2>
                    <button class="rb-btn sm ghost" type="button" @click="openTools">Edit</button>
                </div>
                <p>{{ toolNames }}</p>
            </section>
            <section class="rb-card">
                <div class="rb-card-head">
                    <h2>Users</h2>
                    <button class="rb-btn sm ghost" type="button" @click="openUsers">Edit</button>
                </div>
                <p>{{ userNames }}</p>
            </section>
        </div>
    </template>
    <FormModal v-if="showName" title="Name" @close="showName = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveGroup({ name: nameForm.name, description: nameForm.description }, () => { showName = false; })">
            <input v-model="nameForm.name" class="rb-input" required autofocus>
            <textarea v-model="nameForm.description" class="rb-textarea"></textarea>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
    <FormModal v-if="showTools" title="Tools" @close="showTools = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveGroup({ tool_ids: toolForm.tool_ids }, () => { showTools = false; })">
            <div class="rb-check-list">
                <label v-for="tool in tools" :key="tool.id" class="rb-switch">
                    <input v-model="toolForm.tool_ids" type="checkbox" :value="tool.id"> {{ tool.name }}
                </label>
            </div>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
    <FormModal v-if="showUsers" title="Users" @close="showUsers = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveUsers">
            <div class="rb-check-list">
                <label v-for="user in users" :key="user.id" class="rb-switch">
                    <input v-model="userForm.user_ids" type="checkbox" :value="user.id"> {{ user.name }}
                </label>
            </div>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>
</template>
