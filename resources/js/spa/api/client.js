const TOKEN_KEY = 'spa_token';

function getToken() {
    return localStorage.getItem(TOKEN_KEY) || '';
}

export function setToken(token) {
    if (token) {
        localStorage.setItem(TOKEN_KEY, token);
    } else {
        localStorage.removeItem(TOKEN_KEY);
    }
}

async function request(path, options = {}) {
    const headers = {
        Accept: 'application/json',
        ...(options.body instanceof FormData ? {} : { 'Content-Type': 'application/json' }),
        ...(options.headers || {}),
    };
    const token = getToken();
    if (token) {
        headers.Authorization = `Bearer ${token}`;
    }
    const response = await fetch(`/api${path}`, {
        ...options,
        headers,
        body: options.body && !(options.body instanceof FormData) && typeof options.body !== 'string'
            ? JSON.stringify(options.body)
            : options.body,
    });
    const text = await response.text();
    let data = {};
    if (text) {
        try {
            data = JSON.parse(text);
        } catch (e) {
            data = { message: text.slice(0, 200) };
        }
    }
    if (!response.ok) {
        const error = new Error(data.message || data.error || `Request failed (${response.status})`);
        error.status = response.status;
        error.data = data;
        throw error;
    }
    return data;
}

export async function streamSse(path, body, { signal, onEvent } = {}) {
    const headers = {
        Accept: 'text/event-stream',
        'Content-Type': 'application/json',
    };
    const token = getToken();
    if (token) {
        headers.Authorization = `Bearer ${token}`;
    }
    const response = await fetch(`/api${path}`, {
        method: 'POST',
        headers,
        body: JSON.stringify(body),
        signal,
    });
    if (!response.ok) {
        const text = await response.text();
        let data = {};
        try {
            data = text ? JSON.parse(text) : {};
        } catch (e) {
            data = { message: text.slice(0, 200) };
        }
        const error = new Error(data.message || data.error || `Request failed (${response.status})`);
        error.status = response.status;
        error.data = data;
        throw error;
    }
    if (!response.body) {
        throw new Error('This browser could not open a chat stream.');
    }
    const reader = response.body.getReader();
    const decoder = new TextDecoder();
    let buffer = '';
    while (true) {
        const { done, value } = await reader.read();
        if (done) {
            break;
        }
        buffer += decoder.decode(value, { stream: true });
        const parts = buffer.split('\n\n');
        buffer = parts.pop() || '';
        for (const part of parts) {
            const line = part.split('\n').find((row) => row.startsWith('data:'));
            if (!line) {
                continue;
            }
            const payload = line.replace(/^data:\s?/, '').trim();
            if (!payload || payload === '[DONE]') {
                continue;
            }
            let event;
            try {
                event = JSON.parse(payload);
            } catch (e) {
                continue;
            }
            if (onEvent) {
                await onEvent(event);
            }
        }
    }
}

export const api = {
    getToken,
    setToken,
    streamSse,
    get: (path, options = {}) => request(path, options),
    post: (path, body) => request(path, { method: 'POST', body }),
    put: (path, body) => request(path, { method: 'PUT', body }),
    patch: (path, body) => request(path, { method: 'PATCH', body }),
    del: (path, body) => request(path, { method: 'DELETE', body }),
};
