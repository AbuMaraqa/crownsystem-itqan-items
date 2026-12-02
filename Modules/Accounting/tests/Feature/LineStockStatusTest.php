<?php

namespace Modules\Accounting\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Modules\Accounting\Support\LineStockStatus;
use Modules\Core\Entities\User;
use Modules\Items\Entities\Product;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * لون صف الصنف في المستندات من حدوده (LineStockStatus).
 */
class LineStockStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class]);
        Permission::findOrCreate('Stock View List', 'web');
    }

    private function product(array $attributes = []): Product
    {
        $product = new Product([
            'slug' => 'p-'.Str::random(8), 'sku' => 'S-'.Str::random(6), 'base_price' => 10, 'pricing_type' => 'simple',
            'max_limit' => 20, 'min_limit_1' => 5, 'min_limit_2' => 2, ...$attributes,
        ]);
        $product->save();

        return $product;
    }

    public static function quantities(): array
    {
        return [
            'out' => [0, 'danger'],
            'at min 2' => [2, 'stock-min-2'],
            'at min 1' => [5, 'stock-min-1'],
            'normal' => [10, null],
            'at max' => [20, 'info'],
            'above max' => [21, 'info'],
        ];
    }

    #[DataProvider('quantities')]
    public function test_the_tone_follows_the_limits(float $quantity, ?string $tone): void
    {
        $this->assertSame($tone, LineStockStatus::of($this->product(), $quantity)['tone'] ?? null);
    }

    public function test_an_unmonitored_item_and_a_kg_item_have_no_status(): void
    {
        $this->assertNull(LineStockStatus::of($this->product(['max_limit' => 0, 'min_limit_1' => 0, 'min_limit_2' => 0]), 0));
        $this->assertNull(LineStockStatus::of($this->product(['pricing_type' => 'weight']), 0));
    }

    public function test_the_endpoint_answers_the_items_that_reached_a_limit_to_who_sees_stock(): void
    {
        $out = $this->product();
        $unmonitored = $this->product(['max_limit' => 0, 'min_limit_1' => 0, 'min_limit_2' => 0]);
        $url = route('accounting.inventory.stock.line-statuses');
        $body = ['ids' => [$out->id, $unmonitored->id, 999999]];

        $this->actingAs(User::factory()->create())->postJson($url, $body)->assertForbidden();

        $user = User::factory()->create();
        $user->givePermissionTo('Stock View List');
        $answer = $this->actingAs($user)->postJson($url, $body)->assertOk()->json();

        $this->assertSame([$out->id], array_keys($answer));
        $this->assertSame('danger', $answer[$out->id]['tone']);
        $this->postJson($url, ['ids' => []])->assertOk();
    }
}
