import { computed, nextTick, ref, shallowReactive } from 'vue';

import { t } from '@/lib/i18n';

import { REQUEST_LIMIT } from './keyedSync';

interface Failure {
    number: number;
    key: string;
    message: string;
}

const isProduct = (key: string): boolean => key.startsWith('product:');

/**
 * What the user picked or scanned and is still loading into a stock document (transfer, adjustment).
 * One that fails is named in `messages` (DocumentAlert) until it is added or the user closes them;
 * saving waits for the open ones (`settle`) and stops once when one failed meanwhile (`failedSince`).
 */
export function usePickedLoads() {
    const open = shallowReactive(new Set<Promise<void>>());
    const failures = ref<Failure[]>([]);
    /** Every item that ever failed here, also those no longer shown. */
    const failedItems: Failure[] = [];
    let last = 0;

    /** An item: its oldest failure, one piece. Anything else: the thing is there now. */
    function clear(key: string, until = Infinity): void {
        const known = failures.value.filter((failure) => failure.key === key && failure.number <= until);
        const gone = isProduct(key) ? known.slice(0, 1) : known;

        failures.value = failures.value.filter((failure) => !gone.includes(failure));
    }

    function fail(key: string, name: string): void {
        const failure = { number: ++last, key, message: t('«:item» could not be loaded and was not added. Try again, or save without it.', { item: name }) };

        if (isProduct(key)) failedItems.push(failure);
        else clear(key);

        failures.value = [...failures.value, failure];
    }

    /**
     * `work` adds the thing and throws when it could not; `key` is the thing, so picking it again clears its message.
     * An item picked twice is two pieces with a failure each: one arriving clears one failure, and only one older than its pick.
     */
    function load(key: string, name: string, work: (signal: AbortSignal) => Promise<void>, limit = REQUEST_LIMIT): Promise<void> {
        const before = isProduct(key) ? last : Infinity;
        const run: Promise<void> = work(AbortSignal.timeout(limit))
            .then(
                () => clear(key, before),
                () => fail(key, name),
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

    /** An item that failed counts even if its message was cleared meanwhile; it is shown again, so the stop is explained. */
    function failedSince(number: number): boolean {
        const shown = new Set(failures.value.map((failure) => failure.number));

        failures.value = [...failures.value, ...failedItems.filter((failure) => failure.number > number && !shown.has(failure.number))];

        return failures.value.some((failure) => failure.number > number);
    }

    const messages = computed(() => failures.value.map((failure) => failure.message));

    function dismiss(): void {
        failures.value = [];
    }

    return { load, busy, settle, mark, failedSince, messages, clear, dismiss };
}
