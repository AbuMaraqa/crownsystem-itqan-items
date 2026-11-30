<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

import Button from '@/Components/ui/Button.vue';
import { t } from '@/lib/i18n';
import { CalendarDays } from '@/lib/icons';

/** The top of the home page: a greeting by the time of day, today's date, and the way to the calendar. */
defineProps<{ calendarUrl: string | null }>();

const page = usePage();

const name = computed(() => ((page.props.auth as { user?: { name?: string } | null })?.user?.name ?? '').split(' ')[0]);

const greeting = computed(() => {
    const morning = new Date().getHours() < 12;

    if (!name.value) return morning ? t('Good morning') : t('Good evening');

    return morning ? t('Good morning, :name', { name: name.value }) : t('Good evening, :name', { name: name.value });
});

const today = computed(() =>
    new Intl.DateTimeFormat(`${page.props.locale as string}-u-nu-latn`, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }).format(new Date()),
);
</script>

<template>
    <section class="relative overflow-hidden rounded-2xl border border-brand-100 bg-gradient-to-br from-brand-50 via-card to-card p-5 shadow-card md:p-6 dark:border-brand-500/20 dark:from-brand-500/10">
        <!-- A soft dotted field on the far edge, the banner's only ornament. -->
        <svg class="pointer-events-none absolute -end-10 -top-10 size-56 text-brand-200/60 dark:text-brand-500/10" viewBox="0 0 200 200" aria-hidden="true">
            <defs>
                <pattern id="welcome-dots" width="14" height="14" patternUnits="userSpaceOnUse"><circle cx="2" cy="2" r="1.6" fill="currentColor" /></pattern>
                <radialGradient id="welcome-fade"><stop offset="0" stop-color="#fff" /><stop offset="1" stop-color="#fff" stop-opacity="0" /></radialGradient>
                <mask id="welcome-mask"><rect width="200" height="200" fill="url(#welcome-fade)" /></mask>
            </defs>
            <rect width="200" height="200" fill="url(#welcome-dots)" mask="url(#welcome-mask)" />
        </svg>

        <div class="relative flex flex-wrap items-center justify-between gap-4">
            <div class="min-w-0">
                <p class="text-sm font-medium text-brand-600 dark:text-brand-400">{{ today }}</p>
                <h1 class="mt-1 text-2xl font-semibold tracking-tight text-gray-950 dark:text-white">{{ greeting }}</h1>
                <p class="mt-1 text-sm text-muted">{{ t('Everything you need today, in one place.') }}</p>
            </div>

            <Button v-if="calendarUrl" :href="calendarUrl" variant="primary"><CalendarDays />{{ t('Open the calendar') }}</Button>
        </div>
    </section>
</template>
