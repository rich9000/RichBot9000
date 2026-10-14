<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { relativeTime, snippet } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { useEasyModeStore } from '../stores/easyMode';

const route = useRoute();
const router = useRouter();
const easy = useEasyModeStore();

const project = ref(null);
const error = ref('');
const loading = ref(true);
const saving = ref(false);
const tab = ref('tasks');
const showName = ref(false);
const showDescription = ref(false);
const showDescriptionInfo = ref(false);
const showTask = ref(false);
const editingTask = ref(null);

const nameForm = reactive({ name: '' });
const descriptionForm = reactive({ description: '' });
const taskForm = reactive({ title: '', description: '', status: 'open' });

const tasks = computed(() => project.value?.tasks || []);
const openCount = computed(() => tasks.value.filter((row) => (row.status || 'open') !== 'done').length);
const doneCount = computed(() => tasks.value.filter((row) => row.status === 'done').length);

async function load() {
    const data = await api.get(`/projects/${route.params.id}`);
    project.value = data;
    easy.setTitle(data.name || '');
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
    if (!route.params.id) {
        return;
    }
    load().catch((e) => { error.value = e.data?.message || e.message; });
});

watch(() => String(route.params.id || ''), () => {
    if (!route.params.id) {
        return;
    }
    load().catch((e) => { error.value = e.data?.message || e.message; });
});

function openName() {
    nameForm.name = project.value?.name || '';
    showName.value = true;
}

function openDescription() {
    descriptionForm.description = project.value?.description || '';
    showDescription.value = true;
}

function openNewTask() {
    editingTask.value = null;
    taskForm.title = '';
    taskForm.description = '';
    taskForm.status = 'open';
    showTask.value = true;
}

function openTask(row) {
    editingTask.value = row;
    taskForm.title = row.title || '';
    taskForm.description = row.description || '';
    taskForm.status = row.status === 'done' ? 'done' : 'open';
    showTask.value = true;
}

