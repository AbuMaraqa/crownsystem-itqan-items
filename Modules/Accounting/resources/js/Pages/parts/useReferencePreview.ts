import { type Ref, ref, watch } from 'vue';

import { route } from '@/lib/route';

import { getJson } from './http';

/**
 * The number a new document will get, shown on its Add page: it follows the document's date and
 * branch with the same rule the server saves with (`ReferenceNumberService::preview`, endpoint
 * `accounting.reference-numbers.preview`). `type` is the key in `Modules\Core\Support\DocumentTypes`.
 */
export function useReferencePreview(
    type: string,
    initial: string,
    date: () => string | null | undefined,
    branch: () => number | string | null | undefined = () => null,
): Ref<string> {
    const referenceNo = ref(initial);
    let controller: AbortController | null = null;

    async function refresh(documentDate: string | null | undefined, branchId: number | string | null | undefined): Promise<void> {
        controller?.abort();
        controller = new AbortController();

        const params: Record<string, string | number> = { type };
        if (documentDate) params.date = documentDate;
        if (branchId) params.branch_id = branchId;

        try {
            referenceNo.value = (await getJson<{ reference_no: string }>(route('accounting.reference-numbers.preview', params), controller.signal)).reference_no;
        } catch {
            // Aborted by a newer change, or refused: the last preview stays.
        }
    }

    // The server previewed the form's first date without a branch; a preset branch needs a fresh one.
    watch([date, branch], ([documentDate, branchId]) => refresh(documentDate, branchId), { immediate: Boolean(branch()) });

    return referenceNo;
}
