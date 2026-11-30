<?php

namespace Modules\Core\tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Modules\Accounting\Entities\SalesOrder;
use Modules\Accounting\Enums\SalesOrderStatus;
use Modules\Core\Entities\Currency;
use Modules\Core\Entities\User;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * تقويم النظام: الصفحة بصلاحيتها، وكل مصدر تواريخ بصلاحية مستنده فقط.
 */
class CalendarPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class]);
    }

    private function userWith(array $permissions): User
    {
        foreach ($permissions as $name) {
            Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $user = User::factory()->create();
        $user->givePermissionTo($permissions);

        return $user;
    }

    public function test_the_page_and_its_events_need_the_calendar_permission(): void
    {
        $this->actingAs($this->userWith(['Sales Order View List']));

        $this->get(route('calendar.index'))->assertForbidden();
        $this->getJson(route('calendar.events', ['start' => '2026-11-01', 'end' => '2026-12-01']))->assertForbidden();
    }

    public function test_the_page_sends_only_the_types_of_permitted_sources(): void
    {
        $this->actingAs($this->userWith(['Calendar View List', 'Sales Order View List', 'Cheque View List']))
            ->get(route('calendar.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Core/Calendar/Index')
                ->where('calendar.url', route('calendar.events'))
                ->where('calendar.types', fn ($types) => collect($types)->pluck('key')->sort()->values()->all() === [
                    'cheque_incoming', 'cheque_outgoing', 'sales_order_delivery', 'sales_order_ready',
                ])
                ->etc());
    }

    public function test_without_any_source_the_page_has_no_calendar(): void
    {
        $this->actingAs($this->userWith(['Calendar View List']))
            ->get(route('calendar.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('calendar', null)->etc());
    }

    public function test_events_come_from_permitted_sources_within_the_range(): void
    {
        $currency = Currency::create([
            'code' => 'ILS', 'symbol' => '₪', 'symbol_position' => 'before', 'decimal_places' => 2,
            'exchange_rate' => 1, 'is_active' => true, 'is_default' => true,
        ]);
        $order = SalesOrder::create([
            'reference_no' => 'SO-CAL-1', 'order_date' => '2026-11-01', 'currency_id' => $currency->id, 'exchange_rate' => 1,
            'status' => SalesOrderStatus::CONFIRMED->value(),
            'ready_by_date' => '2026-11-10',
            'expected_delivery_date' => '2027-01-15',
        ]);
        // ملغاة: لا تظهر.
        SalesOrder::create([
            'reference_no' => 'SO-CAL-2', 'order_date' => '2026-11-01', 'currency_id' => $currency->id, 'exchange_rate' => 1,
            'status' => SalesOrderStatus::CANCELLED->value(), 'ready_by_date' => '2026-11-12',
        ]);

        $this->actingAs($this->userWith(['Calendar View List']));
        $this->getJson(route('calendar.events', ['start' => '2026-11-01', 'end' => '2026-12-01']))
            ->assertOk()
            ->assertJsonPath('data', []);

        $this->actingAs($this->userWith(['Calendar View List', 'Sales Order View List']));
        $this->getJson(route('calendar.events', ['start' => '2026-11-01', 'end' => '2026-12-01']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'sales_order_ready')
            ->assertJsonPath('data.0.date', '2026-11-10')
            ->assertJsonPath('data.0.reference', $order->reference_no);
    }

    public function test_a_wrong_or_too_long_range_is_refused(): void
    {
        $this->actingAs($this->userWith(['Calendar View List']));

        $this->getJson(route('calendar.events', ['start' => '2026-12-01', 'end' => '2026-11-01']))->assertUnprocessable();
        $this->getJson(route('calendar.events', ['start' => '2026-01-01', 'end' => '2026-12-31']))->assertUnprocessable();
    }
}
