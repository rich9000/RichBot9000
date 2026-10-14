export function teleprompterWsUrl(ticket) {
    const base = (window.appConfig?.wsUrlAlt || 'wss://richbot9000.com:9502').replace(/\/$/, '');
    return `${base}/teleprompter?ticket=${encodeURIComponent(ticket)}`;
}

export function openTeleprompterSocket({ ticket, onMessage, onStatus, shouldReconnect }) {
    let socket = null;
    let closedOnPurpose = false;
    let reconnectTimer = 0;
    let pingTimer = 0;

    function setStatus(status) {
        if (onStatus) {
            onStatus(status);
        }
    }

    function clearTimers() {
        if (reconnectTimer) {
            window.clearTimeout(reconnectTimer);
            reconnectTimer = 0;
        }
        if (pingTimer) {
            window.clearInterval(pingTimer);
            pingTimer = 0;
        }
    }

    function send(payload) {
        if (socket && socket.readyState === WebSocket.OPEN) {
            socket.send(JSON.stringify(payload));
        }
    }

    function connect() {
        clearTimers();
        if (!ticket) {
            setStatus('disconnected');
            return;
        }
        setStatus('connecting');
        try {
            socket = new WebSocket(teleprompterWsUrl(ticket));
        } catch {
            setStatus('disconnected');
            if (!closedOnPurpose && shouldReconnect && shouldReconnect()) {
                reconnectTimer = window.setTimeout(connect, 2000);
            }
            return;
        }
        socket.onopen = () => {
            setStatus('connected');
            send({ type: 'ping' });
            pingTimer = window.setInterval(() => send({ type: 'ping' }), 15000);
        };
        socket.onmessage = (event) => {
            let data;
            try {
                data = JSON.parse(event.data);
            } catch {
                return;
            }
            if (onMessage) {
                onMessage(data);
            }
        };
        socket.onclose = () => {
            setStatus('disconnected');
            if (pingTimer) {
                window.clearInterval(pingTimer);
                pingTimer = 0;
            }
            if (!closedOnPurpose && shouldReconnect && shouldReconnect()) {
                reconnectTimer = window.setTimeout(connect, 2000);
            }
        };
        socket.onerror = () => {
            /* onclose handles retry */
        };
    }

    connect();

    return {
        send,
        close() {
            closedOnPurpose = true;
            clearTimers();
            try {
                socket?.close();
            } catch {
                /* ignore */
            }
            socket = null;
            setStatus('disconnected');
        },
        isOpen() {
            return Boolean(socket && socket.readyState === WebSocket.OPEN);
        },
    };
}
