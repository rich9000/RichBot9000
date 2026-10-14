<script setup>
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
import { RouterLink, RouterView, useRoute } from 'vue-router';
import { useSessionStore } from './stores/session';
import { useChatStore } from './stores/chat';
import { useCallStore } from './stores/call';
import { useApprovalStore } from './stores/approvals';
import { navGroups } from './nav';
import AccountMenu from './components/AccountMenu.vue';
import ApprovalModal from './components/ApprovalModal.vue';
import EasyModeWidget from './components/EasyModeWidget.vue';
import OrchestratorPanel from './components/OrchestratorPanel.vue';
import { useEasyModeStore } from './stores/easyMode';
import { useDisplayStore } from './stores/display';
import { easyModeForRoute } from './easyModePages';
import { voiceLive } from './voiceClient';
import { isMobileApp } from './mobileApp';

const NAV_COLLAPSE_KEY = 'rb-nav-collapsed';
const NAV_OPEN_KEY = 'rb-nav-open-groups';

const session = useSessionStore();
const chat = useChatStore();
const call = useCallStore();
const approvals = useApprovalStore();
const easy = useEasyModeStore();
const display = useDisplayStore();
const route = useRoute();

const chatPage = computed(() => route.name === 'chat' && !chat.minimized && chat.layoutMode !== 'easy');
const barePage = computed(() => !!route.meta.bare);
const prompterPage = computed(() => String(route.name || '').startsWith('teleprompter'));
const mobilePage = computed(() => Boolean(route.meta.mobile));
const mobileFlow = computed(() => mobilePage.value || (isMobileApp() && ['login', 'register', 'verify'].includes(route.name)));
const stripped = computed(() => barePage.value || mobileFlow.value || !session.isLoggedIn);
const orchEasy = computed(() => chat.isEasyLayout);

const navCollapsed = ref(false);
try {
    navCollapsed.value = localStorage.getItem(NAV_COLLAPSE_KEY) === '1';
} catch {
    /* ignore */
}

const navDrawerOpen = ref(false);
const compactNav = ref(false);
try {
    compactNav.value = window.matchMedia('(max-width: 900px)').matches;
} catch {
    /* ignore */
}
const navRailCollapsed = computed(() => navCollapsed.value && !compactNav.value);

function closeNavDrawer() {
    navDrawerOpen.value = false;
}

function toggleNavDrawer() {
    navDrawerOpen.value = !navDrawerOpen.value;
}

function onCompactNavChange(event) {
    compactNav.value = event.matches;
    if (!event.matches) {
        closeNavDrawer();
    }
}

function onDrawerKey(event) {
    if (event.key === 'Escape' && navDrawerOpen.value) {
        closeNavDrawer();
    }
}

const navScroll = ref(null);
const openGroups = ref({});
try {
    const saved = JSON.parse(localStorage.getItem(NAV_OPEN_KEY) || 'null');
    if (saved && typeof saved === 'object') {
        openGroups.value = saved;
    }
} catch {
    /* ignore */
}

function visibleItems(group) {
    return (group.items || []).filter((item) => session.can(item.roles));
}

function groupVisible(group) {
    return visibleItems(group).length > 0;
}

function queryMatches(queryString) {
    const expected = new URLSearchParams(queryString || '');
    for (const [key, value] of expected) {
        if (String(route.query[key] ?? '') !== value) {
            return false;
        }
    }
    return true;
}

function navItemActive(to) {
    const path = route.path;
    const [target, queryString] = String(to).split('?');
    if (target === '/') {
        return path === '/';
    }
    if (path !== target && !path.startsWith(`${target}/`)) {
        return false;
    }
    const longer = navGroups.some((group) => visibleItems(group).some((item) => {
        const other = String(item.to).split('?')[0];
        return other !== target && other.length > target.length && (path === other || path.startsWith(`${other}/`));
    }));
    if (longer) {
        return false;
    }
    if (queryString) {
        return queryMatches(queryString);
    }
    const specific = navGroups.some((group) => visibleItems(group).some((item) => {
        const [other, otherQuery] = String(item.to).split('?');
        return other === target && otherQuery && queryMatches(otherQuery);
    }));
    return !specific;
}

function groupHasActive(group) {
    return visibleItems(group).some((item) => navItemActive(item.to));
}

