<script setup lang="ts">
import GenerationArt from '@/components/generations/GenerationArt.vue';
import SeriesPage from '@/components/series/SeriesPage.vue';
import StatusBadge from '@/components/series/StatusBadge.vue';
import StepNav from '@/components/series/StepNav.vue';
import VideoPlayer from '@/components/series/VideoPlayer.vue';
import { Button } from '@/components/ui/button';
import { useRoute } from '@/composables/useRoute';
import { listRequestErrors } from '@/lib/api/listRequestErrors';
import { formatProjectDate } from '@/lib/formatProjectDate';
import type { StateLabel } from '@/lib/seriesStates';
import type { PaginatedResource } from '@/types/content';
import { Link, router } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight, CircleAlert, Clapperboard, LoaderCircle, Play, Square, X } from '@lucide/vue';
import { computed, nextTick, onMounted, onUnmounted, ref, shallowRef, watch } from 'vue';

type Source = 'standalone' | 'series';
/** Отдельный ролик приходит с этапом stage, дубль сериала с кадром и операциями. */
interface Generation {
    id: number;
    title?: string | null;
    url?: string | null;
    image_url?: string | null;
    generated?: boolean;
    created_at?: string | null;
    stage?: string;
    stage_label?: string;
    series_name?: string | null;
    episode_number?: number | null;
    shot_id?: number | null;
    take_number?: number | null;
    shot_url?: string | null;
    operations?: { stage: string; status: string; status_label: string }[];
}
interface GenerationState extends StateLabel {
    text?: string;
}

const props = defineProps<{
    prompts: PaginatedResource<Generation>;
    filters: { source?: Source | null; project?: number | null };
}>();
const route = useRoute();
const sources: { value?: Source; label: string }[] = [
    { label: 'Все' },
    { value: 'standalone', label: 'Отдельные' },
    { value: 'series', label: 'Из сериалов' },
];
const stageLabels: Record<string, string> = { image: 'Изображение', video: 'Видео', download: 'Загрузка файла' };
const operationStates: Record<string, StateLabel['state']> = {
    succeeded: 'ready',
    failed: 'failed',
    submission_unknown: 'check',
    cancelled: 'plan',
    abandoned: 'plan',
};
const stateIcons = { ready: Play, work: LoaderCircle, failed: X, check: CircleAlert, plan: Square };

function isTake(item: Generation) {
    return !!item.shot_id || !!item.shot_url;
}
function titleOf(item: Generation) {
    return item.title || (isTake(item) ? 'Дубль сериала' : 'Отдельный ролик');
}
function placeOf(item: Generation) {
    if (!isTake(item)) return 'Отдельный ролик';
    return [item.series_name, item.episode_number && 'Серия ' + item.episode_number, item.take_number && 'Дубль ' + item.take_number]
        .filter(Boolean)
        .join(', ');
}
function stateOf(item: Generation): GenerationState {
    if (item.url) return { state: 'ready', label: item.stage_label ?? 'Готов' };
    if (item.generated) return { state: 'failed', label: 'Нет файла', text: 'Файл видео не найден' };
    if (item.stage_label) return { state: 'work', label: item.stage_label, text: 'Видео появится здесь само' };

    const operations = item.operations ?? [];
    const has = (...statuses: string[]) => operations.some((operation) => statuses.includes(operation.status));
    if (has('submission_unknown')) return { state: 'check', label: 'Нужна проверка', text: 'Сервис не подтвердил дубль' };
    if (has('planned', 'submitting', 'submitted', 'running')) return { state: 'work', label: 'В работе', text: 'Видео появится здесь само' };
    if (has('frame_review')) return { state: 'work', label: 'Кадр готов', text: 'Видео ещё не создано' };
    if (operations.some((operation) => operation.stage === 'download' && operation.status === 'failed'))
        return { state: 'failed', label: 'Не загружено', text: 'Файл не удалось сохранить' };
    if (has('failed')) return { state: 'failed', label: 'Ошибка', text: 'Видео не создано' };
    if (has('cancelled', 'abandoned')) return { state: 'plan', label: 'Остановлено', text: 'Видео не создано' };
    return { state: 'plan', label: 'В ожидании', text: 'Видео ещё не создано' };
}

