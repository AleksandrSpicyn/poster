<script setup lang="ts">
import { computed, ref } from 'vue';

/** Превью генерации: первый кадр, затем кадр видео, затем знак Poster. */
const props = defineProps<{ image?: string | null; video?: string | null; working?: boolean }>();
const failedUrls = ref<string[]>([]);
const imageUrl = computed(() => available(props.image));
const videoUrl = computed(() => available(props.video));

function available(url?: string | null) {
    return url && !failedUrls.value.includes(url) ? url : undefined;
}
</script>

<template>
    <span class="art generation-art">
        <img
            v-if="imageUrl"
            :key="imageUrl"
            class="art-media"
            :src="imageUrl"
            alt=""
            loading="lazy"
            draggable="false"
            @error="failedUrls.push(imageUrl)"
        />
        <video
            v-else-if="videoUrl"
            :key="'video-' + videoUrl"
            class="art-media"
            :src="videoUrl + '#t=0.1'"
            muted
            playsinline
            preload="metadata"
            tabindex="-1"
            aria-hidden="true"
            @error="failedUrls.push(videoUrl)"
        />
        <svg v-else class="blank" :class="{ 'blank-work': working }" viewBox="0 0 80 80" aria-hidden="true">
            <path class="blank-frame" d="M8 20V8h12M60 8h12v12M72 60v12H60M20 72H8V60" />
            <g class="blank-bars">
                <path d="M27 52 35 28h6l-8 24z" />
                <path d="M37 52 45 28h6l-8 24z" />
                <path d="M47 52 55 28h6l-8 24z" />
            </g>
        </svg>
        <slot />
    </span>
</template>

<style scoped>
.generation-art {
    aspect-ratio: 9 / 16;
    border-radius: 12px;
}
/* Тонкая кромка отделяет светлые кадры от светлой страницы. */
.generation-art::after {
    content: '';
    position: absolute;
    inset: 0;
    border-radius: inherit;
    box-shadow: inset 0 0 0 1px color-mix(in srgb, var(--foreground) 14%, transparent);
    pointer-events: none;
}
.blank {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    padding: 0 12%;
    background: var(--accent);
    color: var(--accent-foreground);
    fill: none;
    stroke: currentColor;
    stroke-width: 0.7;
    stroke-linecap: round;
    stroke-linejoin: round;
}
.blank-frame {
    opacity: 0.45;
}
.blank-bars {
    fill: currentColor;
    stroke: none;
}
.blank-bars path {
    opacity: 0.5;
}
.blank-work .blank-bars path {
    animation: develop 1.8s ease-in-out infinite;
}
.blank-work .blank-bars path:nth-child(2) {
    animation-delay: 0.2s;
}
.blank-work .blank-bars path:nth-child(3) {
    animation-delay: 0.4s;
}
@keyframes develop {
    0%,
    70%,
    100% {
        opacity: 0.3;
    }
    35% {
        opacity: 1;
    }
}
@media (prefers-reduced-motion: reduce) {
    .blank-work .blank-bars path {
        animation: none;
    }
}
</style>
