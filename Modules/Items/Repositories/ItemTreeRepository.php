<?php

namespace Modules\Items\Repositories;

use Illuminate\Database\Eloquent\Builder;
use Modules\Accounting\Services\StockLevelService;
use Modules\Core\Repositories\BaseEloquentRepository;
use Modules\Core\Support\Search\TextNormalizer;
use Modules\Items\Entities\Category;
use Modules\Items\Entities\Product;
use Modules\Items\Repositories\Contracts\ItemTreeRepositoryInterface;
use Modules\Items\Services\ItemTreeService;
use Modules\Items\Support\CategorySearch;
use Modules\Items\Support\ProductSearch;
use Modules\Items\Support\Search\SearchFilters;
use Modules\Items\Support\Search\SearchHighlighter;
use Modules\Items\Support\Search\SearchQuery;

/**
 * قراءات شجرة الاصناف كما في النظام القديم: الشجرة تُحمَّل عند الطلب (لا تُجلب فروع تصنيف ولا
 * اصنافه ولا ألوان صنف الا عند فتحها)، وجدول العقدة المختارة (العقدة نفسها صف داكن ثم ابناؤها)،
 * والبحث، ونافذة الكمية. الشجرة: التصنيف ← الصنف (المقطع) ← أصناف ألوانه (parent_id).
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
            return ['categories' => [], 'products' => [], 'has_more' => false];
        }

        $products = $this->categoryProductsQuery($categoryId)->limit($limit + 1)->get();
        $coloured = $this->tree->colouredIds($products->modelKeys());

        return [
            'categories' => $this->categoryQuery()
                ->where('parent_id', $categoryId)
                ->get()
                ->map(fn (Category $child): array => $this->categoryNode($child))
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

    public function nodeRows(?int $categoryId, ?int $productId, int $limit): array
    {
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
        $products = $this->categoryProductsQuery($category->id)->limit($limit + 1)->get();
        $coloured = $this->tree->colouredIds($products->modelKeys());

        return [
            'rows' => [
                $this->categoryRow($category, header: true),
                ...$children->map(fn (Category $child): array => $this->categoryRow($child))->all(),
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
     * اصناف التصنيف في الشجرة: الأصناف نفسها، لا أصناف ألوانها (تُفتح تحت صنفها).
     */
    private function categoryProductsQuery(int $categoryId): Builder
    {
        return Product::query()
            ->select(['id', 'sku', 'barcode', 'parent_id', 'pricing_type', 'is_active'])
            ->with('translations:id,product_id,locale,name')
            ->whereNull('parent_id')
            ->whereHas('categories', fn ($query) => $query->where((new Category)->getTable().'.id', $categoryId))
            ->catalogOrder();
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
