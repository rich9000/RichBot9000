<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { formatPhone, relativeTime, snippet, formatTokens, formatAudioDuration } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import TokenBudgetCard from '../components/TokenBudgetCard.vue';
import { useSessionStore } from '../stores/session';

const route = useRoute();
const router = useRouter();
const session = useSessionStore();

const row = ref(null);
const roles = ref([]);
const events = ref([]);
const error = ref('');
const message = ref('');
const loading = ref(true);
const eventsLoading = ref(false);
const saving = ref(false);

const showName = ref(false);
const showPhone = ref(false);
const showRoles = ref(false);
const showPrefs = ref(false);
const showPassword = ref(false);
const showBudget = ref(false);

const nameForm = reactive({ name: '' });
const phoneForm = reactive({ phone_number: '' });
const roleForm = reactive({ role_ids: [] });
const prefsForm = reactive({ email_notifications: true, sms_notifications: false });
const passwordForm = reactive({
    current_password: '',
    password: '',
    password_confirmation: '',
});
const budgetForm = reactive({
    monthly_allotment: '',
    unlimited: false,
    grant_tokens: '',
    grant_note: '',
});

const isAdminRoute = computed(() => String(route.name || '') === 'admin-user-show');
const isSelf = computed(() => {
    if (!row.value || !session.user) {
        return !isAdminRoute.value;
    }
    return Number(row.value.id) === Number(session.user.id);
});
const canAdminEdit = computed(() => session.isAdmin && isAdminRoute.value);
const canEditAccount = computed(() => isSelf.value || canAdminEdit.value);
const canEditRoles = computed(() => canAdminEdit.value);
const canChangePassword = computed(() => isSelf.value);
const canDelete = computed(() => canAdminEdit.value && !isSelf.value);

const toolGroupList = computed(() => {
    const groups = row.value?.tool_groups || row.value?.toolGroups || [];
    return groups.map((group) => group.name).filter(Boolean);
});

const recentEvents = computed(() => (events.value || []).slice(0, 8));

function prefOn(value) {
    return String(value || '').toLowerCase() === 'enabled';
}

function prefLabel(value) {
    return prefOn(value) ? 'On' : 'Off';
}

function verifiedLabel(at) {
    if (!at) {
        return 'Not verified';
    }
    return `Verified · ${relativeTime(at)}`;
}

function fail(e) {
    return session.failMessage(e);
}

async function loadUser() {
    if (isAdminRoute.value && route.params.id) {
        row.value = await api.get(`/users/${route.params.id}`);
        return;
    }
    await session.hydrate();
    row.value = session.user ? { ...session.user } : null;
    if (row.value?.id) {
        try {
            row.value = await api.get(`/users/${row.value.id}`);
        } catch {
            /* keep session user */
        }
    }
}

async function loadRoles() {
    if (!canEditRoles.value && !canAdminEdit.value) {
        roles.value = [];
        return;
    }
    try {
        const data = await api.get('/roles');
        roles.value = Array.isArray(data) ? data : [];
    } catch {
        roles.value = [];
    }
}

async function loadEvents() {
    if (!row.value?.id) {
        events.value = [];
        return;
    }
    eventsLoading.value = true;
    try {
        const params = new URLSearchParams({ simple: '1' });
        if (isAdminRoute.value) {
            params.set('user_id', String(row.value.id));
        } else {
            params.set('user_specific', '1');
        }
        const data = await api.get(`/eventlogs?${params.toString()}`);
        events.value = Array.isArray(data) ? data : [];
    } catch (e) {
        events.value = [];
        error.value = fail(e);
    } finally {
        eventsLoading.value = false;
    }
}

async function load() {
    error.value = '';
    await loadUser();
    await Promise.all([loadRoles(), loadEvents()]);
}

onMounted(async () => {
    try {
        await load();
    } catch (e) {
        error.value = fail(e);
    } finally {
        loading.value = false;
    }
});

watch(() => String(route.params.id || '') + String(route.name || ''), async () => {
    loading.value = true;
    try {
        await load();
    } catch (e) {
        error.value = fail(e);
    } finally {
        loading.value = false;
    }
});

function applyUser(next) {
    if (next) {
        row.value = next;
        if (isSelf.value) {
            session.applyUser(next);
        }
    }
}

