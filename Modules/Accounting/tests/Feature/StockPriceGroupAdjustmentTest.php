<?php

namespace Modules\Accounting\tests\Feature;

use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Modules\Accounting\Entities\AccountMapping;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Entities\StockAdjustment;
use Modules\Accounting\Entities\StockMovement;
use Modules\Accounting\Entities\Warehouse;
use Modules\Accounting\Enums\InventoryDocumentStatus;
use Modules\Accounting\Services\InventoryAccounts;
use Modules\Accounting\Services\StockAdjustmentService;
use Modules\Accounting\Services\StockLedgerService;
use Modules\Accounting\tests\Feature\Concerns\PriceGroupFixtures;
use Modules\Accounting\tests\Feature\Concerns\PriceGroupLedgerFixtures;
use Modules\Core\Entities\User;
use Modules\Items\Entities\CategoryFinish;
use Modules\Items\Entities\Product;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * سطر كيلو مجموعة السعر (التصنيف × اللون) في الرصيد الافتتاحي والتسوية والجرد: الكيلو وقيمته على
 * المجموعة بطبقات FIFO، وألوانها بالعدد بلا قيمة، والقيد = مجموع قيمة حركات الدفتر.
 *
 * W45 أبيض: 6.5 × 1.25 = 8.125 كغم للقطعة. W60 أبيض: 6.5 × 2 = 13 كغم للقطعة.
 */
class StockPriceGroupAdjustmentTest extends TestCase
{
    use PriceGroupFixtures;
    use PriceGroupLedgerFixtures;
    use RefreshDatabase;

    private const WHITE = 'الوبين — أبيض';

    private Warehouse $warehouse;

    private User $user;

