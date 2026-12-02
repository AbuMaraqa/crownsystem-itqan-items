import { computed, nextTick, ref, shallowReactive } from 'vue';

import { t } from '@/lib/i18n';

import { REQUEST_LIMIT } from './keyedSync';

/**
 * What the user picked or scanned and is still loading into a stock document (transfer, adjustment).
 * One that fails is named in `messages` (DocumentAlert) until it is added or the user closes them;
 * saving waits for the open ones (`settle`) and stops once when one failed meanwhile (`failedSince`).
 */
export function usePickedLoads() {
    const open = shallowReactive(new Set<Promise<void>>());
    const failures = ref(new Map<string, { number: number; message: string }>());
    let last = 0;

    /**
     * `work` adds the thing and throws when it could not; `key` is the thing, so picking it again clears its message.
     * An item picked twice is two pieces: the second one arriving does not clear the first one's failure, only a later pick does.
     */
    function load(key: string, name: string, work: (signal: AbortSignal) => Promise<void>, limit = REQUEST_LIMIT): Promise<void> {
        const before = key.startsWith('product:') ? last : Infinity;
        const run: Promise<void> = work(AbortSignal.timeout(limit))
            .then(
                () => {
                    if ((failures.value.get(key)?.number ?? 0) <= before) failures.value.delete(key);
                },
                () => {
                    failures.value.set(key, { number: ++last, message: t('«:item» could not be loaded and was not added. Try again, or save without it.', { item: name }) });
                },
            )
            .finally(() => open.delete(run));

        open.add(run);

        return run;
    }

    const busy = (): boolean => open.size > 0;

    async function settle(): Promise<void> {
        while (busy()) {
            await Promise.all(open);
            await nextTick();
        }
    }

    const mark = (): number => last;
    const failedSince = (number: number): boolean => [...failures.value.values()].some((failure) => failure.number > number);
    const messages = computed(() => [...failures.value.values()].map((failure) => failure.message));
    const clear = (key: string): boolean => failures.value.delete(key);
    const dismiss = (): void => failures.value.clear();

    return { load, busy, settle, mark, failedSince, messages, clear, dismiss };
}
