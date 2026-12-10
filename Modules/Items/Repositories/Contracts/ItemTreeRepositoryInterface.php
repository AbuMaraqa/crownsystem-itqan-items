<?php

namespace Modules\Items\Repositories\Contracts;

use Modules\Core\Repositories\Contracts\RepositoryInterface;
use Modules\Items\Entities\Category;
use Modules\Items\Support\Search\SearchFilters;

/**
 * Reads of the items tree page (products.tree): the lazily loaded tree, the table of the chosen
 * node, the search, the quantity window and the move targets. Colour comes before the item
 * (owner, 2026-12-10): category → its colours (CategoryFinish, with kg stock and price) → the
 * colour items of that colour; a profile with no colour sits under «بلا لون». What is in none of
 * the category's colours (quantity items) stays directly under the category.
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
     * What opens under a category: its sub-categories, its colours `{id, code, name, is_active,
     * items, weight, price}`, then the items in none of its colours (at most $limit), each with
     * `has_colours`.
     *
     * @return array{categories: list<array<string, mixed>>, colours: list<array<string, mixed>>, products: list<array<string, mixed>>, has_more: bool}
     */
    public function children(int $categoryId, int $limit): array;

    /**
     * What opens under a category colour: its colour items (and profiles of «بلا لون»), inactive
     * ones too, at most $limit, `{id, sku, name, parent_id}`.
     *
     * @return array{items: list<array<string, mixed>>, has_more: bool}
     */
    public function groupItems(int $groupId, int $limit): array;

    /**
     * The colour items under an item, `{id, sku, name}`.
     *
     * @return list<array{id: int, sku: string|null, name: string|null}>
     */
    public function colours(int $productId): array;

    /**
     * The table of the chosen node: the node itself (header row), then its children. A category
     * colour ($groupId) shows its colour items; an item ($productId) its colour items; a category
     * its sub-categories, its colours, then its other items.
     *
     * @return array{rows: list<array<string, mixed>>, has_more: bool}
     */
    public function nodeRows(?int $categoryId, ?int $productId, int $limit, ?int $groupId = null): array;

    /**
     * Search results: matching categories, matching category colours, then items by relevance.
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
