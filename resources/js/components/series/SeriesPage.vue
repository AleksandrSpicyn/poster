<script setup lang="ts">
import '../../../css/series.css';
import AppLayout from '@/layouts/AppLayout.vue';
import type { BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/vue3';

defineProps<{ title: string; back?: BreadcrumbItem }>();
</script>

<template>
    <AppLayout series-header :back="back">
        <Head :title="title" />
        <div class="workspace-page series-page"><slot /></div>
    </AppLayout>
</template>
