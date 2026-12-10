<?php

namespace Modules\Accounting\tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Modules\Accounting\Entities\AccountingPeriod;
use Modules\Accounting\Entities\FiscalYear;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Entities\ProductionOrder;
use Modules\Accounting\Entities\StockAdjustment;
use Modules\Accounting\Entities\StockCostLayer;
use Modules\Accounting\Entities\StockMovement;
use Modules\Accounting\Entities\Warehouse;
use Modules\Accounting\Enums\AccountingPeriodStatus;
use Modules\Accounting\Enums\ProductionOrderStatus;
use Modules\Accounting\Enums\StockMovementType;
use Modules\Accounting\Services\StockAdjustmentService;
use Modules\Accounting\Services\StockTransferService;
use Modules\Accounting\Support\InventoryPermissions;
use Modules\Accounting\tests\Feature\Concerns\PriceGroupLedgerFixtures;
use Modules\Core\Entities\Currency;
use Modules\Core\Entities\User;
use Modules\Items\Entities\Product;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * ضوابط المخزون (IAS 2): تاريخ واحد لعكس المخزون والقيد عند الالغاء، الجرد برصيد تاريخه، الكلفة
 * المكتوبة على الزيادة بصلاحية، وامر مطابقة المخزون مع الاستاذ العام.
 */
class InventoryControlsTest extends TestCase
{
    use PriceGroupLedgerFixtures;
    use RefreshDatabase;

    private Warehouse $warehouse;

