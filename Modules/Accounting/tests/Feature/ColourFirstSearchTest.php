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
use Modules\Items\Support\ItemSearch;
use Modules\Items\Support\PriceGroupSearch;
use Modules\Items\Support\Search\ItemsSearchIndex;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * طريقة البحث في كل النظام: اللون او رقمه يعرض كل التصنيفات التي فيها، ثم الأصناف الفرعية للتصنيف
 * المختار فقط، والصنف بالكمية مباشرة. (ItemSearch)
 */
class ColourFirstSearchTest extends TestCase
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
        $user->givePermissionTo([
            Permission::findOrCreate('Sales Quotation Create', 'web'),
            Permission::findOrCreate('Stock Transfer View List', 'web'),
        ]);
        $this->actingAs($user);
    }

    private function category(string $name, ?Category $parent = null, array $attributes = []): Category
    {
        $category = Category::create(['slug' => 'cat-'.Str::lower(Str::random(8)), 'status' => 1, 'pricing_type' => 'weight', 'parent_id' => $parent?->id, ...$attributes]);
        $category->translateOrNew('ar')->name = $name;
        $category->save();

        return $category;
    }

    private function group(Category $category, string $colour, array $finish = [], array $group = []): CategoryFinish
    {
        $record = Finish::query()->where('name', $colour)->first() ?? Finish::create(['name' => $colour, 'is_active' => true, ...$finish]);

        return CategoryFinish::create(['category_id' => $category->id, 'finish_id' => $record->id, 'is_active' => true, ...$group]);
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

    /** مقطع وله لون واحد في المجموعة. */
    private function profile(string $name, CategoryFinish $group, array $colour = [], array $profile = []): Product
    {
        $parent = $this->product($name, $group->category, $profile);

        return $this->product($name.' - '.$group->finish->name, $group->category, ['parent_id' => $parent->id, 'finish_id' => $group->finish_id, 'category_finish_id' => $group->id, ...$colour]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function search(string $term, ?int $categoryId = null): array
    {
        app(ItemsSearchIndex::class)->flush();

        return $this->getJson(route('accounting.items-grid.products', array_filter(['document' => 'sales-quotation', 'q' => $term, 'category_id' => $categoryId])))->assertOk()->json();
    }

    /** @return list<string> */
    private function groupsFor(string $term, ?int $categoryId = null): array
    {
        return collect($this->search($term, $categoryId))->where('kind', 'group')->pluck('label')->values()->all();
    }

    public function test_a_colour_shows_every_category_that_has_it(): void
    {
        $labels = [];

        foreach (range(10, 21) as $number) {
            $category = $this->category('شركة '.$number, $this->aluminium);
            $this->profile('مقطع '.$number, $this->group($category, 'كريم'));
            $labels[] = 'شركة '.$number.' — كريم';
        }

        $this->profile('مقطع ابيض', $this->group($this->category('كليل', $this->aluminium), 'أبيض'));

        $this->assertSame($labels, $this->groupsFor('كريم'));
        $this->assertSame(1, collect($this->search('كريم'))->firstWhere('kind', 'group')['items']);
    }

    public function test_a_colour_is_found_by_its_number_its_itqan_number_and_its_paint_number(): void
    {
        $alpine = $this->category('الوبين', $this->aluminium);
        $klil = $this->category('كليل', $this->aluminium);
        $this->profile('زاوية', $this->group($alpine, 'رال 7016', ['code' => '045'], ['legacy_code' => '00311']));
        $this->profile('حلق', $this->group($klil, 'رال 7016'));
        $this->profile('درفة', $this->group($klil, 'متسبي 20/30'));
        $this->profile('جسر', $this->group($klil, 'رال 17016'));

        $this->assertSame(['الوبين — رال 7016', 'كليل — رال 7016'], $this->groupsFor('7016'));
        $this->assertSame(['الوبين — رال 7016', 'كليل — رال 7016'], $this->groupsFor('045'));
        $this->assertSame(['الوبين — رال 7016'], $this->groupsFor('00311'));
        $this->assertSame(['كليل — متسبي 20/30'], $this->groupsFor('2030'));
        $this->assertSame(['كليل — رال 7016'], $this->groupsFor('كليل 7016'));
        $this->assertSame([], $this->groupsFor('16'));
    }

    public function test_a_category_shows_its_colours_and_the_top_category_shows_all_under_it(): void
    {
        $alpine = $this->category('الوبين', $this->aluminium);
        $this->profile('زاوية', $this->group($alpine, 'كريم'));
        $this->profile('حلق', $this->group($alpine, 'أبيض'));
        $this->profile('درفة', $this->group($this->category('كليل', $this->aluminium), 'كريم'));

        $this->assertSame(['الوبين — أبيض', 'الوبين — كريم'], $this->groupsFor('الوبين'));
        $this->assertSame(['الوبين — كريم', 'كليل — كريم'], $this->groupsFor('المنيوم كريم'));
        // تصنيف الوزن لا يُختار وحده: يُختار لونه.
        $this->assertSame([], collect($this->search('الوبين'))->where('kind', 'category')->all());
    }

    public function test_what_cannot_be_picked_is_not_offered(): void
    {
        $alpine = $this->category('الوبين', $this->aluminium);
        $this->group($alpine, 'كريم');
        $this->profile('زاوية', $this->group($this->category('كليل', $this->aluminium), 'كريم'), ['is_active' => 0]);
        $this->profile('حلق', $this->group($this->category('قديم', $this->aluminium, ['status' => 0]), 'كريم'));

        $this->assertSame([], $this->groupsFor('كريم'));
        // فلاتر الارصدة والجرد تعرضها: قد يكون لها رصيد.
        $this->assertCount(3, PriceGroupSearch::options('كريم', 40));
    }

    public function test_a_weight_item_is_not_searched_by_name_but_a_quantity_item_is(): void
    {
        $alpine = $this->category('الوبين', $this->aluminium);
        $this->profile('سنة منخل K3400', $this->group($alpine, 'كريم'));
        $handle = $this->product('مقبض منخل', $alpine, ['pricing_type' => 'simple']);

        $this->assertSame([['item', $handle->id]], array_map(fn (array $row) => [$row['kind'], $row['id']], $this->search('منخل')));
        $this->assertSame([], $this->search('سنة منخل K3400'));
    }

    public function test_a_weight_item_outside_any_group_is_still_reachable(): void
    {
        $bulk = $this->product('خردة المنيوم', $this->category('خردة'), ['weight_per_meter' => 0, 'length' => 0]);

        $this->assertContains($bulk->id, collect($this->search('خردة'))->where('kind', 'item')->pluck('id')->all());
    }

    public function test_a_whole_code_or_barcode_opens_its_item(): void
    {
        $alpine = $this->category('الوبين', $this->aluminium);
        $group = $this->group($alpine, 'كريم');
        $colour = $this->profile('زاوية', $group, ['sku' => '00007137', 'barcode' => '7290001112223'], ['sku' => '004510100122']);

        foreach (['00007137', '7290001112223', '004510100122'] as $code) {
            $results = $this->search($code);
            $this->assertSame([['item', $colour->id, 'الوبين — كريم']], array_map(fn (array $row) => [$row['kind'], $row['id'], $row['group_label']], $results), $code);
        }
    }

    public function test_inside_a_group_all_its_sub_items_are_searched_by_name_code_or_barcode(): void
    {
        $alpine = $this->category('الوبين', $this->aluminium);
        $group = $this->group($alpine, 'كريم');
        $ids = [];

        foreach (range(101, 130) as $number) {
            $ids[] = $this->profile('مقطع '.$number, $group, ['sku' => '9'.$number, 'barcode' => 'BC-'.$number])->id;
        }

        $this->profile('مقطع 101', $this->group($alpine, 'أبيض'));
        $find = fn (string $term): array => array_column($this->getJson(route('accounting.items-grid.piece-outputs', ['document' => 'sales-quotation', 'group_id' => $group->id, 'q' => $term]))->assertOk()->json(), 'id');

        $this->assertSame($ids, $find(''));
        $this->assertSame([$ids[0]], $find('مقطع 101'));
        $this->assertSame([$ids[4]], $find('BC-105'));
    }

    public function test_the_colourless_group_shows_its_profiles(): void
    {
        $alpine = $this->category('الوبين', $this->aluminium);
        $group = CategoryFinish::create(['category_id' => $alpine->id, 'finish_id' => Finish::system()->id, 'is_active' => true]);
        $profile = $this->product('سنة منخل CW60', $alpine, ['category_finish_id' => $group->id, 'finish_id' => $group->finish_id]);

        $this->assertSame(['الوبين — بلا لون'], $this->groupsFor('الوبين'));
        $this->assertSame([$profile->id], array_column($this->getJson(route('accounting.items-grid.piece-outputs', ['document' => 'sales-quotation', 'group_id' => $group->id]))->json(), 'id'));
    }

    public function test_inside_a_category_header_its_colours_are_offered(): void
    {
        $alpine = $this->category('الوبين', $this->aluminium);
        $this->profile('زاوية', $this->group($alpine, 'كريم'));
        $this->profile('درفة', $this->group($this->category('خشب'), 'كريم'));
        $handle = $this->product('مقبض', $alpine, ['pricing_type' => 'simple']);

        $this->assertSame(['الوبين — كريم'], $this->groupsFor('كريم', $this->aluminium->id));

        $all = collect($this->search('', $this->aluminium->id));
        $this->assertSame(['الوبين — كريم'], $all->where('kind', 'group')->pluck('label')->values()->all());
        $this->assertSame([$handle->id], $all->where('kind', 'item')->pluck('id')->values()->all());
    }

    public function test_a_single_item_field_opens_the_group_then_its_sub_items(): void
    {
        $alpine = $this->category('الوبين', $this->aluminium);
        $group = $this->group($alpine, 'كريم');
        $colour = $this->profile('زاوية', $group, ['sku' => '00007137']);
        app(ItemsSearchIndex::class)->flush();
        $pick = fn (array $query): array => $this->getJson(route('accounting.inventory.transfers.products', $query))->assertOk()->json();

        $this->assertSame([['value' => 'group-'.$group->id, 'label' => 'الوبين — كريم', 'kind' => 'group', 'group_id' => $group->id, 'items' => 1]], $pick(['q' => 'كريم']));
        $this->assertSame([$colour->id], array_column($pick(['q' => '', 'group_id' => $group->id]), 'value'));
        $this->assertSame([], $pick(['q' => 'لا شيء', 'group_id' => $group->id]));
        $this->assertSame([], $pick(['q' => 'زاوية']));

        $coded = $pick(['q' => '00007137']);
        $this->assertSame([[$colour->id, true]], array_map(fn (array $row) => [$row['value'], $row['exact']], $coded));
        $this->assertSame([], ItemSearch::picker(''));
    }
}
