<script setup lang="ts">
import type { InertiaForm } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

import SelectBox from '@/Components/form/SelectBox.vue';
import SelectInput from '@/Components/form/SelectInput.vue';
import TextInput from '@/Components/form/TextInput.vue';
import Card from '@/Components/ui/Card.vue';
import { can, t } from '@/lib/i18n';
import { PlusSmall, Trash2 } from '@/lib/icons';
import { route } from '@/lib/route';

import { cellSelect, iconButton, numberInput } from '../../parts/items-grid/classes';
import { getJson, warehouseContext } from '../parts/api';
import DocumentAlert from '../parts/DocumentAlert.vue';
import { keyedSync } from '../parts/keyedSync';
import LinesTable from '../parts/LinesTable.vue';
import SearchPicker from '../parts/SearchPicker.vue';
import { groupIdOf, groupIds, groupRowOf, num, qty, qtyOrDash, type Option, type WarehouseContext } from '../parts/types';
import { usePickedLoads } from '../parts/usePickedLoads';
import { useWarehouseLevels } from '../parts/useWarehouseLevels';
import type { TransferForm, TransferLine } from './types';

/**
 * The stock transfer form, shared by the add and edit pages: from one warehouse to another, or
 * within one warehouse to another location when the item's place is full. Items are added by
 * name or barcode; each line shows the stock in the source warehouse and where it is kept.
 *
 * A price group (category × colour) moves its kg on a row of its own, typed in the group's header.
 * When its colour pieces are added or changed the kg row is added (if the source warehouse holds
 * the group's kg) and filled with the pieces' calculated weight (transfers.line), until the user
 * types the kg: then only the calculated weight is shown beside it. Saving waits for that work
 * (`flush`) and stops if a kg that should follow the pieces could not be refreshed. Within one warehouse kg does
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

const {
    context: fromContext,
    refresh: refreshFrom,
    groupKg: sourceKg,
} = useWarehouseLevels(
    'transfers',
    () => props.fromContext,
    () => props.form.from_warehouse_id,
    () => props.form.items,
);
const toContext = ref<WarehouseContext>(props.toContext);

watch(
    () => props.toContext,
    (next) => (toContext.value = next),
);

const sameWarehouse = computed(() => !!props.form.from_warehouse_id && String(props.form.from_warehouse_id) === String(props.form.to_warehouse_id));

/** Price groups whose kg the user typed (or saved weighed): the calculated weight no longer replaces it. */
const typed = new Set<number>();

/** Price groups added by hand (search or +): kept even when the source holds no kg of them. */
const picked = new Set<number>();

/** Price groups to look at again for a new source: an untyped row it does not need is dropped. */
const rechecking = new Set<number>();

type Piece = { product_id: number | null; quantity: number };

const colours = (groupId: number): TransferLine[] => props.form.items.filter((line) => !line.group_row && groupIdOf(line) === groupId);
const piecesOf = (groupId: number): Piece[] => colours(groupId).map((line) => ({ product_id: line.product_id, quantity: num(line.quantity) }));

/** Saved kg rows with the pieces saved beside them, until known whether their kg was typed (resolveSaved). */
const unknown = new Map<number, { quantity: number; pieces: Piece[] }>();

/** The group's kg row as transfers.line gives it: the pieces' calculated weight and the kg in the source. */
function fetchGroupLine(groupId: number, pieces: Piece[], signal: AbortSignal): Promise<TransferLine | null> {
    return getJson<TransferLine | null>(
        route('accounting.inventory.transfers.line', { category_finish_id: groupId, from_warehouse_id: props.form.from_warehouse_id || undefined, pieces }),
        signal,
    );
}

const sameKg = (a: unknown, b: unknown): boolean => Math.abs(num(a) - num(b)) < 0.00005;

/** A saved kg equal to the calculated weight of the pieces saved with it was filled in, not typed: it keeps following them. */
async function resolveSaved(groupId: number, signal: AbortSignal): Promise<void> {
    const saved = unknown.get(groupId);

    if (!saved) return;

    const line = await fetchGroupLine(groupId, saved.pieces, signal);

    if (signal.aborted) return;

    unknown.delete(groupId);

    if (!line || !sameKg(line.calculated_weight, saved.quantity)) typed.add(groupId);
}

/**
 * Brings a group's kg row up to date with its colours: the calculated weight and the source kg,
 * the kg itself unless typed; adds the row when colours of a group with kg in the source have none.
 */
