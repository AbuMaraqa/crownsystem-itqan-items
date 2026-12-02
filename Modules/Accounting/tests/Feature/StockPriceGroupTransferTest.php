<?php

namespace Modules\Accounting\tests\Feature;

use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Entities\StockTransfer;
use Modules\Accounting\Entities\Warehouse;
use Modules\Accounting\Enums\InventoryDocumentStatus;
use Modules\Accounting\Enums\StockMovementType;
use Modules\Accounting\Services\StockLedgerService;
use Modules\Accounting\Services\StockTransferService;
use Modules\Accounting\tests\Feature\Concerns\PriceGroupFixtures;
use Modules\Accounting\tests\Feature\Concerns\PriceGroupLedgerFixtures;
use Modules\Core\Entities\User;
use Modules\Items\Entities\CategoryFinish;
use Modules\Items\Entities\Product;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * سطر كيلو مجموعة السعر في التحويل المخزني: الكيلو ينتقل بطبقات كلفته (FIFO) وقيمتها بين حسابي
 * المخزنين، وقطع ألوانها بالعدد بلا قيمة. قطع لون تغادر مخزناً فيه كيلو مجموعتها تحتاج سطر الكيلو.
 *
 * W45 أبيض: 6.5 × 1.25 = 8.125 كغم للقطعة.
 */
class StockPriceGroupTransferTest extends TestCase
{
    use PriceGroupFixtures;
    use PriceGroupLedgerFixtures;
    use RefreshDatabase;

    private const WHITE = 'الوبين — أبيض';

    private Warehouse $main;

    private Warehouse $branch;

    private User $user;

