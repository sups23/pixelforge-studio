<script setup lang="ts">
import { Head, Link, useForm, usePoll } from '@inertiajs/vue3';
import { Clock3, Plus, Printer, X } from '@lucide/vue';
import PrintTicket, { type Ticket } from '@/components/PrintTicket.vue';
import { usePreferredReducedMotion } from '@vueuse/core';
import {
    type VNode,
    computed,
    onMounted,
    onBeforeUnmount,
    ref,
    watch,
} from 'vue';
import { logout } from '@/routes';
import { edit } from '@/routes/profile';
import { quote, store } from '@/routes/generations';

const props = defineProps<{
    configured: boolean;
    submissionId: string;
    history: {
        data: Ticket[];
        next_page_url: string | null;
        prev_page_url: string | null;
    };
}>();

const form = useForm({
    request_id: props.submissionId,
    prompt: '',
    size: '1024x1024',
    quality: 'medium',
    reference_images: [] as string[],
});

const featuredRequest = ref<string | null>(null);
const featured = computed(() =>
    props.history.data.find(
        (item) => item.request_id === featuredRequest.value,
    ),
);
const previousPrints = computed(() =>
    props.history.data.filter((item) => item !== featured.value),
);

const estimate = ref<string | null>(null);
const quoteMessage = ref('');
const quoting = ref(false);
const retryQuote = ref(0);
const pending = computed(() =>
    props.history.data.some(
        ({ status }) => status === 'queued' || status === 'processing',
    ),
);
const historyPoll = usePoll(
    5000,
    { only: ['history'], preserveErrors: true },
    { autoStart: false, background: 'pause' },
);

onMounted(() =>
    watch(
        pending,
        (active) => {
            if (active) historyPoll.start();
            else historyPoll.stop();
        },
        { immediate: true },
    ),
);

const usd = new Intl.NumberFormat('en-US', {
    style: 'currency',
    currency: 'USD',
    minimumFractionDigits: 2,
    maximumFractionDigits: 6,
});
function money(amount: string) {
    const value = Number(amount);
    return value > 0 && value < 0.000001 ? '< $0.000001' : usd.format(value);
}
const payload = computed(() => ({
    prompt: form.prompt.trim(),
    size: form.size,
    quality: form.quality,
    reference_images: form.reference_images
        .map((url) => url.trim())
        .filter(Boolean),
}));

watch([payload, retryQuote], ([input], _, onCleanup) => {
    estimate.value = null;
    quoteMessage.value = '';
    quoting.value = false;

    if (!input.prompt || Array.from(input.prompt).length > 4000) return;

    quoting.value = true;
    const controller = new AbortController();
    const timeout = setTimeout(async () => {
        try {
            const token = document.cookie
                .split('; ')
                .find((entry) => entry.startsWith('XSRF-TOKEN='))
                ?.slice('XSRF-TOKEN='.length);
            const response = await fetch(quote.url(), {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': decodeURIComponent(token ?? ''),
                },
                body: JSON.stringify(input),
                signal: controller.signal,
            });
            const data = await response.json();
            if (controller.signal.aborted) return;
            if (response.ok) estimate.value = data.estimate;
            else
                quoteMessage.value =
                    response.status === 422
                        ? data.message
                        : 'Could not refresh the estimate. Try again.';
        } catch {
            if (!controller.signal.aborted)
                quoteMessage.value =
                    'Could not refresh the estimate. Try again.';
        } finally {
            if (!controller.signal.aborted) quoting.value = false;
        }
    }, 350);

    onCleanup(() => {
        clearTimeout(timeout);
        controller.abort();
    });
});

const composer = ref<HTMLElement>();
const reducedMotion = usePreferredReducedMotion();
const sheetInFlight = ref(false);
const showSheet = computed(() => sheetInFlight.value || form.processing);
let origin: DOMRect | undefined;
let flight: Animation | undefined;

function liftSheet(vnode: VNode) {
    const element = vnode.el;
    if (!(element instanceof Element)) return;
    if (!origin || !sheetInFlight.value) return;
    const landing = element.getBoundingClientRect();
    const dx = origin.left - landing.left;
    const dy = origin.top - landing.top;
    const start = `translate(${dx}px, ${dy}px) scale(${origin.width / landing.width}, ${origin.height / landing.height})`;
    flight = element.animate(
        [
            { transform: start, opacity: 0.15, offset: 0 },
            {
                transform: start + ' translateY(-9px) rotate(-1deg)',
                opacity: 1,
                boxShadow: '0 12px 22px #48382030',
                offset: 0.22,
            },
            { transform: 'translate(0,-4px) rotate(.4deg)', offset: 0.84 },
            { transform: 'none', boxShadow: '0 2px 3px #48382018' },
        ],
        { duration: 600, easing: 'cubic-bezier(.25,.55,.35,1)' },
    );
    flight.onfinish = () => {
        sheetInFlight.value = false;
        flight = undefined;
    };
}

