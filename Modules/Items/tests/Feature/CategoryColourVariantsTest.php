<?php

namespace Modules\Items\tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Modules\Core\Entities\User;
use Modules\Items\Entities\AttributeValue;
use Modules\Items\Entities\Category;
use Modules\Items\Entities\CategoryFinish;
use Modules\Items\Entities\Finish;
use Modules\Items\Entities\Product;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * كما في الأنظمة العالمية: اللون قيمة في سمة «اللون»، والتصنيف يختار ألوانه، فيصير لكل مقطع في
 * التصنيف متغيّر بكل لون. عند إضافة لون للتصنيف يُنشأ متغيّره لكل مقاطعه إن طُلب ذلك، ولكل لون زر
 * يكمل المقاطع الناقصة.
 */
class CategoryColourVariantsTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class]);
        app()->setLocale('ar');

        foreach (['Category View List', 'Category Update', 'Product Create'] as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $this->category = Category::create(['slug' => 'cat-'.Str::lower(Str::random(8)), 'status' => 1, 'pricing_type' => 'weight']);
        $this->category->translateOrNew('ar')->name = 'الوبين';
        $this->category->save();
    }

    private function signIn(array $permissions = ['Category View List', 'Category Update', 'Product Create']): User
    {
        $user = User::factory()->create();
        $user->givePermissionTo($permissions);
        $this->actingAs($user);

        return $user;
    }

    private function finish(string $name): Finish
    {
        $value = new AttributeValue(['attribute_id' => Finish::colourAttributeId()]);
        $value->translateOrNew('ar')->name = $name;
        $value->save();

        return Finish::create(['name' => $name, 'is_active' => true, 'attribute_value_id' => $value->id]);
    }

    private function profile(string $name, array $attributes = []): Product
    {
        $product = new Product(['slug' => 'p-'.Str::lower(Str::random(8)), 'base_price' => 0, 'pricing_type' => 'weight', 'weight_per_meter' => 1.2, 'length' => 6, 'is_active' => 1, ...$attributes]);
        $product->save();
        $product->translateOrNew('ar')->name = $name;
        $product->save();
        $product->categories()->attach($this->category->id);

        return $product;
    }

    /** @return list<string> */
    private function variantNames(Product $profile): array
    {
        return $profile->variations()->with('translations')->get()->map(fn (Product $variant) => (string) $variant->name)->sort()->values()->all();
    }

    public function test_a_new_colour_creates_its_variant_for_every_profile_of_the_category(): void
    {
        $this->signIn();
        $a = $this->profile('مقطع 4500');
        $b = $this->profile('مقطع 4600');
        $white = $this->finish('أبيض');

        $this->put(route('categories.colours.update', $this->category->id), ['rows' => [['finish_id' => $white->id, 'is_active' => true]], 'create_variants' => true])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $group = CategoryFinish::query()->where('category_id', $this->category->id)->where('finish_id', $white->id)->firstOrFail();

        foreach ([$a, $b] as $profile) {
            $variants = $profile->variations()->get();
            $this->assertCount(1, $variants);
            $this->assertSame($group->id, (int) $variants[0]->category_finish_id);
            $this->assertSame($white->id, (int) $variants[0]->finish_id);
            // تأخذ من المقطع مقاساته، ولها تصنيفه.
            $this->assertEquals(1.2, (float) $variants[0]->weight_per_meter);
            $this->assertSame([$this->category->id], $variants[0]->categories()->pluck((new Category)->getTable().'.id')->map(fn ($id) => (int) $id)->all());
        }

        $this->assertSame(['مقطع 4500 - أبيض'], $this->variantNames($a));
    }

    public function test_without_the_choice_no_variant_is_created(): void
    {
        $this->signIn();
        $a = $this->profile('مقطع 4500');
        $white = $this->finish('أبيض');

        $this->put(route('categories.colours.update', $this->category->id), ['rows' => [['finish_id' => $white->id, 'is_active' => true]], 'create_variants' => false])
            ->assertSessionHasNoErrors();

        $this->assertSame([], $this->variantNames($a));
    }

    public function test_creating_variants_needs_the_product_create_permission(): void
    {
        $this->signIn(['Category View List', 'Category Update']);
        $a = $this->profile('مقطع 4500');
        $white = $this->finish('أبيض');

        $this->put(route('categories.colours.update', $this->category->id), ['rows' => [['finish_id' => $white->id, 'is_active' => true]], 'create_variants' => true])
            ->assertForbidden();

        $this->assertSame([], $this->variantNames($a));
        $this->assertSame(0, CategoryFinish::query()->where('category_id', $this->category->id)->count());
    }

    public function test_the_missing_variants_of_a_colour_are_completed_once(): void
    {
        $this->signIn();
        $a = $this->profile('مقطع 4500');
        $b = $this->profile('مقطع 4600');
        $this->profile('مقطع موقوف', ['is_active' => 0]);
        $white = $this->finish('أبيض');
        $cream = $this->finish('كريم');
        $whiteGroup = CategoryFinish::create(['category_id' => $this->category->id, 'finish_id' => $white->id, 'is_active' => true]);
        $creamGroup = CategoryFinish::create(['category_id' => $this->category->id, 'finish_id' => $cream->id, 'is_active' => true]);
        $existing = Product::create(['slug' => 'p-white-a', 'base_price' => 0, 'pricing_type' => 'weight', 'parent_id' => $a->id, 'category_finish_id' => $whiteGroup->id, 'finish_id' => $white->id, 'is_active' => 0]);

        foreach ([1, 2] as $time) {
            $this->post(route('categories.colours.variants', $this->category->id), ['group_ids' => [$whiteGroup->id]])
                ->assertSessionHasNoErrors()
                ->assertSessionHas('success');
        }

        // المقطع الذي له اللون لا يُكرر ولا يُعاد تفعيل متغيّره؛ والمقطع الموقوف لا يُضاف له.
        $this->assertSame([$existing->id], $a->variations()->pluck('id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(0, (int) $existing->fresh()->is_active);
        $this->assertSame([$whiteGroup->id], $b->variations()->pluck('category_finish_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(0, Product::query()->where('category_finish_id', $creamGroup->id)->count());
    }

    public function test_the_colourless_colour_gets_no_variants(): void
    {
        $this->signIn();
        $a = $this->profile('مقطع 4500');
        $none = CategoryFinish::create(['category_id' => $this->category->id, 'finish_id' => Finish::system()->id, 'is_active' => true]);

        $this->post(route('categories.colours.variants', $this->category->id), ['group_ids' => [$none->id]])->assertSessionHasNoErrors();

        $this->assertSame([], $this->variantNames($a));
    }

    public function test_the_page_shows_how_many_profiles_miss_each_colour(): void
    {
        $this->signIn();
        $a = $this->profile('مقطع 4500');
        $this->profile('مقطع 4600');
        $white = $this->finish('أبيض');
        $group = CategoryFinish::create(['category_id' => $this->category->id, 'finish_id' => $white->id, 'is_active' => true]);
        Product::create(['slug' => 'p-white-a', 'base_price' => 0, 'pricing_type' => 'weight', 'parent_id' => $a->id, 'category_finish_id' => $group->id, 'finish_id' => $white->id]);

        $this->get(route('categories.edit', $this->category->id))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('profiles', 2)
                ->where('colours.0.id', $group->id)
                ->where('colours.0.missing', 1));
    }
}
