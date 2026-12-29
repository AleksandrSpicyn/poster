<script setup lang="ts">
import ProjectArtwork from '@/components/projects/ProjectArtwork.vue';
import PublicationPanel from '@/components/PublicationPanel.vue';
import { amount, counterNames, platformNames, signed } from '@/lib/analytics';
import type { Counter, MetricsReport, PublicationTimeline } from '@/types/analytics';
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps<{
    publications: PublicationTimeline[];
    projects: MetricsReport['projects'];
    metric: Counter;
    /** Подпись прироста: «за неделю», «за 14 дней». */
    period: string;
    rankingHref: string;
    publicationHref: (publication: PublicationTimeline) => string;
}>();
const rankedBy: Record<Counter, string> = {
    views: 'По просмотрам',
    likes: 'По лайкам',
    shares: 'По репостам',
    comments: 'По комментариям',
};
const rows = computed(() => {
    const projects = new Map(props.projects.map((project) => [project.id, project]));
    return props.publications.map((publication) => {
        const project = publication.projectId === null ? undefined : projects.get(publication.projectId);
        const platform = platformNames[publication.platform] ?? publication.platform;
        return {
            ...publication,
            cover: project?.cover,
            context: [platform, project?.name ?? publication.channelName].filter(Boolean).join(' · '),
        };
    });
});
</script>

<template>
    <PublicationPanel title="Лучшие публикации" :href="rankingHref" link-label="Весь рейтинг">
        <p class="panel-note">{{ rankedBy[metric] }}</p>
        <ol v-if="rows.length" class="best-list">
            <li v-for="(row, index) in rows" :key="row.key">
                <Link class="publication-link" :class="{ leader: index === 0 }" :href="publicationHref(row)">
                    <span class="publication-rank">{{ index + 1 }}</span>
                    <ProjectArtwork class="publication-cover" :name="row.title" :cover="row.cover" />
                    <span>
                        <span class="publication-title">{{ row.title }}</span>
                        <span class="publication-meta block">{{ row.context }}</span>
                    </span>
                    <span class="publication-stat">
                        <strong
                            ><span class="sr-only">{{ counterNames[metric] }}: </span>{{ amount(row.latest[metric]) }}</strong
                        >
                        <small v-if="row.change !== null"><span class="sr-only">Прирост </span>{{ signed(row.change) }} {{ period }}</small>
                    </span>
                </Link>
            </li>
        </ol>
        <p v-else class="panel-note best-list">Нет измерений за период</p>
    </PublicationPanel>
</template>

<style scoped>
.best-list {
    margin-top: 12px;
}
.publication-link {
    display: grid;
    grid-template-columns: 22px 78px minmax(0, 1fr) auto;
    align-items: center;
    gap: 14px;
    padding: 11px 0;
    border-top: 1px solid var(--border);
}
.publication-link:hover .publication-title {
    text-decoration: underline;
    text-underline-offset: 3px;
}
.publication-rank {
    color: var(--muted-foreground);
    font-size: 17px;
    line-height: 1;
    font-weight: 700;
    text-align: center;
    font-variant-numeric: tabular-nums;
}
.publication-stat {
    text-align: right;
    font-variant-numeric: tabular-nums;
}
.publication-stat strong {
    display: block;
    font-size: 17px;
    line-height: 1.3;
    font-weight: 700;
    letter-spacing: -0.01em;
    white-space: nowrap;
}
.publication-stat small {
    display: block;
    margin-top: 2px;
    color: var(--muted-foreground);
    font-size: 13px;
    line-height: 1.4;
}
.leader {
    grid-template-columns: 22px 132px minmax(0, 1fr) auto;
    padding-block: 14px;
}
.leader .publication-rank {
    color: var(--ring);
    font-size: 26px;
}
.publication-link.leader .publication-title {
    font-size: 19px;
    line-height: 1.3;
}
.leader .publication-stat strong {
    font-size: 24px;
    letter-spacing: -0.02em;
}
@container (max-width: 30rem) {
    .publication-link {
        grid-template-columns: 20px 72px minmax(0, 1fr);
        align-items: start;
        gap: 4px 12px;
    }
    .publication-link.leader {
        grid-template-columns: 20px 96px minmax(0, 1fr);
    }
    .publication-rank,
    .publication-link .publication-cover {
        grid-row: 1 / span 2;
    }
    .publication-rank {
        padding-top: 3px;
    }
    .leader .publication-rank {
        font-size: 22px;
    }
    .publication-link.leader .publication-title {
        font-size: 17px;
    }
    .leader .publication-stat strong {
        font-size: 20px;
    }
    .publication-stat {
        grid-column: 3;
        display: flex;
        flex-wrap: wrap;
        align-items: baseline;
        gap: 0 8px;
        text-align: left;
    }
    .publication-stat small {
        margin: 0;
    }
}
@container (max-width: 19rem) {
    .publication-link {
        grid-template-columns: 16px 64px minmax(0, 1fr);
        column-gap: 10px;
    }
    .publication-link.leader {
        grid-template-columns: 16px 76px minmax(0, 1fr);
        column-gap: 10px;
    }
}
</style>
