<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogTitle, DialogTrigger } from '@/components/ui/dialog';

defineProps<{ title: string; label?: string; editable?: boolean }>();
defineEmits<{ apply: [] }>();
const open = defineModel<boolean>('open', { default: false });
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child
            ><Button type="button" variant="outline">{{ label || title }}</Button></DialogTrigger
        >
        <DialogContent class="max-h-[85dvh] overflow-y-auto sm:max-w-xl" :aria-describedby="undefined">
            <DialogTitle class="pr-8 wrap-anywhere">{{ title }}</DialogTitle>
            <slot />
            <div class="flex flex-wrap justify-end gap-2">
                <DialogClose as-child
                    ><Button type="button" variant="outline">{{ editable ? 'Отмена' : 'Закрыть' }}</Button></DialogClose
                ><DialogClose v-if="editable" as-child><Button type="button" @click="$emit('apply')">Применить</Button></DialogClose>
            </div>
        </DialogContent>
    </Dialog>
</template>
