import { micErrorMessage } from './micError';
import { startMicPcm } from './remoteRichbotMedia';

const WS_URL = 'wss://api.openai.com/v1/realtime';

function transcriptFromEvent(data) {
    if (!data || typeof data !== 'object') {
        return { delta: '', complete: '' };
    }
    const delta = String(data.delta || data.text || '');
    const complete = String(data.transcript || data.text || '');
    return { delta, complete };
}

export async function startTeleprompterStt({
    clientSecret,
    onDelta,
    onComplete,
    onError,
    onStatus,
    onUsage,
} = {}) {
    if (!clientSecret) {
        throw new Error('Missing transcription session.');
    }

    let closed = false;
    let mic = null;
    let ws = null;
    let partial = '';
    const pending = [];

    function fail(error) {
        if (closed) {
            return;
        }
        const message = typeof error === 'string' ? error : micErrorMessage(error) || error?.message || 'Live transcription failed.';
        onError?.(message);
    }

    function sendAudio(audio) {
        if (closed) {
            return;
        }
        if (!ws || ws.readyState !== WebSocket.OPEN) {
            pending.push(audio);
            if (pending.length > 40) {
                pending.shift();
            }
            return;
        }
        ws.send(JSON.stringify({
            type: 'input_audio_buffer.append',
            audio,
        }));
    }

    function handleMessage(raw) {
        let data;
        try {
            data = JSON.parse(raw);
        } catch {
            return;
        }
        const type = String(data.type || '');
        if (data.usage || data.response?.usage) {
            onUsage?.(data.usage || data.response.usage);
        }
        if (type === 'error') {
            fail(data.error?.message || data.message || 'Live transcription failed.');
            return;
        }
        if (type === 'conversation.item.input_audio_transcription.delta'
            || type === 'input_audio_transcription.delta'
            || type === 'transcript.delta') {
            const { delta, complete } = transcriptFromEvent(data);
            const piece = delta || complete;
            if (!piece) {
                return;
            }
            partial = delta ? `${partial}${delta}` : complete;
            onDelta?.(piece, partial);
            return;
        }
        if (type === 'conversation.item.input_audio_transcription.completed'
            || type === 'input_audio_transcription.completed'
            || type === 'transcript.complete') {
            const { complete, delta } = transcriptFromEvent(data);
            const text = [complete, partial, delta]
                .map((part) => String(part || '').trim())
                .reduce((best, part) => (part.length > best.length ? part : best), '');
            partial = '';
            if (text) {
                onComplete?.(text);
            }
        }
    }

    try {
        mic = await startMicPcm(sendAudio);
    } catch (error) {
        throw new Error(micErrorMessage(error));
    }

    ws = new WebSocket(WS_URL, [
        'realtime',
        `openai-insecure-api-key.${clientSecret}`,
    ]);

    try {
        await new Promise((resolve, reject) => {
            const timer = setTimeout(() => {
                reject(new Error('Live transcription timed out.'));
            }, 12000);
            ws.onopen = () => {
                clearTimeout(timer);
                resolve();
            };
            ws.onerror = () => {
                clearTimeout(timer);
                reject(new Error('Could not connect to live transcription.'));
            };
        });
    } catch (error) {
        closed = true;
        try { mic?.stop(); } catch { /* ignore */ }
        try { ws.close(); } catch { /* ignore */ }
        throw error;
    }

    ws.onmessage = (event) => handleMessage(event.data);
    ws.onerror = () => fail('Live transcription dropped.');
    ws.onclose = (event) => {
        if (!closed) {
            const detail = String(event.reason || '').trim();
            fail(detail || 'Live transcription ended.');
        }
    };
    pending.splice(0).forEach(sendAudio);

    onStatus?.('listening');

    return {
        stop() {
            closed = true;
            onStatus?.('idle');
            try { mic?.stop(); } catch { /* ignore */ }
            mic = null;
            if (ws && (ws.readyState === WebSocket.OPEN || ws.readyState === WebSocket.CONNECTING)) {
                try { ws.close(); } catch { /* ignore */ }
            }
            ws = null;
        },
    };
}