function openName() {
    error.value = '';
    nameForm.name = row.value?.name || '';
    showName.value = true;
}
function openPhone() {
    error.value = '';
    phoneForm.phone_number = row.value?.phone_number || '';
    showPhone.value = true;
}
function openRoles() {
    error.value = '';
    roleForm.role_ids = (row.value?.roles || []).map((role) => role.id);
    showRoles.value = true;
}
function openPrefs() {
    error.value = '';
    prefsForm.email_notifications = prefOn(row.value?.email_notifications);
    prefsForm.sms_notifications = prefOn(row.value?.sms_notifications);
    showPrefs.value = true;
}
function openPassword() {
    error.value = '';
    passwordForm.current_password = '';
    passwordForm.password = '';
    passwordForm.password_confirmation = '';
    showPassword.value = true;
}

async function saveAdmin(payload, close) {
    error.value = '';
    saving.value = true;
    try {
        const data = await api.put(`/users/${row.value.id}`, payload);
        applyUser(data.user || null);
        if (!data.user) {
            await loadUser();
        }
        close();
        message.value = data.message || 'Saved.';
    } catch (e) {
        error.value = fail(e);
    } finally {
        saving.value = false;
    }
}

async function saveSelfProfile(payload, close) {
    error.value = '';
    saving.value = true;
    try {
        const data = await api.put('/profile', payload);
        applyUser(data.user || null);
        await session.hydrate();
        await loadUser();
        close();
        message.value = data.message || 'Profile updated.';
    } catch (e) {
        error.value = fail(e);
    } finally {
        saving.value = false;
    }
}

async function saveName() {
    if (isSelf.value && !canAdminEdit.value) {
        await saveSelfProfile({ name: nameForm.name, phone_number: row.value.phone_number || '' }, () => {
            showName.value = false;
        });
        return;
    }
    await saveAdmin({ name: nameForm.name }, () => { showName.value = false; });
}

async function savePhone() {
    if (isSelf.value && !canAdminEdit.value) {
        await saveSelfProfile({ name: row.value.name, phone_number: phoneForm.phone_number }, () => {
            showPhone.value = false;
        });
        return;
    }
    await saveAdmin({ phone_number: phoneForm.phone_number }, () => { showPhone.value = false; });
}

async function saveRoles() {
    await saveAdmin({ roles: roleForm.role_ids }, () => { showRoles.value = false; });
}

async function savePrefs() {
    if (isSelf.value && !canAdminEdit.value) {
        error.value = '';
        saving.value = true;
        try {
            const data = await api.post('/notification-preferences', {
                email_notifications: prefsForm.email_notifications,
                sms_notifications: prefsForm.sms_notifications,
            });
            session.applyUser({
                email_notifications: data.email_notifications,
                sms_notifications: data.sms_notifications,
            });
            await loadUser();
            showPrefs.value = false;
            message.value = data.message || 'Notification preferences saved.';
        } catch (e) {
            error.value = fail(e);
        } finally {
            saving.value = false;
        }
        return;
    }
    await saveAdmin({
        email_notifications: prefsForm.email_notifications,
        sms_notifications: prefsForm.sms_notifications,
    }, () => { showPrefs.value = false; });
}

async function savePassword() {
    error.value = '';
    saving.value = true;
    try {
        const data = await api.put('/password/update', { ...passwordForm });
        showPassword.value = false;
        message.value = data.message || 'Password updated.';
    } catch (e) {
        error.value = fail(e);
    } finally {
        saving.value = false;
    }
}

async function removeRow() {
    if (!canDelete.value) {
        return;
    }
    if (!confirm(`Delete user “${row.value.name}”?`)) {
        return;
    }
    try {
        await api.del(`/users/${row.value.id}`);
        router.push('/admin/users');
    } catch (e) {
        error.value = fail(e);
    }
}

function activityLabel(item) {
    return item.event_type || item.type || 'event';
}

function activityText(item) {
    return snippet(item.description || item.message || '', 90);
}

const usage = computed(() => row.value?.usage || null);
const storedText = computed(() => row.value?.conversation_tokens || null);
const usageByKind = computed(() => usage.value?.by_kind || []);
const usageByType = computed(() => usage.value?.by_type || []);
const budget = computed(() => row.value?.budget || null);
const ledger = computed(() => row.value?.ledger || []);

function applyBudgetForm() {
    const current = row.value?.budget || {};
    budgetForm.monthly_allotment = current.monthly_allotment_override == null ? '' : String(current.monthly_allotment_override);
    budgetForm.unlimited = Boolean(current.unlimited);
    budgetForm.grant_tokens = '';
    budgetForm.grant_note = '';
}

function openBudget() {
    applyBudgetForm();
    error.value = '';
    showBudget.value = true;
}

