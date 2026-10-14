<script setup>
import { onMounted, onUnmounted } from 'vue';

defineProps({
    title: { type: String, required: true },
    sheet: { type: Boolean, default: false },
});

const emit = defineEmits(['close']);

function onBackdrop(event) {
    if (event.target === event.currentTarget) {
        emit('close');
    }
}

function onKey(event) {
    if (event.key === 'Escape') {
        emit('close');
    }
}

onMounted(() => {
    document.addEventListener('keydown', onKey);
    document.body.style.overflow = 'hidden';
});

onUnmounted(() => {
    document.removeEventListener('keydown', onKey);
    document.body.style.overflow = '';
});
</script>

<template>
    <Teleport to="body">
        <div class="rb-modal-back" :class="{ sheet }" @click="onBackdrop">
            <div class="rb-modal rb-modal-form" role="dialog" aria-modal="true" :aria-label="title">
                <header class="rb-modal-head">
                    <h2>{{ title }}</h2>
                    <button class="rb-btn ghost sm" type="button" @click="$emit('close')">Close</button>
                </header>
                <div class="rb-modal-body">
                    <slot />
                </div>
            </div>
        </div>
    </Teleport>
</template>
