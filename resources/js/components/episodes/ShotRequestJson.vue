<script setup lang="ts">
defineProps<{ payload: Record<string, unknown>; label?: string }>();
</script>
<template>
    <pre
        tabindex="0"
        :aria-label="label ?? 'JSON запроса видео'"
        class="bg-muted mt-3 max-w-full rounded-lg px-4 py-3 text-left font-mono text-sm leading-relaxed wrap-anywhere whitespace-pre-wrap"
    ><code>{{ JSON.stringify(payload, null, 2) }}</code></pre>
</template>
