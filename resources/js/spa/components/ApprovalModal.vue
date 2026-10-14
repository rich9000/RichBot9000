<script setup>
import { computed } from 'vue';
import { RouterLink } from 'vue-router';
import { prettyJson, relativeTime, snippet } from '../format';
import { useApprovalStore } from '../stores/approvals';
import FormModal from './FormModal.vue';

const props = defineProps({
    mobile: { type: Boolean, default: false },
});

const approvals = useApprovalStore();
const row = computed(() => approvals.open);
const title = computed(() => `Approve ${row.value?.tool_name || 'tool'}`);
const waiting = computed(() => Number(approvals.pending || 0));
const queue = computed(() => approvals.items || []);

function close() {
    approvals.dismiss();
}

function argLine(item) {
    try {
        return snippet(JSON.stringify(item.arguments || {}), 90);
    } catch {
        return '';
    }
}
</script>

<template>
    <FormModal v-if="row" :title="title" :sheet="mobile" @close="close">
        <p v-if="waiting > 1" class="rb-muted">{{ waiting }} tools are waiting.</p>
        <p v-if="approvals.error" class="rb-error">{{ approvals.error }}</p>
        <p class="rb-muted">{{ row.tool_description || 'This write waits for you before it runs.' }}</p>
        <p v-if="row.assistant_name" class="rb-muted">Assistant: {{ row.assistant_name }}</p>
        <pre class="rb-debug">{{ prettyJson(row.arguments || {}) }}</pre>
        <div class="rb-row-actions" :class="{ 'rb-approve-sheet-actions': mobile }">
            <button class="rb-btn" type="button" :disabled="approvals.acting" @click="approvals.approve(row.id)">Approve and run</button>
            <button class="rb-btn danger" type="button" :disabled="approvals.acting" @click="approvals.reject(row.id)">Reject</button>
            <button v-if="mobile" class="rb-btn ghost" type="button" @click="approvals.showQueue()">All waiting</button>
            <RouterLink v-else class="rb-btn ghost" to="/approvals" @click="approvals.dismiss()">Full queue</RouterLink>
        </div>
    </FormModal>
    <FormModal v-else-if="approvals.queueOpen" title="Approvals" :sheet="mobile" @close="close">
        <p class="rb-muted">Checks about every 5 seconds. Approve here or from chat or a call.</p>
        <p v-if="approvals.error" class="rb-error">{{ approvals.error }}</p>
        <p v-if="!queue.length" class="rb-empty">Nothing waiting.</p>
        <button
            v-for="item in queue"
            :key="item.id"
            class="rb-approve-queue-item"
            type="button"
            @click="approvals.openItem(item)"
        >
            <strong>{{ item.tool_name }}</strong>
            <span class="rb-muted">{{ item.assistant_name || 'Assistant' }} · {{ relativeTime(item.created_at) }}</span>
            <span class="rb-muted">{{ argLine(item) || 'Tap to review and approve.' }}</span>
        </button>
    </FormModal>
</template>
