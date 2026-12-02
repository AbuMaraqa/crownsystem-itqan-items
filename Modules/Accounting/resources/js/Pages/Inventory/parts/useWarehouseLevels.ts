import { ref, watch, type Ref } from 'vue';

import { warehouseContext } from './api';
import { groupIds, num, productIds, type GroupedLine, type WarehouseContext } from './types';

/**
 * What a stock document shows about its warehouse, refreshed while editing (transfer source,
 * adjustment). Only the newest answer is kept: a slow one for an earlier warehouse is dropped.
 */
export function useWarehouseLevels(prefix: string, initial: () => WarehouseContext, warehouseId: () => number | string | null, lines: () => GroupedLine[]) {
    const context: Ref<WarehouseContext> = ref(initial());
    /** The price groups `context` was asked for: one missing from `group_levels` has no kg there. */
    const asked = ref(new Set(groupIds(lines())));
    let latest = 0;

    watch(initial, (next) => {
        latest++;
        context.value = next;
        asked.value = new Set(groupIds(lines()));
    });

    async function refresh(): Promise<void> {
        const request = ++latest;
        const groups = groupIds(lines());

        try {
            const answer = await warehouseContext(prefix, warehouseId(), productIds(lines()), groups);

            if (request !== latest) return;

            context.value = answer;
            asked.value = new Set(groups);
        } catch {
            // The figures stay as they are; posting checks the stock.
        }
    }

    /** A group's kg in the warehouse; `fallback` (from the line) only until the context knows the group. */
    function groupKg(groupId: number, fallback: unknown): number {
        const level = context.value.group_levels?.[String(groupId)];

        if (level) return num(level.weight);

        return asked.value.has(groupId) ? 0 : num(fallback);
    }

    return { context, refresh, groupKg };
}
