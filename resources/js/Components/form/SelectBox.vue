<script setup lang="ts">
/**
 * The select of the whole panel: one value from a list, with a search box. `SelectInput` is this
 * inside a `Field`; table filters, page sizes and document line cells use it bare.
 *
 *   <SelectBox v-model="line.location_id" :options="locations" :placeholder="t('No location')" size="compact" :aria-label="t('Location')" />
 *
 * - Closed it is a button with the chosen label. Click, Enter, Space, ↓ or ↑ opens it; a typed letter
 *   opens it with that letter already searched.
 * - Open: ↑ ↓ Home End move, Enter picks, Esc closes, Tab picks the option moved to (by typing or arrows)
 *   and goes on to the next field, like a native select. A click outside closes it.
 * - `placeholder` adds the empty choice (the value becomes null); it can be picked from the list, by the
 *   × on the control, or by Delete / Backspace on the closed control.
 * - Values compare as text, so a number value finds the option "5" and the reverse; the option's own
 *   value is what is emitted.
 * - Search: every typed word, anywhere in the label, through `normalizeSearch()` (Arabic letter forms,
 *   marks, Arabic-Indic digits). `matchValue` searches the value (a code) too. `searchable: false` drops
 *   the box for short fixed lists (page size, yes / no).
 * - `size`: `normal` (h-control, forms) or `compact` (h-control-sm, filters and table cells);
 *   `triggerClass` lets a row match its neighbours (e.g. `cellSelect` in document lines).
 * - The list is portalled (safe in table cells, modals and overflow containers), at least as wide as
 *   the control, and shows the first 200 matches: typing narrows the rest.
 */
import { ComboboxAnchor, ComboboxContent, ComboboxInput, ComboboxItem, ComboboxPortal, ComboboxRoot, ComboboxTrigger, ComboboxViewport } from 'reka-ui';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';

import { cn } from '@/lib/cn';
import { t } from '@/lib/i18n';
import { Check, ChevronDown, Search, X } from '@/lib/icons';
import { optionSearchText, matchesWords, normalizeSearch, searchWords } from '@/lib/searchText';

import type { Option } from './SelectInput.vue';

const props = withDefaults(
    defineProps<{
        options: Option[];
        /** Text of the empty choice. Without it a value must be chosen. */
        placeholder?: string;
        disabled?: boolean;
        size?: 'normal' | 'compact';
        searchable?: boolean;
        /** Also search the option value (a code). */
        matchValue?: boolean;
        invalid?: boolean;
        id?: string;
        ariaLabel?: string;
        /** Classes of the closed control, after the size's own (a later height wins). */
        triggerClass?: string;
    }>(),
    { size: 'normal', searchable: true },
);

const model = defineModel<string | number | null>();

/** The key of "no value": null, undefined and '' are all the empty choice. */
const EMPTY = '\u0000empty';
/** Rows drawn at once; typing finds the others. */
const LIMIT = 200;

const keyOf = (value: string | number | null | undefined): string => (value === null || value === undefined || value === '' ? EMPTY : String(value));

interface Entry {
    key: string;
    label: string;
    text: string;
    option: Option | null;
}

const open = ref(false);
const search = ref('');
/** The user typed or used the arrows since the list opened: Tab then picks the highlighted option. */
const moved = ref(false);

const root = useTemplateRef<{ highlightFirstItem?: () => void; highlightSelected?: () => void; highlightedElement?: HTMLElement }>('root');
/** ComboboxTrigger's `as-child` drops a ref put on the button itself: the button is the trigger's `$el`. */
const triggerRef = useTemplateRef<{ $el?: unknown }>('trigger');
const triggerEl = (): HTMLButtonElement | null => (triggerRef.value?.$el instanceof HTMLButtonElement ? triggerRef.value.$el : null);

const selectedKey = computed(() => keyOf(model.value));

const entries = computed<Entry[]>(() =>
    props.options.map((option) => ({ key: keyOf(option.value), label: String(option.label), text: optionSearchText(option, props.matchValue), option })),
);

const selected = computed(() => (selectedKey.value === EMPTY ? undefined : entries.value.find((entry) => entry.key === selectedKey.value)));

/** The empty choice, unless the list already has an option for "no value". */
const emptyEntry = computed<Entry | null>(() => {
    if (props.placeholder === undefined || entries.value.some((entry) => entry.key === EMPTY)) return null;

    return { key: EMPTY, label: props.placeholder, text: normalizeSearch(props.placeholder), option: null };
});

const words = computed(() => searchWords(search.value));

