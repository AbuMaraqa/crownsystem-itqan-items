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
use Modules\Items\Support\CategoryColours;
use Modules\Items\Support\Search\ItemsSearchIndex;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * رقم اللون في التصنيف تابع لرقم التصنيف: ألوان التصنيف 00448 هي 00448-1، 00448-2 ...
 * يُكتب في البحث بالشرطة او بدونها (004481) فيظهر ذلك اللون مباشرة.
 */
class ColourNumberSearchTest extends TestCase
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

    private function category(string $name, ?Category $parent = null): Category
    {
        $category = Category::create(['slug' => 'cat-'.Str::lower(Str::random(8)), 'status' => 1, 'pricing_type' => 'weight', 'parent_id' => $parent?->id]);
        $category->translateOrNew('ar')->name = $name;
        $category->save();

        return $category->fresh();
    }

    /** لون في التصنيف، وعليه مقطع ليكون قابلاً للاختيار في البحث. */
    private function colour(Category $category, string $name): CategoryFinish
    {
        $finish = Finish::query()->where('name', $name)->first() ?? Finish::create(['name' => $name, 'is_active' => true]);
        $group = CategoryFinish::create(['category_id' => $category->id, 'finish_id' => $finish->id, 'is_active' => true]);

        $profile = $this->product('مقطع '.$name, $category);
        $this->product('مقطع '.$name.' - '.$name, $category, ['parent_id' => $profile->id, 'finish_id' => $finish->id, 'category_finish_id' => $group->id]);

        return $group->fresh();
    }

    private function product(string $name, Category $category, array $attributes = []): Product
    {
        $product = new Product(['slug' => 'p-'.Str::lower(Str::random(8)), 'base_price' => 0, 'pricing_type' => 'weight', 'weight_per_meter' => 1, 'length' => 6, ...$attributes]);
        $product->save();
        $product->translateOrNew('ar')->name = $name;
        $product->save();
        $product->categories()->attach($category->id);

        return $product;
    }

    /** @return list<array<string, mixed>> */
    private function groupResults(string $term): array
    {
        app(ItemsSearchIndex::class)->flush();

        return collect($this->getJson(route('accounting.items-grid.products', ['document' => 'sales-quotation', 'q' => $term]))->assertOk()->json())
            ->where('kind', 'group')
            ->values()
            ->all();
    }

    public function test_the_colours_of_a_category_are_numbered_after_its_number(): void
    {
        $alpine = $this->category('الوبين', $this->aluminium);
        $klil = $this->category('كليل', $this->aluminium);

        $cream = $this->colour($alpine, 'كريم');
        $white = $this->colour($alpine, 'أبيض');
        $klilCream = $this->colour($klil, 'كريم');

        $this->assertSame([1, 2, 1], [$cream->number, $white->number, $klilCream->number]);
        $this->assertSame($alpine->code.'-1', $cream->code());
        $this->assertSame($alpine->code.'-2', $white->code());
        $this->assertSame($klil->code.'-1', $klilCream->code());
    }

    public function test_a_removed_colour_number_is_not_given_again(): void
    {
        $alpine = $this->category('الوبين', $this->aluminium);
        $this->colour($alpine, 'كريم');
        $white = $this->colour($alpine, 'أبيض');
        $white->prices()->delete();
        Product::query()->where('category_finish_id', $white->id)->delete();
        $white->delete();

        $this->assertSame(3, $this->colour($alpine, 'ميش')->number);
    }

    public function test_the_colour_number_finds_that_colour_with_or_without_the_dash(): void
    {
        $alpine = $this->category('الوبين', $this->aluminium);
        $this->colour($alpine, 'كريم');
        $white = $this->colour($alpine, 'أبيض');
        $this->colour($this->category('كليل', $this->aluminium), 'أبيض');

        foreach ([$alpine->code.'-2', $alpine->code.'2'] as $term) {
            $results = $this->groupResults($term);

            $this->assertSame($white->id, $results[0]['id'] ?? null, $term);
            $this->assertSame([$white->id], collect($results)->pluck('id')->all(), $term);
            // الرقم يظهر بجانب اللون في نتيجة البحث.
            $this->assertSame($alpine->code.'-2', $results[0]['code']);
        }
    }

    public function test_the_category_page_shows_each_colour_number(): void
    {
        $alpine = $this->category('الوبين', $this->aluminium);
        $this->colour($alpine, 'كريم');

        $this->assertSame([$alpine->code.'-1'], array_column(CategoryColours::forCategory($alpine), 'code'));
    }
}
