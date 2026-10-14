<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { relativeTime, snippet } from '../format';
import LoadingState from './LoadingState.vue';

const props = defineProps({
    assistants: { type: Array, default: () => [] },
    paths: { type: Array, default: () => [] },
    recent: { type: Array, default: () => [] },
    orchestrators: { type: Array, default: () => [] },
    tab: { type: String, default: 'orchestrators' },
    canDismiss: { type: Boolean, default: true },
    interactiveOnly: { type: Boolean, default: false },
    loading: { type: Boolean, default: false },
});

const emit = defineEmits(['pick-assistant', 'pick-path', 'pick-recent', 'pick-orchestrator', 'update:tab', 'update:interactiveOnly', 'dismiss']);

const q = ref('');

const shownOrchestrators = computed(() => filter(props.orchestrators));
const shownAssistants = computed(() => {
    let rows = props.assistants;
    if (props.interactiveOnly) {
        rows = rows.filter((row) => row.interactive);
    }
    return filter(rows);
});
const shownPaths = computed(() => filter(props.paths));
const shownRecent = computed(() => {
    const needle = q.value.trim().toLowerCase();
    if (!needle) {
        return props.recent;
    }
    return props.recent.filter((row) =>
        [row.title, row.assistant_name, row.last_message?.content]
            .some((value) => String(value || '').toLowerCase().includes(needle))
    );
});

function filter(rows) {
    const needle = q.value.trim().toLowerCase();
    if (!needle) {
        return rows;
    }
    return rows.filter((row) => String(row.name || '').toLowerCase().includes(needle));
}

function onBackdrop(event) {
    if (event.target === event.currentTarget) {
        emit('dismiss');
    }
}

function onKey(event) {
    if (event.key === 'Escape') {
        emit('dismiss');
    }
}

onMounted(() => {
    document.addEventListener('keydown', onKey);
});

onUnmounted(() => {
    document.removeEventListener('keydown', onKey);
});
</script>

<template>
    <div class="rb-modal-back" @click="onBackdrop">
        <div class="rb-modal" role="dialog" aria-label="Start chat">
            <header class="rb-modal-head">
                <h2>Start chat</h2>
                <button class="rb-btn ghost sm" type="button" @click="$emit('dismiss')">Cancel</button>
            </header>
            <div class="rb-tabs">
                <button class="rb-tab" :class="{ on: tab === 'orchestrators' }" type="button" @click="$emit('update:tab', 'orchestrators')">Site Manager</button>
                <button class="rb-tab" :class="{ on: tab === 'recent' }" type="button" @click="$emit('update:tab', 'recent')">Recent</button>
                <button class="rb-tab" :class="{ on: tab === 'assistants' }" type="button" @click="$emit('update:tab', 'assistants')">Assistants</button>
                <button class="rb-tab" :class="{ on: tab === 'paths' }" type="button" @click="$emit('update:tab', 'paths')">Paths</button>
            </div>
            <input v-model="q" class="rb-search" style="margin:0.75rem 0.75rem 0.25rem;max-width:none" placeholder="Search…">
            <label v-if="tab === 'assistants'" class="rb-switch" style="padding:0.25rem 0.75rem">
                <input
                    type="checkbox"
                    :checked="interactiveOnly"
                    @change="$emit('update:interactiveOnly', $event.target.checked)"
                >
                Interactive only
            </label>
            <p v-if="tab === 'assistants'" class="rb-muted" style="padding:0 0.75rem;margin:0">
                On, this hides assistants that cannot take a live typed chat.
            </p>
            <div class="rb-modal-list">
                <LoadingState v-if="loading" label="Loading chats…" />
                <template v-else-if="tab === 'orchestrators'">
                    <button
                        v-for="row in shownOrchestrators"
                        :key="'o-' + row.id"
                        class="rb-chat-assistant"
                        type="button"
                        @click="$emit('pick-orchestrator', row)"
                    >
                        <strong>{{ row.name }}</strong>
                        <span class="rb-muted">
                            {{ row.is_default ? 'Default · ' : '' }}{{ row.primary_assistant?.name ? `Main: ${row.primary_assistant.name}` : (row.description || 'Route to department assistants') }}
                        </span>
                    </button>
                    <p v-if="!shownOrchestrators.length" class="rb-empty">No orchestrators.</p>
                </template>
                <template v-else-if="tab === 'assistants'">
                    <button
                        v-for="row in shownAssistants"
                        :key="'a-' + row.id"
                        class="rb-chat-assistant"
                        type="button"
                        @click="$emit('pick-assistant', row)"
                    >
                        {{ row.name }}
                        <span v-if="row.tools?.length" class="rb-muted">{{ row.tools.length }} tools</span>
                    </button>
                    <p v-if="!shownAssistants.length" class="rb-empty">No assistants.</p>
                </template>
                <template v-else-if="tab === 'paths'">
                    <button
                        v-for="row in shownPaths"
                        :key="'p-' + row.id"
                        class="rb-chat-assistant"
                        type="button"
                        @click="$emit('pick-path', row)"
                    >{{ row.name }}</button>
                    <p v-if="!shownPaths.length" class="rb-empty">No conversation paths.</p>
                </template>
                <template v-else>
                    <button
                        v-for="row in shownRecent"
                        :key="'r-' + row.id"
                        class="rb-chat-assistant"
                        type="button"
                        @click="$emit('pick-recent', row)"
                    >
                        <strong>{{ row.title || 'Untitled' }}</strong>
                        <span class="rb-muted">{{ row.assistant_name || row.type || 'chat' }} · {{ relativeTime(row.updated_at) }}</span>
                        <span class="rb-muted">{{ snippet(row.last_message?.content, 80) }}</span>
                    </button>
                    <p v-if="!shownRecent.length" class="rb-empty">No recent conversations.</p>
                </template>
            </div>
        </div>
    </div>
</template>
