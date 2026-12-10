<?php

namespace Modules\Accounting\tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Accounting\database\seeders\AccountMappingSeeder;
use Modules\Accounting\database\seeders\DefaultChartOfAccountsSeeder;
use Modules\Accounting\Entities\Account;
use Modules\Accounting\Services\AccountService;
use Modules\Core\Entities\User;
use Tests\TestCase;

/**
 * حساب العميل والمورد الجديد: رقم الحساب الاب وبعده اربع خانات (11300001)، محسوباً من
 * اخوته بهذا الطول فقط. الحسابات الاخرى على القاعدة الحالية، والحسابات القائمة لا تتغير.
 */
class PartyAccountCodeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->create());
        $this->seed(DefaultChartOfAccountsSeeder::class);
        $this->seed(AccountMappingSeeder::class);
    }

    public function test_customer_and_supplier_accounts_are_the_parent_code_and_four_digits(): void
    {
        $accounts = app(AccountService::class);
        $receivables = $this->account('1130');
        $payables = $this->account('2110');

        // حساب قائم بخانتين يبقى كما هو ولا يدخل حساب الاربع خانات.
        $old = Account::create([
            'code' => '113007', 'parent_id' => $receivables->id, 'type' => $receivables->type->value(),
            'normal_balance' => $receivables->normal_balance->value(), 'is_postable' => true, 'is_active' => true,
        ]);

        $first = $accounts->createForUser(User::factory()->create(), 'customer_account_parent');
        $second = $accounts->createForUser(User::factory()->create(), 'customer_account_parent');
        $supplier = $accounts->createForUser(User::factory()->create(), 'supplier_account_parent');

        $this->assertSame('11300001', $first->code);
        $this->assertSame('11300002', $second->code);
        $this->assertSame('21100001', $supplier->code);
        $this->assertSame((int) $payables->id, (int) $supplier->parent_id);
        $this->assertSame('113007', $old->fresh()->code);
    }

    public function test_other_accounts_keep_the_current_rule(): void
    {
        $this->assertSame('113001', app(AccountService::class)->nextChildCode($this->account('1130')->id));
    }

    private function account(string $code): Account
    {
        return Account::query()->where('code', $code)->firstOrFail();
    }
}
