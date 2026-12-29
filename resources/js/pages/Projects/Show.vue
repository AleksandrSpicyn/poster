<script setup lang="ts">
import ClipLibrary from '@/components/projects/ClipLibrary.vue';
import Heading from '@/components/Heading.vue';
import ProjectNotice from '@/components/projects/ProjectNotice.vue';
import { Button } from '@/components/ui/button';
import { useListFilters } from '@/composables/useListFilters';
import AppLayout from '@/layouts/AppLayout.vue';
import type { BreadcrumbItem } from '@/types';
import type { ProjectPageProps } from '@/types/projects';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useRoute } from '@/composables/useRoute';

/** Библиотека клипов проекта клиппинга. Сериалы и короткие ролики открываются в своих разделах. */
const route = useRoute();
const page = usePage<ProjectPageProps>();
const { filters, loading, error, applyFilters, changePage, refresh } = useListFilters(
    'projects.show',
    () => ({
        sort: page.props.filters.sort,
        active: Number(!!page.props.filters.active),
        perPage: page.props.opusClips?.meta.per_page ?? 10,
        page: page.props.opusClips?.meta.current_page ?? 1,
    }),
    () => ({ project: page.props.project.id }),
);
const viewingClip = ref(false);
const breadcrumbs = computed<BreadcrumbItem[]>(() => [
    { title: 'Источники', href: route('clipping.index') },
    { title: page.props.project.name, href: route('projects.show', page.props.project.id) },
    ...(viewingClip.value ? [{ title: 'Библиотека клипов', href: '#clips' }] : []),
]);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="page.props.project.name" />
        <div class="workspace-page" :class="viewingClip ? 'selected-clip' : 'clip-project-page'">
            <ProjectNotice />
            <div v-if="!viewingClip" class="flex flex-col items-start justify-between gap-3 min-[1100px]:flex-row">
                <div class="w-full min-w-0 flex-1 [&_h1]:break-words">
                    <Heading title="Библиотека клипов" :description="page.props.project.name + ' / Источники и клипы'" />
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button as-child variant="outline" class="h-11"
                        ><Link :href="route('projects.edit', page.props.project.id)">Открыть настройки</Link></Button
                    >
                    <Button as-child class="h-11 shrink-0"><Link :href="route('clipping.index')">Импортировать</Link></Button>
                </div>
            </div>

            <section v-if="page.props.opusClips" aria-label="Библиотека клипов" class="space-y-4">
                <ClipLibrary
                    :clips="page.props.opusClips"
                    :project="page.props.project"
                    :loading="loading"
                    :error="error"
                    :active="!!page.props.filters.active"
                    @select="viewingClip = $event"
                    @active="
                        filters.active = Number(!filters.active);
                        applyFilters();
                    "
                    @reset="
                        filters.active = 0;
                        applyFilters();
                    "
                    @page="changePage"
                    @refresh="refresh"
                />
            </section>
        </div>
    </AppLayout>
</template>

<style scoped>
@media (min-width: 1100px) {
    :global([data-slot='sidebar-inset']:has(.selected-clip)) {
        --clip-gutter: clamp(28px, 4vw, 64px);
        --studio-content-width: calc(100% - 2 * var(--clip-gutter));
        --studio-content-max: calc(1360px - 2 * var(--clip-gutter));
    }
}
@media (min-width: 1920px) {
    :global([data-slot='sidebar-inset']:has(.selected-clip)) {
        --studio-content-max: calc(1568px - 2 * var(--clip-gutter));
    }
}
.selected-clip {
    padding-block-start: 32px;
    gap: 14px;
}
@media (max-width: 767px) {
    .clip-project-page {
        padding-top: 16px;
    }
    .selected-clip {
        padding-block-start: 20px;
        gap: 13px;
    }
}
</style>
