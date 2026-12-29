<script setup lang="ts">
import { platformNames } from '@/lib/analytics';
import type { PublicationSummary } from '@/types/episodes';

defineProps<{ publication: PublicationSummary }>();
</script>

<template>
    <div class="channel">
        <span v-if="publication.platform" class="channel-icon" aria-hidden="true"
            ><img :src="'/icons/' + publication.platform + '.svg'" alt="" class="size-6"
        /></span>
        <span class="channel-text">
            <strong class="channel-line">{{ publication.platform ? platformNames[publication.platform] : 'Площадка неизвестна' }}</strong>
            <span class="note">{{ publication.channel_name ?? 'Канал удалён' }}</span>
        </span>
    </div>
</template>

<style scoped>
.channel {
    display: flex;
    align-items: center;
    gap: 12px;
    min-width: 0;
}
.channel-icon {
    display: grid;
    place-items: center;
    flex-shrink: 0;
    width: 36px;
    height: 36px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: #fff;
}
.channel-text {
    min-width: 0;
    overflow-wrap: anywhere;
}
.channel-line {
    display: block;
    line-height: 21px;
}
</style>
