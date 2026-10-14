import { defineStore } from 'pinia';

export const useEasyModeStore = defineStore('easyMode', {
    state: () => ({
        revision: 0,
        surveyTitle: '',
        entityTitle: '',
        panelOpen: false,
    }),
    actions: {
        togglePanel() {
            this.panelOpen = !this.panelOpen;
        },
        bumped() {
            this.revision += 1;
        },
        setTitle(title) {
            const value = title ? String(title) : '';
            this.entityTitle = value;
            this.surveyTitle = value;
        },
        clear() {
            this.surveyTitle = '';
            this.entityTitle = '';
        },
    },
});
