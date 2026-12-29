<script setup lang="ts">
import { computed, ref } from 'vue';

const props = defineProps<{ media?: { url: string; mime_type: string } | null; blank?: string | number; waiting?: boolean }>();
const failedUrl = ref<string>();
const visible = computed(() => (props.media && props.media.url !== failedUrl.value ? props.media : null));
const isVideo = computed(() => visible.value?.mime_type.startsWith('video/'));
</script>

<template>
    <span class="art" :class="{ 'art-waiting': waiting }">
        <video
            v-if="visible && isVideo"
            :key="'video-' + visible.url"
            class="art-media"
            :src="visible.url"
            muted
            playsinline
            preload="metadata"
            tabindex="-1"
            aria-hidden="true"
            @error="failedUrl = visible?.url"
        />
        <img
            v-else-if="visible"
            :key="visible.url"
            class="art-media"
            :src="visible.url"
            alt=""
            loading="lazy"
            draggable="false"
            @error="failedUrl = visible?.url"
        />
        <span v-else class="art-blank" aria-hidden="true">{{ blank }}</span>
        <slot />
    </span>
</template>
