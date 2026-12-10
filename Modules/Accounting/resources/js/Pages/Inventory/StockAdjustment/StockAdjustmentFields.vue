<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';

import SelectBox from '@/Components/form/SelectBox.vue';
import SelectInput from '@/Components/form/SelectInput.vue';
import TextInput from '@/Components/form/TextInput.vue';
import Button from '@/Components/ui/Button.vue';
import Card from '@/Components/ui/Card.vue';
import { confirm } from '@/lib/confirm';
import { can, t } from '@/lib/i18n';
import { Info, List, PlusSmall, Trash2 } from '@/lib/icons';
import { route } from '@/lib/route';

import { cellSelect, iconButton, numberInput } from '../../parts/items-grid/classes';
import { getJson } from '../parts/api';
import DocumentAlert from '../parts/DocumentAlert.vue';
import LinesTable from '../parts/LinesTable.vue';
import SearchPicker from '../parts/SearchPicker.vue';
import { groupIdOf, groupIds, groupRowOf, num, productIds, qty, qtyOrDash, type Option, type WarehouseContext } from '../parts/types';
import { usePickedLoads } from '../parts/usePickedLoads';
import { useWarehouseLevels } from '../parts/useWarehouseLevels';
import type { AdjustmentForm, AdjustmentLine } from './types';

/**
 * Opening balance, stock count or adjustment, shared by the add and edit pages. A count loads the
 * warehouse's items (or one aluminium type) with their system balance; the counted quantity is
 * typed and the difference shows before posting. The difference at posting time, the cost and the
 * journal entry are StockAdjustmentService's.
 *
 * A price group (category × colour) has a kg row of its own, typed in the group's header: the
 * opening kg with its cost per kg, the weighed kg in a count, or the kg added/removed. Its colours
 * stay piece rows under it. Adding a colour adds its group's kg row; removing the kg row keeps
 * the colours (the header's + adds it again).
 */
const props = defineProps<{
    form: InertiaForm<AdjustmentForm>;
    context: WarehouseContext;
    warehouseOptions: Option[];
    typeOptions: Option[];
    canSeeCost: boolean;
    readonly: boolean;
    /** The type cannot change once saved. */
    saved?: boolean;
}>();

const { context, refresh, groupKg } = useWarehouseLevels(
    'adjustments',
    () => props.context,
    () => props.form.warehouse_id,
    () => props.form.items,
);

const isCount = computed(() => props.form.type === 'count');
const isOpening = computed(() => props.form.type === 'opening');
// A typed cost on a surplus (adjustment or count) needs its own permission; without it the surplus enters at the last FIFO cost.
const canTypeCost = computed(() => isOpening.value || can('Stock Adjustment Cost Update'));

async function refreshLevels(): Promise<void> {
    if (!props.readonly) await refresh();
}

watch(
    () => props.form.warehouse_id,
    (value, previous) => {
        if (String(value ?? '') !== String(previous ?? '')) refreshLevels();
    },
);

const loads = usePickedLoads();

/** A line is loaded for the document's type (its number goes in that type's column): no change meanwhile. */
const typeLocked = computed(() => props.readonly || !!props.saved || loads.busy());

/** Before saving or posting: waits for what is still loading; false when something picked could not be added. */
async function flush(): Promise<boolean> {
    const mark = loads.mark();

    await loads.settle();

    return !loads.failedSince(mark);
}

defineExpose({ flush });

function onEnter(term: string, work: Promise<void>): void {
    loads.load(`search:${term}`, term, () => work);
}

