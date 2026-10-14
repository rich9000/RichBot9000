import { defineStore } from 'pinia';

export const useDisplayStore = defineStore('display', {
    state: () => ({
        current: null,
        open: false,
        muted: true,
    }),
    getters: {
        hasLive: (state) => Boolean(state.current?.id),
        label: (state) => {
            if (!state.current) {
                return 'Idle';
            }
            return state.current.name || 'Display';
        },
    },
    actions: {
        sync(row) {
            if (!row?.id) {
                return;
            }
            this.current = {
                id: row.id,
                name: row.name || 'main',
                html: row.html_document || row.content || '',
                audioUrl: row.audio_url || null,
                shareUrl: row.share_url || '',
                appUrl: row.app_url || `/displays/${row.id}`,
                updatedAt: row.updated_at || null,
                preview: row.preview || '',
            };
            this.open = true;
        },
        apply(row) {
            this.sync(row);
            this.open = true;
        },
        dismiss() {
            this.open = false;
        },
        restore() {
            if (this.current) {
                this.open = true;
            }
        },
        toggleMute() {
            this.muted = !this.muted;
        },
    },
});
