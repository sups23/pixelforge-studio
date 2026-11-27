<script setup lang="ts">
import {
    useDocumentVisibility,
    useNow,
    usePreferredReducedMotion,
    useWindowFocus,
} from '@vueuse/core';
import { computed, ref, watch } from 'vue';

const labels = {
    input_text_tokens: 'Input text',
    input_image_tokens: 'Reference images',
    output_tokens: 'Output',
    reasoning_tokens: 'Reasoning',
};
export type Ticket = {
    id: number;
    request_id: string;
    prompt: string;
    size: string;
    quality: string;
    reference_count: number;
    status: 'queued' | 'processing' | 'failed' | 'succeeded';
    estimated_charge_usd: string;
    final_charge_usd: string | null;
    image_url: string | null;
    image_url_expires_at: string | null;
    message: string | null;
    created_at: string;
    receipt: null | {
        subtotal: string;
        markup: string;
        difference: string;
        lines: {
            category: keyof typeof labels;
            tokens: number;
            rate: string;
            amount: string;
        }[];
    };
};
const props = defineProps<{ item: Ticket }>();
const broken = ref(false);
const celebrationPending = ref(false);
const receiptOpen = ref(false);
const receiptButton = ref<HTMLButtonElement>();
const motion = usePreferredReducedMotion();
let receiptOpening = 0;

function resetReceipt(panel: Element) {
    receiptOpening++;
    panel.scrollTo({ top: 0, behavior: 'instant' });
}

async function revealReceiptTotal(panel: Element) {
    const opening = receiptOpening;
    const reduced = motion.value === 'reduce';
    if (!reduced) {
        // Vue's timeout can finish before the final frame of the browser's slide.
        const slides = panel.getAnimations();
        if (slides.length) {
            await Promise.allSettled(slides.map((slide) => slide.finished));
        }
    }

    if (receiptOpen.value && opening === receiptOpening) {
        panel.scrollTo({
            top: panel.scrollHeight,
            behavior: reduced ? 'instant' : 'smooth',
        });
    }
}

function stopReceiptScroll(panel: Element) {
    receiptOpening++;
    panel.scrollTo({ top: panel.scrollTop, behavior: 'instant' });
}

function closeReceipt() {
    receiptOpen.value = false;
    receiptButton.value?.focus({ preventScroll: true });
}

const visibility = useDocumentVisibility();
const focused = useWindowFocus();
const burst = computed(
    () =>
        celebrationPending.value &&
        visibility.value === 'visible' &&
        focused.value &&
        motion.value !== 'reduce',
);

