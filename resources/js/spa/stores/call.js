import { defineStore } from 'pinia';
import router from '../router';
import { api } from '../api/client';
import { joinCallRoom, setCallTalking, stopVoice } from '../voiceClient';

export const useCallStore = defineStore('call', {
    state: () => ({
        active: false,
        label: '',
        summary: '',
        status: '',
        callId: '',
        conversationId: '',
        ticket: '',
        room: '',
        joined: false,
        talking: false,
        minimized: false,
        startedAt: 0,
        error: '',
    }),
    getters: {
        dockLabel: (state) => {
            if (!state.active) {
                return 'Idle';
            }
            const name = state.summary || state.label || 'Call';
            if (state.minimized) {
                return `${name} — ${state.status || 'in tray'}`;
            }
            return `${name} — ${state.status || 'open'}`;
        },
        widgetOpen: (state) => state.active && !state.minimized,
    },
    actions: {
        applyInfo(info, label, options = {}) {
            this.error = '';
            this.active = true;
            this.label = label;
            this.summary = options.summary || this.summary || label;
            this.status = 'In progress';
            this.callId = info.call_id || info.call_sid || '';
            this.conversationId = info.conversation_id || '';
            this.ticket = info.ticket || '';
            this.room = info.room || '';
            this.minimized = false;
            this.startedAt = this.startedAt || Date.now();
        },
        async connectVoice({ talk = false } = {}) {
            if (!this.ticket) {
                return;
            }
            await joinCallRoom({
                ticket: this.ticket,
                assistantId: '',
                talk,
                onStatus: (status) => {
                    if (status === 'listening' || status === 'connected') {
                        this.joined = true;
                        this.talking = talk;
                        this.status = talk ? 'Talking' : 'Monitoring';
                    } else if ((status === 'idle' || status === 'ended') && this.active) {
                        this.remoteEnded();
                    }
                },
                onError: (error) => {
                    this.error = error?.message || 'Could not join this call.';
                },
            });
            this.joined = true;
            this.talking = Boolean(talk);
            this.status = talk ? 'Talking' : 'Monitoring';
        },
        async afterStart(info, { join = false, talk = false } = {}) {
            if (join && this.ticket) {
                try {
                    await this.connectVoice({ talk });
                } catch (e) {
                    this.error = e.data?.error || e.message || 'Call started, but this browser could not join.';
                }
            }
        },
        async start(payload, label = 'Call', options = {}) {
            this.error = '';
            this.active = true;
            this.label = label;
            this.summary = options.summary || label;
            this.status = 'Starting';
            this.joined = false;
            this.talking = false;
            this.minimized = false;
            this.startedAt = Date.now();
            try {
                const data = await api.post('/assistant/call', payload);
                const info = data.data || data;
                this.applyInfo(info, label, options);
                this.status = data.success === false ? (data.message || 'Failed') : this.status;
                if (data.success === false) {
                    this.error = data.message || 'Failed to start call';
                    this.active = false;
                    this.minimized = false;
                    return data;
                }
                await this.afterStart(info, options);
                return data;
            } catch (e) {
                this.status = 'Failed';
                this.error = e.message;
                this.active = false;
                this.minimized = false;
                throw e;
            }
        },
        async adopt(info, label = 'Call', options = {}) {
            this.startedAt = Date.now();
            this.applyInfo(info || {}, label, options);
            await this.afterStart(info || {}, options);
        },
        async talk() {
            this.error = '';
            try {
                if (!this.joined) {
                    await this.connectVoice({ talk: true });
                    return;
                }
                await setCallTalking(true);
                this.talking = true;
                this.status = 'Talking';
            } catch (e) {
                this.error = e.message || 'Could not unmute.';
            }
        },
        mute() {
            setCallTalking(false);
            this.talking = false;
            if (this.joined) {
                this.status = 'Monitoring';
            }
        },
        minimize() {
            if (!this.active) {
                return;
            }
            this.minimized = true;
        },
        restore() {
            if (!this.active) {
                return;
            }
            this.minimized = false;
            if (router.currentRoute.value.name !== 'bare-call') {
                router.push({ name: 'bare-call' });
            }
        },
        resetLocal() {
            this.active = false;
            this.label = '';
            this.summary = '';
            this.status = '';
            this.callId = '';
            this.conversationId = '';
            this.ticket = '';
            this.room = '';
            this.joined = false;
            this.talking = false;
            this.minimized = false;
            this.startedAt = 0;
            this.error = '';
        },
        remoteEnded() {
            if (!this.active) {
                return;
            }
            this.active = false;
            stopVoice();
            this.resetLocal();
        },
        async hangup() {
            const id = this.callId;
            this.active = false;
            if (this.joined) {
                stopVoice();
            }
            this.resetLocal();
            if (!id) {
                return;
            }
            try {
                await api.del(`/assistant/call/${id}`);
            } catch (e) {
                /* call may already be over */
            }
        },
    },
});
