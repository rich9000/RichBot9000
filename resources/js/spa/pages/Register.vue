<script setup>
import { reactive, ref } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { useSessionStore } from '../stores/session';
import { isMobileApp } from '../mobileApp';

const session = useSessionStore();
const router = useRouter();
const route = useRoute();
const mobile = isMobileApp();
const form = reactive({
    name: '',
    email: '',
    phone_number: '',
    password: '',
    password_confirmation: '',
});
const error = ref('');

function digits(value) {
    return String(value || '').replace(/\D/g, '').slice(0, 15);
}

async function submit() {
    error.value = '';
    session.error = '';
    const phone = digits(form.phone_number);
    if (phone.length < 10) {
        error.value = 'Enter a 10-digit phone number.';
        return;
    }
    try {
        await session.register({
            name: form.name.trim(),
            email: form.email.trim(),
            phone_number: phone,
            password: form.password,
            password_confirmation: form.password_confirmation,
        });
        router.push({ name: 'verify' });
    } catch (e) {
        error.value = session.error || e.message;
    }
}
</script>

<template>
    <div class="rb-card rb-auth-card">
        <h1>Create an account</h1>
        <p class="rb-muted">Register for RichBot 9000. We will send an email code and an SMS code to verify you.</p>
        <form @submit.prevent="submit">
            <label>Name</label>
            <input v-model="form.name" class="rb-input" required autofocus>
            <label>Email</label>
            <input v-model="form.email" class="rb-input" type="email" required>
            <label>Phone number</label>
            <input
                v-model="form.phone_number"
                class="rb-input"
                type="tel"
                inputmode="numeric"
                required
            >
            <label>Password</label>
            <input v-model="form.password" class="rb-input" type="password" required minlength="8">
            <label>Confirm password</label>
            <input v-model="form.password_confirmation" class="rb-input" type="password" required minlength="8">
            <p v-if="error" class="rb-error">{{ error }}</p>
            <button class="rb-btn" type="submit" :disabled="session.loading">
                {{ session.loading ? 'Creating account…' : 'Register' }}
            </button>
        </form>
        <p class="rb-muted" style="margin-top:1rem">
            Already have an account? <RouterLink :to="{ name: 'login', query: route.query.redirect ? { redirect: route.query.redirect } : {} }">Sign in</RouterLink>
        </p>
        <p v-if="!mobile" class="rb-muted"><a href="/webapp">Classic UI</a></p>
        <p class="rb-muted"><a href="/download">Get the Android app</a></p>
        <p class="rb-muted"><RouterLink to="/how-it-works">How it works</RouterLink></p>
        <p class="rb-muted">
            By registering you agree to the
            <a href="/terms">Terms of Service</a>
            and
            <a href="/privacy">Privacy Policy</a>.
        </p>
    </div>
</template>
