<script setup>
import { computed, ref } from 'vue';
import { snippet } from '../format';

const props = defineProps({
    text: { type: String, default: '' },
    limit: { type: Number, default: 90 },
    lines: { type: Number, default: 2 },
});

const open = ref(false);
const clean = computed(() => String(props.text || '').trim());
const collapsed = computed(() => snippet(clean.value, props.limit));
const long = computed(() => {
    if (!clean.value) {
        return false;
    }
    return collapsed.value !== clean.value.replace(/\s+/g, ' ').trim() || /\n/.test(clean.value);
});

function toggle() {
    if (!long.value) {
        return;
    }
    open.value = !open.value;
}
</script>

<template>
    <div
        v-if="clean"
        class="rb-expand"
        :class="{ on: open, more: long }"
        :style="{ '--rb-expand-lines': lines }"
        :role="long ? 'button' : undefined"
        :tabindex="long ? 0 : undefined"
        :aria-expanded="long ? open : undefined"
        :title="long ? (open ? 'Click to collapse' : 'Click to expand') : undefined"
        @click.stop="toggle"
        @keydown.enter.prevent="toggle"
        @keydown.space.prevent="toggle"
    >{{ open ? clean : collapsed }}</div>
</template>
