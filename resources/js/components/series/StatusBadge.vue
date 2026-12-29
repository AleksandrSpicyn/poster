<script setup lang="ts">
import type { WorkState } from '@/types/series';

defineProps<{ state: WorkState; label: string }>();
</script>

<template>
    <span class="status" :class="'status-' + state">{{ label }}</span>
</template>

<style scoped>
.status {
    display: flex;
    align-items: baseline;
    gap: 7px;
    font-size: 14px;
    line-height: 20px;
    color: var(--muted-foreground);
}
.status::before {
    content: '';
    flex-shrink: 0;
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: currentColor;
}
.status-ready {
    color: var(--ring);
}
.status-work {
    color: var(--progress);
}
.status-failed {
    color: var(--destructive);
}
.status-check {
    color: var(--warning);
}
.status-plan::before {
    background: none;
    box-shadow: inset 0 0 0 1.5px currentColor;
}
</style>
