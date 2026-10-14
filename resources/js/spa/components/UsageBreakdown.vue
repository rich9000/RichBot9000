<script setup>
import { computed } from 'vue';
import { RouterLink } from 'vue-router';
import { countLabel, formatAudioDuration, formatTokens, relativeTime } from '../format';

const props = defineProps({
    usage: { type: Object, default: null },
    stored: { type: Object, default: null },
    unattributed: { type: Object, default: null },
    lifetime: { type: Object, default: null },
    assistants: { type: Array, default: null },
    subjects: { type: Array, default: null },
    periodLabel: { type: String, default: '' },
    conversations: { type: Array, default: () => [] },
    users: { type: Array, default: () => [] },
    showUsers: { type: Boolean, default: false },
    conversationHint: { type: String, default: 'Threads with billed usage, highest first.' },
});

const emit = defineEmits(['open-conversation']);

const usage = computed(() => props.usage || {});
const byKind = computed(() => usage.value.by_kind || []);
const byType = computed(() => usage.value.by_type || []);
const byModel = computed(() => usage.value.by_model || []);
const hasUsers = computed(() => props.showUsers && (props.users || []).length);
const showAssistants = computed(() => Array.isArray(props.assistants));
const showSubjects = computed(() => Array.isArray(props.subjects) && props.subjects.length > 0);
</script>