function isGroupOpen(group) {
    if (navRailCollapsed.value) {
        return false;
    }
    const label = typeof group === 'string' ? group : group.label;
    if (Object.prototype.hasOwnProperty.call(openGroups.value, label)) {
        return Boolean(openGroups.value[label]);
    }
    return false;
}

function revealActiveNav() {
    nextTick(() => {
        requestAnimationFrame(() => {
            const scroller = navScroll.value;
            if (!scroller) {
                return;
            }
            const active = scroller.querySelector('a.rb-nav-link.on');
            if (!active) {
                scroller.scrollTop = 0;
                return;
            }
            if (navRailCollapsed.value) {
                const head = active.closest('.rb-nav-section')?.querySelector('.rb-nav-section-head');
                if (head && typeof head.scrollIntoView === 'function') {
                    head.scrollIntoView({ block: 'nearest' });
                }
                return;
            }
            const section = active.closest('.rb-nav-section');
            const first = scroller.querySelector('.rb-nav-section');
            if (section && section === first) {
                scroller.scrollTop = 0;
                return;
            }
            const head = section?.querySelector('.rb-nav-section-head') || active;
            const box = scroller.getBoundingClientRect();
            const headTop = head.getBoundingClientRect().top;
            const activeBottom = active.getBoundingClientRect().bottom;
            if (headTop < box.top - 1) {
                scroller.scrollTop += headTop - box.top;
            } else if (activeBottom > box.bottom + 1) {
                scroller.scrollTop += activeBottom - box.bottom;
            }
        });
    });
}

function ensureActiveGroupOpen() {
    for (const group of navGroups) {
        if (groupHasActive(group) && openGroups.value[group.label] !== true) {
            openGroups.value = { ...openGroups.value, [group.label]: true };
            persistOpenGroups();
        }
    }
    revealActiveNav();
}

function onNavClick(item) {
    closeNavDrawer();
    if (item?.openChat) {
        chat.openMainChat();
    }
}

function persistOpenGroups() {
    try {
        localStorage.setItem(NAV_OPEN_KEY, JSON.stringify(openGroups.value));
    } catch {
        /* ignore */
    }
}

function toggleGroup(label) {
    if (navRailCollapsed.value) {
        navCollapsed.value = false;
        try {
            localStorage.setItem(NAV_COLLAPSE_KEY, '0');
        } catch {
            /* ignore */
        }
        openGroups.value = { ...openGroups.value, [label]: true };
        persistOpenGroups();
        return;
    }
    const next = !isGroupOpen(label);
    openGroups.value = { ...openGroups.value, [label]: next };
    persistOpenGroups();
}

function toggleNavCollapse() {
    navCollapsed.value = !navCollapsed.value;
    revealActiveNav();
    try {
        localStorage.setItem(NAV_COLLAPSE_KEY, navCollapsed.value ? '1' : '0');
    } catch {
        /* ignore */
    }
}

watch(() => route.path, () => {
    closeNavDrawer();
    ensureActiveGroupOpen();
}, { immediate: true });

const easyOn = computed(() => Boolean(easyModeForRoute(route)));
const easyPage = computed(() => easyModeForRoute(route)?.page || 'surveys');
const easyContext = computed(() => {
    const title = easy.entityTitle || easy.surveyTitle || undefined;
    const spec = easyModeForRoute(route, {
        survey_title: title,
        assistant_name: title,
        tool_name: title,
        cronbot_name: title,
        project_name: title,
        appointment_title: title,
        meeting_title: title,
        contact_name: title,
        integration_name: title,
        page_note_title: title,
        path_name: title,
        skill_name: title,
        phone_number_name: title,
        phone_tree_name: title,
        tool_group_name: title,
        remote_richbot_name: title,
        user_name: title,
        script_name: title,
        audio_file_name: title,
        document_name: title,
        page_path: route.path,
    });
    return spec?.context || {};
});

watch(() => [session.isLoggedIn, route.meta.mobile], () => {
    if (session.isLoggedIn) {
        const mobile = Boolean(route.meta.mobile) || isMobileApp();
        approvals.start({
            autoPresent: mobile,
            interval: mobile ? 5000 : 10000,
        });
    } else {
        approvals.stop();
    }
}, { immediate: true });

let compactMedia = null;