const matches = computed<Entry[]>(() => {
    const all = emptyEntry.value ? [emptyEntry.value, ...entries.value] : entries.value;

    return words.value.length ? all.filter((entry) => matchesWords(entry.text, words.value)) : all;
});

/** The first LIMIT matches, plus the chosen one so it can still be highlighted. */
const shown = computed<Entry[]>(() => {
    if (matches.value.length <= LIMIT) return matches.value;

    const head = matches.value.slice(0, LIMIT);
    const chosen = matches.value.find((entry) => entry.key === selectedKey.value);

    return chosen && !head.includes(chosen) ? [...head, chosen] : head;
});

const hiddenCount = computed(() => matches.value.length - shown.value.length);

/** The chosen label; else the empty choice's text, or "Select" while a value must still be chosen. */
const display = computed(() => selected.value?.label ?? props.placeholder ?? t('Select'));
const clearable = computed(() => props.placeholder !== undefined && selectedKey.value !== EMPTY && !props.disabled);

function choose(key: unknown): void {
    if (typeof key !== 'string') return;

    model.value = key === EMPTY ? null : (entries.value.find((entry) => entry.key === key)?.option?.value ?? null);
}

function clear(): void {
    choose(EMPTY);
    triggerEl()?.focus();
}

/** Opens through the trigger's own click, so the list highlights the chosen option and focuses the search. */
function openList(): void {
    if (!open.value && !props.disabled) triggerEl()?.click();
}

function onTriggerKeydown(event: KeyboardEvent): void {
    if (props.disabled || event.ctrlKey || event.metaKey) return;

    if (event.key === 'ArrowDown' || event.key === 'ArrowUp' || event.key === 'F4') {
        event.preventDefault();
        openList();
    } else if ((event.key === 'Delete' || event.key === 'Backspace') && clearable.value) {
        event.preventDefault();
        choose(EMPTY);
    } else if (props.searchable && !event.altKey && event.key.length === 1 && event.key !== ' ') {
        // A letter typed on the closed control starts the search (the next ones may land here before the box has focus).
        event.preventDefault();
        search.value = open.value ? search.value + event.key : event.key;
        openList();
    }
}

function onSearchKeydown(event: KeyboardEvent): void {
    if (event.key === 'Tab') {
        // Pick what the user moved to, then let the browser's Tab go on from the control, not from the list.
        const highlighted = root.value?.highlightedElement;
        if (moved.value && highlighted?.isConnected) choose(highlighted.dataset.key);

        triggerEl()?.focus();
        open.value = false;

        return;
    }

    if (['ArrowDown', 'ArrowUp', 'PageDown', 'PageUp', 'Home', 'End'].includes(event.key)) moved.value = true;
}

/** No search box: the list itself takes the keys (Tab leaves it the same way). */
function onListKeydown(event: KeyboardEvent): void {
    if (!props.searchable) onSearchKeydown(event);
}

watch(open, async (isOpen) => {
    if (!isOpen) {
        search.value = '';

        return;
    }

    moved.value = search.value !== '';
    await nextTick();
    requestAnimationFrame(() => {
        if (search.value) root.value?.highlightFirstItem?.();
        else root.value?.highlightSelected?.();
    });
});

/** The box gets focus with the letters already typed on the control: go on after them. */
function caretToEnd(event: FocusEvent): void {
    const box = event.target as HTMLInputElement;
    box.setSelectionRange(box.value.length, box.value.length);
}

watch(search, () => {
    if (!open.value) return;

    moved.value = true;
    void nextTick(() => root.value?.highlightFirstItem?.());
});

const sizes = {
    normal: { trigger: 'h-control px-3 text-[13px]', icon: 'size-4', item: 'px-2.5 py-2 text-[13px]', search: 'h-9 text-[13px]' },
    compact: { trigger: 'h-control-sm px-2 text-[13px]', icon: 'size-3.5', item: 'px-2 py-1.5 text-[13px]', search: 'h-8 text-[13px]' },
} as const;

const look = computed(() => sizes[props.size]);

const triggerClasses = computed(() =>
    cn(
        'flex w-full min-w-0 items-center gap-1.5 rounded-control border border-gray-200 bg-card text-start text-gray-950 shadow-theme-xs outline-none transition-[border-color,box-shadow]',
        'hover:border-gray-300 focus-visible:border-brand-300 focus-visible:shadow-focus-ring data-[state=open]:border-brand-300 data-[state=open]:shadow-focus-ring',
        'disabled:cursor-not-allowed disabled:bg-gray-50 disabled:text-gray-400',
        'aria-invalid:border-error-400 aria-invalid:focus-visible:shadow-[0_0_0_4px_rgb(239_68_68/0.12)]',
        'dark:border-gray-800 dark:text-white dark:hover:border-gray-700 dark:focus-visible:border-brand-500/50 dark:data-[state=open]:border-brand-500/50 dark:disabled:bg-white/[0.03] dark:aria-invalid:border-error-500/60',
        look.value.trigger,
        clearable.value && 'pe-7',
        props.triggerClass,
    ),
);
</script>