const items = computed(() => props.prompts.data.map((item) => ({ item, title: titleOf(item), place: placeOf(item), status: stateOf(item) })));
/** Пустая страница при заданном фильтре или устаревшем номере страницы. */
const canShowAll = computed(() => !!props.filters.source || !!props.filters.project || props.prompts.meta.total > 0);

/* Открытая генерация хранится в адресе: работают прямая ссылка и кнопка «Назад» браузера. */
const heading = ref<HTMLElement>();
const openedId = ref<number>();
const opened = shallowRef<(typeof items.value)[number]>();
let galleryScroll = 0;

const openedIndex = computed(() => items.value.findIndex(({ item }) => item.id === openedId.value));
const previous = computed(() => (openedIndex.value > 0 ? items.value[openedIndex.value - 1] : undefined));
const next = computed(() => (openedIndex.value >= 0 ? items.value[openedIndex.value + 1] : undefined));
const facts = computed(() => {
    const item = opened.value?.item;
    if (!item) return [];
    return [
        { label: 'Сериал', value: item.series_name },
        { label: 'Серия', value: item.episode_number },
        { label: 'Дубль', value: item.take_number },
        { label: 'Создано', value: item.created_at && formatProjectDate(item.created_at) },
    ].filter((fact) => fact.value);
});

function resultHref(id: number) {
    return '#result-' + id;
}
function syncOpened() {
    // Новые генерации могут сдвинуть открытую на другую страницу: просмотр при этом не закрывается.
    const current = items.value[openedIndex.value];
    if (current) opened.value = current;
    else if (opened.value?.item.id !== openedId.value) opened.value = undefined;
}
function restore() {
    const id = /^#result-(\d+)$/.exec(window.location.hash)?.[1];
    openedId.value = id ? Number(id) : undefined;
    syncOpened();
}
async function navigate() {
    const lastId = openedId.value;
    restore();
    await nextTick();
    window.scrollTo(0, opened.value ? 0 : galleryScroll);
    const tile = opened.value || !lastId ? null : document.getElementById('generation-' + lastId);
    (tile ?? heading.value)?.focus();
}
function rememberScroll() {
    galleryScroll = window.scrollY;
}

watch(items, syncOpened);
onMounted(() => {
    restore();
    window.addEventListener('hashchange', navigate);
});
onUnmounted(() => window.removeEventListener('hashchange', navigate));

const loading = ref(false);
const error = ref('');
let latestVisit = 0;
let lastUrl = '';

function load(url: string, focusHeading = false) {
    const visit = ++latestVisit;
    const setError = (message: string) => {
        if (visit === latestVisit) error.value = message;
    };
    lastUrl = url;
    router.get(
        url,
        {},
        {
            preserveState: true,
            preserveScroll: !focusHeading,
            onStart: () => {
                loading.value = true;
                error.value = '';
            },
            onSuccess: () => {
                if (focusHeading) heading.value?.focus({ preventScroll: true });
            },
            onFinish: () => {
                if (visit === latestVisit) loading.value = false;
            },
            onError: (errors) => setError(Object.values(errors).join(' ')),
            ...listRequestErrors(setError),
        },
    );
}
function changeSource(source?: Source) {
    const { project } = props.filters;
    load(route('prompts', { ...(source ? { source } : {}), ...(project ? { project } : {}) }));
}
</script>