    /** @var array{white: CategoryFinish, mesh: CategoryFinish, whiteW45: Product, meshW45: Product, whiteW60: Product} */
    private array $groups;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class]);
        $permissions = ['Stock Transfer View List', 'Stock Transfer Create', 'Stock Transfer Update', 'Stock Transfer Post', 'Stock Transfer Cancel', 'Stock Value View'];

        foreach ($permissions as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $this->user = User::factory()->create();
        $this->user->givePermissionTo($permissions);
        $this->actingAs($this->user);
        $this->setUpLedger();
        $this->main = $this->makeWarehouse('المخزن الرئيسي', 'WH1');
        $this->branch = $this->makeWarehouse('مخزن الفرع', 'WH2');
        $this->groups = $this->alpineGroups();
    }

    public function test_a_transfer_carries_the_group_kg_with_its_cost_layers_and_cancelling_restores_them(): void
    {
        $white = $this->groups['white'];
        $w45 = $this->groups['whiteW45'];
        $this->openGroup($this->main, $white, 30, 4, [[$w45, 5]]);
        $this->openGroup($this->main, $white, 20, 6);

        $service = app(StockTransferService::class);
        $transfer = $service->post($service->create([
            'from_warehouse_id' => $this->main->id,
            'to_warehouse_id' => $this->branch->id,
            'items' => [
                ['category_finish_id' => $white->id, 'quantity' => 40],
                ['product_id' => $w45->id, 'quantity' => 2],
            ],
        ]));

        // FIFO: ‏30 × 4 + 10 × 6 = 180 تنتقل بطبقاتها؛ يبقى في المرسل 10 × 6.
        $this->assertSame([[10.0, 6.0]], $this->groupLayers($white, $this->main));
        $this->assertSame([[30.0, 4.0], [10.0, 6.0]], $this->groupLayers($white, $this->branch));
        $this->assertSame(10.0, $this->groupKg($white, $this->main));
        $this->assertSame(40.0, $this->groupKg($white, $this->branch));
        $this->assertSame(60.0, $this->groupValue($white, $this->main));
        $this->assertSame(180.0, $this->groupValue($white, $this->branch));
        $this->assertSame(3.0, $this->pieces($w45, $this->main));
        $this->assertSame(2.0, $this->pieces($w45, $this->branch));

        $row = $transfer->items->firstWhere('category_finish_id', $white->id);
        $this->assertNull($row->product_id);
        $this->assertSame(self::WHITE, $row->description);
        $this->assertSame([40.0, 40.0, 4.5, 180.0], [(float) $row->quantity, (float) $row->weight, (float) $row->unit_cost, (float) $row->total_cost]);
        $this->assertSame(0.0, (float) $transfer->items->firstWhere('product_id', $w45->id)->total_cost);
        $this->assertSame(180.0, (float) $transfer->total_cost);
        $this->assertSame(40.0, (float) $transfer->total_weight, 'The pieces\' calculated weight is not added to the group kg.');

        // من حـ/ مخزون الفرع 180 الى حـ/ مخزون الرئيسي 180.
        $entry = JournalEntry::query()->with('lines')->findOrFail($transfer->journal_entry_id);
        $this->assertSame(180.0, (float) $entry->lines->firstWhere('account_id', $this->inventoryAccount($this->branch))->debit);
        $this->assertSame(180.0, (float) $entry->lines->firstWhere('account_id', $this->inventoryAccount($this->main))->credit);
        $this->assertSame(60.0, $this->accountBalance($this->inventoryAccount($this->main)));
        $this->assertSame(180.0, $this->accountBalance($this->inventoryAccount($this->branch)));

        $service->cancel($transfer);

        $this->assertSame(InventoryDocumentStatus::CANCELLED, $transfer->refresh()->status);
        $this->assertSame([[30.0, 4.0], [20.0, 6.0]], $this->groupLayers($white, $this->main));
        $this->assertSame([], $this->groupLayers($white, $this->branch));
        $this->assertSame(50.0, $this->groupKg($white, $this->main));
        $this->assertSame(0.0, $this->groupKg($white, $this->branch));
        $this->assertSame(240.0, $this->groupValue($white, $this->main));
        $this->assertSame(5.0, $this->pieces($w45, $this->main));
        $this->assertSame(0.0, $this->pieces($w45, $this->branch));
        $this->assertSame(240.0, $this->accountBalance($this->inventoryAccount($this->main)));
        $this->assertSame(0.0, $this->accountBalance($this->inventoryAccount($this->branch)));
    }

    public function test_a_group_row_cannot_move_within_the_same_warehouse(): void
    {
        $this->openGroup($this->main, $this->groups['white'], 50, 5);

        $this->assertRefused(__('The kg of :group moves only between two warehouses.', ['group' => self::WHITE]), fn () => app(StockTransferService::class)->create([
            'from_warehouse_id' => $this->main->id,
            'to_warehouse_id' => $this->main->id,
            'items' => [['category_finish_id' => $this->groups['white']->id, 'quantity' => 10]],
        ]));
        $this->assertSame(0, StockTransfer::query()->count());
    }

    public function test_a_line_is_an_item_or_a_price_group_never_both_or_neither(): void
    {
        $create = fn (array $item) => fn () => app(StockTransferService::class)->create([
            'from_warehouse_id' => $this->main->id,
            'to_warehouse_id' => $this->branch->id,
            'items' => [$item],
        ]);

        $this->assertRefused(__('A line is either an item or a price group, not both.'), $create(['product_id' => $this->groups['whiteW45']->id, 'category_finish_id' => $this->groups['white']->id, 'quantity' => 2]));
        $this->assertRefused(__('Each line needs an item or a price group.'), $create(['quantity' => 2]));

        $this->post(route('accounting.inventory.transfers.store'), [
            'from_warehouse_id' => $this->main->id, 'to_warehouse_id' => $this->branch->id, 'transfer_date' => now()->toDateString(),
            'items' => [['quantity' => 2]],
        ])->assertSessionHasErrors('items.0.product_id');
    }

    public function test_colour_pieces_leaving_a_warehouse_with_group_kg_need_the_group_row(): void
    {
        $white = $this->groups['white'];
        $w45 = $this->groups['whiteW45'];
        $this->openGroup($this->main, $white, 100, 5, [[$w45, 10]]);
        $service = app(StockTransferService::class);

        // الوزن المحسوب يُذكر لتكتبه الشاشة: 2 × 8.125 = 16.25 كغم.
        $this->assertRefused(__('Add the kg moved of :group: its pieces weigh :weight kg by calculation.', ['group' => self::WHITE, 'weight' => '16.25']), fn () => $service->create([
            'from_warehouse_id' => $this->main->id,
            'to_warehouse_id' => $this->branch->id,
            'items' => [['product_id' => $w45->id, 'quantity' => 2]],
        ]));

        $line = $service->groupLine($white->id, [['product_id' => $w45->id, 'quantity' => 2]], $this->main->id);
        $this->assertSame([null, $white->id, self::WHITE, 16.25, 16.25, 100.0], [
            $line['product_id'], $line['category_finish_id'], $line['description'], $line['quantity'], $line['calculated_weight'], $line['available'],
        ]);

        // لون مجموعة بلا كيلو في المرسل (قطع فقط) ينتقل وحده.
        app(StockLedgerService::class)->receive([
            'product_id' => $this->groups['meshW45']->id, 'warehouse_id' => $this->main->id, 'quantity' => 4, 'weight' => 32.5,
            'unit_cost' => 0, 'type' => StockMovementType::OPENING, 'date' => now()->toDateString(),
        ]);
        $piecesOnly = $service->post($service->create([
            'from_warehouse_id' => $this->main->id,
            'to_warehouse_id' => $this->branch->id,
            'items' => [['product_id' => $this->groups['meshW45']->id, 'quantity' => 4]],
        ]));
        $this->assertSame(4.0, $this->pieces($this->groups['meshW45'], $this->branch));
        // بلا سطر كيلو لمجموعتها: وزن المستند وزن القطع 4 × 8.125.
        $this->assertSame(32.5, (float) $piecesOnly->total_weight);
    }

    public function test_a_draft_saved_before_the_group_kg_arrived_is_checked_again_when_posted(): void
    {
        $white = $this->groups['white'];
        $w45 = $this->groups['whiteW45'];
        app(StockLedgerService::class)->receive([
            'product_id' => $w45->id, 'warehouse_id' => $this->main->id, 'quantity' => 10, 'weight' => 81.25,
            'unit_cost' => 0, 'type' => StockMovementType::OPENING, 'date' => now()->toDateString(),
        ]);
        $service = app(StockTransferService::class);
        // لا كيلو للمجموعة في المرسل عند الحفظ: القطع وحدها مقبولة.
        $draft = $service->create([
            'from_warehouse_id' => $this->main->id,
            'to_warehouse_id' => $this->branch->id,
            'items' => [['product_id' => $w45->id, 'quantity' => 2]],
        ]);

        $this->openGroup($this->main, $white, 50, 5);

        $this->assertRefused(__('Add the kg moved of :group: its pieces weigh :weight kg by calculation.', ['group' => self::WHITE, 'weight' => '16.25']), fn () => $service->post($draft));
        $this->assertSame(InventoryDocumentStatus::DRAFT, $draft->refresh()->status);
        $this->assertSame(10.0, $this->pieces($w45, $this->main));
        $this->assertSame(50.0, $this->groupKg($white, $this->main));
    }

    public function test_group_levels_hide_the_stock_value_without_stock_value_view(): void
    {
        $white = $this->groups['white'];
        $this->openGroup($this->main, $white, 100, 5);
        $clerk = User::factory()->create();
        $clerk->givePermissionTo(['Stock Transfer View List', 'Stock Transfer Create']);
        $this->actingAs($clerk);

        $this->getJson(route('accounting.inventory.transfers.warehouse', ['warehouse_id' => $this->main->id, 'group_ids' => [$white->id]]))
            ->assertOk()
            ->assertJsonPath('group_levels.'.$white->id.'.weight', 100)
            ->assertJsonPath('group_levels.'.$white->id.'.value', null);

        $draft = app(StockTransferService::class)->create([
            'from_warehouse_id' => $this->main->id,
            'to_warehouse_id' => $this->branch->id,
            'items' => [['category_finish_id' => $white->id, 'quantity' => 10]],
        ]);

        $this->get(route('accounting.inventory.transfers.edit', $draft->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('fromContext.group_levels.'.$white->id.'.weight', 100)
                ->where('fromContext.group_levels.'.$white->id.'.value', null));
    }

    public function test_the_transfer_screens_suggest_save_post_and_show_a_group_row(): void
    {
        $white = $this->groups['white'];
        $w45 = $this->groups['whiteW45'];
        $this->openGroup($this->main, $white, 100, 5, [[$w45, 10]]);

        $this->getJson(route('accounting.inventory.transfers.price-groups', ['q' => 'الوبين']))
            ->assertOk()
            ->assertJsonFragment(['value' => $white->id, 'label' => self::WHITE]);

        $this->getJson(route('accounting.inventory.transfers.line', [
            'category_finish_id' => $white->id, 'from_warehouse_id' => $this->main->id, 'pieces' => [['product_id' => $w45->id, 'quantity' => 2]],
        ]))
            ->assertOk()
            ->assertJsonPath('product_id', null)
            ->assertJsonPath('category_finish_id', $white->id)
            ->assertJsonPath('quantity', 16.25)
            ->assertJsonPath('calculated_weight', 16.25)
            ->assertJsonPath('available', 100)
            ->assertJsonPath('from_location_id', null)
            ->assertJsonPath('group_row', true)
            ->assertJsonPath('group_key', 'group-'.$white->id);

        $this->getJson(route('accounting.inventory.transfers.warehouse', ['warehouse_id' => $this->main->id, 'group_ids' => [$white->id]]))
            ->assertOk()
            ->assertJsonPath('group_levels.'.$white->id.'.weight', 100)
            ->assertJsonPath('group_levels.'.$white->id.'.value', 500);

        $this->post(route('accounting.inventory.transfers.store'), [
            'from_warehouse_id' => $this->main->id, 'to_warehouse_id' => $this->branch->id, 'transfer_date' => now()->toDateString(), 'post' => true,
            'items' => [
                ['category_finish_id' => $white->id, 'quantity' => 16.5],
                ['product_id' => $w45->id, 'quantity' => 2],
            ],
        ])->assertSessionHas('success');

        $transfer = StockTransfer::query()->sole();
        $this->assertSame(InventoryDocumentStatus::POSTED, $transfer->status);
        $this->assertSame(16.5, $this->groupKg($white, $this->branch));
        $this->assertSame(82.5, $this->groupValue($white, $this->branch));

        $this->get(route('accounting.inventory.transfers.edit', $transfer->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('transfer.items.0.product_id', null)
                ->where('transfer.items.0.category_finish_id', $white->id)
                ->where('transfer.items.0.group_row', true)
                ->where('transfer.items.0.quantity', 16.5)
                ->where('transfer.items.1.group_key', 'group-'.$white->id)
                // مستند مرحَّل: لا رصيد للمرسل، ورصيد كيلو المجموعة في المستلم.
                ->where('fromContext.group_levels', [])
                ->where('toContext.group_levels.'.$white->id.'.weight', 16.5));
    }

    public function test_a_posted_transfer_hides_its_line_costs_without_stock_value_view(): void
    {
        $white = $this->groups['white'];
        $handle = new Product(['slug' => 'p-handle', 'sku' => 'S-handle', 'base_price' => 10, 'pricing_type' => 'simple']);
        $handle->save();
        $handle->translateOrNew('ar')->name = 'مقبض';
        $handle->save();
        $this->openGroup($this->main, $white, 100, 5);
        app(StockLedgerService::class)->receive([
            'product_id' => $handle->id, 'warehouse_id' => $this->main->id, 'quantity' => 10, 'unit_cost' => 3,
            'type' => StockMovementType::OPENING, 'date' => now()->toDateString(),
        ]);
        $service = app(StockTransferService::class);
        $transfer = $service->post($service->create([
            'from_warehouse_id' => $this->main->id, 'to_warehouse_id' => $this->branch->id,
            'items' => [['category_finish_id' => $white->id, 'quantity' => 40], ['product_id' => $handle->id, 'quantity' => 2]],
        ]));
        $costs = function () use ($transfer): array {
            $props = $this->get(route('accounting.inventory.transfers.edit', $transfer->id))->assertOk()->inertiaPage()['props'];

            return [...array_column($props['transfer']['items'], 'total_cost'), $props['record']['total_cost']];
        };
        $fields = fn (): array => collect($this->getJson(route('accounting.inventory.transfers.info', $transfer->id))->assertOk()->json('activities'))
            ->pluck('changes')->flatten(1)->pluck('field')->all();

        $this->assertSame([200.0, 6.0, 206.0], array_map('floatval', $costs()));
        $this->assertContains('total_cost', $fields());

        $clerk = User::factory()->create();
        $clerk->givePermissionTo('Stock Transfer View List');
        $this->actingAs($clerk);

        $this->assertSame([null, null, null], $costs());
        $this->assertNotContains('total_cost', $fields());
    }

    public function test_the_price_group_lookup_needs_create_or_update(): void
    {
        $viewer = User::factory()->create();
        $viewer->givePermissionTo('Stock Transfer View List');
        $this->actingAs($viewer);

        $this->getJson(route('accounting.inventory.transfers.price-groups', ['q' => 'الوبين']))->assertForbidden();

        $viewer->givePermissionTo('Stock Transfer Update');
        $this->getJson(route('accounting.inventory.transfers.price-groups', ['q' => 'الوبين']))->assertOk();
    }

    /**
     * يأتي آخراً: بعد اول PDF يصبح الاسم المستعار PDF صنفاً معرَّفاً (انظر InventoryPagesTest).
     */
    public function test_zz_the_transfer_pdf_prints_the_group_row(): void
    {
        $this->openGroup($this->main, $this->groups['white'], 100, 5);
        $service = app(StockTransferService::class);
        $transfer = $service->post($service->create([
            'from_warehouse_id' => $this->main->id,
            'to_warehouse_id' => $this->branch->id,
            'items' => [['category_finish_id' => $this->groups['white']->id, 'quantity' => 10]],
        ]));

        ob_start();
        $response = $this->get(route('accounting.inventory.transfers.pdf', $transfer->id));
        $output = (string) ob_get_clean();

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringStartsWith('%PDF', ltrim($output.$response->getContent()));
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
}
