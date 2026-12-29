<script setup lang="ts">
import PublicationChannel from '@/components/series/PublicationChannel.vue';
import StatusBadge from '@/components/series/StatusBadge.vue';
import VideoPlayer from '@/components/series/VideoPlayer.vue';
import { platformNames } from '@/lib/analytics';
import { publicationState, publicationTime, type VersionView } from '@/lib/episodeView';
import { clock } from '@/lib/seriesStates';
import type { PublicationSummary } from '@/types/episodes';
import { computed } from 'vue';

const props = defineProps<{ episodeTitle: string; publication: PublicationSummary; version?: VersionView }>();
const status = computed(() => publicationState(props.publication));
const time = computed(() => publicationTime(props.publication));
const versionLabel = computed(() =>
    props.version ? [props.version.name, props.version.durationMs ? clock(props.version.durationMs) : ''].filter(Boolean).join(', ') : '',
);
</script>

<template>
    <div>
        <h1 tabindex="-1">{{ episodeTitle }}</h1>
        <StatusBadge :state="status.state" :label="status.label" />
        <div class="watch">
            <div>
                <VideoPlayer v-if="version" :key="version.id" :src="version.video.url" label="Опубликованный ролик" />
                <div v-else class="pending">
                    <h2>Ролик недоступен</h2>
                    <p>Файл этой версии не найден в Poster.</p>
                </div>
            </div>
            <div class="result">
                <PublicationChannel :publication="publication" />
                <p v-if="publication.title" class="result-title">{{ publication.title }}</p>
                <dl class="facts">
                    <template v-if="time">
                        <dt>Вышел</dt>
                        <dd>
                            <time :datetime="time.value">{{ time.label }} UTC</time>
                        </dd>
                    </template>
                    <template v-if="versionLabel">
                        <dt>Ролик</dt>
                        <dd>{{ versionLabel }}</dd>
                    </template>
                </dl>
                <div class="jumps">
                    <a v-if="publication.url" class="text-link" :href="publication.url" target="_blank" rel="noopener noreferrer"
                        >Открыть {{ publication.platform ? platformNames[publication.platform] : 'публикацию' }}</a
                    >
                    <a v-if="version" class="text-link" :href="'#version/' + version.id">Открыть ролик в серии</a>
                </div>
            </div>
        </div>
    </div>
</template>

<style scoped>
.result {
    display: grid;
    gap: 20px;
}
.result-title {
    max-width: 65ch;
    overflow-wrap: anywhere;
    white-space: pre-line;
}
</style>
