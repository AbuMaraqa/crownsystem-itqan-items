<?php

namespace Modules\Items\tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Accounting\Entities\Warehouse;
use Modules\Accounting\Enums\StockMovementType;
use Modules\Accounting\Services\StockLedgerService;
use Modules\Core\Entities\User;
use Modules\Items\Entities\Category;
use Modules\Items\Entities\CategoryFinish;
use Modules\Items\Entities\CategoryFinishPrice;
use Modules\Items\Entities\Finish;
use Modules\Items\Entities\ItemTypeProfile;
use Modules\Items\Entities\PriceList;
use Modules\Items\Entities\Product;
use Modules\Items\Enums\ProfileThickness;
use Modules\Items\Support\ColourlessGroup;
use Modules\Items\Support\ItemCode;
use Modules\Items\Support\Search\ItemsSearchIndex;
use Modules\Items\Support\Search\SearchCapabilities;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * شجرة الاصناف في لوحة Vue كما في النظام القديم: كل عقدة برقمها، اللون قبل المقطع: التصنيف ←
 * ألوانه (لون التصنيف) ← أصناف كل لون، وجدول العقدة، والبحث، وبطاقة الصنف وبطاقة الفئة، ونافذة الكمية.
 * (كانت ItemsTreePageTest على صفحة Livewire؛ كل حالاتها هنا عبر HTTP.)
 */
class ItemTreePagesTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    private Product $item;

    private Product $white;

    private Product $mesh;

    private Product $door;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('ar');
        SearchCapabilities::forget();
        SearchCapabilities::withoutFullText();
        $this->withoutMiddleware([\Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect::class, \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter::class]);
        $this->signIn(['Product View List', 'Product Create', 'Product Update', 'Category Create', 'Category Update']);

        $this->category = $this->category('الوبين', '00009');

        // المقطع وأصناف ألوانه: كل لون صنف ابنه (parent_id) في لون التصنيف (التصنيف × اللون).
        $this->item = $this->product('ثابت مجرين W45', 'W45', '809712', 'weight', ['length' => 6.5, 'weight_per_meter' => 1.25]);
        $this->white = $this->colour($this->item, 'أبيض', 'W45-1');
        $this->mesh = $this->colour($this->item, 'ميش', 'W45-2');
        $this->door = $this->product('باب 2000 دفتين', 'D-2000', 'D2000', 'simple', [], $this->category);
    }

    private function signIn(array $permissions): User
    {
        $user = User::factory()->create();

        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $this->actingAs($user);

        return $user;
    }

    private function category(string $name, ?string $code, ?int $parentId = null): Category
    {
        $category = Category::create(['slug' => 'cat-'.uniqid(), 'code' => $code, 'status' => 1, 'parent_id' => $parentId]);
        $category->translateOrNew('ar')->name = $name;
        $category->save();

        return $category;
    }

    private function product(string $name, string $sku, ?string $barcode, string $pricingType, array $attributes = [], ?Category $category = null): Product
    {
        $product = new Product(array_merge([
            'slug' => Str::slug($sku).'-'.Str::random(6),
            'sku' => $sku,
            'barcode' => $barcode,
            'base_price' => 0,
            'pricing_type' => $pricingType,
        ], $attributes));

        $product->save();
        $product->translateOrNew('ar')->name = $name;
        $product->save();
        $product->categories()->attach(($category ?? $this->category)->id);

        return $product;
    }

    /**
     * صنف لون المقطع في لون التصنيف (التصنيف × اللون).
     */
    private function colour(Product $item, string $finish, string $sku): Product
    {
        $group = CategoryFinish::create(['category_id' => $this->category->id, 'finish_id' => Finish::create(['name' => $finish, 'is_active' => true])->id, 'is_active' => true]);

        return $this->product($item->name.' - '.$finish, $sku, 'B-'.$sku, 'weight', [
            'parent_id' => $item->id,
            'category_finish_id' => $group->id,
            'finish_id' => $group->finish_id,
            'length' => $item->length,
            'weight_per_meter' => $item->weight_per_meter,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function rows(array $query): array
    {
        return $this->getJson(route('products.tree.rows', $query))->assertOk()->json();
    }

    private function saveItem(array $data, ?int $productId = null): \Illuminate\Testing\TestResponse
    {
        $data = ['name' => '', 'sku' => '', 'barcode' => '', 'item_type' => 'goods', 'pricing_type' => 'simple', 'base_price' => 0, 'category_id' => [], 'variations' => [], ...$data];

        return $this->from(route('products.tree'))->{$productId ? 'put' : 'post'}(
            $productId ? route('products.tree.items.update', $productId) : route('products.tree.items.store'),
            ['payload' => json_encode($data)],
        );
    }

    /**
     * البطاقة كما تُفتح (بطاقة الصنف نفسها: `product`) كما يعيدها النموذج بلا تغيير.
     *
     * @return array<string, mixed>
     */
    private function editState(int $productId): array
    {
        $state = $this->getJson(route('products.tree.items.edit', $productId))->assertOk()->json('product');
        unset($state['id'], $state['images'], $state['gallery_images'], $state['attributes']);

        return [...$state, 'removed_image' => [], 'removed_gallery' => []];
    }

    public function test_the_page_renders_the_roots_and_needs_the_permission(): void
    {
        $this->get(route('products.tree', ['q' => 'باب', 'type' => 'simple']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Items/ItemTree/Index')
                ->where('roots.0.code', '00009')
                ->where('roots.0.name', 'الوبين')
                ->where('filters.q', 'باب')
                ->where('filters.type', 'simple')
                ->where('filters.status', ''));

        $this->signIn([]);
        $this->get(route('products.tree'))->assertForbidden();
        $this->getJson(route('products.tree.rows', ['category' => $this->category->id]))->assertForbidden();
    }

    public function test_the_tree_is_category_colour_item(): void
    {
        $accessories = $this->category('اكسسوارات الوبين', '00009001', $this->category->id);
        [$whiteGroup, $meshGroup] = [$this->white->category_finish_id, $this->mesh->category_finish_id];

        $node = $this->getJson(route('products.tree.children', $this->category->id))->assertOk()->json();

        // تحت التصنيف: تصنيفاته الفرعية، ثم ألوانه بأرقامها، ثم ما ليس في لون منها (صنف الكمية).
        // المقطع الذي له ألوان لا يظهر هنا: ألوانه تحت ألوان التصنيف.
        $this->assertSame([$accessories->id], array_column($node['categories'], 'id'));
        $this->assertSame([$whiteGroup, $meshGroup], array_column($node['colours'], 'id'));
        $this->assertSame(['00009-1', '00009-2'], array_column($node['colours'], 'code'));
        $this->assertSame(['أبيض', 'ميش'], array_column($node['colours'], 'name'));
        $this->assertSame([1, 1], array_column($node['colours'], 'items'));
        $this->assertSame([$this->door->id], array_column($node['products'], 'id'));
        $this->assertFalse($node['has_more']);

        // اللون يُفتح على أصنافه؛ صنف اللون معه صنفه (parent_id) لتُفتح بطاقته.
        $items = $this->getJson(route('products.tree.groups', $whiteGroup))->assertOk()->json();
        $this->assertSame([['id' => $this->white->id, 'sku' => 'W45-1', 'name' => 'ثابت مجرين W45 - أبيض', 'parent_id' => $this->item->id]], $items['items']);
        $this->assertFalse($items['has_more']);

        // الجدول: التصنيف صف الرأس، ثم تصنيفاته الفرعية، ثم ألوانه، ثم أصنافه الأخرى.
        $rows = $this->rows(['category' => $this->category->id])['rows'];
        $this->assertSame(['c'.$this->category->id, 'c'.$accessories->id, 'g'.$whiteGroup, 'g'.$meshGroup, 'p'.$this->door->id], array_column($rows, 'key'));
        $this->assertTrue($rows[0]['is_header']);
        $this->assertSame('00009', $rows[0]['sku']);
        $this->assertSame(['colour', '00009-1', 'أبيض', $this->category->id], [$rows[2]['kind'], $rows[2]['sku'], $rows[2]['name'], $rows[2]['category_id']]);

        // جدول اللون: اللون صف الرأس «التصنيف — اللون» ثم أصنافه.
        $rows = $this->rows(['colour' => $meshGroup])['rows'];
        $this->assertSame(['g'.$meshGroup, 'p'.$this->mesh->id], array_column($rows, 'key'));
        $this->assertTrue($rows[0]['is_header']);
        $this->assertSame('الوبين — ميش', $rows[0]['name']);
        $this->assertTrue($rows[1]['is_colour']);

        // الصنف ما زال يُفتح على أصناف ألوانه (من البحث).
        $colours = $this->getJson(route('products.tree.colours', $this->item->id))->assertOk()->json();
        $this->assertSame([$this->white->id, $this->mesh->id], array_column($colours, 'id'));
        $rows = $this->rows(['product' => $this->item->id])['rows'];
        $this->assertSame([$this->item->id, $this->white->id, $this->mesh->id], array_column($rows, 'id'));

        // انواع العقد: تصنيف، ولون تصنيف (يُعدَّل في صفحة تصنيفه)، وصنف، وصنف لون.
        $menu = fn (string $kind, int $id): array => $this->getJson(route('products.tree.actions', ['kind' => $kind, 'id' => $id]))->assertOk()->json();
        $this->assertSame('category', $menu('category', $this->category->id)['type']);
        $group = $menu('group', $whiteGroup);
        $this->assertSame(['group', $this->category->id, $whiteGroup, '00009-1', 'الوبين — أبيض'], [$group['type'], $group['category_id'], $group['group_id'], $group['code'], $group['name']]);
        $this->assertSame(['edit'], array_column($group['actions'], 'key'));
        $this->assertSame('item', $menu('product', $this->item->id)['type']);
        $this->assertSame('colour', $menu('product', $this->white->id)['type']);

        // الدخول الى تصنيف من الجدول يفتحه في الشجرة مع آبائه.
        $this->getJson(route('products.tree.path', $accessories->id))->assertExactJson([$this->category->id, $accessories->id]);
    }

    public function test_a_colourless_profile_sits_under_its_category_s_colourless_colour_last(): void
    {
        $this->category->update(['pricing_type' => 'weight']);
        $profile = $this->product('سنة منخل CW60', '000090009', null, 'weight', ['length' => 6, 'weight_per_meter' => 0.4]);
        ColourlessGroup::assign([$profile->id]);
        $colourless = (int) $profile->fresh()->category_finish_id;

        $node = $this->getJson(route('products.tree.children', $this->category->id))->assertOk()->json();

        // «بلا لون» آخر الألوان، والمقطع تحته لا تحت التصنيف مباشرة.
        $this->assertSame($colourless, last($node['colours'])['id']);
        $this->assertSame([$this->door->id], array_column($node['products'], 'id'));
        $this->assertSame([['id' => $profile->id, 'sku' => '000090009', 'name' => 'سنة منخل CW60', 'parent_id' => null]], $this->getJson(route('products.tree.groups', $colourless))->json('items'));
    }

    public function test_a_colour_shows_its_kg_price_and_stock_and_inactive_items(): void
    {
        $list = PriceList::create(['is_active' => true, 'sort_order' => 1]);
        CategoryFinishPrice::create(['category_finish_id' => $this->white->category_finish_id, 'price_list_id' => $list->id, 'sell_price' => 8.5, 'buy_price' => 7]);
        $this->white->update(['is_active' => false]);

        $white = collect($this->getJson(route('products.tree.children', $this->category->id))->json('colours'))->firstWhere('id', $this->white->category_finish_id);

        // سعر الكيلو من القائمة العامة، والرصيد بالكغم؛ الصنف المعطّل يبقى في الشجرة.
        $this->assertSame(['8.5', '0', 1], [$white['price'], $white['weight'], $white['items']]);
        $this->assertSame([$this->white->id], array_column($this->getJson(route('products.tree.groups', $this->white->category_finish_id))->json('items'), 'id'));
        $this->assertSame(['items' => 1, 'weight' => '0', 'price' => '8.5'], $this->rows(['colour' => $this->white->category_finish_id])['rows'][0]['group']);
    }

    public function test_searching_a_colour_lists_it_with_its_category(): void
    {
        $this->category->update(['pricing_type' => 'weight']);

        $rows = $this->rows(['q' => 'ميش'])['rows'];
        $group = collect($rows)->firstWhere('kind', 'colour');

        $this->assertSame(['g'.$this->mesh->category_finish_id, '00009-2', 'الوبين — ميش', $this->category->id], [$group['key'], $group['sku'], $group['name'], $group['category_id']]);

        // تصفية «بالكمية» لا تعرض الألوان (كلها بالوزن).
        $this->assertNull(collect($this->rows(['q' => 'ميش', 'type' => 'simple'])['rows'])->firstWhere('kind', 'colour'));
    }

    public function test_a_category_shows_its_items_in_batches(): void
    {
        foreach (range(1, 51) as $index) {
            $this->product('صنف '.$index, 'Z'.str_pad((string) $index, 3, '0', STR_PAD_LEFT), null, 'simple');
        }

        $first = $this->getJson(route('products.tree.children', $this->category->id))->json();
        $this->assertCount(50, $first['products']);
        $this->assertTrue($first['has_more']);

        // الباب و51 صنفاً؛ المقطع الملوّن تحت ألوانه.
        $more = $this->getJson(route('products.tree.children', [$this->category->id, 'limit' => 100]))->json();
        $this->assertCount(52, $more['products']);
        $this->assertFalse($more['has_more']);

        // رأس التصنيف ولوناه ثم 50 صنفاً.
        $rows = $this->rows(['category' => $this->category->id]);
        $this->assertTrue($rows['has_more']);
        $this->assertCount(53, $rows['rows']);
    }

    public function test_searching_an_item_shows_that_it_opens_on_its_colours(): void
    {
        // أصناف الألوان ليست في فهرس البحث: يظهر صنفها ومنه تُفتح.
        $rows = $this->rows(['q' => '809712'])['rows'];

        $this->assertSame(['p'.$this->item->id], array_column($rows, 'key'));
        $this->assertTrue($rows[0]['has_colours']);
    }

    public function test_searching_finds_a_category_by_its_number(): void
    {
        $this->assertSame('c'.$this->category->id, $this->rows(['q' => '00009'])['rows'][0]['key']);
    }

    public function test_search_filters_and_scope(): void
    {
        // تصفية النوع تُخرج صنف الوزن، والفئات لا تظهر معها.
        $this->assertSame([], $this->rows(['q' => 'مجرين', 'type' => 'simple'])['rows']);

        // البحث داخل الفئة المختارة وفروعها فقط.
        $other = $this->category('زجاج', '00011');
        $this->product('باب زجاج', '00011001', 'GL', 'simple', [], $other);
        $this->assertSame([], $this->rows(['q' => 'زجاج', 'category' => $this->category->id, 'inside' => 1])['rows']);
        $this->assertNotSame([], $this->rows(['q' => 'زجاج'])['rows']);

        $summary = $this->rows(['q' => 'باب'])['summary'];
        $this->assertGreaterThan(0, $summary['count']);
        $this->assertFalse($summary['has_more']);
    }

    public function test_a_new_item_in_a_category_is_numbered_after_the_category(): void
    {
        $this->saveItem(['name' => 'مقبض باب', 'barcode' => 'H-1', 'category_id' => [$this->category->id]])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('products.tree'));

        $created = Product::query()->where('barcode', 'H-1')->firstOrFail();

        $this->assertSame('000090001', $created->sku);
        $this->assertTrue($created->categories()->whereKey($this->category->id)->exists());
    }

    public function test_a_new_category_is_numbered_under_its_parent(): void
    {
        $this->from(route('products.tree'))
            ->post(route('products.tree.categories.store'), ['name' => 'سلك', 'parent_id' => $this->category->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('tree_saved.kind', 'category');

        $created = Category::query()->where('parent_id', $this->category->id)->firstOrFail();

        $this->assertSame('00009001', $created->code);
        $this->assertSame('سلك', $created->name);
        $this->assertSame([$this->category->id, $created->id], session('tree_saved.path'));

        // فئة جذرية: بعد اكبر رقم من خمس خانات في الفئات والاصناف.
        $this->post(route('products.tree.categories.store'), ['name' => 'زجاج'])->assertSessionHasNoErrors();

        $this->assertSame('00010', Category::query()->whereNull('parent_id')->latest('id')->value('code'));

        // تعديل الفئة: الاسم فقط.
        $this->getJson(route('products.tree.categories.show', $created->id))->assertJsonPath('parent.code', '00009');
        $this->put(route('products.tree.categories.update', $created->id), ['name' => 'سلك معدّل'])->assertSessionHasNoErrors();
        $this->assertSame('سلك معدّل', $created->fresh()->name);
        $this->assertSame('00009001', $created->fresh()->code);
    }

    public function test_items_and_categories_share_the_numbering(): void
    {
        $this->product('مقبض', '00009001', 'H-2', 'simple');
        $this->category('سلك', '00009002', $this->category->id);

        $this->assertSame('00009003', ItemCode::nextChild('00009'));
        $this->assertSame('00009003', Category::create(['slug' => 'auto-'.uniqid(), 'status' => 1, 'parent_id' => $this->category->id])->code);
    }

    public function test_the_item_card_edits_an_item(): void
    {
        $supplier = User::factory()->create();
        $supplier->assignRole(Role::findOrCreate('Supplier', 'web'));

        $item = $this->product('مقبض W45', '00009001', 'H45', 'simple', [], $this->category);

        $card = $this->getJson(route('products.tree.items.edit', $item->id))
            ->assertOk()
            ->assertJsonPath('product.sku', '00009001')
            ->json();

        $this->assertContains($supplier->id, array_column($card['options']['suppliers'], 'value'));

        $this->saveItem([
            ...$this->editState($item->id),
            'name' => 'مقبض W45 معدّل',
            'weight_per_meter' => 0.5,
            'shelf' => 'A3',
            'synonym_product_id' => $this->door->id,
            'supplier_ids' => [$supplier->id],
        ], $item->id)->assertSessionHasNoErrors()->assertSessionHas('tree_saved');

        $item->refresh();

        $this->assertSame('مقبض W45 معدّل', $item->name);
        $this->assertSame(0.5, (float) $item->weight_per_meter);
        $this->assertSame('A3', $item->shelf);
        $this->assertSame($this->door->id, (int) $item->synonym_product_id);
        $this->assertSame([$supplier->id], $item->suppliers()->pluck('users.id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame('00009001', $item->sku);
    }

    public function test_an_item_cannot_be_its_own_synonym(): void
    {
        $this->saveItem([...$this->editState($this->door->id), 'synonym_product_id' => $this->door->id], $this->door->id)
            ->assertSessionHasErrors('synonym_product_id');
    }

    public function test_the_quantity_window_shows_the_items_colours_with_pieces_and_kg(): void
    {
        $warehouse = Warehouse::create(['code' => 'WH1', 'is_active' => true]);
        $receive = fn (array $key, float $quantity, float $weight, float $total) => app(StockLedgerService::class)->receive($key + [
            'warehouse_id' => $warehouse->id, 'quantity' => $quantity, 'weight' => $weight,
            'unit_cost' => $total / $quantity, 'total_cost' => $total, 'type' => StockMovementType::RECEIPT, 'date' => now()->toDateString(),
        ]);

        // كيلو لون التصنيف وقيمته عليه (146.25 كغم)، وقطع الألوان بالعدد ووزنها المحسوب: 10 أبيض و 2 ميش.
        $receive(['category_finish_id' => $this->white->category_finish_id], 146.25, 146.25, 2925);
        $receive(['product_id' => $this->white->id], 10, 81.25, 0);
        $receive(['product_id' => $this->mesh->id], 2, 16.25, 0);
        $this->white->forceFill(['min_limit_1' => 12])->saveQuietly();

        $rows = $this->getJson(route('products.tree.quantity', $this->item->id))->assertOk()->json();

        // سطر الصنف مجموع ألوانه، ثم كل لون بقطعه وكيلوه، ومعه كيلو لون تصنيفه.
        $this->assertSame([$this->item->id, $this->white->id, $this->mesh->id], array_column($rows, 'id'));
        $this->assertEquals([12, 10, 2], array_column($rows, 'quantity'));
        $this->assertEquals([97.5, 81.25, 16.25], array_column($rows, 'weight'));
        $this->assertEquals([null, 146.25, 0], array_column($rows, 'group_weight'));
        $this->assertSame([true, false, false], array_column($rows, 'is_total'));
        $this->assertSame([false, true, true], array_column($rows, 'is_colour'));
        $this->assertSame([false, true, false], array_column($rows, 'is_low'));
    }

    public function test_the_card_needs_the_permission_of_its_mode(): void
    {
        $this->signIn(['Product View List']);

        $this->getJson(route('products.tree.items.create'))->assertForbidden();
        $this->getJson(route('products.tree.items.edit', $this->door->id))->assertForbidden();
        $this->saveItem(['name' => 'ممنوع'])->assertForbidden();
        $this->saveItem(['name' => 'ممنوع'], $this->door->id)->assertForbidden();
        $this->post(route('products.tree.categories.store'), ['name' => 'ممنوع'])->assertForbidden();

        $this->assertFalse(Product::query()->whereTranslation('name', 'ممنوع')->exists());
    }

    /* ---------- البحث (من ProductSearchTest) ---------- */

    public function test_search_highlights_matches_and_explains_category_matches(): void
    {
        $doors = $this->category('أبواب', '00012');
        $item = $this->product('درفة خشب', '00012001', 'DW', 'simple', [], $doors);
        app(ItemsSearchIndex::class)->flush();

        $rows = collect($this->rows(['q' => 'ابواب'])['rows'])->keyBy('key');

        // الفئة المطابقة اولاً، ثم الصنف الذي طابق بتصنيفه مع ذكر ذلك.
        $this->assertTrue($rows->has('c'.$doors->id));
        $this->assertStringContainsString('<mark', $rows['c'.$doors->id]['html']['name']);
        $this->assertStringContainsString('أبواب', (string) $rows['p'.$item->id]['matched_in']);

    }

    /* ---------- بطاقة الصنف: نوع الصنف والالمنيوم (من ItemTypeProfilesTest) ---------- */

    public function test_the_card_saves_the_profile_and_aluminium_fields(): void
    {
        $profile = $this->profile(true);
        $item = $this->product('بروفيل', 'P-1', null, 'weight', [], $this->category);

        $state = $this->editState($item->id);
        $this->assertNull($state['item_type_profile_id']);

        $this->saveItem([
            ...$state,
            'item_type_profile_id' => $profile->id,
            'bundle_count' => 25,
            'profile_thickness' => 'thick',
            'is_open_profile' => 1,
            'area' => '1.25',
        ], $item->id)->assertSessionHasNoErrors();

        $item->refresh();
        $this->assertSame($profile->id, $item->item_type_profile_id);
        $this->assertSame(25, (int) $item->bundle_count);
        $this->assertSame(ProfileThickness::THICK, $item->profile_thickness);
        $this->assertTrue($item->is_open_profile);
        $this->assertSame('1.2500', $item->area);
    }

    public function test_an_aluminium_profile_makes_the_item_by_weight(): void
    {
        $profile = $this->profile(true);
        $card = $this->getJson(route('products.tree.items.edit', $this->door->id))->json();

        // الواجهة تعرف نوع الالمنيوم فتغيّر النوع، والنموذج يفرضه عند الحفظ ايضاً.
        $option = collect($card['options']['itemTypeProfiles'])->firstWhere('value', $profile->id);
        $this->assertTrue($option['aluminium']);

        $this->saveItem([...$this->editState($this->door->id), 'item_type_profile_id' => $profile->id], $this->door->id)->assertSessionHasNoErrors();

        $this->assertSame('weight', $this->door->refresh()->pricing_type);
    }

    public function test_aluminium_fields_of_a_quantity_item_are_kept_and_emptied_ones_become_null(): void
    {
        $this->door->forceFill(['bundle_count' => 7])->save();

        // صنف كمية: حقول الالمنيوم لا تُحفظ ولو وصلت.
        $this->saveItem([...$this->editState($this->door->id), 'bundle_count' => 99], $this->door->id)->assertSessionHasNoErrors();
        $this->assertSame(7, (int) $this->door->refresh()->bundle_count);

        $weight = $this->product('وزن', 'W-1', null, 'weight', ['bundle_count' => 7, 'profile_thickness' => 'thin', 'is_open_profile' => false, 'area' => 2], $this->category);
        $state = $this->editState($weight->id);
        $this->assertSame(0, $state['is_open_profile']);

        $this->saveItem([...$state, 'bundle_count' => '', 'profile_thickness' => null, 'is_open_profile' => null, 'area' => ''], $weight->id)
            ->assertSessionHasNoErrors();

        $weight->refresh();
        $this->assertNull($weight->bundle_count);
        $this->assertNull($weight->profile_thickness);
        $this->assertNull($weight->is_open_profile);
        $this->assertNull($weight->area);
    }

    private function profile(bool $aluminium): ItemTypeProfile
    {
        return ItemTypeProfile::create([
            'code' => 'type_'.Str::lower(Str::random(6)),
            'name' => 'نوع',
            'sub_item_mode' => $aluminium ? 'aluminium' : 'none',
        ]);
    }
}