<template>
    <div class="rb-stats">
        <div class="rb-stat">
            <span class="rb-muted">{{ periodLabel || 'Billed tokens' }}</span>
            <strong>{{ formatTokens(usage.tokens) }}</strong>
            <span class="rb-muted">{{ countLabel(usage.events, 'event') }}</span>
        </div>
        <div v-if="lifetime" class="rb-stat">
            <span class="rb-muted">Lifetime</span>
            <strong>{{ formatTokens(lifetime.tokens) }}</strong>
            <span class="rb-muted">{{ countLabel(lifetime.events, 'event') }} all time</span>
        </div>
        <div class="rb-stat">
            <span class="rb-muted">Input / output</span>
            <strong>{{ formatTokens(usage.input_tokens) }} / {{ formatTokens(usage.output_tokens) }}</strong>
        </div>
        <div class="rb-stat">
            <span class="rb-muted">Audio</span>
            <strong>{{ formatAudioDuration(usage.audio_ms) }}</strong>
            <span class="rb-muted">whisper, voice, listen</span>
        </div>
        <div class="rb-stat">
            <span class="rb-muted">Images</span>
            <strong>{{ usage.images || 0 }}</strong>
        </div>
        <div v-if="stored" class="rb-stat">
            <span class="rb-muted">Stored text (est.)</span>
            <strong>{{ formatTokens(stored.tokens) }}</strong>
            <span class="rb-muted">{{ stored.messages || 0 }} messages · chars/4</span>
        </div>
        <div v-if="unattributed" class="rb-stat">
            <span class="rb-muted">Unattributed</span>
            <strong>{{ formatTokens(unattributed.tokens) }}</strong>
            <span class="rb-muted">{{ countLabel(unattributed.events, 'event') }} with no user</span>
        </div>
    </div>

    <section class="rb-card" style="margin-top:1rem">
        <div class="rb-card-head"><h2>By kind</h2></div>
        <table v-if="byKind.length" class="rb-table">
            <thead><tr><th>Kind</th><th>Tokens</th><th>In / out</th><th>Audio</th><th>Images</th><th>Events</th></tr></thead>
            <tbody>
                <tr v-for="item in byKind" :key="item.kind">
                    <td><span class="rb-pill">{{ item.kind }}</span></td>
                    <td class="rb-nowrap">{{ formatTokens(item.tokens) }}</td>
                    <td class="rb-nowrap">{{ formatTokens(item.input_tokens) }} / {{ formatTokens(item.output_tokens) }}</td>
                    <td class="rb-nowrap">{{ formatAudioDuration(item.audio_ms) }}</td>
                    <td>{{ item.images || 0 }}</td>
                    <td>{{ item.events || 0 }}</td>
                </tr>
            </tbody>
        </table>
        <p v-else class="rb-empty">No usage recorded yet.</p>
    </section>

    <section class="rb-card" style="margin-top:1rem">
        <div class="rb-card-head"><h2>By conversation type</h2></div>
        <table v-if="byType.length" class="rb-table">
            <thead><tr><th>Type</th><th>Threads</th><th>Tokens</th><th>Audio</th><th>Images</th></tr></thead>
            <tbody>
                <tr v-for="item in byType" :key="item.type">
                    <td><span class="rb-pill">{{ item.type }}</span></td>
                    <td>{{ item.conversations || 0 }}</td>
                    <td class="rb-nowrap">{{ formatTokens(item.tokens) }}</td>
                    <td class="rb-nowrap">{{ formatAudioDuration(item.audio_ms) }}</td>
                    <td>{{ item.images || 0 }}</td>
                </tr>
            </tbody>
        </table>
        <p v-else class="rb-empty">No conversation types yet.</p>
    </section>

    <section class="rb-card" style="margin-top:1rem">
        <div class="rb-card-head"><h2>By model</h2></div>
        <table v-if="byModel.length" class="rb-table">
            <thead><tr><th>Model</th><th>Tokens</th><th>In / out</th><th>Audio</th><th>Images</th><th>Events</th></tr></thead>
            <tbody>
                <tr v-for="item in byModel" :key="item.model">
                    <td><strong>{{ item.model }}</strong></td>
                    <td class="rb-nowrap">{{ formatTokens(item.tokens) }}</td>
                    <td class="rb-nowrap">{{ formatTokens(item.input_tokens) }} / {{ formatTokens(item.output_tokens) }}</td>
                    <td class="rb-nowrap">{{ formatAudioDuration(item.audio_ms) }}</td>
                    <td>{{ item.images || 0 }}</td>
                    <td>{{ item.events || 0 }}</td>
                </tr>
            </tbody>
        </table>
        <p v-else class="rb-empty">No models recorded yet.</p>
    </section>

    <section v-if="showAssistants" class="rb-card" style="margin-top:1rem">
        <div class="rb-card-head"><h2>By assistant</h2></div>
        <table v-if="assistants.length" class="rb-table">
            <thead><tr><th>Assistant</th><th>Tokens</th><th>In / out</th><th>Audio</th><th>Images</th><th>Events</th></tr></thead>
            <tbody>
                <tr v-for="row in assistants" :key="row.assistant_id ?? 'none'">
                    <td>
                        <RouterLink v-if="row.assistant_id" :to="`/assistants/${row.assistant_id}`">
                            <strong>{{ row.name }}</strong>
                        </RouterLink>
                        <strong v-else>{{ row.name }}</strong>
                    </td>
                    <td class="rb-nowrap">{{ formatTokens(row.tokens) }}</td>
                    <td class="rb-nowrap">{{ formatTokens(row.input_tokens) }} / {{ formatTokens(row.output_tokens) }}</td>
                    <td class="rb-nowrap">{{ formatAudioDuration(row.audio_ms) }}</td>
                    <td>{{ row.images || 0 }}</td>
                    <td>{{ row.events || 0 }}</td>
                </tr>
            </tbody>
        </table>
        <p v-else class="rb-empty">No assistant usage this month.</p>
    </section>

    <section v-if="showSubjects" class="rb-card" style="margin-top:1rem">
        <div class="rb-card-head"><h2>By CronBot, queue, and playbook</h2></div>
        <table class="rb-table">
            <thead><tr><th>Subject</th><th>Kind</th><th>Tokens</th><th>In / out</th><th>Audio</th><th>Images</th><th>Events</th></tr></thead>
            <tbody>
                <tr v-for="row in subjects" :key="row.subject_type + ':' + row.subject_id">
                    <td><strong>{{ row.name }}</strong></td>
                    <td><span class="rb-pill">{{ row.subject_type }}</span></td>
                    <td class="rb-nowrap">{{ formatTokens(row.tokens) }}</td>
                    <td class="rb-nowrap">{{ formatTokens(row.input_tokens) }} / {{ formatTokens(row.output_tokens) }}</td>
                    <td class="rb-nowrap">{{ formatAudioDuration(row.audio_ms) }}</td>
                    <td>{{ row.images || 0 }}</td>
                    <td>{{ row.events || 0 }}</td>
                </tr>
            </tbody>
        </table>
    </section>

    <section v-if="showUsers" class="rb-card" style="margin-top:1rem">
        <div class="rb-card-head"><h2>By user</h2></div>
        <table v-if="hasUsers" class="rb-table">
            <thead><tr><th>User</th><th>Remaining</th><th>Tokens</th><th>In / out</th><th>Audio</th><th>Images</th><th>Events</th></tr></thead>
            <tbody>
                <tr v-for="row in users" :key="row.user_id ?? 'none'">
                    <td>
                        <RouterLink v-if="row.user_id" :to="`/admin/users/${row.user_id}`">
                            <strong>{{ row.name }}</strong>
                        </RouterLink>
                        <strong v-else>{{ row.name }}</strong>
                        <div v-if="row.email" class="rb-muted">{{ row.email }}</div>
                    </td>
                    <td class="rb-nowrap">{{ row.unlimited ? 'Unlimited' : formatTokens(row.remaining) }}</td>
                    <td class="rb-nowrap">{{ formatTokens(row.tokens) }}</td>
                    <td class="rb-nowrap">{{ formatTokens(row.input_tokens) }} / {{ formatTokens(row.output_tokens) }}</td>
                    <td class="rb-nowrap">{{ formatAudioDuration(row.audio_ms) }}</td>
                    <td>{{ row.images || 0 }}</td>
                    <td>{{ row.events || 0 }}</td>
                </tr>
            </tbody>
        </table>
        <p v-else class="rb-empty">No per-user usage yet.</p>
    </section>

    <section class="rb-card" style="margin-top:1rem">
        <div class="rb-card-head">
            <h2>Conversations</h2>
            <span class="rb-muted">{{ conversationHint }}</span>
        </div>
        <table v-if="conversations.length" class="rb-table">
            <thead><tr><th>Conversation</th><th>Type</th><th>Tokens</th><th>Audio</th><th>Images</th><th>Updated</th></tr></thead>
            <tbody>
                <tr
                    v-for="row in conversations"
                    :key="row.id"
                    class="rb-click-row"
                    @click="emit('open-conversation', row)"
                >
                    <td>
                        <strong>{{ row.title || 'Untitled' }}</strong>
                        <div class="rb-muted">{{ countLabel(row.events, 'event') }}</div>
                    </td>
                    <td><span class="rb-pill">{{ row.type || 'chat' }}</span></td>
                    <td class="rb-nowrap">{{ formatTokens(row.tokens) }}</td>
                    <td class="rb-nowrap">{{ formatAudioDuration(row.audio_ms) }}</td>
                    <td>{{ row.images || 0 }}</td>
                    <td class="rb-nowrap">{{ relativeTime(row.updated_at) }}</td>
                </tr>
            </tbody>
        </table>
        <p v-else class="rb-empty">No billed conversations yet.</p>
    </section>
</template>
