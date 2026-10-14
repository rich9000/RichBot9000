import { onUnmounted, ref } from 'vue';
import { bufferToWav, formatClock, pcmChunksToBuffer } from './audioWav';

export function useMicRecorder() {
    const recording = ref(false);
    const elapsed = ref('0:00');
    const previewUrl = ref('');
    const blob = ref(null);

    let ctx = null;
    let stream = null;
    let source = null;
    let processor = null;
    let silent = null;
    let chunks = [];
    let timer = 0;
    let startedAt = 0;

    function revoke() {
        if (previewUrl.value) {
            URL.revokeObjectURL(previewUrl.value);
            previewUrl.value = '';
        }
    }

    function stopTracks() {
        stream?.getTracks().forEach((track) => track.stop());
        stream = null;
        try { source?.disconnect(); } catch (e) { /* already down */ }
        try { processor?.disconnect(); } catch (e) { /* already down */ }
        try { silent?.disconnect(); } catch (e) { /* already down */ }
        source = null;
        processor = null;
        silent = null;
        if (ctx) {
            ctx.close().catch(() => {});
            ctx = null;
        }
        if (timer) {
            window.clearInterval(timer);
            timer = 0;
        }
        recording.value = false;
        elapsed.value = '0:00';
    }

    async function start() {
        stopTracks();
        revoke();
        blob.value = null;
        chunks = [];
        stream = await navigator.mediaDevices.getUserMedia({ audio: true });
        ctx = new (window.AudioContext || window.webkitAudioContext)();
        if (ctx.state === 'suspended') {
            await ctx.resume();
        }
        source = ctx.createMediaStreamSource(stream);
        processor = ctx.createScriptProcessor(4096, 1, 1);
        silent = ctx.createGain();
        silent.gain.value = 0;
        processor.onaudioprocess = (event) => {
            if (!recording.value) {
                return;
            }
            chunks.push(new Float32Array(event.inputBuffer.getChannelData(0)));
        };
        source.connect(processor);
        processor.connect(silent);
        silent.connect(ctx.destination);
        recording.value = true;
        startedAt = Date.now();
        timer = window.setInterval(() => {
            elapsed.value = formatClock((Date.now() - startedAt) / 1000);
        }, 250);
    }

    async function stop() {
        if (!recording.value || !ctx) {
            stopTracks();
            return null;
        }
        if (!chunks.length) {
            stopTracks();
            throw new Error('Nothing was recorded.');
        }
        const buffer = pcmChunksToBuffer(ctx, chunks);
        const wav = bufferToWav(buffer);
        stopTracks();
        blob.value = wav;
        revoke();
        previewUrl.value = URL.createObjectURL(wav);
        return wav;
    }

    function reset() {
        stopTracks();
        revoke();
        blob.value = null;
        chunks = [];
    }

    onUnmounted(reset);

    return { recording, elapsed, previewUrl, blob, start, stop, reset };
}
