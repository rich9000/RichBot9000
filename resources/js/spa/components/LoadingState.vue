<script setup>
defineProps({
    label: { type: String, default: 'Loading…' },
});
</script>

<template>
    <p class="rb-loading" role="status">
        <span class="rb-spinner" aria-hidden="true"></span>
        {{ label }}
    </p>
</template>
