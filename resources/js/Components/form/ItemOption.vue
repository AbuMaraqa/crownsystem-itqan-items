<script setup lang="ts">
import { t } from '@/lib/i18n';
import { ChevronRight, Layers } from '@/lib/icons';

import type { Option } from './SelectInput.vue';

/**
 * One result of a search field. A price group («category — colour», Support\ItemSearch::picker())
 * shows how many sub-items are inside it; `back` leaves the opened group.
 */
defineProps<{ option: Option }>();
</script>

<template>
    <span v-if="option.kind === 'group'" class="flex min-w-0 flex-1 items-center gap-2">
        <Layers class="size-4 shrink-0 text-brand-500" />
        <span class="min-w-0 flex-1">
            <span class="block truncate font-semibold">{{ option.label }}</span>
            <span class="block text-[11px] text-muted">{{ t('Sub-items: :count', { count: option.items ?? 0 }) }}</span>
        </span>
        <ChevronRight class="size-4 shrink-0 text-gray-400 rtl:rotate-180" />
    </span>
    <span v-else-if="option.kind === 'back'" class="flex min-w-0 items-center gap-2 font-semibold text-muted">
        <ChevronRight class="size-4 shrink-0 ltr:rotate-180" />
        <span class="truncate">{{ option.label }}</span>
    </span>
    <template v-else>{{ option.label }}</template>
</template>
