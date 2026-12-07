<?php

namespace Modules\Items\Repositories\Contracts;

use Modules\Core\Repositories\Contracts\RepositoryInterface;
use Modules\Items\Entities\Category;
use Modules\Items\Support\Search\SearchFilters;

/**
 * Reads of the items tree page (products.tree): the lazily loaded tree, the table of the chosen
 * node, the search, the quantity window and the move targets. The tree is category → item →
 * its colour items (`parent_id`); there is no main item.
 */
interface ItemTreeRepositoryInterface extends RepositoryInterface
{
    /** One batch of items inside a category of the tree, and of rows in the table. */
    public const PAGE = 50;

    /**
     * The root categories, `{id, code, name}`.
     *
     * @return list<array{id: int, code: string|null, name: string}>
     */
    public function roots(): array;

    /**
     * What opens under a category: its sub-categories, then its items (not their colour items,
     * which open under their item), at most $limit items, each with `has_colours`.
     *
     * @return array{categories: list<array<string, mixed>>, products: list<array<string, mixed>>, has_more: bool}
     */
    public function children(int $categoryId, int $limit): array;

    /**
     * The colour items under an item, `{id, sku, name}`.
     *
     * @return list<array{id: int, sku: string|null, name: string|null}>
     */
    public function colours(int $productId): array;

    /**
     * The table of the chosen node: the node itself (header row), then its children. An item
     * ($productId) shows its colour items; a category its sub-categories then its items.
     *
     * @return array{rows: list<array<string, mixed>>, has_more: bool}
     */
    public function nodeRows(?int $categoryId, ?int $productId, int $limit): array;

    /**
     * Search results: matching categories, then items by relevance.
     *
     * @return array{rows: list<array<string, mixed>>, has_more: bool, summary: array<string, mixed>}
     */
    public function searchRows(string $search, SearchFilters $filters, int $limit): array;

    /**
     * Stock and limits of an item (the total of its colours), then each colour item with its
     * pieces, kg and the kg of its category colour (StockLevelService).
     *
     * @return list<array<string, mixed>>
     */
    public function quantityRows(int $productId): array;

    /**
     * Destination categories of a move.
     *
     * @return list<array{value: int, label: string}>
     */
    public function moveTargets(string $search): array;

    /**
     * The category and its parents, the root first.
     *
     * @return list<int>
     */
    public function categoryPath(int $categoryId): array;
}