onMounted(() => {
    revealActiveNav();
    compactMedia = window.matchMedia('(max-width: 900px)');
    compactNav.value = compactMedia.matches;
    if (compactMedia.addEventListener) {
        compactMedia.addEventListener('change', onCompactNavChange);
    } else {
        compactMedia.addListener(onCompactNavChange);
    }
    document.addEventListener('keydown', onDrawerKey);
});

onUnmounted(() => {
    approvals.stop();
    document.removeEventListener('keydown', onDrawerKey);
    if (!compactMedia) {
        return;
    }
    if (compactMedia.removeEventListener) {
        compactMedia.removeEventListener('change', onCompactNavChange);
    } else {
        compactMedia.removeListener(onCompactNavChange);
    }
});
</script>

<template>
    <div
        v-if="stripped"
        class="rb-main"
        :class="{ 'rb-mobile-shell': mobileFlow, 'rb-main-prompter': prompterPage }"
        :style="barePage && !prompterPage ? 'margin:0;padding:1rem 1.25rem 2rem' : 'margin:0'"
    >
        <RouterView />
        <div v-if="mobilePage" id="rb-voice-host" class="rb-voice-host" aria-hidden="true"></div>
    </div>
    <div v-else class="rb-shell" :class="{ 'rb-nav-drawer-open': navDrawerOpen }">
        <button
            v-if="navDrawerOpen"
            class="rb-nav-scrim"
            type="button"
            aria-label="Close menu"
            @click="closeNavDrawer"
        ></button>
        <nav
            id="rb-nav"
            class="rb-nav"
            :class="{ 'rb-nav-collapsed': navRailCollapsed, 'rb-nav-open': navDrawerOpen }"
        >
            <div class="rb-nav-brand">
                <RouterLink to="/" class="rb-nav-brand-link" title="RichBot 9000">
                    <strong>RichBot 9000</strong>
                </RouterLink>
                <button
                    class="rb-nav-toggle"
                    type="button"
                    :title="navCollapsed ? 'Expand menu' : 'Collapse menu'"
                    :aria-label="navCollapsed ? 'Expand menu' : 'Collapse menu'"
                    :aria-expanded="!navCollapsed"
                    @click="toggleNavCollapse"
                >
                    <span class="rb-nav-toggle-icon" aria-hidden="true"></span>
                </button>
            </div>
            <div ref="navScroll" class="rb-nav-scroll">
            <div
                v-for="group in navGroups.filter(groupVisible)"
                :key="group.label"
                class="rb-nav-section"
                :class="{ open: isGroupOpen(group), active: groupHasActive(group) }"
            >
                <button
                    class="rb-nav-section-head"
                    type="button"
                    :title="group.label"
                    :data-short="group.label.charAt(0)"
                    :aria-expanded="isGroupOpen(group)"
                    @click="toggleGroup(group.label)"
                >
                    <span class="rb-nav-section-label">{{ group.label }}</span>
                    <span class="rb-nav-chevron" aria-hidden="true"></span>
                </button>
                <div v-show="isGroupOpen(group)" class="rb-nav-section-body">
                    <RouterLink
                        v-for="item in visibleItems(group)"
                        :key="item.to"
                        :to="item.to"
                        class="rb-nav-link"
                        :title="item.label"
                        :class="{ on: navItemActive(item.to) }"
                        :aria-current="navItemActive(item.to) ? 'page' : undefined"
                        @click="onNavClick(item)"
                    >
                        <span class="rb-nav-link-text">{{ item.label }}</span>
                    </RouterLink>
                </div>
            </div>
            </div>
        </nav>
        <div class="rb-body">
            <div class="rb-top">
                <button
                    class="rb-nav-hamburger"
                    type="button"
                    :title="navDrawerOpen ? 'Close menu' : 'Open menu'"
                    :aria-label="navDrawerOpen ? 'Close menu' : 'Open menu'"
                    :aria-expanded="navDrawerOpen"
                    aria-controls="rb-nav"
                    @click="toggleNavDrawer"
                >
                    <span class="rb-nav-hamburger-icon" aria-hidden="true"></span>
                </button>
                <p v-if="session.needsVerification && route.name !== 'verify'" class="rb-verify-bar">
                    {{ session.verifyPrompt }}
                    <RouterLink to="/verify">Open checks</RouterLink>
                </p>
                <button
                    v-if="approvals.pending"
                    class="rb-btn sm"
                    type="button"
                    @click="approvals.showLatest()"
                >{{ approvals.pending }} approval{{ approvals.pending === 1 ? '' : 's' }}</button>
                <button
                    v-if="orchEasy"
                    class="rb-btn sm ghost on"
                    type="button"
                    @click="chat.setFullLayout()"
                >Full chat</button>
                <button
                    v-else-if="easyOn"
                    class="rb-btn sm ghost"
                    :class="{ on: easy.panelOpen }"
                    type="button"
                    @click="easy.togglePanel()"
                >Easy mode</button>
                <button
                    v-else-if="route.name === 'home'"
                    class="rb-btn sm ghost"
                    type="button"
                    @click="chat.openEasyLayout('/')"
                >Easy mode</button>
                <AccountMenu />
            </div>
            <main class="rb-main" :class="{ 'rb-main-chat': chatPage, 'rb-main-easy': easyOn || orchEasy, 'rb-easy-open': (easyOn && easy.panelOpen) || orchEasy }">
                <OrchestratorPanel v-if="orchEasy" />
                <EasyModeWidget
                    v-if="easyOn && !orchEasy"
                    sticky
                    :page="easyPage"
                    :context="easyContext"
                />
                <div class="rb-page">
                    <RouterView />
                </div>
            </main>
            <div class="rb-dock">
                <div class="rb-dock-chat">
                    <button
                        class="rb-dock-chat-launch"
                        type="button"
                        title="Assistant Chat"
                        @click="chat.openMainChat()"
                    >
                        <strong>Assistant Chat</strong>
                        <span class="rb-muted"> {{ chat.dockLabel }}</span>
                    </button>
                    <button
                        v-if="chat.active && (chat.minimized || route.name !== 'chat' || orchEasy)"
                        class="rb-btn sm"
                        type="button"
                        @click="chat.openMainChat()"
                    >Open</button>
                    <button
                        v-if="chat.active && route.name === 'chat' && !chat.minimized && !orchEasy"
                        class="rb-btn sm ghost"
                        type="button"
                        @click="chat.minimize()"
                    >Minimize</button>
                    <button
                        v-if="chat.voiceStatus === 'listening' || chat.voiceStatus === 'connecting' || voiceLive"
                        class="rb-btn danger sm"
                        type="button"
                        @click="chat.stopTalk()"
                    >Hang up</button>
                    <button
                        v-if="chat.active && (chat.assistantId || chat.pathId || chat.orchestratorId)"
                        class="rb-btn sm ghost"
                        type="button"
                        @click="chat.restart()"
                    >Restart</button>
                    <button v-if="chat.active" class="rb-btn danger sm" type="button" @click="chat.hangup()">End</button>
                </div>
                <div class="rb-dock-call">
                    <strong>Call</strong>
                    <span class="rb-muted"> {{ call.dockLabel }}</span>
                    <button
                        v-if="call.active && call.minimized"
                        class="rb-btn sm"
                        type="button"
                        @click="call.restore()"
                    >Open</button>
                    <button
                        v-else-if="call.active && route.name !== 'bare-call'"
                        class="rb-btn sm ghost"
                        type="button"
                        @click="call.restore()"
                    >Open</button>
                    <button
                        v-if="call.active && route.name === 'bare-call' && !call.minimized"
                        class="rb-btn sm ghost"
                        type="button"
                        @click="call.minimize()"
                    >Minimize</button>
                    <button
                        v-if="call.active && call.joined && call.talking"
                        class="rb-btn sm ghost"
                        type="button"
                        @click="call.mute()"
                    >Mute</button>
                    <button
                        v-else-if="call.active && (call.joined || call.ticket)"
                        class="rb-btn sm"
                        type="button"
                        @click="call.talk()"
                    >Talk</button>
                    <button v-if="call.active" class="rb-btn danger sm" type="button" @click="call.hangup()">End</button>
                </div>
                <div v-if="display.hasLive && display.open" class="rb-dock-call">
                    <strong>Display</strong>
                    <span class="rb-muted"> {{ display.label }}</span>
                    <RouterLink class="rb-btn sm" :to="`/displays/${display.current.id}`">Open</RouterLink>
                    <button class="rb-btn sm ghost" type="button" @click="display.dismiss()">Hide</button>
                </div>
            </div>
        </div>
        <div id="rb-voice-host" class="rb-voice-host" aria-hidden="true"></div>
    </div>
    <ApprovalModal v-if="session.isLoggedIn" :mobile="Boolean(mobilePage || isMobileApp())" />
</template>