<template>
    <SeriesPage :title="opened?.title ?? 'Генерации'" :back="opened && { title: 'Генерации', href: '#generations' }">
        <div v-if="opened" class="watch">
            <VideoPlayer
                v-if="opened.item.url"
                :key="opened.item.id"
                :src="opened.item.url"
                :label="opened.title"
                :poster="opened.item.image_url ?? undefined"
            />
            <GenerationArt v-else :key="'art-' + opened.item.id" :image="opened.item.image_url" :working="opened.status.state === 'work'" />
            <div>
                <div class="info-top">
                    <StatusBadge :state="opened.status.state" :label="opened.status.label" />
                    <StepNav
                        v-if="previous || next"
                        class="result-steps"
                        label="Соседние генерации"
                        :position="openedIndex + 1"
                        :total="items.length"
                        previous-label="Предыдущая генерация"
                        next-label="Следующая генерация"
                        :previous="previous && resultHref(previous.item.id)"
                        :next="next && resultHref(next.item.id)"
                    />
                </div>
                <h1 ref="heading" class="result-title" tabindex="-1">{{ opened.title }}</h1>
                <p v-if="opened.status.text" class="result-text">{{ opened.status.text }}</p>
                <Button v-if="opened.item.shot_url" as-child class="result-link">
                    <Link :href="opened.item.shot_url">
                        <Clapperboard class="size-[18px]" aria-hidden="true" />
                        {{ opened.item.take_number ? 'Открыть кадр, дубль ' + opened.item.take_number : 'Открыть кадр' }}
                    </Link>
                </Button>
                <section v-if="facts.length" class="result-block" aria-label="Сведения">
                    <ul>
                        <li v-for="fact in facts" :key="fact.label" class="row">
                            <span>{{ fact.label }}</span>
                            <span class="row-value">{{ fact.value }}</span>
                        </li>
                    </ul>
                </section>
                <section v-if="opened.item.operations?.length" class="result-block" aria-labelledby="stages">
                    <h2 id="stages">Этапы</h2>
                    <ul>
                        <li v-for="(operation, index) in opened.item.operations" :key="index" class="row">
                            <span>{{ stageLabels[operation.stage] ?? operation.stage }}</span>
                            <StatusBadge :state="operationStates[operation.status] ?? 'work'" :label="operation.status_label" />
                        </li>
                    </ul>
                </section>
            </div>
        </div>
        <template v-else>
            <div class="gallery-heading">
                <h1 ref="heading" tabindex="-1">Генерации</h1>
                <div class="choices" role="group" aria-label="Показать генерации">
                    <button
                        v-for="source in sources"
                        :key="source.label"
                        class="choice"
                        type="button"
                        :aria-pressed="(filters.source ?? undefined) === source.value"
                        @click="changeSource(source.value)"
                    >
                        {{ source.label }}
                    </button>
                </div>
            </div>
            <p class="sr-only" role="status">{{ loading ? 'Загрузка генераций' : 'Найдено: ' + prompts.meta.total }}</p>
            <div v-if="error" class="empty-box load-error" role="alert">
                <h2>Не удалось загрузить генерации</h2>
                <p>{{ error }}</p>
                <button class="text-link" type="button" @click="load(lastUrl)">Повторить</button>
            </div>
            <ul v-if="items.length" class="gallery" :class="{ 'gallery-loading': loading }" :aria-busy="loading">
                <li v-for="{ item, title, place, status } in items" :key="item.id">
                    <a
                        :id="'generation-' + item.id"
                        class="tile"
                        :href="resultHref(item.id)"
                        :title="title"
                        :aria-label="[title, place, status.label].filter(Boolean).join('. ')"
                        @click="rememberScroll"
                    >
                        <GenerationArt :image="item.image_url" :video="item.url" :working="status.state === 'work'">
                            <span class="mark" :class="'mark-' + status.state" :title="status.label">
                                <component :is="stateIcons[status.state]" aria-hidden="true" />
                            </span>
                        </GenerationArt>
                        <span class="tile-title generation-title">{{ title }}</span>
                    </a>
                </li>
            </ul>
            <div v-else-if="!error" class="empty-box">
                <template v-if="canShowAll">
                    <h2>Здесь пока пусто</h2>
                    <button class="text-link" type="button" @click="load(route('prompts'))">Показать все</button>
                </template>
                <p v-else>Готовые ролики и дубли появятся здесь.</p>
            </div>
            <nav v-if="items.length && prompts.meta.last_page > 1" class="page-links" aria-label="Страницы генераций">
                <button
                    class="icon-button"
                    type="button"
                    aria-label="Предыдущая страница"
                    :disabled="!prompts.links.prev"
                    :aria-disabled="!prompts.links.prev"
                    @click="prompts.links.prev && load(prompts.links.prev, true)"
                >
                    <ChevronLeft class="size-5" aria-hidden="true" />
                </button>
                <span class="note">{{ prompts.meta.current_page }} из {{ prompts.meta.last_page }}</span>
                <button
                    class="icon-button"
                    type="button"
                    aria-label="Следующая страница"
                    :disabled="!prompts.links.next"
                    :aria-disabled="!prompts.links.next"
                    @click="prompts.links.next && load(prompts.links.next, true)"
                >
                    <ChevronRight class="size-5" aria-hidden="true" />
                </button>
            </nav>
        </template>
    </SeriesPage>
</template>

