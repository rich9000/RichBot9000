<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { api } from '../api/client';
import { prettyJson, toolRunError, toolRunFailed } from '../format';
import { useApprovalStore } from '../stores/approvals';
import FormModal from './FormModal.vue';

const props = defineProps({
    approvalId: { type: [Number, String], default: null },
    toolName: { type: String, default: '' },
    arguments: { type: Object, default: () => ({}) },
    message: { type: String, default: '' },
    compact: { type: Boolean, default: false },
});

const emit = defineEmits(['resolved']);
const approvals = useApprovalStore();
const row = ref(null);
const details = ref(false);
const localError = ref('');

const id = computed(() => Number(props.approvalId || 0));
const name = computed(() => row.value?.tool_name || props.toolName || 'tool');
const args = computed(() => row.value?.arguments || props.arguments || {});
const status = computed(() => row.value?.status || 'pending');
const pending = computed(() => status.value === 'pending');
const failed = computed(() => toolRunFailed(row.value?.result));
const runError = computed(() => toolRunError(row.value?.result));
const pill = computed(() => {
    if (failed.value) {
        return { label: 'failed', tone: 'bad' };
    }
    if (status.value === 'approved') {
        return { label: 'approved', tone: 'ok' };
    }
    if (status.value === 'rejected') {
        return { label: 'rejected', tone: 'bad' };
    }
    return { label: status.value || 'pending', tone: 'warn' };
});
const hint = computed(() => {
    if (failed.value) {
        return runError.value;
    }
    if (status.value === 'approved') {
        return 'Approved and ran.';
    }
    if (status.value === 'rejected') {
        return row.value?.reject_reason || 'Rejected.';
    }
    return props.message || row.value?.tool_description || 'This write waits for you before it runs.';
});

async function load() {
    if (!id.value) {
        return;
    }
    try {
        row.value = await api.get(`/tool-approvals/${id.value}`);
    } catch (e) {
        row.value = {
            id: id.value,
            status: 'pending',
            tool_name: props.toolName,
            arguments: props.arguments,
            tool_description: props.message,
        };
    }
}

onMounted(load);
watch(id, load);
watch(() => approvals.pending, () => {
    if (id.value) {
        load();
    }
});

async function approve() {
    localError.value = '';
    try {
        const result = await approvals.approve(id.value);
        await load();
        if (toolRunFailed(result?.result) || failed.value) {
            details.value = true;
        }
        emit('resolved', {
            id: id.value,
            status: failed.value ? 'failed' : 'approved',
            row: row.value,
            continue_job: Boolean(result?.continue_job),
            ai_job: result?.ai_job || null,
        });
    } catch (e) {
        localError.value = e.data?.message || e.data?.error || e.message;
        await load();
        details.value = true;
    }
}

async function reject() {
    localError.value = '';
    try {
        await approvals.reject(id.value);
        await load();
        emit('resolved', { id: id.value, status: 'rejected', row: row.value, continue_job: false, ai_job: null });
    } catch (e) {
        localError.value = e.data?.message || e.message;
        details.value = true;
        await load();
    }
}
</script>

<template>
    <div class="rb-approve" :class="{ compact, failed }">
        <div class="rb-approve-head">
            <span class="rb-pill" :class="pill.tone">{{ pill.label }}</span>
            <strong>{{ name }}</strong>
        </div>
        <p :class="failed ? 'rb-error' : 'rb-muted'">{{ hint }}</p>
        <p v-if="localError" class="rb-error">{{ localError }}</p>
        <div class="rb-approve-actions">
            <template v-if="pending">
                <button class="rb-btn sm" type="button" :disabled="approvals.acting" @click="approve">Approve and run</button>
                <button class="rb-btn sm danger" type="button" :disabled="approvals.acting" @click="reject">Reject</button>
            </template>
            <button class="rb-btn sm ghost" type="button" @click="details = true">Details</button>
        </div>
        <FormModal v-if="details" :title="name" @close="details = false">
            <p v-if="failed || localError" class="rb-error">{{ localError || runError }}</p>
            <p class="rb-muted">{{ row?.tool_description || 'Queued tool arguments.' }}</p>
            <p v-if="row?.assistant_name" class="rb-muted">Assistant: {{ row.assistant_name }}</p>
            <p><span class="rb-pill" :class="pill.tone">{{ pill.label }}</span></p>
            <pre class="rb-debug" style="margin:0.75rem 0">{{ prettyJson(args) }}</pre>
            <pre v-if="row?.result" class="rb-debug" style="margin:0 0 0.75rem">{{ prettyJson(row.result) }}</pre>
            <div class="rb-row-actions">
                <template v-if="pending">
                    <button class="rb-btn" type="button" :disabled="approvals.acting" @click="approve">Approve and run</button>
                    <button class="rb-btn danger" type="button" :disabled="approvals.acting" @click="reject">Reject</button>
                </template>
                <button class="rb-btn ghost" type="button" @click="details = false">Close</button>
            </div>
        </FormModal>
    </div>
</template>
