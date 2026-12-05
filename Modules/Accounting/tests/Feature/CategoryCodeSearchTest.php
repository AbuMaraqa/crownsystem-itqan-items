<?php

namespace Modules\Accounting\tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Modules\Core\Entities\User;
use Modules\Items\Entities\Category;
use Modules\Items\Entities\CategoryFinish;
use Modules\Items\Entities\Finish;
use Modules\Items\Entities\Product;
use Modules\Items\Support\Search\ItemsSearchIndex;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * رقم التصنيف التلقائي (رقم الشجرة، مثل 00451010) في البحث: يعرض ألوان التصنيف مباشرة، ورقم
 * التصنيف الأعلى (00451) يعرض ألوان كل ما تحته. والتصنيف بالكمية يظهر برقمه كذلك.
 */
class CategoryCodeSearchTest extends TestCase
{
    use RefreshDatabase;

    private Category $aluminium;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class]);
        app()->setLocale('ar');
        config(['broadcasting.default' => 'null']);

        $this->aluminium = $this->category('ألمنيوم');

        $user = User::factory()->create();
        $user->givePermissionTo(Permission::findOrCreate('Sales Quotation Create', 'web'));
        $this->actingAs($user);
    }

    private function category(string $name, ?Category $parent = null, string $pricing = 'weight'): Category
    {
        $category = Category::create(['slug' => 'cat-'.Str::lower(Str::random(8)), 'status' => 1, 'pricing_type' => $pricing, 'parent_id' => $parent?->id]);
        $category->translateOrNew('ar')->name = $name;
        $category->save();

        return $category->fresh();
    }

    /** مقطع بلون في مجموعة التصنيف × اللون. */
    private function colour(Category $category, string $colour): CategoryFinish
    {
        $finish = Finish::query()->where('name', $colour)->first() ?? Finish::create(['name' => $colour, 'is_active' => true]);
        $group = CategoryFinish::create(['category_id' => $category->id, 'finish_id' => $finish->id, 'is_active' => true]);
        $profile = $this->product('مقطع '.$colour, $category);
        $this->product('مقطع '.$colour.' - '.$colour, $category, ['parent_id' => $profile->id, 'finish_id' => $finish->id, 'category_finish_id' => $group->id]);

        return $group;
    }

    private function product(string $name, Category $category, array $attributes = []): Product
    {
        $product = new Product(['slug' => 'p-'.Str::lower(Str::random(8)), 'base_price' => 0, 'pricing_type' => $category->pricing_type, 'weight_per_meter' => 1, 'length' => 6, ...$attributes]);
        $product->save();
        $product->translateOrNew('ar')->name = $name;
        $product->save();
        $product->categories()->attach($category->id);

        return $product;
    }

    /** @return list<array<string, mixed>> */
    private function search(string $term): array
    {
        app(ItemsSearchIndex::class)->flush();

        return $this->getJson(route('accounting.items-grid.products', ['document' => 'sales-quotation', 'q' => $term]))->assertOk()->json();
    }

    /** @return list<string> */
    private function groupLabels(string $term): array
    {
        return collect($this->search($term))->where('kind', 'group')->pluck('label')->sort()->values()->all();
    }

    public function test_the_category_number_shows_its_colours(): void
    {
        $alpine = $this->category('الوبين', $this->aluminium);
        $this->colour($alpine, 'كريم');
        $this->colour($alpine, 'أبيض');
        $this->colour($this->category('كليل', $this->aluminium), 'كريم');

        $this->assertNotEmpty($alpine->code);
        $this->assertSame(['الوبين — أبيض', 'الوبين — كريم'], $this->groupLabels($alpine->code));
    }

    public function test_the_top_category_number_shows_the_colours_of_all_under_it(): void
    {
        $this->colour($this->category('الوبين', $this->aluminium), 'كريم');
        $this->colour($this->category('كليل', $this->aluminium), 'أبيض');
        $this->colour($this->category('كوشوك بالوزن'), 'اسود');

        $this->assertSame(['الوبين — كريم', 'كليل — أبيض'], $this->groupLabels($this->aluminium->fresh()->code));
    }

    public function test_a_part_of_a_number_inside_another_number_finds_nothing(): void
    {
        $alpine = $this->category('الوبين', $this->aluminium);
        $this->colour($alpine, 'كريم');

        // اخر ارقام رقم التصنيف ليست رقماً له.
        $this->assertSame([], $this->groupLabels(substr($alpine->code, -3)));
    }

    public function test_a_quantity_category_is_found_by_its_number(): void
    {
        $parts = $this->category('قطع', null, 'simple');
        $alpineParts = $this->category('قطع الوبين', $parts, 'simple');
        $this->product('مقبض', $alpineParts);

        $categories = collect($this->search($alpineParts->code))->where('kind', 'category');

        $this->assertSame([$alpineParts->id], $categories->pluck('id')->all());
    }
}
