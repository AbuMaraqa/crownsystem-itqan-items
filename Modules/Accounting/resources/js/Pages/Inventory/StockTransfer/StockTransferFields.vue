<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';

import SelectInput from '@/Components/form/SelectInput.vue';
import TextInput from '@/Components/form/TextInput.vue';
import Card from '@/Components/ui/Card.vue';
import { t } from '@/lib/i18n';
import { PlusSmall, Trash2 } from '@/lib/icons';
import { route } from '@/lib/route';

import { cellInput, iconButton, numberInput } from '../../parts/items-grid/classes';
import { getJson, warehouseContext } from '../parts/api';
import DocumentAlert from '../parts/DocumentAlert.vue';
import LinesTable from '../parts/LinesTable.vue';
import SearchPicker from '../parts/SearchPicker.vue';
import { groupIdOf, groupIds, groupRowOf, num, productIds, qty, type Option, type WarehouseContext } from '../parts/types';
import type { TransferForm, TransferLine } from './types';

/**
 * The stock transfer form, shared by the add and edit pages: from one warehouse to another, or
 * within one warehouse to another location when the item's place is full. Items are added by
 * name or barcode; each line shows the stock in the source warehouse and where it is kept.
 *
 * A price group (category × colour) moves its kg on a row of its own, typed in the group's header.
 * When its colour pieces are added or changed the kg row is added (if the source warehouse holds
 * the group's kg) and filled with the pieces' calculated weight (transfers.line), until the user
 * types the kg: then only the calculated weight is shown beside it. Within one warehouse kg does
 * not move: the kg input is hidden and the rows are not sent (transferPayload).
 */
const props = defineProps<{
    form: InertiaForm<TransferForm>;
    fromContext: WarehouseContext;
    toContext: WarehouseContext;
    warehouseOptions: Option[];
    canSeeCost: boolean;
    readonly: boolean;
    posted?: boolean;
}>();

const fromContext = ref<WarehouseContext>(props.fromContext);
const toContext = ref<WarehouseContext>(props.toContext);

watch(
    () => [props.fromContext, props.toContext] as const,
    ([from, to]) => {
        fromContext.value = from;
        toContext.value = to;
    },
);

async function refreshFrom(): Promise<void> {
    try {
        fromContext.value = await warehouseContext('transfers', props.form.from_warehouse_id, productIds(props.form.items), groupIds(props.form.items));
    } catch {
        // The figures stay as they are; posting checks the stock.
    }
}

const sameWarehouse = computed(() => !!props.form.from_warehouse_id && String(props.form.from_warehouse_id) === String(props.form.to_warehouse_id));

watch(
    () => props.form.from_warehouse_id,
    async (value, previous) => {
        if (props.readonly || String(value ?? '') === String(previous ?? '')) return;

        await refreshFrom();
        syncGroups(groupIds(props.form.items));
    },
);

watch(
    () => props.form.to_warehouse_id,
    async (value, previous) => {
        if (props.readonly || String(value ?? '') === String(previous ?? '')) return;

        try {
            toContext.value = await warehouseContext('transfers', value, []);
        } catch {
            // The list stays as it is.
        }

        // Back to two warehouses: the groups' kg rows are needed again.
        if (!sameWarehouse.value) syncGroups(groupIds(props.form.items));
    },
);

/** Price groups whose kg the user typed: their kg is no longer replaced by the calculated weight. */
const typed = reactive(new Set<number>());

/** A saved kg row keeps its kg too (it was weighed or accepted). */
const kgTyped = (row: TransferLine): boolean => !!row.id || typed.has(Number(row.category_finish_id));

const colours = (groupId: number): TransferLine[] => props.form.items.filter((line) => !line.group_row && groupIdOf(line) === groupId);

/** The group's kg row as transfers.line gives it: the calculated weight of the colours on the transfer and the kg in the source. */
function fetchGroupLine(groupId: number, signal?: AbortSignal): Promise<TransferLine | null> {
    return getJson<TransferLine | null>(
        route('accounting.inventory.transfers.line', {
            category_finish_id: groupId,
            from_warehouse_id: props.form.from_warehouse_id || undefined,
            pieces: colours(groupId).map((line) => ({ product_id: line.product_id, quantity: num(line.quantity) })),
        }),
        signal,
    );
}

function insertGroupRow(groupId: number, line: TransferLine): void {
    const first = props.form.items.findIndex((item) => groupIdOf(item) === groupId);

    if (first === -1) props.form.items.push(line);
    else props.form.items.splice(first, 0, line);
}

