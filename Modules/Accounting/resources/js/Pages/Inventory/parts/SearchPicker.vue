<script setup lang="ts" generic="T extends Option">
import { computed, onBeforeUnmount, ref, shallowRef, useId } from 'vue';

import Field from '@/Components/form/Field.vue';
import ItemOption from '@/Components/form/ItemOption.vue';
import { controlClasses } from '@/Components/form/controlClasses';
import { t } from '@/lib/i18n';
import { QrCode, Search } from '@/lib/icons';

import { getJson } from './api';
import { REQUEST_LIMIT } from './keyedSync';
import type { Option } from './types';

/**
 * A search box with its results under it, for the barcode scanner too: Enter takes the first
 * result. `url` answers `?q=term` with `[{ value, label, ... }]`; the box clears after a pick.
 * A price group (`kind: 'group'`, Support\ItemSearch::picker()) opens: only its sub-items are then
 * searched. A code on several items waits for the user to choose one.
 */
const props = withDefaults(
    defineProps<{
        url: string;
        label?: string;
        placeholder?: string;
        scanner?: boolean;
        disabled?: boolean;
        /** Search with an empty box too (the list of open orders). */
        searchEmpty?: boolean;
    }>(),
    { scanner: false, disabled: false, searchEmpty: false },
);

const emit = defineEmits<{
    pick: [option: T];
    /** Enter or a scan: its search and pick; rejects when the search failed, so nothing was picked. */
    enter: [term: string, work: Promise<void>];
}>();

const id = useId();
const term = ref('');
const open = ref(false);
const loading = ref(false);
const failed = ref(false);
const input = shallowRef<HTMLInputElement | null>(null);
const results = shallowRef<T[]>([]);
const group = shallowRef<T | null>(null);
const back = computed<Option>(() => ({ value: 'back', label: group.value?.label ?? '', kind: 'back' }));
const highlight = ref(0);
let timer: ReturnType<typeof setTimeout> | undefined;
let request: AbortController | undefined;

/** False when the search failed or a newer one replaced it. */
function load(): Promise<boolean> {
    request?.abort();

    const current = new AbortController();
    request = current;
    failed.value = false;

    if (term.value.trim() === '' && !props.searchEmpty && !group.value) {
        results.value = [];

        return Promise.resolve(true);
    }

    loading.value = true;
    const deadline = setTimeout(() => current.abort(), REQUEST_LIMIT);
    const separator = props.url.includes('?') ? '&' : '?';
    const inside = group.value ? `&group_id=${group.value.group_id}` : '';

    return getJson<T[]>(`${props.url}${separator}q=${encodeURIComponent(term.value.trim())}${inside}`, current.signal)
        .then((found) => {
            results.value = found;
            // Nothing typed in an opened group: Enter takes nothing until an arrow picks a row.
            highlight.value = group.value && term.value.trim() === '' ? -1 : 0;

            return true;
        })
        .catch(() => {
            // A newer search replaced this one, or it failed or took too long: the list stays as it is.
            failed.value = request === current;

            return false;
        })
        .finally(() => {
            clearTimeout(deadline);
            loading.value = false;
        });
}

function onInput(value: string): void {
    term.value = value;
    open.value = true;
    highlight.value = 0;
    clearTimeout(timer);
    timer = setTimeout(load, 250);
}

function onFocus(): void {
    open.value = true;

    if ((props.searchEmpty || group.value) && !results.value.length) load();
}

function pick(option: T): void {
    term.value = '';
    results.value = [];

    if (option.kind === 'group') {
        group.value = option;
        void load();

        return;
    }

    emit('pick', option);
    // An opened group stays open, to add more of its sub-items.
    if (group.value) void load();
    else open.value = false;
}

function leaveGroup(): void {
    group.value = null;
    term.value = '';
    results.value = [];
    open.value = false;
}

function move(step: number): void {
    highlight.value = Math.max(0, Math.min(highlight.value + step, results.value.length - 1));
}

