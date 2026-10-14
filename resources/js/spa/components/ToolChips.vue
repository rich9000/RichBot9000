<script setup>
import { computed, ref } from 'vue';

const props = defineProps({
    tools: { type: Array, default: () => [] },
    preview: { type: Number, default: 2 },
    many: { type: Number, default: 4 },
});

const open = ref(false);
const list = computed(() => (Array.isArray(props.tools) ? props.tools : []));
const count = computed(() => list.value.length);
const names = computed(() => list.value.map((row) => row?.name || '').filter(Boolean));
const lots = computed(() => count.value >= props.many);

const shown = computed(() => {
    if (!count.value) {
        return [];
    }
    if (open.value) {
        return names.value;
    }
    if (lots.value) {
        return [];
    }
    return names.value.slice(0, props.preview);
});

const hidden = computed(() => {
    if (open.value || lots.value) {
        return 0;
    }
    return Math.max(0, count.value - shown.value.length);
});

const expandable = computed(() => count.value > props.preview);

function toggle() {
    if (!expandable.value) {
        return;
    }
    open.value = !open.value;
}
</script>

<template>
    <div
        class="rb-tool-chips"
        :class="{ on: open, more: expandable }"
        :role="expandable ? 'button' : undefined"
        :tabindex="expandable ? 0 : undefined"
        :aria-expanded="expandable ? open : undefined"
        :title="expandable ? (open ? 'Click to collapse' : names.join(', ') || `${count} tools`) : undefined"
        @click.stop="toggle"
        @keydown.enter.prevent="toggle"
        @keydown.space.prevent="toggle"
    >
        <span v-if="count" class="rb-pill">{{ count }}{{ shown.length ? '' : (count === 1 ? ' tool' : ' tools') }}</span>
        <span v-for="(name, index) in shown" :key="index" class="rb-pill" :title="name">{{ name }}</span>
        <span v-if="hidden" class="rb-muted">+{{ hidden }}</span>
        <span v-else-if="!count" class="rb-muted">none</span>
    </div>
</template>