/** A price group's kg row (adjustments.line with category_finish_id), before the group's first colour. */
async function addGroup(groupId: number, label: string | null | undefined): Promise<void> {
    if (!groupId || groupRowOf(props.form.items, groupId)) return;

    await loads.load(`group:${groupId}`, `${t('Group kg')} — ${label ?? t('Price Group')}`, async (signal) => {
        const line = await getJson<AdjustmentLine | null>(
            route('accounting.inventory.adjustments.line', { category_finish_id: groupId, type: props.form.type, warehouse_id: props.form.warehouse_id || undefined }),
            signal,
        ).catch((error) => {
            // Another pick of the group brought the row meanwhile: nothing is missing.
            if (groupRowOf(props.form.items, groupId)) return null;

            throw error;
        });

        if (!line && !groupRowOf(props.form.items, groupId)) throw new Error('No such price group');

        // A second pick of the same group while the first was loading.
        if (!line || groupRowOf(props.form.items, groupId)) return;

        const first = props.form.items.findIndex((item) => groupIdOf(item) === groupId);

        if (first === -1) props.form.items.push(line);
        else props.form.items.splice(first, 0, line);

        // Only shown figures: saving does not wait for them.
        refreshLevels();
    });
}

/** Scanning an item already on the sheet (without a location) counts it once more. */
async function addProduct(option: Option): Promise<void> {
    const field = isCount.value ? 'counted_quantity' : 'quantity';
    const existing = props.form.items.find((line) => !line.group_row && Number(line.product_id) === Number(option.value) && !line.location_id);

    if (existing) {
        existing[field] = num(existing[field]) + 1;
        loads.clear(`product:${option.value}`);

        // Its group's kg row may have failed the first time.
        const groupId = groupIdOf(existing);

        if (groupId) await addGroup(groupId, existing.group_label);

        return;
    }

    await loads.load(`product:${option.value}`, option.label, async (signal) => {
        const line = await getJson<AdjustmentLine | null>(
            route('accounting.inventory.adjustments.line', { product_id: option.value, type: props.form.type, warehouse_id: props.form.warehouse_id || undefined }),
            signal,
        );

        if (!line) throw new Error('No such item');

        props.form.items.push(line);
        refreshLevels();

        const groupId = groupIdOf(line);

        if (groupId) await addGroup(groupId, line.group_label);
    });
}

// A new document opened with a colour (?product=): its group's kg row, as when the colour is added here.
onMounted(() => {
    if (props.readonly || props.saved) return;

    groupIds(props.form.items).forEach((groupId) => addGroup(groupId, props.form.items.find((line) => groupIdOf(line) === groupId)?.group_label));
});

/** A whole warehouse takes longer than an item. */
const SHEET_LIMIT = 60_000;
const loading = ref(false);

/** The count sheet: the warehouse's items, or the colours of one price group, without those already listed. */
async function loadCountSheet(priceGroupId: number | string | null, label = ''): Promise<void> {
    if (!props.form.warehouse_id) return;

    if (priceGroupId === null && !(await confirm({ title: t('Load all items stored in this warehouse?'), confirmLabel: t('Load Warehouse Items'), tone: 'primary' }))) return;

    loading.value = true;

    const work = async (signal: AbortSignal): Promise<void> => {
        const rows = await getJson<AdjustmentLine[]>(
            route('accounting.inventory.adjustments.count-sheet', {
                warehouse_id: props.form.warehouse_id,
                price_group_id: priceGroupId ?? undefined,
                except: productIds(props.form.items),
                except_groups: props.form.items.filter((line) => line.group_row).map(groupIdOf).filter(Boolean),
            }),
            signal,
        );

        // A group's kg row once on the sheet (the server leaves out except_groups too): saving refuses a group counted twice.
        props.form.items.push(...rows.filter((row) => !row.group_row || !groupRowOf(props.form.items, Number(row.category_finish_id))));
        refreshLevels();
    };

    const warehouse = props.warehouseOptions.find((option) => String(option.value) === String(props.form.warehouse_id))?.label ?? '';

    await loads.load(`sheet:${priceGroupId ?? ''}`, label || `${t('Items')} — ${warehouse}`, work, SHEET_LIMIT);
    loading.value = false;
}

function removeLine(index: number): void {
    props.form.items.splice(index, 1);
}

