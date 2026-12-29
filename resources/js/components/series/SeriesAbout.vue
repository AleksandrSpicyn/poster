<script setup lang="ts">
import ProjectArtwork from '@/components/projects/ProjectArtwork.vue';
import StateRibbon from '@/components/series/StateRibbon.vue';
import StatusBadge from '@/components/series/StatusBadge.vue';
import { useRoute } from '@/composables/useRoute';
import { jumpTo } from '@/lib/jumpTo';
import { episodeState, seriesState } from '@/lib/seriesStates';
import type { PaginatedResource } from '@/types/content';
import type { ProjectSummary } from '@/types/projects';
import type { EpisodeSummary, SeriesSummary } from '@/types/series';
import { Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps<{ cover: ProjectSummary['cover']; series: SeriesSummary; episodes: PaginatedResource<EpisodeSummary> }>();
const route = useRoute();
/** Страница серий описывает весь сериал, только когда она единственная. */
const states = computed(
    () =>
        props.series.episode_states ?? (props.episodes.meta.last_page === 1 ? props.episodes.data.map((episode) => episodeState(episode).state) : []),
);
const status = computed(() => seriesState(props.series, states.value));
const premise = computed(() => props.series.specification.premise?.trim() ?? '');
const long = computed(() => premise.value.length > 280);
const expanded = ref(false);
const fullVideoId = computed(() => (props.series.output_mode === 'single_video' ? props.series.latest_production?.series_assembly_id : null));
</script>

<template>
    <div class="about">
        <ProjectArtwork class="about-cover" :name="series.name" :cover="cover" loading="eager" />
        <div v-if="premise">
            <p id="series-premise" class="premise" :class="{ 'premise-short': long && !expanded }">{{ premise }}</p>
            <button
                v-if="long"
                class="text-link"
                type="button"
                :aria-expanded="expanded"
                aria-controls="series-premise"
                @click="expanded = !expanded"
            >
                {{ expanded ? 'Свернуть описание' : 'Читать полностью' }}
            </button>
        </div>
        <StatusBadge v-bind="status" />
        <StateRibbon v-if="states.length" :states="states" />
        <div class="jumps">
            <button class="text-link" type="button" @click="jumpTo('characters')">Персонажи</button>
            <button class="text-link" type="button" @click="jumpTo('materials')">Материалы</button>
            <Link class="text-link" :href="route('projects.edit', series.project_id)">Настройки</Link>
            <Link class="text-link" :href="route('series.show', { project: series.project_id, series: series.id, section: 'production' })"
                >Производство</Link
            >
            <Link v-if="fullVideoId" class="text-link" :href="route('series_assemblies.show', fullVideoId)">Полная версия</Link>
        </div>
    </div>
</template>

<style scoped>
.about {
    position: sticky;
    top: 24px;
    display: grid;
    gap: 16px;
    min-width: 0;
}
.about-cover {
    height: 393px;
    border-radius: 12px;
}
.premise {
    max-width: 60ch;
    overflow-wrap: anywhere;
    white-space: pre-line;
}
.premise-short {
    display: -webkit-box;
    overflow: hidden;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 6;
    line-clamp: 6;
}
@media (max-width: 1099px) {
    .about-cover {
        height: 300px;
    }
}
@media (max-width: 699px) {
    .about {
        position: static;
        gap: 14px;
    }
    .about-cover {
        height: 210px;
    }
}
</style>
