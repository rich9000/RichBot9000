<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { createHoldToTalk } from '../holdToTalk';
import { micErrorMessage } from '../micError';
import { skipQueuedAudio, setSkipQueuedAudio } from '../voiceClient';

const props = defineProps({
    modelValue: { type: String, default: '' },
    placeholder: { type: String, default: 'Type a message…' },
    disabled: { type: Boolean, default: false },
    sending: { type: Boolean, default: false },
    canSend: { type: Boolean, default: true },
    canCall: { type: Boolean, default: false },
    callStatus: { type: String, default: 'idle' },
    attach: { type: Boolean, default: false },
    compact: { type: Boolean, default: false },
    rows: { type: Number, default: 2 },
});

const emit = defineEmits(['update:modelValue', 'send', 'stop', 'call', 'hangup', 'attach', 'error']);

const fileInput = ref(null);
const recording = ref(false);
const transcribing = ref(false);
const talkToggle = ref(false);
const talkStarting = ref(false);
const testingMic = ref(false);
const micLevel = ref(0);
const micHeard = ref(false);

let micStream = null;
let micContext = null;
let micRaf = 0;

const inCall = computed(() => props.callStatus === 'listening' || props.callStatus === 'connecting');
const holdBusy = computed(() => recording.value || transcribing.value || talkStarting.value);
const talkLocked = computed(() => props.disabled || props.sending || inCall.value || testingMic.value || !props.canSend);
const sendLocked = computed(() => props.disabled || holdBusy.value || inCall.value || !props.canSend);
const talkLabel = computed(() => {
    if (transcribing.value) {
        return 'Hearing…';
    }
    if (talkToggle.value) {
        return 'Tap to send';
    }
    if (recording.value || talkStarting.value) {
        return 'Listening…';
    }
    return 'Hold to talk';
});
const callLabel = computed(() => {
    if (props.callStatus === 'connecting') {
        return 'Connecting…';
    }
    if (props.callStatus === 'listening') {
        return 'Hang up';
    }
    return 'Voice call';
});
const testMicLabel = computed(() => {
    if (!testingMic.value) {
        return 'Test microphone';
    }
    return micHeard.value ? 'Hearing you — stop' : 'Speak… stop';
});

function stopMicTest() {
    if (micRaf) {
        cancelAnimationFrame(micRaf);
        micRaf = 0;
    }
    if (micStream) {
        micStream.getTracks().forEach((track) => track.stop());
        micStream = null;
    }
    if (micContext) {
        micContext.close().catch(() => {});
        micContext = null;
    }
    testingMic.value = false;
    micLevel.value = 0;
    micHeard.value = false;
}

async function startMicTest() {
    if (testingMic.value || inCall.value || holdBusy.value) {
        return;
    }
    emit('error', '');
    if (!navigator.mediaDevices?.getUserMedia) {
        emit('error', 'This browser cannot use a microphone.');
        return;
    }
    try {
        const stream = await navigator.mediaDevices.getUserMedia({
            audio: { echoCancellation: true, noiseSuppression: true },
        });
        const context = new (window.AudioContext || window.webkitAudioContext)();
        if (context.state === 'suspended') {
            await context.resume();
        }
        const source = context.createMediaStreamSource(stream);
        const analyser = context.createAnalyser();
        analyser.fftSize = 256;
        const monitor = context.createGain();
        monitor.gain.value = 0.65;
        source.connect(analyser);
        source.connect(monitor);
        monitor.connect(context.destination);

        micStream = stream;
        micContext = context;
        testingMic.value = true;
        micHeard.value = false;

        const samples = new Uint8Array(analyser.frequencyBinCount);
        const tick = () => {
            if (!testingMic.value) {
                return;
            }
            analyser.getByteTimeDomainData(samples);
            let peak = 0;
            for (let i = 0; i < samples.length; i++) {
                peak = Math.max(peak, Math.abs(samples[i] - 128));
            }
            const level = Math.min(1, peak / 40);
            micLevel.value = level;
            if (level > 0.12) {
                micHeard.value = true;
            }
            micRaf = requestAnimationFrame(tick);
        };
        micRaf = requestAnimationFrame(tick);
    } catch (e) {
        stopMicTest();
        emit('error', micErrorMessage(e));
    }
}

