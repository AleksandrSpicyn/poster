<script setup lang="ts">
import AppLogo from '@/components/AppLogo.vue';
import type { SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useRoute } from '@/composables/useRoute';

defineProps<{ workspaceLink?: boolean; showSiteIcon?: boolean }>();
const route = useRoute();
const page = usePage<SharedData>();
const user = computed(() => page.props.auth.user);
</script>
<template>
    <header class="access-header">
        <Link :href="route('home')" aria-label="Poster — на главную" class="brand">
            <template v-if="showSiteIcon"><img src="/favicon.svg" alt="" width="30" height="30" />Poster</template>
            <AppLogo v-else />
        </Link>
        <Link v-if="workspaceLink" :href="route(user ? 'dashboard' : 'login')" class="workspace-link">
            {{ user ? 'Моя студия' : 'Войти' }}
        </Link>
    </header>
</template>
<style scoped>
.access-header {
    height: 71px;
    display: flex;
    align-items: center;
    border-bottom: 1px solid var(--border);
}
.brand {
    display: inline-flex;
    align-items: center;
    gap: 10px;
    font-size: 23px;
    font-weight: 700;
}
.brand :deep(.studio-brand strong) {
    transform: translate(-2px, -3px);
}
.brand :deep(.studio-brand-mark i) {
    height: 21px;
}
.workspace-link {
    margin-left: auto;
    display: inline-flex;
    align-items: center;
    min-height: 44px;
    padding: 0 15.5px;
    transform: translate(1px, 1px);
    background: var(--card);
    border: 1px solid var(--input);
    border-radius: 10px;
    font-size: 14px;
    font-weight: 700;
}
a:focus-visible {
    outline: 2px solid var(--ring);
    outline-offset: 3px;
}
</style>
