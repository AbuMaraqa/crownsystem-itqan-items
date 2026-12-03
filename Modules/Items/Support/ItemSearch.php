<?php

namespace Modules\Items\Support;

use Illuminate\Database\Eloquent\Builder;
use Modules\Items\Entities\Product;
use Modules\Items\Enums\ItemType;
use Modules\Items\Support\Search\SearchFilters;
use Modules\Items\Support\Search\SearchQuery;

/**
 * طريقة البحث عن الأصناف في كل النظام (قرار صاحب النظام 2026-12-02):
 *
 * - اللون او رقمه او التصنيف: كل المجموعات (التصنيف × اللون) المطابقة، ثم يُبحث داخل المجموعة
 *   المختارة عن أصنافها الفرعية فقط.
 * - الصنف بالكمية: يُبحث عنه باسمه او رقمه مباشرة. صنف الوزن لا يُبحث عنه باسمه.
 * - الرقم او الباركود الكامل يفتح صنفه مباشرة، ولو كان بالوزن (القارئ)، والمقطع الملوّن بألوانه.
 * - صنف الوزن الذي لا مجموعة له ولا ألوان لا طريق اليه غير اسمه، فيبقى ظاهراً في آخر النتائج.
 *
 * الواجهات: جدول الأصناف (Accounting\Support\ItemsGrid) وحقول اختيار صنف واحد (picker).
 */
final class ItemSearch
{
    private const UNGROUPED_LIMIT = 10;

    /**
     * حقل يُختار منه صنف واحد: المجموعات (kind = group، تُفتح بطلب ثانٍ ومعه group_id) ثم الأصناف.
     * exact: مطابق للرقم او الباركود كاملاً، فاذا تعدد لا يُختار اوله وحده.
     *
     * @return list<array{value: int|string, label: string, kind?: string, group_id?: int, items?: int, exact?: bool}>
     */
    public static function picker(string $term, mixed $groupId = null, int $limit = 25): array
    {
        if (filled($groupId)) {
            return self::options(PriceGroupSearch::members((int) $groupId, $term));
        }

        $found = self::find($term, limit: $limit);
        // الصنف الرئيسي القديم لا يُختار: المخزون على أصنافه الفرعية.
        $mains = array_flip(ProductSearch::idsWithSubProducts(array_keys($found['codes'])));
        $coded = array_map(fn (array $item): array => [
            'value' => $item['id'],
            'label' => $item['label'].(filled($item['group_label']) ? ' · '.$item['group_label'] : ''),
            'exact' => true,
        ], self::expand(array_diff_key($found['codes'], $mains)));
        $groups = array_map(fn (array $group): array => [
            'value' => 'group-'.$group['id'],
            'label' => $group['label'],
            'kind' => 'group',
            'group_id' => $group['id'],
            'items' => $group['items'],
        ], $found['groups']);

        return [...$coded, ...$groups, ...self::options($found['items'])];
    }

    /**
     * @param  array<int, int>|null  $categoryIds  داخل رأس تصنيف: مجموعاته وأصنافه فقط
     * @return array{groups: list<array{id: int, label: string, code: string, items: int}>, codes: array<int, string>, items: array<int, string>}
     */
    public static function find(string $term, ?array $categoryIds = null, int $limit = 25): array
    {
        $term = trim($term);
        $codes = self::codes($term, $categoryIds);

        // من كتب رقم صنف كاملاً يقصده هو، الا اذا كان ايضاً رقم لون.
        $groups = $codes === [] || PriceGroupSearch::isColour($term)
            ? PriceGroupSearch::search($term, categoryIds: $categoryIds)
            : [];

        return [
            'groups' => $groups,
            'codes' => $codes,
            'items' => $codes === [] ? self::items($term, $categoryIds, $limit, $groups !== []) : [],
        ];
    }

    /**
     * مقطع الوزن الذي له ألوان تحل محله ألوانه مع اسم مجموعة كل لون.
     *
     * @param  array<int, string>  $options
     * @return list<array{id: int, label: string, group_label: ?string}>
     */
    public static function expand(array $options): array
    {
        if ($options === []) {
            return [];
        }

        $ids = array_keys($options);
        $colours = Product::query()
            ->whereIn('parent_id', $ids)
            ->whereNotNull('category_finish_id')
            ->where('is_active', 1)
            ->catalogOrder()
            ->get(['id', 'parent_id', 'category_finish_id']);
        $groupOf = Product::query()->whereKey($ids)->whereNotNull('category_finish_id')->pluck('category_finish_id', 'id')
            ->union($colours->pluck('category_finish_id', 'id'));
        $labels = $options + ProductSearch::labels($colours->modelKeys());
        $groups = PriceGroupSearch::labels($groupOf->unique()->all());
        $coloursOf = $colours->groupBy('parent_id');

        return collect($ids)
            ->flatMap(fn (int $id): array => isset($coloursOf[$id]) ? $coloursOf[$id]->modelKeys() : [$id])
            ->unique()
            ->map(fn (int $id): array => [
                'id' => $id,
                'label' => $labels[$id] ?? (string) $id,
                'group_label' => isset($groupOf[$id]) ? ($groups[$groupOf[$id]] ?? null) : null,
            ])
            ->values()
            ->all();
    }