async function syncGroup(groupId: number, signal: AbortSignal): Promise<void> {
    if (!groupRowOf(props.form.items, groupId) && !colours(groupId).length && !picked.has(groupId)) return;

    await resolveSaved(groupId, signal);

    if (signal.aborted) return;

    const line = await fetchGroupLine(groupId, piecesOf(groupId), signal);

    if (signal.aborted || props.readonly || !line) return;

    const row = groupRowOf(props.form.items, groupId);
    const needed = picked.has(groupId) || (colours(groupId).length > 0 && num(line.available) > 0);
    const recheck = rechecking.has(groupId) && !!props.form.from_warehouse_id && !sameWarehouse.value;

    if (recheck) rechecking.delete(groupId);

    if (!row) {
        if (!needed || sameWarehouse.value) return;

        const first = props.form.items.findIndex((item) => groupIdOf(item) === groupId);

        props.form.items.splice(first === -1 ? props.form.items.length : first, 0, line);
        // Only shown figures: saving does not wait for them.
        refreshFrom();

        return;
    }

    if (recheck && !needed && !typed.has(groupId)) {
        props.form.items.splice(row.index, 1);

        return;
    }

    row.line.calculated_weight = line.calculated_weight;
    row.line.available = line.available;

    if (!typed.has(groupId)) row.line.quantity = line.quantity;
}

const sync = keyedSync(syncGroup);

function syncAll(): void {
    if (!props.readonly) sync.now(groupIds(props.form.items));
}

watch(
    () => props.form.from_warehouse_id,
    (value, previous) => {
        if (props.readonly || String(value ?? '') === String(previous ?? '')) return;

        // Answers for the old warehouse are dropped before anything else.
        sync.cancel();
        groupIds(props.form.items).forEach((id) => rechecking.add(id));
        refreshFrom();
        syncAll();
    },
);

watch(
    () => props.form.to_warehouse_id,
    async (value, previous) => {
        if (props.readonly || String(value ?? '') === String(previous ?? '')) return;

        // Back to two warehouses: the groups' kg rows are needed again.
        if (!sameWarehouse.value) syncAll();

        try {
            const answer = await warehouseContext('transfers', value, []);

            if (props.form.to_warehouse_id === value) toContext.value = answer;
        } catch {
            // The list stays as it is.
        }
    },
);

/** Each group's colours and their pieces, to see which groups changed. */
const colourPieces = computed(() => {
    const pieces: Record<number, string> = {};

    props.form.items.forEach((line) => {
        const groupId = line.group_row ? null : groupIdOf(line);

        if (groupId) pieces[groupId] = `${pieces[groupId] ?? ''}${line.product_id}:${num(line.quantity)};`;
    });

    return pieces;
});

watch(colourPieces, (next, previous) => {
    if (props.readonly) return;

    sync.schedule([...new Set([...Object.keys(next), ...Object.keys(previous)])].filter((id) => next[Number(id)] !== previous[Number(id)]).map(Number));
});

/** Starts over from the lines as loaded, before any change: the pieces each saved kg row was saved with. */
function readLines(): void {
    sync.cancel();
    [typed, picked, rechecking, unknown].forEach((groups) => groups.clear());

    if (props.readonly) return;

    props.form.items.forEach((line) => {
        const groupId = line.group_row && line.id ? groupIdOf(line) : null;

        if (groupId) unknown.set(groupId, { quantity: num(line.quantity), pieces: piecesOf(groupId) });
    });
}

readLines();
onMounted(syncAll);

// The server's lines again, after a save or a refusal (the array is replaced, not edited).
watch(
    () => props.form.items,
    () => {
        readLines();
        syncAll();
    },
);

onBeforeUnmount(() => sync.cancel());

/** Picked items still loading; saving waits for them too. */
const loads = usePickedLoads();

/** Why the last save was stopped: kg that should follow the pieces but could not be refreshed. */
const unsynced = ref<string[]>([]);

/** Before saving or posting: waits for what is still loading; false when a kg or a picked item could not be loaded. */
async function flush(): Promise<boolean> {
    const mark = loads.mark();
    let failed: number[];

    do {
        await loads.settle();
        // A change made just now reaches the watcher first.
        await nextTick();
        failed = await sync.flush();
        await nextTick();
    } while (loads.busy() || sync.busy());

    // Nothing stale is sent for a typed kg, within one warehouse (kg rows are left out), or for a group
    // without a kg row (the server asks for it), unless the user has just asked for that row.
    const blocking = sameWarehouse.value ? [] : failed.filter((id) => !typed.has(id) && (picked.has(id) || groupRowOf(props.form.items, id)));

    unsynced.value = blocking.map((id) =>
        t('The kg of :group could not be calculated. Try again, or type the kg.', {
            group: props.form.items.find((line) => groupIdOf(line) === id)?.group_label ?? t('Price Group'),
        }),
    );

    // A row asked for that never came is not asked for again by itself.
    blocking.filter((id) => !groupRowOf(props.form.items, id)).forEach((id) => picked.delete(id));

    return blocking.length === 0 && !loads.failedSince(mark);
}

