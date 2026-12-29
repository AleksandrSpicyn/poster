<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { useEventListener } from '@vueuse/core';
import { computed } from 'vue';

/** Переход к соседней серии или кадру: кнопками и стрелками клавиатуры. */
const props = defineProps<{
    label: string;
    position: number;
    total: number;
    previousLabel: string;
    nextLabel: string;
    previous?: string;
    next?: string;
}>();
const steps = computed(() => [
    { key: 'previous', href: props.previous, label: props.previousLabel, icon: ChevronLeft },
    { key: 'next', href: props.next, label: props.nextLabel, icon: ChevronRight },
]);

useEventListener('keydown', (event: KeyboardEvent) => {
    if (event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return;
    if (event.target instanceof Element && event.target.closest('input, textarea, select, video, audio, dialog, [role="dialog"], [role="menu"]'))
        return;
    if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
    const href = event.key === 'ArrowLeft' ? props.previous : props.next;
    if (!href) return;
    event.preventDefault();
    if (href.startsWith('#')) window.location.hash = href;
    else router.visit(href);
});
</script>

<template>
    <nav class="steps" :aria-label="label">
        <template v-for="step in steps" :key="step.key">
            <span v-if="step.key === 'next'" class="steps-position">{{ position }} из {{ total }}</span>
            <a v-if="step.href?.startsWith('#')" class="icon-button" :href="step.href" :aria-label="step.label"
                ><component :is="step.icon" class="size-5" aria-hidden="true"
            /></a>
            <Link v-else-if="step.href" class="icon-button" :href="step.href" :aria-label="step.label"
                ><component :is="step.icon" class="size-5" aria-hidden="true"
            /></Link>
            <span v-else class="icon-button" role="link" aria-disabled="true" :aria-label="step.label"
                ><component :is="step.icon" class="size-5" aria-hidden="true"
            /></span>
        </template>
    </nav>
</template>

<style scoped>
.steps {
    display: flex;
    align-items: center;
    gap: 8px;
    padding-top: 6px;
}
.steps-position {
    min-width: 74px;
    text-align: center;
    font-size: 14px;
    white-space: nowrap;
    color: var(--muted-foreground);
}
@media (max-width: 699px) {
    .steps {
        justify-content: space-between;
        width: 100%;
        padding-top: 0;
    }
}
</style>
