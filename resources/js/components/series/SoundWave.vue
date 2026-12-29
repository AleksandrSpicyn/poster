<script setup lang="ts">
/** Условный знак звука. Высота полос не отражает содержимое записи. */
const props = defineProps<{ bars: number }>();
const heights = Array.from(
    { length: props.bars },
    (_, index) => Math.round(12 + 38 * Math.abs(Math.sin(index * 1.7) * Math.cos(index * 0.45))) + '%',
);
</script>

<template>
    <span class="wave" aria-hidden="true"><i v-for="(height, index) in heights" :key="index" class="bar" :style="{ height }" /></span>
</template>

<style scoped>
.wave {
    position: absolute;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 4px;
    padding: 0 16px;
    background: #202427;
}
.bar {
    width: 4px;
    border-radius: 2px;
    background: #d3ed90;
}
</style>
