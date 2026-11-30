<script setup lang="ts">
import { Calendar, type EventInput } from '@fullcalendar/core';
import arLocale from '@fullcalendar/core/locales/ar';
import dayGridPlugin from '@fullcalendar/daygrid';
import listPlugin from '@fullcalendar/list';
import { router, usePage } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';

import { t } from '@/lib/i18n';

import type { CalendarPayload } from './types';
import { fetchCalendarEvents, isoDate, useCalendarFilter } from './useCalendar';

/**
 * The system calendar (CalendarService): every dated document the user may see, coloured by type.
 * Heavy (FullCalendar): pages load it with defineAsyncComponent. `compact` is the home widget.
 */
const props = defineProps<{ calendar: CalendarPayload; compact?: boolean }>();

const page = usePage();
const element = ref<HTMLElement>();
const failed = ref(false);
const { hidden } = useCalendarFilter();
let instance: Calendar | null = null;

const typeOf = (key: string) => props.calendar.types.find((type) => type.key === key);

async function load(info: { start: Date; end: Date }): Promise<EventInput[]> {
    const events = await fetchCalendarEvents(props.calendar.url, isoDate(info.start), isoDate(info.end));
    failed.value = false;

    return events
        .filter((event) => !hidden.value.includes(event.type))
        .map((event) => {
            const type = typeOf(event.type);

            return {
                id: event.id,
                title: event.title,
                start: event.date,
                allDay: true,
                url: event.url ?? undefined,
                backgroundColor: type?.tint,
                borderColor: type?.color,
                textColor: type?.color,
                extendedProps: { party: event.party },
            };
        });
}

onMounted(() => {
    if (!element.value) return;

    const rtl = page.props.dir === 'rtl';
    const narrow = window.matchMedia('(max-width: 640px)').matches;

    instance = new Calendar(element.value, {
        plugins: [dayGridPlugin, listPlugin],
        initialView: narrow ? 'listMonth' : 'dayGridMonth',
        locales: [arLocale],
        locale: page.props.locale as string,
        direction: rtl ? 'rtl' : 'ltr',
        firstDay: rtl ? 6 : 0,
        buttonText: { today: t('Today'), month: t('Month'), week: t('Week'), list: t('List') },
        height: 'auto',
        displayEventTime: false,
        dayMaxEventRows: props.compact ? 2 : 4,
        headerToolbar: props.compact
            ? { start: 'prev,next today', center: 'title', end: 'dayGridMonth,listMonth' }
            : { start: 'prev,next today', center: 'title', end: 'dayGridMonth,dayGridWeek,listMonth' },
        views: { listMonth: { buttonText: t('List') }, dayGridWeek: { buttonText: t('Week') } },
        noEventsText: t('No dates in this period.'),
        events: (info, success, failure) => {
            load(info)
                .then(success)
                .catch((error: Error) => {
                    failed.value = true;
                    failure(error);
                });
        },
        // The party on hover: the cell has room for the reference and the type only.
        eventDidMount: (info) => {
            const party = info.event.extendedProps.party as string | null;
            info.el.title = party ? `${info.event.title} — ${party}` : info.event.title;
        },
        eventClick: (info) => {
            info.jsEvent.preventDefault();
            if (info.event.url) router.visit(info.event.url);
        },
    });

    instance.render();
});

watch(hidden, () => instance?.refetchEvents());

onBeforeUnmount(() => instance?.destroy());
</script>

<template>
    <div>
        <p v-if="failed" class="mb-3 text-sm text-danger">{{ t('Could not load the calendar.') }}</p>
        <div ref="element" class="event-calendar text-sm" :class="{ 'is-compact': compact }" />
    </div>
</template>

<style scoped>
/* FullCalendar colors follow the panel tokens, light and dark. */
.event-calendar {
    --fc-border-color: var(--line);
    --fc-page-bg-color: var(--card);
    --fc-neutral-bg-color: var(--surface);
    --fc-list-event-hover-bg-color: var(--surface);
    --fc-today-bg-color: color-mix(in srgb, var(--color-brand-500) 8%, transparent);
    --fc-button-bg-color: var(--card);
    --fc-button-border-color: var(--line);
    --fc-button-text-color: var(--ink);
    --fc-button-hover-bg-color: var(--surface);
    --fc-button-hover-border-color: var(--line);
    --fc-button-active-bg-color: var(--color-brand-500);
    --fc-button-active-border-color: var(--color-brand-500);
}

.event-calendar :deep(.fc-toolbar-title) {
    font-size: 1rem;
    font-weight: 600;
}

.event-calendar :deep(.fc-button) {
    border-radius: var(--radius-control);
    font-size: 0.8125rem;
    box-shadow: none;
}

.event-calendar :deep(.fc-button-active) {
    color: #fff;
}

.event-calendar :deep(.fc-daygrid-event) {
    border-radius: 4px;
    padding-inline: 4px;
    font-size: 0.75rem;
    cursor: pointer;
}

.event-calendar :deep(.fc-day-today .fc-daygrid-day-number) {
    border-radius: 9999px;
    background: var(--color-brand-500);
    color: #fff;
    min-width: 1.6rem;
    text-align: center;
}

.event-calendar.is-compact :deep(.fc-toolbar.fc-header-toolbar) {
    margin-bottom: 0.75rem;
}

.event-calendar.is-compact :deep(.fc-daygrid-day-frame) {
    min-height: 4.5rem;
}
</style>
