<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import LoadingState from '../components/LoadingState.vue';

const route = useRoute();
const router = useRouter();
const error = ref('');
const loading = ref(true);
const assistants = ref([]);
const paths = ref([]);
const playbooks = ref([]);
const form = reactive({
    name: '',
    type: 'richbot9000_email',
    email: '',
    password: '',
    webhook_url: '',
    callback_source: 'request',
    callback_url: '',
    callback_token: '',
    playbook_id: '',
    playbook_assistant_id: '',
    steps: [],
});
const isWebhook = computed(() => form.type === 'webhook');

const editingId = computed(() => (route.name === 'queues-edit' ? route.params.id : null));
const isEdit = computed(() => Boolean(editingId.value));
let stepKey = 1;

function emptyStep() {
    return {
        _key: stepKey++,
        handler: 'assistant',
        assistant_id: assistants.value[0] ? String(assistants.value[0].id) : '',
        conversation_path_id: paths.value[0] ? String(paths.value[0].id) : '',
        prompt: '',
        build_context: true,
    };
}

function payload() {
    const body = {
        name: form.name,
        steps: form.steps.map((step) => ({
            handler: step.handler,
            assistant_id: step.handler === 'assistant' ? Number(step.assistant_id) : null,
            conversation_path_id: step.handler === 'conversation_path' ? Number(step.conversation_path_id) : null,
            prompt: step.prompt || '',
            build_context: Boolean(step.build_context),
        })),
        playbook_id: form.playbook_id ? Number(form.playbook_id) : null,
        playbook_assistant_id: form.playbook_id && form.playbook_assistant_id ? Number(form.playbook_assistant_id) : null,
    };
    if (!isEdit.value) {
        body.type = form.type;
    }
    if (!isWebhook.value) {
        body.email = form.email;
        if (form.password) {
            body.password = form.password;
        }
    } else {
        body.callback_source = form.callback_source || 'request';
        body.callback_url = form.callback_url || null;
    }
    return body;
}

function applyQueue(row) {
    form.name = row.name || '';
    form.type = row.type === 'webhook' ? 'webhook' : 'richbot9000_email';
    form.email = row.email || '';
    form.password = '';
    form.webhook_url = row.webhook_url || '';
    form.callback_source = row.callback_source || 'request';
    form.callback_url = row.callback_url || '';
    form.callback_token = row.callback_token || '';
    form.playbook_id = row.playbook_id ? String(row.playbook_id) : (row.playbook?.id ? String(row.playbook.id) : '');
    form.playbook_assistant_id = row.playbook_assistant_id ? String(row.playbook_assistant_id) : (row.playbook_assistant?.id ? String(row.playbook_assistant.id) : '');
    const steps = Array.isArray(row.steps) && row.steps.length ? row.steps : [emptyStep()];
    form.steps = steps.map((step) => ({
        _key: stepKey++,
        handler: step.handler === 'conversation_path' ? 'conversation_path' : 'assistant',
        assistant_id: step.assistant_id ? String(step.assistant_id) : (assistants.value[0] ? String(assistants.value[0].id) : ''),
        conversation_path_id: step.conversation_path_id ? String(step.conversation_path_id) : (paths.value[0] ? String(paths.value[0].id) : ''),
        prompt: step.prompt || '',
        build_context: step.build_context !== false,
    }));
}

onMounted(async () => {
    loading.value = true;
    try {
        const [a, p, books] = await Promise.all([
            api.get('/me/assistants'),
            api.get('/conversation-paths'),
            api.get('/admin/playbooks').catch(() => ({ playbooks: [] })),
        ]);
        assistants.value = a.assistants || [];
        paths.value = Array.isArray(p) ? p : [];
        playbooks.value = books.playbooks || [];
        if (isEdit.value) {
            applyQueue(await api.get(`/queues/${editingId.value}`));
        } else {
            form.steps = [emptyStep()];
        }
    } catch (e) {
        error.value = e.data?.message || e.message;
    } finally {
        loading.value = false;
    }
});

function addStep() {
    form.steps.push(emptyStep());
}

function removeStep(index) {
    if (form.steps.length < 2) {
        return;
    }
    form.steps.splice(index, 1);
}

function moveStep(index, delta) {
    const next = index + delta;
    if (next < 0 || next >= form.steps.length) {
        return;
    }
    const copy = form.steps.splice(index, 1)[0];
    form.steps.splice(next, 0, copy);
}

function cancel() {
    router.push(isEdit.value ? ('/queues/' + editingId.value) : '/queues');
}

