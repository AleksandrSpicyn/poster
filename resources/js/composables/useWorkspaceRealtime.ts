import { useRoute } from '@/composables/useRoute';
import { csrfHeaders } from '@/lib/api/csrf';
import type { WorkspacePageProps } from '@/types';
import { router, usePage } from '@inertiajs/vue3';
import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { onMounted, onUnmounted, ref } from 'vue';

const liveProps: Record<string, string[]> = {
    'Billing/Workspace': ['sources', 'history'],
    PublicationAnalytics: ['analytics'],
    Dashboard: ['analytics', 'scheduledPosts', 'stats', 'recentPrompts', 'recentPosts'],
    'Projects/Show': ['project', 'opusClips'],
    'Series/Index': ['series'],
    'Series/Show': ['project', 'series', 'characters', 'episodes', 'episodeList'],
    'Characters/Show': ['character', 'revisions', 'series', 'episodesCount'],
    'SeriesAssemblies/Create': ['series', 'parameters'],
    'SeriesAssemblies/Show': ['assembly', 'series', 'release_started', 'parameters'],
    'Episodes/Show': ['navigation', 'episode', 'assemblies', 'publications', 'series'],
    Prompts: ['prompts'],
    Posts: ['posts', 'requests', 'destinations'],
    'Channels/Index': ['channels'],
};

const affectedProps: Record<string, string[]> = {
    GenerationBalance: ['balance', 'sources', 'history'],
    Project: ['parameters', 'project', 'prompts', 'series', 'channels', 'destinations'],
    OpusClipMetric: ['analytics', 'opusClips'],
    PublicationObservation: ['analytics'],
    Channel: ['analytics', 'channels', 'project', 'destinations', 'requests', 'posts', 'recentPosts', 'scheduledPosts'],
    Prompt: ['prompts', 'project', 'stats', 'recentPrompts', 'episode', 'assemblies', 'episodeList'],
    Post: ['posts', 'recentPosts', 'scheduledPosts', 'stats', 'requests', 'project', 'publications'],
    Series: ['parameters', 'series', 'project', 'episodes', 'release_started'],
    Character: ['characters', 'character', 'series'],
    CharacterRevision: ['revisions', 'characters', 'character', 'series'],
    Episode: ['navigation', 'parameters', 'episode', 'episodes', 'episodeList', 'series', 'assemblies'],
    EpisodeRevision: ['episode', 'episodes', 'episodeList', 'assemblies', 'series', 'episodesCount'],
    Shot: ['episodeList', 'episode', 'assemblies'],
    Scene: ['episodeList', 'episode'],
    GenerationOperation: ['episode', 'episodeList', 'prompts', 'recentPrompts'],
    EpisodeAssembly: ['parameters', 'assemblies', 'episode', 'episodes', 'episodeList', 'series', 'publications'],
    SeriesAssembly: ['assembly', 'series', 'assemblies', 'project'],
    PublicationRequest: ['scheduledPosts', 'publications', 'requests', 'series', 'episode', 'project', 'release_started'],
    ProductionRun: ['project', 'series', 'episode', 'episodes'],
};

export function useWorkspaceRealtime() {
    const page = usePage<WorkspacePageProps>();
    const route = useRoute();
    const connected = ref(false);
    const enabled = page.props.realtime.enabled;
    let echo: Echo<'reverb'> | null = null;
    let timer: ReturnType<typeof setTimeout> | undefined;
    let fallback: ReturnType<typeof setInterval> | undefined;
    const activeVisits = new Set<string>();
    const pending = new Set<string>();
    let disposed = false;
    const unsubscribe: (() => void)[] = [];

    function currentProps() {
        return ['balance', ...(liveProps[page.component] ?? [])];
    }

    function queueRefresh(props: string[]) {
        if (disposed) return;
        for (const prop of props) pending.add(prop);
        if (!pending.size) return;
        clearTimeout(timer);
        timer = setTimeout(() => {
            if (activeVisits.size || document.hidden || disposed) return;
            const only = currentProps().filter((prop) => pending.has(prop));
            pending.clear();
            if (only.length) {
                router.reload({
                    only,
                    preserveErrors: true,
                    replace: true,
                    onBeforeUpdate(response) {
                        const current = window.location;
                        const incoming = new URL(response.url, current.href);
                        if (incoming.pathname === current.pathname && incoming.search === current.search) {
                            response.url = current.pathname + current.search + current.hash;
                        }
                    },
                });
            }
        }, 400);
    }

    function refresh() {
        queueRefresh(currentProps());
    }

    function visible() {
        if (!document.hidden) refresh();
    }

    onMounted(() => {
        unsubscribe.push(
            router.on('start', ({ detail }) => {
                activeVisits.add(detail.visit.id);
            }),
            router.on('finish', ({ detail }) => {
                activeVisits.delete(detail.visit.id);
                if (!activeVisits.size && pending.size) queueRefresh([]);
            }),
        );
        document.addEventListener('visibilitychange', visible);
        fallback = setInterval(() => {
            if (!connected.value) refresh();
        }, 30000);

        if (!enabled || !page.props.realtime.key) return;

        const client = new Pusher(page.props.realtime.key, {
            cluster: '',
            wsHost: window.location.hostname,
            wsPort: Number(window.location.port) || 80,
            wssPort: Number(window.location.port) || 443,
            forceTLS: window.location.protocol === 'https:',
            enabledTransports: ['ws', 'wss'],
            channelAuthorization: {
                endpoint: route('broadcasting.auth'),
                transport: 'ajax',
                headersProvider: csrfHeaders,
            },
        });
        echo = new Echo({ broadcaster: 'reverb', client });
        const versions = new Map<string, number>();
        client.connection.bind('state_change', ({ current }: { current: string }) => {
            if (current !== 'connected') connected.value = false;
        });

        echo.private(`workspace.${page.props.auth.user.id}`)
            .listen('.workspace.updated', (event: { resource: string; id: number; version: number }) => {
                const key = `${event.resource}.${event.id}`;
                if (event.version <= (versions.get(key) ?? 0)) return;
                versions.set(key, event.version);
                queueRefresh(currentProps().filter((prop) => affectedProps[event.resource]?.includes(prop)));
            })
            .subscribed(() => {
                connected.value = true;
                versions.clear();
                refresh();
            })
            .error(() => {
                connected.value = false;
            });
    });

    onUnmounted(() => {
        disposed = true;
        clearTimeout(timer);
        clearInterval(fallback);
        document.removeEventListener('visibilitychange', visible);
        unsubscribe.forEach((stop) => stop());
        echo?.disconnect();
    });

    return { connected, enabled, refresh };
}
