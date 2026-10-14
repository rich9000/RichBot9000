<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { RouterLink, useRoute, useRouter } from 'vue-router';
import { api } from '../api/client';
import { openTeleprompterSocket } from '../teleprompterWs';

const route = useRoute();
const router = useRouter();
const code = ref(String(route.query.code || '').toUpperCase());
const rooms = ref([]);
const loadingList = ref(true);
const joining = ref(false);
const error = ref('');
const connected = ref(false);
const hostLive = ref(false);
const joined = ref(false);
const sessionName = ref('');
const index = ref(0);
const total = ref(0);
const listening = ref(false);
const startingListen = ref(false);
const autoFollow = ref(true);
const hasScript = ref(false);
const hostError = ref('');
const VIEWPORT_DEFAULT = 'width=device-width, initial-scale=1.0, viewport-fit=cover';
const VIEWPORT_CLICKER = 'width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover';
let socket = null;
let wantSocket = false;
let poll = 0;
let lastTouch = 0;
let viewportPrev = '';

function setClickerViewport(on) {
    const meta = document.querySelector('meta[name="viewport"]');
    if (!meta) {
        return;
    }
    if (on) {
        viewportPrev = meta.getAttribute('content') || VIEWPORT_DEFAULT;
        meta.setAttribute('content', VIEWPORT_CLICKER);
        return;
    }
    meta.setAttribute('content', viewportPrev || VIEWPORT_DEFAULT);
}

function press(event, fn) {
    if (event?.currentTarget?.disabled) {
        return;
    }
    if (event?.type === 'touchend') {
        event.preventDefault();
        lastTouch = Date.now();
        fn();
        return;
    }
    if (Date.now() - lastTouch < 500) {
        return;
    }
    fn();
}

const liveRooms = computed(() => rooms.value.filter((row) => row.host_online));
const canControl = computed(() => connected.value && hostLive.value);
const statusLabel = computed(() => {
    if (joining.value) {
        return 'Joining…';
    }
    if (!joined.value) {
        if (liveRooms.value.length === 1) {
            return '1 teleprompter connected';
        }
        if (liveRooms.value.length > 1) {
            return `${liveRooms.value.length} teleprompters connected`;
        }
        return 'No teleprompters connected';
    }
    if (!connected.value) {
        return error.value || 'Reconnecting…';
    }
    if (!hostLive.value) {
        return 'Waiting for teleprompter';
    }
    if (total.value > 0) {
        return `${index.value + 1} / ${total.value}`;
    }
    return sessionName.value || 'Connected';
});

function roomLabel(row) {
    return row?.name || 'Teleprompter';
}

function roomMeta(row) {
    if (!row?.host_online) {
        return 'Offline';
    }
    if (row.total > 0) {
        return `${Number(row.index) + 1} / ${row.total}`;
    }
    return 'Live';
}

function countHosts(members) {
    return (members || []).some((row) => String(row?.type || '').replace(/\0/g, '').trim() === 'teleprompter');
}

function send(action, extra = {}) {
    if (!connected.value) {
        return;
    }
    socket?.send({ type: 'teleprompter_control', action, ...extra });
}

function requestSync() {
    socket?.send({ type: 'teleprompter_control', action: 'sync' });
}

function toggleListenRemote() {
    if (!connected.value) {
        return;
    }
    if (listening.value || startingListen.value) {
        listening.value = false;
        startingListen.value = false;
        send('listen');
        return;
    }
    if (!hasScript.value) {
        hostError.value = 'Load copy on the teleprompter first.';
    }
    startingListen.value = true;
    send('listen');
}

function toggleFollowRemote() {
    if (!connected.value) {
        return;
    }
    autoFollow.value = !autoFollow.value;
    send('auto_follow', { on: autoFollow.value });
}

function onMessage(data) {
    const type = data?.type || data?.event;
    if (type === 'joined') {
        hostLive.value = countHosts(data.members);
        requestSync();
        return;
    }
    if (type === 'user_joined' && String(data.member_type || '').replace(/\0/g, '').trim() === 'teleprompter') {
        hostLive.value = true;
        return;
    }
    if (type === 'user_left' && String(data.member_type || '').replace(/\0/g, '').trim() === 'teleprompter') {
        hostLive.value = false;
        return;
    }
    if (type === 'teleprompter_state') {
        hostLive.value = true;
        index.value = Number(data.index) || 0;
        total.value = Number(data.total) || 0;
        listening.value = Boolean(data.listening);
        startingListen.value = Boolean(data.starting);
        if (typeof data.auto_follow === 'boolean') {
            autoFollow.value = data.auto_follow;
        }
        hasScript.value = typeof data.has_script === 'boolean' ? data.has_script : total.value > 0;
        if (data.name) {
            sessionName.value = data.name;
        }
        hostError.value = String(data.error || '');
    }
}

function stopSocket() {
    wantSocket = false;
    joined.value = false;
    try {
        socket?.close();
    } catch {
        /* ignore */
    }
    socket = null;
    connected.value = false;
    hostLive.value = false;
    listening.value = false;
    startingListen.value = false;
    hasScript.value = false;
    hostError.value = '';
}

async function loadRooms() {
    try {
        const data = await api.get('/teleprompter/rooms');
        rooms.value = Array.isArray(data.rooms) ? data.rooms : [];
        if (!joined.value && !joining.value && !code.value && liveRooms.value.length === 1) {
            await joinWithCode(liveRooms.value[0].code);
        }
    } catch (e) {
        if (!joined.value) {
            error.value = e.data?.message || e.message || 'Could not load teleprompters.';
        }
    } finally {
        loadingList.value = false;
    }
}