const requests = new Map<number, AbortController>();

/**
 * Brings a group's kg row up to date with its colours: the calculated weight and the source kg,
 * the kg itself unless typed; adds the row when colours of a group with kg in the source have none.
 */
async function syncGroup(groupId: number): Promise<void> {
    if (props.readonly || (!groupRowOf(props.form.items, groupId) && !colours(groupId).length)) return;

    requests.get(groupId)?.abort();
    const request = new AbortController();
    requests.set(groupId, request);

    try {
        const line = await fetchGroupLine(groupId, request.signal);

        if (!line) return;

        const row = groupRowOf(props.form.items, groupId);

        if (row) {
            row.line.calculated_weight = line.calculated_weight;
            row.line.available = line.available;

            if (!kgTyped(row.line)) row.line.quantity = line.quantity;

            return;
        }

        if (colours(groupId).length && !sameWarehouse.value && num(line.available) > 0) {
            insertGroupRow(groupId, line);
            await refreshFrom();
        }
    } catch {
        // Aborted by a newer change, or the network failed: the row stays as it is.
    } finally {
        if (requests.get(groupId) === request) requests.delete(groupId);
    }
}

function syncGroups(ids: number[]): void {
    ids.forEach((id) => syncGroup(id));
}

/** Each group's colours and their pieces, to see which groups changed. */
const colourPieces = computed(() => {
    const pieces: Record<number, string> = {};

    props.form.items.forEach((line) => {
        const groupId = line.group_row ? null : groupIdOf(line);

        if (groupId) pieces[groupId] = `${pieces[groupId] ?? ''}${line.product_id}:${num(line.quantity)};`;
    });

    return pieces;
});

let timer: ReturnType<typeof setTimeout> | undefined;

watch(colourPieces, (next, previous) => {
    if (props.readonly) return;

    const changed = [...new Set([...Object.keys(next), ...Object.keys(previous)])].filter((id) => next[Number(id)] !== previous[Number(id)]).map(Number);

    if (!changed.length) return;

    clearTimeout(timer);
    // Typing a quantity: once it settles.
    timer = setTimeout(() => syncGroups(changed), 400);
});

onMounted(() => {
    if (!props.readonly) syncGroups(groupIds(props.form.items));
});

onBeforeUnmount(() => {
    clearTimeout(timer);
    requests.forEach((request) => request.abort());
});

/** A price group picked by itself (e.g. «بلا لون», kg only): its row with the calculated weight of its colours, if any. */
async function addGroup(groupId: number): Promise<void> {
    if (!groupId || groupRowOf(props.form.items, groupId)) return;

    try {
        const line = await fetchGroupLine(groupId);

        if (!line || groupRowOf(props.form.items, groupId)) return;

        insertGroupRow(groupId, line);
        await refreshFrom();
    } catch {
        // Nothing added; the user can try again.
    }
}

async function addProduct(option: Option): Promise<void> {
    try {
        const line = await getJson<TransferLine | null>(route('accounting.inventory.transfers.line', { product_id: option.value }));

        if (!line) return;

        props.form.items.push(line);
        await refreshFrom();
    } catch {
        // Nothing added; the user can try again.
    }
}

/** Removing a group's kg row keeps its colours; the header's + adds it again. */
function removeLine(index: number): void {
    const [line] = props.form.items.splice(index, 1);

    if (line?.group_row) typed.delete(Number(line.category_finish_id));
}

function typeKg(row: TransferLine): void {
    typed.add(Number(row.category_finish_id));
}

function useCalculated(row: TransferLine): void {
    row.quantity = num(row.calculated_weight) > 0 ? num(row.calculated_weight) : null;
    typed.delete(Number(row.category_finish_id));
}

const onHand = (line: TransferLine): number => (line.product_id ? num(fromContext.value.levels[line.product_id]?.on_hand) : 0);

/** The group's kg in the source warehouse. */
const groupKg = (row: TransferLine): number => num(fromContext.value.group_levels?.[String(row.category_finish_id)]?.weight ?? row.available);

const showLineCost = computed(() => props.canSeeCost && !!props.posted);
const columns = computed(() => 5 + (showLineCost.value ? 1 : 0));
const sum = (lines: TransferLine[], pick: (line: TransferLine) => number): number => lines.reduce((total, line) => total + pick(line), 0);
</script>

