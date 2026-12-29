<script setup lang="ts">
import ProjectArtwork from '@/components/projects/ProjectArtwork.vue';
import PublicationPanel from '@/components/PublicationPanel.vue';
import { useRoute } from '@/composables/useRoute';
import { platformNames } from '@/lib/analytics';
import { scheduledDays } from '@/lib/scheduledPosts';
import type { MetricsReport } from '@/types/analytics';
import type { ScheduledPost } from '@/types/content';
import { computed } from 'vue';

const props = defineProps<{ posts: ScheduledPost[]; projects: MetricsReport['projects'] }>();
const route = useRoute();
const days = computed(() => scheduledDays(props.posts));
const covers = computed(() => new Map(props.projects.map((project) => [project.id, project.cover])));
</script>

<template>
    <PublicationPanel title="Запланированные публикации" :href="route('posts')" link-label="Все публикации">
        <section v-for="day in days" :key="day.date" class="schedule-day">
            <h3>
                {{ day.label }}<span>, {{ day.name }}</span>
            </h3>
            <ul>
                <li v-for="release in day.releases" :key="release.key" class="schedule-row">
                    <time :datetime="release.scheduledAt" title="Московское время">{{ release.time }}<span class="sr-only"> МСК</span></time>
                    <ProjectArtwork class="publication-cover" :name="release.title" :cover="covers.get(release.projectId)" />
                    <div>
                        <strong class="publication-title">{{ release.title }}</strong>
                        <span v-for="post in release.posts" :key="post.id" class="publication-meta schedule-channel">
                            <i :class="'dot-' + post.platform" aria-hidden="true" />
                            <span>{{ post.channel_name }} · {{ platformNames[post.platform] ?? post.platform }}</span>
                        </span>
                    </div>
                </li>
            </ul>
        </section>
        <p v-if="!days.length" class="panel-note schedule-empty">Нет запланированных публикаций</p>
    </PublicationPanel>
</template>

<style scoped>
.schedule-day,
.schedule-empty {
    margin-top: 12px;
}
.schedule-day h3 {
    padding-bottom: 8px;
    border-bottom: 1px solid var(--border);
    font-size: 14px;
    line-height: 1.4;
    font-weight: 700;
}
.schedule-day h3 span {
    color: var(--muted-foreground);
    font-weight: 400;
}
.schedule-row {
    display: grid;
    grid-template-columns: max-content 78px minmax(0, 1fr);
    align-items: start;
    gap: 0 12px;
    padding: 11px 0;
}
.schedule-row + .schedule-row {
    border-top: 1px solid var(--border);
}
.schedule-row time {
    color: var(--accent-foreground);
    font-size: 16px;
    line-height: 1.3;
    font-weight: 700;
    font-variant-numeric: tabular-nums;
    white-space: nowrap;
}
.schedule-channel {
    display: flex;
    gap: 7px;
}
.schedule-channel i {
    width: 7px;
    height: 7px;
    margin-top: 6px;
    flex: none;
    border-radius: 50%;
    background: var(--primary);
}
.schedule-channel .dot-instagram {
    background: var(--progress);
}
.schedule-channel .dot-tiktok {
    background: var(--warning);
}
@container (max-width: 19rem) {
    .schedule-row {
        grid-template-columns: 72px minmax(0, 1fr);
    }
    .schedule-row time {
        grid-column: 2;
    }
    .schedule-row .publication-cover {
        grid-column: 1;
        grid-row: 1 / span 2;
    }
}
</style>
