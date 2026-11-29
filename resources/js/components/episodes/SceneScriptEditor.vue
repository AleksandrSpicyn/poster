<script setup lang="ts">
import { formatCount } from '@/lib/formatCount';
import ShotScriptFields from '@/components/episodes/ShotScriptFields.vue';
import { createScreenplayScene, createScreenplayShot, sourcePrecedes } from '@/lib/screenplay';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { workspaceSubscription } from '@/composables/useWorkspaceRealtime';
import ScreenplayDialog from './ScreenplayDialog.vue';
import ScreenplayOrder from './ScreenplayOrder.vue';

import type { ContinuationSource, Screenplay, ScreenplayScene } from '@/types/episodes';

import type { CharacterRevision } from '@/types/series';
import { Plus } from '@lucide/vue';
import { computed, inject, ref, watch } from 'vue';

const model = defineModel<Screenplay>({ required: true });
const props = defineProps<{
    characters: (CharacterRevision & { character_name?: string })[];
    sceneIndex?: number | null;
    thumbnails?: (string | undefined)[][];
    transitions: Record<string, string>;
    sources: ContinuationSource[];
    errors: Record<string, string | undefined>;
    disabled: boolean;
    online: boolean;
    draftStored: boolean;
}>();

const subscription = inject(workspaceSubscription, null);
const recoveringLine = defineModel<string>('recoveringLine', { required: true });
const interrupted = ref(!props.online);
const dialogueConnected = computed(() => props.online && (subscription?.value ?? true));

function rememberActiveLine() {
    const element = document.activeElement;
    if (interrupted.value && !dialogueConnected.value && element instanceof HTMLInputElement && element.id.startsWith('dialogue-')) {
        recoveringLine.value = element.id;
    }
}
watch([dialogueConnected, () => props.online], ([isConnected, online], [wasConnected]) => {
    if (!isConnected && (wasConnected || !online)) {
        interrupted.value = true;
        rememberActiveLine();
    }
});
const shotCount = computed(() => model.value.scenes.reduce((count, scene) => count + scene.shots.length, 0));
const speakers = computed(() => props.characters.filter((character) => model.value.character_revision_ids.includes(character.id)));