async function saveBudget() {
    if (!row.value?.id) {
        return;
    }
    error.value = '';
    saving.value = true;
    try {
        const payload = {
            unlimited: Boolean(budgetForm.unlimited),
            monthly_allotment: budgetForm.monthly_allotment === '' ? null : Number(budgetForm.monthly_allotment),
        };
        const data = await api.put(`/admin/users/${row.value.id}/token-budget`, payload);
        row.value = { ...row.value, budget: data.budget, ledger: data.ledger };
        applyBudgetForm();
        message.value = 'Token budget saved.';
        showBudget.value = false;
    } catch (e) {
        error.value = fail(e);
    } finally {
        saving.value = false;
    }
}

async function grantTokens() {
    if (!row.value?.id) {
        return;
    }
    const tokens = Number(budgetForm.grant_tokens);
    if (!Number.isFinite(tokens) || tokens === 0) {
        error.value = 'Enter a non-zero token amount.';
        return;
    }
    error.value = '';
    saving.value = true;
    try {
        const data = await api.post(`/admin/users/${row.value.id}/token-grants`, {
            tokens,
            note: budgetForm.grant_note || null,
        });
        row.value = { ...row.value, budget: data.budget, ledger: data.ledger };
        applyBudgetForm();
        message.value = tokens > 0 ? 'Tokens granted.' : 'Balance adjusted.';
        showBudget.value = false;
    } catch (e) {
        error.value = fail(e);
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink v-if="isAdminRoute" class="rb-back" to="/admin/users">Users</RouterLink>
            <h1>{{ isAdminRoute ? (row?.name || 'User') : 'Profile' }}</h1>
            <p class="rb-muted">{{ row?.email || (isAdminRoute ? 'Account details for this user.' : 'Your account details, verification, and notification settings.') }}</p>
        </div>
        <div class="rb-row-actions">
            <button
                v-if="canChangePassword"
                class="rb-btn ghost"
                type="button"
                :disabled="!row"
                @click="openPassword"
            >Change password</button>
            <button
                v-if="canDelete"
                class="rb-btn danger"
                type="button"
                :disabled="!row"
                @click="removeRow"
            >Delete</button>
        </div>
    </div>

    <p v-if="error && !showName && !showPhone && !showRoles && !showPrefs && !showPassword && !showBudget" class="rb-error">{{ error }}</p>
    <p v-if="message && !showName && !showPhone && !showRoles && !showPrefs && !showPassword && !showBudget" class="rb-ok">{{ message }}</p>
    <LoadingState v-if="loading" :label="isAdminRoute ? 'Loading user…' : 'Loading profile…'" />

    <template v-else-if="row">
        <section class="rb-card">
            <ul class="rb-detail-list">
                <li class="rb-detail-row">
                    <span class="rb-detail-label">Name</span>
                    <span class="rb-detail-value">{{ row.name || '—' }}</span>
                    <span class="rb-detail-actions">
                        <button v-if="canEditAccount" class="rb-btn sm ghost" type="button" @click="openName">Edit</button>
                    </span>
                </li>
                <li class="rb-detail-row">
                    <span class="rb-detail-label">Email</span>
                    <span class="rb-detail-value">{{ row.email || '—' }}</span>
                    <span class="rb-detail-actions"></span>
                </li>
                <li v-if="row.username" class="rb-detail-row">
                    <span class="rb-detail-label">Username</span>
                    <span class="rb-detail-value">{{ row.username }}</span>
                    <span class="rb-detail-actions"></span>
                </li>
                <li class="rb-detail-row">
                    <span class="rb-detail-label">Phone</span>
                    <span class="rb-detail-value">{{ formatPhone(row.phone_number) || '—' }}</span>
                    <span class="rb-detail-actions">
                        <button v-if="canEditAccount" class="rb-btn sm ghost" type="button" @click="openPhone">Edit</button>
                    </span>
                </li>
                <li class="rb-detail-row">
                    <span class="rb-detail-label">Email verified</span>
                    <span class="rb-detail-value" :class="row.email_verified_at ? 'rb-ok' : 'rb-warn'">
                        {{ verifiedLabel(row.email_verified_at) }}
                    </span>
                    <span class="rb-detail-actions">
                        <RouterLink
                            v-if="isSelf && !row.email_verified_at"
                            class="rb-btn sm"
                            to="/verify"
                        >Verify</RouterLink>
                    </span>
                </li>
                <li class="rb-detail-row">
                    <span class="rb-detail-label">Phone verified</span>
                    <span class="rb-detail-value" :class="row.phone_verified_at ? 'rb-ok' : 'rb-warn'">
                        {{ verifiedLabel(row.phone_verified_at) }}
                    </span>
                    <span class="rb-detail-actions">
                        <RouterLink
                            v-if="isSelf && !row.phone_verified_at"
                            class="rb-btn sm"
                            to="/verify"
                        >Verify</RouterLink>
                    </span>
                </li>
                <li class="rb-detail-row">
                    <span class="rb-detail-label">Notifications</span>
                    <span class="rb-detail-value">
                        Email {{ prefLabel(row.email_notifications) }}
                        · SMS {{ prefLabel(row.sms_notifications) }}
                    </span>
                    <span class="rb-detail-actions">
                        <button v-if="canEditAccount" class="rb-btn sm ghost" type="button" @click="openPrefs">Edit</button>
                    </span>
                </li>
                <li class="rb-detail-row">
                    <span class="rb-detail-label">Roles</span>
                    <span class="rb-detail-value">
                        <span v-for="role in (row.roles || [])" :key="role.id || role.name" class="rb-pill">{{ role.name }}</span>
                        <span v-if="!(row.roles || []).length" class="rb-muted">None</span>
                    </span>
                    <span class="rb-detail-actions">
                        <button v-if="canEditRoles" class="rb-btn sm ghost" type="button" @click="openRoles">Edit</button>
                    </span>
                </li>
                <li class="rb-detail-row">
                    <span class="rb-detail-label">Tool groups</span>
                    <span class="rb-detail-value">
                        <span v-for="name in toolGroupList" :key="name" class="rb-pill">{{ name }}</span>
                        <span v-if="!toolGroupList.length" class="rb-muted">None</span>
                    </span>
                    <span class="rb-detail-actions"></span>
                </li>
                <li class="rb-detail-row">
                    <span class="rb-detail-label">Joined</span>
                    <span class="rb-detail-value">{{ relativeTime(row.created_at) }}</span>
                    <span class="rb-detail-actions"></span>
                </li>
                <li class="rb-detail-row">
                    <span class="rb-detail-label">Updated</span>
                    <span class="rb-detail-value">{{ relativeTime(row.updated_at) }}</span>
                    <span class="rb-detail-actions"></span>
                </li>
            </ul>
        </section>

        <section class="rb-card">
            <div class="rb-card-head">
                <h2>Token budget</h2>
                <button
                    v-if="canAdminEdit"
                    class="rb-btn sm ghost"
                    type="button"
                    @click="openBudget"
                >Edit budget</button>
            </div>
            <TokenBudgetCard :budget="budget" :ledger="ledger" />
        </section>

        <section class="rb-card">
            <div class="rb-card-head">
                <h2>Usage</h2>
                <RouterLink class="rb-btn sm ghost" :to="isAdminRoute ? '/admin/usage' : '/usage'">
                    {{ isAdminRoute ? 'Site usage' : 'Open usage' }}
                </RouterLink>
            </div>
            <div class="rb-stats">
                <div class="rb-stat">
                    <span class="rb-muted">Billed tokens</span>
                    <strong>{{ formatTokens(usage?.tokens) }}</strong>
                    <span class="rb-muted">{{ usage?.events || 0 }} events</span>
                </div>
                <div class="rb-stat">
                    <span class="rb-muted">Audio</span>
                    <strong>{{ formatAudioDuration(usage?.audio_ms) }}</strong>
                    <span class="rb-muted">whisper, voice, listen</span>
                </div>
                <div class="rb-stat">
                    <span class="rb-muted">Images</span>
                    <strong>{{ usage?.images || 0 }}</strong>
                </div>
                <div class="rb-stat">
                    <span class="rb-muted">Stored text (est.)</span>
                    <strong>{{ formatTokens(storedText?.tokens) }}</strong>
                    <span class="rb-muted">{{ storedText?.messages || 0 }} messages · chars/4</span>
                </div>
            </div>
            <table v-if="usageByKind.length" class="rb-table" style="margin-top:0.85rem">
                <thead><tr><th>Kind</th><th>Tokens</th><th>Audio</th><th>Images</th><th>Events</th></tr></thead>
                <tbody>
                    <tr v-for="item in usageByKind" :key="item.kind">
                        <td><span class="rb-pill">{{ item.kind }}</span></td>
                        <td class="rb-nowrap">{{ formatTokens(item.tokens) }}</td>
                        <td class="rb-nowrap">{{ formatAudioDuration(item.audio_ms) }}</td>
                        <td>{{ item.images || 0 }}</td>
                        <td>{{ item.events || 0 }}</td>
                    </tr>
                </tbody>
            </table>
            <table v-if="usageByType.length" class="rb-table" style="margin-top:0.85rem">
                <thead><tr><th>Conversation type</th><th>Threads</th><th>Tokens</th><th>Audio</th><th>Images</th></tr></thead>
                <tbody>
                    <tr v-for="item in usageByType" :key="item.type">
                        <td><span class="rb-pill">{{ item.type }}</span></td>
                        <td>{{ item.conversations || 0 }}</td>
                        <td class="rb-nowrap">{{ formatTokens(item.tokens) }}</td>
                        <td class="rb-nowrap">{{ formatAudioDuration(item.audio_ms) }}</td>
                        <td>{{ item.images || 0 }}</td>
                    </tr>
                </tbody>
            </table>
            <p v-if="!usageByKind.length" class="rb-empty">No billed usage recorded yet for this account.</p>
        </section>

        <section class="rb-card">
            <div class="rb-card-head">
                <h2>Recent activity</h2>
                <button class="rb-btn sm ghost" type="button" :disabled="eventsLoading" @click="loadEvents">
                    {{ eventsLoading ? 'Loading…' : 'Refresh' }}
                </button>
            </div>
            <LoadingState v-if="eventsLoading && !events.length" label="Loading activity…" />
            <ul v-else-if="recentEvents.length" class="rb-detail-list">
                <li v-for="item in recentEvents" :key="item.id" class="rb-detail-row">
                    <span class="rb-detail-label">{{ relativeTime(item.created_at) }}</span>
                    <span class="rb-detail-value">
                        <span class="rb-pill">{{ activityLabel(item) }}</span>
                        {{ activityText(item) }}
                    </span>
                    <span class="rb-detail-actions"></span>
                </li>
            </ul>
            <p v-else class="rb-empty">No recent events for this account.</p>
        </section>
    </template>

    <FormModal v-if="showName" title="Edit name" @close="showName = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveName">
            <label>Name</label>
            <input v-model="nameForm.name" class="rb-input" required autofocus>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showPhone" title="Edit phone" @close="showPhone = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="savePhone">
            <label>Phone</label>
            <input v-model="phoneForm.phone_number" class="rb-input" type="tel" autofocus placeholder="1234567890">
            <p class="rb-muted" style="margin:-0.4rem 0 0.75rem">Changing the phone number clears phone verification.</p>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showPrefs" title="Notification preferences" @close="showPrefs = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="savePrefs">
            <label class="rb-switch" style="padding-left:0;margin-bottom:0.6rem">
                <input v-model="prefsForm.email_notifications" type="checkbox">
                Email notifications
            </label>
            <label class="rb-switch" style="padding-left:0;margin-bottom:0.85rem">
                <input v-model="prefsForm.sms_notifications" type="checkbox">
                SMS notifications
            </label>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showRoles" title="Roles" @close="showRoles = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveRoles">
            <div class="rb-check-list">
                <label v-for="role in roles" :key="role.id" class="rb-switch">
                    <input v-model="roleForm.role_ids" type="checkbox" :value="role.id"> {{ role.name }}
                </label>
            </div>
            <button class="rb-btn" type="submit" :disabled="saving || !roleForm.role_ids.length">{{ saving ? 'Saving…' : 'Save' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showPassword" title="Change password" @close="showPassword = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="savePassword">
            <label>Current password</label>
            <input v-model="passwordForm.current_password" class="rb-input" type="password" required autofocus>
            <label>New password</label>
            <input v-model="passwordForm.password" class="rb-input" type="password" required minlength="8">
            <label>Confirm new password</label>
            <input v-model="passwordForm.password_confirmation" class="rb-input" type="password" required minlength="8">
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Update password' }}</button>
        </form>
    </FormModal>

    <FormModal v-if="showBudget" title="Token budget" @close="showBudget = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form class="rb-form-compact" @submit.prevent="saveBudget">
            <label>Monthly allotment</label>
            <input v-model="budgetForm.monthly_allotment" class="rb-input" type="number" min="0" placeholder="Site default">
            <p class="rb-muted" style="margin:-0.4rem 0 0.75rem">Leave blank to use the site default.</p>
            <label class="rb-switch" style="padding-left:0;margin-bottom:0.85rem">
                <input v-model="budgetForm.unlimited" type="checkbox">
                Unlimited
            </label>
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Save allotment' }}</button>
        </form>
        <form class="rb-form-compact" style="margin-top:1rem" @submit.prevent="grantTokens">
            <label>Grant or adjust rollover</label>
            <input v-model="budgetForm.grant_tokens" class="rb-input" type="number" required placeholder="e.g. 50000 or -1000">
            <label>Note</label>
            <input v-model="budgetForm.grant_note" class="rb-input" maxlength="255" placeholder="Optional">
            <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : 'Apply grant' }}</button>
        </form>
    </FormModal>
</template>
