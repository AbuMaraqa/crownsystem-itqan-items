<?php

namespace Modules\Items\tests\Unit;

use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Core\Entities\User;
use Modules\Items\Entities\Category;
use Modules\Items\Entities\CategoryFinish;
use Modules\Items\Entities\Finish;
use Modules\Items\Entities\Product;
use Modules\Items\Entities\ProductBarcode;
use Modules\Items\Services\ItemTreeService;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * عمليات الشجرة: القائمة حسب النوع (تصنيف، صنف، صنف لون)، النقل، الحذف، واضافة تصنيف. الصفحة
 * عبر مسارات شجرة الاصناف في لوحة Vue.
 */
class ItemTreeOperationsTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = ['Product View List', 'Product Create', 'Product Update', 'Product Delete', 'Category Create', 'Category Update', 'Category Delete', 'Stock Item Card View', 'Stock View List'];

    private ItemTreeService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(ItemTreeService::class);
        $this->withoutMiddleware([\Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect::class, \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter::class]);
        $this->actAs(self::ALL);
    }

    /**
     * حفظ بطاقة الصنف كما يرسلها نموذج بطاقة الصنف (`payload`).
     */
    private function saveCard(array $data, ?int $productId = null): TestResponse
    {
        $data = ['name' => '', 'sku' => '', 'barcode' => '', 'item_type' => 'goods', 'pricing_type' => 'simple', 'base_price' => 0, 'category_id' => [], 'variations' => [], ...$data];

        return $this->from(route('products.tree'))->{$productId ? 'put' : 'post'}(
            $productId ? route('products.tree.items.update', $productId) : route('products.tree.items.store'),
            ['payload' => json_encode($data)],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function nodeMenu(string $kind, ?int $id = null): array
    {
        return $this->getJson(route('products.tree.actions', ['kind' => $kind, 'id' => $id]))->assertOk()->json();
    }

    private function actAs(array $permissions): void
    {
        $user = User::factory()->create();

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $this->actingAs($user);
    }

    private function category(string $code, ?Category $parent = null): Category
    {
        $category = new Category(['slug' => 'cat-'.Str::random(8), 'code' => $code, 'status' => 1, 'parent_id' => $parent?->id]);
        $category->save();
        $category->translateOrNew(app()->getLocale())->name = 'فئة '.$code;
        $category->save();

        return $category;
    }

    private function product(string $sku, string $type = 'simple', ?Product $parent = null, ?Category $category = null, array $attributes = []): Product
    {
        $product = new Product(array_merge([
            'slug' => 'p-'.Str::random(8),
            'sku' => $sku,
            'base_price' => 3,
            'pricing_type' => $type,
            'parent_id' => $parent?->id,
        ], $attributes));
        $product->save();
        $product->translateOrNew(app()->getLocale())->name = $attributes['name'] ?? 'صنف '.$sku;
        $product->save();

        if ($category) {
            $product->categories()->sync([$category->id]);
        }

        return $product;
    }

    /**
     * مقطع في تصنيف وصنف لونه تحته (parent_id).
     *
     * @return array{0: Product, 1: Product}
     */
    private function coloured(string $sku, Category $category): array
    {
        $item = $this->product($sku, 'weight', null, $category);
        $colour = $this->product($sku.'-1', 'weight', $item, $category, ['barcode' => 'B-'.$sku]);

        return [$item, $colour];
    }

    private function actionKeys(string $kind, ?int $id = null): array
    {
        return array_column($this->nodeMenu($kind, $id)['actions'], 'key');
    }

    public function test_the_menu_follows_the_node_type(): void
    {
        $empty = $this->category('00001');
        $full = $this->category('00002');
        [$profile, $colour] = $this->coloured('00002002', $full);
        $item = $this->product('00002001', 'simple', null, $full);
        $plainProfile = $this->product('00002003', 'weight', null, $full);

        $this->assertSame(['add_category', 'add_item'], $this->actionKeys('root'));
        $this->assertSame(['edit', 'add_category', 'add_item', 'delete', 'move', 'stock_report'], $this->actionKeys('category', $empty->id));
        $this->assertSame(['edit', 'add_category', 'add_item', 'move', 'stock_report'], $this->actionKeys('category', $full->id));

        // صنف له ألوان يبقى في تصنيفه، وصنف اللون يتبع صنفه؛ ولا نسخ صنف رئيسي.
        $this->assertSame(['edit', 'delete', 'movement'], $this->actionKeys('product', $profile->id));
        $this->assertSame(['edit', 'delete', 'movement'], $this->actionKeys('product', $colour->id));
        $this->assertSame(['edit', 'delete', 'move', 'movement'], $this->actionKeys('product', $item->id));
        $this->assertSame(['edit', 'delete', 'move', 'movement'], $this->actionKeys('product', $plainProfile->id));

        // صنف اللون يُعدَّل من بطاقة صنفه.
        $this->assertSame((int) $profile->id, $this->nodeMenu('product', $colour->id)['parent_id']);
        $this->assertNull($this->nodeMenu('product', $profile->id)['parent_id']);
    }

    public function test_the_menu_and_every_action_are_gated_by_permission(): void
    {
        $category = $this->category('00001');
        $item = $this->product('00001001', 'simple', null, $category);

        $this->actAs(['Product View List']);

        $this->assertSame([], $this->actionKeys('product', $item->id));
        $this->assertSame([], $this->actionKeys('root'));

        $this->delete(route('products.tree.items.destroy', $item->id))->assertForbidden();
        $this->delete(route('products.tree.categories.destroy', $category->id))->assertForbidden();
        $this->put(route('products.tree.items.move', $item->id), ['target_id' => $category->id])->assertForbidden();
        $this->put(route('products.tree.categories.move', $category->id), ['target_id' => 0])->assertForbidden();
        $this->getJson(route('products.tree.items.create', ['category' => $category->id]))->assertForbidden();
        $this->post(route('products.tree.categories.store'), ['name' => 'ممنوع', 'parent_id' => $category->id])->assertForbidden();

        $this->assertNotNull($item->fresh());
        $this->assertNotNull($category->fresh());
        $this->assertSame(1, Product::query()->count());
    }

    public function test_an_action_outside_the_node_type_is_refused_on_the_server(): void
    {
        [$profile, $colour] = $this->coloured('00002001', $this->category('00002'));
        $target = $this->category('00009');

        $this->put(route('products.tree.items.move', $profile->id), ['target_id' => $target->id])->assertForbidden();
        $this->put(route('products.tree.items.move', $colour->id), ['target_id' => $target->id])->assertForbidden();

        $this->assertSame('00002001', $profile->fresh()->sku);
        $this->assertSame(2, Product::query()->count());
    }

    public function test_moving_an_item_gives_it_a_new_code_under_the_target(): void
    {
        $from = $this->category('00001');
        $to = $this->category('00002');
        $this->product('00002001', 'simple', null, $to);
        $item = $this->product('00001001', 'simple', null, $from);

        $this->assertContains($to->id, array_column($this->getJson(route('products.tree.move-targets', ['q' => '00002']))->json(), 'value'));

        $this->from(route('products.tree'))
            ->put(route('products.tree.items.move', $item->id), ['target_id' => $to->id])
            ->assertSessionHas('success');

        $item->refresh();
        $this->assertSame('000020001', $item->sku);
        $this->assertSame([(int) $to->id], $item->categories()->pluck((new Category)->getTable().'.id')->map(fn ($id): int => (int) $id)->all());
    }

    public function test_moving_a_category_recodes_everything_under_it(): void
    {
        $root = $this->category('00001');
        $moved = $this->category('00001001', $root);
        $child = $this->category('00001001001', $moved);
        [$profile, $colour] = $this->coloured('00001001002', $moved);
        $item = $this->product('00001001003', 'simple', null, $moved);
        $target = $this->category('00002');

        $this->service->moveCategory($moved, $target);

        $this->assertSame('00002001', $moved->fresh()->code);
        $this->assertSame((int) $target->id, (int) $moved->fresh()->parent_id);
        $this->assertStringStartsWith('00002001', $child->fresh()->code);
        $this->assertStringStartsWith('00002001', $profile->fresh()->sku);
        $this->assertStringStartsWith('00002001', $item->fresh()->sku);
        // صنف اللون يبقى تحت صنفه ويتبع رقمه.
        $this->assertSame((int) $profile->id, (int) $colour->fresh()->parent_id);
        $this->assertSame($profile->fresh()->sku.'-1', $colour->fresh()->sku);
    }

    public function test_moving_a_category_to_the_root_uses_a_root_code(): void
    {
        $root = $this->category('00001');
        $moved = $this->category('00001001', $root);

        // بلا وجهة: يُطلب اختيارها ولا يتغير شيء.
        $this->from(route('products.tree'))
            ->put(route('products.tree.categories.move', $moved->id), [])
            ->assertSessionHas('error', __('Choose the destination category.'));
        $this->assertSame((int) $root->id, (int) $moved->fresh()->parent_id);

        $this->from(route('products.tree'))
            ->put(route('products.tree.categories.move', $moved->id), ['target_id' => 0])
            ->assertSessionHas('success');

        $this->assertNull($moved->fresh()->parent_id);
        $this->assertSame(5, strlen($moved->fresh()->code));
    }

    public function test_move_refusals(): void
    {
        $root = $this->category('00001');
        $child = $this->category('00001001', $root);
        [$profile, $colour] = $this->coloured('00002001', $this->category('00002'));

        $refused = [
            fn () => $this->service->moveCategory($root, $child),
            fn () => $this->service->moveCategory($root, $root),
            fn () => $this->service->moveProduct($profile, $root),
            fn () => $this->service->moveProduct($colour, $root),
            fn () => $this->service->moveCategory($child, $root),
        ];

        foreach ($refused as $index => $action) {
            try {
                $action();
                $this->fail("Move #{$index} should be refused.");
            } catch (DomainException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame('00001', $root->fresh()->code);
        $this->assertSame('00002001', $profile->fresh()->sku);
    }

    public function test_a_failed_move_rolls_back_when_the_target_is_full(): void
    {
        $from = $this->category('00001');
        $moved = $this->category('00001001', $from);
        $target = $this->category('00002');
        $this->category('00002999', $target);

        try {
            $this->service->moveCategory($moved, $target);
            $this->fail('A full target should refuse the move.');
        } catch (DomainException) {
            $this->assertSame('00001001', $moved->fresh()->code);
            $this->assertSame((int) $from->id, (int) $moved->fresh()->parent_id);
        }
    }

    public function test_delete_follows_the_old_rules(): void
    {
        $category = $this->category('00001');
        [$profile, $colour] = $this->coloured('00001001', $category);

        $this->from(route('products.tree'));

        // صنف له أصناف ألوان ممنوع.
        $this->delete(route('products.tree.items.destroy', $profile->id))->assertSessionHas('error', __('Remove the colour items of this item first.'));
        $this->assertNotNull($profile->fresh());

        // تصنيف له ابناء ممنوع.
        $this->delete(route('products.tree.categories.destroy', $category->id))->assertSessionHas('error');
        $this->assertNotNull($category->fresh());

        // بلا حركات: حذف فعلي، اللون ثم صنفه ثم التصنيف.
        $this->delete(route('products.tree.items.destroy', $colour->id))->assertSessionHas('success', __('Item deleted successfully'));
        $this->assertNull(Product::query()->find($colour->id));
        $this->delete(route('products.tree.items.destroy', $profile->id))->assertSessionHas('success');
        $this->assertNull(Product::query()->find($profile->id));
        $this->delete(route('products.tree.categories.destroy', $category->id))->assertSessionHas('success', __('Category deleted successfully'));
        $this->assertNull(Category::query()->find($category->id));
    }

    public function test_an_item_with_document_lines_is_deactivated_not_deleted(): void
    {
        $item = $this->documentedItem(barcode: 'OLD');
        ProductBarcode::query()->create(['product_id' => $item->id, 'barcode' => 'OLD2', 'pack_quantity' => 1, 'is_prefix' => false, 'sort_order' => 1]);

        $this->from(route('products.tree'))
            ->delete(route('products.tree.items.destroy', $item->id))
            ->assertSessionHas('success', __('The item has document lines, so it was deactivated.'));

        $item = $item->fresh();
        $this->assertNotNull($item);
        $this->assertSame(0, (int) $item->is_active);
        $this->assertNull($item->barcode);
        $this->assertSame(0, ProductBarcode::query()->where('product_id', $item->id)->count());
    }

    public function test_an_item_with_lines_and_a_balance_cannot_be_deleted(): void
    {
        $item = $this->documentedItem(barcode: 'OLD');
        DB::table($item->getTable())->where('id', $item->id)->update(['stock_quantity' => 3]);

        $this->from(route('products.tree'))
            ->delete(route('products.tree.items.destroy', $item->id))
            ->assertSessionHas('error');

        $this->assertSame(1, (int) $item->fresh()->is_active);
        $this->assertSame('OLD', $item->fresh()->barcode);
    }

    public function test_a_piece_used_only_inside_an_invoice_line_counts_as_a_document_line(): void
    {
        $this->assertContains('sales_invoice_item_pieces', $this->piecesTablesChecked());
    }

    public function test_a_repeated_piece_name_gets_a_unique_slug_even_against_a_deleted_item(): void
    {
        $first = $this->product('S1', 'simple', null, null, ['slug' => 'thabt']);
        $second = $this->product('S2', 'simple', null, null, ['slug' => 'thabt-1']);
        $second->delete();

        $this->assertSame('thabt-2', Product::uniqueSlug('thabt'));
        $this->assertSame('thabt', Product::uniqueSlug('thabt', $first->id));
        $this->assertSame('free-name', Product::uniqueSlug('free name'));
    }

    public function test_a_repeated_name_is_refused(): void
    {
        $category = $this->category('00001');
        $this->product('00001001', 'simple', null, $category, ['name' => 'مقبض']);

        $this->saveCard(['name' => 'مقبض', 'category_id' => [$category->id]])->assertSessionHasErrors('name');
    }

    public function test_adding_a_category_from_the_menu_goes_under_the_clicked_node(): void
    {
        $parent = $this->category('00001');

        $this->assertContains('add_category', array_column($this->nodeMenu('category', $parent->id)['actions'], 'key'));

        $this->from(route('products.tree'))
            ->post(route('products.tree.categories.store'), ['name' => 'فئة فرعية', 'parent_id' => $parent->id])
            ->assertSessionHasNoErrors();

        $this->assertSame((int) $parent->id, (int) Category::query()->where('code', '00001001')->value('parent_id'));
    }

    private function documentedItem(string $barcode): Product
    {
        $item = $this->product('00001001', 'simple', null, $this->category('00001'), ['barcode' => $barcode]);
        $currency = \Modules\Accounting\tests\Unit\ConsolidatedTestFactory::currency();

        $invoice = \Modules\Accounting\Entities\SalesInvoice::create([
            'client_id' => User::factory()->create()->id,
            'reference_no' => 'SI-'.Str::random(10),
            'invoice_date' => now()->toDateString(),
            'currency_id' => $currency->id,
        ]);
        $invoice->items()->create(['product_id' => $item->id, 'description' => 'سطر', 'quantity' => 1, 'unit_price' => 1, 'line_total' => 1]);

        return $item;
    }

    /**
     * @return array<int, string>
     */
    private function piecesTablesChecked(): array
    {
        preg_match_all("/'([a-z_]+_item_pieces)'/", file_get_contents(module_path('Items', 'Entities/Product.php')), $matches);

        return $matches[1];
    }

    public function test_an_item_with_colour_items_stays_priced_by_weight(): void
    {
        $category = $this->category('00001');
        [$profile, $colour] = $this->coloured('00001001', $category);
        $group = CategoryFinish::create(['category_id' => $category->id, 'finish_id' => Finish::create(['name' => 'أبيض', 'is_active' => true])->id, 'is_active' => true]);
        $colour->update(['category_finish_id' => $group->id]);

        $state = $this->getJson(route('products.tree.items.edit', $profile->id))->assertOk()->json('product');

        $this->saveCard([...$state, 'pricing_type' => 'simple', 'base_price' => 3], $profile->id)
            ->assertSessionHasErrors(['pricing_type' => __('This item has colour items, so it must stay priced by weight.')]);
        $this->assertSame('weight', $profile->fresh()->pricing_type);
    }

    public function test_a_simple_item_card_still_requires_a_base_price(): void
    {
        $category = $this->category('00001');

        $this->saveCard(['name' => 'مقبض جديد', 'base_price' => null, 'category_id' => [$category->id]])->assertSessionHasErrors('base_price');
    }
}
