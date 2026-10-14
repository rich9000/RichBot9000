<script setup>
import { computed, ref } from 'vue';
import { useRouter } from 'vue-router';
import { useSessionStore } from '../stores/session';
import { isMobileApp } from '../mobileApp';

const session = useSessionStore();
const router = useRouter();
const emailCode = ref('');
const smsCode = ref('');
const message = ref('');
const error = ref('');
const sending = ref('');

const bothDone = computed(() => session.emailVerified && session.phoneVerified);
const verifyLead = computed(() => {
    const emailOk = session.emailVerified;
    const phoneOk = session.phoneVerified;
    if (emailOk && phoneOk) {
        return 'Email and phone are verified.';
    }
    if (emailOk) {
        return 'Verify your phone. Send a code when you are ready.';
    }
    if (phoneOk) {
        return 'Verify your email. Send a code when you are ready.';
    }
    return 'Email and phone still need a check. Send a code for each one below.';
});

function leave() {
    router.push(isMobileApp() ? { name: 'mobile' } : '/');
}

async function resendEmail() {
    error.value = '';
    message.value = '';
    sending.value = 'email';
    try {
        const data = await session.resendEmailVerification();
        message.value = data.message || 'Verification email sent.';
        if (data.token) {
            emailCode.value = data.token;
        }
    } catch (e) {
        error.value = session.failMessage(e);
    } finally {
        sending.value = '';
    }
}

async function submitEmail() {
    error.value = '';
    message.value = '';
    try {
        await session.verifyEmail(emailCode.value.trim());
        emailCode.value = '';
        message.value = 'Email verified.';
    } catch (e) {
        error.value = session.failMessage(e);
    }
}

async function resendSms() {
    error.value = '';
    message.value = '';
    sending.value = 'sms';
    try {
        const data = await session.resendPhoneVerification();
        message.value = data.message || 'SMS code sent.';
        if (data.token) {
            smsCode.value = String(data.token);
        }
    } catch (e) {
        error.value = session.failMessage(e);
    } finally {
        sending.value = '';
    }
}

async function submitSms() {
    error.value = '';
    message.value = '';
    try {
        await session.verifyPhone(smsCode.value.trim());
        smsCode.value = '';
        message.value = 'Phone verified.';
    } catch (e) {
        error.value = session.failMessage(e);
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Verify your account</h1>
            <p class="rb-muted">{{ verifyLead }}</p>
        </div>
        <button class="rb-btn ghost" type="button" @click="leave">
            {{ bothDone ? 'Continue' : 'Skip for now' }}
        </button>
    </div>
    <p v-if="message" class="rb-ok">{{ message }}</p>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <div class="rb-grid">
        <section class="rb-card">
            <h2>Email</h2>
            <p :class="session.emailVerified ? 'rb-ok' : 'rb-warn'">
                {{ session.emailVerified ? 'Email verified' : 'Email not verified yet' }}
            </p>
            <form v-if="!session.emailVerified" @submit.prevent="submitEmail">
                <label>Email code</label>
                <input v-model="emailCode" class="rb-input" maxlength="6" placeholder="6-character code" required>
                <div class="rb-row-actions">
                    <button class="rb-btn" type="submit">Verify email</button>
                    <button class="rb-btn ghost" type="button" :disabled="sending === 'email'" @click="resendEmail">
                        {{ sending === 'email' ? 'Sending…' : 'Resend email' }}
                    </button>
                </div>
            </form>
        </section>
        <section class="rb-card">
            <h2>Phone</h2>
            <p :class="session.phoneVerified ? 'rb-ok' : 'rb-warn'">
                {{ session.phoneVerified ? 'Phone verified' : 'Phone not verified yet' }}
            </p>
            <form v-if="!session.phoneVerified" @submit.prevent="submitSms">
                <label>SMS code</label>
                <input v-model="smsCode" class="rb-input" maxlength="6" inputmode="numeric" placeholder="6-digit code" required>
                <div class="rb-row-actions">
                    <button class="rb-btn" type="submit">Verify phone</button>
                    <button class="rb-btn ghost" type="button" :disabled="sending === 'sms'" @click="resendSms">
                        {{ sending === 'sms' ? 'Sending…' : 'Resend SMS' }}
                    </button>
                </div>
            </form>
        </section>
    </div>
    <p v-if="bothDone" class="rb-ok">You are fully verified.</p>
</template>
