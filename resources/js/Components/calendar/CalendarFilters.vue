<script setup lang="ts">
import { computed } from 'vue';

import { t } from '@/lib/i18n';

import type { CalendarType } from './types';
import { useCalendarFilter } from './useCalendar';

/**
 * The colour key of the calendar, each chip turning its type on or off. Grouped by source unless
 * `flat` (the home widget). A source title shows only that source; again, all of them.
 */
const props = defineProps<{ types: CalendarType[]; flat?: boolean }>();

const { isHidden, toggle, only } = useCalendarFilter();

const groups = computed(() => {
    const map = new Map<string, CalendarType[]>();
    props.types.forEach((type) => map.set(type.group, [...(map.get(type.group) ?? []), type]));

    return [...map.entries()].map(([title, types]) => ({ title, types }));
});

const allKeys = computed(() => props.types.map((type) => type.key));
</script>

<template>
    <div v-if="flat" class="flex flex-wrap gap-1.5">
        <button
            v-for="type in types"
            :key="type.key"
            type="button"
            class="inline-flex items-center gap-1.5 rounded-full border px-2 py-0.5 text-[11px] font-medium transition-colors"
            :class="isHidden(type.key) ? 'border-dashed border-line text-gray-400 opacity-60' : 'border-line text-gray-700 dark:text-gray-200'"
            :aria-pressed="!isHidden(type.key)"
            :title="`${type.group} — ${isHidden(type.key) ? t('Show') : t('Hide')}`"
            @click="toggle(type.key)"
        >
            <span class="size-2 shrink-0 rounded-full" :style="{ backgroundColor: isHidden(type.key) ? '#cbd5e1' : type.color }" />
            {{ type.label }}
        </button>
    </div>

    <div v-else class="space-y-3">
        <div v-for="group in groups" :key="group.title">
            <button
                type="button"
                class="mb-1.5 text-xs font-semibold tracking-wide text-muted uppercase hover:text-brand-600 dark:hover:text-brand-400"
                :title="t('Show only this')"
                @click="only(group.types.map((type) => type.key), allKeys)"
            >
                {{ group.title }}
            </button>
            <div class="flex flex-col gap-1">
                <button
                    v-for="type in group.types"
                    :key="type.key"
                    type="button"
                    class="flex items-center gap-2 rounded-md px-2 py-1 text-start text-sm transition-colors hover:bg-gray-100 dark:hover:bg-white/5"
                    :class="isHidden(type.key) ? 'text-gray-400 line-through decoration-gray-300' : 'text-gray-700 dark:text-gray-200'"
                    :aria-pressed="!isHidden(type.key)"
                    @click="toggle(type.key)"
                >
                    <span class="size-3 shrink-0 rounded-sm border" :style="{ backgroundColor: isHidden(type.key) ? 'transparent' : type.color, borderColor: type.color }" />
                    <span class="min-w-0 flex-1 truncate">{{ type.label }}</span>
                </button>
            </div>
        </div>
    </div>
</template>