function onEscape(): void {
    if (group.value) leaveGroup();
    else open.value = false;
}

let searched = '';

/** The scanner types the code then Enter: search now and take the first result (or the highlighted one). */
async function onEnter(): Promise<void> {
    clearTimeout(timer);

    const entered = term.value.trim();
    const work = take();

    if (entered) emit('enter', entered, work);

    await work.catch(() => {});

    // The next scan replaces the code that failed, unless it is already being typed.
    const box = input.value;

    if (box && failed.value && term.value.trim() === entered && document.activeElement === box) box.select();
}

/** Searches what was entered, then picks; rejects when the search failed. */
async function take(): Promise<void> {
    // Nothing typed in a group, or the list of a code on several items is already shown: Enter takes the highlighted one.
    const asked = (group.value !== null && term.value.trim() === '') || (term.value !== '' && searched === term.value && results.value.length > 0);

    if (!asked) {
        const at = highlight.value;

        // The list may be an earlier search's: never pick from it.
        if (!(await load())) throw new Error('Search failed');

        highlight.value = Math.max(0, Math.min(at, results.value.length - 1));
        searched = term.value;

        // A scanned item outside the opened group is found too.
        if (group.value && !results.value.length) {
            group.value = null;

            if (!(await load())) throw new Error('Search failed');
        }

        if (results.value.filter((option) => option.exact).length > 1) {
            open.value = true;

            return;
        }
    }

    searched = '';
    if (results.value[highlight.value]) pick(results.value[highlight.value]);
}

function close(): void {
    setTimeout(() => (open.value = false), 150);
}

onBeforeUnmount(() => {
    clearTimeout(timer);
    request?.abort();
});
</script>

<template>
    <Field :id="id" :label="label">
        <div class="relative">
            <span class="pointer-events-none absolute inset-y-0 start-0 flex items-center ps-3 text-gray-400">
                <QrCode v-if="scanner" class="size-4" />
                <Search v-else class="size-4" />
            </span>
            <input
                :id="id"
                ref="input"
                :value="term"
                type="search"
                autocomplete="off"
                :disabled="disabled"
                :placeholder="placeholder"
                :class="[controlClasses, 'h-control ps-9']"
                @input="onInput(($event.target as HTMLInputElement).value)"
                @focus="onFocus"
                @blur="close"
                @keydown.enter.prevent="onEnter"
                @keydown.down.prevent="move(1)"
                @keydown.up.prevent="move(-1)"
                @keydown.escape="onEscape"
            />
            <div
                v-if="open && (term.trim() !== '' || searchEmpty || group)"
                class="absolute z-30 mt-1 max-h-72 w-full overflow-auto rounded-lg border border-line bg-card py-1 shadow-theme-lg"
            >
                <button v-if="group" type="button" class="flex w-full border-b border-line px-3 py-2 text-start text-sm hover:bg-brand-50 dark:hover:bg-brand-500/10" @mousedown.prevent="leaveGroup">
                    <ItemOption :option="back" />
                </button>
                <button
                    v-for="(option, index) in results"
                    :key="option.value"
                    type="button"
                    class="flex w-full items-center justify-between gap-3 px-3 py-2 text-start text-sm hover:bg-brand-50 dark:hover:bg-brand-500/10"
                    :class="{ 'bg-brand-50 dark:bg-brand-500/10': index === highlight }"
                    @mousedown.prevent="pick(option)"
                >
                    <slot name="option" :option="option"><ItemOption :option="option" /></slot>
                </button>
                <div v-if="failed && !loading" class="px-3 py-3 text-sm text-error-600" role="alert">{{ t('The search failed. Try again.') }}</div>
                <div v-else-if="!results.length" class="px-3 py-3 text-sm text-muted">{{ loading ? t('Loading...') : t('No items found') }}</div>
            </div>
        </div>
    </Field>
</template>
