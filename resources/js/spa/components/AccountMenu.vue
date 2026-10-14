<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { api } from '../api/client';
import { formatTokens } from '../format';
import { useSessionStore } from '../stores/session';
import { useChatStore } from '../stores/chat';
import { useCallStore } from '../stores/call';
import PageNoteButton from './PageNoteButton.vue';

const session = useSessionStore();
const chat = useChatStore();
const call = useCallStore();
const router = useRouter();

const open = ref(false);
const emailCode = ref('');
const smsCode = ref('');
const message = ref('');
const error = ref('');
const events = ref([]);
const budget = ref(null);
const showDebug = ref(false);
const emailOn = ref(false);
const smsOn = ref(false);

const user = computed(() => session.user || {});

watch(
    () => session.user,
    (u) => {
        emailOn.value = String(u?.email_notifications || '').toLowerCase() === 'enabled';
        smsOn.value = String(u?.sms_notifications || '').toLowerCase() === 'enabled';
    },
    { immediate: true },
);

function close(event) {
    if (!event.target.closest('.rb-account')) {
        open.value = false;
    }
}

onMounted(() => document.addEventListener('click', close));
onUnmounted(() => document.removeEventListener('click', close));

async function loadEvents() {
    try {
        events.value = await api.get('/eventlogs?simple=1&user_specific=1');
        if (!Array.isArray(events.value)) {
            events.value = [];
        }
    } catch (e) {
        events.value = [];
    }
}

async function loadBudget() {
    try {
        const data = await api.get('/usage');
        budget.value = data?.budget || null;
    } catch (e) {
        budget.value = null;
    }
}

const remainingLabel = computed(() => {
    if (!budget.value) {
        return '—';
    }
    if (budget.value.enabled === false) {
        return 'Off';
    }
    if (budget.value.unlimited) {
        return 'Unlimited';
    }
    return formatTokens(budget.value.remaining);
});

const monthlyHint = computed(() => {
    if (!budget.value) {
        return 'Token balance';
    }
    if (budget.value.unlimited) {
        return 'No cap on this account';
    }
    return `${formatTokens(budget.value.monthly_used)} of ${formatTokens(budget.value.monthly_allotment)} used · rollover ${formatTokens(budget.value.rollover_balance)}`;
});

const tokenTone = computed(() => {
    if (!budget.value) {
        return '';
    }
    if (budget.value.paused) {
        return 'bad';
    }
    if (budget.value.unlimited || budget.value.enabled === false) {
        return 'ok';
    }
    const rem = Number(budget.value.remaining);
    const allotment = Number(budget.value.monthly_allotment) || 0;
    if (Number.isFinite(rem) && allotment && rem <= allotment * 0.15) {
        return 'warn';
    }
    return '';
});

async function go(path) {
    open.value = false;
    await router.push(path);
}

async function toggle() {
    open.value = !open.value;
    error.value = '';
    message.value = '';
    if (open.value) {
        await Promise.all([loadEvents(), loadBudget()]);
    }
}

async function logout() {
    chat.hangup();
    await call.hangup();
    await session.logout();
    open.value = false;
    router.push({ name: 'login' });
}

async function resendEmail() {
    error.value = '';
    try {
        const data = await api.post('/resend-email-verification', {});
        message.value = data.message || 'Verification email sent.';
    } catch (e) {
        error.value = e.message;
    }
}

async function verifyEmail() {
    error.value = '';
    try {
        await api.post('/verify-email', { token: emailCode.value });
        emailCode.value = '';
        await session.hydrate();
        message.value = 'Email verified.';
    } catch (e) {
        error.value = e.message;
    }
}

async function resendSms() {
    error.value = '';
    try {
        const data = await api.post('/resend-sms-verification', {});
        message.value = data.message || 'SMS code sent.';
    } catch (e) {
        error.value = e.message;
    }
}

async function verifySms() {
    error.value = '';
    try {
        await api.post('/verify-sms', { token: smsCode.value });
        smsCode.value = '';
        await session.hydrate();
        message.value = 'Phone verified.';
    } catch (e) {
        error.value = e.message;
    }
}

async function savePrefs() {
    error.value = '';
    try {
        const data = await api.post('/notification-preferences', {
            email_notifications: emailOn.value,
            sms_notifications: smsOn.value,
        });
        session.applyUser({
            email_notifications: data.email_notifications,
            sms_notifications: data.sms_notifications,
        });
        message.value = 'Preferences saved.';
    } catch (e) {
        error.value = e.message;
    }
}
</script>

