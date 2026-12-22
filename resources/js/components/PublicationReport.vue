<script setup lang="ts">
import { computed, nextTick } from 'vue';
import { Link } from '@inertiajs/vue3';
import Heading from '@/components/Heading.vue';
import PublicationMetricChart from '@/components/PublicationMetricChart.vue';
import { Button } from '@/components/ui/button';
import { useRoute } from '@/composables/useRoute';
import {
    amount,
    counterNames,
    dateLabel,
    measuredPoints,
    observationLabel,
    platformNames,
    publicationDays,
    rangeLabel,
    signed,
    spansMultipleDays,
} from '@/lib/analytics';
import type { MetricsReport, PublicationTimeline } from '@/types/analytics';

const tabs = { publication: 'Динамика', data: 'По дням', coverage: 'Сбор данных' };
type ReportView = 'drill' | keyof typeof tabs;
const props = defineProps<{
    report: MetricsReport;
    ranked: PublicationTimeline[];
    selected?: PublicationTimeline;
    publicationKey: string | null;
    view: ReportView;
    detail: boolean;
    interval: string;
}>();
const route = useRoute();

const filters = computed(() => props.report.filters);
const metric = computed(() => filters.value.metric);
const ranking = computed(() => props.view === 'drill');
const publication = computed(() => (ranking.value ? undefined : props.selected));
const platform = computed(() => publication.value?.platform ?? filters.value.platform);
const projects = computed(() => new Map(props.report.projects.map((item) => [item.id, item])));
const project = computed(() => {
    const id = publication.value?.projectId ?? filters.value.project;
    return id === null ? undefined : projects.value.get(id);
});
function itemContext(item: PublicationTimeline) {
    const name = !filters.value.project && item.projectId ? projects.value.get(item.projectId)?.name : null;
    return [platformNames[item.platform] ?? item.platform, item.channelName, name].filter(Boolean).join(' · ');
}
const context = computed(() => {
    const channel = publication.value?.channelName ?? props.report.channels.find((item) => item.id === filters.value.channel)?.name;
    const format = project.value?.is_clipping
        ? 'Клиппинг'
        : (project.value?.content_mode ?? filters.value.format) === 'series'
          ? 'Сериал'
          : project.value || filters.value.format === 'short'
            ? 'Короткие видео'
            : null;
    return [project.value?.name ?? 'Все проекты', format, channel].filter(Boolean).join(' · ');
});
const days = computed(() => publicationDays(Object.keys(props.report.daily), publication.value));
const observed = computed(() => measuredPoints(days.value));
const last = computed(() => observed.value.at(-1));
const series = computed(() => Object.fromEntries(days.value.map((day) => [day.date, day.value])));
const gaps = computed(() => publication.value?.intervals.filter(spansMultipleDays) ?? []);
const collected = computed(() => props.report.coverage.filter((channel) => channel.state === 'collected').length);
const explanations: Record<string, string> = {
    partial: 'Площадка вернула только часть показателей. Для остальных значений данных нет.',
    no_data: 'За время сбора площадка не вернула доступных наблюдений.',
    no_permission: 'Подключите канал с разрешением на чтение статистики.',
    unsupported: 'Для этой площадки автоматический сбор статистики пока недоступен.',
    temporary_error: 'Последняя попытка сбора завершилась ошибкой. В отчёт попадают только сохранённые наблюдения.',
    rate_limited: 'Площадка временно ограничила число запросов к каналу.',
};
function url(view?: ReportView, counter = metric.value, item?: PublicationTimeline) {
    const key = item?.key ?? publication.value?.key ?? props.publicationKey;
    return route(props.detail || item ? 'dashboard.analytics' : 'dashboard', {
        ...filters.value,
        metric: counter,
        view,
        publication: view && view !== 'drill' ? key : undefined,
    });
}
function focusAfterVisit(selector: string) {
    void nextTick(() => document.querySelector<HTMLElement>(selector)?.focus());
}
</script>