    /** @var array{white: CategoryFinish, mesh: CategoryFinish, whiteW45: Product, meshW45: Product, whiteW60: Product} */
    private array $groups;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class]);
        $permissions = ['Stock Adjustment View List', 'Stock Adjustment Create', 'Stock Adjustment Update', 'Stock Adjustment Post', 'Stock Adjustment Cancel', 'Stock Adjustment Cost Update', 'Stock Value View'];

        foreach ([...$permissions, StockLedgerService::NEGATIVE_STOCK_PERMISSION] as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $this->user = User::factory()->create();
        $this->user->givePermissionTo($permissions);
        $this->actingAs($this->user);
        $this->setUpLedger();
        $this->warehouse = $this->makeWarehouse('المخزن الرئيسي', 'WH1');
        $this->groups = $this->alpineGroups();
    }

    public function test_an_opening_balance_enters_the_group_kg_at_its_cost_and_the_colours_by_count(): void
    {
        $white = $this->groups['white'];
        $service = app(StockAdjustmentService::class);
        $adjustment = $service->post($service->create([
            'type' => 'opening',
            'warehouse_id' => $this->warehouse->id,
            'items' => [
                ['category_finish_id' => $white->id, 'quantity' => 100, 'unit_cost' => 5],
                ['product_id' => $this->groups['whiteW45']->id, 'quantity' => 10],
                ['product_id' => $this->groups['whiteW60']->id, 'quantity' => 5],
            ],
        ]));

        $this->assertSame(100.0, $this->groupKg($white, $this->warehouse));
        $this->assertSame(500.0, $this->groupValue($white, $this->warehouse));
        $this->assertSame([[100.0, 5.0]], $this->groupLayers($white, $this->warehouse));
        $this->assertSame(10.0, $this->pieces($this->groups['whiteW45']));
        $this->assertSame(5.0, $this->pieces($this->groups['whiteW60']));
        $this->assertSame(0.0, app(StockLedgerService::class)->averageCost($this->groups['whiteW45']->id), 'Colours carry no value.');

        $row = $adjustment->items->firstWhere('category_finish_id', $white->id);
        $this->assertNull($row->product_id);
        $this->assertTrue($row->isPriceGroupLine());
        $this->assertSame(self::WHITE, $row->description);
        $this->assertSame([100.0, 100.0, 5.0, 500.0], [(float) $row->quantity, (float) $row->weight, (float) $row->unit_cost, (float) $row->total_cost]);
        $this->assertSame([0.0, 0.0], $adjustment->items->whereNotNull('product_id')->map(fn ($item) => (float) $item->total_cost)->values()->all());
        $this->assertSame(500.0, (float) $adjustment->total_cost);
        // وزن المستند = كيلو المجموعة؛ وزن القطع المحسوب لا يُجمع معه.
        $this->assertSame(100.0, (float) $adjustment->total_weight);

        // من حـ/ المخزون 500 الى حـ/ ارصدة افتتاحية 500، ويساوي قيمة حركات الدفتر.
        $this->assertSame(500.0, $this->accountBalance($this->inventoryAccount($this->warehouse)));
        $this->assertSame(-500.0, $this->accountBalance($this->mappedAccount(InventoryAccounts::OPENING_KEY)));
        $this->assertSame(500.0, $this->ledgerValue($adjustment));

        $service->cancel($adjustment);

        $this->assertSame(0.0, $this->groupKg($white));
        $this->assertSame(0.0, $this->groupValue($white));
        $this->assertSame(0.0, $this->pieces($this->groups['whiteW45']));
        $this->assertSame(0.0, $this->pieces($this->groups['whiteW60']));
        $this->assertSame(0.0, $this->accountBalance($this->inventoryAccount($this->warehouse)));
        $this->assertSame(0.0, $this->accountBalance($this->mappedAccount(InventoryAccounts::OPENING_KEY)));
        $this->assertSame(InventoryDocumentStatus::CANCELLED, $adjustment->refresh()->status);
    }

    public function test_an_opening_group_row_needs_positive_kg_and_a_cost_per_kg(): void
    {
        $white = $this->groups['white'];

        $this->assertRefused(__('Enter the cost per kg of :group.', ['group' => self::WHITE]), fn () => $this->opening([
            ['category_finish_id' => $white->id, 'quantity' => 100],
        ]));
        $this->assertRefused(__('Opening balance quantities must be positive.'), fn () => $this->opening([
            ['category_finish_id' => $white->id, 'quantity' => -5, 'unit_cost' => 5],
        ]));
        // سطر كيلو فارغ او صفر يُترك كسطر الصنف الفارغ؛ وحده لا يكفي لمستند.
        $this->assertRefused(__('The document must have at least one item.'), fn () => $this->opening([
            ['category_finish_id' => $white->id, 'quantity' => 0, 'unit_cost' => 5],
        ]));

        $piecesOnly = $this->opening([
            ['category_finish_id' => $white->id, 'quantity' => ''],
            ['product_id' => $this->groups['whiteW45']->id, 'quantity' => 10],
        ]);
        $this->assertSame([$this->groups['whiteW45']->id], $piecesOnly->items->pluck('product_id')->all());
        // بلا سطر كيلو لمجموعتها: وزن المستند وزن القطع المحسوب 10 × 8.125.
        $this->assertSame(81.25, (float) $piecesOnly->total_weight);
        $this->assertSame(0.0, $this->groupKg($white));

        // بعد رصيد بكلفة، كيلو بلا كلفة مكتوبة يأخذ متوسط كيلو المجموعة.
        $this->openGroup($this->warehouse, $white, 100, 5);
        $second = $this->opening([['category_finish_id' => $white->id, 'quantity' => 10]]);

        $this->assertSame(50.0, (float) $second->total_cost);
        $this->assertSame(550.0, $this->groupValue($white));
    }

    public function test_a_decrease_issues_the_group_kg_from_its_oldest_layers(): void
    {
        $white = $this->groups['white'];
        $this->openGroup($this->warehouse, $white, 50, 4, [[$this->groups['whiteW45'], 10]]);
        $this->openGroup($this->warehouse, $white, 50, 6);

        $service = app(StockAdjustmentService::class);
        $adjustment = $service->post($service->create([
            'type' => 'adjustment',
            'warehouse_id' => $this->warehouse->id,
            'items' => [
                ['category_finish_id' => $white->id, 'quantity' => -70],
                ['product_id' => $this->groups['whiteW45']->id, 'quantity' => -2],
            ],
        ]));

        // FIFO: ‏50 × 4 + 20 × 6 = 320.
        $row = $adjustment->items->firstWhere('category_finish_id', $white->id);
        $this->assertSame([-70.0, -70.0, -320.0], [(float) $row->quantity, (float) $row->weight, (float) $row->total_cost]);
        $this->assertSame(round(320 / 70, 6), (float) $row->unit_cost);
        $this->assertSame(0.0, (float) $adjustment->items->firstWhere('product_id', $this->groups['whiteW45']->id)->total_cost);
        $this->assertSame(-320.0, (float) $adjustment->total_cost);

        $this->assertSame(30.0, $this->groupKg($white, $this->warehouse));
        $this->assertSame([[30.0, 6.0]], $this->groupLayers($white, $this->warehouse));
        $this->assertSame(180.0, $this->groupValue($white, $this->warehouse));
        $this->assertSame(8.0, $this->pieces($this->groups['whiteW45']));

        // من حـ/ عجز المخزون 320 الى حـ/ المخزون 320.
        $this->assertSame(320.0, $this->accountBalance($this->mappedAccount(InventoryAccounts::SHRINKAGE_KEY)));
        $this->assertSame(180.0, $this->accountBalance($this->inventoryAccount($this->warehouse)));
        $this->assertSame(-320.0, $this->ledgerValue($adjustment));
    }

    public function test_a_decrease_beyond_the_group_kg_is_refused_with_the_group_label_unless_negative_stock_is_allowed(): void
    {
        $white = $this->groups['white'];
        $this->openGroup($this->warehouse, $white, 20, 5);
        $service = app(StockAdjustmentService::class);
        $adjustment = $service->create([
            'type' => 'adjustment',
            'warehouse_id' => $this->warehouse->id,
            'items' => [['category_finish_id' => $white->id, 'quantity' => -30]],
        ]);

        try {
            $service->post($adjustment);
            $this->fail('Issuing more kg than the group holds must be refused.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString(self::WHITE, $exception->getMessage());
            $this->assertStringContainsString('30', $exception->getMessage());
        }

        $this->assertSame(20.0, $this->groupKg($white));
        $this->assertSame(InventoryDocumentStatus::DRAFT, $adjustment->refresh()->status);

        $this->user->givePermissionTo(StockLedgerService::NEGATIVE_STOCK_PERMISSION);
        $service->post($adjustment);

        $this->assertSame(-10.0, $this->groupKg($white));
    }

    public function test_a_count_books_the_weighed_kg_shortage_at_fifo_cost(): void
    {
        $white = $this->groups['white'];
        $this->openGroup($this->warehouse, $white, 50, 4, [[$this->groups['whiteW45'], 10]]);
        $this->openGroup($this->warehouse, $white, 50, 6);

        $count = $this->postCount([
            ['category_finish_id' => $white->id, 'counted_quantity' => 95],
            ['product_id' => $this->groups['whiteW45']->id, 'counted_quantity' => 9],
        ]);

        $row = $count->items->firstWhere('category_finish_id', $white->id);
        $this->assertSame([100.0, 95.0, -5.0, -20.0], [(float) $row->system_quantity, (float) $row->counted_quantity, (float) $row->quantity, (float) $row->total_cost]);
        $this->assertSame(-1.0, (float) $count->items->firstWhere('product_id', $this->groups['whiteW45']->id)->quantity);
        $this->assertSame(95.0, $this->groupKg($white));
        $this->assertSame([[45.0, 4.0], [50.0, 6.0]], $this->groupLayers($white, $this->warehouse));
        $this->assertSame(9.0, $this->pieces($this->groups['whiteW45']));
        $this->assertSame(20.0, $this->accountBalance($this->mappedAccount(InventoryAccounts::SHRINKAGE_KEY)));
        $this->assertSame(480.0, $this->accountBalance($this->inventoryAccount($this->warehouse)));
        $this->assertSame(-20.0, $this->ledgerValue($count));
    }

    public function test_a_count_surplus_enters_at_the_typed_cost_or_the_last_cost(): void
    {
        $white = $this->groups['white'];
        $this->openGroup($this->warehouse, $white, 50, 4);
        $this->openGroup($this->warehouse, $white, 50, 6);

        // بلا كلفة مكتوبة: آخر كلفة في المخزن (آخر طبقة 6)، فالزيادة 4 × 6 = 24.
        $lastCost = $this->postCount([['category_finish_id' => $white->id, 'counted_quantity' => 104]]);
        $this->assertSame([4.0, 6.0, 24.0], [(float) $lastCost->items->sole()->quantity, (float) $lastCost->items->sole()->unit_cost, (float) $lastCost->items->sole()->total_cost]);
        $this->assertSame(104.0, $this->groupKg($white));
        $this->assertSame(524.0, $this->groupValue($white));

        // بكلفة مكتوبة 7: الزيادة 2 × 7 = 14.
        $typed = $this->postCount([['category_finish_id' => $white->id, 'counted_quantity' => 106, 'unit_cost' => 7]]);
        $this->assertSame([2.0, 14.0], [(float) $typed->items->sole()->quantity, (float) $typed->items->sole()->total_cost]);
        $this->assertSame(538.0, $this->groupValue($white));
        $this->assertSame(538.0, $this->accountBalance($this->inventoryAccount($this->warehouse)));
        $this->assertSame(-38.0, $this->accountBalance($this->mappedAccount(InventoryAccounts::SHRINKAGE_KEY)));
    }

    public function test_the_count_sheet_puts_a_weighed_group_row_before_its_colours(): void
    {
        $white = $this->groups['white'];
        $mesh = $this->groups['mesh'];
        $this->openGroup($this->warehouse, $white, 100, 5, [[$this->groups['whiteW45'], 10], [$this->groups['whiteW60'], 5]]);

        $this->getJson(route('accounting.inventory.adjustments.count-sheet', ['warehouse_id' => $this->warehouse->id]))
            ->assertOk()
            ->assertJsonCount(3)
            ->assertJsonPath('0.product_id', null)
            ->assertJsonPath('0.category_finish_id', $white->id)
            ->assertJsonPath('0.description', self::WHITE)
            ->assertJsonPath('0.system_quantity', 100)
            ->assertJsonPath('0.group_row', true)
            ->assertJsonPath('0.group_piece', false)
            ->assertJsonPath('0.group_key', 'group-'.$white->id)
            ->assertJsonPath('1.group_row', false)
            ->assertJsonPath('1.group_piece', true)
            ->assertJsonPath('1.group_key', 'group-'.$white->id)
            ->assertJsonPath('2.group_key', 'group-'.$white->id);

        // مجموعة محمّلة بلا رصيد: سطر كيلوها بصفر وألوانها.
        $this->getJson(route('accounting.inventory.adjustments.count-sheet', ['warehouse_id' => $this->warehouse->id, 'price_group_id' => $mesh->id]))
            ->assertOk()
            ->assertJsonCount(2)
            ->assertJsonPath('0.category_finish_id', $mesh->id)
            ->assertJsonPath('0.system_quantity', 0)
            ->assertJsonPath('1.product_id', $this->groups['meshW45']->id);

        // ما في المستند لا يُعاد.
        $this->getJson(route('accounting.inventory.adjustments.count-sheet', [
            'warehouse_id' => $this->warehouse->id, 'except_groups' => [$white->id], 'except' => [$this->groups['whiteW60']->id],
        ]))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.product_id', $this->groups['whiteW45']->id);
    }

    public function test_a_line_is_an_item_or_a_price_group_never_both_or_neither(): void
    {
        $this->assertRefused(__('A line is either an item or a price group, not both.'), fn () => $this->opening([
            ['product_id' => $this->groups['whiteW45']->id, 'category_finish_id' => $this->groups['white']->id, 'quantity' => 5, 'unit_cost' => 5],
        ]));
        $this->assertRefused(__('Each line needs an item or a price group.'), fn () => $this->opening([
            ['quantity' => 5, 'unit_cost' => 5],
        ]));

        $this->post(route('accounting.inventory.adjustments.store'), [
            'type' => 'opening', 'warehouse_id' => $this->warehouse->id, 'adjustment_date' => now()->toDateString(),
            'items' => [['quantity' => 5, 'unit_cost' => 5]],
        ])->assertSessionHasErrors('items.0.product_id');
        $this->assertSame(0, StockAdjustment::query()->count());
    }

    public function test_the_adjustment_screens_save_post_and_show_a_group_row(): void
    {
        $white = $this->groups['white'];

        $this->getJson(route('accounting.inventory.adjustments.line', ['category_finish_id' => $white->id, 'type' => 'opening', 'warehouse_id' => $this->warehouse->id]))
            ->assertOk()
            ->assertJsonPath('product_id', null)
            ->assertJsonPath('category_finish_id', $white->id)
            ->assertJsonPath('description', self::WHITE)
            ->assertJsonPath('quantity', null)
            ->assertJsonPath('system_quantity', 0)
            ->assertJsonPath('group_row', true)
            ->assertJsonPath('group_key', 'group-'.$white->id);

        $items = [
            ['category_finish_id' => $white->id, 'quantity' => 100, 'unit_cost' => 5],
            ['product_id' => $this->groups['whiteW45']->id, 'quantity' => 10],
        ];
        $this->post(route('accounting.inventory.adjustments.store'), [
            'type' => 'opening', 'warehouse_id' => $this->warehouse->id, 'adjustment_date' => now()->toDateString(), 'post' => true, 'items' => $items,
        ])->assertSessionHas('success');

        $adjustment = StockAdjustment::query()->sole();
        $this->assertSame(InventoryDocumentStatus::POSTED, $adjustment->status);
        $this->assertSame(100.0, $this->groupKg($white));

        $this->get(route('accounting.inventory.adjustments.edit', $adjustment->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('adjustment.items.0.product_id', null)
                ->where('adjustment.items.0.category_finish_id', $white->id)
                ->where('adjustment.items.0.group_row', true)
                ->where('adjustment.items.0.group_label', self::WHITE)
                ->where('adjustment.items.0.quantity', 100)
                ->where('adjustment.items.1.product_id', $this->groups['whiteW45']->id)
                ->where('adjustment.items.1.group_row', false)
                ->where('adjustment.items.1.group_key', 'group-'.$white->id));

        $this->getJson(route('accounting.inventory.adjustments.warehouse', ['warehouse_id' => $this->warehouse->id, 'group_ids' => [$white->id]]))
            ->assertOk()
            ->assertJsonPath('group_levels.'.$white->id.'.weight', 100)
            ->assertJsonPath('group_levels.'.$white->id.'.value', 500)
            ->assertJsonPath('group_levels.'.$white->id.'.on_hand', 10);

        // سطر كيلو بعد وجود كلفة: المتوسط اقتراحاً لمن يرى قيمة المخزون.
        $this->getJson(route('accounting.inventory.adjustments.line', ['category_finish_id' => $white->id, 'type' => 'count', 'warehouse_id' => $this->warehouse->id]))
            ->assertOk()
            ->assertJsonPath('system_quantity', 100)
            ->assertJsonPath('average_cost', 5);
    }

    public function test_group_levels_hide_the_stock_value_without_stock_value_view(): void
    {
        $white = $this->groups['white'];
        $this->openGroup($this->warehouse, $white, 100, 5, [[$this->groups['whiteW45'], 10]]);
        $draft = app(StockAdjustmentService::class)->create([
            'type' => 'count', 'warehouse_id' => $this->warehouse->id,
            'items' => [['category_finish_id' => $white->id, 'counted_quantity' => 98]],
        ]);

        $clerk = User::factory()->create();
        $clerk->givePermissionTo(['Stock Adjustment View List', 'Stock Adjustment Create', 'Stock Adjustment Update']);
        $this->actingAs($clerk);

        $this->getJson(route('accounting.inventory.adjustments.warehouse', ['warehouse_id' => $this->warehouse->id, 'group_ids' => [$white->id]]))
            ->assertOk()
            ->assertJsonPath('group_levels.'.$white->id.'.weight', 100)
            ->assertJsonPath('group_levels.'.$white->id.'.value', null);

        $this->get(route('accounting.inventory.adjustments.edit', $draft->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('context.group_levels.'.$white->id.'.weight', 100)
                ->where('context.group_levels.'.$white->id.'.value', null));

        $this->getJson(route('accounting.inventory.adjustments.line', ['category_finish_id' => $white->id, 'type' => 'count', 'warehouse_id' => $this->warehouse->id]))
            ->assertOk()
            ->assertJsonPath('average_cost', null);

        // من يرى قيمة المخزون يراها.
        $this->actingAs($this->user);
        $this->getJson(route('accounting.inventory.adjustments.warehouse', ['warehouse_id' => $this->warehouse->id, 'group_ids' => [$white->id]]))
            ->assertJsonPath('group_levels.'.$white->id.'.value', 500);
    }

    public function test_costs_are_hidden_without_stock_value_view_and_that_users_save_keeps_them(): void
    {
        $white = $this->groups['white'];
        $handle = $this->simpleProduct('مقبض');
        // المدير: كيلو @5، ومقبض مكرر @3 و @7.
        $draft = app(StockAdjustmentService::class)->create([
            'type' => 'opening', 'warehouse_id' => $this->warehouse->id,
            'items' => [
                ['category_finish_id' => $white->id, 'quantity' => 100, 'unit_cost' => 5],
                ['product_id' => $handle->id, 'quantity' => 4, 'unit_cost' => 3],
                ['product_id' => $handle->id, 'quantity' => 6, 'unit_cost' => 7],
            ],
        ]);
        $clerk = $this->clerk();
        $this->actingAs($clerk);
        $this->assertSame([null, null, null], $this->editCosts($draft));

        // برقم السطر: كميات متغيّرة وترتيب معكوس، وكلفة مرسلة لا تُعتمد.
        [$kg, $cheap, $dear] = $draft->items->all();
        $this->save($draft, [
            ['id' => $dear->id, 'product_id' => $handle->id, 'quantity' => 4, 'unit_cost' => null],
            ['id' => $cheap->id, 'product_id' => $handle->id, 'quantity' => 6, 'unit_cost' => 999],
            ['id' => $kg->id, 'category_finish_id' => $white->id, 'quantity' => 110, 'unit_cost' => null],
        ]);
        $this->assertSame([[4.0, 7.0], [6.0, 3.0], [110.0, 5.0]], $this->storedCosts($draft));

        // بلا ارقام: الكمية تميّز المكرر ولو تغيّر ترتيبه.
        $this->save($draft, [
            ['product_id' => $handle->id, 'quantity' => 6],
            ['product_id' => $handle->id, 'quantity' => 4],
            ['category_finish_id' => $white->id, 'quantity' => 120],
        ]);
        $this->assertSame([[6.0, 3.0], [4.0, 7.0], [120.0, 5.0]], $this->storedCosts($draft));

        // رقم سطر من مستند آخر لا يجلب كلفته.
        $other = app(StockAdjustmentService::class)->create([
            'type' => 'opening', 'warehouse_id' => $this->warehouse->id,
            'items' => [['product_id' => $handle->id, 'quantity' => 4, 'unit_cost' => 50]],
        ]);
        $this->save($draft, [
            ['product_id' => $handle->id, 'quantity' => 6],
            ['id' => $other->items->sole()->id, 'product_id' => $handle->id, 'quantity' => 4],
            ['category_finish_id' => $white->id, 'quantity' => 120],
        ]);
        $this->assertSame([[6.0, 3.0], [4.0, 7.0], [120.0, 5.0]], $this->storedCosts($draft));

        // الترحيل (يحفظ الشاشة اولاً) يأخذ كلف المدير: 18 + 28 + 600، والصفحة بعده تخفيها.
        $this->post(route('accounting.inventory.adjustments.post', $draft->id), $this->payload([
            ['product_id' => $handle->id, 'quantity' => 6],
            ['product_id' => $handle->id, 'quantity' => 4],
            ['category_finish_id' => $white->id, 'quantity' => 120],
        ]))->assertSessionHas('success');
        $this->assertSame(646.0, (float) $draft->refresh()->total_cost);
        $this->assertSame([null, null, null], $this->editCosts($draft));
        $this->assertNotContains('total_cost', $this->infoFields($draft));

        $this->actingAs($this->user);
        $this->assertSame([3, 7, 5], $this->editCosts($draft));
        $this->assertContains('total_cost', $this->infoFields($draft));
    }

    public function test_the_group_average_stored_for_a_blank_cost_is_hidden_and_a_new_line_follows_the_creation_rule(): void
    {
        $white = $this->groups['white'];
        $handle = $this->simpleProduct('مقبض');
        $this->openGroup($this->warehouse, $white, 100, 5);
        $this->actingAs($this->clerk());
        $this->post(route('accounting.inventory.adjustments.store'), $this->payload([['category_finish_id' => $white->id, 'quantity' => 10]]))->assertSessionHas('success');
        $draft = StockAdjustment::query()->latest('id')->firstOrFail();

        $this->assertSame([[10.0, 5.0]], $this->storedCosts($draft));
        $this->assertSame([null], $this->editCosts($draft));

        // سطر جديد في التعديل كما في الانشاء: بلا كلفة شراء يُرفض، والمستند كما كان.
        $this->put(route('accounting.inventory.adjustments.update', $draft->id), $this->payload([
            ['category_finish_id' => $white->id, 'quantity' => 10],
            ['product_id' => $handle->id, 'quantity' => 1],
        ]))->assertSessionHasErrors('document');
        $this->assertSame([[10.0, 5.0]], $this->storedCosts($draft));
    }

    public function test_a_user_with_stock_value_view_sees_and_changes_the_costs(): void
    {
        $white = $this->groups['white'];
        $handle = $this->simpleProduct('مقبض');
        $draft = app(StockAdjustmentService::class)->create([
            'type' => 'opening', 'warehouse_id' => $this->warehouse->id,
            'items' => [['category_finish_id' => $white->id, 'quantity' => 100, 'unit_cost' => 5], ['product_id' => $handle->id, 'quantity' => 4, 'unit_cost' => 3]],
        ]);
        $this->assertSame([5, 3], $this->editCosts($draft));

        $this->save($draft, [
            ['id' => $draft->items[0]->id, 'category_finish_id' => $white->id, 'quantity' => 100, 'unit_cost' => 6],
            ['id' => $draft->items[1]->id, 'product_id' => $handle->id, 'quantity' => 4, 'unit_cost' => 8],
        ]);
        $this->assertSame([[100.0, 6.0], [4.0, 8.0]], $this->storedCosts($draft));
    }

    public function test_the_audit_reports_a_badly_configured_warehouse_and_continues(): void
    {
        $broken = $this->makeWarehouse('مخزن بلا حساب', 'WH9');
        $this->openGroup($broken, $this->groups['white'], 10, 5);
        $this->openGroup($this->warehouse, $this->groups['white'], 100, 5);
        [$unreadable, $different] = StockAdjustment::query()->orderBy('id')->get()->all();
        StockMovement::query()->where('sourceable_id', $different->id)->update(['total_cost' => 450]);
        // المخزن بلا حساب، وحساب «المخزون» المربوط محذوف: warehouseAccountId يرفض.
        $broken->refresh()->forceFill(['inventory_account_id' => null])->saveQuietly();
        $parent = DB::table(config('accounting.table_prefix').'accounts')->where('code', '1140');
        AccountMapping::query()->updateOrCreate(['source_module' => InventoryAccounts::SOURCE_MODULE, 'source_key' => InventoryAccounts::INVENTORY_KEY], ['account_id' => $parent->value('id')]);
        $parent->update(['deleted_at' => now()]);

        $this->artisan('accounting:audit-adjustment-gl')
            ->expectsOutputToContain('Could not check '.$unreadable->id.' '.$unreadable->reference_no)
            ->expectsOutputToContain($different->reference_no)
            ->assertExitCode(1);
    }

    public function test_the_audit_command_lists_adjustments_whose_journal_differs_from_the_ledger_and_changes_nothing(): void
    {
        $this->openGroup($this->warehouse, $this->groups['white'], 100, 5, [[$this->groups['whiteW45'], 10]]);
        $adjustment = StockAdjustment::query()->sole();

        $this->artisan('accounting:audit-adjustment-gl')
            ->expectsOutputToContain('every journal matches')
            ->assertExitCode(0);

        // قيد قديم كُتب من كلفة السطر لا من الحركة: الدفتر 450 والقيد 500.
        StockMovement::query()->where('category_finish_id', $this->groups['white']->id)->update(['total_cost' => 450]);
        $entries = JournalEntry::query()->count();
        $movements = StockMovement::query()->count();

        $this->artisan('accounting:audit-adjustment-gl')
            ->expectsOutputToContain($adjustment->reference_no)
            ->assertExitCode(1);

        $this->assertSame($entries, JournalEntry::query()->count(), 'The audit posts nothing.');
        $this->assertSame($movements, StockMovement::query()->count());
    }

    /**
     * يأتي آخراً: بعد اول PDF يصبح الاسم المستعار PDF صنفاً معرَّفاً (انظر InventoryPagesTest).
     */
    public function test_zz_the_adjustment_pdf_prints_the_group_row(): void
    {
        $this->openGroup($this->warehouse, $this->groups['white'], 100, 5, [[$this->groups['whiteW45'], 10]]);

        ob_start();
        $response = $this->get(route('accounting.inventory.adjustments.pdf', StockAdjustment::query()->sole()->id));
        $output = (string) ob_get_clean();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('%PDF', ltrim($output.$response->getContent()));
    }

    private function clerk(): User
    {
        $clerk = User::factory()->create();
        $clerk->givePermissionTo(['Stock Adjustment View List', 'Stock Adjustment Create', 'Stock Adjustment Update', 'Stock Adjustment Post']);

        return $clerk;
    }

    private function simpleProduct(string $name): Product
    {
        $product = new Product(['slug' => 'p-'.Str::random(8), 'sku' => 'S-'.Str::random(6), 'base_price' => 10, 'pricing_type' => 'simple']);
        $product->save();
        $product->translateOrNew('ar')->name = $name;
        $product->save();

        return $product;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    private function payload(array $items): array
    {
        return ['type' => 'opening', 'warehouse_id' => $this->warehouse->id, 'adjustment_date' => now()->toDateString(), 'items' => $items];
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function save(StockAdjustment $adjustment, array $items): void
    {
        $this->put(route('accounting.inventory.adjustments.update', $adjustment->id), $this->payload($items))->assertSessionHas('success');
    }

    /**
     * @return list<array{0: float, 1: float}> [الكمية، كلفة الوحدة] المحفوظة
     */
    private function storedCosts(StockAdjustment $adjustment): array
    {
        return $adjustment->items()->get()->map(fn ($item) => [(float) $item->quantity, (float) $item->unit_cost])->all();
    }

    /**
     * @return list<int|float|null> كلف السطور كما تصل صفحة المستند
     */
    private function editCosts(StockAdjustment $adjustment): array
    {
        $page = $this->get(route('accounting.inventory.adjustments.edit', $adjustment->id))->assertOk()->inertiaPage();

        return array_column($page['props']['adjustment']['items'], 'unit_cost');
    }

    /**
     * @return list<string>
     */
    private function infoFields(StockAdjustment $adjustment): array
    {
        return collect($this->getJson(route('accounting.inventory.adjustments.info', $adjustment->id))->assertOk()->json('activities'))
            ->pluck('changes')->flatten(1)->pluck('field')->unique()->values()->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function opening(array $items): StockAdjustment
    {
        $service = app(StockAdjustmentService::class);

        return $service->post($service->create(['type' => 'opening', 'warehouse_id' => $this->warehouse->id, 'items' => $items]));
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function postCount(array $items): StockAdjustment
    {
        $service = app(StockAdjustmentService::class);

        return $service->post($service->create(['type' => 'count', 'warehouse_id' => $this->warehouse->id, 'items' => $items]));
    }

    private function assertRefused(string $message, callable $action): void
    {
        try {
            $action();
            $this->fail('Expected refusal: '.$message);
        } catch (DomainException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }

    /**
     * مجموع قيمة حركات المستند في الدفتر؛ القيد يساويه.
     */
    private function ledgerValue(StockAdjustment $adjustment): float
    {
        $value = round((float) StockMovement::query()
            ->where('sourceable_type', $adjustment->getMorphClass())
            ->where('sourceable_id', $adjustment->id)
            ->where('type', '!=', \Modules\Accounting\Enums\StockMovementType::REVERSAL->value)
            ->sum('total_cost'), 4);
        $lines = JournalEntry::query()->findOrFail($adjustment->refresh()->journal_entry_id)->lines()->where('account_id', $this->inventoryAccount($this->warehouse))->get();
        $this->assertSame($value, round((float) $lines->sum('debit') - (float) $lines->sum('credit'), 4), 'Inventory journal = Σ ledger movement value.');

        return $value;
    }
}
