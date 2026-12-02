<?php

namespace Modules\Accounting\Support;

use Modules\Accounting\Entities\StockBalance;
use Modules\Accounting\Services\StockLedgerService;
use Modules\Items\Entities\Product;

/**
 * حالة رصيد الصنف داخل سطر مستند: نفد، عند الحد الادنى 2 او 1 او دونه، عند الحد الاعلى او فوقه.
 * مصدر واحد للون صف المستند (useStockTones في Vue) ولشريط رصيد السطر (ItemsGrid::itemStock).
 *
 * الرصيد رصيد كل المخازن، كما في المتابعة. الصنف غير المراقَب، وصنف الكغم (لا تقارَن حدوده
 * بالقطع)، والصنف الطبيعي: بلا حالة.
 */
final class LineStockStatus
{
    /**
     * @return array{tone: string, label: string}|null
     */
    public static function of(Product $product, float $total): ?array
    {
        if (! StockLimits::isMonitored($product) || app(StockLedgerService::class)->storesByWeight($product)) {
            return null;
        }

        $status = StockStatus::for($product, $total);

        if ($status !== StockStatus::OK) {
            return ['tone' => StatusBadge::tone($status->color()), 'label' => $status->getLabel()];
        }

        // الرصيد يساوي الحد الاعلى: «طبيعي» في التقارير، لكنه وصل الى حده في سطر المستند.
        $max = (float) $product->max_limit;

        return $max > 0 && $total >= $max
            ? ['tone' => StatusBadge::tone(StockStatus::OVER->color()), 'label' => __('At Max Limit')]
            : null;
    }

    /**
     * حالة كل صنف له حالة، باستعلامين مهما كان عدد الاصناف.
     *
     * @param  array<int, mixed>  $productIds
     * @return array<int, array{tone: string, label: string}>
     */
    public static function forProducts(array $productIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        $products = Product::query()->whereKey($ids)->get();
        $totals = StockBalance::query()
            ->whereIn('product_id', $products->modelKeys())
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity) AS total')
            ->pluck('total', 'product_id');

        return $products
            ->mapWithKeys(fn (Product $product): array => [$product->id => self::of($product, (float) ($totals[$product->id] ?? 0))])
            ->filter()
            ->all();
    }
}
