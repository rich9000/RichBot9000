<script setup>
import { nextTick, onMounted, onUnmounted, ref } from 'vue';
import { RouterLink } from 'vue-router';
import { api } from '../api/client';
import { formatTokens, formatUsdCents } from '../format';
import LoadingState from '../components/LoadingState.vue';
import UsageBreakdown from '../components/UsageBreakdown.vue';
import TokenBudgetCard from '../components/TokenBudgetCard.vue';
import FormModal from '../components/FormModal.vue';
import { useChatStore } from '../stores/chat';
import { usePageLoad } from '../usePageLoad';

const chat = useChatStore();
const { loading, withLoad } = usePageLoad();
const error = ref('');
const usage = ref(null);
const stored = ref(null);
const conversations = ref([]);
const budget = ref(null);
const ledger = ref([]);
const packs = ref([]);
const purchasesEnabled = ref(false);
const stripeKey = ref('');
const buying = ref(null);
const payError = ref('');
const paying = ref(false);
const cardHost = ref(null);

let stripe = null;
let card = null;
let clientSecret = '';
let paymentIntentId = '';

async function load() {
    const [data, packData] = await Promise.all([
        api.get('/usage'),
        api.get('/token-packs').catch(() => ({ packs: [], purchases_enabled: false })),
    ]);
    usage.value = data.usage || null;
    stored.value = data.conversation_tokens || null;
    conversations.value = data.conversations || [];
    budget.value = data.budget || null;
    ledger.value = data.ledger || [];
    packs.value = packData.packs || [];
    purchasesEnabled.value = Boolean(packData.purchases_enabled);
    stripeKey.value = packData.stripe_key || '';
}

onMounted(async () => {
    try {
        await withLoad(load);
    } catch (e) {
        error.value = e.data?.message || e.message;
    }
});

onUnmounted(() => {
    teardownCard();
});

function openConversation(row) {
    chat.openConversation(row.id, row.title, row.type);
}

function loadStripeJs() {
    if (window.Stripe) {
        return Promise.resolve(window.Stripe);
    }
    return new Promise((resolve, reject) => {
        const existing = document.querySelector('script[data-rb-stripe]');
        if (existing) {
            existing.addEventListener('load', () => resolve(window.Stripe));
            existing.addEventListener('error', reject);
            return;
        }
        const script = document.createElement('script');
        script.src = 'https://js.stripe.com/v3/';
        script.dataset.rbStripe = '1';
        script.onload = () => resolve(window.Stripe);
        script.onerror = reject;
        document.head.appendChild(script);
    });
}

function teardownCard() {
    if (card) {
        try { card.unmount(); } catch (e) { /* ignore */ }
        card = null;
    }
    stripe = null;
    clientSecret = '';
    paymentIntentId = '';
}

async function startBuy(pack) {
    payError.value = '';
    if (!purchasesEnabled.value || !stripeKey.value) {
        payError.value = 'Purchases unavailable.';
        return;
    }
    buying.value = pack;
    paying.value = true;
    try {
        const intent = await api.post('/token-purchases', { pack_id: pack.id });
        clientSecret = intent.client_secret;
        paymentIntentId = intent.payment_intent_id;
        const StripeCtor = await loadStripeJs();
        stripe = StripeCtor(stripeKey.value);
        const elements = stripe.elements();
        await nextTick();
        card = elements.create('card');
        card.mount(cardHost.value);
    } catch (e) {
        payError.value = e.data?.message || e.message;
        buying.value = null;
    } finally {
        paying.value = false;
    }
}

async function confirmBuy() {
    if (!stripe || !card || !clientSecret) {
        return;
    }
    paying.value = true;
    payError.value = '';
    try {
        const result = await stripe.confirmCardPayment(clientSecret, {
            payment_method: { card },
        });
        if (result.error) {
            payError.value = result.error.message || 'Payment failed.';
            return;
        }
        const credited = await api.post('/token-purchases/confirm', {
            payment_intent_id: paymentIntentId,
        });
        budget.value = credited.budget || budget.value;
        ledger.value = credited.ledger || ledger.value;
        buying.value = null;
        teardownCard();
    } catch (e) {
        payError.value = e.data?.message || e.message;
    } finally {
        paying.value = false;
    }
}

function closeBuy() {
    buying.value = null;
    payError.value = '';
    teardownCard();
}
</script>

<template>
    <div class="rb-header">
        <div>
            <h1>Usage</h1>
            <p class="rb-muted">Your token budget, billed usage, and pack purchases. AI pauses when remaining hits zero.</p>
        </div>
        <div class="rb-row-actions">
            <RouterLink class="rb-btn ghost" to="/conversations">Conversations</RouterLink>
            <RouterLink class="rb-btn ghost" to="/profile">Profile</RouterLink>
        </div>
    </div>
    <p v-if="error" class="rb-error">{{ error }}</p>
    <LoadingState v-if="loading" label="Loading usage…" />
    <template v-else>
        <section class="rb-card">
            <div class="rb-card-head"><h2>Token budget</h2></div>
            <TokenBudgetCard :budget="budget" :ledger="ledger" :show-usage-link="false" />
        </section>

        <section class="rb-card" style="margin-top:1rem">
            <div class="rb-card-head"><h2>Buy tokens</h2></div>
            <p v-if="!purchasesEnabled" class="rb-muted">Purchases unavailable.</p>
            <div v-else class="rb-stats">
                <div v-for="pack in packs" :key="pack.id" class="rb-stat">
                    <span class="rb-muted">{{ pack.name }}</span>
                    <strong>{{ formatTokens(pack.tokens) }}</strong>
                    <span class="rb-muted">{{ formatUsdCents(pack.price_cents) }}</span>
                    <button class="rb-btn sm" type="button" style="margin-top:0.6rem" @click="startBuy(pack)">Buy</button>
                </div>
            </div>
        </section>

        <UsageBreakdown
            :usage="usage"
            :stored="stored"
            :conversations="conversations"
            @open-conversation="openConversation"
        />
    </template>

    <FormModal v-if="buying" :title="`Buy ${buying.name}`" @close="closeBuy">
        <p class="rb-muted">{{ formatTokens(buying.tokens) }} tokens for {{ formatUsdCents(buying.price_cents) }}. Test cards work in test mode.</p>
        <p v-if="payError" class="rb-error">{{ payError }}</p>
        <div ref="cardHost" class="rb-input" style="min-height:2.5rem;padding:0.7rem"></div>
        <button class="rb-btn" type="button" :disabled="paying" style="margin-top:0.85rem" @click="confirmBuy">
            {{ paying ? 'Processing…' : `Pay ${formatUsdCents(buying.price_cents)}` }}
        </button>
    </FormModal>
</template>
