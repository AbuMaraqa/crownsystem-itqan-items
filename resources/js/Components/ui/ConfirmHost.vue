<script setup lang="ts">
import { computed, ref, watch } from 'vue';

import { confirmState } from '@/lib/confirm';
import { t } from '@/lib/i18n';

import Button from './Button.vue';
import Modal from './Modal.vue';

const typed = ref('');

const allowed = computed(
    () =>
        (!confirmState.options?.typeToConfirm || typed.value === confirmState.options.typeToConfirm) &&
        (!confirmState.options?.reason?.required || confirmState.reason.trim() !== ''),
);

function answer(value: boolean): void {
    confirmState.open = false;
    confirmState.resolve?.(value);
    confirmState.resolve = null;
    typed.value = '';
}

watch(
    () => confirmState.open,
    (open) => {
        if (!open && confirmState.resolve) {
            answer(false);
        }
    },
);
</script>

<template>
    <Modal v-if="confirmState.options" v-model:open="confirmState.open" :title="confirmState.options.title" width="max-w-md">
        <p v-if="confirmState.options.description" class="text-sm text-muted">{{ confirmState.options.description }}</p>
        <div v-if="confirmState.options.typeToConfirm" class="mt-3">
            <label class="mb-1 block text-sm">{{ t('Type :text to confirm', { text: confirmState.options.typeToConfirm }) }}</label>
            <input v-model="typed" class="h-control w-full rounded-control border border-gray-200 px-3 text-[13px] dark:border-gray-800" autocomplete="off" />
        </div>
        <div v-if="confirmState.options.reason" class="mt-3">
            <label class="mb-1 block text-sm">
                {{ confirmState.options.reason.label }}<span v-if="confirmState.options.reason.required" class="text-red-600"> *</span>
            </label>
            <textarea
                v-model="confirmState.reason"
                rows="3"
                maxlength="1000"
                class="w-full rounded-control border border-gray-200 px-3 py-2 text-[13px] dark:border-gray-800"
                :aria-label="confirmState.options.reason.label"
            />
        </div>
        <template #footer>
            <Button @click="answer(false)">{{ t('Cancel') }}</Button>
            <Button :variant="confirmState.options.tone ?? 'danger'" :disabled="!allowed" @click="answer(true)">{{ confirmState.options.confirmLabel ?? t('Delete') }}</Button>
        </template>
    </Modal>
</template>
