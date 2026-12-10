<?php

namespace Modules\Items\tests\Unit;

use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Modules\Core\Entities\User;
use Modules\Core\Services\PdfService;
use Modules\Items\Entities\AttributeValue;
use Modules\Items\Entities\Category;
use Modules\Items\Entities\CategoryFinish;
use Modules\Items\Entities\Finish;
use Modules\Items\Entities\Product;
use Modules\Items\Entities\ProductBarcode;
use Modules\Items\Services\ItemTreeService;
use Modules\Items\Support\ItemCode;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * الترقيم الموحّد للكتالوج (قرار المالك): التصنيف 5 خانات والفرعي +3، الصنف رقم تصنيفه +4،
 * وصنف اللون رقم صنفه ثم رقم لون التصنيف. لا رقم عشوائياً، والتصنيف الممتلئ يرفض برسالة واحدة.
 */
class ItemNumberingTest extends TestCase
{
    use RefreshDatabase;

    private const ALL = ['Product View List', 'Product Create', 'Product Update', 'Product Delete', 'Category View List', 'Category Create', 'Category Update', 'Category Delete'];

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('ar');
        config(['broadcasting.default' => 'null']);
        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class]);

        $user = User::factory()->create();
        foreach (self::ALL as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);
    }

    private function category(string $code, ?Category $parent = null): Category
    {
        $category = new Category(['slug' => 'cat-'.Str::random(8), 'code' => $code, 'status' => 1, 'parent_id' => $parent?->id, 'pricing_type' => 'weight']);
        $category->save();
        $category->translateOrNew('ar')->name = 'فئة '.$code;
        $category->save();

        return $category;
    }

    private function product(string $sku, ?Category $category = null, array $attributes = []): Product
    {
        $product = new Product(['slug' => 'p-'.Str::random(8), 'sku' => $sku, 'base_price' => 0, 'pricing_type' => 'simple', ...$attributes]);
        $product->save();
        $product->translateOrNew('ar')->name = $attributes['name'] ?? 'صنف '.$sku;
        $product->save();

        if ($category) {
            $product->categories()->sync([$category->id]);
        }

        return $product;
    }

    private function finish(string $name): Finish
    {
        $value = new AttributeValue(['attribute_id' => Finish::colourAttributeId()]);
        $value->translateOrNew('ar')->name = $name;
        $value->save();

        return Finish::create(['name' => $name, 'is_active' => true, 'attribute_value_id' => $value->id]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function saveCard(array $data, ?int $productId = null): TestResponse
    {
        $data = ['name' => 'صنف جديد '.Str::random(4), 'sku' => '', 'barcode' => '', 'item_type' => 'goods', 'pricing_type' => 'simple', 'base_price' => 0, 'category_id' => [], 'variations' => [], ...$data];

        return $this->from(route('products.tree'))->{$productId ? 'put' : 'post'}(
            $productId ? route('products.tree.items.update', $productId) : route('products.tree.items.store'),
            ['payload' => json_encode($data)],
        );
    }

    private function fullMessage(string $code): string
    {
        return __('Category :code is full: no free number is left under it.', ['code' => $code]);
    }

    public function test_a_new_item_is_its_category_number_and_four_digits(): void
    {
        $category = $this->category('00451');
        // صنف قديم بثلاث خانات وتصنيف فرعي بثلاث خانات لا يغيّران تسلسل الأصناف.
        $this->product('00451001', $category);
        $this->category('00451002', $category);

        $this->saveCard(['name' => 'مقطع 1', 'category_id' => [$category->id]])->assertSessionHasNoErrors();
        $this->saveCard(['name' => 'مقطع 2', 'category_id' => [$category->id]])->assertSessionHasNoErrors();

        $this->assertSame(['004510001', '004510002'], Product::query()->where('sku', 'like', '0045100%')->whereRaw('LENGTH(sku) = 9')->orderBy('sku')->pluck('sku')->all());
    }

    public function test_items_and_categories_share_one_number_space_and_deleted_numbers_are_not_reused(): void
    {
        $category = $this->category('00451');
        $this->category('004510001', $category);
        $this->product('004510002', $category)->delete();

        $this->assertSame('004510003', ItemCode::nextItem('00451'));
        $this->assertSame('00451001', ItemCode::nextChild('00451'));
    }

    public function test_a_full_category_gives_the_same_error_when_adding_an_item_a_category_or_moving(): void
    {
        $full = $this->category('00451');
        $this->product('004519999', $full);
        $this->category('00451999', $full);
        $other = $this->category('00452');
        $loose = $this->product('004520001', $other);
        $count = Product::query()->count();

        $this->saveCard(['name' => 'صنف زائد', 'category_id' => [$full->id]])
            ->assertSessionHas('error', $this->fullMessage('00451'));
        $this->assertSame($count, Product::query()->count());

        $this->from(route('products.tree'))
            ->post(route('products.tree.categories.store'), ['name' => 'فرعي زائد', 'parent_id' => $full->id])
            ->assertSessionHas('error', $this->fullMessage('00451'));
        $this->assertSame(1, Category::query()->where('parent_id', $full->id)->count());

        try {
            app(ItemTreeService::class)->moveProduct($loose, $full);
            $this->fail('A full category should refuse the move.');
        } catch (DomainException $exception) {
            $this->assertSame($this->fullMessage('00451'), $exception->getMessage());
        }

        $this->assertSame('004520001', $loose->fresh()->sku);
    }

    public function test_there_is_no_random_number(): void
    {
        $this->saveCard(['name' => 'صنف بلا تصنيف'])->assertSessionHasNoErrors();

        $loose = Product::query()->whereHas('translations', fn ($query) => $query->where('name', 'صنف بلا تصنيف'))->sole();
        $this->assertSame(ItemCode::UNFILED.'0001', $loose->sku);
        $this->assertSame(0, Product::query()->where('sku', 'like', 'SKU-%')->count());

        // أول حفظ للصنف في تصنيف مرقّم ينقل رقمه اليه.
        $category = $this->category('00451');
        $this->saveCard([...$this->state($loose->id), 'category_id' => [$category->id]], $loose->id)->assertSessionHasNoErrors();
        $this->assertSame('004510001', $loose->fresh()->sku);
    }

    public function test_colour_items_are_the_item_number_and_the_category_colour_number(): void
    {
        $category = $this->category('00451');
        $white = CategoryFinish::create(['category_id' => $category->id, 'finish_id' => $this->finish('أبيض')->id, 'is_active' => true]);
        // لون تصنيف بلا رقم (من نقل قديم): يأخذ رقمه أولاً.
        $creamId = DB::table((new CategoryFinish)->getTable())->insertGetId(['category_id' => $category->id, 'finish_id' => $this->finish('كريمي')->id, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $other = $this->category('00452');
        $foreign = CategoryFinish::create(['category_id' => $other->id, 'finish_id' => $this->finish('ميش')->id, 'is_active' => true]);

        $this->saveCard([
            'name' => 'ثابت مجرين W45', 'pricing_type' => 'weight', 'weight_per_meter' => '1.25', 'length' => '6.5',
            'category_id' => [$category->id],
            'variations' => [
                ['id' => null, 'sku' => '', 'category_finish_id' => $white->id, 'is_active' => true],
                ['id' => null, 'sku' => '', 'category_finish_id' => $creamId, 'is_active' => true],
                ['id' => null, 'sku' => '', 'category_finish_id' => $foreign->id, 'is_active' => true],
            ],
        ])->assertSessionHasNoErrors();

        $parent = Product::query()->whereNull('parent_id')->where('pricing_type', 'weight')->sole();
        $this->assertSame('004510001', $parent->sku);
        $this->assertSame(2, (int) DB::table((new CategoryFinish)->getTable())->where('id', $creamId)->value('number'));
        $this->assertSame(2, (int) $category->fresh()->last_colour_number);
        $this->assertSame('00451-1', $white->fresh()->load('category')->code());

        $skus = $parent->variations()->orderBy('id')->pluck('sku')->all();
        $this->assertSame(['004510001-1', '004510001-2', '004510001-00452-1'], $skus);
    }

    public function test_a_plain_variation_is_the_item_number_and_a_sequence(): void
    {
        $category = $this->category('00451');

        $this->saveCard([
            'name' => 'مقبض', 'category_id' => [$category->id],
            'variations' => [
                ['id' => null, 'sku' => '', 'name' => 'مقبض كبير', 'base_price' => 0, 'attribute_values' => [], 'is_active' => true],
                ['id' => null, 'sku' => '', 'name' => 'مقبض صغير', 'base_price' => 0, 'attribute_values' => [], 'is_active' => true],
            ],
        ])->assertSessionHasNoErrors();

        $parent = Product::query()->whereNull('parent_id')->sole();
        $this->assertSame(['004510001-1', '004510001-2'], $parent->variations()->orderBy('id')->pluck('sku')->all());
    }

    public function test_moving_a_category_renumbers_items_with_four_digits_and_colours_follow(): void
    {
        $root = $this->category('00001');
        $moved = $this->category('00001001', $root);
        $profile = $this->product('00001001002', $moved, ['pricing_type' => 'weight']);
        $colour = $this->product('00001001002-3', $moved, ['pricing_type' => 'weight', 'parent_id' => $profile->id]);
        $target = $this->category('00002');

        app(ItemTreeService::class)->moveCategory($moved, $target);

        $this->assertSame('00002001', $moved->fresh()->code);
        $this->assertSame('000020010001', $profile->fresh()->sku);
        $this->assertSame('000020010001-3', $colour->fresh()->sku);
    }

    public function test_the_label_prints_the_number_when_the_item_has_no_barcode(): void
    {
        $item = $this->product('004510001');
        $this->assertSame('004510001', $item->label_code);
        $this->assertSame('B-1', $this->product('004510002', null, ['barcode' => 'B-1'])->label_code);

        // بلا رمز لا يُطبع رقم مخترع.
        $this->assertSame('', app(PdfService::class)->generateBarcodeSvg(''));
        $this->assertStringContainsString('<svg', app(PdfService::class)->generateBarcodeSvg($item->label_code));
    }

    public function test_renumber_reports_then_executes_once(): void
    {
        $category = $this->category('00451');
        $group = CategoryFinish::create(['category_id' => $category->id, 'finish_id' => $this->finish('أبيض')->id, 'is_active' => true]);
        $groupWithoutNumber = DB::table((new CategoryFinish)->getTable())->insertGetId(['category_id' => $category->id, 'finish_id' => $this->finish('كريمي')->id, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);

        $kept = $this->product('00451001', $category, ['pricing_type' => 'weight']);
        $random = $this->product('SKU-AB12CD34', $category, ['barcode' => 'MAIN-1']);
        $legacyColour = $this->product('77001', null, ['parent_id' => $kept->id, 'pricing_type' => 'weight', 'category_finish_id' => $group->id]);
        $secondColour = $this->product('77002', null, ['parent_id' => $kept->id, 'pricing_type' => 'weight', 'category_finish_id' => $groupWithoutNumber]);
        $loose = $this->product('SKU-ZZ99YY88');

        $this->artisan('items:renumber')
            ->expectsOutputToContain('Category colours to number: 1')
            ->expectsOutputToContain('Colour items to renumber: 2')
            ->expectsOutputToContain('Items to renumber: 2')
            ->expectsOutputToContain('SKU-AB12CD34 → 004510001')
            ->assertSuccessful();

        $this->assertSame('77001', $legacyColour->fresh()->sku);
        $this->assertSame('SKU-AB12CD34', $random->fresh()->sku);

        $this->artisan('items:renumber', ['--execute' => true])->assertSuccessful();

        $this->assertSame('00451001', $kept->fresh()->sku);
        $this->assertSame('004510001', $random->fresh()->sku);
        $this->assertSame('00451001-1', $legacyColour->fresh()->sku);
        $this->assertSame('00451001-2', $secondColour->fresh()->sku);
        $this->assertSame(ItemCode::UNFILED.'0001', $loose->fresh()->sku);
        $this->assertSame(2, (int) DB::table((new CategoryFinish)->getTable())->where('id', $groupWithoutNumber)->value('number'));
        $this->assertSame(['77001'], ProductBarcode::query()->where('product_id', $legacyColour->id)->pluck('barcode')->all());
        $this->assertSame(['SKU-AB12CD34'], ProductBarcode::query()->where('product_id', $random->id)->pluck('barcode')->all());

        // التشغيل الثاني لا يغيّر شيئاً.
        $before = Product::withTrashed()->orderBy('id')->pluck('sku', 'id')->all();
        $this->artisan('items:renumber', ['--execute' => true])
            ->expectsOutputToContain('Colour items to renumber: 0')
            ->expectsOutputToContain('Items to renumber: 0')
            ->assertSuccessful();
        $this->assertSame($before, Product::withTrashed()->orderBy('id')->pluck('sku', 'id')->all());
        $this->assertSame(4, ProductBarcode::query()->count());
    }

    /**
     * البطاقة كما تُفتح.
     *
     * @return array<string, mixed>
     */
    private function state(int $productId): array
    {
        $state = $this->getJson(route('products.tree.items.edit', $productId))->assertOk()->json('product');
        unset($state['id'], $state['images'], $state['gallery_images'], $state['attributes']);

        return [...$state, 'removed_image' => [], 'removed_gallery' => []];
    }
}
