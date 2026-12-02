import type { DocumentRecord, GroupedLine, Option, WarehouseContext } from '../parts/types';

/**
 * One item of the transfer (StockTransferController: the saved lines, or `line` for a new one); or
 * a price group's kg row (`group_row`, `product_id` null, `category_finish_id` set): kg, no locations.
 */
export interface TransferLine extends GroupedLine {
    id: number | null;
    quantity: number | string | null;
    /** A kg row: the calculated weight of the group's colour pieces on the transfer. */
    calculated_weight?: number | null;
    /** A kg row: the group's kg in the source warehouse. */
    available?: number | null;
    weight?: number | null;
    from_location_id: number | string | null;
    to_location_id: number | string | null;
    from_code?: string | null;
    to_code?: string | null;
    notes: string | null;
    total_cost?: string | null;
}

/** The form StockTransferController sends and StockTransferRequest reads. */
export interface TransferForm {
    from_warehouse_id: number | string | null;
    to_warehouse_id: number | string | null;
    transfer_date: string;
    notes: string | null;
    items: TransferLine[];
}

export interface TransferPageProps {
    transfer: TransferForm;
    warehouseOptions: Option[];
    fromContext: WarehouseContext;
    toContext: WarehouseContext;
    canSeeCost: boolean;
    record?: DocumentRecord & { from_warehouse: string | null; to_warehouse: string | null };
}

/**
 * What the transfer form sends: within one warehouse kg does not move (StockTransferService refuses
 * a kg row there), so the price groups' kg rows stay on the screen and are left out.
 */
export function transferPayload(data: TransferForm): TransferForm {
    const sameWarehouse = !!data.from_warehouse_id && String(data.from_warehouse_id) === String(data.to_warehouse_id);

    return sameWarehouse ? { ...data, items: data.items.filter((line) => !line.group_row) } : data;
}