<template>
    <div class="grid gap-4">
        <DocumentAlert />

        <Card>
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <SelectInput v-model="form.from_warehouse_id" :label="t('From Warehouse')" required :options="warehouseOptions" :placeholder="t('Select a warehouse')" :disabled="readonly" :error="form.errors.from_warehouse_id" />
                <SelectInput
                    v-model="form.to_warehouse_id"
                    :label="t('To Warehouse')"
                    required
                    :options="warehouseOptions"
                    :placeholder="t('Select a warehouse')"
                    :disabled="readonly"
                    :hint="sameWarehouse ? t('Same warehouse: moving items between locations.') : undefined"
                    :error="form.errors.to_warehouse_id"
                />
                <TextInput v-model="form.transfer_date" type="date" :label="t('Transfer Date')" required :disabled="readonly" :error="form.errors.transfer_date" />
                <TextInput v-model="form.notes" :label="t('Notes')" :disabled="readonly" :error="form.errors.notes" />
            </div>
        </Card>

        <Card>
            <div class="mb-4 flex flex-col gap-3 lg:flex-row lg:items-end lg:justify-between">
                <h2 class="text-base font-semibold text-gray-900 dark:text-white">{{ t('Items') }}</h2>
                <div v-if="!readonly" class="flex flex-1 flex-wrap items-end justify-end gap-2">
                    <div class="w-full max-w-md">
                        <SearchPicker :url="route('accounting.inventory.transfers.products')" :placeholder="t('Search item by name or scan barcode')" scanner @pick="addProduct" />
                    </div>
                    <div class="w-64">
                        <SearchPicker
                            :url="route('accounting.inventory.transfers.price-groups')"
                            :placeholder="t('Add a price group (kg)...')"
                            :disabled="sameWarehouse"
                            @pick="(option) => addGroup(Number(option.value))"
                        />
                    </div>
                </div>
            </div>

            <LinesTable :lines="form.items" :columns="columns" :empty="t('Add items using the search box or a barcode scanner.')">
                <template #head>
                    <th class="w-24 px-2 py-2.5 text-end font-medium">{{ t('In Stock') }}</th>
                    <th class="w-32 px-2 py-2.5 text-center font-medium">{{ t('Quantity') }}</th>
                    <th class="w-40 px-2 py-2.5 text-start font-medium">{{ t('From Location') }}</th>
                    <th class="w-40 px-2 py-2.5 text-start font-medium">{{ t('To Location') }}</th>
                    <th v-if="showLineCost" class="w-28 px-2 py-2.5 text-end font-medium">{{ t('Cost') }}</th>
                    <th class="w-12 px-2 py-2.5"><span class="sr-only">{{ t('Actions') }}</span></th>
                </template>
                <template #subhead>
                    <th class="w-20 px-2 py-1 text-end font-medium">{{ t('In Stock') }}</th>
                    <th class="w-28 px-2 py-1 text-center font-medium">{{ t('Quantity') }}</th>
                    <th class="w-40 px-2 py-1 text-start font-medium">{{ t('From Location') }}</th>
                    <th class="w-40 px-2 py-1 text-start font-medium">{{ t('To Location') }}</th>
                    <th v-if="showLineCost" class="w-24 px-2 py-1 text-end font-medium">{{ t('Cost') }}</th>
                    <th class="w-10 px-2 py-1"><span class="sr-only">{{ t('Actions') }}</span></th>
                </template>

                <!-- A price group with its kg row: kg in the header (input), its colours' pieces under the kg. -->
                <template #main="{ lines, row }">
                    <template v-if="row">
                        <td class="px-2 py-2 text-end tabular-nums" dir="ltr">
                            <div class="font-semibold text-brand-700 dark:text-brand-300" :title="t('Available here')">
                                {{ readonly ? '—' : qty(groupKg(row.line)) }} <span class="text-xs font-normal text-muted">{{ t('kg') }}</span>
                            </div>
                            <div v-if="lines.length && !readonly" class="text-xs text-muted">{{ qty(sum(lines, onHand)) }} {{ t('pcs') }}</div>
                        </td>
                        <td class="px-2 py-1 text-center">
                            <template v-if="sameWarehouse && !readonly">
                                <div class="text-xs text-muted">{{ t('The kg moves only between two warehouses.') }}</div>
                            </template>
                            <template v-else>
                                <input
                                    v-if="!readonly"
                                    v-model="row.line.quantity"
                                    type="number"
                                    step="any"
                                    min="0"
                                    :class="[numberInput, 'w-24 text-center']"
                                    :aria-label="`${t('Quantity (kg)')} — ${row.line.description ?? ''}`"
                                    :placeholder="t('kg')"
                                    dir="ltr"
                                    @input="typeKg(row.line)"
                                />
                                <div v-else class="font-semibold tabular-nums" dir="ltr">{{ qty(row.line.quantity) }} <span class="text-xs font-normal text-muted">{{ t('kg') }}</span></div>
                                <button
                                    v-if="!readonly && row.line.calculated_weight != null && num(row.line.calculated_weight) !== num(row.line.quantity)"
                                    type="button"
                                    class="mt-0.5 block w-full rounded text-xs text-brand-600 outline-none hover:underline focus-visible:shadow-focus-ring dark:text-brand-400"
                                    :title="t('Use the calculated weight')"
                                    @click="useCalculated(row.line)"
                                >
                                    {{ t('Calculated weight') }}: <span class="tabular-nums" dir="ltr">{{ qty(row.line.calculated_weight) }}</span>
                                </button>
                            </template>
                            <div v-if="lines.length" class="text-xs text-muted tabular-nums" dir="ltr">{{ qty(sum(lines, (line) => num(line.quantity))) }} {{ t('pcs') }}</div>
                        </td>
                        <td />
                        <td />
                        <td v-if="showLineCost" class="px-2 py-2 text-end font-semibold text-brand-700 tabular-nums dark:text-brand-300" dir="ltr">{{ qty(row.line.total_cost, 2) }}</td>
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
                        <td class="px-2 py-2 text-end font-semibold text-brand-700 tabular-nums dark:text-brand-300" dir="ltr">{{ readonly ? '—' : qty(sum(lines, onHand)) }}</td>
                        <td class="px-2 py-2 text-center font-semibold text-brand-700 tabular-nums dark:text-brand-300" dir="ltr">{{ qty(sum(lines, (line) => num(line.quantity))) }}</td>
                        <td />
                        <td />
                        <td v-if="showLineCost" class="px-2 py-2 text-end font-semibold text-brand-700 tabular-nums dark:text-brand-300" dir="ltr">{{ qty(sum(lines, (line) => num(line.total_cost)), 2) }}</td>
                        <td class="px-2 text-end">
                            <button
                                v-if="!readonly && !sameWarehouse && lines.length && groupIdOf(lines[0])"
                                type="button"
                                :class="iconButton"
                                :aria-label="t('Add the group kg')"
                                :title="t('Add the group kg')"
                                @click="addGroup(groupIdOf(lines[0])!)"
                            >
                                <PlusSmall />
                            </button>
                        </td>
                    </template>
                </template>

                <template #details="{ line }">
                    <div v-if="!readonly && line.product_id && fromContext.placements[line.product_id]?.length" class="mt-1 flex flex-wrap gap-1">
                        <span
                            v-for="place in fromContext.placements[line.product_id]"
                            :key="place.location_id"
                            class="rounded bg-gray-100 px-1.5 py-0.5 font-mono text-[11px] text-gray-600 dark:bg-white/10 dark:text-gray-300"
                            dir="ltr"
                        >{{ place.code }}: {{ qty(place.quantity) }}</span>
                    </div>
                </template>

                <template #cells="{ line, index }">
                    <td class="px-2 text-end tabular-nums" dir="ltr">{{ readonly ? '—' : qty(onHand(line)) }}</td>
                    <td class="px-2 py-1">
                        <input v-if="!readonly" v-model="line.quantity" type="number" step="any" min="0" :class="[numberInput, 'w-24 text-center']" dir="ltr" />
                        <div v-else class="text-center font-semibold tabular-nums" dir="ltr">{{ qty(line.quantity) }}</div>
                    </td>
                    <td class="px-2 py-1">
                        <select v-if="!readonly" v-model="line.from_location_id" :class="[cellInput, 'w-36']">
                            <option :value="null">{{ t('Auto (primary first)') }}</option>
                            <option v-for="location in fromContext.locations" :key="location.value" :value="location.value">{{ location.label }}</option>
                        </select>
                        <bdi v-else class="font-mono text-xs" dir="ltr">{{ line.from_code ?? '—' }}</bdi>
                    </td>
                    <td class="px-2 py-1">
                        <select v-if="!readonly" v-model="line.to_location_id" :class="[cellInput, 'w-36']">
                            <option :value="null">{{ t('Primary location') }}</option>
                            <option v-for="location in toContext.locations" :key="location.value" :value="location.value">{{ location.label }}</option>
                        </select>
                        <bdi v-else class="font-mono text-xs" dir="ltr">{{ line.to_code ?? '—' }}</bdi>
                    </td>
                    <td v-if="showLineCost" class="px-2 text-end tabular-nums" dir="ltr">{{ qty(line.total_cost, 2) }}</td>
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