async function saveName() {
    error.value = '';
    saving.value = true;
    try {
        project.value = await api.put(`/projects/${project.value.id}`, {
            name: nameForm.name,
            description: project.value.description || '',
        });
        await load();
        showName.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function saveDescription() {
    error.value = '';
    saving.value = true;
    try {
        project.value = await api.put(`/projects/${project.value.id}`, {
            name: project.value.name,
            description: descriptionForm.description,
        });
        await load();
        showDescription.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function saveTask() {
    error.value = '';
    saving.value = true;
    try {
        if (editingTask.value) {
            await api.put(`/projects/${project.value.id}/tasks/${editingTask.value.id}`, {
                title: taskForm.title,
                description: taskForm.description,
                status: taskForm.status,
            });
        } else {
            await api.post(`/projects/${project.value.id}/tasks`, {
                title: taskForm.title,
                description: taskForm.description,
                status: taskForm.status,
            });
        }
        await load();
        showTask.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function toggleTask(row) {
    error.value = '';
    try {
        await api.put(`/projects/${project.value.id}/tasks/${row.id}`, {
            title: row.title,
            description: row.description || '',
            status: row.status === 'done' ? 'open' : 'done',
        });
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function removeTask(row) {
    if (!confirm('Delete this task?')) {
        return;
    }
    try {
        await api.del(`/projects/${project.value.id}/tasks/${row.id}`);
        await load();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function removeProject() {
    if (!confirm('Delete this project and its tasks?')) {
        return;
    }
    try {
        await api.del(`/projects/${project.value.id}`);
        router.push('/projects');
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/projects">Projects</RouterLink>
            <h1>{{ project?.name || 'Project' }}</h1>
            <p class="rb-muted">{{ project?.description || 'Tasks for this project.' }}</p>
        </div>
        <div class="rb-row-actions">
            <button class="rb-btn" type="button" :disabled="!project" @click="openNewTask">Add task</button>
            <button class="rb-btn danger" type="button" :disabled="!project" @click="removeProject">Delete</button>
        </div>
    </div>
    <p v-if="error && !showName && !showDescription && !showDescriptionInfo && !showTask" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading project…" />

    <template v-if="project && !loading">
        <div class="rb-stats">
            <button class="rb-stat" type="button" @click="openName">
                <span class="rb-muted">Name</span>
                <strong class="rb-stat-name">{{ project.name }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="openDescription">
                <span class="rb-muted">Description</span>
                <strong class="rb-stat-name">{{ snippet(project.description, 40) || 'Not set' }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="tab = 'tasks'">
                <span class="rb-muted">Open tasks</span>
                <strong>{{ openCount }}</strong>
            </button>
            <button class="rb-stat" type="button" @click="tab = 'tasks'">
                <span class="rb-muted">Done</span>
                <strong>{{ doneCount }}</strong>
            </button>
            <div class="rb-stat">
                <span class="rb-muted">Created</span>
                <strong class="rb-stat-name">{{ relativeTime(project.created_at) }}</strong>
            </div>
        </div>

        <div class="rb-tabs">
            <button class="rb-tab" :class="{ on: tab === 'tasks' }" type="button" @click="tab = 'tasks'">Tasks</button>
        </div>

        <div class="rb-card" style="border-top-left-radius:0;border-top-right-radius:0">
            <div class="rb-card-head">
                <h2>Tasks</h2>
                <button class="rb-btn sm" type="button" @click="openNewTask">Add task</button>
            </div>
            <p class="rb-muted">Click a task to edit it. Mark one done without opening the form.</p>
            <table class="rb-table">
                <thead><tr><th>Task</th><th>Status</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="row in tasks" :key="row.id" class="rb-click-row" @click="openTask(row)">
                        <td>
                            <strong>{{ row.title }}</strong>
                            <div v-if="row.description" class="rb-muted rb-clip">{{ snippet(row.description, 100) }}</div>
                        </td>
                        <td>
                            <span class="rb-pill" :class="row.status === 'done' ? 'ok' : ''">{{ row.status === 'done' ? 'done' : 'open' }}</span>
                        </td>
                        <td class="rb-row-actions" @click.stop>
                            <button class="rb-btn sm ghost" type="button" @click="toggleTask(row)">{{ row.status === 'done' ? 'Reopen' : 'Done' }}</button>
                            <button class="rb-btn sm danger" type="button" @click="removeTask(row)">Delete</button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!tasks.length" class="rb-empty">No tasks yet. Add one, or ask Easy mode to add the steps.</p>
        </div>
    </template>

    <FormModal v-if="showName" title="Rename project" @close="showName = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveName">
            <input v-model="nameForm.name" class="rb-input" required autofocus>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showDescription" title="Description" @close="showDescription = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <div class="rb-card-head" style="padding:0;margin:0 0 0.6rem">
            <p class="rb-muted" style="margin:0">What this project is for. Tasks are the work items underneath.</p>
            <button class="rb-btn sm ghost" type="button" @click="showDescriptionInfo = true">Info</button>
        </div>
        <form class="rb-form-compact" @submit.prevent="saveDescription">
            <textarea v-model="descriptionForm.description" class="rb-textarea" rows="6" placeholder="Description"></textarea>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showDescriptionInfo" title="Project description" @close="showDescriptionInfo = false">
        <p>The description is the standing note for this project. Tasks are the checklist. Easy mode can add tasks from what you say.</p>
        <p><strong>Examples</strong></p>
        <ul class="rb-help-list">
            <li>Saturday dinner for six. Keep it under $80.</li>
            <li>Office move next Friday. Packing first, then furniture.</li>
            <li>Website launch. Copy, then screenshots, then a recap email.</li>
        </ul>
        <button class="rb-btn" type="button" @click="showDescriptionInfo = false">Close</button>
    </FormModal>

    <FormModal v-if="showTask" :title="editingTask ? 'Edit task' : 'Add task'" @close="showTask = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveTask">
            <input v-model="taskForm.title" class="rb-input" placeholder="Task title" required autofocus>
            <textarea v-model="taskForm.description" class="rb-textarea" rows="4" placeholder="Notes"></textarea>
            <label>Status</label>
            <select v-model="taskForm.status" class="rb-select">
                <option value="open">Open</option>
                <option value="done">Done</option>
            </select>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : (editingTask ? 'Save task' : 'Add task') }}</button>
        </form>
    </FormModal>
</template>
