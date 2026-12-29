<script setup lang="ts">
import EpisodePosts from '@/components/series/EpisodePosts.vue';
import EpisodeVersions from '@/components/series/EpisodeVersions.vue';
import MediaArt from '@/components/series/MediaArt.vue';
import StateRibbon from '@/components/series/StateRibbon.vue';
import StatusBadge from '@/components/series/StatusBadge.vue';
import StepNav from '@/components/series/StepNav.vue';
import VideoPlayer from '@/components/series/VideoPlayer.vue';
import { useRoute } from '@/composables/useRoute';
import { shotAt, type ShotView, type VersionView } from '@/lib/episodeView';
import { jumpTo } from '@/lib/jumpTo';
import { clock, episodeState } from '@/lib/seriesStates';
import type { EpisodeWorkspaceProps } from '@/types/episodes';
import { computed, ref, watch } from 'vue';

const props = defineProps<{ workspace: EpisodeWorkspaceProps; shots: ShotView[]; versions: VersionView[]; version?: VersionView }>();
const emit = defineEmits<{ replace: [event: MouseEvent, hash: string] }>();
const route = useRoute();
const episode = computed(() => props.workspace.episode);
const status = computed(() =>
    episodeState({
        ...episode.value,
        has_video: props.versions.length > 0,
        shots_count: props.shots.length,
        ready_shots_count: props.shots.filter((shot) => shot.takes.some((take) => take.state === 'ready')).length,
    }),
);
const about = computed(() => episode.value.objective || episode.value.current_revision?.objective);
const poster = computed(() => props.shots.find((shot) => shot.cover?.mime_type.startsWith('image/'))?.cover?.url);
/** Последняя сборка без ролика: она ещё идёт или завершилась ошибкой. */
const assembly = computed(() => {
    const latest = [...props.workspace.assemblies].sort((left, right) => right.id - left.id)[0];
    if (!latest || props.versions.some((version) => version.id === latest.id)) return null;
    if (latest.status === 'failed') return { state: 'failed' as const, label: 'Последняя сборка не получилась' };
    return ['queued', 'building'].includes(latest.status) ? { state: 'work' as const, label: 'Собирается новый ролик' } : null;
});
const navigation = computed(() => props.workspace.navigation);
function episodeUrl(neighbour?: { id: number } | null) {
    return neighbour ? route('episodes.show', { series: props.workspace.series.id, episode: neighbour.id }) : undefined;
}
const playingShot = ref<number | null>(null);
watch(
    () => props.version?.id,
    () => (playingShot.value = null),
);
function follow(milliseconds: number | null) {
    playingShot.value = props.version && milliseconds !== null ? shotAt(props.version, milliseconds) : null;
}
</script>

<template>
    <div>
        <div class="heading-row">
            <div class="heading-text">
                <h1 tabindex="-1">{{ episode.title }}</h1>
                <StatusBadge v-bind="status" />
                <div class="jumps"><button class="text-link" type="button" @click="jumpTo('posts')">Публикации</button></div>
            </div>
            <StepNav
                v-if="navigation"
                label="Соседние серии"
                previous-label="Предыдущая серия"
                next-label="Следующая серия"
                :position="navigation.position"
                :total="navigation.total"
                :previous="episodeUrl(navigation.previous)"
                :next="episodeUrl(navigation.next)"
            />
        </div>
        <div v-if="shots.length || version" class="watch">
            <div>
                <VideoPlayer v-if="version" :key="version.id" :src="version.video.url" :poster="poster" :label="version.name" @progress="follow" />
                <div v-else class="pending">
                    <h2>Ролика пока нет</h2>
                    <p>Он появится, когда будут готовы все кадры.</p>
                    <StateRibbon :states="shots.map((shot) => shot.state)" />
                </div>
                <StatusBadge v-if="assembly" class="assembly" v-bind="assembly" />
                <EpisodeVersions
                    v-if="versions.length > 1"
                    :versions="versions"
                    :selected-id="version?.id"
                    @select="(event, hash) => emit('replace', event, hash)"
                />
            </div>
            <section aria-label="Кадры">
                <p v-if="about" class="lead">{{ about }}</p>
                <ol v-if="shots.length" class="shots">
                    <li v-for="shot in shots" :key="shot.id">
                        <a class="tile" :class="{ 'tile-current': playingShot === shot.id }" :href="'#shots/' + shot.id">
                            <MediaArt class="art-vertical" :media="shot.cover" :waiting="shot.main?.state !== 'ready'">
                                <span class="art-number">{{ shot.number }}</span>
                                <span class="art-time">{{ clock(shot.durationMs) }}</span>
                            </MediaArt>
                            <strong class="tile-title shot-title">{{ shot.title ?? shot.action }}</strong>
                            <StatusBadge v-if="shot.state !== 'ready'" :state="shot.state" :label="shot.label" />
                        </a>
                    </li>
                </ol>
                <p v-else class="note">У этой серии нет отдельных кадров.</p>
            </section>
        </div>
        <template v-else>
            <p v-if="about" class="lead about">{{ about }}</p>
            <div class="empty-box" :class="{ 'empty-top': !about }">
                <h2>Кадров пока нет</h2>
                <p>Они появятся здесь, когда начнётся работа над серией.</p>
            </div>
        </template>
        <EpisodePosts :publications="workspace.publications" :has-video="versions.length > 0" />
    </div>
</template>

<style scoped>
.assembly {
    margin-top: 12px;
}
.about,
.empty-top {
    margin-top: 20px;
}
.shots {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(140px, 1fr));
    gap: 20px 14px;
}
@media (max-width: 1099px) {
    .shots {
        grid-template-columns: repeat(auto-fill, minmax(112px, 1fr));
    }
}
@media (max-width: 699px) {
    .shots {
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 18px 10px;
    }
    .shots .tile .shot-title {
        font-size: 14px;
        line-height: 19px;
        hyphens: auto;
    }
}
</style>
