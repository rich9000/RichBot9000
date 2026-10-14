<script setup>
import { computed } from 'vue';
import { RouterLink } from 'vue-router';
import { formatTokens, nextResetLabel } from '../format';

const props = defineProps({
    budget: { type: Object, default: null },
});

const budget = computed(() => props.budget || {});

const remainingLabel = computed(() => {
    if (budget.value.enabled === false) {
        return 'Off';
    }
    if (budget.value.unlimited) {
        return 'Unlimited';
    }
    return formatTokens(budget.value.remaining);
});

const monthlyPct = computed(() => {
    if (budget.value.unlimited) {
        return 0;
    }
    const allotment = Number(budget.value.monthly_allotment) || 0;
    const used = Number(budget.value.monthly_used) || 0;
    if (allotment <= 0) {
        return budget.value.paused ? 100 : 0;
    }
    return Math.min(100, Math.round((used / allotment) * 100));
});

const tone = computed(() => {
    if (budget.value.paused) {
        return 'bad';
    }
    if (budget.value.unlimited || budget.value.enabled === false) {
        return 'ok';
    }
    const rem = Number(budget.value.remaining);
    const allotment = Number(budget.value.monthly_allotment) || 0;
    if (Number.isFinite(rem) && allotment && rem <= allotment * 0.15) {
        return 'warn';
    }
    return '';
});

const resetLabel = computed(() => nextResetLabel(budget.value.period_start));

const monthlyHint = computed(() => {
    if (budget.value.unlimited) {
        return 'No monthly cap';
    }
    return `${formatTokens(budget.value.monthly_used)} of ${formatTokens(budget.value.monthly_allotment)} used`;
});
</script>

<template>
    <section class="rb-token-widget" :class="tone">
        <div class="rb-token-widget-copy">
            <span class="rb-focus-kicker">Tokens</span>
            <strong>{{ remainingLabel }}</strong>
            <span class="rb-muted">{{ budget.unlimited ? 'No cap on this account' : 'remaining this period' }}</span>
            <p v-if="budget.paused" class="rb-error" style="margin:0.45rem 0 0">AI is paused. Buy a pack or ask an admin for a grant.</p>
        </div>
        <div class="rb-token-widget-meter">
            <div class="rb-meter" :class="tone" :title="monthlyHint">
                <span :style="{ width: monthlyPct + '%' }"></span>
            </div>
            <div class="rb-token-widget-meta">
                <span>{{ monthlyHint }}</span>
                <span>{{ resetLabel }}</span>
                <span>Rollover {{ formatTokens(budget.rollover_balance) }}</span>
            </div>
        </div>
        <div class="rb-row-actions rb-token-widget-actions">
            <RouterLink class="rb-btn sm" to="/usage">Buy tokens</RouterLink>
            <RouterLink class="rb-btn sm ghost" to="/usage">Usage</RouterLink>
        </div>
    </section>
</template>
