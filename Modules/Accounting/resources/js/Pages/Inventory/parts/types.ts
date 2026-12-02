import type { StatusBadge } from '../../parts/statusBadge';
import type { Option, UserCellData } from '../../parts/types';

export type { Option, StatusBadge, UserCellData };

/** Every line of an inventory document carries its main-item group (Support\InventoryLines). */
export interface GroupedLine {
    /** Null on a price group's kg row (`group_row`). */
    product_id: number | null;
    barcode: string | null;
    description: string | null;
    /** `main-<id>` under a main (weight) item, `group-<id>` under a price group; null for a line of its own. */
    group_key: string | null;
    group_label: string | null;
    /** The price group (category × colour) of a kg row; null on an item line. */
    category_finish_id?: number | null;
    /** A price group's own kg row: LinesTable shows it in the group's header, not among its colours. */
    group_row?: boolean;
    /** A colour that moves by count with no cost of its own (StockLedgerService::groupPieces). */
    group_piece?: boolean;
}

export interface Placement {
    location_id: number;
    code: string;
    quantity: number;
    is_primary: boolean;
    direction: string | null;
}

export interface Levels {
    on_hand: number;
    weight: number;
    reserved: number;
    incoming: number;
    available: number;
}

/** A price group in the warehouse (StockLevelService::groupLevels): its kg in `weight`, its colours' pieces in `on_hand`. */
export interface GroupLevels extends Levels {
    /** Null without Stock Value View. */
    value: number | null;
    variations: number;
}

/** Support\InventoryLines::warehouseContext(): what the lines show about the chosen warehouse. */
export interface WarehouseContext {
    locations: Option[];
    levels: Record<string, Levels>;
    placements: Record<string, Placement[]>;
    primary: Record<string, number>;
    /** By price group id (`group_ids[]`). */
    group_levels?: Record<string, GroupLevels>;
}

/** The top of a document page (InventoryDocumentPages::documentRecord). */
export interface DocumentRecord {
    id: number;
    reference_no: string;
    status: StatusBadge | null;
    editable: boolean;
    is_draft: boolean;
    is_posted: boolean;
    posted_by: string | null;
    posted_at: string | null;
    created_by: string | null;
    journal_entry: { id: number; number: string } | null;
    total_cost: string | null;
    date: string | null;
}

export interface OrderSummary {
    id: number;
    reference_no: string;
    party: string | null;
    date: string | null;
}

export interface OrderOption extends Option {
    party: string | null;
    date: string | null;
    status: string | null;
}

/** A row of the four document lists (InventoryDocumentPages::documentTable). */
export interface DocumentRow {
    id: number;
    reference_no: string;
    date: string | null;
    total_quantity: string;
    total_weight: string;
    total_cost: string | null;
    status: StatusBadge | null;
    created_by: UserCellData | null;
    editable: boolean;
    can_delete: boolean;
}

export interface DocumentTableOptions {
    statusOptions: Option[];
    warehouseOptions: Option[];
    userOptions: Option[];
    canSeeCost: boolean;
}

export const emptyContext = (): WarehouseContext => ({ locations: [], levels: {}, placements: {}, primary: {}, group_levels: {} });

/** The price group of a line: its own on a kg row, else from `group-<id>` (a colour under its group). */
export function groupIdOf(line: GroupedLine): number | null {
    if (line.group_row && line.category_finish_id) return Number(line.category_finish_id);

    return line.group_key?.startsWith('group-') ? Number(line.group_key.slice(6)) || null : null;
}

/** The price groups of a document's lines, for `group_ids[]` (Support\InventoryLines::groupIds). */
export function groupIds(lines: GroupedLine[]): number[] {
    return [...new Set(lines.map(groupIdOf).filter((id): id is number => id !== null))];
}

/** The item ids of a document's lines (a kg row has none), for `product_ids[]`. */
export function productIds(lines: GroupedLine[]): number[] {
    return lines.map((line) => line.product_id).filter((id): id is number => !!id);
}

/** The group's kg row among the lines, with its index in them. */
export function groupRowOf<Line extends GroupedLine>(lines: Line[], groupId: number): { line: Line; index: number } | null {
    const index = lines.findIndex((line) => !!line.group_row && Number(line.category_finish_id) === groupId);

    return index === -1 ? null : { line: lines[index], index };
}
/** A number as typed in a cell; empty is zero. */
export function num(value: unknown): number {
    const parsed = Number.parseFloat(String(value ?? ''));

    return Number.isFinite(parsed) ? parsed : 0;
}

/** A figure the server may hide (null without Stock Value View): a dash, never 0. */
export function qtyOrDash(value: unknown, decimals = 4): string {
    return value === null || value === undefined || value === '' ? '—' : qty(value, decimals);
}

/** Quantities as the system prints them: up to 4 decimals, no trailing zeros, Latin digits. */
export function qty(value: unknown, decimals = 4): string {
    const rounded = Math.round(num(value) * 10 ** decimals) / 10 ** decimals;

    return rounded.toLocaleString('en-US', { maximumFractionDigits: decimals });
}