function cancelFlight() {
    flight?.cancel();
    flight = undefined;
    sheetInFlight.value = false;
}
onBeforeUnmount(cancelFlight);
watch(reducedMotion, (value) => {
    if (value === 'reduce') cancelFlight();
});

function submit() {
    if (estimate.value === null || !props.configured || showSheet.value) return;

    origin = composer.value?.getBoundingClientRect();
    sheetInFlight.value = Boolean(origin) && reducedMotion.value !== 'reduce';
    let accepted = false;
    form.transform(() => ({
        request_id: form.request_id,
        ...payload.value,
    })).post(store.url(), {
        preserveScroll: true,
        onFinish: () => {
            if (!accepted) cancelFlight();
        },
        onSuccess: () => {
            accepted = true;
            featuredRequest.value = form.request_id;
            form.request_id = props.submissionId;
            form.prompt = '';
            form.reference_images = [];
        },
    });
}
</script>

<template>
    <Head title="Image studio" />
    <div class="studio min-h-screen bg-[#f4efe3] text-[#28231e]">
        <header class="border-b border-black/10">
            <div
                class="mx-auto flex max-w-7xl items-center justify-between gap-3 px-5 py-4 sm:px-9"
            >
                <Link
                    href="/dashboard"
                    class="flex items-center gap-3 font-semibold tracking-tight"
                >
                    <span
                        class="grid size-9 place-items-center rounded-xl bg-[#b13e24] text-[#fff9ee]"
                    >
                        <Printer class="size-[18px]" aria-hidden="true" />
                    </span>
                    <span>Prompt Studio</span>
                </Link>
                <nav
                    aria-label="Account"
                    class="flex items-center gap-4 text-sm sm:gap-6"
                >
                    <Link :href="edit()" class="text-[#645849] hover:text-black"
                        >Settings</Link
                    >
                    <Link
                        :href="logout()"
                        as="button"
                        class="rounded-lg border border-black/15 px-3 py-1.5 hover:bg-black/10"
                        >Sign out</Link
                    >
                </nav>
            </div>
        </header>

        <main class="mx-auto max-w-7xl px-5 pt-11 pb-20 sm:px-9 sm:pt-16">
            <h1
                class="studio-title text-center text-4xl leading-tight font-semibold tracking-[-0.05em] sm:text-5xl"
            >
                Print studio
            </h1>
            <p class="mt-3 text-center text-base text-[#645849]">
                Turn a prompt into a print. Every finished print includes an
                itemized receipt.
            </p>

            <div class="stage mt-9" :class="{ paired: featured || showSheet }">
                <section
                    ref="composer"
                    aria-labelledby="create-title"
                    class="composer rounded-sm border border-black/10 bg-[#fffdf6] p-5 sm:p-6"
                >
                    <h2
                        id="create-title"
                        class="section-title text-xl font-semibold tracking-tight"
                    >
                        New print
                    </h2>
                    <p
                        v-if="!configured"
                        class="mt-4 rounded-lg border border-[#b13e24]/25 bg-[#b13e24]/10 px-3 py-2 text-sm text-[#903119]"
                    >
                        Add a Pixelforge API key in the server environment to
                        generate images.
                    </p>

                    <form class="mt-5 space-y-5" @submit.prevent="submit">
                        <div>
                            <div class="mb-2 flex justify-between gap-2">
                                <label for="prompt" class="text-sm font-medium"
                                    >Prompt</label
                                >
                                <span
                                    class="text-xs text-[#675d50] tabular-nums"
                                    >{{ Array.from(form.prompt).length }} /
                                    4,000</span
                                >
                            </div>
                            <textarea
                                id="prompt"
                                v-model="form.prompt"
                                rows="5"
                                required
                                class="studio-field resize-y"
                                placeholder="A quiet greenhouse at dusk, with warm lights and a film-grain finish…"
                            />
                        </div>

                        <div class="grid grid-cols-2 gap-3">
                            <div>
                                <label
                                    for="size"
                                    class="mb-2 block text-sm font-medium"
                                    >Size</label
                                >
                                <select
                                    id="size"
                                    v-model="form.size"
                                    class="studio-field"
                                >
                                    <option value="1024x1024">
                                        Square · 1024 × 1024
                                    </option>
                                    <option value="1536x1024">
                                        Landscape · 1536 × 1024
                                    </option>
                                    <option value="1024x1536">
                                        Portrait · 1024 × 1536
                                    </option>
                                </select>
                            </div>
                            <div>
                                <label
                                    for="quality"
                                    class="mb-2 block text-sm font-medium"
                                    >Quality</label
                                >
                                <select
                                    id="quality"
                                    v-model="form.quality"
                                    class="studio-field"
                                >
                                    <option value="low">Low</option>
                                    <option value="medium">Medium</option>
                                    <option value="high">High</option>
                                </select>
                            </div>
                        </div>

                        <fieldset>
                            <legend class="text-sm font-medium">
                                Reference images
                                <span class="ml-1 text-[#675d50]"
                                    >(optional)</span
                                >
                            </legend>
                            <p class="mt-1 text-xs text-[#675d50]">
                                Up to four HTTP(S) image links.
                            </p>
                            <div
                                v-for="(_, index) in form.reference_images"
                                :key="index"
                                class="mt-2 flex items-center gap-2"
                            >
                                <input
                                    v-model="form.reference_images[index]"
                                    type="url"
                                    class="studio-field"
                                    :aria-label="'Reference URL ' + (index + 1)"
                                    autocomplete="off"
                                    placeholder="https://example.com/image.png"
                                />
                                <button
                                    type="button"
                                    class="rounded-lg p-2 text-[#645849] hover:bg-black/10"
                                    :aria-label="
                                        'Remove reference URL ' + (index + 1)
                                    "
                                    @click="
                                        form.reference_images.splice(index, 1)
                                    "
                                >
                                    <X class="size-4" aria-hidden="true" />
                                </button>
                            </div>
                            <button
                                v-if="form.reference_images.length < 4"
                                type="button"
                                class="mt-3 inline-flex items-center gap-2 rounded-lg border border-black/15 px-3 py-2 text-xs font-medium hover:bg-black/10"
                                @click="form.reference_images.push('')"
                            >
                                <Plus class="size-3.5" aria-hidden="true" /> Add
                                reference URL
                            </button>
                        </fieldset>

                        <div
                            class="flex items-start justify-between gap-2 border-t border-black/10 pt-4"
                        >
                            <div>
                                <p class="text-sm font-medium">
                                    Estimated charge
                                </p>
                                <p class="mt-1 text-xs text-[#675d50]">
                                    USD · Includes 25% markup
                                </p>
                            </div>
                            <strong
                                aria-live="polite"
                                :title="estimate ? '$' + estimate : undefined"
                                class="text-right text-base tabular-nums"
                            >
                                <span
                                    :key="estimate ?? 'pending'"
                                    class="quote-value inline-block"
                                >
                                    {{
                                        estimate === null
                                            ? quoting
                                                ? 'Calculating…'
                                                : '—'
                                            : money(estimate)
                                    }}
                                </span></strong
                            >
                        </div>
                        <p
                            v-if="Array.from(form.prompt).length > 4000"
                            role="alert"
                            class="text-sm text-[#9a3020]"
                        >
                            Use 4,000 characters or fewer.
                        </p>
                        <div
                            v-if="quoteMessage"
                            role="status"
                            class="text-sm text-[#9a3020]"
                        >
                            {{ quoteMessage }}
                            <button
                                type="button"
                                class="ml-1 underline"
                                @click="retryQuote++"
                            >
                                Refresh estimate
                            </button>
                        </div>
                        <ul
                            v-if="form.hasErrors"
                            role="alert"
                            class="space-y-1 text-sm text-[#9a3020]"
                        >
                            <li
                                v-for="(error, field) in form.errors"
                                :key="field"
                            >
                                {{ error }}
                            </li>
                        </ul>

                        <button
                            type="submit"
                            :disabled="
                                !configured || estimate === null || showSheet
                            "
                            class="flex w-full items-center justify-center gap-2 rounded-xl bg-[#b13e24] px-4 py-3 text-sm font-bold text-[#fff9ee] transition-colors hover:bg-[#903119] disabled:cursor-not-allowed disabled:bg-[#d9d1c1] disabled:text-[#675e50]"
                        >
                            <Printer class="size-4" aria-hidden="true" />
                            {{ showSheet ? 'Submitting…' : 'Generate image' }}
                        </button>
                    </form>
                </section>

                <div
                    v-if="showSheet || featured"
                    class="landing"
                    :style="
                        showSheet && origin
                            ? { '--sheet-height': origin.height + 'px' }
                            : undefined
                    "
                >
                    <div
                        v-if="showSheet"
                        class="blank-sheet"
                        aria-hidden="true"
                        @vue:mounted="liftSheet"
                    ></div>
                    <PrintTicket
                        v-if="featured && !showSheet"
                        :key="featured.id"
                        :item="featured"
                        class="featured"
                    />
                </div>
            </div>
            <section
                v-if="
                    previousPrints.length ||
                    history.prev_page_url ||
                    history.next_page_url
                "
                class="mx-auto mt-12 max-w-5xl"
                aria-labelledby="history-title"
            >
                <div
                    class="mb-4 flex flex-wrap items-center justify-between gap-2"
                >
                    <h2
                        id="history-title"
                        class="section-title text-xl font-semibold tracking-tight"
                    >
                        Your prints
                    </h2>
                    <div
                        v-if="pending"
                        class="inline-flex items-center gap-2 text-xs text-[#8a4027]"
                    >
                        <Clock3 class="size-3.5" aria-hidden="true" />
                        Updating automatically
                    </div>
                </div>

                <div class="grid auto-rows-fr gap-4 md:grid-cols-2">
                    <PrintTicket
                        v-for="item in previousPrints"
                        :key="item.id"
                        :item="item"
                    />
                </div>
                <nav
                    v-if="history.next_page_url || history.prev_page_url"
                    aria-label="History pages"
                    class="mt-4 flex gap-4 text-sm font-medium text-[#b13e24]"
                >
                    <Link
                        v-if="history.prev_page_url"
                        :href="history.prev_page_url"
                        class="underline"
                        >Newer</Link
                    >
                    <Link
                        v-if="history.next_page_url"
                        :href="history.next_page_url"
                        class="underline"
                        >Older</Link
                    >
                </nav>
            </section>
        </main>
    </div>
