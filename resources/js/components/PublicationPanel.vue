<script setup lang="ts">
import { Link } from '@inertiajs/vue3';

defineProps<{ title: string; href: string; linkLabel: string }>();
</script>

<template>
    <section class="studio-panel publication-panel">
        <div class="panel-body">
            <div class="panel-head">
                <h2>{{ title }}</h2>
                <Link :href="href">{{ linkLabel }}</Link>
            </div>
            <slot />
        </div>
    </section>
</template>

<style scoped>
.publication-panel {
    padding: 16px 24px;
}
.panel-body {
    container-type: inline-size;
    overflow-wrap: anywhere;
}
.panel-head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    column-gap: 16px;
}
.panel-head h2 {
    margin: 0;
}
.panel-head a {
    display: inline-flex;
    align-items: center;
    min-height: 44px;
    color: var(--accent-foreground);
    font-size: 14px;
    font-weight: 700;
}
.panel-head a:hover {
    text-decoration: underline;
    text-underline-offset: 4px;
}
.panel-body :deep(.publication-cover) {
    flex: none;
    width: 100%;
    aspect-ratio: 3 / 2;
    border-radius: 8px;
}
.panel-body :deep(.publication-cover)::after {
    content: '';
    position: absolute;
    inset: 0;
    border: 1px solid color-mix(in srgb, var(--foreground) 14%, transparent);
    border-radius: inherit;
}
.panel-body :deep(.publication-title) {
    display: block;
    font-size: 15px;
    line-height: 1.35;
    font-weight: 700;
}
.panel-body :deep(.publication-meta) {
    margin-top: 3px;
    color: var(--muted-foreground);
    font-size: 13px;
    line-height: 1.4;
}
.panel-body :deep(.panel-note) {
    color: var(--muted-foreground);
    font-size: 14px;
}
@media (max-width: 767px) {
    .publication-panel {
        padding: 16px;
    }
}
</style>
