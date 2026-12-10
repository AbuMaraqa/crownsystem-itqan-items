<?php

namespace Modules\Accounting\tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Modules\Accounting\database\seeders\AccountMappingSeeder;
use Modules\Accounting\database\seeders\DefaultChartOfAccountsSeeder;
use Modules\Accounting\Entities\Account;
use Modules\Accounting\Entities\AccountingPeriod;
use Modules\Accounting\Entities\FiscalYear;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Entities\ProductionOrder;
use Modules\Accounting\Entities\SalesOrder;
use Modules\Accounting\Entities\StockMovement;
use Modules\Accounting\Entities\Warehouse;
use Modules\Accounting\Enums\AccountingPeriodStatus;
use Modules\Accounting\Enums\ProductionOrderStatus;
use Modules\Accounting\Enums\SalesOrderStatus;
use Modules\Accounting\Enums\StockMovementType;
use Modules\Accounting\Services\InventoryAccounts;
use Modules\Accounting\Services\StockLedgerService;
use Modules\Accounting\tests\Unit\ConsolidatedTestFactory;
use Modules\Core\Entities\User;
use Modules\Items\Entities\Category;
use Modules\Items\Entities\CategoryFinish;
use Modules\Items\Entities\Finish;
use Modules\Items\Entities\Product;
use Modules\Items\Enums\ItemType;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * شاشات قسم الإنتاج في لوحة Vue: القائمة، الاضافة من طلبية بيع، التعديل مع معاينة التكلفة،
 * ومراحل الأمر (بدء، ترحيل يحرّك المخزون، اعادة فتح تعكسه، الغاء، حذف) وكلٌّ بصلاحيته.
 */
class ProductionOrderPagesTest extends TestCase
{
    use RefreshDatabase;

    private const PERMISSIONS = ['View List', 'View', 'Create', 'Update', 'Delete', 'Start', 'Complete', 'Reopen', 'Cancel'];

    private Warehouse $warehouse;

