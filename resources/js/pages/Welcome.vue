<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Printer } from '@lucide/vue';
import { login, register } from '@/routes';
</script>

<template>
    <Head title="Image generation" />
    <main
        class="grid min-h-screen place-items-center bg-[#f4efe3] px-6 py-12 text-[#28231e]"
    >
        <div
            class="w-full max-w-lg rounded-sm border border-black/10 bg-[#fffdf6] p-8 sm:p-12"
        >
            <span
                class="mb-7 grid size-12 place-items-center rounded-xl bg-[#b13e24] text-[#fff9ee]"
            >
                <Printer class="size-6" aria-hidden="true" />
            </span>
            <h1
                class="font-serif text-4xl font-semibold tracking-tight sm:text-5xl"
            >
                Prompt Studio
            </h1>
            <p class="mt-4 text-[#645849]">
                Turn prompts into images with Pixelforge. See the estimate
                before you generate and the final charge when your image is
                ready.
            </p>
            <div class="mt-8 flex flex-wrap items-center gap-4">
                <Link
                    :href="login()"
                    class="rounded-xl bg-[#b13e24] px-5 py-3 text-sm font-bold text-[#fff9ee] hover:bg-[#903119]"
                    >Sign in</Link
                >
                <Link
                    :href="register()"
                    class="rounded-xl border border-black/20 px-5 py-3 text-sm font-medium hover:bg-black/10"
                    >Create an account</Link
                >
            </div>
        </div>
    </main>
</template>
