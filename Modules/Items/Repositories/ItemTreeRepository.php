<?php

namespace Modules\Items\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Accounting\Services\StockLevelService;
use Modules\Accounting\Support\Number;
use Modules\Core\Repositories\BaseEloquentRepository;
use Modules\Core\Support\Search\TextNormalizer;
use Modules\Items\Entities\Category;
use Modules\Items\Entities\CategoryFinish;
use Modules\Items\Entities\Product;
use Modules\Items\Repositories\Contracts\ItemTreeRepositoryInterface;
use Modules\Items\Services\ItemTreeService;
use Modules\Items\Support\CategorySearch;
use Modules\Items\Support\KgPriceResolver;
use Modules\Items\Support\PriceGroupSearch;
use Modules\Items\Support\ProductSearch;
use Modules\Items\Support\Search\SearchFilters;
use Modules\Items\Support\Search\SearchHighlighter;
use Modules\Items\Support\Search\SearchQuery;

/**
 * قراءات شجرة الاصناف كما في النظام القديم: الشجرة تُحمَّل عند الطلب (لا تُجلب فروع تصنيف ولا
 * ألوانه ولا اصنافه الا عند فتحها)، وجدول العقدة المختارة (العقدة نفسها صف داكن ثم ابناؤها)،
 * والبحث، ونافذة الكمية.
 *
 * اللون قبل المقطع (قرار صاحب النظام 2026-12-10): التصنيف ← ألوانه (لون التصنيف، برصيد الكغم
 * وسعره) ← أصناف ذلك اللون، والمقطع بلا لون تحت «بلا لون». ما ليس في لون من ألوان التصنيف
 * (اصناف الكمية، وصنف الوزن بلا لون ولا قياس قطعة) يبقى تحت التصنيف مباشرة.
 */
class ItemTreeRepository extends BaseEloquentRepository implements ItemTreeRepositoryInterface
{
    public function __construct(Product $model, private readonly ItemTreeService $tree)
    {
        parent::__construct($model);
    }

    public function roots(): array
    {
        return $this->categoryQuery()
            ->whereNull('parent_id')
            ->get()
            ->map(fn (Category $category): array => $this->categoryNode($category))
            ->values()
            ->all();
    }

    public function children(int $categoryId, int $limit): array
    {
        if (! Category::query()->whereKey($categoryId)->exists()) {
            return ['categories' => [], 'colours' => [], 'products' => [], 'has_more' => false];
        }

        $products = $this->categoryProductsQuery($categoryId)->limit($limit + 1)->get();
        $coloured = $this->tree->colouredIds($products->modelKeys());
        $groups = $this->categoryGroups($categoryId);
        $summaries = $this->groupSummaries($groups->modelKeys());

        return [
            'categories' => $this->categoryQuery()
                ->where('parent_id', $categoryId)
                ->get()
                ->map(fn (Category $child): array => $this->categoryNode($child))
                ->values()
                ->all(),
            'colours' => $groups
                ->map(fn (CategoryFinish $group): array => $this->groupNode($group, $summaries))
                ->values()
                ->all(),
            'products' => $products->take($limit)
                ->map(fn (Product $product): array => [
                    'id' => (int) $product->id,
                    'sku' => $product->sku,
                    'name' => $product->name,
                    'has_colours' => isset($coloured[(int) $product->id]),
                ])
                ->values()
                ->all(),
            'has_more' => $products->count() > $limit,
        ];
    }

    public function colours(int $productId): array
    {
        return $this->coloursQuery($productId)->get()
            ->map(fn (Product $colour): array => ['id' => (int) $colour->id, 'sku' => $colour->sku, 'name' => $colour->name])
            ->values()
            ->all();
    }

    public function groupItems(int $groupId, int $limit): array
    {
        $items = $this->groupItemsQuery($groupId)->limit($limit + 1)->get();

        return [
            'items' => $items->take($limit)
                ->map(fn (Product $item): array => [
                    'id' => (int) $item->id,
                    'sku' => $item->sku,
                    'name' => $item->name,
                    'parent_id' => $item->parent_id ? (int) $item->parent_id : null,
                ])
                ->values()
                ->all(),
            'has_more' => $items->count() > $limit,
        ];
    }

