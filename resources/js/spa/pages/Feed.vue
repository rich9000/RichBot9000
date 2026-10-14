<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { RouterLink, useRoute } from 'vue-router';
import { api } from '../api/client';
import { useSessionStore } from '../stores/session';
import { relativeTime } from '../format';
import FormModal from '../components/FormModal.vue';
import LoadingState from '../components/LoadingState.vue';
import { usePageLoad } from '../usePageLoad';

const session = useSessionStore();
const route = useRoute();
const { loading, withLoad } = usePageLoad();
const feed = ref(null);
const posts = ref([]);
const error = ref('');
const q = ref('');
const sort = ref('pinned');
const showForm = ref(false);
const saving = ref(false);
const editing = ref(null);
const form = reactive({ title: '', body: '', pinned: false });
const limitSaving = ref(false);

const slug = computed(() => String(route.params.slug || 'updates'));
const canPost = computed(() => feed.value?.can_post || session.isAdmin);
const shown = computed(() => {
    const needle = q.value.trim().toLowerCase();
    let rows = posts.value.slice();
    if (needle) {
        rows = rows.filter((row) => (
            String(row.title || '').toLowerCase().includes(needle)
            || String(row.body || '').toLowerCase().includes(needle)
            || String(row.author?.name || '').toLowerCase().includes(needle)
        ));
    }
    const copy = rows.slice();
    if (sort.value === 'oldest') {
        copy.sort((a, b) => String(a.published_at || '').localeCompare(String(b.published_at || '')));
    } else if (sort.value === 'title') {
        copy.sort((a, b) => String(a.title || '').localeCompare(String(b.title || '')));
    } else if (sort.value === 'newest') {
        copy.sort((a, b) => String(b.published_at || '').localeCompare(String(a.published_at || '')));
    } else {
        copy.sort((a, b) => Number(b.pinned) - Number(a.pinned) || String(b.published_at || '').localeCompare(String(a.published_at || '')));
    }
    return copy;
});

async function load() {
    const data = await api.get(`/feeds/${slug.value}/posts?sort=${encodeURIComponent(sort.value)}${q.value.trim() ? '&q=' + encodeURIComponent(q.value.trim()) : ''}`);
    feed.value = data.feed || null;
    posts.value = Array.isArray(data.posts) ? data.posts : [];
}

onMounted(async () => {
    try {
        await withLoad(load);
    } catch (e) {
        error.value = e.message;
    }
});

watch(() => route.params.slug, async () => {
    error.value = '';
    try {
        await withLoad(load);
    } catch (e) {
        error.value = e.message;
    }
});

function openCreate() {
    editing.value = null;
    form.title = '';
    form.body = '';
    form.pinned = false;
    showForm.value = true;
    error.value = '';
}

function openEdit(row) {
    editing.value = row;
    form.title = row.title || '';
    form.body = row.body || '';
    form.pinned = Boolean(row.pinned);
    showForm.value = true;
    error.value = '';
}

async function savePost() {
    error.value = '';
    saving.value = true;
    try {
        if (editing.value) {
            const updated = await api.put(`/feeds/${slug.value}/posts/${editing.value.id}`, { ...form });
            posts.value = posts.value.map((row) => (row.id === updated.id ? updated : row));
        } else {
            const created = await api.post(`/feeds/${slug.value}/posts`, { ...form });
            posts.value = [created, ...posts.value];
        }
        showForm.value = false;
    } catch (e) {
        error.value = e.data?.errors ? Object.values(e.data.errors).flat().join(' ') : (e.data?.message || e.message);
    } finally {
        saving.value = false;
    }
}

async function togglePin(row) {
    error.value = '';
    try {
        const updated = await api.put(`/feeds/${slug.value}/posts/${row.id}`, { pinned: !row.pinned });
        posts.value = posts.value.map((item) => (item.id === updated.id ? updated : item));
    } catch (e) {
        error.value = e.message;
    }
}

async function remove(row) {
    if (!confirm('Delete this post?')) {
        return;
    }
    error.value = '';
    try {
        await api.del(`/feeds/${slug.value}/posts/${row.id}`);
        posts.value = posts.value.filter((item) => item.id !== row.id);
    } catch (e) {
        error.value = e.message;
    }
}

