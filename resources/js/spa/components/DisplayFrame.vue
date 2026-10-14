<script setup>
import { onBeforeUnmount, ref, watch } from 'vue';

const props = defineProps({
    html: { type: String, default: '' },
    title: { type: String, default: 'Live display' },
});

const frame = ref(null);
let lastHtml = '';

function paint() {
    const next = props.html || '';
    if (next === lastHtml) {
        return;
    }
    lastHtml = next;
    if (frame.value) {
        frame.value.srcdoc = next;
    }
}

watch(() => props.html, paint, { immediate: true });
onBeforeUnmount(() => {
    lastHtml = '';
});
</script>

<template>
    <iframe
        ref="frame"
        class="rb-display-frame"
        :title="title"
        sandbox="allow-scripts allow-forms"
    ></iframe>
</template>
