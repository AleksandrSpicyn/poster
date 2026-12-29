import { useRoute } from '@/composables/useRoute';
import type { NavItem, SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { Clapperboard, createLucideIcon, CreditCard, Film, GlobeLock, Handshake, ListOrdered, Logs, Radio, Scissors, Send } from '@lucide/vue';
import { computed } from 'vue';

const StudioOverviewIcon = createLucideIcon({
    name: 'studio-overview',
    size: 24,
    node: [['path', { d: 'M2 19v-8h5v8m2 0V3h6v16m2 0V7h5v12', 'stroke-linecap': 'butt', 'stroke-linejoin': 'miter' }]],
});

export function useNavigation() {
    const route = useRoute();
    const page = usePage<SharedData & { project?: { content_mode: string } | null }>();
    const main = computed<NavItem[]>(() => {
        const items: NavItem[] = [
            { title: 'Обзор', href: route('dashboard', undefined, false), icon: StudioOverviewIcon },
            ...(page.props.auth.can_manage_series ? [{ title: 'Сериалы', href: route('series.index', undefined, false), icon: Film }] : []),
            { title: 'Генерации', href: route('prompts', undefined, false), icon: Clapperboard },
            { title: 'Публикации', href: route('posts', undefined, false), icon: Send },
            ...(page.props.auth.can_manage_channels ? [{ title: 'Каналы', href: route('channels.index', undefined, false), icon: Radio }] : []),
            { title: 'Подписка', href: route('billing.show', undefined, false), icon: CreditCard },
            { title: 'Источники', href: route('clipping.index', undefined, false), icon: Scissors },
        ];
        const url = new URL(page.url, page.props.ziggy.url);
        const path = url.pathname;
        const seriesSettings =
            ['Projects/Form', 'Projects/Cover'].includes(page.component) &&
            (page.props.project ? page.props.project.content_mode === 'series' : url.searchParams.get('format') === 'series');
        let section = path;
        if (seriesSettings || path.startsWith('/series-assemblies/') || /^\/projects\/\d+\/series(?:\/|$)/.test(path)) {
            section = route('series.index', undefined, false);
        } else if (page.component === 'Projects/Show') {
            section = route('clipping.index', undefined, false);
        } else if (path.startsWith('/projects/')) {
            section = route('prompts', undefined, false);
        }
        return items.map((item) => ({ ...item, isActive: section === item.href || section.startsWith(item.href + '/') }));
    });
    const adminLinks = computed<NavItem[]>(() =>
        page.props.auth.can_view_logs
            ? [
                  { title: 'Logs', href: route('log-viewer.index'), icon: Logs },
                  ...(page.props.auth.can_view_queues ? [{ title: 'Horizon', href: route('horizon.index'), icon: ListOrdered }] : []),
                  { title: 'Privacy Policy', href: route('policy'), icon: GlobeLock },
                  { title: 'Terms of Service', href: route('terms'), icon: Handshake },
              ]
            : [],
    );
    return { main, adminLinks };
}
