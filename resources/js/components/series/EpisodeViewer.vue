<script setup lang="ts">
import EpisodeOverview from '@/components/series/EpisodeOverview.vue';
import PostResult from '@/components/series/PostResult.vue';
import SeriesPage from '@/components/series/SeriesPage.vue';
import ShotDetails from '@/components/series/ShotDetails.vue';
import { useEpisodeLocation } from '@/composables/useEpisodeLocation';
import { useRoute } from '@/composables/useRoute';
import { episodeShots, episodeVersions } from '@/lib/episodeView';
import type { EpisodeWorkspaceProps } from '@/types/episodes';
import { computed } from 'vue';

const props = defineProps<{ workspace: EpisodeWorkspaceProps }>();
const route = useRoute();
const { location, replace } = useEpisodeLocation();
const episode = computed(() => props.workspace.episode);
const versions = computed(() => episodeVersions(props.workspace.assemblies, episode.value.accepted_assembly_id));
const final = computed(() => versions.value.find((version) => version.accepted) ?? versions.value[0]);
const shots = computed(() => episodeShots(episode.value.current_revision, final.value));

const version = computed(() => {
    const id = location.value.kind === 'episode' ? location.value.version : undefined;
    return versions.value.find((item) => item.id === id) ?? final.value;
});
const shot = computed(() => {
    const place = location.value;
    if (place.kind === 'review') return shots.value.find((item) => item.takes.some((take) => take.state === 'check')) ?? shots.value[0];
    return place.kind === 'shot' ? shots.value.find((item) => item.id === place.id) : undefined;
});
const takeNumber = computed(() => {
    if (location.value.kind === 'review') return shot.value?.takes.find((take) => take.state === 'check')?.number;
    return location.value.kind === 'shot' ? location.value.take : undefined;
});
const publication = computed(() => {
    const place = location.value;
    return place.kind === 'post' ? props.workspace.publications.find((item) => item.id === place.id && item.status === 'published') : undefined;
});
const publishedVersion = computed(() => versions.value.find((item) => item.id === publication.value?.episode_assembly_id));

const nested = computed(() => !!shot.value || !!publication.value);
const back = computed(() =>
    nested.value
        ? { title: episode.value.title, href: '#overview' }
        : {
              title: props.workspace.series.name,
              href: route('series.show', { project: props.workspace.project.id, series: props.workspace.series.id }),
          },
);
const title = computed(() => (shot.value ? (shot.value.title ?? 'Кадр ' + shot.value.number) : episode.value.title));
</script>

<template>
    <SeriesPage :title="title" :back="back">
        <ShotDetails v-if="shot" :shots="shots" :shot="shot" :take-number="takeNumber" @replace="replace" />
        <PostResult v-else-if="publication" :episode-title="episode.title" :publication="publication" :version="publishedVersion" />
        <EpisodeOverview v-else :workspace="workspace" :shots="shots" :versions="versions" :version="version" @replace="replace" />
    </SeriesPage>
</template>
