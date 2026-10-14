<script setup>
import { onMounted, ref } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { useSessionStore } from '../stores/session';

const route = useRoute();
const router = useRouter();
const session = useSessionStore();
const status = ref('working');
const error = ref('');

onMounted(async () => {
    const token = String(route.params.token || '').trim();
    if (!token) {
        status.value = 'error';
        error.value = 'Missing verification token.';
        return;
    }
    try {
        if (session.isLoggedIn) {
            await session.verifyEmail(token);
        } else {
            await session.verifyEmailPublic(token);
        }
        status.value = 'ok';
    } catch (e) {
        status.value = 'error';
        error.value = session.failMessage(e);
    }
});
</script>

<template>
    <div class="rb-card rb-auth-card">
        <h1>Email verification</h1>
        <p v-if="status === 'working'" class="rb-muted">Checking your email code…</p>
        <p v-else-if="status === 'ok'" class="rb-ok">Your email is verified.</p>
        <p v-else class="rb-error">{{ error || 'That link is invalid or expired.' }}</p>
        <p class="rb-row-actions" style="margin-top:1rem">
            <button v-if="session.isLoggedIn" class="rb-btn" type="button" @click="router.push({ name: 'verify' })">
                Continue
            </button>
            <RouterLink v-else class="rb-btn" to="/login">Sign in</RouterLink>
        </p>
    </div>
</template>
