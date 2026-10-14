import { defineStore } from 'pinia';
import router from '../router';
import { spaPath, mergeThreadMessages } from '../format';
import { api } from '../api/client';
import { stopVoice, startVoice, unlockAudio, isVoiceConnected } from '../voiceClient';
import { micErrorMessage } from '../micError';

let voicePollTimer = null;

function clearVoicePoll() {
    if (voicePollTimer) {
        clearInterval(voicePollTimer);
        voicePollTimer = null;
    }
}

export const useChatStore = defineStore('chat', {
    state: () => ({
        assistantId: null,
        assistantLabel: '',
        pathId: null,
        orchestratorId: null,
        orchestratorName: '',
        layoutMode: 'full',
        workspacePath: '/',
        conversationId: null,
        conversationType: null,
        signalRelay: false,
        messages: [],
        draft: '',
        error: '',
        loading: false,
        sending: false,
        abort: null,
        active: false,
        status: 'idle',
        pickerOpen: false,
        pickerTab: 'orchestrators',
        minimized: false,
        restartKey: 0,
        voiceStatus: 'idle',
        voiceError: '',
        wantDefaultOrchestrator: false,
        aiJob: null,
    }),
    getters: {
        hasSession: (state) => Boolean(state.conversationId || state.assistantId || state.pathId || state.orchestratorId),
        isEasyLayout: (state) => state.layoutMode === 'easy' && state.active && !state.minimized,
        dockLabel: (state) => {
            if (!state.active) {
                return 'Idle';
            }
            const name = state.assistantLabel || state.orchestratorName || 'Chat';
            if (state.voiceStatus === 'listening') {
                return `${name} — talking`;
            }
            if (state.voiceStatus === 'connecting') {
                return `${name} — connecting mic`;
            }
            if (state.minimized) {
                return `${name} — minimized`;
            }
            if (state.layoutMode === 'easy') {
                return `${name} — easy layout`;
            }
            return `${name} — ${state.status || 'open'}`;
        },
    },
    actions: {
        start(assistantId, assistantLabel) {
            const same = String(this.assistantId) === String(assistantId) && !this.pathId && !this.orchestratorId && this.conversationId;
            if (!same) {
                this.stopCall();
                this.conversationId = null;
                this.conversationType = null;
                this.signalRelay = false;
                this.messages = [];
                this.error = '';
                this.aiJob = null;
            }
            this.assistantId = assistantId;
            this.pathId = null;
            this.orchestratorId = null;
            this.orchestratorName = '';
            this.assistantLabel = assistantLabel || 'Assistant';
            this.active = true;
            this.minimized = false;
            this.layoutMode = 'full';
            this.pickerOpen = false;
            this.status = 'open';
            if (this.layoutMode !== 'easy') {
                this.layoutMode = 'full';
                this.goToChat();
            }
        },
        startOrchestrator(orchestratorId, orchestratorName, assistantId, assistantLabel) {
            const same = String(this.orchestratorId) === String(orchestratorId) && this.conversationId;
            if (!same) {
                this.stopCall();
                this.conversationId = null;
                this.conversationType = null;
                this.signalRelay = false;
                this.messages = [];
                this.error = '';
                this.aiJob = null;
            }
            this.orchestratorId = orchestratorId;
            this.orchestratorName = orchestratorName || 'Site Manager';
            this.assistantId = assistantId || null;
            this.assistantLabel = assistantLabel || orchestratorName || 'Site Manager';
            this.pathId = null;
            this.active = true;
            this.minimized = false;
            this.pickerOpen = false;
            this.status = 'open';
            if (this.layoutMode !== 'easy') {
                this.layoutMode = 'full';
                this.goToChat();
            }
        },
        startPath(pathId, pathLabel) {
            const same = String(this.pathId) === String(pathId) && this.conversationId;
            if (!same) {
                this.stopCall();
                this.conversationId = null;
                this.conversationType = null;
                this.signalRelay = false;
                this.messages = [];
                this.error = '';
                this.aiJob = null;
            }
            this.pathId = pathId;
            this.assistantId = null;
            this.orchestratorId = null;
            this.orchestratorName = '';
            this.assistantLabel = pathLabel || 'Conversation path';
            this.active = true;
            this.minimized = false;
            this.layoutMode = 'full';
            this.pickerOpen = false;
            this.status = 'open';
            this.goToChat();
        },
        openConversation(conversationId, assistantLabel, type) {
            if (String(this.conversationId) !== String(conversationId)) {
                this.stopCall();
            }
            this.conversationId = conversationId;
            this.conversationType = type || null;
            this.assistantLabel = assistantLabel || this.assistantLabel || 'Assistant';
            this.active = true;
            this.minimized = false;
            this.pickerOpen = false;
            this.status = 'open';
            this.messages = [];
            this.aiJob = null;
            this.goToChat();
        },
        setAiJob(job) {
            this.aiJob = job || null;
        },
        setConversation(conversationId, type) {
            this.conversationId = conversationId;
            if (type !== undefined) {
                this.conversationType = type || null;
            }
            this.active = true;
            this.status = 'open';
            this.minimized = false;
            this.pickerOpen = false;
        },
        applyAssistant(assistant) {
            if (!assistant?.id) {
                return;
            }
            this.assistantId = assistant.id;
            if (assistant.name) {
                this.assistantLabel = assistant.name;
            }
        },
        setEasyLayout(path) {
            if (path) {
                this.workspacePath = spaPath(path);
            }
            if (router.currentRoute.value.meta.mobile) {
                this.layoutMode = 'full';
                return;
            }
            this.layoutMode = 'easy';
            this.minimized = false;
            this.pickerOpen = false;
            const full = spaPath(this.workspacePath || '/') || '/';
            this.workspacePath = full;
            const here = router.currentRoute.value.fullPath || '/';
            if (here !== full) {
                router.push(full);
            }
        },
        /** Open the easy-layout Site Manager panel on Home or the current page. */
        openEasyLayout(path) {
            if (router.currentRoute.value.meta.mobile) {
                this.openMainChat();
                return;
            }
            this.active = true;
            this.minimized = false;
            this.error = '';
            this.setEasyLayout(path || this.workspacePath || router.currentRoute.value.fullPath || '/');
        },
        setFullLayout() {
            this.layoutMode = 'full';
            this.minimized = false;
            this.pickerOpen = false;
            this.goToChat();
        },
        /** Same destination as the Assistant Chat nav item. */
        openMainChat() {
            this.layoutMode = 'full';
            this.minimized = false;
            this.pickerOpen = false;
            this.goToChat();
            if (!this.hasSession) {
                this.wantDefaultOrchestrator = true;
            }
        },
        openPicker() {
            this.pickerOpen = true;
        },
        closePicker() {
            this.pickerOpen = false;
            if (this.hasSession) {
                return;
            }
            if (router.currentRoute.value.name === 'chat') {
                router.push({ name: 'dashboard' });
            }
        },
        minimize() {
            if (!this.active) {
                return;
            }
            this.minimized = true;
            this.pickerOpen = false;
            if (router.currentRoute.value.name === 'chat') {
                router.push({ name: 'dashboard' });
            }
        },
        restore() {
            this.openMainChat();
        },
        hangup() {
            this.stopCall();
            this.voiceError = '';
            this.abort?.abort();
            this.abort = null;
            this.active = false;
            this.status = 'idle';
            this.assistantId = null;
            this.pathId = null;
            this.orchestratorId = null;
            this.orchestratorName = '';
            this.layoutMode = 'full';
            this.assistantLabel = '';
            this.conversationId = null;
            this.conversationType = null;
            this.signalRelay = false;
            this.messages = [];
            this.aiJob = null;
            this.draft = '';
            this.error = '';
            this.loading = false;
            this.sending = false;
            this.minimized = false;
            this.pickerOpen = !router.currentRoute.value.meta.mobile;
            if (router.currentRoute.value.name === 'chat') {
                router.push({ name: 'chat' });
            }
        },
        restart() {
            this.stopCall();
            this.voiceError = '';
            this.abort?.abort();
            this.abort = null;
            if (!this.assistantId && !this.pathId && !this.orchestratorId) {
                this.pickerOpen = !router.currentRoute.value.meta.mobile;
                return;
            }
            this.conversationId = null;
            this.conversationType = null;
            this.signalRelay = false;
            this.messages = [];
            this.aiJob = null;
            this.draft = '';
            this.error = '';
            this.sending = false;
            this.pickerOpen = false;
            this.minimized = false;
            this.status = 'starting';
            this.restartKey += 1;
            if (this.layoutMode === 'easy') {
                return;
            }
            this.goToChat();
        },
        async startCall() {
            if (this.voiceStatus === 'connecting' || this.voiceStatus === 'listening') {
                return;
            }
            if (this.conversationType === 'teleprompter') {
                this.error = 'Teleprompter conversations are read-only.';
                return;
            }
            if (!this.conversationId) {
                this.error = 'Wait until the chat starts, then press Call.';
                return;
            }
            this.voiceError = '';
            this.error = '';
            this.voiceStatus = 'connecting';
            this.status = 'connecting';
            try {
                await unlockAudio();
            } catch {
                /* getUserMedia in startVoice still unlocks the mic */
            }
            this.startVoicePoll();
            try {
                await startVoice({
                    conversationId: this.conversationId,
                    onTranscript: (row) => {
                        if (!row?.content) {
                            return;
                        }
                        this.messages = [...this.messages, {
                            role: row.role,
                            content: row.content,
                            source: 'voice',
                        }];
                    },
                    onStatus: (status) => {
                        if (status === 'ended') {
                            status = 'idle';
                        }
                        this.voiceStatus = status;
                        if (status === 'listening') {
                            this.status = 'listening';
                            this.startVoicePoll();
                        } else if (status === 'idle') {
                            this.stopCallPoll();
                            if (this.active) {
                                this.status = 'open';
                            }
                            this.pollVoiceThread(true);
                        }
                    },
                    onError: (error) => {
                        const message = micErrorMessage(error);
                        if (isVoiceConnected()) {
                            return;
                        }
                        this.stopCall();
                        this.error = message;
                        this.voiceError = message;
                    },
                });
            } catch (e) {
                this.stopCall();
                this.error = micErrorMessage(e);
                this.voiceError = this.error;
            }
        },
        startTalk() {
            return this.startCall();
        },
        stopCall() {
            stopVoice();
            this.stopCallPoll();
            this.voiceStatus = 'idle';
            this.voiceError = '';
            if (this.active) {
                this.status = 'open';
            }
            this.pollVoiceThread(true);
        },
        stopTalk() {
            this.stopCall();
        },
        startVoicePoll() {
            if (voicePollTimer) {
                return;
            }
            voicePollTimer = setInterval(() => {
                this.pollVoiceThread();
            }, 1500);
            this.pollVoiceThread();
        },
        stopCallPoll() {
            clearVoicePoll();
        },
        async pollSignalThread() {
            const id = this.conversationId;
            if (!id || !this.signalRelay) {
                return;
            }
            try {
                const loaded = await api.get(`/conversations/${id}/messages`);
                if (this.conversationId !== id) {
                    return;
                }
                this.messages = mergeThreadMessages(this.messages, loaded.messages || []);
            } catch {
                /* keep the local thread if the poll fails */
            }
        },
        async pollVoiceThread(force = false) {
            const id = this.conversationId;
            if (!id) {
                return;
            }
            if (!force && this.voiceStatus !== 'listening' && this.voiceStatus !== 'connecting') {
                return;
            }
            try {
                const loaded = await api.get(`/conversations/${id}/messages`);
                if (this.conversationId !== id) {
                    return;
                }
                this.messages = mergeThreadMessages(this.messages, loaded.messages || []);
            } catch {
                /* keep the local thread if the poll fails */
            }
        },
        goToChat() {
            if (router.currentRoute.value.meta.mobile) {
                if (router.currentRoute.value.name !== 'mobile') {
                    router.push({ name: 'mobile' });
                }
                return;
            }
            if (router.currentRoute.value.name !== 'chat') {
                router.push({ name: 'chat' });
            }
        },
    },
});
