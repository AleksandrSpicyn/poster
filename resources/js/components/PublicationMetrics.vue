<script setup lang="ts">
import { computed, ref } from 'vue';
import { Link, usePage } from '@inertiajs/vue3';
import { useRoute } from '@/composables/useRoute';
import Heading from '@/components/Heading.vue';
import ProjectArtwork from '@/components/projects/ProjectArtwork.vue';
import BestPublications from '@/components/BestPublications.vue';
import ScheduledPublications from '@/components/ScheduledPublications.vue';
import PublicationMetricsFilter from '@/components/PublicationMetricsFilter.vue';
import PublicationPlatformBreakdown from '@/components/PublicationPlatformBreakdown.vue';
import PublicationCounters from '@/components/PublicationCounters.vue';
import PublicationOverviewChart from '@/components/PublicationOverviewChart.vue';
import ChannelObservationReport from '@/components/ChannelObservationReport.vue';
import PublicationReport from '@/components/PublicationReport.vue';
import { Button } from '@/components/ui/button';
import { rankedPublications, platformShares, counterNames, metricPeriods, platformNames, rangeLabel, signed } from '@/lib/analytics';
import type { AnalyticsFilters, Counter, MetricsReport, PublicationTimeline } from '@/types/analytics';
import type { ScheduledPost } from '@/types/content';

const quickPeriods = [7, 14, 30];
const props = defineProps<{ report: MetricsReport; detail?: boolean; scheduledPosts?: ScheduledPost[] }>();
const page = usePage();
const route = useRoute();
const filters = computed(() => props.report.filters);
type View = 'overview' | 'filters' | 'drill' | 'publication' | 'data' | 'coverage';
const params = computed(() => new URL(page.url, page.props.ziggy.url).searchParams);
const view = computed<View>(() => {
    const v = params.value.get('view');
    return v && ['filters', 'drill', 'publication', 'data', 'coverage'].includes(v) ? (v as View) : 'overview';
});
const filterProject = ref<number | null>(filters.value.project);
const project = computed(() => props.report.projects.find((p) => p.id === (view.value === 'filters' ? filterProject.value : filters.value.project)));
const selected = computed(() => {
    const key = params.value.get('publication');
    return key ? props.report.publications.find((p) => p.key === key) : props.report.publications[0];
});
const start = computed(() => Object.keys(props.report.daily)[0] ?? props.report.from);
const interval = computed(() => rangeLabel(start.value, props.report.to));
const period = computed(() => (filters.value.from ? undefined : metricPeriods.find((item) => item.days === filters.value.days)));
const names = counterNames;
const metric = computed(() => filters.value.metric);
const list = computed(() => rankedPublications(props.report.publications, metric.value));
const platforms = computed(() => platformShares(list.value, metric.value));
const bestPublications = computed(() => list.value.slice(0, 5));
const showGrowth = ref(false);
const scope = computed(() =>
    [
        project.value?.name ?? 'Все проекты',
        filters.value.platform ? platformNames[filters.value.platform] : null,
        period.value?.label ?? interval.value,
    ]
        .filter(Boolean)
        .join(' / '),
);
function url(v: View, patch: Partial<AnalyticsFilters> = {}, item?: PublicationTimeline, detail = props.detail) {
    return route(detail ? 'dashboard.analytics' : 'dashboard', {
        ...filters.value,
        ...patch,
        view: v === 'overview' ? undefined : v,
        publication: item?.key,
    });
}
function entry(label: string, key: Counter) {
    const growth = props.report.summaries[key];
    return {
        label,
        id: `counter-${key}`,
        value: props.report.totals[key],
        note: growth == null ? undefined : 'Измеренный прирост: ' + signed(growth),
        href: url('drill', { metric: key }),
    };
}
const dashboardCards = computed(() => Object.entries(names).map(([key, label]) => entry(label, key as Counter)));
</script>
<template>
    <ChannelObservationReport v-if="detail && view === 'overview' && report.channelReport" :report="report" :observed="report.channelReport" />
    <PublicationReport
        v-else-if="view !== 'overview' && view !== 'filters'"
        :view="view"
        :report="report"
        :selected="selected"
        :publication-key="params.get('publication')"
        :detail="detail"
        :interval="interval"
        :ranked="list"
    />
    <div v-else class="workspace-page analytics-screen" :data-view="view" :data-detail="detail || undefined">
        <header class="analytics-header">
            <Heading :title="detail ? 'Аналитика публикаций' : 'Обзор студии'" :description="detail && view === 'overview' ? scope : undefined" />
            <div v-if="view === 'overview'" class="header-actions">
                <div v-if="!detail" class="quick-periods" role="group" aria-label="Период">
                    <Button v-for="days in quickPeriods" :key="days" as-child size="sm" variant="outline">
                        <Link
                            :href="url('overview', { days, from: null, to: null })"
                            :only="['analytics']"
                            :aria-current="period?.days === days ? 'true' : undefined"
                            preserve-scroll
                            preserve-state
                            >{{ days }} дней</Link
                        >
                    </Button>
                </div>
                <Button as-child class="filters-link">
                    <Link :href="url('filters')">{{ detail ? 'Изменить фильтры' : 'Выбрать период' }}</Link>
                </Button>
            </div>
        </header>
        <template v-if="view === 'overview'">
            <section class="counter-section" aria-label="Показатели публикаций">
                <p v-if="detail" class="secondary">{{ interval }}</p>
                <PublicationCounters :items="dashboardCards" />
            </section>
            <div class="analytics-panels">
                <PublicationOverviewChart v-model="showGrowth" :report="report" :chart-period="period?.caption ?? interval" />
                <PublicationPlatformBreakdown
                    :platforms="platforms"
                    :publications="report.publications"
                    :filters="filters"
                    :detail="detail"
                    :coverage-href="url('coverage', {}, selected, true)"
                />
            </div>
            <div class="publication-panels" :class="{ single: !scheduledPosts }">
                <BestPublications
                    :publications="bestPublications"
                    :projects="report.projects"
                    :metric="metric"
                    :period="period?.caption ?? 'за период'"
                    :ranking-href="url('drill')"
                    :publication-href="(publication) => url('publication', {}, publication, true)"
                />
                <ScheduledPublications v-if="scheduledPosts" :posts="scheduledPosts" :projects="report.projects" />
            </div>
        </template>
        <div v-else class="analytics-columns">
            <PublicationMetricsFilter :report="report" :detail="detail" @select-project="filterProject = $event" />
            <aside class="studio-panel report-card">
                <ProjectArtwork v-if="project" :name="project.name" :cover="project.cover" />
                <h2>{{ project?.name ?? 'Все проекты' }}</h2>
                <small v-if="project">{{ project.is_clipping ? 'Клиппинг' : project.content_mode === 'series' ? 'Сериал' : 'Короткие видео' }}</small>
            </aside>
        </div>
    </div>
