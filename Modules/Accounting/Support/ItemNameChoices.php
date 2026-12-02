<?php

namespace Modules\Accounting\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Support\Search\TextNormalizer;
use Modules\Items\Entities\Category;
use Modules\Items\Entities\CategoryFinish;
use Modules\Items\Entities\Product;
use Modules\Items\Enums\ItemType;
use Modules\Items\Support\CategorySearch;
use Modules\Items\Support\ProductSearch;

/**
 * اختيار الصنف في المستندات بالاسم مرة واحدة: الاسم نفسه عند عدة شركات («سنة منخل K3400» عند
 * الوبين وسبير وكليل) سطر واحد في البحث، ثم تُختار الشركة، ثم اللون.
 *
 * الشركة هي تصنيف الصنف تحت التصنيف الأعلى (ألمنيوم ← الوبين)، ولو كان الصنف في فرع تحتها.
 */
final class ItemNameChoices
{
    /**
     * نتائج البحث بالاسم: ما له خيار واحد صنف مباشر، وما له اكثر سطر باسمه وعدد شركاته.
     *
     * @param  array<int, string>  $options  نتائج ProductSearch بترتيبها: المعرّف => التسمية
     * @return list<array<string, mixed>>
     */
    public static function results(array $options, mixed $categoryId = null, int $limit = 25): array
    {
        $names = Product::query()->with('translations')->whereIn('id', array_keys($options))->get()
            ->mapWithKeys(fn (Product $product): array => [(int) $product->id => (string) $product->name]);
        $choices = self::byName($names->unique()->values()->all(), $categoryId);
        $results = [];

        foreach (array_keys($options) as $id) {
            $name = $names[$id] ?? null;
            $key = self::key((string) $name);

            if ($name === null || isset($results[$key])) {
                continue;
            }

            $companies = $choices[$key] ?? [];
            $items = array_merge(...array_column($companies, 'items')) ?: [['id' => $id, 'label' => $options[$id], 'group_label' => null]];

            $results[$key] = count($items) === 1
                ? ['id' => $items[0]['id'], 'label' => $items[0]['label'], 'kind' => 'item', 'group_label' => $items[0]['group_label']]
                : ['id' => $id, 'label' => $name, 'kind' => 'name', 'group_label' => null, 'companies' => count($companies), 'choices' => count($items)];

            if (count($results) === $limit) {
                break;
            }
        }

        return array_values($results);
    }

    /**
     * شركات اسم الصنف وألوانه عند كل شركة. company: موضع الشركة المكتوبة في نص البحث، او null.
     *
     * @return array{label: string, companies: list<array<string, mixed>>, company: ?int}
     */
    public static function of(int $productId, string $term = '', mixed $categoryId = null): array
    {
        $product = Product::query()->with('translations')->findOrFail($productId);
        $name = (string) $product->name;
        $companies = self::byName([$name], $categoryId)[self::key($name)] ?? [];

        return ['label' => $name, 'companies' => $companies, 'company' => self::writtenCompany($companies, $name, $term)];
    }

    /**
     * @param  list<string>  $names
     * @return array<string, list<array{id: int, label: string, items: list<array<string, mixed>>}>> مفتاح الاسم => شركاته
     */
    private static function byName(array $names, mixed $categoryId): array
    {
        if ($names === []) {
            return [];
        }

        $products = Product::query()
            ->with(['translations', 'categories'])
            ->whereNull('parent_id')
            ->where('item_type', '!=', ItemType::SERVICE->value)
            ->whereKey(self::idsNamed($names))
            ->when(filled($categoryId), fn (Builder $query) => $query->whereHas('categories', fn (Builder $query) => $query->whereKey(CategorySearch::withDescendantIds([$categoryId]))))
            ->catalogOrder()
            ->get();
        $colours = Product::query()
            ->whereIn('parent_id', $products->modelKeys())
            ->whereNotNull('category_finish_id')
            ->where('is_active', 1)
            ->catalogOrder()
            ->get()
            ->groupBy('parent_id');
        $groups = CategoryFinish::query()
            ->with(['category.translations', 'finish'])
            ->whereIn('id', $colours->flatten()->concat($products)->pluck('category_finish_id')->filter()->unique()->all())
            ->get()
            ->keyBy('id');
        $labels = ProductSearch::labels([...$colours->flatten()->pluck('id')->all(), ...$products->modelKeys()]);
        $companyOf = self::companies($products->flatMap(fn (Product $product) => $product->categories->pluck('id'))->unique()->all());

        return $products
            ->groupBy(fn (Product $product): string => self::key((string) $product->name))
            ->map(function (Collection $sameName) use ($colours, $groups, $labels, $companyOf): array {
                // الصنف الموقوف لا يُعرض، الا اذا كان كل ما بهذا الاسم موقوفاً.
                $active = $sameName->filter(fn (Product $product): bool => (int) $product->is_active !== 0);

                return ($active->isEmpty() ? $sameName : $active)
                    ->groupBy(fn (Product $product): int => $companyOf[(int) $product->categories->first()?->id]['id'] ?? 0)
                    ->map(fn (Collection $items, int $companyId): array => [
                        'id' => $companyId,
                        'label' => $companyOf[(int) $items->first()->categories->first()?->id]['label'] ?? __('No company'),
                        'items' => $items
                            ->flatMap(fn (Product $product): array => ($colours[$product->id] ?? collect([$product]))
                                ->map(fn (Product $item): array => self::item($item, $product, $groups, $labels))
                                ->all())
                            ->sortBy([['colour', 'asc'], ['code', 'asc']])
                            ->values()
                            ->all(),
                    ])
                    ->sortBy('label')
                    ->values()
                    ->all();
            })
            ->all();
    }