    private Product $product;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::findOrCreate(InventoryPermissions::ADJUSTMENT_COST_PERMISSION, 'web');
        $this->user = User::factory()->create();
        $this->actingAs($this->user);
        $this->setUpLedger();
        $this->warehouse = $this->makeWarehouse('المخزن الرئيسي', 'WH1');
        $this->product = $this->makeProduct();
    }

    // ------------------------------------------------------------ I3: one date per cancellation

    public function test_a_stock_adjustment_cancel_reverses_stock_and_journal_on_one_date(): void
    {
        $date = $this->openLastMonth();
        $this->user->givePermissionTo(InventoryPermissions::ADJUSTMENT_COST_PERMISSION);
        $adjustment = $this->adjust(5, 10, $date);

        app(StockAdjustmentService::class)->cancel($adjustment);

        $this->assertReversedOn($date, $adjustment->journal_entry_id);
    }

    public function test_a_stock_transfer_cancel_reverses_stock_and_journal_on_one_date(): void
    {
        $date = $this->openLastMonth();
        $this->user->givePermissionTo(InventoryPermissions::ADJUSTMENT_COST_PERMISSION);
        $this->adjust(5, 10, $date);
        $second = $this->makeWarehouse('المخزن الثاني', 'WH2');
        $service = app(StockTransferService::class);
        $transfer = $service->post($service->create([
            'from_warehouse_id' => $this->warehouse->id,
            'to_warehouse_id' => $second->id,
            'transfer_date' => $date,
            'items' => [['product_id' => $this->product->id, 'quantity' => 2]],
        ]));

        $service->cancel($transfer);

        $this->assertReversedOn($date, $transfer->journal_entry_id);
    }

    // ------------------------------------------------------------ I3: count as at its date

    public function test_a_count_takes_the_system_quantity_as_at_the_count_date(): void
    {
        $this->user->givePermissionTo(InventoryPermissions::ADJUSTMENT_COST_PERMISSION);
        $countDate = now()->startOfMonth()->toDateString();
        $this->adjust(10, 10, $countDate);
        // دخول بعد تاريخ الجرد رُحِّل قبله: لا يدخل في رصيد النظام يوم الجرد.
        $this->adjust(4, 10, now()->startOfMonth()->addDays(2)->toDateString());

        $service = app(StockAdjustmentService::class);
        $count = $service->post($service->create([
            'type' => 'count',
            'warehouse_id' => $this->warehouse->id,
            'adjustment_date' => $countDate,
            'items' => [['product_id' => $this->product->id, 'counted_quantity' => 9]],
        ]));

        $line = $count->items->first();
        $this->assertSame(10.0, (float) $line->system_quantity);
        $this->assertSame(-1.0, (float) $line->quantity);
        $this->assertSame(13.0, $this->onHand());
    }

    // ------------------------------------------------------------ I6: typed cost needs a permission

    public function test_a_typed_cost_on_an_adjustment_in_needs_the_permission_and_defaults_to_the_last_cost(): void
    {
        $this->user->givePermissionTo(InventoryPermissions::ADJUSTMENT_COST_PERMISSION);
        $this->adjust(5, 10);
        $this->adjust(5, 14); // المتوسط 12، وآخر كلفة 14
        $this->user->revokePermissionTo(InventoryPermissions::ADJUSTMENT_COST_PERMISSION);
        app()['cache']->forget(config('permission.cache.key'));

        $withoutPermission = $this->adjust(1, 50);
        $this->assertSame(14.0, (float) $withoutPermission->items->first()->unit_cost);

        $countSurplus = $this->stockCount(12, 50);
        $this->assertSame(14.0, (float) $countSurplus->items->first()->unit_cost);

        $this->user->givePermissionTo(InventoryPermissions::ADJUSTMENT_COST_PERMISSION);
        $withPermission = $this->adjust(1, 50);
        $this->assertSame(50.0, (float) $withPermission->items->first()->unit_cost);
    }

    // ------------------------------------------------------------ I5: inventory ↔ GL reconciliation

    public function test_inventory_reconcile_passes_when_layers_balances_and_ledger_agree(): void
    {
        $this->user->givePermissionTo(InventoryPermissions::ADJUSTMENT_COST_PERMISSION);
        $this->adjust(5, 10);
        $this->adjust(-2);

        $this->artisan('inventory:reconcile')->assertExitCode(0);
    }

    public function test_inventory_reconcile_fails_on_a_value_or_quantity_mismatch(): void
    {
        $this->user->givePermissionTo(InventoryPermissions::ADJUSTMENT_COST_PERMISSION);
        $this->adjust(5, 10);
        $layer = StockCostLayer::query()->where('product_id', $this->product->id)->firstOrFail();

        DB::table($layer->getTable())->where('id', $layer->id)->update(['remaining_value' => 40]);
        $this->artisan('inventory:reconcile')->expectsOutputToContain('WH1')->assertExitCode(1);

        DB::table($layer->getTable())->where('id', $layer->id)->update(['remaining_value' => 50, 'remaining_quantity' => 4]);
        $this->artisan('inventory:reconcile')->assertExitCode(1);
    }

    // ------------------------------------------------------------ I8: reopen has its own permission

    public function test_reopening_a_production_order_needs_its_own_permission(): void
    {
        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class]);
        Permission::findOrCreate('Production Order Complete', 'web');
        Permission::findOrCreate('Production Order Reopen', 'web');
        $this->user->givePermissionTo('Production Order Complete');
        $order = ProductionOrder::query()->create([
            'reference_no' => 'PRD-'.Str::random(5),
            'currency_id' => Currency::query()->value('id'),
            'warehouse_id' => $this->warehouse->id,
            'order_date' => now()->toDateString(),
            'status' => ProductionOrderStatus::IN_PROGRESS->value(),
        ]);

        $this->post(route('accounting.production-orders.reopen', $order))->assertForbidden();
    }

    // ---------------------------------------------------------------- helpers

    private function assertReversedOn(string $date, ?int $journalEntryId): void
    {
        $reversals = StockMovement::query()->where('type', StockMovementType::REVERSAL->value)->get();
        $this->assertNotEmpty($reversals);
        $this->assertTrue($reversals->every(fn (StockMovement $movement) => $movement->movement_date->toDateString() === $date));

        if ($journalEntryId) {
            $entry = JournalEntry::query()->where('reversal_of_entry_id', $journalEntryId)->sole();
            $this->assertSame($date, $entry->entry_date->toDateString());
        }
    }

    private function adjust(float $quantity, ?float $unitCost = null, ?string $date = null): StockAdjustment
    {
        $service = app(StockAdjustmentService::class);

        return $service->post($service->create([
            'type' => 'adjustment',
            'warehouse_id' => $this->warehouse->id,
            'adjustment_date' => $date ?? now()->toDateString(),
            'items' => [['product_id' => $this->product->id, 'quantity' => $quantity, 'unit_cost' => $unitCost]],
        ]));
    }

    private function stockCount(float $counted, ?float $unitCost = null): StockAdjustment
    {
        $service = app(StockAdjustmentService::class);

        return $service->post($service->create([
            'type' => 'count',
            'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $this->product->id, 'counted_quantity' => $counted, 'unit_cost' => $unitCost]],
        ]));
    }

    private function onHand(): float
    {
        return $this->pieces($this->product, $this->warehouse);
    }

    private function openLastMonth(): string
    {
        $period = AccountingPeriod::create([
            'fiscal_year_id' => FiscalYear::query()->value('id'),
            'name' => 'last month',
            'starts_at' => now()->subMonthNoOverflow()->startOfMonth()->toDateString(),
            'ends_at' => now()->subMonthNoOverflow()->endOfMonth()->toDateString(),
            'status' => AccountingPeriodStatus::OPEN->value(),
        ]);
        FiscalYear::query()->update(['starts_at' => $period->starts_at]);

        return $period->starts_at->toDateString();
    }

    private function makeProduct(): Product
    {
        $product = new Product(['slug' => 'ctl-'.Str::lower(Str::random(8)), 'sku' => 'SKU-'.Str::random(6), 'barcode' => 'C-'.Str::random(5), 'base_price' => 10, 'pricing_type' => 'simple']);
        $product->save();
        $product->translateOrNew('ar')->name = 'زاوية';
        $product->save();

        return $product;
    }
}
