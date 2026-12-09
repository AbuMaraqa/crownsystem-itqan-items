<?php

namespace Modules\Items\tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Modules\Core\Entities\User;
use Modules\Items\Entities\Category;
use Modules\Items\Entities\Product;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * نافذة الصنف في شجرة الاصناف هي بطاقة الصنف نفسها: نفس البيانات ونفس التحقق ونفس الحفظ، وما
 * كان في النافذة فقط (الرف، الصنف المرادف، الموردون، ترقيم الصنف بعد فئته) صار في البطاقة.
 */
class ItemCardOneFormTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = ['Product View List', 'Product Create', 'Product Update', 'Product Delete', 'Stock Limit Update'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class]);
        app()->setLocale('ar');
        Storage::fake('items');
        config(['broadcasting.default' => 'null']);

        foreach (self::ALL as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $user = User::factory()->create();
        $user->givePermissionTo(self::ALL);
        $this->actingAs($user);
    }

    private function product(string $name, array $attributes = []): Product
    {
        $product = new Product(array_merge(['slug' => 'item-'.Str::lower(Str::random(8)), 'base_price' => 0, 'pricing_type' => 'simple'], $attributes));
        $product->save();
        $product->translateOrNew('ar')->name = $name;
        $product->save();

        return $product;
    }

    /** صنف في تصنيف: بطاقة الصنف تطلب التصنيف عند التعديل. */
    private function categorised(string $name): Product
    {
        $product = $this->product($name);
        $product->categories()->attach($this->category('تصنيف '.$name)->id);

        return $product;
    }

    /** @return list<int> */
    private function categoryIds(Product $product): array
    {
        return $product->categories()->pluck((new Category)->getTable().'.id')->map(fn ($id): int => (int) $id)->all();
    }

    private function category(string $name, ?string $code = null): Category
    {
        $category = Category::create(['slug' => 'cat-'.Str::lower(Str::random(8)), 'status' => 1, 'code' => $code]);
        $category->translateOrNew('ar')->name = $name;
        $category->save();

        return $category;
    }

    private function supplier(string $name): User
    {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole(Role::findOrCreate('Supplier', 'web'));

        return $user;
    }

    /** @return array<string, mixed> */
    private function newItem(array $overrides = []): array
    {
        return array_merge([
            'name' => 'باب المنيوم', 'slug' => '', 'short_description' => '', 'description' => '', 'sku' => '', 'barcode' => '',
            'base_price' => '10', 'max_limit' => '', 'min_limit_1' => '', 'min_limit_2' => '', 'category_id' => [],
            'removed_image' => [], 'removed_gallery' => [],
            'weight_per_meter' => '', 'length' => '', 'pricing_type' => 'simple', 'item_type_profile_id' => null,
            'bundle_count' => '', 'profile_thickness' => null, 'is_open_profile' => null, 'area' => '',
            'item_type' => 'goods', 'service_kind' => 'general', 'service_cost_source' => 'internal',
            'revenue_account_id' => null, 'cost_account_id' => null, 'site_area' => '',
            'shelf' => '', 'synonym_product_id' => null, 'supplier_ids' => [],
            'brand_id' => null, 'unit_id' => null, 'tags' => [], 'labels' => [], 'manufacturers' => [], 'branches' => [],
            'addons' => [], 'accessories' => [], 'cutting_recipes' => [], 'variations' => [],
        ], $overrides);
    }

    /** @return array<string, mixed> */
    private function editState(Product $product, array $overrides = []): array
    {
        $state = $this->get(route('products.edit', $product->id))->assertOk()->viewData('page')['props']['product'];
        unset($state['id'], $state['images'], $state['gallery_images'], $state['attributes']);

        return array_merge($state, ['removed_image' => [], 'removed_gallery' => []], $overrides);
    }

    private function send(string $method, string $url, array $data): TestResponse
    {
        return $this->{$method}($url, ['payload' => json_encode($data)]);
    }

    public function test_the_tree_card_loads_exactly_what_the_item_page_shows(): void
    {
        $product = $this->product('شباك');
        $page = $this->get(route('products.edit', $product->id))->assertOk()->viewData('page')['props'];

        $card = $this->getJson(route('products.tree.items.edit', $product->id))->assertOk()->json();

        foreach (['product', 'labels', 'madeFrom', 'stock', 'stockLinks', 'variantStock'] as $key) {
            // كما يصل الى الواجهة (JSON): الكائن الفارغ والقائمة الفارغة شيء واحد هنا.
            $this->assertEquals(json_decode(json_encode($page[$key]), true), $card[$key], $key);
        }
        $this->assertEquals(array_keys($page['options']), array_keys($card['options']));
    }

    public function test_a_new_tree_card_has_the_item_page_options(): void
    {
        $page = $this->get(route('products.add'))->assertOk()->viewData('page')['props'];

        $card = $this->getJson(route('products.tree.items.create'))->assertOk()->json();

        $this->assertEquals(array_keys($page['options']), array_keys($card['options']));
    }

    public function test_the_tree_card_saves_through_the_item_rules_and_stays_on_the_tree(): void
    {
        $product = $this->categorised('شباك');

        $this->send('put', route('products.tree.items.update', $product->id), $this->editState($product, ['name' => 'شباك منزلق', 'shelf' => 'A-3']))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('tree_saved', fn (array $saved) => $saved['kind'] === 'product' && $saved['id'] === $product->id);

        $product->refresh();
        $this->assertSame('شباك منزلق', $product->name);
        $this->assertSame('A-3', $product->shelf);

        // نفس تحقق البطاقة: الاسم مطلوب.
        $this->send('put', route('products.tree.items.update', $product->id), $this->editState($product, ['name' => '']))->assertSessionHasErrors('name');
    }

    public function test_a_new_item_from_the_tree_goes_into_its_category_with_the_next_number(): void
    {
        $category = $this->category('أبواب', '004');

        $this->send('post', route('products.tree.items.store'), $this->newItem(['category_id' => [$category->id]]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('tree_saved');

        $product = Product::query()->latest('id')->firstOrFail();
        $this->assertSame([$category->id], $this->categoryIds($product));
        $this->assertSame('0040001', $product->sku);
    }

    public function test_a_new_item_on_the_item_page_is_numbered_after_its_category_too(): void
    {
        $category = $this->category('شبابيك', '005');
        $this->product('قائم', ['sku' => '0050001'])->categories()->attach($category->id);

        $this->send('post', route('products.store'), $this->newItem(['name' => 'شباك', 'category_id' => [$category->id]]))->assertSessionHasNoErrors();

        $product = Product::query()->latest('id')->firstOrFail();
        $this->assertSame('0050002', $product->sku);

        // رقم مكتوب يبقى كما هو.
        $this->send('post', route('products.store'), $this->newItem(['name' => 'باب', 'sku' => 'MY-1', 'category_id' => [$category->id]]))->assertSessionHasNoErrors();
        $this->assertSame('MY-1', Product::query()->latest('id')->firstOrFail()->sku);
    }

    public function test_shelf_synonym_and_suppliers_are_saved_and_shown_on_the_item_page(): void
    {
        $synonym = $this->product('مرادف');
        $supplier = $this->supplier('مورد الألمنيوم');

        $this->send('post', route('products.store'), $this->newItem([
            'shelf' => 'B-12',
            'synonym_product_id' => $synonym->id,
            'supplier_ids' => [$supplier->id],
        ]))->assertSessionHasNoErrors();

        $product = Product::query()->latest('id')->firstOrFail();
        $this->assertSame('B-12', $product->shelf);
        $this->assertSame($synonym->id, (int) $product->synonym_product_id);
        $this->assertSame([$supplier->id], $product->suppliers()->pluck('users.id')->all());

        $props = $this->get(route('products.edit', $product->id))->viewData('page')['props'];
        $this->assertSame('B-12', $props['product']['shelf']);
        $this->assertSame($synonym->id, $props['product']['synonym_product_id']);
        $this->assertSame([$supplier->id], $props['product']['supplier_ids']);
        $this->assertStringContainsString('مرادف', (string) ($props['labels'][$synonym->id] ?? ''));
        $this->assertContains(['value' => $supplier->id, 'label' => 'مورد الألمنيوم'], $props['options']['suppliers']);

        // الصنف لا يكون مرادف نفسه.
        $this->send('put', route('products.update', $product->id), $this->editState($product, ['synonym_product_id' => $product->id]))->assertSessionHasErrors('synonym_product_id');
    }

    public function test_another_item_name_is_refused_but_an_unchanged_name_is_kept(): void
    {
        $this->product('باب المنيوم');
        $other = $this->categorised('شباك');

        $this->send('post', route('products.store'), $this->newItem(['name' => 'باب المنيوم']))->assertSessionHasErrors('name');
        $this->send('put', route('products.update', $other->id), $this->editState($other, ['name' => 'باب المنيوم']))->assertSessionHasErrors('name');
        $this->send('put', route('products.update', $other->id), $this->editState($other))->assertSessionHasNoErrors();
    }
}
