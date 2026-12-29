<script setup lang="ts">
import EpisodeTiles from '@/components/series/EpisodeTiles.vue';
import SeriesAbout from '@/components/series/SeriesAbout.vue';
import SeriesCharacters from '@/components/series/SeriesCharacters.vue';
import SeriesLibrary from '@/components/series/SeriesLibrary.vue';
import SeriesPage from '@/components/series/SeriesPage.vue';
import SeriesProductionStatus from '@/components/series/SeriesProductionStatus.vue';
import { useRoute } from '@/composables/useRoute';
import { jumpTo } from '@/lib/jumpTo';
import type { PaginatedResource } from '@/types/content';
import type { ProjectChannel, ProjectSummary } from '@/types/projects';
import type { CharacterSummary, EpisodeSummary, SeriesSummary } from '@/types/series';
import { usePage } from '@inertiajs/vue3';
import { computed, onMounted } from 'vue';

const props = defineProps<{
    project: Pick<ProjectSummary, 'id' | 'name' | 'is_active' | 'cover' | 'archived_at'> & { channels: ProjectChannel[] };
    series: SeriesSummary;
    characters: PaginatedResource<CharacterSummary>;
    episodes: EpisodeSummary[];
    episodeList: PaginatedResource<EpisodeSummary>;
}>();
const route = useRoute();
const page = usePage();
const section = computed(() => new URL(page.url, page.props.ziggy.url).searchParams.get('section'));
const production = computed(() => section.value === 'production');
const back = computed(() =>
    production.value
        ? { title: props.series.name, href: route('series.show', { project: props.project.id, series: props.series.id }) }
        : { title: 'Сериалы', href: route('series.index') },
);
onMounted(() => {
    if (section.value === 'materials') jumpTo('materials');
});
</script>

<template>
    <SeriesPage :title="series.name" :back="back">
        <h1>{{ series.name }}</h1>
        <SeriesProductionStatus v-if="production" class="production" :project="project" :series="series" :episodes="episodes" />
        <template v-else>
            <div class="series-layout">
                <SeriesAbout :cover="project.cover" :series="series" :episodes="episodeList" />
                <EpisodeTiles :series-id="series.id" :episodes="episodeList" />
            </div>
            <SeriesCharacters :project-id="project.id" :series="series" :characters="characters" />
            <SeriesLibrary :assets="series.assets ?? []" :characters="characters.data" />
        </template>
    </SeriesPage>
</template>

<style scoped>
.production {
    margin-top: 16px;
}
.series-layout {
    display: grid;
    grid-template-columns: min(34%, 400px) minmax(0, 1fr);
    gap: 32px;
    align-items: start;
    margin-top: 16px;
}
@media (max-width: 1099px) {
    .series-layout {
        gap: 24px;
    }
}
@media (max-width: 699px) {
    .series-layout {
        grid-template-columns: minmax(0, 1fr);
        margin-top: 12px;
    }
}
</style>
