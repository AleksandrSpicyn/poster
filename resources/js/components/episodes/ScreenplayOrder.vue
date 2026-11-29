<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { ArrowUp, ArrowDown } from '@lucide/vue';
import { ref } from 'vue';
const props = defineProps<{ scene?: boolean; name: string; index: number; count: number }>();
const emit = defineEmits<{ move: [number]; remove: [] }>();
const confirming = ref(false);
const noun = props.scene ? 'сцену' : 'кадр';
</script>
<template>
    <div class="flex flex-wrap items-center justify-between gap-3 border-t pt-4">
        <div class="flex items-center gap-3">
            <span>Порядок</span>
            <div role="group" aria-label="Порядок" class="flex overflow-hidden rounded-lg border">
                <Button
                    v-for="delta in [-1, 1]"
                    :key="delta"
                    variant="outline"
                    size="icon"
                    class="rounded-none! border-0 shadow-none"
                    type="button"
                    :aria-label="`Переместить ${noun} ${delta < 0 ? 'выше' : 'ниже'}`"
                    :disabled="index + delta < 0 || index + delta >= count"
                    @click="emit('move', delta)"
                >
                    <component :is="delta < 0 ? ArrowUp : ArrowDown" aria-hidden="true" />
                </Button>
            </div>
        </div>
        <Dialog v-model:open="confirming">
            <DialogTrigger as-child
                ><Button type="button" variant="ghost" class="text-destructive" :disabled="count < 2">Удалить {{ noun }}</Button></DialogTrigger
            >
            <DialogContent :show-close="false"
                ><DialogTitle class="wrap-anywhere">Удалить {{ noun }} «{{ name }}»?</DialogTitle>
                <DialogDescription>{{
                    scene ? 'Все кадры этой сцены также будут удалены.' : 'Кадр будет удалён из черновика сценария.'
                }}</DialogDescription>
                <div class="flex flex-wrap justify-end gap-2">
                    <DialogClose as-child><Button type="button" variant="outline">Отмена</Button></DialogClose>
                    <Button
                        type="button"
                        variant="destructive"
                        @click="
                            confirming = false;
                            emit('remove');
                        "
                        >Подтвердить удаление</Button
                    >
                </div>
            </DialogContent></Dialog
        >
    </div>
</template>