async function saveLimit() {
    if (!feed.value) {
        return;
    }
    error.value = '';
    limitSaving.value = true;
    try {
        feed.value = await api.put(`/feeds/${slug.value}`, {
            landing_limit: Number(feed.value.landing_limit) || 5,
            show_on_home: Boolean(feed.value.show_on_home),
        });
    } catch (e) {
        error.value = e.message;
    } finally {
        limitSaving.value = false;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <RouterLink class="rb-back" to="/">Home</RouterLink>
            <h1>{{ feed?.name || 'Updates' }}</h1>
            <p class="rb-muted">{{ feed?.description || 'Searchable, sortable notices. Pinned posts stay on top.' }}</p>
        </div>
        <div class="rb-row-actions">
            <button v-if="canPost" class="rb-btn" type="button" @click="openCreate">New post</button>
        </div>
    </div>

    <p v-if="error" class="rb-error">{{ error }}</p>

    <div class="rb-field-row" style="margin-bottom:0.75rem">
        <input v-model="q" class="rb-search" style="margin:0" placeholder="Search posts…">
        <select v-model="sort" class="rb-select">
            <option value="pinned">Pinned first</option>
            <option value="newest">Newest</option>
            <option value="oldest">Oldest</option>
            <option value="title">Title</option>
        </select>
        <template v-if="canPost && feed">
            <label class="rb-switch" style="padding:0;white-space:nowrap">
                <input :checked="feed.show_on_home" type="checkbox" @change="feed.show_on_home = $event.target.checked; saveLimit()">
                On home
            </label>
            <label class="rb-muted" style="white-space:nowrap">Show</label>
            <input
                v-model.number="feed.landing_limit"
                class="rb-input"
                type="number"
                min="1"
                max="50"
                style="max-width:5rem"
                @change="saveLimit"
            >
            <button class="rb-btn sm ghost" type="button" :disabled="limitSaving" @click="saveLimit">
                {{ limitSaving ? 'Saving…' : 'Save' }}
            </button>
        </template>
    </div>

    <LoadingState v-if="loading" label="Loading feed…" />
    <template v-else>
        <article
            v-for="row in shown"
            :key="row.id"
            class="rb-feed-post"
            :class="{ pinned: row.pinned }"
        >
            <div class="rb-feed-meta">
                <span v-if="row.pinned" class="rb-pill warn">Pinned</span>
                <span class="rb-muted">{{ relativeTime(row.published_at || row.created_at) }}</span>
                <span v-if="row.author?.name" class="rb-muted">{{ row.author.name }}</span>
                <div v-if="canPost" class="rb-row-actions" style="margin-left:auto">
                    <button class="rb-btn sm ghost" type="button" @click="togglePin(row)">{{ row.pinned ? 'Unpin' : 'Pin' }}</button>
                    <button class="rb-btn sm ghost" type="button" @click="openEdit(row)">Edit</button>
                    <button class="rb-btn sm danger" type="button" @click="remove(row)">Delete</button>
                </div>
            </div>
            <h3>{{ row.title }}</h3>
            <p v-if="row.body" class="rb-feed-body">{{ row.body }}</p>
        </article>
        <p v-if="!shown.length" class="rb-empty">{{ q ? 'No posts match.' : 'No posts yet.' }}</p>
    </template>

    <FormModal v-if="showForm" :title="editing ? 'Edit post' : 'New post'" @close="showForm = false">
        <p v-if="error" class="rb-error">{{ error }}</p>
        <form @submit.prevent="savePost">
            <label>Title</label>
            <input v-model="form.title" class="rb-input" required autofocus>
            <label>Body</label>
            <textarea v-model="form.body" class="rb-textarea" rows="6"></textarea>
            <label class="rb-switch">
                <input v-model="form.pinned" type="checkbox">
                Pin to top
            </label>
            <div class="rb-row-actions">
                <button class="rb-btn" type="submit" :disabled="saving">{{ saving ? 'Saving…' : (editing ? 'Save' : 'Post') }}</button>
                <button class="rb-btn ghost" type="button" @click="showForm = false">Cancel</button>
            </div>
        </form>
    </FormModal>
</template>