    /**
     * الأصناف التي رقمها او باركودها هو النص كاملاً.
     *
     * @param  array<int, int>|null  $categoryIds
     * @return array<int, string>
     */
    private static function codes(string $term, ?array $categoryIds): array
    {
        if (preg_match('/\d/', $term) !== 1 || preg_match('/\s/', $term) === 1) {
            return [];
        }

        $codes = array_values(array_unique([$term, SearchQuery::from($term)->compact()]));
        $ids = Product::query()
            ->where('item_type', '!=', ItemType::SERVICE->value)
            ->where(fn (Builder $query) => $query->whereIn('sku', $codes)->orWhereIn('barcode', $codes))
            ->catalogOrder()
            ->limit(50)
            ->pluck('id')
            ->all();

        foreach (BarcodeResolver::resolveAll($term) as $match) {
            if (! $match->product->isService()) {
                $ids[] = (int) $match->product->id;
            }
        }

        return ProductSearch::labels($categoryIds === null ? $ids : self::inCategories($ids, $categoryIds));
    }

    /**
     * ما كان منها في هذه التصنيفات، ولون المقطع بتصنيف مجموعته.
     *
     * @param  list<int>  $ids
     * @param  array<int, int>  $categoryIds
     * @return list<int>
     */
    private static function inCategories(array $ids, array $categoryIds): array
    {
        if ($ids === []) {
            return [];
        }

        $query = Product::query()->whereKey($ids);
        (new SearchFilters(categoryIds: $categoryIds))->apply($query, $query->getModel()->getTable());
        $groups = config('items.table_prefix').'category_finishes';
        $coloured = Product::query()->whereKey($ids)
            ->whereIn('category_finish_id', fn ($query) => $query->select('id')->from($groups)->whereIn('category_id', $categoryIds))
            ->pluck('id');

        return array_values(array_intersect($ids, $query->pluck('id')->merge($coloured)->all()));
    }

    /**
     * الأصناف بالكمية، ثم أصناف الوزن التي لا مجموعة لها.
     *
     * المطابقة الجزئية تمر على الفهرس كله، فلا تُجرَّب الا اذا لم تطابق الكلمات شيئاً: اسم صنف وزن
     * لا يُعرض، ولا يُستبدل بما يشبهه من أصناف الكمية.
     *
     * @param  array<int, int>|null  $categoryIds
     * @return array<int, string>
     */
    private static function items(string $term, ?array $categoryIds, int $limit, bool $hasGroups): array
    {
        $quantity = self::ids($term, 'simple', $categoryIds, $limit);
        $weight = self::ids($term, 'weight', $categoryIds, 60);

        if ($quantity === [] && $weight === [] && ! $hasGroups) {
            $quantity = self::ids($term, 'simple', $categoryIds, $limit, wordsOnly: false);
        }

        return ProductSearch::labels([...$quantity, ...array_slice(self::ungrouped($weight), 0, self::UNGROUPED_LIMIT)]);
    }

    /**
     * @param  array<int, int>|null  $categoryIds
     * @return array<int, int>
     */
    private static function ids(string $term, string $pricingType, ?array $categoryIds, int $limit, bool $wordsOnly = true): array
    {
        if ($term === '') {
            return $categoryIds === null ? [] : CategorySearch::productIds($categoryIds, $limit, $pricingType);
        }

        return ProductSearch::find($term, $limit, new SearchFilters(pricingType: $pricingType, categoryIds: $categoryIds, itemType: ItemType::GOODS->value), $wordsOnly)->ids;
    }

    /**
     * بلا مجموعة ولا ألوان ولا أصناف فرعية قديمة: لا طريق اليها غير اسمها.
     *
     * @param  array<int, int>  $ids
     * @return array<int, int>
     */
    private static function ungrouped(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $coloured = Product::query()->whereIn('parent_id', $ids)->whereNotNull('category_finish_id')->pluck('parent_id')->all();
        $grouped = Product::query()->whereKey($ids)->whereNotNull('category_finish_id')->pluck('id')->all();

        return array_values(array_diff($ids, $coloured, $grouped, ProductSearch::idsWithSubProducts($ids)));
    }

    /**
     * @param  array<int, string>  $labels
     * @return list<array{value: int, label: string}>
     */
    private static function options(array $labels): array
    {
        return array_map(fn (int $id, string $label): array => ['value' => $id, 'label' => $label], array_keys($labels), array_values($labels));
    }
}
