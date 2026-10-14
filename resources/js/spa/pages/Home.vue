<script setup>
import { computed, onMounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import { api } from '../api/client';
import { useSessionStore } from '../stores/session';
import { relativeTime } from '../format';
import LoadingState from '../components/LoadingState.vue';

const session = useSessionStore();
const loading = ref(true);
const error = ref('');
const feeds = ref([]);

onMounted(async () => {
    try {
        const data = await api.get('/feeds?home=1');
        feeds.value = Array.isArray(data) ? data : [];
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
});

const greeting = computed(() => session.user?.name ? `Hello, ${session.user.name}.` : 'Hello.');
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Home</h1>
            <p class="rb-muted">{{ greeting }} Your dashboards and the latest notices are below.</p>
        </div>
        <div class="rb-row-actions">
            <RouterLink class="rb-btn" to="/dashboard">Your dashboard</RouterLink>
        </div>
    </div>

    <div class="rb-home-links">
        <RouterLink class="rb-home-link" to="/how-it-works">
            <strong>How it works</strong>
            <span class="rb-muted">Site overview, business uses, and what to type in chat.</span>
        </RouterLink>
        <RouterLink class="rb-home-link" to="/dashboard">
            <strong>Your dashboard</strong>
            <span class="rb-muted">Scheduled assistants (CronBots), incoming mail (queues), and field devices (Richbots).</span>
        </RouterLink>
        <RouterLink v-if="session.isAdmin" class="rb-home-link" to="/admin/dashboard">
            <strong>Admin dashboard</strong>
            <span class="rb-muted">Totals for the whole site: people, assistants, and what is running.</span>
        </RouterLink>
        <RouterLink class="rb-home-link" to="/displays">
            <strong>Live display</strong>
            <span class="rb-muted">A screen the assistant can draw on. Open a kiosk link on a TV or tablet.</span>
        </RouterLink>
        <RouterLink class="rb-home-link" to="/updates">
            <strong>All updates</strong>
            <span class="rb-muted">Search and sort the full feed.</span>
        </RouterLink>
    </div>

    <p v-if="error" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading updates…" />

    <section v-for="feed in feeds" :key="feed.slug">
        <div class="rb-card-head">
            <h2>{{ feed.name }}</h2>
            <RouterLink :to="'/feeds/' + feed.slug">View all</RouterLink>
        </div>
        <article
            v-for="post in feed.posts || []"
            :key="post.id"
            class="rb-feed-post"
            :class="{ pinned: post.pinned }"
        >
            <div class="rb-feed-meta">
                <span v-if="post.pinned" class="rb-pill warn">Pinned</span>
                <span class="rb-muted">{{ relativeTime(post.published_at || post.created_at) }}</span>
                <span v-if="post.author?.name" class="rb-muted">{{ post.author.name }}</span>
            </div>
            <h3>{{ post.title }}</h3>
            <p v-if="post.body" class="rb-feed-body">{{ post.body }}</p>
        </article>
        <p v-if="!(feed.posts || []).length" class="rb-empty">Nothing on this feed yet.</p>
    </section>
    <p v-if="!loading && !feeds.length && !error" class="rb-empty">No update feeds are showing on home.</p>
</template>