    public function nodeRows(?int $categoryId, ?int $productId, int $limit, ?int $groupId = null): array
    {
        if ($groupId) {
            $group = CategoryFinish::query()->with(['category.translations', 'finish'])->find($groupId);

            if (! $group) {
                return ['rows' => [], 'has_more' => false];
            }

            $items = $this->groupItemsQuery($group->id)->limit($limit + 1)->get();

            return [
                'rows' => [
                    $this->groupRow($group, $this->groupSummaries([$group->id]), header: true),
                    ...$items->take($limit)->map(fn (Product $item): array => $this->productRow($item))->all(),
                ],
                'has_more' => $items->count() > $limit,
            ];
        }

        if ($productId) {
            $item = Product::query()->with('translations')->whereNull('parent_id')->find($productId);

            if (! $item) {
                return ['rows' => [], 'has_more' => false];
            }

            $colours = $this->coloursQuery($item->id)->limit($limit + 1)->get();

            return [
                'rows' => [
                    $this->productRow($item, header: true, hasColours: $colours->isNotEmpty()),
                    ...$colours->take($limit)->map(fn (Product $colour): array => $this->productRow($colour))->all(),
                ],
                'has_more' => $colours->count() > $limit,
            ];
        }

        $category = $categoryId ? Category::query()->with('translations')->find($categoryId) : null;

        if (! $category) {
            return ['rows' => [], 'has_more' => false];
        }

        $children = $this->categoryQuery()->where('parent_id', $category->id)->get();
        $groups = $this->categoryGroups($category->id);
        $summaries = $this->groupSummaries($groups->modelKeys());
        $products = $this->categoryProductsQuery($category->id)->limit($limit + 1)->get();
        $coloured = $this->tree->colouredIds($products->modelKeys());

        return [
            'rows' => [
                $this->categoryRow($category, header: true),
                ...$children->map(fn (Category $child): array => $this->categoryRow($child))->all(),
                ...$groups->map(fn (CategoryFinish $group): array => $this->groupRow($group, $summaries))->all(),
                ...$products->take($limit)->map(fn (Product $product): array => $this->productRow($product, hasColours: isset($coloured[(int) $product->id])))->all(),
            ],
            'has_more' => $products->count() > $limit,
        ];
    }

    public function searchRows(string $search, SearchFilters $filters, int $limit): array
    {
        $result = ProductSearch::find($search, $limit, $filters);
        $query = $result->query;

        // الفئات لا نوع لها ولا حالة، فلا تظهر مع هاتين التصفيتين.
        $categories = $filters->pricingType === null && $filters->active === null
            ? CategorySearch::search($query, 10)
            : collect();

        if ($filters->categoryIds !== null) {
            $categories = $categories->filter(fn (Category $category): bool => in_array((int) $category->id, $filters->categoryIds, true));
        }

        $rows = [];

        foreach ($categories as $category) {
            $rows[] = $this->categoryRow($category, query: $query);
        }

        // ألوان التصنيفات (اللون او رقمه او التصنيف)، كما في البحث باللون اولاً؛ كلها بالوزن.
        if ($filters->pricingType !== 'simple' && $filters->active === null) {
            $groupIds = array_column(PriceGroupSearch::search($query->raw, 10, $filters->categoryIds), 'id');
            $groups = CategoryFinish::query()->with(['category.translations', 'finish'])->whereIn('id', $groupIds)->get()->keyBy('id');
            $summaries = $this->groupSummaries($groupIds);

            foreach ($groupIds as $groupId) {
                if ($group = $groups->get($groupId)) {
                    $rows[] = $this->groupRow($group, $summaries, query: $query, withCategory: true);
                }
            }
        }

        // أصناف الألوان ليست في الفهرس: يظهر صنفها، ومنه تُفتح ألوانه.
        if ($result->ids !== []) {
            $products = Product::query()
                ->with([
                    'translations:id,product_id,locale,name',
                    'categories.translations',
                    'brand.translations',
                    'manufacturers.translations',
                    'productBarcodes:id,product_id,barcode,sort_order',
                    'synonymProduct' => fn ($query) => $query->select(['id', 'sku'])->with('translations:id,product_id,locale,name'),
                ])
                ->whereIn('id', $result->ids)
                ->get()
                ->keyBy('id');
            $coloured = $this->tree->colouredIds($result->ids);

            foreach ($result->ids as $id) {
                if ($product = $products->get($id)) {
                    $rows[] = $this->productRow($product, query: $query, hasColours: isset($coloured[(int) $id]));
                }
            }
        }

        return [
            'rows' => $rows,
            'has_more' => $result->hasMore,
            'summary' => [
                'count' => count($rows),
                'has_more' => $result->hasMore,
                'approximate' => $result->approximate,
                'corrected_from' => $result->correctedFrom,
                'corrected_to' => $result->correctedFrom !== null ? $query->raw : null,
            ],
        ];
    }

