<script setup>
import { onMounted, reactive, ref, watch } from 'vue';
import { api } from '../api/client';
import { useEasyModeStore } from '../stores/easyMode';

const GALLERY_KEY = 'rb_image_gallery';
const easy = useEasyModeStore();
const error = ref('');
const images = ref([]);
const gallery = ref([]);
const form = reactive({
    prompt: '',
    model: 'gpt-image-1',
    n: 1,
    size: '1024x1024',
    quality: 'auto',
});
const loading = ref(false);
const sizeOptions = ['1024x1024', '1536x1024', '1024x1536'];
const qualityOptions = ['auto', 'high', 'medium', 'low'];

function imageSrc(img) {
    return img.url || (img.b64_json ? 'data:image/png;base64,' + img.b64_json : '');
}

function loadGallery() {
    try {
        gallery.value = JSON.parse(sessionStorage.getItem(GALLERY_KEY) || '[]');
    } catch {
        gallery.value = [];
    }
}

function saveGallery() {
    sessionStorage.setItem(GALLERY_KEY, JSON.stringify(gallery.value.slice(0, 24)));
}

onMounted(loadGallery);
watch(() => easy.revision, loadGallery);

async function generate() {
    error.value = '';
    if (!form.prompt.trim()) {
        error.value = 'Enter a prompt before generating.';
        return;
    }
    loading.value = true;
    try {
        const data = await api.post('/openai/images/generate', {
            prompt: form.prompt,
            model: form.model,
            n: form.n,
            size: form.size,
            quality: form.quality,
        });
        const payload = data.data || data;
        images.value = payload.data || payload.images || [];
        if (!images.value.length && payload.url) {
            images.value = [{ url: payload.url }];
        }
        const made = images.value.map((img) => ({
            src: imageSrc(img),
            prompt: form.prompt,
            at: new Date().toISOString(),
        })).filter((row) => row.src);
        gallery.value = [...made, ...gallery.value].slice(0, 24);
        saveGallery();
    } catch (e) {
        error.value = e.message;
    } finally {
        loading.value = false;
    }
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Image Generator</h1>
            <p class="rb-muted">Describe a picture, or ask Easy mode. Results stay in this browser session.</p>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <div class="rb-card">
        <form @submit.prevent="generate">
            <label class="rb-req">Prompt</label>
            <textarea v-model="form.prompt" class="rb-textarea" rows="3" required placeholder="Describe the image…"></textarea>
            <label>Model</label>
            <select v-model="form.model" class="rb-select">
                <option value="gpt-image-1">gpt-image-1</option>
                <option value="gpt-image-1.5">gpt-image-1.5</option>
            </select>
            <label>Size</label>
            <select v-model="form.size" class="rb-select">
                <option v-for="size in sizeOptions" :key="size" :value="size">{{ size }}</option>
            </select>
            <label>Quality</label>
            <select v-model="form.quality" class="rb-select">
                <option v-for="quality in qualityOptions" :key="quality" :value="quality">{{ quality }}</option>
            </select>
            <button class="rb-btn" type="submit" :disabled="loading || !form.prompt.trim()">{{ loading ? 'Generating…' : 'Generate' }}</button>
        </form>
    </div>
    <div v-if="images.length" class="rb-card">
        <h2>Just generated</h2>
        <img
            v-for="(img, i) in images"
            :key="i"
            class="rb-preview"
            :src="imageSrc(img)"
        >
    </div>
    <div v-if="gallery.length" class="rb-card">
        <h2>This session</h2>
        <div class="rb-gallery">
            <figure v-for="(img, i) in gallery" :key="i">
                <img class="rb-preview" :src="img.src" :alt="img.prompt">
                <figcaption class="rb-muted rb-clip">{{ img.prompt }}</figcaption>
            </figure>
        </div>
    </div>
</template>
