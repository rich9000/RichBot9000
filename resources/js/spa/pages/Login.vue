<script setup>
import { ref } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { useSessionStore } from '../stores/session';
import { isMobileApp } from '../mobileApp';

const session = useSessionStore();
const router = useRouter();
const route = useRoute();
const email = ref('');
const password = ref('');
const error = ref('');
const mobile = isMobileApp();

function nextPath() {
    const redirect = route.query.redirect;
    if (typeof redirect === 'string' && redirect.startsWith('/') && !redirect.startsWith('//')) {
        return redirect;
    }
    return mobile ? '/mobile' : '/';
}

async function submit() {
    error.value = '';
    try {
        await session.login(email.value, password.value);
        if (session.needsVerification) {
            router.push({ name: 'verify' });
            return;
        }
        router.push(nextPath());
    } catch (e) {
        error.value = session.error || e.message;
    }
}
</script>

<template>
    <div class="rb-card rb-auth-card">
        <h1>RichBot 9000</h1>
        <p class="rb-muted">Sign in to the app</p>
        <form @submit.prevent="submit">
            <label>Email</label>
            <input v-model="email" class="rb-input" type="email" required>
            <label>Password</label>
            <input v-model="password" class="rb-input" type="password" required>
            <p class="rb-muted"><a href="/forgot-password">Forgot password</a></p>
            <p v-if="error" class="rb-error">{{ error }}</p>
            <button class="rb-btn" type="submit" :disabled="session.loading">
                {{ session.loading ? 'Signing in…' : 'Sign in' }}
            </button>
        </form>
        <p class="rb-muted" style="margin-top:1rem">
            New here? <RouterLink :to="{ name: 'register', query: route.query.redirect ? { redirect: route.query.redirect } : {} }">Create an account</RouterLink>
        </p>
        <p v-if="!mobile" class="rb-muted"><a href="/webapp">Classic UI</a></p>
        <p class="rb-muted"><a href="/download">Get the Android app</a></p>
        <p class="rb-muted"><RouterLink to="/how-it-works">How it works</RouterLink></p>
        <p class="rb-muted">
            <a href="/terms">Terms of Service</a>
            ·
            <a href="/privacy">Privacy Policy</a>
        </p>
    </div>
</template>
