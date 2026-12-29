<script setup lang="ts">
import ProjectArtwork from '@/components/projects/ProjectArtwork.vue';
import PageLinks from '@/components/series/PageLinks.vue';
import SeriesPage from '@/components/series/SeriesPage.vue';
import StateRibbon from '@/components/series/StateRibbon.vue';
import StatusBadge from '@/components/series/StatusBadge.vue';
import { Button } from '@/components/ui/button';
import { useRoute } from '@/composables/useRoute';
import { formatCount } from '@/lib/formatCount';
import { seriesState } from '@/lib/seriesStates';
import type { PaginatedResource } from '@/types/content';
import type { SeriesSummary } from '@/types/series';
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps<{
    series: PaginatedResource<SeriesSummary>;
    filters: { active: boolean; state?: 'work' | 'ready' | null };
    archiveCount: number;
}>();
const route = useRoute();
const cards = computed(() => props.series.data.map((item) => ({ item, status: seriesState(item, item.episode_states) })));
/** Фильтр по готовности работает на сервере, до разбивки на страницы. */
const tabs = computed(() => {
    const { active, state } = props.filters;
    if (state === undefined) {
        return [
            { label: 'Все', href: route('series.index'), current: !active },
            { label: 'Активные', href: route('series.index', { active: 1 }), current: active },
        ];
    }
    return [
        { label: 'Все', href: route('series.index'), current: !state && !active },
        { label: 'В работе', href: route('series.index', { state: 'work' }), current: state === 'work' },
        { label: 'Готовые', href: route('series.index', { state: 'ready' }), current: state === 'ready' },
    ];
});
const filtered = computed(() => props.filters.active || !!props.filters.state);
const showArchive = computed(() => props.archiveCount > 0 && !filtered.value && props.series.meta.current_page === 1);
</script>

<template>
    <SeriesPage title="Сериалы">
        <div class="heading-row">
            <h1 class="heading-text">Сериалы</h1>
            <Button as-child class="h-11"><Link :href="route('projects.create', { format: 'series' })">Создать сериал</Link></Button>
        </div>
        <nav class="choices tabs" aria-label="Фильтр сериалов">
            <Link
                v-for="tab in tabs"
                :key="tab.label"
                class="choice"
                :href="tab.href"
                :aria-current="tab.current ? 'true' : undefined"
                preserve-scroll
                replace
                >{{ tab.label }}</Link
            >
        </nav>
        <ul v-if="cards.length || showArchive" class="catalog">
            <li v-for="{ item, status } in cards" :key="item.id">
                <Link class="card" :href="route('series.show', { project: item.project_id, series: item.id })">
                    <ProjectArtwork class="card-cover" :name="item.name" :cover="item.project?.cover" />
                    <div class="card-text">
                        <h2 class="card-title">{{ item.name }}</h2>
                        <StatusBadge v-bind="status" />
                        <StateRibbon v-if="item.episode_states?.length" :states="item.episode_states" />
                    </div>
                </Link>
            </li>
            <li v-if="showArchive">
                <Link class="card" :href="route('series.archive.index')">
                    <ProjectArtwork class="card-cover" name="Архив" />
                    <div class="card-text">
                        <h2 class="card-title">Архив</h2>
                        <p class="text-muted-foreground text-sm">{{ formatCount(archiveCount, 'генерация', 'генерации', 'генераций') }}</p>
                    </div>
                </Link>
            </li>
        </ul>
        <div v-else class="empty-box">
            <h2>{{ filtered ? 'Здесь пока пусто' : 'Сериалов пока нет' }}</h2>
            <p>{{ filtered ? 'Под этот фильтр не подходит ни один сериал.' : 'Создайте первый сериал, и он появится здесь.' }}</p>
            <Link v-if="filtered" class="text-link" :href="route('series.index')">Показать все</Link>
        </div>
        <PageLinks label="Страницы сериалов" :page="series" />
    </SeriesPage>
</template>

<style scoped>
.tabs {
    margin: 16px 0 24px;
}
.catalog {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 16px;
}
.card {
    display: block;
    overflow: hidden;
    height: 100%;
    border: 1px solid var(--border);
    border-radius: 12px;
    background: var(--card);
}
.card:hover {
    border-color: var(--ring);
}
.card-cover {
    width: 100%;
    aspect-ratio: 1.85;
}
.card-text {
    display: grid;
    gap: 10px;
    padding: 14px 16px 20px;
}
.card-title {
    overflow-wrap: anywhere;
}
@media (max-width: 1099px) {
    .catalog {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}
@media (max-width: 699px) {
    .tabs {
        margin: 12px 0 20px;
    }
    .catalog {
        grid-template-columns: minmax(0, 1fr);
    }
}
</style>
