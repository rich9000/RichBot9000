export function recorderOptions() {
    const types = ['audio/webm;codecs=opus', 'audio/webm', 'audio/mp4'];
    for (const type of types) {
        if (typeof MediaRecorder !== 'undefined' && MediaRecorder.isTypeSupported?.(type)) {
            return { mimeType: type };
        }
    }
    return {};
}

export function extensionFor(options) {
    const type = options.mimeType || '';
    if (type.includes('mp4')) {
        return 'm4a';
    }
    return 'webm';
}

export function stopRecorder(recorder) {
    return new Promise((resolve) => {
        if (!recorder || recorder.state === 'inactive') {
            resolve();
            return;
        }
        recorder.onstop = () => {
            recorder.stream?.getTracks().forEach((track) => track.stop());
            setTimeout(resolve, 800);
        };
        if (typeof recorder.requestData === 'function' && recorder.state === 'recording') {
            recorder.requestData();
        }
        recorder.stop();
    });
}
