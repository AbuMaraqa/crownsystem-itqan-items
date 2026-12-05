<?php

namespace Modules\Accounting\tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Modules\Core\Entities\User;
use Modules\Items\Entities\Category;
use Modules\Items\Entities\Product;
use Modules\Items\Support\Search\ItemsSearchIndex;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * بحث الصنف بالكمية في المستندات بالاسم مرة واحدة: الاسم المتكرر عند عدة شركات سطر واحد، ثم تُختار
 * الشركة (تصنيف الصنف تحت التصنيف الأعلى). صنف الوزن في ColourFirstSearchTest.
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
        $product = new Product(['slug' => 'p-'.Str::lower(Str::random(8)), 'base_price' => 0, 'pricing_type' => 'simple', ...$attributes]);
        $product->save();
        $product->translateOrNew('ar')->name = $name;
        $product->save();
        $product->categories()->attach($category->id);

        return $product;
    }

    private function reindex(): void
    {
        app(ItemsSearchIndex::class)->flush();
    }

    /**
     * «مقبض K3400» عند الوبين وعند سبير.
     *
     * @return array{alpine: Category, sapir: Category, a: Product, b: Product}
     */
    private function catalogue(): array
    {
        $alpine = $this->category('الوبين', $this->aluminium);
        $sapir = $this->category('سبير', $this->aluminium);
        $a = $this->product('مقبض K3400', $alpine, ['sku' => '004510100122']);
        $b = $this->product('مقبض K3400', $sapir, ['sku' => '004510290104']);
        $this->reindex();

        return ['alpine' => $alpine, 'sapir' => $sapir, 'a' => $a, 'b' => $b];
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

        $results = $this->search('مقبض');

        $this->assertCount(1, $results);
        $this->assertSame('name', $results[0]['kind']);
        $this->assertSame('مقبض K3400', $results[0]['label']);
        $this->assertContains($results[0]['id'], [$c['a']->id, $c['b']->id]);
        $this->assertSame(2, $results[0]['companies']);
    }

    public function test_choosing_the_name_offers_its_companies_and_their_items(): void
    {
        $c = $this->catalogue();

        $data = $this->choices($c['b']);
        $this->assertSame('مقبض K3400', $data['label']);
        $this->assertSame(['الوبين', 'سبير'], $this->companies($data));
        $this->assertNull($data['company']);

        $alpine = collect($data['companies'])->firstWhere('label', 'الوبين')['items'];
        $this->assertSame([$c['a']->id], array_column($alpine, 'id'));
        $this->assertSame(['item'], array_column($alpine, 'kind'));
        // التسمية الكاملة هي ما يُكتب في السطر بعد الاختيار.
        $this->assertSame(['004510100122 - مقبض K3400'], array_column($alpine, 'label'));
    }

    public function test_a_company_written_in_the_search_is_chosen_already(): void
    {
        $c = $this->catalogue();

        foreach (['سبير', 'الوبين'] as $name) {
            $data = $this->choices($c['a'], 'مقبض '.$name);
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

    public function test_a_code_finds_its_own_item_not_the_name(): void
    {
        $c = $this->catalogue();

        $results = $this->search('004510290104');

        $this->assertSame(['item'], array_column($results, 'kind'));
        $this->assertSame([$c['b']->id], array_column($results, 'id'));
    }

    public function test_inside_a_category_row_only_its_items_are_offered(): void
    {
        $c = $this->catalogue();

        $this->assertSame([$c['b']->id], array_column($this->search('مقبض', $c['sapir']->id), 'id'));
        $this->assertSame(['الوبين'], $this->companies($this->choices($c['a'], '', $c['alpine']->id)));
    }

    public function test_hidden_items_are_not_offered(): void
    {
        $c = $this->catalogue();
        $c['b']->update(['is_active' => 0]);

        $data = $this->choices($c['a']);

        $this->assertSame(['الوبين'], $this->companies($data));
        $this->assertSame([$c['a']->id], array_column($data['companies'][0]['items'], 'id'));
    }
}
