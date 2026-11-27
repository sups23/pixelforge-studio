<script setup lang="ts">
import { Download, X } from '@lucide/vue';
import { nextTick, ref } from 'vue';
import { download } from '@/routes/generations';

const props = defineProps<{ id: number; src: string; prompt: string }>();
defineEmits<{ error: [] }>();
const viewer = ref<HTMLDialogElement>();
const opened = ref(false);
const saving = ref(false);
const message = ref('');

async function open() {
    message.value = '';
    opened.value = true;
    await nextTick();
    viewer.value?.showModal();
}

async function save() {
    saving.value = true;
    message.value = '';
    try {
        const response = await fetch(download.url(props.id));
        if (response.status === 410) {
            message.value = 'This image link has expired.';
            return;
        }
        if (
            !response.ok ||
            response.headers.get('content-type') !== 'image/png'
        ) {
            throw new Error();
        }
        const url = URL.createObjectURL(await response.blob());
        const link = document.createElement('a');
        link.href = url;
        link.download = 'print-' + props.id + '.png';
        link.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    } catch {
        message.value = 'Download failed. Try again.';
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <button
        type="button"
        class="preview"
        :aria-label="'Enlarge print ' + id"
        aria-haspopup="dialog"
        @click="open"
    >
        <img
            :src="src"
            :alt="prompt"
            loading="lazy"
            referrerpolicy="no-referrer"
            @error="$emit('error')"
        />
    </button>
    <Teleport to="body">
        <dialog
            ref="viewer"
            class="viewer"
            :aria-label="'Print ' + id"
            @cancel.prevent="opened = false"
        >
            <Transition name="lightbox" @after-leave="viewer?.close()">
                <div
                    v-if="opened"
                    class="lightbox"
                    @click.self="opened = false"
                >
                    <img
                        :src="src"
                        :alt="prompt"
                        referrerpolicy="no-referrer"
                        @error="$emit('error')"
                    />
                    <div class="controls">
                        <button
                            type="button"
                            aria-label="Download image"
                            title="Download image"
                            :disabled="saving"
                            @click="save"
                        >
                            <Download />
                        </button>
                        <button
                            type="button"
                            aria-label="Close image"
                            title="Close image"
                            autofocus
                            @click="opened = false"
                        >
                            <X />
                        </button>
                    </div>
                    <p v-if="message" role="status">{{ message }}</p>
                </div>
            </Transition>
        </dialog>
    </Teleport>
</template>

<style scoped>
.preview {
    width: 100%;
    cursor: zoom-in;
}
.preview img {
    width: 100%;
    height: 12rem;
    object-fit: contain;
}
.viewer {
    position: fixed;
    inset: 0;
    width: 100%;
    height: 100%;
    max-width: none;
    max-height: none;
    margin: 0;
    padding: 0;
    border: 0;
    background: transparent;
    color: white;
}
.viewer::backdrop {
    background: transparent;
}
.lightbox {
    width: 100%;
    height: 100%;
    display: grid;
    place-items: center;
    background: rgb(0 0 0 / 94%);
}
.lightbox > img {
    width: auto;
    height: auto;
    max-width: 100%;
    max-height: 100dvh;
}
@media (prefers-reduced-motion: no-preference) {
    .lightbox-enter-active,
    .lightbox-leave-active {
        transition: opacity 180ms ease;
    }
    .lightbox-enter-active > img,
    .lightbox-leave-active > img {
        transition: transform 150ms ease;
    }
    .lightbox-enter-from,
    .lightbox-leave-to {
        opacity: 0;
    }
    .lightbox-enter-from > img,
    .lightbox-leave-to > img {
        transform: scale(0.96);
    }
}
.controls {
    position: absolute;
    top: max(0.75rem, env(safe-area-inset-top));
    right: max(0.75rem, env(safe-area-inset-right));
    display: flex;
    gap: 0.35rem;
}
.controls button {
    display: grid;
    place-items: center;
    width: 44px;
    height: 44px;
    border-radius: 50%;
    background: #171717cc;
    cursor: pointer;
}
.controls button:hover {
    background: #383838;
}
.viewer p {
    position: absolute;
    bottom: 1rem;
    background: #171717;
    padding: 0.5rem;
}
</style>