</template>

<style scoped>
.landing {
    position: relative;
    display: grid;
    min-width: 0;
}
.blank-sheet {
    position: absolute;
    inset: 0;
    z-index: 2;
    pointer-events: none;
    background: #fffdf6;
    border: 1px solid #c5bca9;
    border-radius: 0.125rem;
    transform-origin: top left;
}
@media (max-width: 51.999rem) {
    .landing:has(.blank-sheet) {
        min-height: var(--sheet-height, 24rem);
    }
}
.stage {
    display: grid;
    gap: 1.5rem;
    max-width: 28rem;
    margin-inline: auto;
    align-items: start;
}
@media (min-width: 52rem) {
    .stage {
        max-width: 57.5rem;
        align-items: stretch;
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
    .composer {
        transform: translateX(calc(50% + 0.75rem));
    }
    .paired .composer {
        transform: translateX(0);
    }
}
@media (prefers-reduced-motion: no-preference) {
    .composer {
        transition: transform 0.42s cubic-bezier(0.2, 0.8, 0.2, 1);
    }
    /* Keep the landed paper opaque and bring the ink up from transparent. */
    .featured > :deep(*) {
        animation: print-ink-in 480ms linear both;
    }
    @keyframes print-ink-in {
        from {
            opacity: 0;
        }
        to {
            opacity: 1;
        }
    }
}
.studio {
    color-scheme: light;
}
.studio-title,
.section-title {
    font-family: Georgia, serif;
}
.studio-title {
    font-style: italic;
}
@media (prefers-reduced-motion: no-preference) {
    .studio-field {
        transition:
            box-shadow 0.2s,
            background 0.2s;
    }
    .studio-field:focus {
        box-shadow: 3px 3px 0 #e2c8ab;
    }
    .quote-value {
        animation: ink 0.28s ease-out;
    }
    @keyframes ink {
        from {
            opacity: 0.4;
            transform: translateY(3px);
        }
    }
}
.studio-field {
    width: 100%;
    border: 1px solid #a69b87;
    border-radius: 0.625rem;
    padding: 0.65rem 0.75rem;
    background: #fffcf4;
    color: #28231e;
    font-size: 0.875rem;
}
.studio-field::placeholder {
    color: #786c5a;
}
.studio :is(a, button, input, select, textarea):focus-visible {
    outline: 2px solid #b44529;
    outline-offset: 2px;
}
</style>
