import { router, type InertiaForm } from '@inertiajs/vue3';
import { ref } from 'vue';

import { confirm } from '@/lib/confirm';
import { t } from '@/lib/i18n';
import { route } from '@/lib/route';

interface Texts {
    /** Asked before posting (e.g. "Post this receipt? The quantities will be added…"). */
    postQuestion: string;
    postLabel: string;
    cancelQuestion: string;
    cancelLabel: string;
}

interface Hooks<T> {
    /** Shapes what is sent from the form (e.g. the transfer leaves out kg rows within one warehouse). */
    prepare?: (data: T) => object;
    /** Waited for before saving or posting; false stops it (the page shows why). */
    before?: () => Promise<boolean>;
}

/**
 * The actions of an inventory document page, the same for the four documents: save the draft,
 * post (saving the screen first), cancel a posted document, delete a draft. `prefix` is the
 * route group: `goods-receipts`, `delivery-notes`, `transfers`, `adjustments`. `busy` is
 * true while `hooks.before` is waited for.
 */
export function useDocumentActions<T extends object>(prefix: string, form: InertiaForm<T>, id: () => number | null, texts: Texts, hooks: Hooks<T> = {}) {
    const name = (action: string): string => `accounting.inventory.${prefix}.${action}`;
    const options = { preserveScroll: true };
    const prepare = hooks.prepare ?? ((data: T): object => data);
    const busy = ref(false);

    async function ready(): Promise<boolean> {
        if (!hooks.before) return true;

        busy.value = true;

        try {
            return await hooks.before();
        } finally {
            busy.value = false;
        }
    }

    async function save(): Promise<void> {
        if (busy.value || !(await ready())) return;

        const recordId = id();

        form.transform(prepare);

        if (recordId) form.put(route(name('update'), recordId), options);
        else form.post(route(name('store')), options);
    }

    async function post(): Promise<void> {
        // Before the question, so it is asked about the final figures; again after it, in case something was still loading.
        if (busy.value || !(await ready())) return;
        if (!(await confirm({ title: texts.postQuestion, confirmLabel: texts.postLabel, tone: 'primary' }))) return;
        if (!(await ready())) return;

        const recordId = id();

        if (recordId) form.transform(prepare).post(route(name('post'), recordId), options);
        else form.transform((data) => ({ ...prepare(data), post: true })).post(route(name('store')), { ...options, onFinish: () => form.transform(prepare) });
    }

    async function cancel(): Promise<void> {
        const recordId = id();

        if (recordId && (await confirm({ title: texts.cancelQuestion, confirmLabel: texts.cancelLabel }))) {
            router.post(route(name('cancel'), recordId), {}, options);
        }
    }

    async function remove(): Promise<void> {
        const recordId = id();

        if (recordId && (await confirm({ title: t('Delete this draft?'), confirmLabel: t('Delete') }))) {
            router.delete(route(name('destroy'), recordId));
        }
    }

    return { save, post, cancel, remove, busy };
}