/** The system balance (live while editing; kg on a group's row) and the difference: counted − system, or the quantity. */
function system(line: AdjustmentLine): number {
    if (props.readonly) return num(line.system_quantity);

    if (line.group_row) return groupKg(Number(line.category_finish_id), line.system_quantity);

    return num((line.product_id ? context.value.levels[line.product_id]?.on_hand : null) ?? line.system_quantity);
}

function difference(line: AdjustmentLine): number | null {
    if (props.readonly) return num(line.quantity);

    if (!isCount.value) return num(line.quantity);

    return line.counted_quantity === null || line.counted_quantity === '' ? null : num(line.counted_quantity) - system(line);
}

const signed = (value: number | null): string => (value === null ? '—' : `${value > 0 ? '+' : ''}${qty(value)}`);
const tone = (value: number | null): string => (value === null || value === 0 ? 'text-gray-400' : value < 0 ? 'text-error-600' : 'text-success-600');

function groupDifference(lines: AdjustmentLine[]): number | null {
    const values = lines.map(difference).filter((value): value is number => value !== null);

    return values.length ? values.reduce((total, value) => total + value, 0) : null;
}

const pieces = (lines: AdjustmentLine[], pick: (line: AdjustmentLine) => number): number => lines.reduce((total, line) => total + pick(line), 0);

/** The kg row's cost per kg: the one typed, else the group's average (a suggestion from adjustments.line). */
const costPerKg = (row: AdjustmentLine): number => (num(row.unit_cost) > 0 ? num(row.unit_cost) : num(row.average_cost));

/** The value of the kg row: kg (the difference in a count) × cost per kg; null while either is unknown. */
function groupValue(row: AdjustmentLine): number | null {
    const kg = difference(row);
    const cost = costPerKg(row);

    return kg === null || kg === 0 || cost === 0 ? null : kg * cost;
}

const hasGroupRows = computed(() => props.form.items.some((line) => line.group_row));
const columns = computed(() => 1 + (isOpening.value ? 0 : 1) + (isCount.value ? 2 : 1) + (props.canSeeCost ? 1 : 0) + 1);
const hint = computed(() =>
    isCount.value
        ? t('Enter the counted quantity. The difference from the system balance at posting time is recorded as surplus or shortage.')
        : isOpening.value
          ? t('Enter the quantities on hand when you start using the system, with their unit cost.')
          : t('Positive quantity adds to stock, negative quantity removes from stock (damage, breakage, samples...).'),
);
/** adjustments.price-groups needs it; a document can be created without it. */
const canPickGroups = can('Stock Adjustment View List');
const kgInput = [numberInput, 'w-24 text-center'];
</script>

