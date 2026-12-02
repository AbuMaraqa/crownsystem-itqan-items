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
 * بحث الصنف في المستندات بالاسم مرة واحدة: الاسم المتكرر عند عدة شركات سطر واحد، ثم تُختار
 * الشركة (تصنيف الصنف تحت التصنيف الأعلى)، ثم اللون.
 */
class ItemsGridNameSearchTest extends TestCase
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

        $permission = Permission::findOrCreate('Sales Quotation Create', 'web');
        $user = User::factory()->create();
        $user->givePermissionTo($permission);
        $this->actingAs($user);
    }

    private function category(string $name, ?Category $parent = null): Category
    {
        $category = Category::create(['slug' => 'cat-'.Str::lower(Str::random(8)), 'status' => 1, 'pricing_type' => 'weight', 'parent_id' => $parent?->id]);
        $category->translateOrNew('ar')->name = $name;
        $category->save();

        return $category;
    }

    private function product(string $name, Category $category, array $attributes = []): Product
    {
        $product = new Product(['slug' => 'p-'.Str::lower(Str::random(8)), 'base_price' => 0, 'pricing_type' => 'weight', ...$attributes]);
        $product->save();
        $product->translateOrNew('ar')->name = $name;
        $product->save();
        $product->categories()->attach($category->id);

        return $product;
    }

    private function colour(Product $profile, Category $groupCategory, string $name, array $attributes = []): Product
    {
        $finish = Finish::query()->where('name', $name)->first() ?? Finish::create(['name' => $name, 'is_active' => true]);
        $group = CategoryFinish::query()->where('category_id', $groupCategory->id)->where('finish_id', $finish->id)->first()
            ?? CategoryFinish::create(['category_id' => $groupCategory->id, 'finish_id' => $finish->id, 'is_active' => true]);

        $colour = new Product(['slug' => 'p-'.Str::lower(Str::random(8)), 'base_price' => 0, 'pricing_type' => 'weight', 'parent_id' => $profile->id, 'finish_id' => $finish->id, 'category_finish_id' => $group->id, ...$attributes]);
        $colour->save();
        $colour->translateOrNew('ar')->name = $profile->translate('ar')->name.' - '.$name;
        $colour->save();

        return $colour;
    }

    private function reindex(): void
    {
        app(ItemsSearchIndex::class)->flush();
    }

    /**
     * «سنة منخل K3400» عند الوبين (رال وايرون) وعند سبير (رال 9005).
     *
     * @return array{alpine: Category, sapir: Category, a: Product, b: Product, ral: Product, iron: Product, ral9005: Product}
     */
    private function catalogue(): array
    {
        $alpine = $this->category('الوبين', $this->aluminium);
        $sapir = $this->category('سبير', $this->aluminium);
        $a = $this->product('سنة منخل K3400', $alpine, ['sku' => '004510100122']);
        $b = $this->product('سنة منخل K3400', $sapir, ['sku' => '004510290104']);
        $ral = $this->colour($a, $alpine, 'رال', ['sku' => '00007137']);
        $iron = $this->colour($a, $alpine, 'ايرون', ['sku' => '00006137']);
        $ral9005 = $this->colour($b, $sapir, 'رال 9005', ['sku' => '000760137']);
        $this->reindex();

        return ['alpine' => $alpine, 'sapir' => $sapir, 'a' => $a, 'b' => $b, 'ral' => $ral, 'iron' => $iron, 'ral9005' => $ral9005];
    }

    /**
     * نتائج الاصناف فقط (بلا التصنيفات ومجموعات السعر).
     *
     * @return list<array<string, mixed>>
     */
    private function search(string $term, ?int $categoryId = null): array
    {
        $rows = $this->getJson(route('accounting.items-grid.products', array_filter(['document' => 'sales-quotation', 'q' => $term, 'category_id' => $categoryId])))->assertOk()->json();

        return array_values(array_filter($rows, fn (array $row) => in_array($row['kind'], ['item', 'name'], true)));
    }

    /** @return array<string, mixed> */
    private function choices(Product $product, string $term = '', ?int $categoryId = null): array
    {
        return $this->getJson(route('accounting.items-grid.choices', array_filter(['document' => 'sales-quotation', 'product_id' => $product->id, 'q' => $term, 'category_id' => $categoryId])))->assertOk()->json();
    }

    /** @return list<string> */
    private function companies(array $choices): array
    {
        $names = array_column($choices['companies'], 'label');
        sort($names);

        return $names;
    }

    public function test_a_name_in_many_companies_is_one_result(): void
    {
        $c = $this->catalogue();

        $results = $this->search('سنة منخل');

        $this->assertCount(1, $results);
        $this->assertSame('name', $results[0]['kind']);
        $this->assertSame('سنة منخل K3400', $results[0]['label']);
        $this->assertContains($results[0]['id'], [$c['a']->id, $c['b']->id]);
        $this->assertSame(2, $results[0]['companies']);
    }

    public function test_choosing_the_name_offers_its_companies_then_their_colours(): void
    {
        $c = $this->catalogue();

        $data = $this->choices($c['b']);
        $this->assertSame('سنة منخل K3400', $data['label']);
        $this->assertSame(['الوبين', 'سبير'], $this->companies($data));
        $this->assertNull($data['company']);

        $alpine = collect($data['companies'])->firstWhere('label', 'الوبين')['items'];
        $this->assertEqualsCanonicalizing([$c['ral']->id, $c['iron']->id], array_column($alpine, 'id'));
        $this->assertEqualsCanonicalizing(['رال', 'ايرون'], array_column($alpine, 'colour'));
        $this->assertSame(['item', 'item'], array_column($alpine, 'kind'));
        // التسمية الكاملة هي ما يُكتب في السطر بعد الاختيار، كالسابق.
        $this->assertContains('00007137 - سنة منخل K3400 - رال', array_column($alpine, 'label'));
        $this->assertContains('00007137', array_column($alpine, 'code'));
    }

    public function test_a_company_written_in_the_search_is_chosen_already(): void
    {
        $c = $this->catalogue();

        foreach (['سبير', 'الوبين'] as $name) {
            $data = $this->choices($c['a'], 'سنة منخل '.$name);
            $this->assertNotNull($data['company']);
            $this->assertSame($name, $data['companies'][$data['company']]['label']);
        }
    }

    public function test_the_longer_company_name_wins_and_the_item_name_is_not_a_company(): void
    {
        $a = $this->product('يد كليل', $this->category('كليل', $this->aluminium));
        $this->product('يد كليل', $this->category('كليل سيستم', $this->aluminium));
        $this->reindex();

        // «كليل» هنا من اسم الصنف نفسه، فلا تختار شركة.
        $this->assertNull($this->choices($a, 'يد كليل')['company']);

        $data = $this->choices($a, 'يد كليل كليل سيستم');
        $this->assertNotNull($data['company']);
        $this->assertSame('كليل سيستم', $data['companies'][$data['company']]['label']);
    }

    public function test_the_company_is_the_category_under_the_top_one(): void
    {
        $gold = $this->category('الوم جولد', $this->aluminium);
        $a = $this->product('زاوية 3', $this->category('دهان جولد', $gold));
        $this->product('زاوية 3', $this->category('نابكو', $this->aluminium));
        $this->reindex();

        $this->assertSame(['الوم جولد', 'نابكو'], $this->companies($this->choices($a)));
    }

    public function test_a_single_choice_stays_a_direct_item(): void
    {
        $handle = $this->product('مقبض', $this->category('الوبين', $this->aluminium), ['sku' => '900', 'pricing_type' => 'simple']);
        $this->reindex();

        $this->assertSame([['item', $handle->id, '900 - مقبض']], array_map(fn ($row) => [$row['kind'], $row['id'], $row['label']], $this->search('مقبض')));
    }

    public function test_an_item_of_one_company_with_colours_asks_for_the_colour_only(): void
    {
        $alpine = $this->category('الوبين', $this->aluminium);
        $profile = $this->product('حلق 45', $alpine);
        $this->colour($profile, $alpine, 'رال');
        $this->colour($profile, $alpine, 'ايرون');
        $this->reindex();

        $results = $this->search('حلق');
        $this->assertSame(['name'], array_column($results, 'kind'));
        $this->assertSame(1, $results[0]['companies']);
        $this->assertCount(1, $this->choices($profile)['companies']);
    }

    public function test_a_code_finds_its_own_item_not_the_name(): void
    {
        $c = $this->catalogue();

        $results = $this->search('004510290104');

        $this->assertSame(['item'], array_column($results, 'kind'));
        $this->assertSame([$c['ral9005']->id], array_column($results, 'id'));
    }

    public function test_inside_a_category_row_only_its_items_are_offered(): void
    {
        $c = $this->catalogue();

        $this->assertSame([$c['ral9005']->id], array_column($this->search('سنة منخل', $c['sapir']->id), 'id'));
        $this->assertSame(['الوبين'], $this->companies($this->choices($c['a'], '', $c['alpine']->id)));
    }

    public function test_hidden_items_and_colours_are_not_offered(): void
    {
        $c = $this->catalogue();
        $c['iron']->update(['is_active' => 0]);
        $c['b']->update(['is_active' => 0]);

        $data = $this->choices($c['a']);

        $this->assertSame(['الوبين'], $this->companies($data));
        $this->assertSame([$c['ral']->id], array_column($data['companies'][0]['items'], 'id'));
    }
}