<template>
    <div class="workspace-page publication-report" :data-view="view">
        <header class="grid min-w-0 gap-4">
            <Heading
                :title="ranking ? 'Публикации' : publication?.title || (view === 'coverage' ? 'Сбор данных' : 'Отчёт ролика')"
                :description="context"
            />
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="muted flex flex-wrap items-center gap-2">
                    <span class="pill">{{ platform ? (platformNames[platform] ?? platform) : 'Все площадки' }}</span>
                    <span>{{ interval }} · UTC</span>
                </div>
                <nav aria-label="Показатель" class="metrics flex flex-wrap gap-2">
                    <Button v-for="(name, key) in counterNames" :key="key" as-child variant="outline">
                        <Link
                            :href="url(view, key)"
                            :aria-current="key === metric ? 'page' : undefined"
                            @success="focusAfterVisit('.publication-report .metrics [aria-current]')"
                            >{{ name }}</Link
                        >
                    </Button>
                </nav>
            </div>
        </header>
        <template v-if="ranking">
            <section class="studio-panel">
                <h2>{{ counterNames[metric] }}</h2>
                <strong class="value">{{ amount(report.totals[metric]) }}</strong>
                <p class="muted">Публикаций с наблюдениями · {{ amount(ranked.length) }}</p>
            </section>
            <section class="studio-panel">
                <h2>Рейтинг публикаций</h2>
                <ol v-if="ranked.length" class="mt-3">
                    <li v-for="(item, index) in ranked" :key="item.key">
                        <Link class="rank-row" :href="url('publication', metric, item)">
                            <span class="pill rank">{{ index + 1 }}</span>
                            <span>
                                <strong>{{ item.title }}</strong>
                                <span class="muted block">{{ itemContext(item) }}</span>
                            </span>
                            <span class="text-right tabular-nums">
                                <strong>{{ amount(item.latest[metric]) }}</strong>
                                <span v-if="item.change != null" class="muted block"
                                    ><span class="sr-only">Прирост </span>{{ signed(item.change) }}</span
                                >
                            </span>
                        </Link>
                    </li>
                </ol>
                <p v-else class="muted mt-3">За выбранный период нет наблюдений по этому показателю.</p>
            </section>
            <Link class="back" :href="url() + '#counter-' + metric" @success="focusAfterVisit('#counter-' + metric)">← Вернуться к счётчику</Link>
        </template>
        <template v-else>
            <nav class="workspace-tabs report-tabs border-b pb-3" aria-label="Отчёт ролика">
                <Link
                    v-for="(name, key) in tabs"
                    :key="key"
                    :aria-current="view === key ? 'page' : undefined"
                    :href="url(key)"
                    @success="focusAfterVisit('.report-tabs [aria-current]')"
                    >{{ name }}</Link
                >
            </nav>
            <section v-if="view === 'coverage'" class="studio-panel">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2>Каналы в выборке</h2>
                    <span v-if="report.coverage.length" class="pill">Полные данные · {{ collected }} из {{ report.coverage.length }}</span>
                </div>
                <ul v-if="report.coverage.length" class="mt-3">
                    <li v-for="channel in report.coverage" :key="channel.id" class="border-t py-3">
                        <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                            <div class="min-w-0">
                                <Link
                                    class="inline-flex min-h-11 items-center font-bold hover:underline"
                                    :href="route('dashboard.analytics', { ...filters, channel: channel.id })"
                                    >{{ channel.name }} · {{ platformNames[channel.platform] ?? channel.platform }}</Link
                                >
                                <p v-if="channel.last_success_at" class="muted">
                                    Последний успешный сбор ·
                                    {{
                                        dateLabel(channel.last_success_at, {
                                            day: 'numeric',
                                            month: 'short',
                                            year: 'numeric',
                                            hour: '2-digit',
                                            minute: '2-digit',
                                        })
                                    }}
                                    UTC
                                </p>
                            </div>
                            <span v-if="channel.state === 'collected'" class="pill">{{ channel.status }}</span>
                            <details v-else-if="channel.state && explanations[channel.state]" class="issue" :data-state="channel.state">
                                <summary>{{ channel.status }}</summary>
                                <p class="muted">{{ explanations[channel.state] }}</p>
                            </details>
                            <span v-else class="muted">{{ channel.status }}</span>
                        </div>
                    </li>
                </ul>
                <p v-else class="muted mt-3">В этой выборке нет каналов.</p>
            </section>
            <p v-else-if="!publication" class="studio-panel">За выбранный период публикация недоступна.</p>
            <section v-else-if="view === 'publication'" class="studio-panel">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2>{{ counterNames[metric] }}</h2>
                    <a v-if="publication.url" class="back" :href="publication.url" target="_blank" rel="noopener noreferrer">Открыть на площадке ↗</a>
                </div>
                <template v-if="last">
                    <strong class="value">{{ amount(last.value) }}</strong>
                    <p class="muted">
                        Последнее наблюдение ·
                        <span class="whitespace-nowrap">{{ dateLabel(last.date, { day: 'numeric', month: 'long', year: 'numeric' }) }}</span>
                    </p>
                </template>
                <PublicationMetricChart snapshots :values="series" :label="counterNames[metric] + ' по наблюдениям'" />
                <details class="mt-4 border-t">
                    <summary>Наблюдения и пропуски</summary>
                    <p class="muted">
                        Наблюдения API · {{ observed.length }} из {{ days.length }} дат. Линия соединяет фактические замеры. В пропущенные дни
                        значения неизвестны.
                    </p>
                    <p v-for="gap in gaps" :key="gap.to" class="mt-2">
                        {{ rangeLabel(gap.from, gap.to) }} · {{ signed(gap.change) }} за интервал. Разбивка по дням неизвестна.
                    </p>
                    <Link class="back" :href="url('data')">Все наблюдения по дням</Link>
                </details>
            </section>
            <section v-else class="studio-panel">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2>Наблюдения по дням</h2>
                    <span class="muted">{{ observed.length }} из {{ days.length }} дат</span>
                </div>
                <table class="mt-3 w-full table-fixed text-left text-sm tabular-nums">
                    <thead>
                        <tr>
                            <th scope="col" class="w-2/5">Дата</th>
                            <th scope="col">{{ counterNames[metric] }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="day in days" :key="day.date">
                            <th scope="row" class="font-normal">{{ dateLabel(day.date, { day: '2-digit', month: '2-digit', year: 'numeric' }) }}</th>
                            <td :class="{ muted: day.value === null }">{{ observationLabel(day) }}</td>
                        </tr>
                    </tbody>
                </table>
                <details class="mt-3">
                    <summary>Показать график</summary>
                    <PublicationMetricChart snapshots :values="series" :label="counterNames[metric] + ' по наблюдениям'" />
                </details>
            </section>
            <Link class="back" :href="url('drill')">← К публикациям</Link>
        </template>
    </div>
</template>
<style scoped>
.publication-report {
    max-width: 1100px;
    gap: 16px;
    overflow-wrap: anywhere;
    container-type: inline-size;
}
.publication-report :deep(h1) {
    line-height: 1.14;
    letter-spacing: -0.035em;
}
.publication-report h2 {
    margin: 0;
    letter-spacing: -0.025em;
}
.muted {
    color: var(--muted-foreground);
    font-size: 14px;
}
.pill,
.metrics a[aria-current] {
    background: var(--sidebar-accent);
    color: var(--sidebar-accent-foreground);
}
.pill {
    display: inline-block;
    border-radius: 8px;
    padding: 5px 10px;
    font-size: 13px;
}
.value {
    display: block;
    font-size: clamp(32px, 6cqi, 46px);
    font-weight: 750;
    line-height: 1.12;
    letter-spacing: -0.05em;
    margin: 6px 0;
    font-variant-numeric: tabular-nums;
}
.rank-row {
    display: grid;
    grid-template-columns: auto minmax(0, 1fr) fit-content(38%);
    align-items: center;
    gap: 12px;
    padding: 14px 0;
    border-top: 1px solid var(--border);
}
.rank-row:hover strong:first-child {
    text-decoration: underline;
}
.rank {
    min-width: 34px;
    min-height: 34px;
    display: grid;
    place-items: center;
    font-variant-numeric: tabular-nums;
}
.report-tabs a:not([aria-current]) {
    background: transparent;
}
.report-tabs a:hover {
    background: var(--accent);
}
.back,
summary {
    min-height: 44px;
    align-content: center;
    cursor: pointer;
    font-size: 14px;
}
.back {
    display: inline-flex;
    align-items: center;
    width: fit-content;
    text-decoration: underline;
    text-underline-offset: 4px;
}
.issue {
    max-width: min(100%, 24rem);
    font-size: 14px;
}
.issue summary {
    color: var(--warning);
    font-weight: 600;
}
.issue[data-state='no_permission'] summary {
    color: var(--destructive);
}
.publication-report :deep(.chart-plot) {
    height: clamp(165px, 26cqi, 220px);
}
.publication-report :deep(.metric-chart) {
    margin: 18px 0 10px;
    padding-inline: 58px 20px;
}
th,
td {
    padding: 12px 0;
    border-bottom: 1px solid var(--border);
}
tr > :last-child {
    text-align: right;
}
@container (max-width: 34rem) {
    .metrics {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        width: 100%;
    }
    .metrics a,
    .report-tabs a {
        padding-inline: 8px;
    }
    .report-tabs {
        gap: 4px;
    }
    .rank-row {
        gap: 8px;
    }
    .publication-report :deep(.chart-labels span:nth-child(even):not(:last-child)),
    .publication-report :deep(.chart-labels span:nth-last-child(2):not(:first-child)) {
        display: none;
    }
}
@container (max-width: 21rem) {
    .report-tabs a {
        font-size: 13px;
        padding-inline: 5px;
    }
}
</style>
