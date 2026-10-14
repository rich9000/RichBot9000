<script setup>
import { computed } from 'vue';
import { useRoute } from 'vue-router';

const route = useRoute();
const title = computed(() => route.meta.title || 'Coming soon');
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>{{ title }}</h1>
            <p class="rb-muted">This screen still lives in the classic UI. Ask Easy mode to file a note if you want it in /app next.</p>
        </div>
    </div>
    <section class="rb-card">
        <p>Open the classic UI for the original version of this tool.</p>
        <p class="rb-row-actions" style="margin-top:1rem">
            <a class="rb-btn" href="/webapp">Open classic UI</a>
        </p>
    </section>
</template>