    public function quantityRows(int $productId): array
    {
        $item = Product::query()->with(['translations', 'unit.translations'])->find($productId);

        if (! $item) {
            return [];
        }

        $colours = Product::query()->with(['translations', 'unit.translations'])->where('parent_id', $item->id)->catalogOrder()->get();

        // الأرصدة من StockLevelService وحده: الصنف مجموع ألوانه (productLevels)، وكل لون بقطعه ووزنها،
        // وكيلو لون تصنيفه (التصنيف × اللون) من رصيد المجموعة نفسها كما في اتقان.
        $stock = app(StockLevelService::class);
        $itemLevels = $stock->productLevels((int) $item->id)['levels'];
        $levels = $stock->levels($colours->modelKeys());
        $groups = $stock->groupLevels($colours->pluck('category_finish_id')->filter()->all());

        $row = fn (Product $product, array $level, bool $isColour): array => [
            'id' => (int) $product->id,
            'sku' => $product->sku,
            'name' => $product->name,
            'quantity' => (float) $level['on_hand'],
            'weight' => (float) $level['weight'],
            'group_weight' => $isColour && $product->category_finish_id ? (float) ($groups[(int) $product->category_finish_id]['weight'] ?? 0.0) : null,
            'is_total' => ! $isColour && $colours->isNotEmpty(),
            'unit' => $product->unit?->name,
            'min_limit_1' => filled($product->min_limit_1) ? (float) $product->min_limit_1 : null,
            'min_limit_2' => filled($product->min_limit_2) ? (float) $product->min_limit_2 : null,
            'max_limit' => filled($product->max_limit) ? (float) $product->max_limit : null,
            // دون الحد الادنى الاول يُنبَّه عليه كما في تقارير النقص.
            'is_low' => (float) $product->min_limit_1 > 0 && (float) $level['on_hand'] <= (float) $product->min_limit_1,
            'is_colour' => $isColour,
        ];

        return [
            $row($item, $itemLevels, false),
            ...$colours->map(fn (Product $colour): array => $row($colour, $levels[(int) $colour->id], true))->all(),
        ];
    }

    public function moveTargets(string $search): array
    {
        $targets = [];

        foreach (CategorySearch::options($search, 25) as $id => $label) {
            $targets[] = ['value' => (int) $id, 'label' => (string) $label];
        }

        return $targets;
    }

    public function categoryPath(int $categoryId): array
    {
        $ids = [];
        $cursor = $categoryId;

        for ($depth = 0; $cursor && $depth < 20 && ! in_array($cursor, $ids, true); $depth++) {
            $ids[] = $cursor;
            $cursor = (int) Category::query()->whereKey($cursor)->value('parent_id');
        }

        return array_reverse($ids);
    }

    /* ---------- داخلي ---------- */

    private function categoryQuery(): Builder
    {
        return Category::query()
            ->with('translations')
            ->catalogOrder();
    }

    /**
     * @return array{id: int, code: string|null, name: string}
     */
    private function categoryNode(Category $category): array
    {
        return [
            'id' => (int) $category->id,
            'code' => $category->code,
            'name' => (string) ($category->name ?: $category->slug),
        ];
    }