// Keep the celebration pending until its foreground animation finishes.
watch(
    () => props.item.status,
    (next, previous) => {
        celebrationPending.value =
            next === 'succeeded' &&
            (previous === 'queued' || previous === 'processing') &&
            motion.value !== 'reduce';
    },
);
watch(motion, (preference) => {
    if (preference === 'reduce') celebrationPending.value = false;
});
const now = useNow({ interval: 12000 });
const pressNotes = {
    queued: [
        'The ink is ready. The printer would like a moment.',
        'Your print has taken a number. Very official.',
        'Somewhere, a blank sheet is rehearsing.',
    ],
    processing: [
        'Negotiating with a particularly opinionated pixel.',
        'The ink has requested creative control.',
        'A thousand tiny dots. One very long committee meeting.',
    ],
    failed: [
        'A bold experiment in leaving the paper blank.',
        'The printer has chosen a career in conceptual art.',
        'The paper kept its original design.',
    ],
};
const pressNote = computed(() => {
    const status = props.item.status;
    if (status === 'succeeded') return '';
    const notes = pressNotes[status];
    const beat =
        status === 'failed' ? 0 : Math.floor(now.value.getTime() / 12000);
    return notes[(props.item.id + beat) % notes.length];
});
const expired = computed(
    () =>
        props.item.image_url_expires_at &&
        Date.parse(props.item.image_url_expires_at) <= now.value.getTime(),
);
const date = new Intl.DateTimeFormat(undefined, {
    month: 'short',
    day: 'numeric',
    hour: 'numeric',
    minute: '2-digit',
});
</script>
<template>
    <article class="ticket" :class="item.status">
        <header>
            <span>Print № {{ String(item.id).padStart(4, '0') }}</span
            ><time :datetime="item.created_at">{{
                date.format(new Date(item.created_at))
            }}</time>
        </header>
        <div v-if="item.status !== 'succeeded'" class="press">
            <div class="mechanism" aria-hidden="true">
                <div class="sheet"></div>
                <div class="roller"></div>
            </div>
            <p class="press-note">{{ pressNote }}</p>
        </div>
        <div v-else class="print" :class="{ reveal: burst }">
            <img
                v-if="item.image_url && !expired && !broken"
                :src="item.image_url"
                alt="Generated print"
                referrerpolicy="no-referrer"
                loading="lazy"
                @error="broken = true"
            />
            <p v-else>
                {{
                    expired
                        ? 'Image link expired after 24 hours.'
                        : 'Image could not be loaded.'
                }}
            </p>
            <Teleport to="body">
                <div
                    v-if="burst"
                    class="confetti"
                    aria-hidden="true"
                    @animationend.self="celebrationPending = false"
                >
                    <div
                        v-for="side in ['left', 'right']"
                        :key="side"
                        :class="['cannon', side]"
                    >
                        <i
                            v-for="n in 20"
                            :key="n"
                            :style="{
                                '--x': 8 + ((n * 13) % 38) + 'vw',
                                '--y': -(18 + ((n * 17) % 45)) + 'vh',
                                '--spin': n * 37 + 'deg',
                                '--delay': (n % 5) * 25 + 'ms',
                            }"
                        ></i>
                    </div>
                </div>
            </Teleport>
        </div>
        <div class="ticket-body">
            <section>
                <span class="stamp">{{ item.status }}</span>
                <h3>{{ item.prompt }}</h3>
                <small
                    >{{ item.size }} · {{ item.quality }} quality ·
                    {{ item.reference_count }}
                    {{
                        item.reference_count === 1 ? 'reference' : 'references'
                    }}</small
                >
                <p v-if="item.message">{{ item.message }}</p>
                <dl>
                    <div>
                        <dt>Estimate</dt>
                        <dd>${{ item.estimated_charge_usd }}</dd>
                    </div>
                    <div>
                        <dt>Final charge</dt>
                        <dd>
                            {{
                                item.final_charge_usd === null
                                    ? 'Pending'
                                    : '$' +
                                      (item.final_charge_usd === '0'
                                          ? '0.00'
                                          : item.final_charge_usd)
                            }}
                        </dd>
                    </div>
                </dl>
                <p v-if="item.receipt" class="delta">
                    {{
                        item.receipt.difference === '0'
                            ? 'Matched the estimate'
                            : '$' +
                              item.receipt.difference.replace('-', '') +
                              (item.receipt.difference.startsWith('-')
                                  ? ' below estimate'
                                  : ' above estimate')
                    }}
                </p>
            </section>
            <Transition
                v-if="item.receipt"
                name="receipt-slide"
                :css="motion !== 'reduce'"
                @enter="resetReceipt"
                @after-enter="revealReceiptTotal"
                @before-leave="stopReceiptScroll"
            >
                <div
                    v-show="receiptOpen"
                    :id="'receipt-' + item.id"
                    class="receipt"
                    role="region"
                    :aria-label="'Receipt for print ' + item.id"
                    tabindex="0"
                    @keydown.esc="closeReceipt"
                >
                    <table>
                        <caption>
                            Token charges in USD
                        </caption>
                        <thead>
                            <tr>
                                <th>Usage</th>
                                <th>Tokens</th>
                                <th>$/1M</th>
                                <th>Amount</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="line in item.receipt.lines"
                                :key="line.category"
                            >
                                <th>{{ labels[line.category] }}</th>
                                <td>{{ line.tokens.toLocaleString() }}</td>
                                <td>{{ line.rate }}</td>
                                <td>${{ line.amount }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <dl>
                        <div>
                            <dt>Provider subtotal</dt>
                            <dd>${{ item.receipt.subtotal }}</dd>
                        </div>
                        <div>
                            <dt>Markup (25%)</dt>
                            <dd>${{ item.receipt.markup }}</dd>
                        </div>
                        <div>
                            <dt>Total USD</dt>
                            <dd>${{ item.final_charge_usd }}</dd>
                        </div>
                    </dl>
                </div>
            </Transition>
        </div>
        <button
            v-if="item.receipt"
            ref="receiptButton"
            type="button"
            class="receipt-toggle"
            :aria-expanded="receiptOpen"
            :aria-controls="'receipt-' + item.id"
            @click="receiptOpen = !receiptOpen"
            @keydown.esc="closeReceipt"
        >
            {{ receiptOpen ? 'Close receipt' : 'View receipt' }}
            <span aria-hidden="true">{{ receiptOpen ? '▾' : '▴' }}</span>
        </button>
    </article>
</template>
<style scoped>
.ticket {
    --receipt-bar: 3rem;
    position: relative;
    overflow: hidden;
    min-width: 0;
    display: flex;
    flex-direction: column;
    background: #fffdf5;
    border: 1px solid #c5bca9;
    box-shadow: 2px 3px 0 #ded6c5;
    color: #281f1b;
}
.ticket header,
.ticket dl div {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 0.5rem;
}
.ticket header,
.stamp,
.ticket dd,
.delta,
.receipt {
    font-family: ui-monospace, monospace;
}
.ticket header {
    padding: 0.7rem 1rem;
    font-size: 0.7rem;
    border-bottom: 1px solid #ddd5c4;
}
.ticket section,
.receipt {
    padding: 1rem;
}
.ticket-body {
    position: relative;
    overflow: hidden;
    flex: 1 0 auto;
}
.ticket h3 {
    font:
        600 1.35rem/1.25 Georgia,
        serif;
    margin: 0.6rem 0;
    overflow-wrap: anywhere;
    white-space: pre-wrap;
    max-height: 8.5rem;
    overflow-y: auto;
}
.ticket small,
.ticket p {
    font-size: 0.82rem;
}
.ticket section > p {
    margin-top: 0.6rem;
}
.stamp {
    display: inline-block;
    font-size: 0.66rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.08em;
    border: 1px solid;
    padding: 0.16rem 0.4rem;
    color: #864020;
}
.succeeded .stamp {
    color: #31583a;
}
.failed .stamp {
    color: #9e351f;
}
.ticket dl {
    margin-top: 0.8rem;
    font-size: 0.82rem;
}
.ticket dd {
    overflow-wrap: anywhere;
    text-align: right;
}
.delta {
    color: #665843;
}
.print,
.press {
    position: relative;
    height: 13.5rem;
    flex-shrink: 0;
    overflow: hidden;
    background: #ece6d7;
    display: grid;
    place-items: center;
    padding: 0.75rem;
}
.print img {
    width: 100%;
    height: 12rem;
    object-fit: contain;
}
.print p {
    padding: 2rem;
}
.press {
    align-content: center;
    gap: 1rem;
    background:
        repeating-linear-gradient(
            0deg,
            transparent 0 19px,
            #d7cdbb55 19px 20px
        ),
        #f2ebdc;
}
.mechanism {
    position: relative;
    display: grid;
    place-items: center;
    padding-top: 0.4rem;
}
.press .press-note {
    max-width: 26ch;
    text-align: center;
    font:
        italic 1.05rem/1.3 Georgia,
        serif;
    color: #684c39;
}
.failed .sheet {
    transform: rotate(-11deg);
    background: #fffdf5;
}
.sheet {
    width: 4rem;
    height: 3.3rem;
    background: repeating-linear-gradient(0deg, #e9cbb2 0 3px, #fff7e1 3px 7px);
    border: 4px solid white;
    box-shadow: 1px 2px 3px #84765b55;
    transform-origin: top;
}
.roller {
    position: absolute;
    top: 0;
    width: 5rem;
    height: 0.45rem;
    background: #3c332d;
    border-radius: 1rem;
}
.receipt {
    border-top: 2px dashed #b5a891;
    background: #f9f4e7;
    font-size: 0.72rem;
}
.receipt {
    position: absolute;
    inset: 0;

    overflow: auto;
    overscroll-behavior: contain;
    box-shadow: 0 -5px 12px #3c332d18;
}
.receipt-toggle {
    display: flex;
    align-items: center;
    justify-content: space-between;
    height: var(--receipt-bar);
    flex-shrink: 0;
    position: relative;
    z-index: 1;
    background: #f9f4e7;
    padding: 0 1rem;
    border-top: 1px dashed #b5a891;
    font:
        bold 0.8rem ui-monospace,
        monospace;
    color: #9b3720;
    cursor: pointer;
}
.receipt-toggle:focus-visible,
.receipt:focus-visible {
    outline: 2px solid #9b3720;
    outline-offset: -3px;
}
@media (prefers-reduced-motion: no-preference) {
    .receipt-slide-enter-active,
    .receipt-slide-leave-active {
        transition: transform 0.28s ease-out;
    }
    .receipt-slide-enter-from,
    .receipt-slide-leave-to {
        transform: translateY(100%);
    }
}
.receipt table {
    width: 100%;
    margin-top: 0.7rem;
    text-align: right;
    overflow-wrap: anywhere;
}
.receipt caption {
    text-align: left;
    padding: 0.5rem 0;
}
.receipt th:first-child {
    text-align: left;
}
.receipt th,
.receipt td {
    padding: 0.25rem 0.12rem;
}
.receipt dl div:last-child {
    border-top: 1px solid;
    margin-top: 0.35rem;
    padding-top: 0.35rem;
    font-weight: bold;
}
.confetti {
    display: none;
}
@media (prefers-reduced-motion: no-preference) {
    .queued .sheet {
        animation: waiting 2s ease-in-out infinite;
    }
    .processing .sheet {
        animation: feed 1.6s ease-in-out infinite;
    }
    .reveal img {
        animation: develop 0.8s ease-out;
    }
    .confetti {
        display: block;
        position: fixed;
        inset: 0;
        pointer-events: none;
        overflow: hidden;
        z-index: 100;
        animation: clear 1.65s both;
    }
    .cannon {
        position: absolute;
        bottom: 0;
        left: 0;
    }
    .cannon.right {
        left: auto;
        right: 0;
        transform: scaleX(-1);
    }
    .confetti i {
        position: absolute;
        bottom: 0;
        width: 6px;
        height: 11px;
        background: #bd4328;
        animation: scatter 1.45s var(--delay) both;
    }
    .confetti i:nth-child(even) {
        background: #d5a13a;
    }
    .confetti i:nth-child(3n) {
        background: #443a2e;
    }
}
@keyframes feed {
    0%,
    100% {
        transform: scaleY(0.25);
    }
    70% {
        transform: scaleY(1);
    }
}
@keyframes waiting {
    50% {
        transform: translateY(3px);
    }
}
@keyframes develop {
    from {
        opacity: 0.2;
        transform: translateY(-10px);
    }
}
@keyframes clear {
    80% {
        opacity: 1;
    }
    to {
        opacity: 0;
    }
}
@keyframes scatter {
    0% {
        transform: translate(0, 0) rotate(0);
        opacity: 0;
    }
    5% {
        opacity: 1;
    }
    60% {
        transform: translate(var(--x), var(--y)) rotate(var(--spin));
        opacity: 1;
        animation-timing-function: ease-in;
    }
    100% {
        transform: translate(calc(var(--x)*1.28), calc(var(--y) + 20vh))
            rotate(calc(var(--spin) + 120deg));
        opacity: 0;
    }
}
</style>
