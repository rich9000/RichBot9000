<script setup>
import { onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import { api } from '../api/client';
import LoadingState from '../components/LoadingState.vue';
import UsageBreakdown from '../components/UsageBreakdown.vue';
import { useChatStore } from '../stores/chat';
import { usePageLoad } from '../usePageLoad';

const chat = useChatStore();
const { loading, withLoad } = usePageLoad();
const error = ref('');
const usage = ref(null);
const stored = ref(null);
const unattributed = ref(null);
const lifetime = ref(null);
const assistants = ref([]);
const subjects = ref([]);
const periodLabel = ref('This month');
const conversations = ref([]);
const users = ref([]);

async function load() {
    const data = await api.get('/admin/usage');
    usage.value = data.usage || null;
    stored.value = data.conversation_tokens || null;
    unattributed.value = data.unattributed || null;
    lifetime.value = data.lifetime || null;
    assistants.value = Array.isArray(data.assistants) ? data.assistants : [];
    subjects.value = Array.isArray(data.subjects) ? data.subjects : [];
    periodLabel.value = data.period?.label || 'This month';
    conversations.value = data.conversations || [];
    users.value = data.users || [];
}

onMounted(async () => {
    try {
        await withLoad(load);
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
});

function openConversation(row) {
    chat.openConversation(row.id, row.title, row.type);
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Usage</h1>
            <p class="rb-muted">This month’s billed usage, grouped by assistant. Lifetime is the all-time total. OpenAI org costs on the OpenAI page are a separate account reconcile.</p>
        </div>
        <div class="rb-row-actions">
            <RouterLink class="rb-btn ghost" to="/admin/openai-status">OpenAI</RouterLink>
            <RouterLink class="rb-btn ghost" to="/admin/users">Users</RouterLink>
            <RouterLink class="rb-btn ghost" to="/usage">Your usage</RouterLink>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading usage…" />
    <UsageBreakdown
        v-else
        :usage="usage"
        :stored="stored"
        :unattributed="unattributed"
        :lifetime="lifetime"
        :assistants="assistants"
        :subjects="subjects"
        :period-label="periodLabel"
        :conversations="conversations"
        :users="users"
        show-users
        conversation-hint="Highest billed threads this month."
        @open-conversation="openConversation"
    />
</template>
