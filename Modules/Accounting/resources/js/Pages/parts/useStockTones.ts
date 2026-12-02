import { router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

import { can } from '@/lib/i18n';
import { route } from '@/lib/route';
import { toneLineRow, type Tone } from '@/lib/tones';

import { postJson } from './http';

/** Support\LineStockStatus: only for an item that reached one of its limits. */
interface LineStatus {
    tone: Tone;
    label: string;
}

type ProductId = number | string | null | undefined;

/**
 * The color of a document line whose item reached a stock limit: out of stock, Min Limit 2, Min Limit 1 or
 * the Max Limit. Give it the lines' item ids (empty when the document is read only); it asks the server for
 * the new ones in one request, and again after a save or a posting, which may have moved the stock.
 *
 *   const stock = useStockTones(() => (editable.value ? form.items.map((line) => line.product_id) : []));
 *   <tr :class="stock.rowClass(line.product_id)" :title="stock.label(line.product_id)">
 *
 * For users with «Stock View List», like every stock figure. A failed request leaves the rows uncolored.
 */
export function useStockTones(productIds: () => ProductId[]) {
    const statuses = ref<Record<number, LineStatus>>({});
    const asked = new Set<number>();
    const allowed = can('Stock View List');
    let timer: ReturnType<typeof setTimeout> | undefined;

    const ids = (): number[] => [...new Set(productIds().map(Number).filter((id) => id > 0))];
    const current = computed(() => new Set(ids()));

    async function load(wanted: number[]): Promise<void> {
        if (!allowed || !wanted.length) return;

        wanted.forEach((id) => asked.add(id));

        try {
            const answer = await postJson<Record<string, LineStatus>>(route('accounting.inventory.stock.line-statuses'), { ids: wanted });
            const next = { ...statuses.value };

            for (const id of wanted) {
                if (answer[id]) next[id] = answer[id];
                else delete next[id];
            }

            statuses.value = next;
        } catch {
            // Only a color: asked again the next time the lines change.
            wanted.forEach((id) => asked.delete(id));
        }
    }

    watch(
        () => ids().join(','),
        () => {
            clearTimeout(timer);
            timer = setTimeout(() => void load(ids().filter((id) => !asked.has(id))), 100);
        },
        { immediate: true },
    );

    const stopListening = router.on('success', () => void load(ids()));

    onBeforeUnmount(() => {
        clearTimeout(timer);
        stopListening();
    });

    /** An item stays known after its document was closed (no ids): only current ids are colored. */
    const statusOf = (productId: ProductId): LineStatus | undefined => {
        const id = Number(productId);

        return current.value.has(id) ? statuses.value[id] : undefined;
    };

    return {
        rowClass: (productId: ProductId): string => toneLineRow[statusOf(productId)?.tone ?? 'neutral'] ?? '',
        label: (productId: ProductId): string | undefined => statusOf(productId)?.label,
    };
}
