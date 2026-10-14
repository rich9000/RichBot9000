const TARGET_RATE = 24000;

function downsample(input, fromRate, toRate) {
    if (fromRate === toRate) {
        return input;
    }
    const ratio = fromRate / toRate;
    const out = new Float32Array(Math.max(1, Math.round(input.length / ratio)));
    for (let i = 0; i < out.length; i += 1) {
        const idx = i * ratio;
        const i0 = Math.floor(idx);
        const i1 = Math.min(i0 + 1, input.length - 1);
        const frac = idx - i0;
        out[i] = input[i0] * (1 - frac) + input[i1] * frac;
    }
    return out;
}

function floatToPcm16Bytes(float32) {
    const pcm = new Int16Array(float32.length);
    for (let i = 0; i < float32.length; i += 1) {
        const s = Math.max(-1, Math.min(1, float32[i]));
        pcm[i] = s < 0 ? s * 0x8000 : s * 0x7fff;
    }
    return new Uint8Array(pcm.buffer);
}

export function bytesToBase64(bytes) {
    let binary = '';
    const chunk = 0x8000;
    for (let i = 0; i < bytes.length; i += chunk) {
        binary += String.fromCharCode(...bytes.subarray(i, i + chunk));
    }
    return btoa(binary);
}

export function base64ToBytes(b64) {
    const binary = atob(b64);
    const bytes = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i += 1) {
        bytes[i] = binary.charCodeAt(i);
    }
    return bytes;
}

export function pcm16BytesToFloat(bytes) {
    const aligned = bytes.byteOffset % 2 === 0 ? bytes : bytes.slice();
    const pcm = new Int16Array(aligned.buffer, aligned.byteOffset, Math.floor(aligned.byteLength / 2));
    const out = new Float32Array(pcm.length);
    for (let i = 0; i < pcm.length; i += 1) {
        out[i] = pcm[i] / 32768;
    }
    return out;
}

export async function unlockAudioContext(existing) {
    const ctx = existing || new (window.AudioContext || window.webkitAudioContext)();
    if (ctx.state === 'suspended') {
        await ctx.resume();
    }
    return ctx;
}

export function createPcmPlayer() {
    let ctx = null;
    let nextAt = 0;
    return {
        async play(base64, sampleRate = TARGET_RATE) {
            ctx = await unlockAudioContext(ctx);
            const floats = pcm16BytesToFloat(base64ToBytes(base64));
            if (!floats.length) {
                return;
            }
            const buffer = ctx.createBuffer(1, floats.length, sampleRate);
            buffer.getChannelData(0).set(floats);
            const src = ctx.createBufferSource();
            src.buffer = buffer;
            src.connect(ctx.destination);
            const start = Math.max(ctx.currentTime, nextAt);
            src.start(start);
            nextAt = start + buffer.duration;
        },
        reset() {
            nextAt = 0;
        },
    };
}

export async function startMicPcm(onChunk) {
    const stream = await navigator.mediaDevices.getUserMedia({
        audio: {
            channelCount: 1,
            echoCancellation: true,
            noiseSuppression: true,
            autoGainControl: true,
        },
    });
    const ctx = await unlockAudioContext();
    const source = ctx.createMediaStreamSource(stream);
    const processor = ctx.createScriptProcessor(2048, 1, 1);
    const silent = ctx.createGain();
    silent.gain.value = 0;
    source.connect(processor);
    processor.connect(silent);
    silent.connect(ctx.destination);
    processor.onaudioprocess = (event) => {
        event.outputBuffer.getChannelData(0).fill(0);
        const input = event.inputBuffer.getChannelData(0);
        const resampled = downsample(input, ctx.sampleRate, TARGET_RATE);
        onChunk(bytesToBase64(floatToPcm16Bytes(resampled)));
    };
    return {
        stream,
        stop() {
            try { processor.disconnect(); } catch { /* ignore */ }
            try { source.disconnect(); } catch { /* ignore */ }
            try { silent.disconnect(); } catch { /* ignore */ }
            stream.getTracks().forEach((t) => t.stop());
        },
    };
}

export function grabJpeg(video, quality = 0.6) {
    if (!video || !video.videoWidth) {
        return null;
    }
    const canvas = document.createElement('canvas');
    const w = Math.min(640, video.videoWidth);
    const h = Math.round((video.videoHeight / video.videoWidth) * w);
    canvas.width = w;
    canvas.height = h;
    const g = canvas.getContext('2d');
    g.drawImage(video, 0, 0, w, h);
    const dataUrl = canvas.toDataURL('image/jpeg', quality);
    return dataUrl.replace(/^data:image\/jpeg;base64,/, '');
}

export function startJpegLoop(video, onFrame, fps = 1) {
    const ms = Math.max(250, Math.round(1000 / fps));
    const timer = window.setInterval(() => {
        const jpeg = grabJpeg(video);
        if (jpeg) {
            onFrame(jpeg);
        }
    }, ms);
    return () => window.clearInterval(timer);
}

export function playAudioUrl(url) {
    const el = new Audio(url);
    el.play().catch(() => {});
    return el;
}

export async function playAudioBase64(b64, mime = 'audio/mpeg') {
    const bytes = base64ToBytes(b64);
    const blob = new Blob([bytes], { type: mime });
    const url = URL.createObjectURL(blob);
    const el = new Audio(url);
    el.onended = () => URL.revokeObjectURL(url);
    await el.play();
    return el;
}

export async function fetchTtsBlob(text, token) {
    const response = await fetch('/api/text-to-speech/stream', {
        method: 'POST',
        headers: {
            Accept: 'audio/mpeg',
            'Content-Type': 'application/json',
            ...(token ? { Authorization: `Bearer ${token}` } : {}),
        },
        body: JSON.stringify({ text, voice: 'alloy' }),
    });
    if (!response.ok) {
        throw new Error('Text-to-speech failed');
    }
    return response.blob();
}

export async function speakText(text, token) {
    const blob = await fetchTtsBlob(text, token);
    const url = URL.createObjectURL(blob);
    const el = new Audio(url);
    el.onended = () => URL.revokeObjectURL(url);
    await el.play();
    return el;
}

export function stopMedia(stream) {
    stream?.getTracks?.().forEach((t) => t.stop());
}
