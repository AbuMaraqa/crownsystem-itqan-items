<?php

namespace Modules\Items\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Core\Support\Search\TextNormalizer;
use Modules\Items\Entities\Category;
use Modules\Items\Entities\CategoryFinish;
use Modules\Items\Entities\Product;
use Modules\Items\Enums\CategoryStatus;

/**
 * بحث مجموعات السعر (التصنيف × اللون) باللون او رقمه او التصنيف: «كريم» يعرض كل التصنيفات التي
 * فيها هذا اللون، و«الوبين اب» يجد «الوبين — أبيض». ثم الأصناف الفرعية للمجموعة المختارة (members).
 *
 * رقم اللون: رقمه في النظام (001)، او رقم مجموعته في النظام القديم، او رقم الدهان في اسمه (7016).
 * المجموعات معدودة (مئات)، فتُطابق في الذاكرة.
 */
final class PriceGroupSearch
{
    private const MAX_DEPTH = 10;

    /**
     * كل المجموعات المطابقة: ما طابق لونه اولاً مرتباً باللون ثم التصنيف، ثم ما طابق تصنيفه، ثم ما
     * طابق تصنيفه الأعلى. المجموعة بلا أصناف مفعّلة لا يُختار منها شيء فلا تُعرض.
     *
     * @param  array<int, int>|null  $categoryIds  الاقتصار على هذه التصنيفات (وبلا نص بحث: كل مجموعاتها)
     * @return list<array{id: int, label: string, code: string, items: int}>
     */
    public static function search(string $term, int $limit = 200, ?array $categoryIds = null): array
    {
        $matches = self::matches($term, $categoryIds, pickable: true);
        $items = self::itemCounts($matches->keys()->all());

        return $matches
            ->filter(fn (CategoryFinish $group): bool => isset($items[(int) $group->id]))
            ->take(max($limit, 1))
            ->map(fn (CategoryFinish $group): array => [
                'id' => (int) $group->id,
                'label' => $group->label(),
                'code' => $group->code(),
                'items' => $items[(int) $group->id],
            ])
            ->values()
            ->all();
    }

    /**
     * للفلاتر والجرد: المجموعات المطابقة ولو كانت بلا أصناف مفعّلة (قد يكون لها رصيد).
     *
     * @return array<int, string> المجموعة => «التصنيف — اللون»، الاقرب اولاً
     */
    public static function options(string $term, int $limit = 8): array
    {
        return self::matches($term)
            ->take(max($limit, 1))
            ->map(fn (CategoryFinish $group): string => $group->label())
            ->all();
    }

    /**
     * هل النص اسم لون او رقمه (لا اسم تصنيف)؟
     */
    public static function isColour(string $term): bool
    {
        $words = TextNormalizer::words($term);

        return $words !== [] && self::groups(null, true)
            ->contains(fn (CategoryFinish $group): bool => in_array(self::rank($group, $words, TextNormalizer::normalize($term), []), [0, 1], true));
    }

    /**
     * الأصناف الفرعية للمجموعة المفعّلة (ألوان المقاطع، والمقطع الذي لا ألوان له في «بلا لون»)،
     * مطابقة لكل كلمات البحث في الاسم او الرقم او الباركود.
     *
     * @return array<int, string>
     */
    public static function members(int $groupId, string $term = '', int $limit = 100): array
    {
        $products = self::memberQuery([$groupId])->catalogOrder()->get(['id', 'sku', 'barcode']);
        $labels = ProductSearch::labels($products->modelKeys());
        $words = TextNormalizer::words($term);

        if ($words !== []) {
            $barcodes = $products->mapWithKeys(fn (Product $product): array => [(int) $product->id => TextNormalizer::normalize($product->barcode)]);
            $labels = array_filter($labels, function (string $label, int $id) use ($words, $barcodes): bool {
                $text = TextNormalizer::normalize($label).' '.($barcodes[$id] ?? '');

                return collect($words)->every(fn (string $word): bool => str_contains($text, $word));
            }, ARRAY_FILTER_USE_BOTH);
        }

        return array_slice($labels, 0, $limit, true);
    }

    /**
     * @param  array<int, int|string>  $ids
     * @return array<int, string>
     */
    public static function labels(array $ids): array
    {
        return CategoryFinish::query()
            ->with(['category.translations', 'finish'])
            ->whereIn('id', array_filter(array_map('intval', $ids)))
            ->get()
            ->mapWithKeys(fn (CategoryFinish $group) => [(int) $group->id => $group->label()])
            ->all();
    }

    /**
     * @param  array<int, int>|null  $categoryIds
     * @return Collection<int, CategoryFinish> مفهرسة بالمعرّف، الاقرب اولاً
     */
    private static function matches(string $term, ?array $categoryIds = null, bool $pickable = false): Collection
    {
        $words = TextNormalizer::words($term);

        if ($words === [] && $categoryIds === null) {
            return new Collection;
        }

        $groups = self::groups($categoryIds, $pickable);
        $paths = self::paths($groups->map(fn (CategoryFinish $group): int => (int) $group->category?->parent_id)->filter()->unique()->values()->all());
        $phrase = TextNormalizer::normalize($term);

        return $groups
            ->map(fn (CategoryFinish $group): array => ['group' => $group, 'rank' => self::rank($group, $words, $phrase, $paths)])
            ->filter(fn (array $match): bool => $match['rank'] !== null)
            ->sortBy(fn (array $match): array => [
                $match['rank'],
                // عند البحث باللون تتوالى تصنيفات اللون الواحد.
                $match['rank'] <= 1 ? TextNormalizer::normalize($match['group']->finish?->name) : '',
                $match['group']->label(),
            ])
            ->mapWithKeys(fn (array $match): array => [(int) $match['group']->id => $match['group']]);
    }

