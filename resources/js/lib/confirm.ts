import { reactive } from 'vue';

export interface ConfirmOptions {
    title: string;
    description?: string;
    confirmLabel?: string;
    /** `danger` (the default) for destructive actions, `primary` for a plain go-ahead. */
    tone?: 'danger' | 'primary';
    /** The user must type this text before confirming (for actions that cannot be undone). */
    typeToConfirm?: string;
    /** Ask for a reason in the dialog; read it with `confirmWithReason()`. */
    reason?: { label: string; required?: boolean };
}

export const confirmState = reactive<{
    open: boolean;
    options: ConfirmOptions | null;
    resolve: ((confirmed: boolean) => void) | null;
    /** The reason typed in the dialog (when `options.reason` is set). */
    reason: string;
}>({ open: false, options: null, resolve: null, reason: '' });

/** Ask before an action: `if (await confirm({ title })) { ... }`. Destructive by default. */
export function confirm(options: ConfirmOptions): Promise<boolean> {
    return new Promise((resolve) => {
        confirmState.options = options;
        confirmState.resolve = resolve;
        confirmState.open = true;
    });
}

/**
 * Ask before an action and collect its reason (reopening a closed period, voiding an entry):
 * `const reason = await confirmWithReason({ title, reason: { label, required: true } })`.
 * Resolves to the typed reason ('' when optional and left empty), or `null` when cancelled.
 */
export async function confirmWithReason(options: ConfirmOptions & { reason: { label: string; required?: boolean } }): Promise<string | null> {
    confirmState.reason = '';

    return (await confirm(options)) ? confirmState.reason.trim() : null;
}
