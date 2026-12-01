<?php

namespace Modules\Accounting\tests\Feature\Concerns;

use Modules\Accounting\database\seeders\AccountMappingSeeder;
use Modules\Accounting\database\seeders\DefaultChartOfAccountsSeeder;
use Modules\Accounting\Entities\AccountingPeriod;
use Modules\Accounting\Entities\FiscalYear;
use Modules\Accounting\Entities\JournalLine;
use Modules\Accounting\Entities\StockCostLayer;
use Modules\Accounting\Entities\Warehouse;
use Modules\Accounting\Enums\AccountingPeriodStatus;
use Modules\Accounting\Services\InventoryAccounts;
use Modules\Accounting\Services\StockAdjustmentService;
use Modules\Accounting\Services\StockLedgerService;
use Modules\Accounting\Services\StockLevelService;
use Modules\Core\Entities\Currency;
use Modules\Items\Entities\CategoryFinish;
use Modules\Items\Entities\Product;

/**
 * دفتر مخزون وشجرة حسابات جاهزان لاختبار سطور كيلو مجموعة السعر في التسوية والتحويل: عملة
 * اساسية، سنة وفترة مفتوحتان، الحسابات وربطها، ومساعدات للرصيد والطبقات والقيود.
 */
trait PriceGroupLedgerFixtures
{
    protected function setUpLedger(): void
    {
        Currency::create([
            'code' => 'ILS', 'symbol' => '₪', 'symbol_position' => 'before', 'decimal_places' => 2,
            'exchange_rate' => 1, 'is_active' => true, 'is_default' => true,
        ]);
        $year = FiscalYear::create([
            'name' => 'FY', 'starts_at' => now()->startOfYear()->toDateString(), 'ends_at' => now()->endOfYear()->toDateString(),
            'status' => AccountingPeriodStatus::OPEN->value(), 'is_default' => true,
        ]);
        AccountingPeriod::create([
            'fiscal_year_id' => $year->id, 'name' => 'P', 'starts_at' => now()->startOfMonth()->toDateString(),
            'ends_at' => now()->endOfMonth()->toDateString(), 'status' => AccountingPeriodStatus::OPEN->value(),
        ]);
        $this->seed(DefaultChartOfAccountsSeeder::class);
        $this->seed(AccountMappingSeeder::class);
    }

    protected function makeWarehouse(string $name, string $code): Warehouse
    {
        $warehouse = Warehouse::create(['code' => $code, 'is_active' => true]);
        $warehouse->translateOrNew('ar')->name = $name;
        $warehouse->save();

        return $warehouse;
    }

    /**
     * رصيد افتتاحي لمجموعة: كيلو بكلفة الكيلو، وقطع ألوانها بلا قيمة.
     *
     * @param  array<int, array{0: Product, 1: float}>  $pieces
     */
    protected function openGroup(Warehouse $warehouse, CategoryFinish $group, float $kg, float $costPerKg, array $pieces = []): void
    {
        $service = app(StockAdjustmentService::class);
        $service->post($service->create([
            'type' => 'opening',
            'warehouse_id' => $warehouse->id,
            'items' => [
                ['category_finish_id' => $group->id, 'quantity' => $kg, 'unit_cost' => $costPerKg],
                ...array_map(fn (array $piece) => ['product_id' => $piece[0]->id, 'quantity' => $piece[1]], $pieces),
            ],
        ]));
    }

    protected function groupKg(CategoryFinish $group, ?Warehouse $warehouse = null): float
    {
        return app(StockLedgerService::class)->groupOnHand($group->id, $warehouse?->id);
    }

    protected function groupValue(CategoryFinish $group, ?Warehouse $warehouse = null): float
    {
        return (float) (app(StockLevelService::class)->groupLevels([$group->id], $warehouse?->id)[$group->id]['value'] ?? 0.0);
    }

    protected function pieces(Product $product, ?Warehouse $warehouse = null): float
    {
        return app(StockLedgerService::class)->onHand($product->id, $warehouse?->id);
    }

    /**
     * طبقات الكيلو الباقية في المخزن: [[الكمية، كلفة الكيلو]] من الاقدم.
     *
     * @return list<array{0: float, 1: float}>
     */
    protected function groupLayers(CategoryFinish $group, Warehouse $warehouse): array
    {
        return StockCostLayer::query()
            ->where('category_finish_id', $group->id)
            ->where('warehouse_id', $warehouse->id)
            ->where('remaining_quantity', '>', 0)
            ->orderBy('sequence')
            ->orderBy('id')
            ->get()
            ->map(fn (StockCostLayer $layer) => [(float) $layer->remaining_quantity, (float) $layer->unit_cost])
            ->all();
    }

    protected function inventoryAccount(Warehouse $warehouse): int
    {
        return app(InventoryAccounts::class)->warehouseAccountId($warehouse->refresh());
    }

    protected function mappedAccount(string $key): int
    {
        return app(InventoryAccounts::class)->mapped($key);
    }

    /**
     * رصيد حساب من القيود المرحّلة والملغاة (الالغاء يُرحّل قيداً عكسياً).
     */
    protected function accountBalance(int $accountId): float
    {
        $lines = JournalLine::query()
            ->where('account_id', $accountId)
            ->whereHas('journalEntry', fn ($query) => $query->whereIn('status', [2, 3]))
            ->get(['debit_base', 'credit_base']);

        return round((float) $lines->sum('debit_base') - (float) $lines->sum('credit_base'), 4);
    }
}
