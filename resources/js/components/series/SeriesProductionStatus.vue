<script setup lang="ts">
import SeriesProduction from '@/components/SeriesProduction.vue';
import type { ProjectChannel, ProjectSummary } from '@/types/projects';
import type { EpisodeSummary, SeriesSummary } from '@/types/series';
import { computed } from 'vue';

/** Прежний адрес ?section=production: ход и остановка запущенного производства. */
const props = defineProps<{
    project: Pick<ProjectSummary, 'id' | 'name' | 'is_active' | 'cover'> & { channels: ProjectChannel[] };
    series: SeriesSummary;
    episodes: EpisodeSummary[];
}>();
const planComplete = computed(() => {
    const latest = props.episodes[0];
    return (
        props.series.output_mode === 'episodes' &&
        props.series.episode_limit != null &&
        latest?.accepted_assembly_id != null &&
        latest.number >= props.series.episode_limit
    );
});
const run = computed(() => {
    const latest = props.series.latest_production;
    return props.series.output_mode === 'episodes' && !planComplete.value && latest?.status === 'completed' ? null : latest;
});
const episode = computed(() => {
    if (run.value?.episode_id) return props.episodes.find((item) => item.id === run.value?.episode_id);
    const latest = props.episodes[0];
    return latest && (!latest.accepted_assembly_id || planComplete.value) ? latest : null;
});
const episodeNumber = computed(() => run.value?.episode_number ?? episode.value?.number ?? (props.episodes[0]?.number ?? 0) + 1);
</script>

<template>
    <SeriesProduction
        :key="run?.id ?? episodeNumber + '-next'"
        :project-id="project.id"
        :cover="project.cover"
        :project-name="project.name"
        :channels="project.channels"
        :series-id="series.id"
        :auto-publish="series.auto_publish"
        :plan-complete="planComplete"
        :pinned-channel-ids="series.output_mode === 'single_video' ? series.latest_production?.channel_ids : episode?.delivery_channel_ids"
        :episode-title="run?.episode_title || episode?.title || 'Эпизод ' + episodeNumber"
        :episode-number="episodeNumber"
        :enabled="project.is_active && !series.archived_at && (!run || series.automation_enabled || run.manual_start)"
        :run="run"
    />
</template>
