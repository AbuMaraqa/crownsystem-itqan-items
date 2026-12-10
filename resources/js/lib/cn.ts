import { type ClassValue, clsx } from 'clsx';
import { extendTailwindMerge } from 'tailwind-merge';

/** The panel's own sizes (admin.css), so `h-9` given by a caller replaces `h-control-sm` instead of fighting it. */
const twMerge = extendTailwindMerge({
    extend: {
        theme: {
            spacing: ['control', 'control-sm', 'gutter', 'header', 'sidebar', 'sidebar-collapsed'],
            radius: ['control'],
        },
    },
});

/** Joins classes; a later Tailwind class wins over an earlier one of the same kind. */
export function cn(...inputs: ClassValue[]): string {
    return twMerge(clsx(...inputs));
}
