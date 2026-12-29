<script setup lang="ts">
import type { PaginatedResource } from '@/types/content';
import { Link } from '@inertiajs/vue3';

defineProps<{ label: string; page: Pick<PaginatedResource<unknown>, 'links' | 'meta'> }>();
</script>

<template>
    <nav v-if="page.meta.last_page > 1" class="page-links" :aria-label="label">
        <Link v-if="page.links.prev" class="text-link" :href="page.links.prev" preserve-scroll>Предыдущая страница</Link>
        <span class="note">{{ page.meta.current_page }} из {{ page.meta.last_page }}</span>
        <Link v-if="page.links.next" class="text-link" :href="page.links.next" preserve-scroll>Следующая страница</Link>
    </nav>
</template>

<style scoped>
.page-links {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 20px;
    margin-top: 20px;
}
</style>
