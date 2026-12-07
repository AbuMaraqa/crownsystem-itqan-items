<script setup lang="ts">
/**
 * «Colours and kg prices» of a weight category: its colours (price groups) and, for each price list,
 * the kg sell and buy price. Every item of the category in that colour is priced by this row, so the
 * kg price is never typed on an item. A colour with items is deactivated, not removed (the server
 * refuses). Saved with its own form (CategoryColourService).
 *
 * As in common ERPs: a colour is a value of the «Colour» attribute, the category picks its colours, and
 * every profile of the category has one variant per colour. A colour added here can create its variant
 * for every profile at once, and «Create missing» completes the profiles that lack it.
 */
import { router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

import Checkbox from '@/Components/form/Checkbox.vue';
import { controlClasses } from '@/Components/form/controlClasses';
import MultiSelect from '@/Components/form/MultiSelect.vue';
import type { Option } from '@/Components/form/SelectInput.vue';
import TextInput from '@/Components/form/TextInput.vue';
import Alert from '@/Components/ui/Alert.vue';
import Button from '@/Components/ui/Button.vue';
import Card from '@/Components/ui/Card.vue';
import Switch from '@/Components/ui/Switch.vue';
import { can, t } from '@/lib/i18n';
import { Plus, Trash2 } from '@/lib/icons';
import { route } from '@/lib/route';

export interface PriceListColumn {
    id: number;
    name: string;
}

/** A saved colour of the category (CategoryColours::forCategory). An empty PHP map arrives as a list. */
export interface ColourRow {
    id: number;
    finish_id: number;
    name: string;
    /** The colour's number in the category: «00448-1». */
    code: string;
    swatch: string | null;
    is_active: boolean;
    used: number;
    /** Active profiles of the category without a variant in this colour (0 for «No colour»). */
    missing: number;
    prices: Record<string, { sell: string | null; buy: string | null }> | never[];
}

interface FormRow {
    id: number | null;
    finish_id: number | null;
    /** Shown; sent only for a new colour typed by name. */
    name: string;
    /** Given on saving; empty for a new colour. */
    code: string;
    swatch: string | null;
    is_active: boolean;
    used: number;
    missing: number;
    prices: Record<string, { sell: string; buy: string }>;
}

/** profiles: the active weight profiles of the category; each gets one variant per colour. */
const props = defineProps<{ categoryId: number; colours: ColourRow[]; profiles: number; priceLists: PriceListColumn[]; finishes: Option[] }>();

function toRows(colours: ColourRow[]): FormRow[] {
    return colours.map((colour) => ({
        id: colour.id,
        finish_id: colour.finish_id,
        name: colour.name,
        code: colour.code,
        swatch: colour.swatch,
        is_active: colour.is_active,
        used: colour.used,
        missing: colour.missing,
        prices: Object.fromEntries(
            props.priceLists.map((list) => {
                const saved = Array.isArray(colour.prices) ? undefined : colour.prices[String(list.id)];

                return [String(list.id), { sell: saved?.sell ?? '', buy: saved?.buy ?? '' }];
            }),
        ),
    }));
}

const form = useForm<{ rows: FormRow[] }>({ rows: toRows(props.colours) });
const errors = computed(() => form.errors as Record<string, string | undefined>);
const rowError = (index: number, field: string): string | undefined => errors.value[`rows.${index}.${field}`];

const emptyPrices = (): FormRow['prices'] => Object.fromEntries(props.priceLists.map((list) => [String(list.id), { sell: '', buy: '' }]));

/** A colour from the list joins once. */
const choosable = computed(() => props.finishes.filter((finish) => !form.rows.some((row) => String(row.finish_id) === String(finish.value))));
const chosenFinish = ref<string | number | null>(null);
const newName = ref('');

function addFinish(): void {
    const finish = props.finishes.find((option) => String(option.value) === String(chosenFinish.value));

    if (!finish) return;

    form.rows.push({ id: null, finish_id: Number(finish.value), name: finish.label, code: '', swatch: null, is_active: true, used: 0, missing: 0, prices: emptyPrices() });
    chosenFinish.value = null;
}

function addNew(): void {
    const name = newName.value.trim();

    if (name === '') return;

    form.rows.push({ id: null, finish_id: null, name, code: '', swatch: null, is_active: true, used: 0, missing: 0, prices: emptyPrices() });
    newName.value = '';
}

/**
 * New colours get their item for every profile on saving only when ticked. Off by default: a profile
 * gets a colour item in the colours it is really sold in, not in every colour of the category.
 */
const canCreateVariants = can('Product Create');
const createVariants = ref(false);
const offersVariants = computed(() => canCreateVariants && props.profiles > 0 && form.rows.some((row) => row.id === null));

/** After the server answers, the saved rows take its variant counts; unsaved edits stay. */
function refreshCounts(): void {
    const saved = new Map(props.colours.map((colour) => [colour.id, colour]));

    for (const row of form.rows) {
        const colour = row.id === null ? undefined : saved.get(row.id);

        if (colour) {
            row.used = colour.used;
            row.missing = colour.missing;
        }
    }
}

const completing = ref<number | null>(null);

function createMissing(row: FormRow): void {
    if (row.id === null) return;

    completing.value = row.id;
    router.post(route('categories.colours.variants', props.categoryId), { group_ids: [row.id] }, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: refreshCounts,
        onFinish: () => (completing.value = null),
    });
}