</template>
<style scoped>
.analytics-screen {
    gap: 20px;
}
.analytics-header {
    display: flex;
    align-items: start;
    justify-content: space-between;
    gap: 12px;
}
.analytics-header h1 {
    overflow-wrap: anywhere;
}
.analytics-screen:not([data-detail]) .analytics-header {
    align-items: center;
}
.header-actions,
.quick-periods {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
}
.header-actions {
    flex-shrink: 0;
    justify-content: flex-end;
}
.header-actions .filters-link {
    font-weight: 700;
}
.quick-periods [aria-current] {
    background: var(--accent);
    color: var(--ring);
    border-color: var(--ring);
}
.secondary,
.report-card small {
    display: block;
    color: var(--muted-foreground);
    font-size: 14px;
}
.counter-section .secondary {
    margin: 0 0 10px;
}
.analytics-panels {
    display: grid;
    grid-template-columns: minmax(0, 1.85fr) minmax(0, 1fr);
    gap: 16px;
}
.analytics-panels .studio-panel {
    min-height: 322px;
}
.analytics-panels h2,
.analytics-columns h2 {
    margin: 0 0 10px;
    font-size: 20px;
    font-weight: 700;
}
.platforms-panel {
    padding: 16px 24px;
}
.publication-panels {
    display: grid;
    grid-template-columns: minmax(0, 1.5fr) minmax(0, 1fr);
    gap: 16px;
}
.report-card > div {
    height: 112px;
    border-radius: 8px;
}
.analytics-screen[data-view='filters'] {
    padding-top: 18px;
    gap: 20px;
}
.analytics-columns {
    display: grid;
    grid-template-columns: minmax(0, 2.23fr) minmax(0, 1fr);
    gap: 16px;
    align-items: start;
}
.report-card {
    padding: 16px;
}
.report-card h2 {
    margin: 12px 0 4px;
}
.report-card small {
    margin: 10px 0 0;
}
@media (min-width: 1920px) {
    .analytics-panels,
    .publication-panels {
        grid-template-columns: minmax(0, 1.835fr) minmax(0, 1fr);
    }
}

@media (min-width: 1920px) {
    .analytics-panels,
    .counter-section,
    .publication-panels,
    .analytics-columns {
        max-width: 1440px;
        width: 100%;
    }
}
@media (min-width: 768px) and (max-width: 1099px) {
    .analytics-panels {
        grid-template-columns: 1fr;
    }
    .analytics-panels .platforms-panel {
        min-height: 247px;
    }
}
@media (max-width: 1099px) {
    .analytics-columns {
        grid-template-columns: 1fr;
    }
    .report-card {
        display: none;
    }
    .analytics-header {
        display: grid;
        justify-content: start;
    }
    .header-actions {
        justify-content: flex-start;
    }
    .publication-panels {
        grid-template-columns: minmax(0, 1.3fr) minmax(0, 1fr);
    }
}
@media (max-width: 899px) {
    .publication-panels {
        grid-template-columns: minmax(0, 1fr);
    }
}
.publication-panels.single {
    grid-template-columns: minmax(0, 1fr);
}
@media (max-width: 767px) {
    .analytics-panels {
        grid-template-columns: 1fr;
    }
    .analytics-panels .studio-panel {
        min-height: 0;
    }
    .analytics-header {
        gap: 14px;
    }
    .platforms-panel {
        padding: 16px;
    }
    .analytics-screen {
        gap: 18px;
    }
}
</style>
