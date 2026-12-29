<script setup lang="ts">
import MediaArt from '@/components/series/MediaArt.vue';
import StatusBadge from '@/components/series/StatusBadge.vue';
import type { ShotView } from '@/lib/episodeView';

const props = defineProps<{ shot: ShotView; selectedId?: number }>();
const emit = defineEmits<{ select: [event: MouseEvent, hash: string] }>();

function takeHash(number: number) {
    return '#shots/' + props.shot.id + '/take/' + number;
}
</script>

<template>
    <section aria-labelledby="takes">
        <h2 id="takes">Дубли</h2>
        <ul class="takes">
            <li v-for="take in shot.takes" :key="take.id">
                <a
                    class="tile"
                    :class="{ 'tile-current': take.id === selectedId }"
                    :href="takeHash(take.number)"
                    :aria-current="take.id === selectedId ? 'true' : undefined"
                    @click="emit('select', $event, takeHash(take.number))"
                >
                    <MediaArt class="art-vertical" :media="take.image ?? take.video" :waiting="take.state !== 'ready'" />
                    <strong class="tile-title">Дубль {{ take.number }}</strong>
                    <StatusBadge :state="take.state" :label="take.label" />
                </a>
            </li>
        </ul>
    </section>
</template>

<style scoped>
.takes {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(120px, 150px));
    gap: 16px 14px;
    margin-top: 14px;
}
@media (max-width: 699px) {
    .takes {
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 14px 10px;
    }
}
</style>
