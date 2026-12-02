<?php

namespace Modules\Accounting\Support;

use Modules\Accounting\Entities\Warehouse;
use Modules\Accounting\Entities\WarehouseLocation;
use Modules\Accounting\Services\StockLedgerService;
use Modules\Accounting\Services\StockLevelService;
use Modules\Accounting\Services\WarehouseLayoutService;
use Modules\Items\Entities\Product;

/**
 * سطور مستندات المخزن في لوحة Vue: تجميع السطر تحت صنفه الرئيسي (ItemLineGroups)،
 * وسطر الصنف المضاف (البحث عنه في ItemSearch::picker)، وما يعرضه الجدول عن المخزن المختار
 * (المواقع، الارصدة، اماكن الصنف، الموقع الاساسي). مصدر واحد لصفحات المستندات الاربعة.
 */
final class InventoryLines
{
    /**
     * سطور سند الاستلام/التسليم: اسم الصنف الرئيسي في $labelKey ورقم سطر الطلبية في $parentKey.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    public static function byLabel(array $lines, string $labelKey, string $parentKey): array
    {
        return self::tag($lines, ItemLineGroups::byLabel($lines, $labelKey, $parentKey));
    }

    /**
     * سطور اصناف مسطّحة (تحويل، تسوية، جرد): لون المقطع تحت مجموعة سعره (التصنيف × اللون)،
     * ومعه سطر كيلو المجموعة (group_row = true) ان وُجد. group_piece = true للون يتحرك بالعدد بلا
     * كلفة (StockLedgerService::groupPieces)، فلا تُكتب له كلفة وحدة.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    public static function byPriceGroup(array $lines): array
    {
        $pieces = app(StockLedgerService::class)->groupPieces(array_column($lines, 'product_id'));

        return array_map(
            fn (array $line) => [...$line, 'group_piece' => isset($pieces[(int) ($line['product_id'] ?? 0)])],
            self::tag($lines, ItemLineGroups::byPriceGroup($lines), true),
        );
    }

    /**
     * سطر صنف جديد في التحويل او التسوية، او null للخدمة او الصنف غير الموجود.
     *
     * @return array<string, mixed>|null
     */
    public static function productLine(int $productId): ?array
    {
        $product = Product::query()->with('translations')->find($productId);

        if (! $product || $product->isService()) {
            return null;
        }

        return self::byPriceGroup([[
            'product_id' => $product->id,
            'barcode' => $product->barcode,
            'description' => $product->name,
        ]])[0];
    }

    /**
     * ما يحتاجه جدول السطور عن المخزن المختار: خيارات المواقع، رصيد كل صنف، اماكنه
     * ورصيد كل مكان، وموقعه الاساسي، ورصيد كيلو مجموعات السعر المطلوبة.
     *
     * @param  array<int, int|string>  $productIds
     * @param  array<int, int|string>  $groupIds
     * @return array{locations: list<array{value: int|string, label: string}>, levels: object, placements: object, primary: object, group_levels: object}
     */
    public static function warehouseContext(?int $warehouseId, array $productIds, array $groupIds = []): array
    {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));

        if (! $warehouseId || ! Warehouse::query()->whereKey($warehouseId)->exists()) {
            return ['locations' => [], 'levels' => [], 'placements' => [], 'primary' => [], 'group_levels' => []];
        }

        $stock = app(StockLevelService::class);

        return [
            'locations' => SelectOptions::from(WarehouseLocation::options($warehouseId)),
            'levels' => (object) $stock->levels($productIds, $warehouseId),
            'placements' => (object) $stock->locations($productIds, $warehouseId),
            'primary' => (object) app(WarehouseLayoutService::class)->primaryLocationIds($productIds, $warehouseId),
            // رصيد كيلو كل مجموعة سعر في المخزن وعدد قطع ألوانها (StockLevelService::groupLevels)؛
            // القيمة لمن يرى قيمة المخزون فقط.
            'group_levels' => (object) self::withoutValueUnlessAllowed($stock->groupLevels($groupIds, $warehouseId)),
        ];
    }

    /**
     * يخفي قيمة المخزون (value = null) عمّن لا يملك «Stock Value View».
     *
     * @param  array<int, array<string, mixed>>  $levels
     * @return array<int, array<string, mixed>>
     */
    private static function withoutValueUnlessAllowed(array $levels): array
    {
        if (auth()->user()?->can('Stock Value View')) {
            return $levels;
        }

        return array_map(fn (array $level) => ['value' => null] + $level, $levels);
    }

    /**
     * مجموعات السعر في سطور مستند (بعد byPriceGroup): سطور الكيلو وألوانها، لرصيد group_levels.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<int>
     */
    public static function groupIds(array $lines): array
    {
        $ids = [];

        foreach ($lines as $line) {
            if (filled($line['category_finish_id'] ?? null)) {
                $ids[] = (int) $line['category_finish_id'];
            }

            if (str_starts_with((string) ($line['group_key'] ?? ''), 'group-')) {
                $ids[] = (int) substr((string) $line['group_key'], 6);
            }
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<int, array{key: string, main: bool, label: ?string, lines: array<int, array<string, mixed>>}>  $groups
     * @return list<array<string, mixed>>
     */
    private static function tag(array $lines, array $groups, bool $groupRows = false): array
    {
        foreach ($groups as $group) {
            foreach ($group['lines'] as $index => $line) {
                $lines[$index]['group_key'] = $group['main'] ? $group['key'] : null;
                $lines[$index]['group_label'] = $group['main'] ? $group['label'] : null;

                if ($groupRows) {
                    $lines[$index]['group_row'] = (bool) ($line['group_row'] ?? false);
                }
            }
        }

        return array_values($lines);
    }
}
