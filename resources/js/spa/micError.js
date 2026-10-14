function rawMessage(error) {
    if (!error) {
        return '';
    }
    if (typeof error === 'string') {
        return error.trim();
    }
    const parts = [
        error.message,
        error.data?.message,
        typeof error.data?.error === 'string' ? error.data.error : '',
        error.error?.message,
    ];
    for (const part of parts) {
        const text = String(part || '').trim();
        if (text && !/^\[object\s/i.test(text)) {
            return text;
        }
    }
    return '';
}

export function micErrorMessage(error) {
    const name = String(error?.name || '');
    const raw = rawMessage(error).toLowerCase();

    if (name === 'NotFoundError' || name === 'DevicesNotFoundError' || raw.includes('requested device not found')) {
        return 'No microphone on this computer. Remote desktop usually has no mic — try a phone or a local browser.';
    }
    if (name === 'NotAllowedError' || name === 'PermissionDeniedError' || raw.includes('permission')) {
        return 'Microphone permission was denied. Allow the mic in the browser and try again.';
    }
    if (name === 'NotReadableError' || name === 'TrackStartError' || raw.includes('could not start audio')) {
        return 'The microphone is busy or blocked. Close other apps using it, or try a local browser if you are on remote desktop.';
    }
    if (name === 'SecurityError') {
        return 'This page cannot use the microphone. Open it on https and allow the mic.';
    }
    if (name === 'OverconstrainedError' || name === 'AbortError') {
        return 'No usable microphone was found.';
    }
    if (!navigator.mediaDevices?.getUserMedia) {
        return 'This browser cannot use a microphone.';
    }

    const readable = rawMessage(error);
    if (readable && !/^\[object\s/i.test(readable) && readable.toLowerCase() !== 'unknown error') {
        return readable;
    }
    return 'Microphone is not available on this device.';
}
