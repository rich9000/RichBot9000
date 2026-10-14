import { defineStore } from 'pinia';
import { api } from '../api/client';

export const useSessionStore = defineStore('session', {
    state: () => ({
        user: null,
        loading: false,
        error: '',
    }),
    getters: {
        isLoggedIn: (state) => Boolean(state.user),
        isAdmin: (state) => {
            const names = (state.user?.roles || []).map((r) => String(r.name || r).toLowerCase());
            return names.includes('admin') || names.includes('system');
        },
        roleNames: (state) => (state.user?.roles || []).map((r) => String(r.name || r).toLowerCase()),
        emailVerified: (state) => Boolean(state.user?.email_verified_at),
        phoneVerified: (state) => Boolean(state.user?.phone_verified_at),
        needsVerification: (state) => Boolean(state.user) && (!state.user?.email_verified_at || !state.user?.phone_verified_at),
        verifyPrompt: (state) => {
            if (!state.user) {
                return '';
            }
            const email = Boolean(state.user.email_verified_at);
            const phone = Boolean(state.user.phone_verified_at);
            if (!email && !phone) {
                return 'Verify your email and phone.';
            }
            if (!email) {
                return 'Verify your email.';
            }
            if (!phone) {
                return 'Verify your phone.';
            }
            return '';
        },
    },
    actions: {
        can(roles = ['*']) {
            if (!roles || roles.includes('*')) {
                return true;
            }
            const names = this.roleNames;
            if (names.includes('admin')) {
                return true;
            }
            return roles.some((role) => names.includes(String(role).toLowerCase()));
        },
        async hydrate() {
            if (!api.getToken()) {
                this.user = null;
                return;
            }
            try {
                this.user = await api.get('/user');
            } catch (e) {
                if (e.status === 401) {
                    api.setToken('');
                    this.user = null;
                }
            }
        },
        failMessage(error) {
            if (error?.data?.errors) {
                return Object.values(error.data.errors).flat().join(' ');
            }
            return error?.data?.error || error?.message || 'Request failed';
        },
        syncClassic(data) {
            try {
                const classic = JSON.parse(localStorage.getItem('app_state') || '{}');
                classic.apiToken = data.token;
                classic.user = data.user;
                classic.tokens = classic.tokens || {};
                classic.tokens.richbot = data.token;
                localStorage.setItem('app_state', JSON.stringify(classic));
                localStorage.setItem('api_token', data.token);
            } catch (e) {
                /* ignore classic shell sync */
            }
        },
        async applyAuth(data) {
            api.setToken(data.token);
            this.user = data.user;
            await this.hydrate();
            this.syncClassic({ token: data.token, user: this.user || data.user });
        },
        async login(email, password) {
            this.loading = true;
            this.error = '';
            try {
                const data = await api.post('/login', { email, password });
                await this.applyAuth(data);
            } catch (e) {
                this.error = this.failMessage(e) || 'Login failed';
                throw e;
            } finally {
                this.loading = false;
            }
        },
        async register(payload) {
            this.loading = true;
            this.error = '';
            try {
                const data = await api.post('/register', payload);
                await this.applyAuth(data);
            } catch (e) {
                this.error = this.failMessage(e) || 'Registration failed';
                throw e;
            } finally {
                this.loading = false;
            }
        },
        async verifyEmail(token) {
            const data = await api.post('/verify-email', { token });
            if (data.user) {
                this.applyUser(data.user);
            } else {
                await this.hydrate();
            }
            return data;
        },
        async verifyEmailPublic(token) {
            const data = await api.post('/verify-email-public', { token });
            if (this.user) {
                await this.hydrate();
            }
            return data;
        },
        async resendEmailVerification() {
            return api.post('/resend-email-verification', {});
        },
        async verifyPhone(token) {
            const data = await api.post('/verify-sms', { token });
            if (data.user) {
                this.applyUser(data.user);
            } else {
                await this.hydrate();
            }
            return data;
        },
        async resendPhoneVerification() {
            return api.post('/resend-sms-verification', {});
        },
        applyUser(user) {
            if (user) {
                this.user = { ...this.user, ...user };
            }
        },
        async logout() {
            try {
                await api.post('/logout', {});
            } catch (e) {
                /* still clear locally */
            }
            api.setToken('');
            this.user = null;
        },
    },
});
