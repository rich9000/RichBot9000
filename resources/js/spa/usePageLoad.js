import { ref } from 'vue';

export function usePageLoad() {
    const loading = ref(true);

    async function withLoad(fn) {
        loading.value = true;
        try {
            await fn();
        } finally {
            loading.value = false;
        }
    }

    return { loading, withLoad };
}
