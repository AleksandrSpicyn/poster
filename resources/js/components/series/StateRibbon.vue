<script setup lang="ts">
import type { WorkState } from '@/types/series';

defineProps<{ states: WorkState[] }>();
</script>

<template>
    <div class="ribbon" aria-hidden="true"><i v-for="(state, index) in states" :key="index" class="part" :class="'part-' + state" /></div>
</template>

<style scoped>
.ribbon {
    display: flex;
    gap: 3px;
    height: 5px;
}
.part {
    flex: 1;
    min-width: 1px;
    border-radius: 2px;
    background: var(--border);
}
.part-ready {
    background: var(--primary);
}
.part-work {
    background: var(--progress);
}
.part-failed {
    background: var(--destructive);
}
.part-check {
    background: var(--warning);
}
</style>
