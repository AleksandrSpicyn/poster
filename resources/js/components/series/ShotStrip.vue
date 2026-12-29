<script setup lang="ts">
import MediaArt from '@/components/series/MediaArt.vue';
import type { ShotView } from '@/lib/episodeView';
import { onMounted, useTemplateRef, watch } from 'vue';

const props = defineProps<{ shots: ShotView[]; currentId: number }>();
const strip = useTemplateRef<HTMLElement>('strip');

function centerCurrent() {
    const current = strip.value?.querySelector<HTMLElement>('[aria-current]');
    if (strip.value && current) strip.value.scrollLeft = current.offsetLeft - (strip.value.clientWidth - current.offsetWidth) / 2;
}
onMounted(centerCurrent);
watch(() => props.currentId, centerCurrent, { flush: 'post' });
</script>

<template>
    <section class="film" aria-labelledby="film">
        <h2 id="film">Все кадры серии</h2>
        <div ref="strip" class="strip">
            <a
                v-for="shot in shots"
                :key="shot.id"
                class="strip-shot"
                :class="{ 'tile-current': shot.id === currentId }"
                :href="'#shots/' + shot.id"
                :aria-label="'Кадр ' + shot.number + ': ' + (shot.title ?? shot.action)"
                :aria-current="shot.id === currentId ? 'true' : undefined"
            >
                <MediaArt class="art-vertical" :media="shot.cover" :waiting="shot.main?.state !== 'ready'">
                    <span class="art-number">{{ shot.number }}</span>
                </MediaArt>
            </a>
        </div>
    </section>
</template>

<style scoped>
.film {
    margin-top: 36px;
}
.strip {
    position: relative;
    display: flex;
    gap: 10px;
    overflow-x: auto;
    margin-inline: -5px;
    padding: 14px 5px 10px;
}
.strip-shot {
    flex-shrink: 0;
    width: 74px;
    border-radius: 10px;
}
</style>
