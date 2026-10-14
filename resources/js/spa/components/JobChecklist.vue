<script setup>
import { computed } from 'vue';

const props = defineProps({
    job: { type: Object, default: null },
    compact: { type: Boolean, default: false },
});
const emit = defineEmits(['cancel']);

const visible = computed(() => Boolean(props.job?.id));
const canCancel = computed(() => {
    const status = props.job?.status;
    return visible.value && ['planning', 'running', 'waiting_approval', 'waiting_user'].includes(status);
});

const waves = computed(() => {
    const groups = [];
    for (const step of props.job?.steps || []) {
        const wave = Number(step.wave ?? 0);
        const last = groups[groups.length - 1];
        if (last && last.wave === wave) {
            last.steps.push(step);
        } else {
            groups.push({ wave, steps: [step] });
        }
    }
    return groups;
});

function pillClass(status) {
    if (status === 'done') {
        return 'ok';
    }
    if (status === 'failed') {
        return 'bad';
    }
    if (status === 'running') {
        return 'on';
    }
    if (status === 'waiting_approval' || status === 'waiting_user' || status === 'planning') {
        return 'warn';
    }
    return '';
}

function statusLabel(status) {
    return ({
        pending: 'pending',
        running: 'running',
        waiting_approval: 'waiting approval',
        waiting_user: 'needs you',
        done: 'done',
        failed: 'failed',
        planning: 'planning',
    })[status] || status;
}

function stepTitle(step) {
    const kind = step.kind && step.kind !== 'do' ? `${step.kind} · ` : '';
    const dept = step.assistant_name ? `${step.assistant_name} · ` : '';
    return `${kind}${dept}${statusLabel(step.status)}`;
}
</script>

<template>
    <div v-if="visible" class="rb-job" :class="{ compact }">
        <p class="rb-job-goal">
            <span class="rb-pill" :class="pillClass(job.status)">{{ statusLabel(job.status) }}</span>
            <span>{{ job.goal }}</span>
            <button
                v-if="canCancel"
                class="rb-btn sm ghost"
                type="button"
                @click="emit('cancel')"
            >Cancel job</button>
        </p>
        <div class="rb-job-waves">
            <p v-for="group in waves" :key="group.wave" class="rb-job-steps">
                <span v-if="group.steps.length > 1" class="rb-muted">wave {{ group.wave }}</span>
                <span
                    v-for="step in group.steps"
                    :key="step.id"
                    class="rb-pill"
                    :class="pillClass(step.status)"
                    :title="stepTitle(step)"
                >{{ step.label }}</span>
            </p>
        </div>
    </div>
</template>