<template>
    <div class="rb-account">
        <button class="rb-account-btn" type="button" @click.stop="toggle">
            <span class="rb-avatar">{{ (user.name || 'U').slice(0, 1).toUpperCase() }}</span>
            <span class="rb-account-meta">
                <strong>{{ user.name }}</strong>
                <small class="rb-muted" style="display:block">{{ user.email }}</small>
            </span>
            <span class="rb-account-glyphs">
                <span :class="session.emailVerified ? 'rb-ok' : 'rb-warn'" :title="session.emailVerified ? 'Email verified' : 'Email not verified'" :aria-label="session.emailVerified ? 'Email verified' : 'Email not verified'">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6.5h18v11H3z" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M4 7l8 6 8-6" fill="none" stroke="currentColor" stroke-width="1.8"/></svg>
                </span>
                <span :class="session.phoneVerified ? 'rb-ok' : 'rb-warn'" :title="session.phoneVerified ? 'Phone verified' : 'Phone not verified'" :aria-label="session.phoneVerified ? 'Phone verified' : 'Phone not verified'">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 4.5h3l1.2 3.2-1.8 1.1a12 12 0 0 0 5 5l1.1-1.8 3.2 1.2v3c0 .8-.7 1.6-1.5 1.5C10.5 17 7 13.5 6.3 6c-.1-.8.7-1.5 1.7-1.5z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>
                </span>
            </span>
        </button>
        <div v-show="open" class="rb-menu" @click.stop>
            <h4>Tokens</h4>
            <div class="rb-menu-pad rb-account-tokens" :class="tokenTone">
                <strong>{{ remainingLabel }}</strong>
                <p class="rb-muted">{{ budget?.unlimited ? 'No cap on this account' : 'remaining this period' }}</p>
                <p class="rb-muted">{{ monthlyHint }}</p>
                <p v-if="budget?.paused" class="rb-error">AI is paused. Buy a pack or ask an admin for a grant.</p>
            </div>
            <button class="linkish" type="button" @click="go('/usage')">Buy tokens</button>
            <h4>Account</h4>
            <button class="linkish" type="button" @click="go('/profile')">Profile</button>
            <button class="linkish" type="button" @click="go('/usage')">Usage</button>
            <button class="linkish" type="button" @click="go('/notifications')">
                Notifications
                <span v-if="events.length" class="rb-badge">{{ events.length }}</span>
            </button>
            <button class="linkish danger" type="button" @click="logout">Logout</button>

            <h4>Verification Status</h4>
            <button v-if="session.needsVerification" class="linkish" type="button" @click="go('/verify')">
                {{ session.verifyPrompt }}
            </button>
            <div class="rb-menu-pad">
                <p :class="session.emailVerified ? 'rb-ok' : 'rb-warn'" style="margin:0 0 0.4rem">
                    {{ session.emailVerified ? 'Email Verified' : 'Email Unverified' }}
                </p>
                <div v-if="!session.emailVerified">
                    <input v-model="emailCode" class="rb-input" placeholder="Email code" maxlength="6">
                    <button class="rb-btn" type="button" @click="verifyEmail">Verify</button>
                    <button class="linkish" type="button" @click="resendEmail">Resend Verification Email</button>
                </div>
                <p :class="session.phoneVerified ? 'rb-ok' : 'rb-warn'" style="margin:0.6rem 0 0.4rem">
                    {{ session.phoneVerified ? 'Phone Verified' : 'Phone Unverified' }}
                </p>
                <div v-if="!session.phoneVerified">
                    <input v-model="smsCode" class="rb-input" placeholder="Phone code" maxlength="6">
                    <button class="rb-btn" type="button" @click="verifySms">Verify</button>
                    <button class="linkish" type="button" @click="resendSms">Resend SMS Code</button>
                </div>
            </div>

            <h4>Notification Preferences</h4>
            <label class="rb-switch">
                <input v-model="emailOn" type="checkbox" @change="savePrefs">
                Email Notifications
            </label>
            <label class="rb-switch">
                <input v-model="smsOn" type="checkbox" @change="savePrefs">
                SMS Notifications
            </label>

            <h4>Roles</h4>
            <div class="rb-menu-pad">
                <span v-for="role in session.roleNames" :key="role" class="rb-chip">{{ role }}</span>
                <span v-if="!session.roleNames.length" class="rb-muted">None</span>
            </div>

            <h4>System</h4>
            <PageNoteButton @open="open = false" />
            <button class="linkish" type="button" @click="showDebug = !showDebug">App State Debug</button>
            <pre v-if="showDebug" class="rb-debug">{{ JSON.stringify(session.user, null, 2) }}</pre>
            <p v-if="message" class="rb-ok rb-menu-pad">{{ message }}</p>
            <p v-if="error" class="rb-error rb-menu-pad">{{ error }}</p>
        </div>
    </div>
</template>
