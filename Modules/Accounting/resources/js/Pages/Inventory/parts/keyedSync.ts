/**
 * Background work per key that follows what the user types (the transfer's kg prefill, per price
 * group): waits until typing settles, keeps only the newest run of a key, and can be flushed
 * before the form is sent. No Vue in here, so it can be run by itself.
 */
export interface KeyedSync {
    /** Run these keys once typing settles; keys of an earlier call still waiting are kept. */
    schedule: (keys: number[]) => void;
    /** Run these keys now, replacing their open runs. */
    now: (keys: number[]) => void;
    /** Run what waits or failed, wait until nothing is open, and answer the keys whose last run failed. */
    flush: () => Promise<number[]>;
    /** Something is waiting or open. */
    busy: () => boolean;
    /** Forget the waiting keys and abort the open runs: one key, or all of them. */
    cancel: (key?: number) => void;
}

/** `run` must check `signal.aborted` after each wait before it writes anything, and throw when it fails. */
export function keyedSync(run: (key: number, signal: AbortSignal) => Promise<void>, delay = 400): KeyedSync {
    const waiting = new Set<number>();
    const open = new Map<number, { controller: AbortController; done: Promise<void> }>();
    const failed = new Set<number>();
    let timer: ReturnType<typeof setTimeout> | undefined;

    const busy = (): boolean => waiting.size > 0 || open.size > 0;

    function start(key: number): void {
        waiting.delete(key);
        failed.delete(key);
        open.get(key)?.controller.abort();

        const controller = new AbortController();
        const done = run(key, controller.signal)
            .catch(() => {
                if (!controller.signal.aborted) failed.add(key);
            })
            .finally(() => {
                if (open.get(key)?.controller === controller) open.delete(key);
            });

        open.set(key, { controller, done });
    }

    function now(keys: number[]): void {
        [...new Set(keys)].forEach(start);
    }

    function runWaiting(): void {
        clearTimeout(timer);
        now([...waiting]);
    }

    function schedule(keys: number[]): void {
        if (!keys.length) return;

        keys.forEach((key) => waiting.add(key));
        clearTimeout(timer);
        timer = setTimeout(runWaiting, delay);
    }

    async function flush(): Promise<number[]> {
        failed.forEach((key) => waiting.add(key));

        while (busy()) {
            runWaiting();
            await Promise.all([...open.values()].map(({ done }) => done));
        }

        return [...failed];
    }

    function cancel(key?: number): void {
        if (key !== undefined) {
            waiting.delete(key);
            failed.delete(key);
            open.get(key)?.controller.abort();
            open.delete(key);

            return;
        }

        clearTimeout(timer);
        waiting.clear();
        failed.clear();
        open.forEach(({ controller }) => controller.abort());
        open.clear();
    }

    return { schedule, now, flush, busy, cancel };
}
