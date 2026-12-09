<?php

namespace Modules\Accounting\tests\Feature\Concerns;

use Illuminate\Support\Carbon;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Modules\Accounting\database\seeders\AccountMappingSeeder;
use Modules\Accounting\database\seeders\DefaultChartOfAccountsSeeder;
use Modules\Accounting\Entities\Account;
use Modules\Accounting\Entities\CurrencyExchangeRate;
use Modules\Accounting\Entities\FiscalYear;
use Modules\Accounting\Services\FiscalYearService;
use Modules\Core\Entities\Currency;
use Modules\Core\Entities\User;
use Modules\Core\Settings\GeneralSettings;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * بيئة اختبارات ضوابط الاستاذ العام والنقدية: شيكل عملة اساسية ودولار بسعرين مؤرخين،
 * سنة مالية كاملة بفتراتها الشهرية، الدليل الافتراضي وربط حساباته، زبون ومورد.
 */
trait LedgerControlFixtures
{
    protected Currency $ils;

    protected Currency $usd;

    protected User $admin;

    protected User $customer;

    protected User $supplier;

    protected FiscalYear $year;

    /**
     * @param  list<string>  $permissions
     */
    protected function setUpLedger(array $permissions): void
    {
        Carbon::setTestNow('2026-06-15 10:00:00');

        $this->withoutMiddleware([LocaleSessionRedirect::class, LaravelLocalizationRedirectFilter::class]);
        app()->setLocale('ar');

        foreach ($permissions as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $this->admin = User::factory()->create(['name' => 'المدير']);
        $this->admin->givePermissionTo($permissions);
        $this->actingAs($this->admin);

        $this->ils = Currency::create([
            'code' => 'ILS', 'symbol' => '₪', 'symbol_position' => 'before', 'decimal_places' => 2,
            'exchange_rate' => 1, 'is_active' => true, 'is_default' => true,
        ]);
        $this->usd = Currency::create([
            'code' => 'USD', 'symbol' => '$', 'symbol_position' => 'before', 'decimal_places' => 2,
            'exchange_rate' => 0.27, 'is_active' => true, 'is_default' => false,
        ]);

        $settings = app(GeneralSettings::class);
        $settings->base_currency_id = $this->ils->id;
        $settings->save();

        $this->rate('2026-01-01', 3.5);
        $this->rate('2026-06-10', 3.7);

        $this->year = app(FiscalYearService::class)->create([
            'name' => 'FY 2026',
            'starts_at' => '2026-01-01',
            'ends_at' => '2026-12-31',
            'is_default' => true,
        ]);

        $this->seed(DefaultChartOfAccountsSeeder::class);
        $this->seed(AccountMappingSeeder::class);

        $this->customer = User::factory()->create(['name' => 'زبون']);
        $this->customer->assignRole(Role::findOrCreate('Customer', 'web'));
        $this->supplier = User::factory()->create(['name' => 'مورد']);
        $this->supplier->assignRole(Role::findOrCreate('Supplier', 'web'));
    }

    protected function rate(string $date, float $rate): void
    {
        CurrencyExchangeRate::create([
            'base_currency_id' => $this->ils->id,
            'currency_id' => $this->usd->id,
            'rate_date' => $date,
            'exchange_rate' => $rate,
            'is_active' => true,
        ]);
    }

    protected function account(string $code): Account
    {
        return Account::query()->where('code', $code)->firstOrFail();
    }

    /**
     * @param  list<string>  $permissions
     */
    protected function signInWith(array $permissions): User
    {
        foreach ($permissions as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $user = User::factory()->create();
        $user->givePermissionTo($permissions);
        $this->actingAs($user);

        return $user;
    }
}