<style scoped>
/* Галерея */
.gallery-heading {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px 24px;
    margin-bottom: 24px;
}
.gallery {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(230px, 1fr));
    gap: 28px 16px;
}
.gallery > li {
    min-width: 0;
}
.gallery-loading {
    animation: pulse 1.6s ease-in-out infinite;
}
.load-error {
    margin-bottom: 24px;
}
.series-page .generation-title {
    display: block;
    font-weight: 400;
    line-height: 22px;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.page-links {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 16px;
    margin-top: 32px;
}

/* Статус на превью: смысл передают рисунок и цвет, подпись есть в подсказке и имени ссылки. */
.mark {
    position: absolute;
    z-index: 1;
    bottom: 10px;
    left: 10px;
    display: grid;
    place-items: center;
    width: 28px;
    height: 28px;
    border-radius: 50%;
    background: rgb(17 19 20 / 80%);
    color: #f6f4ed;
}
.mark svg {
    width: 14px;
    height: 14px;
    stroke-width: 2.5;
}
.mark-ready {
    color: #d3ed90;
}
.mark-ready svg {
    fill: currentColor;
}
.mark-work {
    color: #c4b6ec;
}
.mark-work svg {
    animation: turn 1.6s linear infinite;
}
.mark-failed {
    color: #ffaca9;
}
.mark-check {
    color: #f5af83;
}

/* Просмотр: ролик слева, сведения справа */
.series-page .watch {
    grid-template-columns: 380px minmax(0, 1fr);
    gap: 40px;
    margin-top: 0;
}
.info-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    min-height: 44px;
}
.info-top .result-steps {
    width: auto;
    padding-top: 0;
}
.result-steps :deep(.steps-position) {
    display: none;
}
.series-page .result-title {
    margin-top: 8px;
    font-size: 28px;
    line-height: 36px;
}
.result-text {
    max-width: 65ch;
    margin-top: 8px;
    color: var(--muted-foreground);
}
.series-page .result-link {
    height: 48px;
    margin-top: 20px;
    padding-inline: 20px;
    font-weight: 700;
}
.result-block {
    margin-top: 28px;
}
.result-block h2 {
    margin-bottom: 10px;
}
.row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 16px;
    min-height: 48px;
    border-top: 1px solid var(--border);
    font-size: 14px;
}
.row:last-child {
    border-bottom: 1px solid var(--border);
}
.row > :first-child {
    flex-shrink: 0;
}
.row-value {
    min-width: 0;
    overflow-wrap: anywhere;
    text-align: right;
}

@keyframes turn {
    to {
        transform: rotate(1turn);
    }
}
@keyframes pulse {
    50% {
        opacity: 0.5;
    }
}
@media (min-width: 1440px) {
    .gallery {
        grid-template-columns: repeat(auto-fill, minmax(250px, 1fr));
    }
}
@media (max-width: 1099px) {
    .series-page .watch {
        grid-template-columns: 300px minmax(0, 1fr);
        gap: 24px;
    }
}
@media (max-width: 899px) {
    .series-page .watch {
        grid-template-columns: minmax(0, 1fr);
        gap: 16px;
    }
    .watch > .generation-art,
    .series-page .watch :deep(.player:not(:fullscreen) .stage) {
        width: min(100%, calc(min(58vh, 520px) * 9 / 16));
        margin-inline: auto;
    }
}
@media (max-width: 699px) {
    .gallery-heading {
        gap: 8px;
        margin-bottom: 20px;
    }
    .series-page .choices {
        gap: 6px;
        width: 100%;
    }
    .series-page .choice {
        flex: 1 1 auto;
        justify-content: center;
        padding: 0 8px;
        white-space: nowrap;
    }
    .gallery {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 24px 12px;
    }
    .series-page .result-title {
        font-size: 24px;
        line-height: 32px;
    }
    .series-page .result-link {
        width: 100%;
    }
}
/* Телефон: одна крупная плитка в ряд, кадр чуть ниже, чтобы следующий был виден. */
@media (max-width: 479px) {
    .gallery {
        grid-template-columns: minmax(0, 1fr);
    }
    .gallery .generation-art {
        aspect-ratio: 4 / 5;
    }
}
@media (prefers-reduced-motion: reduce) {
    .gallery-loading,
    .mark-work svg {
        animation: none;
    }
}
</style>