    /**
     * قرب المجموعة من البحث: 0 اللون نفسه او رقمه او رقم التصنيف، 1 كلمات في اسم اللون، 2 في «التصنيف — اللون»،
     * 3 مع التصنيف الأعلى (ألمنيوم)، و null لا تطابق. بلا كلمات: كلها 2.
     *
     * @param  list<string>  $words
     * @param  array<int, string>  $paths
     */
    private static function rank(CategoryFinish $group, array $words, string $phrase, array $paths): ?int
    {
        $name = TextNormalizer::normalize($group->finish?->name);
        $codes = array_values(array_filter([TextNormalizer::normalize($group->finish?->code), TextNormalizer::normalize($group->legacy_code)], 'strlen'));
        // «20/30» يُكتب ايضاً 2030.
        $colour = $name.' '.TextNormalizer::compact($group->finish?->name);
        // رقم التصنيف في الشجرة (00451010) يجد ألوانه، ورقم ما فوقه يجد ألوان كل ما تحته.
        $categoryCode = TextNormalizer::normalize($group->category?->code);
        $category = trim(TextNormalizer::normalize($group->category?->name).' '.$categoryCode);
        $has = fn (string $text): bool => collect($words)->every(fn (string $word): bool => in_array($word, $codes, true) || self::contains($text, $word));

        return match (true) {
            $words === [] => 2,
            $phrase === $name || in_array($phrase, $codes, true) || ($categoryCode !== '' && $phrase === $categoryCode) => 0,
            // رقم اللون في التصنيف (00448-1)، بالشرطة او بدونها.
            $group->number !== null && str_replace(' ', '', $phrase) === TextNormalizer::compact($group->code()) => 0,
            $has($colour) => 1,
            $has($category.' '.$colour) => 2,
            $has(($paths[(int) $group->category?->parent_id] ?? '').' '.$category.' '.$colour) => 3,
            default => null,
        };
    }

    /**
     * الكلمة جزء من النص، والرقم من اول الرقم فقط: 90 يجد 9005 ولا يجد 1090.
     */
    private static function contains(string $text, string $word): bool
    {
        if (preg_match('/^\d+$/', $word) === 1) {
            return preg_match('/(?<!\d)'.$word.'/u', $text) === 1;
        }

        $bare = TextNormalizer::withoutArticle($word);

        return str_contains($text, $word) || ($bare !== null && str_contains($text, $bare));
    }

    /**
     * @param  array<int, int>|null  $categoryIds
     * @return Collection<int, CategoryFinish>
     */
    private static function groups(?array $categoryIds, bool $pickable): Collection
    {
        return CategoryFinish::query()
            ->with(['category.translations', 'finish'])
            ->where('is_active', true)
            ->when($categoryIds !== null, fn (Builder $query) => $query->whereIn('category_id', $categoryIds))
            ->whereHas('category', fn (Builder $query) => $query
                ->where('pricing_type', 'weight')
                ->when($pickable, fn (Builder $query) => $query->where('status', CategoryStatus::ACTIVE)))
            ->whereHas('finish', fn (Builder $query) => $query->where('is_active', true))
            ->get();
    }

    /**
     * أسماء كل تصنيف وما فوقه وأرقامها، للبحث بالتصنيف الأعلى او برقمه.
     *
     * @param  list<int>  $categoryIds
     * @return array<int, string>
     */
    private static function paths(array $categoryIds): array
    {
        $parents = [];
        $names = [];
        $frontier = $categoryIds;

        for ($depth = 0; $depth < self::MAX_DEPTH && $frontier !== []; $depth++) {
            foreach (Category::query()->with('translations')->whereKey($frontier)->get() as $category) {
                $parents[(int) $category->id] = (int) $category->parent_id;
                $names[(int) $category->id] = trim(TextNormalizer::normalize($category->name).' '.TextNormalizer::normalize($category->code));
            }

            $frontier = array_values(array_diff(array_unique(array_filter($parents)), array_keys($parents), $frontier));
        }

        $paths = [];

        foreach ($categoryIds as $id) {
            $path = [];

            for ($at = $id; isset($names[$at]) && count($path) < self::MAX_DEPTH; $at = $parents[$at]) {
                array_unshift($path, $names[$at]);
            }

            $paths[$id] = implode(' ', $path);
        }

        return $paths;
    }

    /**
     * @param  array<int, int>  $groupIds
     * @return array<int, int> المجموعة => عدد أصنافها الفرعية المفعّلة
     */
    private static function itemCounts(array $groupIds): array
    {
        if ($groupIds === []) {
            return [];
        }

        return self::memberQuery($groupIds)
            ->toBase()
            ->selectRaw('category_finish_id, COUNT(*) as items')
            ->groupBy('category_finish_id')
            ->pluck('items', 'category_finish_id')
            ->map(fn ($count): int => (int) $count)
            ->all();
    }

    /**
     * أصناف المجموعة: ألوان المقاطع، والمقطع الذي لا ألوان له (ColourlessGroup). شجرة الاصناف
     * تعرض المعطّل منها ايضاً ($activeOnly = false).
     *
     * @param  array<int, int>  $groupIds
     */
    public static function memberQuery(array $groupIds, bool $activeOnly = true): Builder
    {
        $table = (new Product)->getTable();

        return Product::query()
            ->whereIn('category_finish_id', $groupIds)
            ->when($activeOnly, fn (Builder $query) => $query->where('is_active', 1))
            ->where(fn (Builder $query) => $query
                ->whereNotNull('parent_id')
                ->orWhereNotExists(fn ($child) => $child->selectRaw('1')->from($table.' as child')->whereColumn('child.parent_id', $table.'.id')->whereNull('child.deleted_at')));
    }
}