<template>
    <div class="flex flex-col gap-4">
        <DocumentAlert :messages="loads.messages.value" @dismiss="loads.dismiss" />

        <Card>
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-5">
                <SelectInput v-model="form.type" :label="t('Type')" :options="typeOptions" :disabled="typeLocked" :error="form.errors.type" />
                <SelectInput v-model="form.warehouse_id" :label="t('Warehouse')" required :options="warehouseOptions" :placeholder="t('Select a warehouse')" :disabled="readonly" :error="form.errors.warehouse_id" />
                <TextInput v-model="form.adjustment_date" type="date" :label="t('Date')" required :disabled="readonly" :error="form.errors.adjustment_date" />
                <TextInput
                    v-model="form.reason"
                    :label="t('Reason')"
                    :disabled="readonly"
                    :placeholder="isOpening ? t('Starting balances') : t('Damage, breakage, annual count...')"
                    :error="form.errors.reason"
                />
                <TextInput v-model="form.notes" :label="t('Notes')" :disabled="readonly" :error="form.errors.notes" />
            </div>
            <div class="mt-4 grid gap-1 rounded-lg bg-blue-light-50 px-3 py-2 text-xs text-blue-light-700 dark:bg-blue-light-500/10 dark:text-blue-light-300">
                <p class="flex items-start gap-2"><Info class="mt-0.5 size-4 shrink-0" />{{ hint }}</p>
                <p v-if="hasGroupRows || !readonly" class="ps-6">
                    {{ isCount ? t('A price group is weighed in kg on its own row, and its colours are counted in pieces.') : t('A price group is entered in kg on its own row, and its colours in pieces.') }}
                </p>
            </div>
        </Card>

        <Card>
            <div class="mb-4 flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
                <h2 class="flex items-center gap-2 text-base font-semibold text-gray-900 dark:text-white">
                    {{ t('Items') }}
                    <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs text-gray-600 tabular-nums dark:bg-white/10 dark:text-gray-300">{{ form.items.length }}</span>
                </h2>
                <div v-if="!readonly" class="flex flex-1 flex-wrap items-end justify-end gap-2">
                    <div class="w-full max-w-sm">
                        <SearchPicker :url="route('accounting.inventory.adjustments.products')" :placeholder="t('Search item by name or scan barcode')" scanner @enter="onEnter" @pick="addProduct" />
                    </div>
                    <template v-if="isCount">
                        <div v-if="canPickGroups" class="w-64">
                            <SearchPicker :url="route('accounting.inventory.adjustments.price-groups')" :placeholder="t('Load a price group...')" @enter="onEnter" @pick="(option) => loadCountSheet(option.value, option.label)" />
                        </div>
                        <Button :loading="loading" :disabled="!form.warehouse_id" @click="loadCountSheet(null)"><List />{{ t('Load Warehouse Items') }}</Button>
                    </template>
                    <div v-else-if="canPickGroups" class="w-64">
                        <SearchPicker :url="route('accounting.inventory.adjustments.price-groups')" :placeholder="t('Add a price group (kg)...')" @enter="onEnter" @pick="(option) => addGroup(Number(option.value), option.label)" />
                    </div>
                </div>
            </div>

            <LinesTable :lines="form.items" :readonly="readonly" :columns="columns" :empty="t('Add items using the search box or a barcode scanner.')">
                <template #head>
                    <th class="w-40 px-2 py-2.5 text-start font-medium">{{ t('Location') }}</th>
                    <th v-if="!isOpening" class="w-24 px-2 py-2.5 text-end font-medium">{{ t('System Qty') }}</th>
                    <template v-if="isCount">
                        <th class="w-32 px-2 py-2.5 text-center font-medium">{{ t('Counted Qty') }}</th>
                        <th class="w-24 px-2 py-2.5 text-end font-medium">{{ t('Difference') }}</th>
                    </template>
                    <th v-else class="w-32 px-2 py-2.5 text-center font-medium">{{ t('Quantity') }}</th>
                    <th v-if="canSeeCost" class="w-32 px-2 py-2.5 text-center font-medium">{{ t('Unit Cost') }}</th>
                    <th class="w-12 px-2 py-2.5"><span class="sr-only">{{ t('Actions') }}</span></th>
                </template>
                <template #subhead>
                    <th class="w-40 px-2 py-1 text-start font-medium">{{ t('Location') }}</th>
                    <th v-if="!isOpening" class="w-20 px-2 py-1 text-end font-medium">{{ t('System Qty') }}</th>
                    <template v-if="isCount">
                        <th class="w-28 px-2 py-1 text-center font-medium">{{ t('Counted Qty') }}</th>
                        <th class="w-20 px-2 py-1 text-end font-medium">{{ t('Difference') }}</th>
                    </template>
                    <th v-else class="w-28 px-2 py-1 text-center font-medium">{{ t('Quantity') }}</th>
                    <th v-if="canSeeCost" class="w-32 px-2 py-1 text-center font-medium">{{ t('Unit Cost') }}</th>
                    <th class="w-10 px-2 py-1"><span class="sr-only">{{ t('Actions') }}</span></th>
                </template>

                <!-- A price group with its kg row: kg in the header (inputs), its colours' pieces under the kg. -->
                <template #main="{ lines, row }">
                    <template v-if="row">
                        <td class="px-2 py-2 text-xs text-muted">{{ t('Group kg') }}</td>
                        <td v-if="!isOpening" class="px-2 py-2 text-end tabular-nums" dir="ltr">
                            <div class="font-semibold text-brand-700 dark:text-brand-300">{{ qty(system(row.line)) }} <span class="text-xs font-normal text-muted">{{ t('kg') }}</span></div>
                            <div v-if="lines.length" class="text-xs text-muted">{{ qty(pieces(lines, system)) }} {{ t('pcs') }}</div>
                        </td>
                        <template v-if="isCount">
                            <td class="px-2 py-1 text-center">
                                <input
                                    v-if="!readonly"
                                    v-model="row.line.counted_quantity"
                                    type="number"
                                    step="any"
                                    min="0"
                                    :class="kgInput"
                                    :aria-label="`${t('Counted kg')} — ${row.line.description ?? ''}`"
                                    :placeholder="t('kg')"
                                    dir="ltr"
                                />
                                <div v-else class="font-semibold tabular-nums" dir="ltr">{{ qty(row.line.counted_quantity) }} <span class="text-xs font-normal text-muted">{{ t('kg') }}</span></div>
                                <div v-if="lines.length" class="text-xs text-muted tabular-nums" dir="ltr">{{ qty(pieces(lines, (line) => num(line.counted_quantity))) }} {{ t('pcs') }}</div>
                            </td>
                            <td class="px-2 py-2 text-end tabular-nums" dir="ltr">
                                <div class="font-semibold" :class="tone(difference(row.line))">{{ signed(difference(row.line)) }} <span class="text-xs font-normal text-muted">{{ t('kg') }}</span></div>
                                <div v-if="lines.length" class="text-xs text-muted">{{ signed(groupDifference(lines)) }} {{ t('pcs') }}</div>
                            </td>
                        </template>
                        <td v-else class="px-2 py-1 text-center">
                            <input
                                v-if="!readonly"
                                v-model="row.line.quantity"
                                type="number"
                                step="any"
                                :min="isOpening ? 0 : undefined"
                                :class="kgInput"
                                :aria-label="`${t('Quantity (kg)')} — ${row.line.description ?? ''}`"
                                :placeholder="t('kg')"
                                dir="ltr"
                            />
                            <div v-else class="font-semibold tabular-nums" dir="ltr">{{ qty(row.line.quantity) }} <span class="text-xs font-normal text-muted">{{ t('kg') }}</span></div>
                            <div v-if="lines.length" class="text-xs text-muted tabular-nums" dir="ltr">{{ qty(pieces(lines, (line) => num(line.quantity))) }} {{ t('pcs') }}</div>
                        </td>
                        <td v-if="canSeeCost" class="px-2 py-1 text-center">
                            <input
                                v-if="!readonly && canTypeCost"
                                v-model="row.line.unit_cost"
                                type="number"
                                step="any"
                                min="0"
                                :class="[numberInput, 'w-28 text-center']"
                                :aria-label="`${t('Cost per Kg')} — ${row.line.description ?? ''}`"
                                :title="t('Cost per Kg')"
                                :placeholder="row.line.average_cost ? qty(row.line.average_cost) : t('Cost per Kg')"
                                dir="ltr"
                            />
                            <div v-else class="tabular-nums" dir="ltr">{{ qtyOrDash(row.line.unit_cost) }}</div>
                            <div class="text-xs text-muted tabular-nums">
                                {{ t('Value') }}: <span dir="ltr">{{ groupValue(row.line) === null ? '—' : qty(groupValue(row.line), 2) }}</span>
                            </div>
                        </td>
                        <td class="px-2 text-end">
                            <button
                                v-if="!readonly"
                                type="button"
                                :class="[iconButton, 'hover:bg-error-50 hover:text-error-600 dark:hover:bg-error-500/10']"
                                :aria-label="t('Remove the group kg')"
                                :title="t('Remove the group kg')"
                                @click="removeLine(row.index)"
                            >
                                <Trash2 />
                            </button>
                        </td>
                    </template>

                    <template v-else>
                        <td />
                        <td v-if="!isOpening" class="px-2 py-2 text-end font-semibold text-brand-700 tabular-nums dark:text-brand-300" dir="ltr">{{ qty(pieces(lines, system)) }}</td>
                        <td class="px-2 py-2 text-center font-semibold text-brand-700 tabular-nums dark:text-brand-300" dir="ltr">
                            {{ qty(pieces(lines, (line) => num(isCount ? line.counted_quantity : line.quantity))) }}
                        </td>
                        <td v-if="isCount" class="px-2 py-2 text-end font-semibold text-brand-700 tabular-nums dark:text-brand-300" dir="ltr">{{ signed(groupDifference(lines)) }}</td>
                        <td v-if="canSeeCost" />
                        <td class="px-2 text-end">
                            <button
                                v-if="!readonly && lines.length && groupIdOf(lines[0])"
                                type="button"
                                :class="iconButton"
                                :aria-label="t('Add the group kg')"
                                :title="t('Add the group kg')"
                                @click="addGroup(groupIdOf(lines[0])!, lines[0].group_label)"
                            >
                                <PlusSmall />
                            </button>
                        </td>
                    </template>
                </template>

                <template #cells="{ line, index }">
                    <td class="px-2 py-1">
                        <SelectBox
                            v-if="!readonly"
                            v-model="line.location_id"
                            class="w-36"
                            size="compact"
                            :trigger-class="cellSelect"
                            :options="context.locations"
                            :placeholder="isCount ? t('Whole warehouse') : t('Primary location')"
                            :aria-label="t('Location')"
                        />
                        <bdi v-else class="font-mono text-xs" dir="ltr">{{ line.location_code ?? '—' }}</bdi>
                    </td>
                    <td v-if="!isOpening" class="px-2 text-end text-gray-600 tabular-nums dark:text-gray-300" dir="ltr">{{ qty(system(line)) }}</td>
                    <template v-if="isCount">
                        <td class="px-2 py-1">
                            <input v-if="!readonly" v-model="line.counted_quantity" type="number" step="any" min="0" :class="[numberInput, 'w-24 text-center']" dir="ltr" />
                            <div v-else class="text-center font-semibold tabular-nums" dir="ltr">{{ qty(line.counted_quantity) }}</div>
                        </td>
                        <td class="px-2 text-end font-semibold tabular-nums" :class="tone(difference(line))" dir="ltr">{{ signed(difference(line)) }}</td>
                    </template>
                    <td v-else class="px-2 py-1">
                        <input v-if="!readonly" v-model="line.quantity" type="number" step="any" :class="[numberInput, 'w-24 text-center']" dir="ltr" />
                        <div v-else class="text-center font-semibold tabular-nums" dir="ltr">{{ qty(line.quantity) }}</div>
                    </td>
                    <!-- A piece of a price group has no cost of its own: it is on the group's kg. -->
                    <td v-if="canSeeCost && line.group_piece" />
                    <td v-else-if="canSeeCost" class="px-2 py-1">
                        <input v-if="!readonly && canTypeCost" v-model="line.unit_cost" type="number" step="any" min="0" :placeholder="isOpening ? t('Average') : t('Last Cost')" :class="[numberInput, 'w-28 text-center']" dir="ltr" />
                        <div v-else class="text-center tabular-nums" dir="ltr">{{ qtyOrDash(line.unit_cost) }}</div>
                    </td>
                    <td class="px-2 text-end">
                        <button v-if="!readonly" type="button" :class="[iconButton, 'hover:bg-error-50 hover:text-error-600 dark:hover:bg-error-500/10']" :aria-label="t('Remove')" :title="t('Remove')" @click="removeLine(index)">
                            <Trash2 />
                        </button>
                    </td>
                </template>
            </LinesTable>
            <p v-if="form.errors.items" class="mt-2 text-xs text-error-600">{{ form.errors.items }}</p>
        </Card>
    </div>
</template>