    private Product $finished;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class]);

        foreach (self::PERMISSIONS as $action) {
            Permission::findOrCreate('Production Order '.$action, 'web');
        }

        Permission::findOrCreate('Sales Order Update', 'web');

        // الترحيل يسجّل قيداً: سنة وفترة مفتوحتان وشجرة الحسابات.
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

        $this->warehouse = Warehouse::create(['code' => 'WH1', 'is_active' => true]);
        $this->warehouse->translateOrNew('ar')->name = 'المخزن الرئيسي';
        $this->warehouse->save();

        $this->finished = ConsolidatedTestFactory::product();
    }

    private function stock(Product $product, float $quantity, float $unitCost, float $weight = 0): void
    {
        app(StockLedgerService::class)->receive([
            'product_id' => $product->id,
            'warehouse_id' => $this->warehouse->id,
            'quantity' => $quantity,
            'weight' => $weight,
            'unit_cost' => $unitCost,
            'type' => StockMovementType::OPENING,
            'date' => now()->toDateString(),
        ]);
    }

    private function onHand(Product $product): float
    {
        return app(StockLedgerService::class)->onHand($product->id, $this->warehouse->id);
    }

    private function signIn(?array $actions = null): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo(array_map(fn (string $action): string => 'Production Order '.$action, $actions ?? self::PERMISSIONS));
        $this->actingAs($user);

        return $user;
    }

    /**
     * الاجراء نجح، والا يظهر سبب رفضه في رسالة الفشل.
     */
    private function assertActionDone(TestResponse $response): void
    {
        $this->assertNull(session('error'), (string) session('error'));
        $response->assertSessionHas('success');
    }

    /**
     * طلبية بيع مؤكدة ببند واحد: 4 ابواب × 125.
     */
    private function salesOrder(): SalesOrder
    {
        $salesOrder = SalesOrder::create([
            'reference_no' => 'SO-'.Str::random(8),
            'client_id' => User::factory()->create(['name' => 'زبون الإنتاج'])->id,
            'order_date' => now()->toDateString(),
            'currency_id' => ConsolidatedTestFactory::currency()->id,
            'exchange_rate' => 1,
            'status' => SalesOrderStatus::CONFIRMED->value(),
            'total_amount' => 500,
        ]);
        $salesOrder->items()->create(['product_id' => ConsolidatedTestFactory::product()->id, 'description' => 'باب', 'quantity' => 4, 'unit_price' => 125, 'line_total' => 500]);

        return $salesOrder;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(SalesOrder $salesOrder, array $overrides = []): array
    {
        $line = $salesOrder->items()->first();

        return array_replace([
            'sales_order_id' => $salesOrder->id,
            'order_date' => now()->toDateString(),
            'currency_id' => $salesOrder->currency_id,
            'warehouse_id' => $this->warehouse->id,
            'produced_quantity' => 4,
            'materials' => [['sales_order_item_id' => $line->id, 'product_id' => $line->product_id, 'description' => 'باب', 'pricing_type' => 'simple', 'quantity' => 4, 'weight' => 0, 'unit_cost' => 8]],
            'labor' => [['worker_name' => 'عامل', 'description' => 'تجميع', 'rate_basis' => 'hour', 'quantity' => 10, 'rate' => 15]],
            'services' => [],
            'outputs' => [['product_id' => $this->finished->id, 'quantity' => 4]],
        ], $overrides);
    }

    public function test_production_pages_render_save_and_move_through_stages(): void
    {
        $this->signIn();
        $salesOrder = $this->salesOrder();

        $this->get(route('accounting.production-orders.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Accounting/ProductionOrder/Index')->has('table.data', 0));

        // "إنشاء أمر إنتاج" من طلبية البيع: الطلبية مختارة وبنودها مقترحة.
        $this->get(route('accounting.production-orders.add', ['sales_order_id' => $salesOrder->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Accounting/ProductionOrder/Add')
                ->where('order.sales_order_id', $salesOrder->id)
                ->where('context.client_label', 'زبون الإنتاج')
                ->has('order.materials', 1)
                ->where('order.materials.0.description', 'باب'));

        $this->post(route('accounting.production-orders.store'), $this->payload($salesOrder))->assertRedirect();

        $order = ProductionOrder::query()->firstOrFail();

        // اصناف: 4 × 8 = 32؛ أجور: 10 × 15 = 150.
        $this->assertSame(182.0, (float) $order->total_cost);
        $this->assertSame(45.5, (float) $order->unit_cost);
        $this->assertSame(500.0, (float) $order->sales_amount);
        $this->assertSame($salesOrder->client_id, $order->client_id);

        $this->get(route('accounting.production-orders.edit', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Accounting/ProductionOrder/Edit')
                ->where('record.reference_no', $order->reference_no)
                ->where('record.can_start', true)
                ->has('order.materials', 1)
                ->has('order.labor', 1));

        // البدء يحفظ النموذج اولاً (أجر جديد مقطوع) ثم ينقل الطلبية الى "قيد التحضير".
        $this->post(route('accounting.production-orders.start', $order), $this->payload($salesOrder, [
            'labor' => [['worker_name' => 'عامل', 'description' => 'تركيب', 'rate_basis' => 'fixed', 'quantity' => 9, 'rate' => 50]],
        ]))->assertSessionHas('success');

        $order->refresh();
        $this->assertSame(ProductionOrderStatus::IN_PROGRESS, $order->status);
        $this->assertSame(82.0, (float) $order->total_cost, 'Lump-sum wage counts once: 32 + 50.');
        $this->assertSame(SalesOrderStatus::PREPARING, $salesOrder->refresh()->status);

        // الترحيل بلا رصيد يُرفض؛ ثم بالرصيد تخرج الابواب الاربعة ويدخل المنتَج بتكلفته (32 + 50).
        $material = Product::query()->findOrFail($salesOrder->items()->value('product_id'));
        $this->post(route('accounting.production-orders.complete', $order))->assertSessionHas('error');
        $this->assertSame(ProductionOrderStatus::IN_PROGRESS, $order->refresh()->status);

        $this->stock($material, 4, 8);
        $this->assertActionDone($this->post(route('accounting.production-orders.complete', $order)));
        $order->refresh();
        $this->assertSame(ProductionOrderStatus::COMPLETED, $order->status);
        $this->assertSame(0.0, $this->onHand($material));
        $this->assertSame(4.0, $this->onHand($this->finished));
        $this->assertSame(82.0, (float) StockMovement::query()->where('product_id', $this->finished->id)->where('type', StockMovementType::PRODUCTION_IN->value)->sum('total_cost'));
        $this->assertSame(20.5, (float) $order->outputs()->value('unit_cost'));

        // القيد: الأجر المقطوع (50) محمّل على المنتَج من حساب التكاليف المحمّلة.
        $this->assertNotNull($order->journal_entry_id);
        $applied = Account::query()->where('code', '5170')->value('id');
        $this->assertSame(50.0, (float) $order->journalEntry->lines()->where('account_id', $applied)->sum('credit'));

        // المرحّل للقراءة فقط: التعديل يُرفض، واعادة الفتح تعكس المخزون والقيد.
        $this->put(route('accounting.production-orders.update', $order), $this->payload($salesOrder))->assertSessionHas('error');
        $this->post(route('accounting.production-orders.reopen', $order))->assertSessionHas('success');
        $this->assertSame(ProductionOrderStatus::IN_PROGRESS, $order->refresh()->status);
        $this->assertNull($order->journal_entry_id);
        $this->assertSame(4.0, $this->onHand($material));
        $this->assertSame(0.0, $this->onHand($this->finished));

        $this->post(route('accounting.production-orders.cancel', $order))->assertSessionHas('success');
        $this->assertSame(ProductionOrderStatus::CANCELLED, $order->refresh()->status);

        // الملغى لا يُحذف (الحذف للمسودة فقط).
        $this->delete(route('accounting.production-orders.destroy', $order))->assertSessionHas('error');
        $this->assertNotNull(ProductionOrder::query()->find($order->id));
    }

    /**
     * كاتقان وكسطور طلبيات البيع والشراء: سطر مجموعة السعر يخرج كيلوه الفعلي من المجموعة بقيمته، وكل
     * لون بعدد قطعه بلا قيمة؛ والصنف بالكمية بكميته؛ والتكلفة الكلية تتوزع على الاصناف المنتجة بالكمية.
     */
    public function test_posting_issues_weight_and_quantity_items_and_shares_the_cost(): void
    {
        $this->signIn();
        [$group, $colour] = $this->priceGroup();
        $screws = ConsolidatedTestFactory::product();
        $other = ConsolidatedTestFactory::product();

        // 40 كغم على المجموعة بـ 6، و5 قطع من اللون (عدد بلا قيمة).
        app(StockLedgerService::class)->receive([
            'category_finish_id' => $group->id, 'warehouse_id' => $this->warehouse->id, 'quantity' => 40, 'weight' => 40,
            'unit_cost' => 6, 'type' => StockMovementType::OPENING, 'date' => now()->toDateString(),
        ]);
        $this->stock($colour, 5, 0, 45);
        $this->stock($screws, 10, 4);

        $this->post(route('accounting.production-orders.store'), [
            'order_date' => now()->toDateString(),
            'currency_id' => ConsolidatedTestFactory::currency()->id,
            'warehouse_id' => $this->warehouse->id,
            'produced_quantity' => 1,
            'materials' => [
                $this->groupRow($group, $colour, actual: 12.5),
                // بلا وزن فعلي: وزنه المحسوب 2 × 6 × 1.5 = 18 كغم.
                $this->groupRow($group, $colour, actual: null),
                ['row_type' => 'item', 'product_id' => $screws->id, 'quantity' => 3, 'unit_price' => 1, 'pieces' => []],
            ],
            'services' => [['description' => 'دهان', 'cost_source' => 'internal', 'pricing_basis' => 'quantity', 'quantity' => 1, 'unit_cost' => 10]],
            'outputs' => [
                ['product_id' => $this->finished->id, 'quantity' => 2],
                ['product_id' => $other->id, 'quantity' => 3],
            ],
        ])->assertRedirect();

        $order = ProductionOrder::query()->firstOrFail();
        $this->assertSame(5.0, (float) $order->produced_quantity, 'Produced quantity is the total of the produced items.');

        $this->assertActionDone($this->post(route('accounting.production-orders.complete', $order)));

        // 12.5 + 18 = 30.5 كغم × 6 = 183، والبراغي 3 × 4 = 12، والدهان 10.
        $this->assertSame(9.5, app(StockLedgerService::class)->groupOnHand($group->id));
        $this->assertSame(1.0, $this->onHand($colour));
        $this->assertSame(7.0, $this->onHand($screws));
        $this->assertSame(205.0, (float) $order->refresh()->total_cost);
        $this->assertSame([75.0, 108.0, 12.0], $order->materials->sortBy('sort_order')->map(fn ($line) => (float) $line->total_cost)->values()->all());

        $outputs = $order->outputs;
        $this->assertSame(82.0, (float) $outputs[0]->total_cost);
        $this->assertSame(123.0, (float) $outputs[1]->total_cost);
        $this->assertSame(2.0, $this->onHand($this->finished));
        $this->assertSame(3.0, $this->onHand($other));
    }

    /**
     * صنف منتج بكمية صفر: المسودة تُحفظ به، والترحيل يُرفض كله فلا تخرج المواد ولا يُسجَّل قيد
     * ولا تتغير الحالة؛ وبعد كتابة الكمية يُرحَّل الأمر عادياً.
     */
    public function test_completing_with_a_produced_item_of_zero_quantity_is_refused_and_posts_nothing(): void
    {
        $this->signIn();
        $salesOrder = $this->salesOrder();
        $other = ConsolidatedTestFactory::product();
        $outputs = [['product_id' => $this->finished->id, 'quantity' => 4], ['product_id' => $other->id, 'quantity' => 0]];

        $this->post(route('accounting.production-orders.store'), $this->payload($salesOrder, ['outputs' => $outputs]))->assertRedirect();

        $order = ProductionOrder::query()->firstOrFail();
        $this->assertCount(2, $order->outputs, 'A draft keeps its zero-quantity produced item.');
        $material = Product::query()->findOrFail($salesOrder->items()->value('product_id'));
        $this->stock($material, 4, 8);
        $movements = StockMovement::query()->count();

        $empty = $order->outputs->firstWhere('product_id', $other->id);
        $this->post(route('accounting.production-orders.complete', $order))
            ->assertSessionHas('error', __('Enter the quantity or weight of the produced item ":item" before posting.', ['item' => $empty->product?->name ?? $empty->description]));

        $order->refresh();
        $this->assertSame(ProductionOrderStatus::DRAFT, $order->status);
        $this->assertNull($order->journal_entry_id);
        $this->assertSame(0, JournalEntry::query()->where('sourceable_type', ProductionOrder::class)->where('sourceable_id', $order->id)->count());
        $this->assertSame($movements, StockMovement::query()->count(), 'No stock movement is written.');
        $this->assertSame(4.0, $this->onHand($material));
        $this->assertSame(0.0, $this->onHand($this->finished));

        // بكمية للصنف الثاني يُرحَّل الأمر: 182 = 32 + 150 تتوزع 4 : 1.
        $outputs[1]['quantity'] = 1;
        $this->assertActionDone($this->post(route('accounting.production-orders.complete', $order), $this->payload($salesOrder, ['outputs' => $outputs])));
        $order->refresh();
        $this->assertSame(ProductionOrderStatus::COMPLETED, $order->status);
        $this->assertNotNull($order->journal_entry_id);
        $this->assertSame(1.0, $this->onHand($other));
        $this->assertSame(182.0, round((float) StockMovement::query()->where('type', StockMovementType::PRODUCTION_IN->value)->sum('total_cost'), 4));
    }

    /**
     * صنف الوزن يُنتَج بوزنه وكميته صفر: صنف مخزَّن بالكغم يدخل كيلوه، ولون مقطع في مجموعة سعر
     * يدخل كيلوه على مجموعته بلا قطع؛ والتكلفة (182) تتوزع بالوزن 25 : 15 وقيد المخزون يساويها.
     */
    public function test_a_weight_output_with_a_weight_and_no_quantity_is_posted(): void
    {
        $this->signIn();
        $salesOrder = $this->salesOrder();
        $rubber = ConsolidatedTestFactory::product('weight');
        [$group, $colour] = $this->priceGroup();
        $this->assertTrue(app(StockLedgerService::class)->storesByWeight($rubber));

        $outputs = [['product_id' => $rubber->id, 'quantity' => 0, 'weight' => 25], ['product_id' => $colour->id, 'quantity' => 0, 'weight' => 15]];
        $this->post(route('accounting.production-orders.store'), $this->payload($salesOrder, ['outputs' => $outputs]))->assertRedirect();

        $order = ProductionOrder::query()->firstOrFail();
        $this->stock(Product::query()->findOrFail($salesOrder->items()->value('product_id')), 4, 8);

        $this->assertActionDone($this->post(route('accounting.production-orders.complete', $order)));
        $order->refresh();

        $this->assertSame(ProductionOrderStatus::COMPLETED, $order->status);
        $this->assertSame(25.0, $this->onHand($rubber));
        $this->assertSame(15.0, app(StockLedgerService::class)->groupOnHand($group->id));
        $this->assertSame(0.0, $this->onHand($colour), 'No pieces are received with quantity 0.');

        $received = round((float) StockMovement::query()->where('type', StockMovementType::PRODUCTION_IN->value)->sum('total_cost'), 4);
        $this->assertSame(182.0, $received);
        $this->assertSame([113.75, 68.25], $order->outputs->sortBy('sort_order')->map(fn ($line) => (float) $line->total_cost)->values()->all());

        // الدفتر: 182 دخل - 32 مواد خرجت = 150، وهو صافي حساب المخزون في القيد.
        $ledgerNet = round((float) StockMovement::query()->where('sourceable_type', $order->getMorphClass())->where('sourceable_id', $order->id)->sum('total_cost'), 4);
        $inventory = $order->journalEntry->lines()->where('account_id', app(InventoryAccounts::class)->warehouseAccountId($this->warehouse->refresh()))->get();
        $this->assertSame(150.0, $ledgerNet);
        $this->assertSame($ledgerNet, round((float) $inventory->sum('debit') - (float) $inventory->sum('credit'), 4));
        $this->assertSame(182.0, (float) $order->total_cost);
    }

    /**
     * حارس اخير: ان لم يدخل الدفترَ ما يساوي التكلفة الكلية يُرفض الترحيل كله، فلا يفترق القيد عن
     * قيمة المخزون بصمت.
     */
    public function test_completion_is_refused_when_the_received_value_differs_from_the_total_cost(): void
    {
        $this->signIn();
        $salesOrder = $this->salesOrder();
        $this->post(route('accounting.production-orders.store'), $this->payload($salesOrder))->assertRedirect();
        $order = ProductionOrder::query()->firstOrFail();
        $material = Product::query()->findOrFail($salesOrder->items()->value('product_id'));
        $this->stock($material, 4, 8);
        $movements = StockMovement::query()->count();

        // دفتر يُدخل الصنف المنتج بنصف قيمته.
        $this->app->instance(StockLedgerService::class, new class extends StockLedgerService
        {
            public function receive(array $data): StockMovement
            {
                if ($data['type'] === StockMovementType::PRODUCTION_IN && isset($data['total_cost'])) {
                    $data['total_cost'] = round((float) $data['total_cost'] / 2, 4);
                }

                return parent::receive($data);
            }
        });

        $this->post(route('accounting.production-orders.complete', $order))
            ->assertSessionHas('error', __('The stock value of the produced items does not match the production cost; nothing was posted.'));

        $order->refresh();
        $this->assertSame(ProductionOrderStatus::DRAFT, $order->status);
        $this->assertNull($order->journal_entry_id);
        $this->assertSame($movements, StockMovement::query()->count());
        $this->assertSame(4.0, $this->onHand($material));
    }

    /**
     * سطر مجموعة السعر يُحفظ بألوانه كما في الطلبيات، ويعود الى الجدول كما أُدخل.
     */
    public function test_a_price_group_line_is_saved_with_its_colours_and_comes_back_to_the_grid(): void
    {
        $this->signIn();
        [$group, $colour] = $this->priceGroup();

        $this->post(route('accounting.production-orders.store'), [
            'order_date' => now()->toDateString(),
            'currency_id' => ConsolidatedTestFactory::currency()->id,
            'warehouse_id' => $this->warehouse->id,
            'produced_quantity' => 1,
            'materials' => [$this->groupRow($group, $colour, actual: 20, cost: 5)],
            'outputs' => [['product_id' => $this->finished->id, 'quantity' => 1]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $order = ProductionOrder::query()->firstOrFail();
        $line = $order->materials()->sole();
        $this->assertNull($line->product_id);
        $this->assertSame($group->id, (int) $line->category_finish_id);
        $this->assertSame(20.0, (float) $line->weight);
        $this->assertSame(100.0, (float) $line->total_cost);
        $this->assertSame(18.0, (float) $line->pieces()->sole()->total_weight);

        $this->get(route('accounting.production-orders.edit', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.materials.0.category_finish_id', $group->id)
                ->where('order.materials.0.pricing_type', 'weight')
                ->where('order.materials.0.unit_price', '5.0000')
                ->where('order.materials.0.pieces.0.product_id', $colour->id)
                ->etc());
    }

    /**
     * مجموعة سعر (تصنيف × لون) ولون مقطع فيها بطول 6 م و 1.5 كغم/م.
     *
     * @return array{0: CategoryFinish, 1: Product}
     */
    private function priceGroup(): array
    {
        $category = Category::create(['slug' => 'alu-'.Str::lower(Str::random(6)), 'status' => 1, 'pricing_type' => 'weight']);
        $category->translateOrNew('ar')->name = 'المنيوم';
        $category->save();
        $group = CategoryFinish::create(['category_id' => $category->id, 'finish_id' => Finish::create(['name' => 'فضي', 'is_active' => true])->id, 'is_active' => true]);
        $colour = ConsolidatedTestFactory::product('weight', 6);
        $colour->forceFill(['category_finish_id' => $group->id, 'finish_id' => $group->finish_id])->save();

        return [$group, $colour];
    }

    /**
     * سطر جدول الاصناف لمجموعة سعر بقطعتين من اللون (18 كغم محسوب).
     *
     * @return array<string, mixed>
     */
    private function groupRow(CategoryFinish $group, Product $colour, ?float $actual, float $cost = 0): array
    {
        return [
            'row_type' => 'item',
            'product_id' => null,
            'category_finish_id' => $group->id,
            'quantity' => 1,
            'actual_weight' => $actual,
            'unit_price' => $cost,
            'pieces' => [['product_id' => $colour->id, 'piece_count' => 2, 'piece_length' => 6, 'weight_per_meter' => 1.5]],
        ];
    }


    public function test_cost_preview_matches_saving_and_the_form_endpoints_answer(): void
    {
        $this->signIn();
        $salesOrder = $this->salesOrder();
        $weight = ConsolidatedTestFactory::product('weight');
        ConsolidatedTestFactory::averageCost($weight, 8);
        $service = ConsolidatedTestFactory::product();
        $service->update(['item_type' => ItemType::SERVICE->value, 'pricing_type' => 'weight']);

        $this->postJson(route('accounting.production-orders.cost-preview'), [
            'sales_order_id' => $salesOrder->id,
            'produced_quantity' => 2,
            'materials' => [
                ['pricing_type' => 'simple', 'quantity' => 4, 'unit_cost' => 8],
                ['pricing_type' => 'weight', 'quantity' => 1, 'weight' => 12.5, 'unit_cost' => 2],
            ],
            'labor' => [['rate_basis' => 'fixed', 'quantity' => 7, 'rate' => 40]],
            'services' => [['quantity' => 3, 'unit_cost' => 5]],
        ])
            ->assertOk()
            ->assertJsonPath('lines.materials', [32, 25])
            ->assertJsonPath('lines.labor', [40])
            ->assertJsonPath('summary.total_cost', 112)
            ->assertJsonPath('summary.unit_cost', 56)
            ->assertJsonPath('summary.sales_amount', 500)
            ->assertJsonPath('summary.margin', 388)
            ->assertJsonPath('materials_weight', 12.5);

        $this->getJson(route('accounting.production-orders.sales-order', ['sales_order_id' => $salesOrder->id]))
            ->assertOk()
            ->assertJsonPath('client_label', 'زبون الإنتاج')
            ->assertJsonCount(1, 'materials');

        $this->getJson(route('accounting.production-orders.material', ['product_id' => $weight->id]))
            ->assertOk()
            ->assertJsonPath('pricing_type', 'weight')
            ->assertJsonPath('unit_cost', '8.0000');

        // خدمة موزونة تقترح كمية بوزن الاصناف الموزونة في الأمر.
        $this->postJson(route('accounting.production-orders.service'), [
            'product_id' => $service->id,
            'materials' => [['pricing_type' => 'weight', 'weight' => 12.5]],
        ])->assertOk()->assertJsonPath('pricing_basis', 'weight')->assertJsonPath('quantity', '12.5000');

        $this->getJson(route('accounting.production-orders.sales-orders', ['q' => $salesOrder->reference_no]))
            ->assertOk()
            ->assertJsonPath('0.value', $salesOrder->id);

        $this->postJson(route('accounting.production-orders.providers.store'), ['name' => 'مدهنة الشمال'])->assertOk()->assertJsonPath('label', 'مدهنة الشمال');
        $this->getJson(route('accounting.production-orders.providers', ['q' => 'مدهنة']))->assertOk()->assertJsonPath('0.label', 'مدهنة الشمال');
    }

    public function test_external_service_keeps_its_provider_and_an_internal_one_drops_it(): void
    {
        $this->signIn();
        $salesOrder = $this->salesOrder();
        $provider = User::factory()->create();

        $this->post(route('accounting.production-orders.store'), $this->payload($salesOrder, [
            'services' => [
                ['description' => 'دهان', 'cost_source' => 'external', 'service_provider_id' => $provider->id, 'pricing_basis' => 'quantity', 'quantity' => 2, 'unit_cost' => 10, 'sent_date' => now()->toDateString()],
                ['description' => 'تغليف', 'cost_source' => 'internal', 'service_provider_id' => $provider->id, 'pricing_basis' => 'quantity', 'quantity' => 1, 'unit_cost' => 5],
            ],
        ]))->assertRedirect();

        $services = ProductionOrder::query()->firstOrFail()->services;

        $this->assertSame($provider->id, $services[0]->service_provider_id);
        $this->assertNull($services[1]->service_provider_id);
        $this->assertSame(207.0, (float) ProductionOrder::query()->value('total_cost'));
    }

    public function test_a_draft_order_is_deleted_and_validation_is_shown(): void
    {
        $this->signIn();
        $salesOrder = $this->salesOrder();

        $this->post(route('accounting.production-orders.store'), $this->payload($salesOrder, ['produced_quantity' => 0]))->assertSessionHasErrors('produced_quantity');

        $this->post(route('accounting.production-orders.store'), $this->payload($salesOrder))->assertRedirect();
        $order = ProductionOrder::query()->firstOrFail();

        $this->delete(route('accounting.production-orders.destroy', $order))->assertRedirect(route('accounting.production-orders.index'));
        $this->assertSoftDeleted($order);
        $this->assertSame(0, $order->materials()->count());
    }

    public function test_every_action_needs_its_permission(): void
    {
        $salesOrder = $this->salesOrder();
        $this->signIn();
        $this->post(route('accounting.production-orders.store'), $this->payload($salesOrder));
        $order = ProductionOrder::query()->firstOrFail();

        $this->signIn(['View List']);

        $this->get(route('accounting.production-orders.index'))->assertOk();
        $this->get(route('accounting.production-orders.add'))->assertForbidden();
        $this->post(route('accounting.production-orders.store'), $this->payload($salesOrder))->assertForbidden();
        $this->get(route('accounting.production-orders.edit', $order))->assertForbidden();
        $this->post(route('accounting.production-orders.start', $order))->assertForbidden();
        $this->post(route('accounting.production-orders.complete', $order))->assertForbidden();
        $this->post(route('accounting.production-orders.cancel', $order))->assertForbidden();
        $this->delete(route('accounting.production-orders.destroy', $order))->assertForbidden();
        $this->postJson(route('accounting.production-orders.cost-preview'), [])->assertForbidden();
        $this->getJson(route('accounting.production-orders.materials'))->assertForbidden();

        // التعديل وحده يفتح نقاط النموذج.
        $this->signIn(['Update']);
        $this->getJson(route('accounting.production-orders.sales-orders'))->assertOk();
        $this->post(route('accounting.production-orders.start', $order))->assertForbidden();

        $this->signIn(['Start']);
        $this->post(route('accounting.production-orders.start', $order))->assertSessionHas('success');
        $this->assertSame(ProductionOrderStatus::IN_PROGRESS, $order->refresh()->status);
    }

    /**
     * أمر محفوظ (اصناف 32 + أجر 150 = 182) ومادته في المخزن، ونموذج معدّل (أجر مقطوع 50) يُرسل مع الاجراء.
     *
     * @return array{0: ProductionOrder, 1: array<string, mixed>}
     */
    private function savedOrderAndEditedForm(bool $withStock = true): array
    {
        $salesOrder = $this->salesOrder();
        $this->signIn();
        $this->post(route('accounting.production-orders.store'), $this->payload($salesOrder))->assertRedirect();
        $order = ProductionOrder::query()->firstOrFail();
        $this->assertSame(182.0, (float) $order->total_cost);

        if ($withStock) {
            $this->stock(Product::query()->findOrFail($salesOrder->items()->value('product_id')), 4, 8);
        }

        return [$order, $this->payload($salesOrder, [
            'labor' => [['worker_name' => 'عامل', 'description' => 'تركيب', 'rate_basis' => 'fixed', 'quantity' => 9, 'rate' => 50]],
        ])];
    }

    public function test_start_and_complete_without_the_update_permission_ignore_the_sent_form(): void
    {
        [$order, $edited] = $this->savedOrderAndEditedForm();

        $this->signIn(['Start']);
        $this->assertActionDone($this->post(route('accounting.production-orders.start', $order), $edited));
        $order->refresh();
        $this->assertSame(ProductionOrderStatus::IN_PROGRESS, $order->status);
        $this->assertSame(182.0, (float) $order->total_cost);

        $this->signIn(['Complete']);
        $this->assertActionDone($this->post(route('accounting.production-orders.complete', $order), $edited));
        $order->refresh();
        $this->assertSame(ProductionOrderStatus::COMPLETED, $order->status);
        $this->assertSame(182.0, (float) $order->total_cost, 'The form is not saved without Production Order Update.');
        $this->assertSame(['تجميع'], $order->labor()->pluck('description')->all());
    }

    public function test_complete_with_the_update_permission_saves_the_sent_form_first(): void
    {
        [$order, $edited] = $this->savedOrderAndEditedForm();

        $this->signIn(['Complete', 'Update']);
        $this->assertActionDone($this->post(route('accounting.production-orders.complete', $order), $edited));
        $order->refresh();
        $this->assertSame(ProductionOrderStatus::COMPLETED, $order->status);
        $this->assertSame(82.0, (float) $order->total_cost, 'Saved form: 32 + lump-sum 50.');
        $this->assertSame(['تركيب'], $order->labor()->pluck('description')->all());
    }

    public function test_a_refused_complete_does_not_keep_the_saved_form(): void
    {
        // بلا رصيد للمادة: الترحيل يُرفض، فيُلغى حفظ النموذج معه.
        [$order, $edited] = $this->savedOrderAndEditedForm(withStock: false);

        $this->signIn(['Complete', 'Update']);
        $this->post(route('accounting.production-orders.complete', $order), $edited)->assertSessionHas('error');
        $order->refresh();
        $this->assertSame(ProductionOrderStatus::DRAFT, $order->status);
        $this->assertSame(182.0, (float) $order->total_cost);
        $this->assertSame(['تجميع'], $order->labor()->pluck('description')->all());
    }
}