const emit = defineEmits<{ selectScene: [index: number] }>();
const index = computed(() => Math.min(Math.max(0, props.sceneIndex ?? 0), model.value.scenes.length - 1));
const scene = computed(() => model.value.scenes[index.value]);
const shotIndex = ref(0);
const shot = computed(() => scene.value?.shots[shotIndex.value]);
type SceneSettings = Omit<ScreenplayScene, 'shots'>;
function sceneSettings({ title, objective, location, time, initial_state, expected_final_state, is_closed }: ScreenplayScene): SceneSettings {
    return { title, objective, location, time, initial_state, expected_final_state, is_closed };
}
const settings = ref<SceneSettings>(sceneSettings(createScreenplayScene()));
const shotTitle = ref('');
const sceneOpen = ref(false);
const shotOpen = ref(false);
watch(
    sceneOpen,
    (open) => {
        if (open) settings.value = sceneSettings(scene.value);
    },
    { flush: 'sync' },
);
watch(
    shotOpen,
    (open) => {
        if (open) shotTitle.value = shot.value.title ?? '';
    },
    { flush: 'sync' },
);
watch(scene, () => {
    shotIndex.value = 0;
});
function addShot() {
    scene.value.shots.push(createScreenplayShot());
    shotIndex.value = scene.value.shots.length - 1;
}
function move(isScene: boolean, delta: number) {
    const items = isScene ? model.value.scenes : scene.value.shots;
    const from = isScene ? index.value : shotIndex.value;
    const to = from + delta;
    if (to < 0 || to >= items.length) return;
    if (isScene) {
        const scenes = model.value.scenes;
        scenes.splice(to, 0, ...scenes.splice(from, 1));
        emit('selectScene', to);
    } else {
        const shots = scene.value.shots;
        shots.splice(to, 0, ...shots.splice(from, 1));
        shotIndex.value = to;
    }
}
function remove(isScene: boolean) {
    if (isScene && model.value.scenes.length > 1) {
        sceneOpen.value = false;
        model.value.scenes.splice(index.value, 1);
        emit('selectScene', index.value);
    } else if (!isScene && scene.value.shots.length > 1) {
        shotOpen.value = false;
        scene.value.shots.splice(shotIndex.value, 1);
        shotIndex.value = Math.min(shotIndex.value, scene.value.shots.length - 1);
    }
}
function sourcesFor(sceneIndex: number, shotIndex: number) {
    return props.sources.filter((source) => sourcePrecedes(source, sceneIndex + 1, shotIndex + 1));
}
function error(path: string): string | undefined {
    return props.errors['script.' + path];
}
</script>
<template>
    <div
        v-if="scene && shot"
        class="grid min-w-0 items-start gap-4 min-[800px]:grid-cols-[minmax(11rem,14.625rem)_minmax(0,1fr)] lg:gap-6"
        @focusin="rememberActiveLine"
    >
        <aside class="studio-panel grid min-w-0 gap-3">
            <h2>Сцены</h2>
            <a
                v-for="(item, i) in model.scenes"
                :key="i"
                :href="'#screenplay/' + (i + 1)"
                :aria-current="i === index ? 'page' : undefined"
                class="aria-[current=page]:border-primary aria-[current=page]:bg-muted grid gap-1 rounded-lg border p-3 wrap-anywhere"
            >
                <strong>{{ String(i + 1).padStart(2, '0') }} · {{ item.title || 'Новая сцена' }}</strong
                ><small>{{ formatCount(item.shots.length, 'кадр', 'кадра', 'кадров') }}</small></a
            >
            <Button
                type="button"
                variant="outline"
                :disabled="disabled || model.scenes.length >= 20 || shotCount >= 100"
                @click="
                    model.scenes.push(createScreenplayScene());
                    emit('selectScene', model.scenes.length - 1);
                "
                ><Plus />Сцена</Button
            >
        </aside>
        <div class="grid min-w-0 gap-4">
            <section class="studio-panel grid gap-3">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0 wrap-anywhere">
                        <small>Сцена {{ index + 1 }}</small>
                        <h2>{{ scene.title || 'Новая сцена' }}</h2>
                        <p>{{ [scene.location, scene.time].filter(Boolean).join(' · ') }}</p>
                    </div>
                    <ScreenplayDialog v-model:open="sceneOpen" title="Параметры сцены" :editable="!disabled" @apply="Object.assign(scene, settings)">
                        <fieldset :disabled="disabled" class="grid min-w-0 gap-4">
                            <div class="grid gap-4 sm:grid-cols-2">
                                <div class="grid gap-2">
                                    <Label :for="'scene-title-' + index">Название сцены</Label
                                    ><Input :id="'scene-title-' + index" v-model="settings.title" required maxlength="255" /><InputError
                                        :message="error('scenes.' + index + '.title')"
                                    />
                                </div>
                                <div class="grid gap-2">
                                    <Label :for="'scene-goal-' + index">Цель сцены</Label
                                    ><Input :id="'scene-goal-' + index" v-model="settings.objective" required maxlength="2000" /><InputError
                                        :message="error('scenes.' + index + '.objective')"
                                    />
                                </div>
                                <div class="grid gap-2">
                                    <Label :for="'scene-place-' + index">Место</Label
                                    ><Input
                                        :id="'scene-place-' + index"
                                        v-model="settings.location"
                                        required
                                        maxlength="1000"
                                        placeholder="Например, в кафе"
                                    /><InputError :message="error('scenes.' + index + '.location')" />
                                </div>
                                <div class="grid gap-2">
                                    <Label :for="'scene-time-' + index">Время</Label
                                    ><Input
                                        :id="'scene-time-' + index"
                                        v-model="settings.time"
                                        required
                                        maxlength="255"
                                        placeholder="Например, на следующее утро"
                                    /><InputError :message="error('scenes.' + index + '.time')" />
                                </div>
                            </div>
                            <div class="grid gap-4 sm:grid-cols-2">
                                <div class="grid gap-2">
                                    <Label :for="'scene-initial-' + index">В начале сцены</Label
                                    ><textarea
                                        :id="'scene-initial-' + index"
                                        v-model="settings.initial_state"
                                        rows="1"
                                        maxlength="4000"
                                        class="border-input bg-background focus-visible:ring-ring/50 resize-y rounded-md border p-3 text-sm outline-none focus-visible:ring-2"
                                    /><InputError :message="error('scenes.' + index + '.initial_state')" />
                                </div>
                                <div class="grid gap-2">
                                    <Label :for="'scene-final-' + index">Ожидаемый финал</Label
                                    ><textarea
                                        :id="'scene-final-' + index"
                                        v-model="settings.expected_final_state"
                                        rows="1"
                                        maxlength="4000"
                                        class="border-input bg-background focus-visible:ring-ring/50 resize-y rounded-md border p-3 text-sm outline-none focus-visible:ring-2"
                                    /><InputError :message="error('scenes.' + index + '.expected_final_state')" />
                                </div>
                            </div>
                            <label class="flex min-h-11 items-center gap-3 text-sm"
                                ><input v-model="settings.is_closed" type="checkbox" class="size-4" />Завершить сцену перед началом следующей</label
                            >

                            <ScreenplayOrder
                                scene
                                :name="scene.title || 'Сцена ' + (index + 1)"
                                :index="index"
                                :count="model.scenes.length"
                                @move="move(true, $event)"
                                @remove="remove(true)"
                            />
                        </fieldset>
                    </ScreenplayDialog>
                </div>
                <p v-if="scene.objective" class="border-t pt-3 wrap-anywhere whitespace-pre-wrap">{{ scene.objective }}</p>
            </section>
            <section class="studio-panel grid min-w-0 gap-4">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2>Кадры сцены</h2>
                    <Button type="button" variant="outline" :disabled="disabled || scene.shots.length >= 30 || shotCount >= 100" @click="addShot"
                        ><Plus />Кадр</Button
                    >
                </div>
                <nav class="flex flex-wrap gap-2" aria-label="Кадры сцены">
                    <Button
                        v-for="(item, i) in scene.shots"
                        :key="i"
                        type="button"
                        :variant="shotIndex === i ? 'default' : 'outline'"
                        :aria-pressed="shotIndex === i"
                        :aria-label="'Кадр ' + (i + 1) + ' ' + (item.title || '')"
                        @click="shotIndex = i"
                        ><img v-if="thumbnails?.[index]?.[i]" :src="thumbnails[index][i]" class="size-7 rounded object-cover" alt="" />Кадр
                        {{ String(i + 1).padStart(2, '0') }}</Button
                    >
                </nav>
                <div class="flex flex-wrap items-start justify-between gap-3 border-t pt-4">
                    <div class="min-w-0 wrap-anywhere">
                        <h3 class="font-semibold">Кадр {{ shotIndex + 1 }} · {{ shot.title || 'Без названия' }}</h3>
                        <small>{{ shot.duration_ms / 1000 }} с · {{ transitions[shot.transition_mode] }}</small>
                    </div>
                    <ScreenplayDialog v-model:open="shotOpen" title="Действия с кадром" :editable="!disabled" @apply="shot.title = shotTitle"
                        ><fieldset :disabled="disabled" class="grid gap-4">
                            <label class="grid gap-2">Название кадра<Input v-model="shotTitle" maxlength="255" /></label>
                            <ScreenplayOrder
                                :index="shotIndex"
                                :name="shot.title || 'Кадр ' + (shotIndex + 1)"
                                :count="scene.shots.length"
                                @move="move(false, $event)"
                                @remove="remove(false)"
                            /></fieldset
                    ></ScreenplayDialog>
                </div>
                <ShotScriptFields
                    v-model="scene.shots[shotIndex]"
                    :disabled="disabled"
                    :scene-index="index"
                    :recovering-line="recoveringLine"
                    :connected="dialogueConnected"
                    :subscribed="!!subscription"
                    :draft-stored="draftStored"
                    :shot-index="shotIndex"
                    :transitions="transitions"
                    :sources="sourcesFor(index, shotIndex)"
                    :speakers="speakers"
                    :errors="errors"
                />
            </section>
        </div>
    </div>
</template>