async function joinWithCode(raw) {
    const next = String(raw || '').toUpperCase().replace(/[^A-Z0-9]/g, '');
    if (next.length < 4) {
        error.value = 'Enter the control code from the teleprompter.';
        return;
    }
    joining.value = true;
    error.value = '';
    stopSocket();
    try {
        const data = await api.post('/teleprompter/join', { code: next });
        code.value = data.code || next;
        sessionName.value = data.name || 'Teleprompter';
        if (String(route.query.code || '').toUpperCase() !== code.value) {
            router.replace({ path: '/teleprompter/remote', query: { code: code.value } });
        }
        wantSocket = true;
        joined.value = true;
        socket = openTeleprompterSocket({
            ticket: data.ticket,
            onMessage,
            onStatus(status) {
                connected.value = status === 'connected';
                if (status === 'connected') {
                    requestSync();
                } else {
                    hostLive.value = false;
                }
            },
            shouldReconnect: () => wantSocket,
        });
    } catch (e) {
        error.value = e.data?.message || e.message || 'Could not join that teleprompter.';
        stopSocket();
    } finally {
        joining.value = false;
    }
}

function onSubmit() {
    joinWithCode(code.value);
}

function leave() {
    stopSocket();
    code.value = '';
    sessionName.value = '';
    router.replace({ path: '/teleprompter/remote' });
    loadRooms();
}

onMounted(async () => {
    setClickerViewport(true);
    await loadRooms();
    if (code.value && !joined.value) {
        await joinWithCode(code.value);
    }
    poll = window.setInterval(() => {
        if (!joined.value) {
            loadRooms();
        }
    }, 3000);
});

onUnmounted(() => {
    if (poll) {
        window.clearInterval(poll);
    }
    stopSocket();
    setClickerViewport(false);
});
</script>

<template>
    <div class="rb-prompter rb-prompter-clicker">
        <header class="rb-prompter-bar">
            <RouterLink class="rb-btn sm ghost" to="/teleprompter">Teleprompter</RouterLink>
            <strong class="rb-prompter-title">Remote</strong>
            <span class="rb-muted rb-prompter-meta">{{ statusLabel }}</span>
        </header>

        <div v-if="!joined" class="rb-prompter-clicker-join">
            <p v-if="error" class="rb-error">{{ error }}</p>
            <p v-if="loadingList" class="rb-muted">Looking for your teleprompters…</p>
            <div v-else-if="liveRooms.length" class="rb-prompter-session-list">
                <button
                    v-for="row in liveRooms"
                    :key="row.code"
                    class="rb-prompter-session"
                    type="button"
                    :disabled="joining"
                    @touchend.prevent="press($event, () => joinWithCode(row.code))"
                    @click="press($event, () => joinWithCode(row.code))"
                >
                    <strong>{{ roomLabel(row) }}</strong>
                    <span class="rb-prompter-session-code">{{ row.code }}</span>
                    <span class="rb-muted">{{ roomMeta(row) }}</span>
                </button>
            </div>
            <p v-else class="rb-muted">Turn Remote on from a teleprompter signed in as you, then it will show up here.</p>
            <form class="rb-prompter-clicker-code-form" @submit.prevent="onSubmit">
                <label for="rb-prompter-code">Or enter a code</label>
                <input
                    id="rb-prompter-code"
                    v-model="code"
                    class="rb-input rb-prompter-code-input"
                    autocomplete="off"
                    autocapitalize="characters"
                    spellcheck="false"
                    maxlength="12"
                    placeholder="ABC123"
                    @input="code = String(code || '').toUpperCase()"
                >
                <button class="rb-btn" type="submit" :disabled="joining || !String(code || '').trim()">
                    {{ joining ? 'Joining…' : 'Connect' }}
                </button>
            </form>
        </div>

        <div v-else class="rb-prompter-clicker-pad">
            <p v-if="error" class="rb-error">{{ error }}</p>
            <p v-else-if="hostError" class="rb-error">{{ hostError }}</p>
            <p class="rb-prompter-clicker-code">{{ sessionName || code }}</p>
            <p class="rb-muted">{{ code }} · {{ statusLabel }}</p>
            <div class="rb-prompter-clicker-btns">
                <button
                    class="rb-btn rb-prompter-clicker-btn"
                    type="button"
                    :disabled="!canControl"
                    @touchend.prevent="press($event, () => send('back'))"
                    @click="press($event, () => send('back'))"
                >Back</button>
                <button
                    class="rb-btn rb-prompter-clicker-btn"
                    type="button"
                    :disabled="!canControl"
                    @touchend.prevent="press($event, () => send('next'))"
                    @click="press($event, () => send('next'))"
                >Next</button>
            </div>
            <button
                class="rb-btn rb-prompter-clicker-listen"
                :class="{ danger: listening }"
                type="button"
                :disabled="!connected"
                @touchend.prevent="press($event, toggleListenRemote)"
                @click="press($event, toggleListenRemote)"
            >
                {{ startingListen ? 'Starting…' : (listening ? 'Stop listen' : 'Listen') }}
            </button>
            <button
                class="rb-btn rb-prompter-clicker-listen ghost"
                :class="{ on: autoFollow }"
                type="button"
                :disabled="!connected"
                @touchend.prevent="press($event, toggleFollowRemote)"
                @click="press($event, toggleFollowRemote)"
            >
                {{ autoFollow ? 'Auto-follow on' : 'Auto-follow off' }}
            </button>
            <p class="rb-muted">Listen uses the teleprompter computer’s microphone. Auto-follow only moves the copy while Listen is on.</p>
            <button class="rb-btn sm ghost" type="button" @click="leave">Leave</button>
        </div>
    </div>
</template>
