<script setup lang="ts">
import EpisodeViewer from '@/components/series/EpisodeViewer.vue';
import type { EpisodeWorkspaceProps } from '@/types/episodes';

const props = defineProps<EpisodeWorkspaceProps>();
</script>

<template>
    <EpisodeViewer :key="props.episode.id" :workspace="props" />
</template>
