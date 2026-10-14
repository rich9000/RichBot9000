import { defineStore } from 'pinia';
import { api } from '../api/client';
import { toolRunFailed } from '../format';

export const useApprovalStore = defineStore('approvals', {
    state: () => ({
        pending: 0,
        latest: null,
        items: [],
        open: null,
        queueOpen: false,
        dismissedId: null,
        autoPresent: false,
        lastDecision: null,
        error: '',
        acting: false,
        timer: null,
    }),
    actions: {
        async refresh() {
            if (!api.getToken()) {
                this.pending = 0;
                this.latest = null;
                this.items = [];
                return;
            }
            try {
                const data = await api.get('/tool-approvals/summary');
                this.pending = data.pending || 0;
                this.latest = data.latest || null;
                if (this.open && this.latest && this.open.id === this.latest.id && this.latest.status !== 'pending') {
                    this.open = this.latest;
                }
                if (this.autoPresent || this.queueOpen) {
                    await this.loadQueue().catch(() => {});
                }
                if (this.autoPresent && !this.queueOpen) {
                    this.presentIfNeeded();
                }
            } catch (e) {
                if (e.status !== 401) {
                    this.error = e.message;
                }
            }
        },
        start(options = {}) {
            this.autoPresent = Boolean(options.autoPresent);
            const interval = Number(options.interval) > 0 ? Number(options.interval) : 10000;
            this.stop();
            this.refresh();
            this.timer = setInterval(() => this.refresh(), interval);
        },
        stop() {
            if (this.timer) {
                clearInterval(this.timer);
                this.timer = null;
            }
        },
        presentIfNeeded() {
            const latest = this.latest;
            if (!latest || latest.status !== 'pending' || this.queueOpen) {
                return;
            }
            if (this.open?.id === latest.id) {
                return;
            }
            if (this.dismissedId === latest.id) {
                return;
            }
            this.open = latest;
        },
        dismiss() {
            if (this.open && this.queueOpen) {
                this.dismissedId = this.open.id;
                this.open = null;
                return;
            }
            this.dismissedId = this.open?.id || this.dismissedId;
            this.open = null;
            this.queueOpen = false;
        },
        async loadQueue() {
            const data = await api.get('/tool-approvals?status=pending');
            this.items = Array.isArray(data) ? data : [];
        },
        showQueue() {
            this.queueOpen = true;
            this.open = null;
            this.loadQueue().catch((e) => {
                this.error = e.message;
            });
        },
        showLatest() {
            if (this.latest) {
                this.dismissedId = null;
                this.open = this.latest;
            } else {
                this.showQueue();
            }
        },
        openItem(row) {
            if (!row) {
                return;
            }
            this.dismissedId = null;
            this.open = row;
        },
        conversationIdFor(id) {
            if (this.open && String(this.open.id) === String(id)) {
                return this.open.conversation_id || null;
            }
            const queued = (this.items || []).find((row) => String(row.id) === String(id));
            return queued?.conversation_id || this.latest?.conversation_id || null;
        },
        recordDecision(id, status, result) {
            this.lastDecision = {
                id,
                status,
                continue_job: Boolean(result?.continue_job),
                ai_job: result?.ai_job || null,
                conversation_id: result?.conversation_id || this.conversationIdFor(id),
                at: Date.now(),
            };
        },
        async approve(id) {
            this.acting = true;
            this.error = '';
            try {
                const result = await api.post(`/tool-approvals/${id}/approve`);
                const status = toolRunFailed(result?.result) ? 'failed' : 'approved';
                this.recordDecision(id, status, result);
                this.dismissedId = null;
                this.open = null;
                await this.refresh();
                if (this.autoPresent && !this.queueOpen) {
                    this.presentIfNeeded();
                }
                return result;
            } catch (e) {
                this.error = e.data?.message || e.message;
                throw e;
            } finally {
                this.acting = false;
            }
        },
        async reject(id, reason = '') {
            this.acting = true;
            this.error = '';
            try {
                const result = await api.post(`/tool-approvals/${id}/reject`, { reason });
                this.recordDecision(id, 'rejected', result);
                this.dismissedId = null;
                this.open = null;
                await this.refresh();
                if (this.autoPresent && !this.queueOpen) {
                    this.presentIfNeeded();
                }
                return result;
            } catch (e) {
                this.error = e.data?.message || e.message;
                throw e;
            } finally {
                this.acting = false;
            }
        },
    },
});
