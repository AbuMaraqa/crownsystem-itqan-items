import type { Tone } from '@/lib/tones';

/** A status as `Modules\Accounting\Support\StatusBadge::of()` sends it: `<Badge :tone>{{ label }}</Badge>`. */
export interface StatusBadge {
    label: string;
    tone: Tone;
}

/** A status a list row may move to, as `StatusBadge::steps()` sends it: posting to `url` changes it. */
export interface StatusStep extends StatusBadge {
    url: string;
}