defineExpose({ flush });

const alerts = computed(() => [...unsynced.value, ...loads.messages.value]);

function dismissAlerts(): void {
    unsynced.value = [];
    loads.dismiss();
}

function onEnter(term: string, work: Promise<void>): void {
    loads.load(`search:${term}`, term, () => work);
}

/** A price group added by hand (e.g. «بلا لون», kg only): its row with the calculated weight of its colours, if any. */
function addGroup(groupId: number): void {
    if (!groupId || groupRowOf(props.form.items, groupId)) return;

    picked.add(groupId);
    sync.now([groupId]);
}

function addProduct(option: Option): void {
    loads.load(`product:${option.value}`, option.label, async (signal) => {
        const line = await getJson<TransferLine | null>(route('accounting.inventory.transfers.line', { product_id: option.value }), signal);

        if (!line) throw new Error('No such item');

        props.form.items.push(line);
        refreshFrom();
    });
}

/** Removing a group's kg row keeps its colours; the header's + adds it again. */
function removeLine(index: number): void {
    const [line] = props.form.items.splice(index, 1);
    const groupId = line?.group_row ? groupIdOf(line) : null;

    if (!groupId) return;

    // An answer on its way does not bring the row back.
    sync.cancel(groupId);
    [typed, picked, rechecking].forEach((groups) => groups.delete(groupId));
    unknown.delete(groupId);
}

function typeKg(row: TransferLine): void {
    const groupId = Number(row.category_finish_id);

    typed.add(groupId);
    unknown.delete(groupId);
}

function useCalculated(row: TransferLine): void {
    row.quantity = num(row.calculated_weight) > 0 ? num(row.calculated_weight) : null;
    typed.delete(Number(row.category_finish_id));
}

const onHand = (line: TransferLine): number => (line.product_id ? num(fromContext.value.levels[line.product_id]?.on_hand) : 0);

/** The group's kg in the source warehouse. */
const groupKg = (row: TransferLine): number => sourceKg(Number(row.category_finish_id), row.available);

/** transfers.price-groups answers only those who can write a transfer. */
const canPickGroups = can('Stock Transfer Create') || can('Stock Transfer Update');
const showLineCost = computed(() => props.canSeeCost && !!props.posted);
const columns = computed(() => 5 + (showLineCost.value ? 1 : 0));
const sum = (lines: TransferLine[], pick: (line: TransferLine) => number): number => lines.reduce((total, line) => total + pick(line), 0);
</script>

<template>
    <div class="flex flex-col gap-4">
        <DocumentAlert :messages="alerts" @dismiss="dismissAlerts" />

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
                        <SearchPicker :url="route('accounting.inventory.transfers.products')" :placeholder="t('Search item by name or scan barcode')" scanner @enter="onEnter" @pick="addProduct" />
                    </div>
                    <div v-if="canPickGroups" class="w-64">
                        <SearchPicker
                            :url="route('accounting.inventory.transfers.price-groups')"
                            :placeholder="t('Add a price group (kg)...')"
                            :disabled="sameWarehouse"
                            @enter="onEnter"
                            @pick="(option) => addGroup(Number(option.value))"
                        />
                    </div>
                </div>
            </div>

            <LinesTable :lines="form.items" :readonly="readonly" :columns="columns" :empty="t('Add items using the search box or a barcode scanner.')">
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
                        <td v-if="showLineCost" class="px-2 py-2 text-end font-semibold text-brand-700 tabular-nums dark:text-brand-300" dir="ltr">{{ qtyOrDash(row.line.total_cost, 2) }}</td>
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
                        <SelectBox
                            v-if="!readonly"
                            v-model="line.from_location_id"
                            class="w-36"
                            size="compact"
                            :trigger-class="cellSelect"
                            :options="fromContext.locations"
                            :placeholder="t('Auto (primary first)')"
                            :aria-label="t('From Location')"
                        />
                        <bdi v-else class="font-mono text-xs" dir="ltr">{{ line.from_code ?? '—' }}</bdi>
                    </td>
                    <td class="px-2 py-1">
                        <SelectBox
                            v-if="!readonly"
                            v-model="line.to_location_id"
                            class="w-36"
                            size="compact"
                            :trigger-class="cellSelect"
                            :options="toContext.locations"
                            :placeholder="t('Primary location')"
                            :aria-label="t('To Location')"
                        />
                        <bdi v-else class="font-mono text-xs" dir="ltr">{{ line.to_code ?? '—' }}</bdi>
                    </td>
                    <td v-if="showLineCost" class="px-2 text-end tabular-nums" dir="ltr">{{ qtyOrDash(line.total_cost, 2) }}</td>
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
