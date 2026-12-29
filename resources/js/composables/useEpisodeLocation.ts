import { parseEpisodeHash, type EpisodeLocation } from '@/lib/episodeView';
import { jumpTo } from '@/lib/jumpTo';
import { nextTick, onMounted, onUnmounted, readonly, shallowRef } from 'vue';

/** Кадр, дубль, версия и публикация серии хранятся в адресе и открываются по прямой ссылке. */
export function useEpisodeLocation() {
    const location = shallowRef<EpisodeLocation>({ kind: 'episode' });

    function restore() {
        location.value = parseEpisodeHash(window.location.hash);
        if (location.value.kind === 'episode' && location.value.section) nextTick(() => jumpTo('posts'));
    }
    async function open() {
        restore();
        if (location.value.kind === 'episode' && location.value.section) return;
        await nextTick();
        window.scrollTo(0, 0);
        document.querySelector<HTMLElement>('.series-page h1')?.focus({ preventScroll: true });
    }
    /** Версия и дубль не добавляют шагов в историю браузера. */
    function replace(event: MouseEvent, hash: string) {
        if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0) return;
        event.preventDefault();
        window.history.replaceState(window.history.state, '', hash);
        restore();
    }

    onMounted(() => {
        restore();
        window.addEventListener('hashchange', open);
    });
    onUnmounted(() => window.removeEventListener('hashchange', open));

    return { location: readonly(location), replace };
}
