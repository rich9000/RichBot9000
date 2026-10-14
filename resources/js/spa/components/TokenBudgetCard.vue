<script setup>
import { computed } from 'vue';
import { RouterLink } from 'vue-router';
import { formatTokens, nextResetLabel, relativeTime } from '../format';

const props = defineProps({
    budget: { type: Object, default: null },
    ledger: { type: Array, default: () => [] },
    showUsageLink: { type: Boolean, default: true },
});

const budget = computed(() => props.budget || {});
const remainingLabel = computed(() => {
    if (!budget.value.enabled) {
        return 'Off';
    }
    if (budget.value.unlimited) {
        return 'Unlimited';
    }
    return formatTokens(budget.value.remaining);
});
const monthlyLabel = computed(() => {
    if (budget.value.unlimited) {
        return 'Unlimited';
    }
    return `${formatTokens(budget.value.monthly_used)} / ${formatTokens(budget.value.monthly_allotment)}`;
});
</script>

<template>
    <p v-if="budget.paused" class="rb-error">
        AI is paused. Buy a pack or ask an admin for a grant.
        <RouterLink v-if="showUsageLink" to="/usage">Open usage</RouterLink>
    </p>
    <div class="rb-stats">
        <div class="rb-stat">
            <span class="rb-muted">Remaining</span>
            <strong>{{ remainingLabel }}</strong>
            <span class="rb-muted">{{ budget.unlimited ? 'No cap' : 'monthly leftover + rollover' }}</span>
        </div>
        <div class="rb-stat">
            <span class="rb-muted">Monthly</span>
            <strong>{{ monthlyLabel }}</strong>
            <span class="rb-muted">{{ nextResetLabel(budget.period_start) }}</span>
        </div>
        <div class="rb-stat">
            <span class="rb-muted">Rollover</span>
            <strong>{{ formatTokens(budget.rollover_balance) }}</strong>
            <span class="rb-muted">grants and purchases</span>
        </div>
    </div>
    <table v-if="ledger.length" class="rb-table" style="margin-top:0.85rem">
        <thead><tr><th>When</th><th>Type</th><th>Tokens</th><th>Note</th></tr></thead>
        <tbody>
            <tr v-for="row in ledger" :key="row.id">
                <td class="rb-nowrap">{{ relativeTime(row.created_at) }}</td>
                <td><span class="rb-pill">{{ row.type }}</span></td>
                <td class="rb-nowrap">{{ row.tokens > 0 ? '+' : (row.tokens < 0 ? '−' : '') }}{{ formatTokens(Math.abs(row.tokens)) }}</td>
                <td>{{ row.note || row.pack_id || '—' }}</td>
            </tr>
        </tbody>
    </table>
</template>
