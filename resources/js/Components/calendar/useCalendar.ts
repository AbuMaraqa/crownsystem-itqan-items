import { ref, watch } from 'vue';

import type { CalendarEvent } from './types';

const STORAGE_KEY = 'calendar.hidden-types';
/** A range fetched again within this time comes from memory (moving back and forth between months). */
const CACHE_MS = 60_000;

function readHidden(): string[] {
    try {
        const value = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? '[]');

        return Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string') : [];
    } catch {
        return [];
    }
}

/** The types the user turned off: one list for the calendar page and the home widget, kept between visits. */
const hidden = ref<string[]>(typeof window === 'undefined' ? [] : readHidden());

watch(hidden, (value) => {
    try {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(value));
    } catch {
        // Private mode: the choice lasts for this page only.
    }
});

const cache = new Map<string, { at: number; events: Promise<CalendarEvent[]> }>();

export function useCalendarFilter() {
    const isHidden = (key: string): boolean => hidden.value.includes(key);

    function toggle(key: string): void {
        hidden.value = isHidden(key) ? hidden.value.filter((item) => item !== key) : [...hidden.value, key];
    }

    /** Show only the given types, or all of them again when they are the only ones shown already. */
    function only(keys: string[], all: string[]): void {
        const shown = all.filter((key) => !isHidden(key));
        const alreadyOnly = shown.length === keys.length && keys.every((key) => shown.includes(key));

        hidden.value = alreadyOnly ? [] : all.filter((key) => !keys.includes(key));
    }

    return { hidden, isHidden, toggle, only };
}

/** The events of a range (CalendarController::events), dates as Y-m-d. */
export function fetchCalendarEvents(url: string, start: string, end: string): Promise<CalendarEvent[]> {
    const key = `${url}|${start}|${end}`;
    const cached = cache.get(key);

    if (cached && Date.now() - cached.at < CACHE_MS) return cached.events;

    const target = new URL(url);
    target.searchParams.set('start', start);
    target.searchParams.set('end', end);

    const events = fetch(target, { headers: { Accept: 'application/json' }, credentials: 'same-origin' }).then(async (response) => {
        if (!response.ok) throw new Error(String(response.status));

        return ((await response.json()) as { data: CalendarEvent[] }).data;
    });

    cache.set(key, { at: Date.now(), events });
    events.catch(() => cache.delete(key));

    return events;
}

/** Y-m-d of a local date. */
export function isoDate(date: Date): string {
    const pad = (value: number) => String(value).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}
