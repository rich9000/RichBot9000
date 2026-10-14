import { api } from './api/client';
import { bufferToWav, pcmChunksToBuffer } from './audioWav';
import { micErrorMessage } from './micError';

const HOLD_MS = 400;
const MIN_SECONDS = 0.45;

export async function transcribeBlob(blob, filename = 'talk.wav') {
    const body = new FormData();
    body.append('audio', blob, filename);
    const data = await api.post('/easy-mode/transcribe', body);
    const text = String(data.text || '').trim();
    if (!text) {
        throw new Error('Could not hear anything.');
    }
    return text;
}

export function createHoldToTalk({ onText, onError, onState } = {}) {
    let ctx = null;
    let stream = null;
    let source = null;
    let processor = null;
    let silent = null;
    let chunks = [];
    let recording = false;
    let transcribing = false;
    let starting = false;
    let toggleMode = false;
    let holding = false;
    let startedAt = 0;
    let token = 0;

    function setState(extra = {}) {
        onState?.({ recording, transcribing, toggleMode, starting, ...extra });
    }

    function teardown() {
        try { processor?.disconnect(); } catch { /* already down */ }
        try { source?.disconnect(); } catch { /* already down */ }
        try { silent?.disconnect(); } catch { /* already down */ }
        processor = null;
        source = null;
        silent = null;
        stream?.getTracks()?.forEach((track) => track.stop());
        stream = null;
        if (ctx) {
            ctx.close().catch(() => {});
            ctx = null;
        }
    }

    async function beginRecord() {
        const mine = ++token;
        stream = await navigator.mediaDevices.getUserMedia({
            audio: {
                channelCount: 1,
                echoCancellation: true,
                noiseSuppression: true,
            },
        });
        ctx = new (window.AudioContext || window.webkitAudioContext)();
        if (ctx.state === 'suspended') {
            await ctx.resume();
        }
        if (mine !== token) {
            teardown();
            return false;
        }
        chunks = [];
        source = ctx.createMediaStreamSource(stream);
        processor = ctx.createScriptProcessor(4096, 1, 1);
        silent = ctx.createGain();
        silent.gain.value = 0;
        processor.onaudioprocess = (event) => {
            if (!recording) {
                return;
            }
            chunks.push(new Float32Array(event.inputBuffer.getChannelData(0)));
        };
        source.connect(processor);
        processor.connect(silent);
        silent.connect(ctx.destination);
        recording = true;
        return true;
    }

    async function finish(send) {
        token += 1;
        starting = false;
        holding = false;
        recording = false;
        const usedCtx = ctx;
        const usedChunks = chunks;
        chunks = [];
        toggleMode = false;

        let blob = null;
        if (send && usedCtx && usedChunks.length) {
            try {
                const buffer = pcmChunksToBuffer(usedCtx, usedChunks);
                if (buffer.duration >= MIN_SECONDS) {
                    blob = bufferToWav(buffer);
                }
            } catch {
                blob = null;
            }
        }
        teardown();

        if (!send) {
            transcribing = false;
            setState({ recording: false, transcribing: false, toggleMode: false, starting: false });
            return;
        }
        if (!blob) {
            setState({ recording: false, transcribing: false, toggleMode: false, starting: false });
            onError?.('Say something, then tap to send.');
            return;
        }

        transcribing = true;
        setState({ recording: false, transcribing: true, toggleMode: false, starting: false });
        try {
            const text = await transcribeBlob(blob, 'talk.wav');
            transcribing = false;
            setState({ transcribing: false });
            await onText?.(text);
        } catch (e) {
            transcribing = false;
            setState({ transcribing: false });
            onError?.(e.data?.message || e.message || 'Could not hear anything.');
        }
    }

    async function start(event) {
        if (transcribing || starting) {
            return;
        }
        if (recording) {
            await finish(true);
            return;
        }
        onError?.('');
        starting = true;
        holding = true;
        toggleMode = false;
        startedAt = Date.now();
        setState({ starting: true, toggleMode: false });
        try {
            event?.currentTarget?.setPointerCapture?.(event.pointerId);
        } catch {
            /* capture is optional */
        }
        try {
            const ok = await beginRecord();
            starting = false;
            if (!ok) {
                setState({ starting: false, recording: false });
                return;
            }
            if (!holding) {
                toggleMode = true;
            }
            setState({ recording: true, starting: false, toggleMode });
        } catch (e) {
            starting = false;
            holding = false;
            recording = false;
            teardown();
            setState({ recording: false, starting: false, toggleMode: false });
            onError?.(micErrorMessage(e));
        }
    }

    async function stop() {
        holding = false;
        if (transcribing) {
            return;
        }
        if (starting) {
            toggleMode = true;
            setState({ starting: true, toggleMode: true });
            return;
        }
        if (!recording) {
            return;
        }
        if (toggleMode || Date.now() - startedAt < HOLD_MS) {
            toggleMode = true;
            setState({ recording: true, toggleMode: true });
            return;
        }
        await finish(true);
    }

    function cancel() {
        if (toggleMode || transcribing) {
            return;
        }
        if (starting || recording) {
            finish(false);
        }
    }

    function destroy() {
        token += 1;
        recording = false;
        transcribing = false;
        starting = false;
        toggleMode = false;
        holding = false;
        teardown();
    }

    return { start, stop, cancel, destroy };
}