    /**
     * معرّفات الاصناف بهذه الاسماء من فهرس الاسم في الترجمات، لا بمرور على جدول الاصناف.
     *
     * @param  list<string>  $names
     * @return list<int>
     */
    private static function idsNamed(array $names): array
    {
        return DB::table(config('items.table_prefix').'product_translations')
            // الفهرس (locale, name).
            ->whereIn('locale', array_unique([app()->getLocale(), config('app.fallback_locale'), 'ar', 'en']))
            ->whereIn('name', $names)
            ->pluck('product_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, CategoryFinish>  $groups
     * @param  array<int, string>  $labels
     * @return array<string, mixed>
     */
    private static function item(Product $item, Product $parent, Collection $groups, array $labels): array
    {
        $group = $item->category_finish_id ? $groups->get($item->category_finish_id) : null;

        return [
            'id' => (int) $item->id,
            'kind' => 'item',
            'label' => $labels[(int) $item->id] ?? (string) $item->id,
            'colour' => (string) $group?->labelFor($parent->categories->pluck('id')->all()),
            'code' => (string) $item->sku,
            'group_label' => $group?->label(),
        ];
    }

    /**
     * شركة كل تصنيف: جدّه الذي تحت التصنيف الأعلى مباشرة، او هو نفسه ان كان اعلى تصنيف.
     *
     * @param  array<int, int>  $categoryIds
     * @return array<int, array{id: int, label: string}>
     */
    private static function companies(array $categoryIds): array
    {
        if ($categoryIds === []) {
            return [];
        }

        $parents = Category::query()->pluck('parent_id', 'id');
        $companyOf = collect($categoryIds)->mapWithKeys(function (int $id) use ($parents): array {
            $company = $id;
            $seen = [];

            while (($parent = $parents[$company] ?? null) && ($parents[$parent] ?? null) && ! isset($seen[$company])) {
                $seen[$company] = true;
                $company = (int) $parent;
            }

            return [$id => $company];
        });
        $names = Category::query()->with('translations')->whereKey($companyOf->unique()->all())->get()->keyBy('id');

        return $companyOf->map(fn (int $company): array => ['id' => $company, 'label' => (string) $names->get($company)?->name])->all();
    }

    /**
     * الشركة التي كتبها المستخدم مع الاسم («سنة منخل سبير»): كل كلمات اسمها في نص البحث بعد اخذ
     * كلمات اسم الصنف منه، والاطول اولاً («كليل سيستم» قبل «كليل»). null ان لم تُكتب او تساوت اثنتان.
     *
     * @param  list<array<string, mixed>>  $companies
     */
    private static function writtenCompany(array $companies, string $name, string $term): ?int
    {
        $written = self::words($term);

        foreach (self::words($name) as $word) {
            $at = array_search($word, $written, true);

            if ($at !== false) {
                unset($written[$at]);
            }
        }

        $matches = collect($companies)
            ->map(fn (array $company): array => self::words($company['label']))
            ->filter(fn (array $words): bool => $words !== [] && array_diff($words, $written) === [])
            ->map(fn (array $words): int => count($words));
        $best = $matches->filter(fn (int $count): bool => $count === $matches->max());

        return $best->count() === 1 ? (int) $best->keys()->first() : null;
    }

    /**
     * كلمات النص الموحَّد مع تكرارها.
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        return array_values(array_filter(explode(' ', TextNormalizer::normalize($text)), fn (string $word): bool => $word !== ''));
    }

    private static function key(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }
}
