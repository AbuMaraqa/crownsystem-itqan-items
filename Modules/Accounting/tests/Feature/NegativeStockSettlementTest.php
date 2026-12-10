<?php

namespace Modules\Accounting\tests\Feature;

use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Modules\Accounting\Entities\StockAdjustment;
use Modules\Accounting\Entities\StockBalance;
use Modules\Accounting\Entities\StockCostLayer;
use Modules\Accounting\Entities\Warehouse;
use Modules\Accounting\Services\InventoryAccounts;
use Modules\Accounting\Services\StockAdjustmentService;
use Modules\Accounting\Services\StockLedgerService;
use Modules\Accounting\tests\Feature\Concerns\PriceGroupLedgerFixtures;
use Modules\Core\Entities\User;
use Modules\Items\Entities\Product;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * الرصيد السالب (IAS 2): ما يخرج زيادة على الطبقات يُكلَّف بآخر كلفة في طبقة سالبة معلّقة، والدخول
 * التالي يسوّيها اولاً وفرق الكلفة على تكلفة البضاعة المباعة. فلا تبقى طبقات وهمية: مجموع الباقي
 * من الطبقات = الرصيد، وقيمة الطبقات = رصيد حساب مخزون المستودع.
 */
class NegativeStockSettlementTest extends TestCase
{
    use PriceGroupLedgerFixtures;
    use RefreshDatabase;

    private Warehouse $warehouse;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $permissions = [StockLedgerService::NEGATIVE_STOCK_PERMISSION, 'Stock Adjustment Cost Update'];

        foreach ($permissions as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $user = User::factory()->create();
        $user->givePermissionTo($permissions);
        $this->actingAs($user);
        $this->setUpLedger();
        $this->warehouse = $this->makeWarehouse('المخزن الرئيسي', 'WH1');
        $this->product = new Product(['slug' => 'neg-'.Str::lower(Str::random(8)), 'sku' => 'SKU-'.Str::random(6), 'barcode' => 'N-'.Str::random(5), 'base_price' => 10, 'pricing_type' => 'simple']);
        $this->product->save();
        $this->product->translateOrNew('ar')->name = 'زاوية';
        $this->product->save();
    }

    public function test_an_issue_beyond_the_layers_is_costed_at_the_last_cost_and_the_next_receipt_settles_it(): void
    {
        $this->adjust(5, 10);

        // 5 × 10 من الطبقة + 3 × 10 (آخر كلفة) في طبقة سالبة = 80.
        $out = $this->adjust(-8);
        $this->assertSame(-80.0, (float) $out->total_cost);
        $this->assertLayersMatchStockAndLedger(-3.0, -30.0);

        // الدخول التالي يسوّي النقص اولاً: 3 × (12 − 10) = 6 فرق على تكلفة البضاعة المباعة.
        $in = $this->adjust(10, 12);
        $this->assertSame(120.0, (float) $in->total_cost);
        $this->assertLayersMatchStockAndLedger(7.0, 84.0);
        $this->assertSame(6.0, $this->accountBalance($this->mappedAccount(InventoryAccounts::COGS_KEY)));
        $this->assertSame([[7.0, 12.0]], $this->openLayers());

        // الدخول الذي سوّى النقص لا يُلغى: كلفته حُمّلت على خروج سابق.
        $this->expectException(DomainException::class);
        app(StockAdjustmentService::class)->cancel($in);
    }

    public function test_a_receipt_smaller_than_the_shortfall_settles_part_of_it(): void
    {
        $this->adjust(2, 10);
        $this->adjust(-6);
        $this->assertLayersMatchStockAndLedger(-4.0, -40.0);

        // 3 بكلفة 9 تسوّي 3 من النقص: فرق 3 × (9 − 10) = −3 يخفض تكلفة البضاعة المباعة.
        $this->adjust(3, 9);
        $this->assertLayersMatchStockAndLedger(-1.0, -10.0);
        $this->assertSame(-3.0, $this->accountBalance($this->mappedAccount(InventoryAccounts::COGS_KEY)));
    }

    public function test_a_legacy_negative_balance_without_a_layer_is_settled_by_the_next_receipt(): void
    {
        // رصيد سالب من قبل الاصلاح: الخروج كُلِّف بصفر ولا طبقة له.
        StockBalance::query()->create(['product_id' => $this->product->id, 'warehouse_id' => $this->warehouse->id, 'location_id' => 0, 'quantity' => -3, 'weight' => 0]);

        $this->adjust(10, 12);

        // 3 × 12 = 36 على تكلفة البضاعة المباعة، والباقي 7 × 12 = 84.
        $this->assertLayersMatchStockAndLedger(7.0, 84.0);
        $this->assertSame(36.0, $this->accountBalance($this->mappedAccount(InventoryAccounts::COGS_KEY)));
    }

    public function test_reversing_the_issue_that_went_negative_restores_the_pending_layer(): void
    {
        $this->adjust(5, 10);
        $out = $this->adjust(-8);

        app(StockAdjustmentService::class)->cancel($out);

        $this->assertLayersMatchStockAndLedger(5.0, 50.0);
        $this->assertSame([[5.0, 10.0]], $this->openLayers());
    }

    private function assertLayersMatchStockAndLedger(float $onHand, float $value): void
    {
        $layers = StockCostLayer::query()->where('product_id', $this->product->id)->where('warehouse_id', $this->warehouse->id);

        $this->assertSame($onHand, app(StockLedgerService::class)->onHand($this->product->id, $this->warehouse->id));
        $this->assertSame($onHand, round((float) (clone $layers)->sum('remaining_quantity'), 4));
        $this->assertSame($value, round((float) (clone $layers)->sum('remaining_value'), 4));
        $this->assertSame($value, $this->accountBalance($this->inventoryAccount($this->warehouse)));
    }

    /**
     * @return list<array{0: float, 1: float}>
     */
    private function openLayers(): array
    {
        return StockCostLayer::query()
            ->where('product_id', $this->product->id)
            ->where('remaining_quantity', '!=', 0)
            ->orderBy('id')
            ->get()
            ->map(fn (StockCostLayer $layer) => [(float) $layer->remaining_quantity, (float) $layer->unit_cost])
            ->all();
    }

    private function adjust(float $quantity, ?float $unitCost = null): StockAdjustment
    {
        $service = app(StockAdjustmentService::class);

        return $service->post($service->create([
            'type' => 'adjustment',
            'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => $quantity, 'unit_cost' => $unitCost]],
        ]));
    }
}
