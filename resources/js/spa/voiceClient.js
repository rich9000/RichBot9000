import { ref } from 'vue';
import { api } from './api/client';
import { micErrorMessage } from './micError';

const HOST_ID = 'rb-voice-host';

const SKIP_AUDIO_KEY = 'rb-skip-queued-audio';

let client = null;
let sharedAudioContext = null;
export const voiceLive = ref(false);
export const skipQueuedAudio = ref(readSkipQueuedAudio());

function readSkipQueuedAudio() {
    try {
        return localStorage.getItem(SKIP_AUDIO_KEY) !== '0';
    } catch (e) {
        return true;
    }
}

export function setSkipQueuedAudio(enabled) {
    skipQueuedAudio.value = Boolean(enabled);
    try {
        localStorage.setItem(SKIP_AUDIO_KEY, skipQueuedAudio.value ? '1' : '0');
    } catch (e) {
        /* private mode */
    }
    if (client && typeof client.setSkipQueuedAudio === 'function') {
        client.setSkipQueuedAudio(skipQueuedAudio.value);
    }
}

function ensureHost() {
    let host = document.getElementById(HOST_ID);
    if (!host) {
        host = document.createElement('div');
        host.id = HOST_ID;
        host.className = 'rb-voice-host';
        host.setAttribute('aria-hidden', 'true');
        document.body.appendChild(host);
    }
    host.innerHTML = '';
    return host;
}

export function isVoiceConnected() {
    return Boolean(client?.isConnected);
}

export async function unlockAudio() {
    if (!sharedAudioContext) {
        sharedAudioContext = new (window.AudioContext || window.webkitAudioContext)();
        window.__rbAudioContext = sharedAudioContext;
    }
    if (sharedAudioContext.state === 'suspended') {
        await sharedAudioContext.resume();
    }
    return sharedAudioContext;
}

export async function joinCallRoom({ ticket, assistantId = '', talk = false, onStatus, onError }) {
    stopVoice();
    if (!ticket) {
        throw new Error('Missing voice ticket.');
    }
    if (talk) {
        if (!navigator.mediaDevices?.getUserMedia) {
            throw new Error('This browser cannot use the microphone.');
        }
        const probe = await navigator.mediaDevices.getUserMedia({ audio: true });
        probe.getTracks().forEach((track) => track.stop());
    } else {
        await unlockAudio();
    }
    const RichbotClient = window.RichbotClient;
    if (!RichbotClient) {
        throw new Error('Voice client is not loaded.');
    }

    ensureHost();
    const wsBase = window.appConfig?.wsUrlAlt || 'wss://richbot9000.com:9502';
    client = new RichbotClient(HOST_ID, {
        wsUrl: `${wsBase.replace(/\/$/, '')}/webclient`,
        ticket,
        assistantId: assistantId || '',
        autoConnect: false,
        autoStartRecording: Boolean(talk),
            showFormControls: false,
            showChatLog: false,
            initialVolume: 1,
            skipQueuedAudio: skipQueuedAudio.value,
        });
    client.on('connected', () => onStatus?.(talk ? 'listening' : 'connected'));
    client.on('ended', () => onStatus?.('ended'));
    client.on('disconnected', () => {
        onStatus?.('idle');
        client = null;
    });
    client.on('error', (error) => onError?.(error));
    onStatus?.('connecting');
    await client.connect();
}

export async function setCallTalking(enabled) {
    if (!client) {
        return;
    }
    if (enabled && !navigator.mediaDevices?.getUserMedia) {
        throw new Error('This browser cannot use the microphone.');
    }
    client.toggleMicrophone(Boolean(enabled));
}

function voiceErrorMessage(error) {
    return micErrorMessage(error);
}

export async function startVoice({ conversationId, onTranscript, onStatus, onError }) {
    stopVoice();
    if (!conversationId) {
        throw new Error('Start a chat before talking.');
    }
    if (!navigator.mediaDevices?.getUserMedia) {
        throw new Error('This browser cannot use the microphone.');
    }
    const RichbotClient = window.RichbotClient;
    if (!RichbotClient) {
        throw new Error('Voice client is not loaded. Refresh and try Call again.');
    }
    voiceLive.value = true;
    try {
        await unlockAudio();
        const probe = await navigator.mediaDevices.getUserMedia({ audio: true });
        await unlockAudio();
        probe.getTracks().forEach((track) => track.stop());

        const session = await api.post(`/conversations/${conversationId}/voice/session`);
        if (!session?.ticket) {
            throw new Error(session?.error || 'Could not start a voice session.');
        }

        ensureHost();
        const wsBase = window.appConfig?.wsUrlAlt || 'wss://richbot9000.com:9502';
        client = new RichbotClient(HOST_ID, {
            wsUrl: `${wsBase.replace(/\/$/, '')}/webclient`,
            ticket: session.ticket,
            assistantId: session.assistant_id,
            autoConnect: false,
            autoStartRecording: true,
            showFormControls: false,
            showChatLog: false,
            initialVolume: 1,
            skipQueuedAudio: skipQueuedAudio.value,
        });
        client.on('connected', () => onStatus?.('listening'));
        client.on('disconnected', () => {
            voiceLive.value = false;
            onStatus?.('idle');
            client = null;
        });
        client.on('error', (error) => onError?.(new Error(voiceErrorMessage(error))));
        client.on('transcript', (row) => onTranscript?.(row));
        onStatus?.('connecting');
        await client.connect();
        return session;
    } catch (e) {
        voiceLive.value = false;
        stopVoice();
        throw e;
    }
}

export function stopVoice() {
    voiceLive.value = false;
    if (!client) {
        const host = document.getElementById(HOST_ID);
        if (host) {
            host.innerHTML = '';
        }
        return;
    }
    try {
        client.disconnect();
    } catch (e) {
        /* already closed */
    }
    client = null;
    const host = document.getElementById(HOST_ID);
    if (host) {
        host.innerHTML = '';
    }
}
