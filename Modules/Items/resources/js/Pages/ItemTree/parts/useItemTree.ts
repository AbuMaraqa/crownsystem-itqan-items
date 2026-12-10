import { router } from '@inertiajs/vue3';
import { computed, inject, provide, reactive, ref, shallowRef, type InjectionKey } from 'vue';

import { route } from '@/lib/route';

import { getJson, type CategoryChildren, type GroupItems, type NodeKind, type RowsResponse, type SearchSummary, type TreeCategory, type TreeColour, type TreeRow } from './types';

export interface TreeFilters {
    q: string;
    type: string;
    status: string;
}

/**
 * The state of the items tree page, shared by the tree, the table and the windows. Colour comes
 * before the item: category → its colours (category × colour) → the colour items of that colour.
 * The tree loads lazily (a category's children, a colour's items and an item's colour items only
 * when they open); the table shows the chosen node (the node itself as a dark header row, then its
 * children) or the search results.
 */
export function createItemTree(initialRoots: TreeCategory[], filters: TreeFilters, pageSize: number) {
    const roots = shallowRef<TreeCategory[]>(initialRoots);
    const expandedCategories = ref(new Set<number>());
    const expandedGroups = ref(new Set<number>());
    const expandedProducts = ref(new Set<number>());
    const children = reactive(new Map<number, CategoryChildren & { limit: number }>());
    const groupItems = reactive(new Map<number, GroupItems & { limit: number }>());
    const colours = reactive(new Map<number, TreeColour[]>());
    const loading = ref(new Set<string>());

    const activeNode = ref<string | null>(null);
    const selectedCategoryId = ref<number | null>(null);
    const selectedGroupId = ref<number | null>(null);
    const selectedProductId = ref<number | null>(null);
    const highlightedId = ref<number | null>(null);
    const highlightedCategoryId = ref<number | null>(null);
    const highlightedGroupId = ref<number | null>(null);

    const search = ref(filters.q);
    const searchPricing = ref(filters.type);
    const searchStatus = ref(filters.status);
    const searchInSelected = ref(false);
    const tableLimit = ref(pageSize);

    const rows = shallowRef<TreeRow[]>([]);
    const hasMoreRows = ref(false);
    const summary = shallowRef<SearchSummary | null>(null);
    const rowsLoading = ref(false);
    let rowsRequest = 0;

    function busy(key: string, on: boolean): void {
        const next = new Set(loading.value);

        if (on) next.add(key);
        else next.delete(key);

        loading.value = next;
    }

    function toggled(set: Set<number>, id: number, open?: boolean): Set<number> {
        const next = new Set(set);
        const shouldOpen = open ?? !next.has(id);

        if (shouldOpen) next.add(id);
        else next.delete(id);

        return next;
    }

    /* ---------- the tree ---------- */

    async function loadChildren(categoryId: number, limit?: number): Promise<void> {
        const size = limit ?? children.get(categoryId)?.limit ?? pageSize;
        busy(`c${categoryId}`, true);

        try {
            const data = await getJson<CategoryChildren>(route('products.tree.children', { category: categoryId, limit: size }));
            children.set(categoryId, { ...data, limit: size });
        } finally {
            busy(`c${categoryId}`, false);
        }
    }

    async function loadGroupItems(groupId: number, limit?: number): Promise<void> {
        const size = limit ?? groupItems.get(groupId)?.limit ?? pageSize;
        busy(`g${groupId}`, true);

        try {
            const data = await getJson<GroupItems>(route('products.tree.groups', { group: groupId, limit: size }));
            groupItems.set(groupId, { ...data, limit: size });
        } finally {
            busy(`g${groupId}`, false);
        }
    }

    async function loadColours(productId: number): Promise<void> {
        busy(`p${productId}`, true);

        try {
            colours.set(productId, await getJson<TreeColour[]>(route('products.tree.colours', productId)));
        } finally {
            busy(`p${productId}`, false);
        }
    }

    function toggleCategory(categoryId: number): void {
        const open = !expandedCategories.value.has(categoryId);
        expandedCategories.value = toggled(expandedCategories.value, categoryId, open);

        if (open && !children.has(categoryId)) void loadChildren(categoryId);

        selectCategory(categoryId);
    }

    function toggleGroup(groupId: number, categoryId: number): void {
        const open = !expandedGroups.value.has(groupId);
        expandedGroups.value = toggled(expandedGroups.value, groupId, open);

        if (open && !groupItems.has(groupId)) void loadGroupItems(groupId);

        selectGroup(groupId, categoryId);
    }

    function showMoreInGroup(groupId: number): void {
        void loadGroupItems(groupId, (groupItems.get(groupId)?.limit ?? pageSize) + pageSize);
    }

    function toggleProduct(productId: number, categoryId: number | null): void {
        const open = !expandedProducts.value.has(productId);
        expandedProducts.value = toggled(expandedProducts.value, productId, open);

        if (open && !colours.has(productId)) void loadColours(productId);

        selectProduct(productId, { categoryId, hasColours: true });
    }

    function showMoreInTree(categoryId: number): void {
        void loadChildren(categoryId, (children.get(categoryId)?.limit ?? pageSize) + pageSize);
    }

    /* ---------- choosing a node ---------- */

    function resetTable(): void {
        search.value = '';
        tableLimit.value = pageSize;
    }

    function selectCategory(categoryId: number): void {
        activeNode.value = `c${categoryId}`;
        selectedCategoryId.value = categoryId;
        selectedGroupId.value = null;
        selectedProductId.value = null;
        highlightedId.value = null;
        highlightedCategoryId.value = null;
        highlightedGroupId.value = null;
        resetTable();
        void loadRows();
    }

    /** A category colour: the table shows it, then its colour items. */
    function selectGroup(groupId: number, categoryId: number | null): void {
        activeNode.value = `g${groupId}`;
        selectedGroupId.value = groupId;
        selectedProductId.value = null;
        highlightedId.value = null;
        highlightedCategoryId.value = null;
        highlightedGroupId.value = null;
        if (categoryId) selectedCategoryId.value = categoryId;
        resetTable();
        void loadRows();
    }

    /**
     * An item picked in the tree. An item with colour items shows them; another item is shown among
     * its siblings in the node it was picked from (the category colour `groupId`, the category, or
     * the item `parentId` of a colour).
     */
    function selectProduct(productId: number, context: { categoryId?: number | null; groupId?: number | null; parentId?: number | null; hasColours?: boolean }): void {
        activeNode.value = `p${productId}`;
        highlightedId.value = productId;
        highlightedCategoryId.value = null;
        highlightedGroupId.value = null;
        resetTable();

        selectedGroupId.value = context.groupId ?? null;

        if (context.groupId) selectedProductId.value = null;
        else if (context.hasColours) selectedProductId.value = productId;
        else if (context.parentId) selectedProductId.value = context.parentId;
        else selectedProductId.value = null;

        if (context.categoryId) selectedCategoryId.value = context.categoryId;

        void loadRows();
    }

    /** Opens a category in the tree with its parents, and chooses it. */
    async function enterCategory(categoryId: number, path?: number[]): Promise<void> {
        const ids = path ?? (await getJson<number[]>(route('products.tree.path', categoryId)));

        for (const id of ids) {
            expandedCategories.value = toggled(expandedCategories.value, id, true);
            if (id !== categoryId || !children.has(id)) await loadChildren(id);
        }

        selectCategory(categoryId);
    }

    /** Opens a category colour in the tree (its category and the category's parents) and chooses it. */
    async function enterGroup(groupId: number, categoryId: number): Promise<void> {
        await enterCategory(categoryId);
        expandedGroups.value = toggled(expandedGroups.value, groupId, true);
        if (!groupItems.has(groupId)) await loadGroupItems(groupId);
        selectGroup(groupId, categoryId);
    }

    function selectRow(row: TreeRow): void {
        highlightedId.value = row.kind === 'product' ? row.id : null;
        highlightedCategoryId.value = row.kind === 'category' ? row.id : null;
        highlightedGroupId.value = row.kind === 'colour' ? row.id : null;
    }

    /** "All": the tree from its start, nothing chosen, no search. */
    function showAll(): void {
        expandedCategories.value = new Set();
        expandedGroups.value = new Set();
        expandedProducts.value = new Set();
        children.clear();
        groupItems.clear();
        colours.clear();
        activeNode.value = null;
        selectedCategoryId.value = null;
        selectedGroupId.value = null;
        selectedProductId.value = null;
        highlightedId.value = null;
        highlightedCategoryId.value = null;
        highlightedGroupId.value = null;
        resetTable();
        void loadRows();
    }

    /* ---------- the table ---------- */

    async function loadRows(): Promise<void> {
        const term = search.value.trim();
        const request = ++rowsRequest;

        if (!term && !selectedProductId.value && !selectedGroupId.value && !selectedCategoryId.value) {
            rows.value = [];
            hasMoreRows.value = false;
            summary.value = null;
            return;
        }

        const query: Record<string, string | number> = { limit: tableLimit.value };

        if (term) {
            query.q = term;
            if (searchPricing.value) query.type = searchPricing.value;
            if (searchStatus.value) query.status = searchStatus.value;
            if (searchInSelected.value && selectedCategoryId.value) {
                query.category = selectedCategoryId.value;
                query.inside = 1;
            }
        } else if (selectedGroupId.value) {
            query.colour = selectedGroupId.value;
        } else if (selectedProductId.value) {
            query.product = selectedProductId.value;
        } else if (selectedCategoryId.value) {
            query.category = selectedCategoryId.value;
        }

        rowsLoading.value = true;

        try {
            const data = await getJson<RowsResponse>(route('products.tree.rows', query));

            // A newer search replaced this one.
            if (request !== rowsRequest) return;

            rows.value = data.rows;
            hasMoreRows.value = data.has_more;
            summary.value = data.summary;
        } finally {
            if (request === rowsRequest) rowsLoading.value = false;
        }
    }

    function restartSearch(): void {
        tableLimit.value = pageSize;
        highlightedId.value = null;
        highlightedCategoryId.value = null;
        highlightedGroupId.value = null;
        void loadRows();

        // The search lives in the page's address: kept on reload, can be shared.
        const params: Record<string, string> = {};
        if (search.value.trim()) params.q = search.value.trim();
        if (searchPricing.value) params.type = searchPricing.value;
        if (searchStatus.value) params.status = searchStatus.value;

        router.replace({ url: route('products.tree', params), preserveState: true, preserveScroll: true });
    }

    function clearSearch(): void {
        search.value = '';
        searchPricing.value = '';
        searchStatus.value = '';
        searchInSelected.value = false;
        restartSearch();
    }

    function showMore(): void {
        tableLimit.value += pageSize;
        void loadRows();
    }

    /**
     * What the buttons act on: the highlighted row, else the node shown as the table's header. A
     * category colour is edited on its category's page (`category`).
     */
    const target = computed<{ product: number | null; category: number | null; group: number | null }>(() => {
        const header = search.value.trim() === '' ? rows.value[0] : undefined;
        const row = highlightedId.value || highlightedCategoryId.value || highlightedGroupId.value
            ? rows.value.find((candidate) => candidate.key === (highlightedId.value ? `p${highlightedId.value}` : highlightedCategoryId.value ? `c${highlightedCategoryId.value}` : `g${highlightedGroupId.value}`))
            : header?.is_header
              ? header
              : undefined;

        if (!row) return { product: highlightedId.value, category: highlightedCategoryId.value, group: null };

        return {
            product: row.kind === 'product' ? row.id : null,
            category: row.kind === 'product' ? null : row.category_id,
            group: row.kind === 'colour' ? row.id : null,
        };
    });

    /** The chosen category's number and name (the header row when it is a category). */
    const selectedCategory = computed(() => {
        const header = rows.value[0];

        return header && header.is_header && header.kind === 'category' && header.id === selectedCategoryId.value ? { code: header.sku, name: header.name ?? '' } : null;
    });

    /** After a write: the open branches, the open items and the table load again. */
    async function refresh(): Promise<void> {
        await Promise.all([
            ...[...children.keys()].filter((id) => expandedCategories.value.has(id)).map((id) => loadChildren(id)),
            ...[...groupItems.keys()].filter((id) => expandedGroups.value.has(id)).map((id) => loadGroupItems(id)),
            ...[...colours.keys()].filter((id) => expandedProducts.value.has(id)).map((id) => loadColours(id)),
            loadRows(),
        ]);

        // Closed branches load fresh when they open again.
        for (const id of [...children.keys()]) if (!expandedCategories.value.has(id)) children.delete(id);
        for (const id of [...groupItems.keys()]) if (!expandedGroups.value.has(id)) groupItems.delete(id);
        for (const id of [...colours.keys()]) if (!expandedProducts.value.has(id)) colours.delete(id);
    }

    function menuKindOf(row: TreeRow): NodeKind {
        return row.kind === 'category' ? 'category' : row.kind === 'colour' ? 'group' : 'product';
    }

    return {
        pageSize,
        roots,
        expandedCategories,
        expandedGroups,
        expandedProducts,
        children,
        groupItems,
        colours,
        loading,
        activeNode,
        selectedCategoryId,
        selectedGroupId,
        selectedProductId,
        highlightedId,
        highlightedCategoryId,
        highlightedGroupId,
        search,
        searchPricing,
        searchStatus,
        searchInSelected,
        tableLimit,
        rows,
        hasMoreRows,
        summary,
        rowsLoading,
        target,
        selectedCategory,
        loadChildren,
        toggleCategory,
        toggleGroup,
        toggleProduct,
        showMoreInTree,
        showMoreInGroup,
        selectCategory,
        selectGroup,
        selectProduct,
        enterCategory,
        enterGroup,
        selectRow,
        showAll,
        loadRows,
        restartSearch,
        clearSearch,
        showMore,
        refresh,
        menuKindOf,
    };
}

export type ItemTree = ReturnType<typeof createItemTree>;

/** The page's handlers the tree nodes call: menus, cards. */
export interface ItemTreeActions {
    openMenu: (event: MouseEvent, kind: NodeKind, id?: number | null) => void;
    openItemCard: (productId: number, tab?: string) => void;
    openCategoryNode: (categoryId: number) => void;
    /** A category colour: its category's page, where its colours and kg prices are edited. */
    openGroupPage: (categoryId: number) => void;
}

const treeKey: InjectionKey<{ tree: ItemTree; actions: ItemTreeActions }> = Symbol('itemTree');

export function provideItemTree(tree: ItemTree, actions: ItemTreeActions): void {
    provide(treeKey, { tree, actions });
}

export function useItemTree(): { tree: ItemTree; actions: ItemTreeActions } {
    const context = inject(treeKey);

    if (!context) throw new Error('useItemTree() outside the items tree page');

    return context;
}
