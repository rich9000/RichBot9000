<script setup>
import { computed, onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import { api } from '../api/client';
import { approvalSummary, asList, prettyJson, relativeTime, toolRunError, toolRunFailed } from '../format';
import { useApprovalStore } from '../stores/approvals';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';

const approvals = useApprovalStore();
const { loading, withLoad } = usePageLoad();
const error = ref('');
const history = ref([]);
const detail = ref(null);

const pending = computed(() => approvals.items || []);
const recent = computed(() => (Array.isArray(history.value) ? history.value : asList(history.value)).filter((row) => row.status !== 'pending'));

function argSnippet(row) {
    return approvalSummary(row);
}

function statusTone(row) {
    if (toolRunFailed(row.result)) {
        return 'bad';
    }
    if (row.status === 'approved') {
        return 'ok';
    }
    if (row.status === 'rejected') {
        return 'bad';
    }
    return 'warn';
}

function statusLabel(row) {
    if (toolRunFailed(row.result) && row.status === 'approved') {
        return 'failed';
    }
    return row.status || '—';
}

onMounted(async () => {
    try {
        await withLoad(async () => {
            await approvals.loadQueue();
            history.value = asList(await api.get('/tool-approvals?status=all'));
        });
    } catch (e) {
        error.value = e.message;
    }
});

async function refreshHistory() {
    history.value = asList(await api.get('/tool-approvals?status=all'));
}

async function approve(row) {
    try {
        await approvals.approve(row.id);
        await refreshHistory();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}

async function reject(row) {
    try {
        await approvals.reject(row.id);
        await refreshHistory();
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Approvals</h1>
            <p class="rb-muted">Queued writes wait here. Approve or reject in this list, or ask Easy mode. An assistant can approve on a call only if it has the Approvals tools and that write is gated on that assistant.</p>
        </div>
    </div>
    <p v-if="error || approvals.error" class="rb-error">{{ error || approvals.error }}</p>
    <LoadingState v-if="loading" label="Loading approvals…" />
    <template v-else>
        <section class="rb-card">
            <div class="rb-card-head"><strong>Pending</strong></div>
            <table class="rb-table stack">
                <thead><tr><th>Tool</th><th>Details</th><th>When</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="row in pending" :key="row.id">
                        <td data-label="Tool">
                            <strong>{{ row.tool_name }}</strong>
                            <div class="rb-muted">#{{ row.id }} {{ row.assistant_name || '' }}</div>
                        </td>
                        <td data-label="Details">{{ argSnippet(row) }}</td>
                        <td data-label="When" class="rb-nowrap">{{ relativeTime(row.created_at) }}</td>
                        <td class="rb-row-actions">
                            <button class="rb-btn sm" type="button" :disabled="approvals.acting" @click="approve(row)">Approve</button>
                            <button class="rb-btn sm danger" type="button" :disabled="approvals.acting" @click="reject(row)">Reject</button>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!pending.length" class="rb-empty">Nothing waiting.</p>
        </section>
        <section class="rb-card" style="margin-top:1rem">
            <div class="rb-card-head"><strong>Recent</strong></div>
            <table class="rb-table stack">
                <thead><tr><th>Tool</th><th>Assistant</th><th>Details</th><th>Status</th><th>When</th></tr></thead>
                <tbody>
                    <tr v-for="row in recent" :key="'h'+row.id" class="rb-click-row" @click="detail = row">
                        <td data-label="Tool">
                            <strong>{{ row.tool_name }}</strong>
                            <div class="rb-muted">#{{ row.id }}</div>
                        </td>
                        <td data-label="Assistant">{{ row.assistant_name || '—' }}</td>
                        <td data-label="Details" class="rb-clip" :title="argSnippet(row)">{{ argSnippet(row) || '—' }}</td>
                        <td data-label="Status"><span class="rb-pill" :class="statusTone(row)">{{ statusLabel(row) }}</span></td>
                        <td data-label="When" class="rb-nowrap">{{ relativeTime(row.resolved_at || row.created_at) }}</td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!recent.length" class="rb-empty">No decided approvals yet. Click a row later for arguments and the tool result.</p>
        </section>
    </template>

    <FormModal v-if="detail" :title="detail.tool_name || 'Approval'" @close="detail = null">
        <p>
            <span class="rb-pill" :class="statusTone(detail)">{{ statusLabel(detail) }}</span>
            <span class="rb-muted"> #{{ detail.id }}</span>
        </p>
        <p v-if="detail.tool_description" class="rb-muted">{{ detail.tool_description }}</p>
        <p v-if="toolRunFailed(detail.result)" class="rb-error">{{ toolRunError(detail.result) }}</p>
        <p v-if="detail.reject_reason" class="rb-muted">Rejected: {{ detail.reject_reason }}</p>
        <dl class="rb-kv">
            <div>
                <dt>Assistant</dt>
                <dd>{{ detail.assistant_name || '—' }}</dd>
            </div>
            <div>
                <dt>Who</dt>
                <dd>{{ detail.user_name || '—' }}</dd>
            </div>
            <div>
                <dt>Decided by</dt>
                <dd>{{ detail.resolver_name || '—' }}</dd>
            </div>
            <div>
                <dt>Queued</dt>
                <dd>{{ relativeTime(detail.created_at) }}</dd>
            </div>
            <div>
                <dt>Decided</dt>
                <dd>{{ detail.resolved_at ? relativeTime(detail.resolved_at) : '—' }}</dd>
            </div>
            <div v-if="detail.conversation_id">
                <dt>Conversation</dt>
                <dd><RouterLink :to="{ path: '/chat', query: { conversation: detail.conversation_id } }">Open chat</RouterLink></dd>
            </div>
        </dl>
        <p class="rb-muted" style="margin-top:0.85rem">Arguments</p>
        <pre class="rb-debug" style="margin:0.35rem 0 0.75rem">{{ prettyJson(detail.arguments || {}) }}</pre>
        <template v-if="detail.result">
            <p class="rb-muted">Result</p>
            <pre class="rb-debug" style="margin:0.35rem 0 0">{{ prettyJson(detail.result) }}</pre>
        </template>
    </FormModal>
</template>
