export type { UserCellData } from '@/types/user';

export interface Option {
    value: number | string;
    label: string;
    /** 'group': a price group to open, 'back': the way out of it (Support\ItemSearch::picker()). */
    kind?: string;
    group_id?: number;
    items?: number;
    /** It matches the whole typed code. */
    exact?: boolean;
}