function removeRow(index: number): void {
    form.rows.splice(index, 1);
    form.clearErrors();
}

function submit(): void {
    form.transform((data) => ({
        rows: data.rows.map((row) => ({
            id: row.id,
            finish_id: row.finish_id,
            ...(row.finish_id === null ? { name: row.name } : {}),
            is_active: row.is_active,
            prices: row.prices,
        })),
        create_variants: offersVariants.value && createVariants.value,
    })).put(route('categories.colours.update', props.categoryId), {
        preserveScroll: true,
        onSuccess: () => {
            form.rows = toRows(props.colours);
            form.defaults();
        },
    });
}

const cell = [controlClasses, 'h-control-sm w-24 text-end font-mono tabular-nums'];
</script>

<template>
    <Card :title="t('Colours and kg prices')">
        <form class="grid gap-4" @submit.prevent="submit">
            <ol class="grid gap-1 text-sm text-muted">
                <li>{{ t('1. Each colour is a value of the Colour attribute (the Colours page).') }}</li>
                <li>{{ t('2. Here the category picks its colours and the kg price of each; every item of the category in that colour follows it.') }}</li>
                <li>{{ t('3. A profile gets a colour item only in the colours it is sold in: from the profile card, or with the «missing» button here. Each colour item has its own stock and cost. A colour that has items is deactivated, not removed.') }}</li>
            </ol>

            <Alert v-if="!priceLists.length" tone="warning">{{ t('There are no active price lists yet.') }}</Alert>

            <div v-if="form.rows.length" class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-xs text-muted">
                            <th rowspan="2" class="px-2 py-1.5 text-start align-bottom font-medium">{{ t('Colour') }}</th>
                            <th v-for="list in priceLists" :key="list.id" colspan="2" class="border-s border-line px-2 py-1.5 text-center font-medium">{{ list.name }}</th>
                            <th rowspan="2" class="px-2 py-1.5 text-center align-bottom font-medium">{{ t('Variants') }}</th>
                            <th rowspan="2" class="px-2 py-1.5 text-center align-bottom font-medium">{{ t('Active') }}</th>
                            <th rowspan="2" class="px-2 py-1.5"><span class="sr-only">{{ t('Delete') }}</span></th>
                        </tr>
                        <tr class="text-xs text-muted">
                            <template v-for="list in priceLists" :key="list.id">
                                <th class="border-s border-line px-2 py-1 text-end font-normal">{{ t('Sell') }}</th>
                                <th class="px-2 py-1 text-end font-normal">{{ t('Buy') }}</th>
                            </template>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(row, index) in form.rows" :key="row.id ?? `new-${row.finish_id ?? row.name}`" class="border-t border-line align-top">
                            <td class="px-2 py-2 font-medium whitespace-nowrap">
                                <span v-if="row.swatch" class="me-1.5 inline-block size-3 rounded-full border border-line align-middle" :style="{ backgroundColor: row.swatch }" />
                                {{ row.name }}
                                <bdi v-if="row.code" class="ms-1.5 font-mono text-xs font-normal text-muted" dir="ltr" :title="t('Colour Number')">{{ row.code }}</bdi>
                                <span v-if="row.id === null" class="ms-1 text-xs font-normal text-brand-600">{{ t('New') }}</span>
                                <p v-if="rowError(index, 'name') || rowError(index, 'finish_id')" class="text-xs font-normal text-danger" role="alert">{{ rowError(index, 'name') ?? rowError(index, 'finish_id') }}</p>
                            </td>
                            <template v-for="list in priceLists" :key="list.id">
                                <td class="border-s border-line px-1 py-1">
                                    <input v-model="row.prices[String(list.id)].sell" type="number" step="any" min="0" dir="ltr" :aria-label="`${list.name} — ${t('Sell')}`" :aria-invalid="!!rowError(index, `prices.${list.id}.sell`)" :class="cell" />
                                    <p v-if="rowError(index, `prices.${list.id}.sell`)" class="text-xs text-danger" role="alert">{{ rowError(index, `prices.${list.id}.sell`) }}</p>
                                </td>
                                <td class="px-1 py-1">
                                    <input v-model="row.prices[String(list.id)].buy" type="number" step="any" min="0" dir="ltr" :aria-label="`${list.name} — ${t('Buy')}`" :aria-invalid="!!rowError(index, `prices.${list.id}.buy`)" :class="cell" />
                                    <p v-if="rowError(index, `prices.${list.id}.buy`)" class="text-xs text-danger" role="alert">{{ rowError(index, `prices.${list.id}.buy`) }}</p>
                                </td>
                            </template>
                            <td class="px-2 py-2 text-center whitespace-nowrap">
                                <span class="font-mono tabular-nums">{{ row.used }}</span>
                                <Button
                                    v-if="row.id !== null && row.missing > 0 && canCreateVariants"
                                    variant="ghost"
                                    size="sm"
                                    class="ms-1"
                                    :loading="completing === row.id"
                                    :disabled="completing !== null"
                                    :title="t('Create this colour for the :count profiles that lack it', { count: row.missing })"
                                    @click="createMissing(row)"
                                >
                                    <Plus class="size-3.5" />{{ t(':count missing', { count: row.missing }) }}
                                </Button>
                            </td>
                            <td class="px-2 py-2 text-center"><Switch v-model="row.is_active" :aria-label="t('Active')" /></td>
                            <td class="px-1 py-1 text-end">
                                <Button variant="ghost" size="icon" :disabled="row.used > 0" :aria-label="row.used > 0 ? t('A colour that has items cannot be removed') : t('Delete')" @click="removeRow(index)">
                                    <Trash2 class="size-4" />
                                </Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-else class="text-sm text-muted">{{ t('No colours yet') }}</p>

            <p v-if="errors.rows" class="text-sm text-danger" role="alert">{{ errors.rows }}</p>

            <div class="grid gap-3 border-t border-line pt-4 md:grid-cols-2">
                <div class="flex items-end gap-2">
                    <MultiSelect v-model="chosenFinish" single class="min-w-0 flex-1" :label="t('Add a colour from the list')" :options="choosable" />
                    <Button :disabled="chosenFinish === null" @click="addFinish"><Plus class="size-4" />{{ t('Add') }}</Button>
                </div>
                <div class="flex items-end gap-2">
                    <TextInput v-model="newName" class="min-w-0 flex-1" :label="t('Or a new colour')" :placeholder="t('e.g. RAL 7016')" @keydown.enter.prevent="addNew" />
                    <Button :disabled="newName.trim() === ''" @click="addNew"><Plus class="size-4" />{{ t('Add') }}</Button>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-end gap-4">
                <Checkbox v-if="offersVariants" v-model="createVariants" :label="t('Create the new colours for every profile of this category (:count)', { count: profiles })" />
                <Button type="submit" variant="primary" :loading="form.processing" :disabled="!form.isDirty">{{ t('Save colours and prices') }}</Button>
            </div>
        </form>
    </Card>
</template>