    /**
     * اصناف التصنيف التي تظهر تحته مباشرة: ما ليس في لون من ألوانه. المقطع الذي في «بلا لون»
     * يظهر تحت ذلك اللون، والمقطع الذي له ألوان في التصنيف تظهر ألوانه تحت ألوان التصنيف.
     */
    private function categoryProductsQuery(int $categoryId): Builder
    {
        $products = (new Product)->getTable();
        $groups = (new CategoryFinish)->getTable();
        $categoryGroups = fn ($query) => $query->select('id')->from($groups)->where('category_id', $categoryId);

        return Product::query()
            ->select(['id', 'sku', 'barcode', 'parent_id', 'pricing_type', 'is_active'])
            ->with('translations:id,product_id,locale,name')
            ->whereNull('parent_id')
            ->whereHas('categories', fn ($query) => $query->where((new Category)->getTable().'.id', $categoryId))
            ->where(fn (Builder $query) => $query->whereNull('category_finish_id')->orWhereNotIn('category_finish_id', $categoryGroups))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')
                ->from($products.' as child')
                ->whereColumn('child.parent_id', $products.'.id')
                ->whereNull('child.deleted_at')
                ->whereIn('child.category_finish_id', $categoryGroups))
            ->catalogOrder();
    }

    /**
     * ألوان التصنيف (لون التصنيف) بأرقامها، و«بلا لون» آخرها.
     *
     * @return Collection<int, CategoryFinish>
     */
    private function categoryGroups(int $categoryId): Collection
    {
        return CategoryFinish::query()
            ->with(['category.translations', 'finish'])
            ->where('category_id', $categoryId)
            ->get()
            ->sortBy(fn (CategoryFinish $group): array => [$group->finish?->is_system ? 1 : 0, $group->number ?? PHP_INT_MAX, $group->id])
            ->values();
    }

    /**
     * أصناف اللون (ألوان المقاطع، والمقطع بلا ألوان في «بلا لون»)، المعطّل منها ايضاً.
     */
    private function groupItemsQuery(int $groupId): Builder
    {
        return PriceGroupSearch::memberQuery([$groupId], activeOnly: false)
            ->select(['id', 'sku', 'barcode', 'parent_id', 'pricing_type', 'is_active'])
            ->with('translations:id,product_id,locale,name')
            ->catalogOrder();
    }

    /**
     * عدد أصناف كل لون، ورصيد كيلوه (StockLevelService::groupLevels) وسعر الكيلو في القائمة العامة
     * (KgPriceResolver::listed)، منسّقة للعرض.
     *
     * @param  array<int, int>  $groupIds
     * @return array<int, array{items: int, weight: string, price: string}>
     */
    private function groupSummaries(array $groupIds): array
    {
        if ($groupIds === []) {
            return [];
        }

        $counts = PriceGroupSearch::memberQuery($groupIds, activeOnly: false)
            ->toBase()
            ->selectRaw('category_finish_id, COUNT(*) as items')
            ->groupBy('category_finish_id')
            ->pluck('items', 'category_finish_id');
        $levels = app(StockLevelService::class)->groupLevels($groupIds);
        $prices = KgPriceResolver::listed($groupIds);

        return collect($groupIds)->mapWithKeys(fn (int $id): array => [$id => [
            'items' => (int) ($counts[$id] ?? 0),
            'weight' => Number::quantity($levels[$id]['weight'] ?? 0),
            'price' => Number::money($prices[$id] ?? 0),
        ]])->all();
    }

    /**
     * @param  array<int, array{items: int, weight: string, price: string}>  $summaries
     * @return array<string, mixed>
     */
    private function groupNode(CategoryFinish $group, array $summaries): array
    {
        return [
            'id' => (int) $group->id,
            'code' => $group->code(),
            'name' => (string) $group->finish?->name,
            'is_active' => (bool) $group->is_active,
            ...($summaries[(int) $group->id] ?? ['items' => 0, 'weight' => '0', 'price' => '0']),
        ];
    }

    /**
     * صف لون التصنيف في الجدول: رقمه (00448-1) واسم اللون، وفي البحث «التصنيف — اللون».
     *
     * @param  array<int, array{items: int, weight: string, price: string}>  $summaries
     * @return array<string, mixed>
     */
    private function groupRow(CategoryFinish $group, array $summaries, bool $header = false, ?SearchQuery $query = null, bool $withCategory = false): array
    {
        $node = $this->groupNode($group, $summaries);
        $name = $withCategory || $header ? $group->label() : $node['name'];

        return [
            'key' => 'g'.$group->id,
            'kind' => 'colour',
            'id' => (int) $group->id,
            'sku' => $node['code'],
            'barcode' => null,
            'name' => $name,
            'parent_id' => null,
            'category_id' => (int) $group->category_id,
            'is_header' => $header,
            'has_colours' => false,
            'is_colour' => false,
            'is_inactive' => ! $node['is_active'],
            'html' => $query ? $this->highlightedCells($node['code'], null, $name, $query) : null,
            'matched_in' => null,
            'group' => ['items' => $node['items'], 'weight' => $node['weight'], 'price' => $node['price']],
        ];
    }

    private function coloursQuery(int $productId): Builder
    {
        return Product::query()
            ->select(['id', 'sku', 'barcode', 'parent_id', 'pricing_type', 'is_active'])
            ->with('translations:id,product_id,locale,name')
            ->where('parent_id', $productId)
            ->catalogOrder();
    }

    /**
     * @param  bool  $hasColours  للصنف أصناف ألوان تحته (ItemTreeService::colouredIds)
     * @return array<string, mixed>
     */
    private function productRow(Product $product, bool $header = false, ?SearchQuery $query = null, bool $hasColours = false): array
    {
        return [
            'key' => 'p'.$product->id,
            'kind' => 'product',
            'id' => (int) $product->id,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'name' => $product->name,
            'parent_id' => $product->parent_id ? (int) $product->parent_id : null,
            'is_header' => $header,
            'has_colours' => $hasColours,
            'is_colour' => filled($product->parent_id),
            'is_inactive' => $query !== null && (int) $product->is_active === 0,
            'html' => $query ? $this->highlightedCells($product->sku, $product->barcode, $product->name, $query) : null,
            'matched_in' => $query ? $this->matchedIn($product, $query) : null,
            'category_id' => null,
            'group' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function categoryRow(Category $category, bool $header = false, ?SearchQuery $query = null): array
    {
        $name = $category->name ?: $category->slug;

        return [
            'key' => 'c'.$category->id,
            'kind' => 'category',
            'id' => (int) $category->id,
            'sku' => $category->code,
            'barcode' => null,
            'name' => $name,
            'parent_id' => null,
            'is_header' => $header,
            'has_colours' => false,
            'is_colour' => false,
            'is_inactive' => false,
            'html' => $query ? $this->highlightedCells($category->code, null, $name, $query) : null,
            'matched_in' => null,
            'category_id' => (int) $category->id,
            'group' => null,
        ];
    }

    /**
     * HTML آمن من SearchHighlighter (النص مُهرَّب وما طابق داخل <mark>).
     *
     * @return array{sku: string, barcode: string, name: string}
     */
    private function highlightedCells(?string $sku, ?string $barcode, ?string $name, SearchQuery $query): array
    {
        return [
            'sku' => (string) SearchHighlighter::highlight($sku, $query),
            'barcode' => (string) SearchHighlighter::highlight($barcode, $query),
            'name' => (string) SearchHighlighter::highlight($name, $query),
        ];
    }

    /**
     * الحقل الذي طابقت فيه كلمات البحث اذا لم تكن كلها في الاسم او الرقم او الباركود، ليعرف
     * المستخدم لماذا ظهر الصنف.
     */
    private function matchedIn(Product $product, SearchQuery $query): ?string
    {
        $visible = ' '.implode(' ', TextNormalizer::indexWords($product->name.' '.$product->sku.' '.$product->barcode)).' ';
        $missing = array_filter($query->terms, fn (string $term): bool => ! $this->containsTerm($visible, $term, $query));

        if ($missing === []) {
            return null;
        }

        $sources = [
            __('Barcode') => $product->productBarcodes->pluck('barcode')->all(),
            __('Category') => $product->categories->map(fn (Category $category): string => trim($category->name.' '.$category->code))->all(),
            __('Brand') => [$product->brand?->name],
            __('Manufacturer') => $product->manufacturers->pluck('name')->all(),
            __('Synonym Item') => [$product->synonymProduct ? trim($product->synonymProduct->sku.' '.$product->synonymProduct->name) : null],
            __('Shelf') => [$product->shelf],
        ];

        foreach ($sources as $label => $texts) {
            foreach (array_filter($texts) as $text) {
                $words = ' '.implode(' ', TextNormalizer::indexWords($text)).' ';

                foreach ($missing as $term) {
                    if ($this->containsTerm($words, $term, $query)) {
                        return $label.': '.$text;
                    }
                }
            }
        }

        return null;
    }

    private function containsTerm(string $words, string $term, SearchQuery $query): bool
    {
        foreach ($query->variants($term) as $variant) {
            if (str_contains($words, ' '.$variant)) {
                return true;
            }
        }

        return false;
    }
}