<template>
    <ComboboxRoot
        ref="root"
        v-model:open="open"
        :model-value="selectedKey"
        :disabled="disabled"
        ignore-filter
        class="group relative min-w-0"
        @update:model-value="choose"
    >
        <ComboboxAnchor as-child>
            <ComboboxTrigger ref="trigger" as-child>
                <button
                    :id="id"
                    type="button"
                    tabindex="0"
                    role="combobox"
                    :aria-label="ariaLabel"
                    :aria-invalid="invalid || undefined"
                    :disabled="disabled"
                    :class="triggerClasses"
                    @keydown="onTriggerKeydown"
                >
                    <span class="min-w-0 flex-1 truncate" :class="{ 'text-gray-400 dark:text-gray-500': !selected }">{{ display }}</span>
                    <ChevronDown :class="[look.icon, 'shrink-0 text-gray-400 transition-transform', { 'rotate-180': open }]" aria-hidden="true" />
                </button>
            </ComboboxTrigger>
        </ComboboxAnchor>

        <button
            v-if="clearable"
            type="button"
            tabindex="-1"
            class="absolute inset-y-0 end-6 my-auto hidden size-5 items-center justify-center rounded text-gray-400 group-focus-within:flex group-hover:flex hover:text-gray-700 dark:hover:text-gray-200"
            :aria-label="t('Clear')"
            @click.stop="clear"
        >
            <X class="size-3.5" />
        </button>

        <ComboboxPortal>
            <ComboboxContent
                position="popper"
                align="start"
                disable-outside-pointer-events
                :side-offset="4"
                :collision-padding="8"
                class="z-[100] flex max-h-[min(18rem,var(--reka-combobox-content-available-height))] w-max max-w-[max(var(--reka-combobox-trigger-width),min(20rem,calc(100vw-1rem)))] min-w-[var(--reka-combobox-trigger-width)] flex-col overflow-hidden rounded-control border border-line bg-card text-ink shadow-theme-lg"
                @keydown="onListKeydown"
            >
                <div v-if="searchable" class="flex shrink-0 items-center gap-2 border-b border-line px-2.5">
                    <Search class="size-4 shrink-0 text-gray-400" aria-hidden="true" />
                    <ComboboxInput
                        v-model="search"
                        :display-value="() => search"
                        :placeholder="t('Search...')"
                        :aria-label="ariaLabel ?? t('Search...')"
                        :class="[look.search, 'w-full min-w-0 bg-transparent text-ink outline-none placeholder:text-gray-400 dark:placeholder:text-gray-500']"
                        @keydown="onSearchKeydown"
                        @focus="caretToEnd"
                    />
                </div>
                <ComboboxViewport class="min-h-0 flex-1 overflow-y-auto p-1">
                    <ComboboxItem
                        v-for="entry in shown"
                        :key="entry.key"
                        :value="entry.key"
                        :text-value="entry.label"
                        :data-key="entry.key"
                        :class="[
                            look.item,
                            'flex cursor-pointer items-center gap-2 rounded-md break-words select-none data-[highlighted]:bg-gray-100 dark:data-[highlighted]:bg-white/[0.06]',
                            entry.key === EMPTY ? 'text-gray-500 dark:text-gray-400' : 'text-gray-800 data-[state=checked]:font-medium dark:text-gray-200',
                        ]"
                    >
                        <span class="min-w-0 flex-1">{{ entry.label }}</span>
                        <Check v-if="entry.key === selectedKey && entry.key !== EMPTY" class="size-4 shrink-0 text-brand-500" aria-hidden="true" />
                    </ComboboxItem>
                    <p v-if="!shown.length" class="px-2 py-3 text-center text-[13px] text-muted">{{ t('No results') }}</p>
                    <p v-else-if="hiddenCount > 0" class="border-t border-line px-2 pt-2 pb-1 text-center text-xs text-muted">
                        {{ t('Showing the first :count results. Type to narrow them down.', { count: LIMIT }) }}
                    </p>
                </ComboboxViewport>
            </ComboboxContent>
        </ComboboxPortal>
    </ComboboxRoot>
</template>