function toggleMicTest() {
    if (testingMic.value) {
        stopMicTest();
        return;
    }
    startMicTest();
}

const talk = createHoldToTalk({
    onText: (text) => emit('send', text),
    onError: (message) => emit('error', message),
    onState: (state) => {
        recording.value = Boolean(state.recording);
        transcribing.value = Boolean(state.transcribing);
        talkToggle.value = Boolean(state.toggleMode);
        talkStarting.value = Boolean(state.starting);
    },
});

function onSend() {
    if (sendLocked.value) {
        return;
    }
    const text = String(props.modelValue || '').trim();
    if (!text) {
        return;
    }
    emit('send', text);
}

function startHold(event) {
    if (talkLocked.value) {
        return;
    }
    stopMicTest();
    emit('error', '');
    talk.start(event);
}

function stopHold() {
    talk.stop();
}

function cancelHold() {
    talk.cancel();
}

watch(inCall, (live) => {
    if (live) {
        stopMicTest();
    }
});

onBeforeUnmount(() => {
    stopMicTest();
    talk.destroy();
});
</script>

<template>
    <form
        class="rb-chat-composer"
        :class="{ 'rb-easy-row': compact, 'rb-composer-call': inCall }"
        @submit.prevent="onSend"
    >
        <input v-if="attach" ref="fileInput" type="file" multiple hidden @change="emit('attach', $event)">
        <button
            v-if="attach"
            class="rb-btn ghost sm rb-attach"
            type="button"
            :disabled="sendLocked"
            title="Attach a text file"
            @click="fileInput?.click()"
        >Attach</button>
        <textarea
            class="rb-textarea"
            :rows="rows"
            :placeholder="inCall ? 'Hang up to type.' : placeholder"
            :value="modelValue"
            :disabled="sendLocked"
            @input="emit('update:modelValue', $event.target.value)"
            @keydown.enter.exact.prevent="onSend"
        ></textarea>
        <button
            v-if="sending"
            class="rb-btn danger"
            type="button"
            @click="emit('stop')"
        >Stop</button>
        <button
            v-else
            class="rb-btn"
            type="submit"
            :disabled="sendLocked || !String(modelValue || '').trim()"
        >Send</button>
        <button
            class="rb-btn rb-easy-talk"
            :class="{ talking: recording }"
            type="button"
            :disabled="talkLocked"
            :title="talkToggle ? 'Tap again to send what you said' : 'Hold to talk, then release to send. Tap once to start and again to send.'"
            @pointerdown.prevent="startHold"
            @pointerup="stopHold"
            @pointercancel="cancelHold"
        >{{ talkLabel }}</button>
        <label
            class="rb-switch rb-skip-audio"
            title="If you start talking, skip speech that was still waiting to play"
        >
            <input
                type="checkbox"
                :checked="skipQueuedAudio"
                :disabled="disabled"
                @change="setSkipQueuedAudio($event.target.checked)"
            >
            Skip old speech
        </label>
        <button
            v-if="inCall"
            class="rb-btn danger"
            type="button"
            @click="emit('hangup')"
        >{{ callLabel }}</button>
        <button
            v-else
            class="rb-btn ghost"
            type="button"
            :disabled="!canCall || sending || holdBusy || disabled || testingMic"
            :title="canCall ? 'Start a live voice call with this assistant' : 'Wait until the chat starts'"
            @click.prevent="emit('call')"
        >{{ callLabel }}</button>
        <button
            v-if="!inCall"
            class="rb-btn ghost rb-mic-test"
            :class="{ on: testingMic, heard: micHeard }"
            type="button"
            :disabled="disabled || sending || holdBusy"
            :title="testingMic ? 'Stop the microphone test' : 'Check that this browser can hear you. Nothing is sent.'"
            @click="toggleMicTest"
        >
            <span>{{ testMicLabel }}</span>
            <span v-if="testingMic" class="rb-mic-meter" aria-hidden="true">
                <i :style="{ width: `${Math.round(micLevel * 100)}%` }"></i>
            </span>
        </button>
    </form>
</template>
