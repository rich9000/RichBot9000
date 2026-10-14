export const AUDIO_TYPES = ['general', 'phone-tree', 'user', 'system', 'memo', 'stream'];

export function formatClock(seconds) {
    const n = Number(seconds);
    if (!Number.isFinite(n) || n < 0) {
        return '0:00';
    }
    const total = Math.floor(n);
    const mins = Math.floor(total / 60);
    const secs = String(total % 60).padStart(2, '0');
    return `${mins}:${secs}`;
}

export function bufferToWav(buffer) {
    const numChannels = buffer.numberOfChannels;
    const sampleRate = buffer.sampleRate;
    const bytesPerSample = 2;
    const blockAlign = numChannels * bytesPerSample;
    const wav = new ArrayBuffer(44 + buffer.length * blockAlign);
    const view = new DataView(wav);

    writeString(view, 0, 'RIFF');
    view.setUint32(4, 36 + buffer.length * blockAlign, true);
    writeString(view, 8, 'WAVE');
    writeString(view, 12, 'fmt ');
    view.setUint32(16, 16, true);
    view.setUint16(20, 1, true);
    view.setUint16(22, numChannels, true);
    view.setUint32(24, sampleRate, true);
    view.setUint32(28, sampleRate * blockAlign, true);
    view.setUint16(32, blockAlign, true);
    view.setUint16(34, 16, true);
    writeString(view, 36, 'data');
    view.setUint32(40, buffer.length * blockAlign, true);

    const channelData = buffer.getChannelData(0);
    let offset = 44;
    for (let i = 0; i < channelData.length; i++, offset += 2) {
        const s = Math.max(-1, Math.min(1, channelData[i]));
        view.setInt16(offset, s < 0 ? s * 0x8000 : s * 0x7FFF, true);
    }

    return new Blob([wav], { type: 'audio/wav' });
}

export function pcmChunksToBuffer(ctx, chunks) {
    const length = chunks.reduce((sum, chunk) => sum + chunk.length, 0);
    const merged = new Float32Array(length);
    let offset = 0;
    for (const chunk of chunks) {
        merged.set(chunk, offset);
        offset += chunk.length;
    }
    const buffer = ctx.createBuffer(1, merged.length, ctx.sampleRate);
    buffer.copyToChannel(merged, 0);
    return buffer;
}

export async function decodeAudioBlob(blob) {
    const ctx = new (window.AudioContext || window.webkitAudioContext)();
    try {
        const copy = blob.slice(0, blob.size, blob.type || 'audio/wav');
        const buffer = await ctx.decodeAudioData(await copy.arrayBuffer());
        return buffer;
    } finally {
        await ctx.close();
    }
}

export function sliceAudioBuffer(source, startSec, endSec) {
    const start = Math.max(0, startSec);
    const end = Math.min(source.duration, endSec);
    if (!(end > start)) {
        throw new Error('End must be after start.');
    }
    const frameCount = Math.max(1, Math.floor((end - start) * source.sampleRate));
    const sliced = new AudioBuffer({
        numberOfChannels: source.numberOfChannels,
        length: frameCount,
        sampleRate: source.sampleRate,
    });
    const from = Math.floor(start * source.sampleRate);
    for (let channel = 0; channel < source.numberOfChannels; channel++) {
        sliced.copyToChannel(
            source.getChannelData(channel).subarray(from, from + frameCount),
            channel,
        );
    }
    return sliced;
}

function writeString(view, offset, value) {
    for (let i = 0; i < value.length; i++) {
        view.setUint8(offset + i, value.charCodeAt(i));
    }
}