async function save() {
    error.value = '';
    try {
        if (isEdit.value) {
            await api.put(`/queues/${editingId.value}`, payload());
            router.push('/queues/' + editingId.value);
            return;
        }
        const created = await api.post('/queues', payload());
        router.push('/queues/' + created.id);
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" :to="isEdit ? ('/queues/' + editingId) : '/queues'">{{ isEdit ? (form.name || 'Queue') : 'My Queue' }}</RouterLink>
            <h1>{{ isEdit ? 'Edit queue' : 'New queue' }}</h1>
            <p class="rb-muted">
                Email watches a managed mailbox. Webhook gives you a POST URL. Either way, each inbound payload runs through the steps in order.
                {{ isEdit ? (isWebhook ? 'Saving does not turn the queue on.' : 'Leave password blank to keep the stored one. Saving does not turn the queue on.') : 'Created paused. Step one message, then turn it on.' }}
            </p>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading queue…" />
    <div v-else class="rb-card">
        <form @submit.prevent="save">
            <label class="rb-req">Name</label>
            <input v-model="form.name" class="rb-input" required>
            <label class="rb-req">Source</label>
            <select v-model="form.type" class="rb-select" :disabled="isEdit">
                <option value="richbot9000_email">Richbot9000 Email</option>
                <option value="webhook">Webhook</option>
            </select>
            <template v-if="isWebhook">
                <p class="rb-muted">{{ isEdit && form.webhook_url ? 'The queue page has this POST URL and the three reply modes: sync (?wait=1), poll by id, or callback.' : 'After create, the queue page will have the POST URL and how to get a verdict: sync (?wait=1), poll, or callback.' }}</p>
                <input v-if="form.webhook_url" class="rb-input" :value="form.webhook_url" readonly>
                <label>Callback source</label>
                <select v-model="form.callback_source" class="rb-select">
                    <option value="request">Each request (callback_url in the POST)</option>
                    <option value="queue">This queue (always this URL)</option>
                    <option value="request_or_queue">Request, else this queue</option>
                </select>
                <p class="rb-muted">Outbound POSTs include <code>Authorization: Bearer</code> with this queue’s callback token so your site can trust the verdict.</p>
                <template v-if="form.callback_source !== 'request'">
                    <label :class="form.callback_source === 'queue' ? 'rb-req' : ''">Callback URL</label>
                    <input v-model="form.callback_url" class="rb-input" type="url" placeholder="https://your-site.example/hooks/moderation" :required="form.callback_source === 'queue'">
                </template>
                <template v-else>
                    <label>Callback URL (optional default)</label>
                    <input v-model="form.callback_url" class="rb-input" type="url" placeholder="Unused unless you switch source">
                </template>
                <p v-if="isEdit && form.callback_token" class="rb-muted">Callback token is on the queue page. Rotate it there if you need a new one.</p>
            </template>
            <template v-else>
                <label class="rb-req">Mailbox</label>
                <input v-model="form.email" class="rb-input" type="email" placeholder="info@richbot9000.com" required>
                <label :class="isEdit ? '' : 'rb-req'">Password</label>
                <input v-model="form.password" class="rb-input" type="password" :placeholder="isEdit ? 'Leave blank to keep' : ''" :required="!isEdit" :minlength="isEdit && !form.password ? undefined : 8">
            </template>

            <div class="rb-card-head" style="margin-top:1rem">
                <h2>Playbook</h2>
            </div>
            <p class="rb-muted">Optional. When set, each item starts this playbook and the steps below are not used. The item is marked done when the playbook starts.</p>
            <label>Playbook</label>
            <select v-model="form.playbook_id" class="rb-select">
                <option value="">None — run the steps</option>
                <option v-for="book in playbooks" :key="book.id" :value="String(book.id)">{{ book.name }}</option>
            </select>
            <template v-if="form.playbook_id">
                <label class="rb-req">Assistant</label>
                <select v-model="form.playbook_assistant_id" class="rb-select" required>
                    <option value="">Select assistant…</option>
                    <option v-for="row in assistants" :key="'pb'+row.id" :value="String(row.id)">{{ row.name }}</option>
                </select>
            </template>

            <div class="rb-card-head" style="margin-top:1rem">
                <h2>Steps</h2>
                <button class="rb-btn sm ghost" type="button" @click="addStep">Add step</button>
            </div>
            <p class="rb-muted">Build context (on by default) includes earlier assistants’ replies. Turn it off to send only the original {{ isWebhook ? 'POST body' : 'email' }} to that step.</p>

            <section v-for="(step, index) in form.steps" :key="step._key" class="rb-card" style="margin:0.75rem 0">
                <div class="rb-card-head">
                    <h2>Step {{ index + 1 }}</h2>
                    <div class="rb-row-actions">
                        <button class="rb-btn sm ghost" type="button" :disabled="index === 0" @click="moveStep(index, -1)">Up</button>
                        <button class="rb-btn sm ghost" type="button" :disabled="index === form.steps.length - 1" @click="moveStep(index, 1)">Down</button>
                        <button class="rb-btn sm danger" type="button" :disabled="form.steps.length < 2" @click="removeStep(index)">Remove</button>
                    </div>
                </div>
                <label>Type</label>
                <select v-model="step.handler" class="rb-select">
                    <option value="assistant">Assistant + prompt</option>
                    <option value="conversation_path">Conversation path</option>
                </select>
                <template v-if="step.handler === 'assistant'">
                    <label class="rb-req">Assistant</label>
                    <select v-model="step.assistant_id" class="rb-select" required>
                        <option v-for="a in assistants" :key="a.id" :value="String(a.id)">{{ a.name }}</option>
                    </select>
                </template>
                <template v-else>
                    <label class="rb-req">Conversation path</label>
                    <select v-model="step.conversation_path_id" class="rb-select" required>
                        <option v-for="row in paths" :key="row.id" :value="String(row.id)">
                            {{ row.name }}{{ row.chat_capable ? '' : ' (voice-only)' }}
                        </option>
                    </select>
                </template>
                <label>Prompt</label>
                <textarea v-model="step.prompt" class="rb-textarea" rows="3" :placeholder="isWebhook ? 'What this step should do with the POST body…' : 'What this step should do with the email…'"></textarea>
                <label class="rb-switch"><input v-model="step.build_context" type="checkbox"> Build context from earlier steps</label>
            </section>

            <p v-if="!isEdit" class="rb-muted">Created paused. Enable it from the queue after a test step.</p>
            <div class="rb-row-actions">
                <button class="rb-btn" type="submit">{{ isEdit ? 'Save queue' : 'Create queue' }}</button>
                <button class="rb-btn ghost" type="button" @click="cancel">Cancel</button>
            </div>
        </form>
    </div>
</template>
