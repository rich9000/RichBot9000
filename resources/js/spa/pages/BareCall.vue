<script setup>
import { onBeforeUnmount } from 'vue';
import CallStart from '../components/CallStart.vue';
import CallWidget from '../components/CallWidget.vue';
import { useCallStore } from '../stores/call';

const call = useCallStore();

onBeforeUnmount(() => {
    if (call.active) {
        call.minimize();
    }
});
</script>

<template>
    <CallWidget v-if="call.widgetOpen" />
    <CallStart v-show="!call.widgetOpen" title="Call" />
</template>
