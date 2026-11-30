<script setup lang="ts">
import { defineAsyncComponent } from 'vue';

import CalendarFilters from '@/Components/calendar/CalendarFilters.vue';
import type { CalendarPayload } from '@/Components/calendar/types';
import UpcomingEvents from '@/Components/calendar/UpcomingEvents.vue';
import Card from '@/Components/ui/Card.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import { t } from '@/lib/i18n';
import { CalendarDays } from '@/lib/icons';

// FullCalendar is heavy: loaded on its own.
const EventCalendar = defineAsyncComponent(() => import('@/Components/calendar/EventCalendar.vue'));

defineOptions({ layout: AdminLayout });

/** Null when no source of dates is open to the user (CalendarService::payloadFor). */
defineProps<{ calendar: CalendarPayload | null }>();
</script>

<template>
    <PageHeader :title="t('Calendar')" :description="t('Every date in the system in one place: deliveries, due dates, cheques and production.')" />

    <div v-if="!calendar" class="flex min-h-60 flex-col items-center justify-center gap-3 rounded-xl border border-dashed border-line p-6 text-center text-sm text-muted">
        <CalendarDays class="size-10 text-gray-300 dark:text-gray-600" />
        {{ t('There are no dates you can see yet.') }}
    </div>

    <div v-else class="grid grid-cols-12 gap-4 md:gap-6">
        <div class="col-span-12 lg:col-span-8 2xl:col-span-9">
            <Card>
                <EventCalendar :calendar="calendar" />
            </Card>
        </div>

        <aside class="col-span-12 space-y-4 md:space-y-6 lg:col-span-4 2xl:col-span-3">
            <Card :title="t('Coming 14 days')">
                <UpcomingEvents :calendar="calendar" :days="14" :limit="20" />
            </Card>
            <Card :title="t('Show on the calendar')" :description="t('Click a type to hide or show it.')">
                <CalendarFilters :types="calendar.types" />
            </Card>
        </aside>
    </div>
</template>
