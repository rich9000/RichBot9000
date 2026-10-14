<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useCallStore } from '../stores/call';

const call = useCallStore();
const now = ref(Date.now());
let tick = 0;

onMounted(() => {
    tick = window.setInterval(() => {
        now.value = Date.now();
    }, 1000);
});

onBeforeUnmount(() => {
    window.clearInterval(tick);
});

const elapsed = computed(() => {
    if (!call.startedAt) {
        return '0:00';
    }
    const seconds = Math.max(0, Math.floor((now.value - call.startedAt) / 1000));
    const mins = Math.floor(seconds / 60);
    const secs = String(seconds % 60).padStart(2, '0');
    return `${mins}:${secs}`;
});
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Call</h1>
            <p class="rb-muted">Live in this page. Minimize sends it to the call tray.</p>
        </div>
    </div>
    <p v-if="call.error" class="rb-error">{{ call.error }}</p>
    <div class="rb-card rb-call-widget">
        <p class="rb-call-elapsed">{{ elapsed }}</p>
        <p class="rb-call-status">{{ call.status || 'In progress' }}</p>
        <p class="rb-muted">{{ call.summary || call.label || 'Call' }}</p>
        <p v-if="call.room" class="rb-muted">Room {{ call.room }}</p>
        <div class="rb-call-actions">
            <button
                v-if="call.joined && call.talking"
                class="rb-btn ghost"
                type="button"
                @click="call.mute()"
            >Mute</button>
            <button
                v-else
                class="rb-btn"
                type="button"
                :disabled="!call.joined && !call.ticket"
                @click="call.talk()"
            >Talk</button>
            <button class="rb-btn ghost" type="button" @click="call.minimize()">Minimize</button>
            <button class="rb-btn danger" type="button" @click="call.hangup()">End call</button>
        </div>
    </div>
</template>
