<script setup lang="ts">
import MediaArt from '@/components/series/MediaArt.vue';
import PageLinks from '@/components/series/PageLinks.vue';
import StatusBadge from '@/components/series/StatusBadge.vue';
import { useRoute } from '@/composables/useRoute';
import { clock, episodeState } from '@/lib/seriesStates';
import type { PaginatedResource } from '@/types/content';
import type { EpisodeSummary } from '@/types/series';
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps<{ seriesId: number; episodes: PaginatedResource<EpisodeSummary> }>();
const route = useRoute();
const tiles = computed(() => props.episodes.data.map((episode) => ({ episode, status: episodeState(episode) })));
</script>

<template>
    <section aria-label="Серии">
        <ul v-if="tiles.length" class="episodes">
            <li v-for="{ episode, status } in tiles" :key="episode.id">
                <Link class="tile episode" :href="route('episodes.show', { series: seriesId, episode: episode.id })">
                    <MediaArt class="art-vertical episode-art" :media="episode.cover" :blank="episode.number">
                        <span v-if="episode.duration_ms" class="art-time episode-time">{{ clock(episode.duration_ms) }}</span>
                    </MediaArt>
                    <strong class="tile-title episode-title">{{ episode.number }}. {{ episode.title }}</strong>
                    <StatusBadge class="episode-status" v-bind="status" />
                </Link>
            </li>
        </ul>
        <div v-else class="empty-box">
            <h2>Серий пока нет</h2>
            <p>Первая серия появится здесь, когда для неё будет готов сценарий.</p>
        </div>
        <PageLinks label="Страницы серий" :page="episodes" />
    </section>
</template>

<style scoped>
.episodes {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
    gap: 24px 16px;
}
@media (max-width: 699px) {
    .episodes {
        grid-template-columns: minmax(0, 1fr);
        gap: 0;
    }
    .episodes .episode {
        display: grid;
        grid-template-columns: 60px minmax(0, 1fr);
        column-gap: 14px;
        align-content: center;
        padding: 12px 0;
        border-top: 1px solid var(--border);
        border-radius: 0;
    }
    .episodes .episode-art {
        grid-row: 1 / 3;
        border-radius: 8px;
    }
    .episodes .episode-time {
        display: none;
    }
    .episodes .episode-title {
        align-self: end;
        margin-top: 0;
        font-size: 16px;
    }
    .episodes .episode-status {
        align-self: start;
    }
}
</style>
