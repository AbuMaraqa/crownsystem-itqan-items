
/** A category in the tree: its number and name. Its children load when it opens. */
export interface TreeCategory {
    id: number;
    code: string | null;
    name: string;
}

/** An item directly under a category; an item with colour items opens on them. */
export interface TreeProduct {
    id: number;
    sku: string | null;
    name: string | null;
    has_colours: boolean;
}

/** A colour item under its item (`parent_id`). */
export interface TreeColour {
    id: number;
    sku: string | null;
    name: string | null;
}

/** `products.tree.children`: what opens under a category. */
export interface CategoryChildren {
    categories: TreeCategory[];
    products: TreeProduct[];
    has_more: boolean;
}

/** One row of the node table or of the search results. */
export interface TreeRow {
    key: string;
    kind: 'product' | 'category';
    id: number;
    sku: string | null;
    barcode: string | null;
    name: string | null;
    /** A colour item's item. */
    parent_id: number | null;
    is_header: boolean;
    has_colours: boolean;
    is_colour: boolean;
    is_inactive: boolean;
    /** Safe HTML from the server's SearchHighlighter (escaped text, matches in <mark>). */
    html: { sku: string; barcode: string; name: string } | null;
    matched_in: string | null;
}

export interface SearchSummary {
    count: number;
    has_more: boolean;
    approximate: boolean;
    corrected_from: string | null;
    corrected_to: string | null;
}

export interface RowsResponse {
    rows: TreeRow[];
    has_more: boolean;
    summary: SearchSummary | null;
}

export type NodeKind = 'root' | 'category' | 'product';

export interface NodeAction {
    key: 'edit' | 'add_category' | 'add_item' | 'delete' | 'move' | 'movement' | 'stock_report';
    label: string;
    confirm: string | null;
}

/** `products.tree.actions`: the node's type, its ids and the commands the user may run. */
export interface NodeMenu {
    type: 'root' | 'category' | 'item' | 'colour';
    category_id: number | null;
    product_id: number | null;
    /** A colour item's item: its card edits the colour. */
    parent_id: number | null;
    code: string | null;
    name: string | null;
    actions: NodeAction[];
}

export interface QuantityRow {
    id: number;
    sku: string | null;
    name: string | null;
    quantity: number;
    weight: number;
    /** A colour item: the kg of its category colour (category × colour), null on the item's row. */
    group_weight: number | null;
    is_total: boolean;
    unit: string | null;
    min_limit_1: number | null;
    min_limit_2: number | null;
    max_limit: number | null;
    is_low: boolean;
    is_colour: boolean;
}

/** What the last save flashed (`tree_saved`), so the page shows it. */
export interface SavedNode {
    kind: 'product' | 'category';
    id: number;
    path?: number[];
    key: string;
}

/** The card a menu command or a button opens, with its tree context. */
export interface CardRequest {
    productId?: number | null;
    categoryId?: number | null;
    /** A new item from a category's menu: into that category, not the tree's selected one. */
    underCategory?: boolean;
    tab?: string;
}

/** A category card: a new one under `parent`, or an existing one by id. */
export interface CategoryCardRequest {
    id?: number | null;
    parentId?: number | null;
    parent?: { code: string | null; name: string } | null;
}

export async function getJson<T>(url: string): Promise<T> {
    const response = await fetch(url, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });

    if (!response.ok) {
        throw new Error(`${response.status}`);
    }

    return (await response.json()) as T;
}
