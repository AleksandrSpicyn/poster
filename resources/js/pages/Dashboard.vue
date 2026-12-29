<script setup lang="ts">
import forest from '../../assets/studio/forest-courier.webp';
import { Button } from '@/components/ui/button';
import { Circle } from '@lucide/vue';
import Heading from '@/components/Heading.vue';
import PublicationMetrics from '@/components/PublicationMetrics.vue';
import type { MetricsReport } from '@/types/analytics';
import AppLayout from '@/layouts/AppLayout.vue';
import type { DashboardPageProps } from '@/types/content';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useRoute } from '@/composables/useRoute';

const route = useRoute();
const page = usePage<DashboardPageProps & { analytics: MetricsReport }>();
const canManageSeries = computed(() => page.props.auth.can_manage_series);
const createHref = computed(() => route('projects.create', canManageSeries.value ? { format: 'series' } : undefined));
</script>

<template>
    <AppLayout>
        <Head title="Обзор студии" />
        <div v-if="!page.props.analytics.projects.length" class="workspace-page first-workspace">
            <header class="first-header">
                <Heading title="Первый вход" :description="canManageSeries ? 'В студии пока нет сериалов' : 'В студии пока нет проектов'" />
                <Button as-child class="h-11"
                    ><Link :href="createHref">{{ canManageSeries ? 'Создать первый сериал' : 'Создать первый проект' }}</Link></Button
                >
            </header>
            <section class="grid items-start gap-4 md:grid-cols-[min(34%,400px)_minmax(0,1fr)]" aria-label="Первый выпуск">
                <img :src="forest" alt="" class="first-cover w-full rounded-xl object-cover" />
                <div>
                    <h2 class="mb-4 text-xl font-bold">Первый выпуск</h2>
                    <div class="first-steps">
                        <Link v-if="page.props.auth.can_manage_channels" :href="route('channels.create')"
                            ><Circle aria-hidden="true" />Подключить канал</Link
                        >
                        <Link :href="createHref"><Circle aria-hidden="true" />{{ canManageSeries ? 'Создать сериал' : 'Создать проект' }}</Link>
                    </div>
                </div>
            </section>
        </div>
        <PublicationMetrics v-else :report="page.props.analytics" :scheduled-posts="page.props.scheduledPosts" />
    </AppLayout>
</template>

<style scoped>
.first-workspace {
    gap: 26px;
}
.first-header [data-slot='button'] {
    font-weight: 700;
}
.first-header {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    align-items: flex-start;
    gap: 12px;
}
.first-cover {
    height: 394px;
}
.first-steps {
    display: grid;
    gap: 11px;
}
.first-steps a {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 16px;
    min-height: 56px;
    border: 1px solid var(--border);
    border-radius: 10px;
    background: var(--card);
    font-size: 14px;
}
.first-steps a:first-child {
    color: var(--sidebar-accent-foreground);
}
.first-steps svg {
    width: 16px;
    height: 16px;
}
@media (min-width: 768px) and (max-width: 1099px) {
    .first-workspace {
        gap: 28px;
    }
}
@media (max-width: 1099px) {
    .first-header {
        flex-direction: column;
    }
}
@media (max-width: 767px) {
    .first-workspace {
        gap: 27px;
    }
    .first-workspace section {
        row-gap: 21px;
    }
    .first-workspace h2 {
        margin-bottom: 19px;
    }
    .first-cover {
        height: 210px;
    }
}
@media (max-width: 767px) {
    .workspace-page {
        padding-block-start: 16px;
    }
}
</style>
