<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';

import { t } from '@/lib/i18n';
import { CalendarDays } from '@/lib/icons';

import type { CalendarEvent, CalendarPayload } from './types';
import { fetchCalendarEvents, isoDate, useCalendarFilter } from './useCalendar';

/**
 * The dates of the coming days, day by day (the same events as the calendar, the same hidden types).
 * Light: no FullCalendar, so the home page shows it at once.
 */
const props = withDefaults(defineProps<{ calendar: CalendarPayload; days?: number; limit?: number }>(), { days: 14, limit: 12 });

const page = usePage();
const { hidden } = useCalendarFilter();
const events = ref<CalendarEvent[]>([]);
const loading = ref(true);
const failed = ref(false);

const today = new Date();
const todayKey = isoDate(today);
const tomorrowKey = isoDate(new Date(today.getFullYear(), today.getMonth(), today.getDate() + 1));

const typeOf = (key: string) => props.calendar.types.find((type) => type.key === key);

const visible = computed(() => events.value.filter((event) => !hidden.value.includes(event.type)));

const days = computed(() => {
    const map = new Map<string, CalendarEvent[]>();
    visible.value.slice(0, props.limit).forEach((event) => map.set(event.date, [...(map.get(event.date) ?? []), event]));

    return [...map.entries()].map(([date, items]) => ({ date, items }));
});

const more = computed(() => Math.max(0, visible.value.length - props.limit));

const dayFormat = computed(() => new Intl.DateTimeFormat(`${page.props.locale as string}-u-nu-latn`, { weekday: 'long', day: 'numeric', month: 'long' }));

function dayTitle(date: string): string {
    if (date === todayKey) return t('Today');
    if (date === tomorrowKey) return t('Tomorrow');

    const [year, month, day] = date.split('-').map(Number);

    return dayFormat.value.format(new Date(year, month - 1, day));
}

async function load(): Promise<void> {
    const end = new Date(today.getFullYear(), today.getMonth(), today.getDate() + props.days);

    try {
        events.value = await fetchCalendarEvents(props.calendar.url, todayKey, isoDate(end));
        failed.value = false;
    } catch {
        failed.value = true;
    } finally {
        loading.value = false;
    }
}

onMounted(load);
watch(() => props.calendar.url, load);
</script>

<template>
    <div>
        <div v-if="loading" class="space-y-3" aria-hidden="true">
            <div v-for="i in 4" :key="i" class="h-12 animate-pulse rounded-lg bg-gray-100 dark:bg-white/5" />
        </div>

        <p v-else-if="failed" class="text-sm text-danger">{{ t('Could not load the calendar.') }}</p>

        <div v-else-if="!days.length" class="flex flex-col items-center gap-2 py-8 text-center text-sm text-muted">
            <CalendarDays class="size-8 text-gray-300 dark:text-gray-600" />
            {{ t('Nothing is due in the coming :days days.', { days: props.days }) }}
        </div>

        <ol v-else class="space-y-4">
            <li v-for="day in days" :key="day.date">
                <p class="mb-1.5 text-xs font-semibold" :class="day.date === todayKey ? 'text-brand-600 dark:text-brand-400' : 'text-muted'">{{ dayTitle(day.date) }}</p>
                <ul class="space-y-1.5">
                    <li v-for="event in day.items" :key="event.id">
                        <component
                            :is="event.url ? Link : 'div'"
                            :href="event.url ?? undefined"
                            class="flex items-start gap-2.5 rounded-lg border border-line px-3 py-2 transition-colors"
                            :class="{ 'hover:bg-gray-50 dark:hover:bg-white/[0.03]': event.url }"
                        >
                            <span class="mt-1.5 size-2 shrink-0 rounded-full" :style="{ backgroundColor: typeOf(event.type)?.color }" />
                            <span class="min-w-0 flex-1">
                                <span class="flex items-baseline justify-between gap-2">
                                    <bdi class="truncate text-sm font-medium text-ink">{{ event.reference }}</bdi>
                                    <span class="shrink-0 text-[11px]" :style="{ color: typeOf(event.type)?.color }">{{ event.label }}</span>
                                </span>
                                <span v-if="event.party" class="block truncate text-xs text-muted">{{ event.party }}</span>
                            </span>
                        </component>
                    </li>
                </ul>
            </li>
        </ol>

        <p v-if="more" class="mt-3 text-xs text-muted">{{ t('And :count more', { count: more }) }}</p>
    </div>
</template>
