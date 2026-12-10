<?php

namespace Modules\Core\tests\Feature;

use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Modules\Accounting\Entities\Account;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Entities\ReceiptVoucher;
use Modules\Accounting\Enums\AccountingPaymentMethod;
use Modules\Accounting\Services\PartyAccounts;
use Modules\Accounting\Services\ReceiptVoucherService;
use Modules\Accounting\tests\Feature\Concerns\LedgerControlFixtures;
use Modules\Branch\Entities\Branch;
use Modules\Core\Entities\User;
use Modules\Core\Services\UserService;
use Modules\GeoLocation\Entities\City;
use Modules\GeoLocation\Entities\Country;
use Modules\GeoLocation\Entities\Governorate;
use Modules\Items\Entities\Product;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * حذف المستخدم لا يعيد كتابة الدفاتر (تدقيق IFRS: GL C2 / cash C2)، ولا يغيّر المستخدم ادواره بنفسه،
 * والواجهات البرمجية لا تكشف التكلفة ولا تنهار عند التسجيل.
 */
class UserHistoryGuardTest extends TestCase
{
    use LedgerControlFixtures;
    use RefreshDatabase;

    private const PERMISSIONS = ['User View List', 'User Create', 'User Update', 'User Delete', 'Receipt Voucher Post'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLedger(self::PERMISSIONS);
    }

    private function postedReceiptFor(User $client, User $by): ReceiptVoucher
    {
        $this->actingAs($by);
        $service = app(ReceiptVoucherService::class);

        $voucher = $service->post($service->create([
            'client_id' => $client->id,
            'account_id' => $this->account('1110')->id,
            'voucher_date' => '2026-06-15',
            'currency_id' => $this->ils->id,
            'payment_method' => AccountingPaymentMethod::CASH->value(),
            'amount' => 100,
        ]));

        $this->actingAs($this->admin);

        return $voucher;
    }

    public function test_a_customer_with_posted_documents_is_not_deleted(): void
    {
        $voucher = $this->postedReceiptFor($this->customer, $this->admin);

        $this->delete(route('users.destroy', $this->customer->id))->assertSessionHas('error');

        $this->assertNotNull($this->customer->fresh());
        $this->assertSame($this->customer->id, $voucher->refresh()->client_id);
    }

    public function test_a_clerk_who_posted_entries_is_not_deleted(): void
    {
        $clerk = User::factory()->create();
        $voucher = $this->postedReceiptFor($this->customer, $clerk);

        try {
            app(UserService::class)->delete($clerk, $this->admin);
            $this->fail('A user with ledger history was deleted.');
        } catch (DomainException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }

        $this->assertNotNull($clerk->fresh());
        $this->assertSame($clerk->id, JournalEntry::query()->findOrFail($voucher->journal_entry_id)->posted_by);
    }

    public function test_a_user_who_created_a_branch_is_not_deleted_and_the_branch_users_survive(): void
    {
        $founder = User::factory()->create();
        $country = Country::query()->create(['code' => 'PS', 'name' => 'فلسطين', 'phone_code' => '970', 'currency_id' => $this->ils->id]);
        $governorate = Governorate::query()->create(['code' => 'HBN', 'name' => 'الخليل', 'country_id' => $country->id]);
        $city = City::query()->create(['governorate_id' => $governorate->id, 'name' => 'دورا', 'type' => 1]);
        $branch = Branch::query()->create(['name' => 'فرع', 'country_id' => $country->id, 'city_id' => $city->id, 'created_by' => $founder->id]);
        $employee = User::factory()->create(['branch_id' => $branch->id]);

        $this->delete(route('users.destroy', $founder->id))->assertSessionHas('error');

        $this->assertNotNull($founder->fresh());
        $this->assertNotNull($branch->fresh());
        $this->assertNotNull($employee->fresh());
    }

    public function test_a_user_without_history_is_deleted_with_their_empty_ledger_account(): void
    {
        $prospect = User::factory()->create();
        $prospect->assignRole(Role::findOrCreate('Customer', 'web'));
        $accountId = app(PartyAccounts::class)->customerAccountId($prospect->id);

        $this->delete(route('users.destroy', $prospect->id))->assertSessionHas('success');

        $this->assertNull($prospect->fresh());
        $this->assertNull(Account::withTrashed()->find($accountId));
    }

    public function test_the_api_delete_goes_through_the_service_and_its_permission(): void
    {
        $this->postedReceiptFor($this->customer, $this->admin);

        // الزبون لا يحذف نفسه عبر الواجهة البرمجية.
        Sanctum::actingAs($this->customer);
        $this->deleteJson('/api/v1/users/'.$this->customer->id)->assertForbidden();
        $this->assertNotNull($this->customer->fresh());

        // صاحب الصلاحية يُرفض لان للزبون مستندات.
        Sanctum::actingAs($this->admin);
        $this->deleteJson('/api/v1/users/'.$this->customer->id)->assertStatus(422);
        $this->assertNotNull($this->customer->fresh());

        $free = User::factory()->create();
        $this->deleteJson('/api/v1/users/'.$free->id)->assertOk();
        $this->assertNull($free->fresh());
    }

    public function test_the_dangerous_foreign_keys_restrict_deletion(): void
    {
        $rules = [
            ['accounting_journal_entries', 'posted_by'],
            ['accounting_journal_entries', 'created_by'],
            ['accounting_journal_lines', 'branch_id'],
            ['accounting_accounts', 'user_id'],
            ['accounting_sales_invoices', 'client_id'],
            ['accounting_receipt_vouchers', 'client_id'],
            ['branch_branches', 'created_by'],
        ];

        foreach ($rules as [$table, $column]) {
            $key = collect(Schema::getForeignKeys($table))->first(fn (array $fk) => $fk['columns'] === [$column]);
            $this->assertNotNull($key, "{$table}.{$column} has a foreign key");
            $this->assertContains(strtolower((string) $key['on_delete']), ['restrict', 'no action'], "{$table}.{$column} must restrict deletes");
        }

        $usersBranch = collect(Schema::getForeignKeys('users'))->first(fn (array $fk) => $fk['columns'] === ['branch_id']);
        $this->assertSame('set null', strtolower((string) $usersBranch['on_delete']));
    }

    public function test_a_user_cannot_change_their_own_roles(): void
    {
        $role = Role::findOrCreate('Accountant', 'web');

        $this->put(route('users.update', $this->admin->id), [
            'name' => $this->admin->name,
            'email' => $this->admin->email,
            'phone' => null,
            'password' => '',
            'password_confirmation' => '',
            'branch_id' => null,
            'roles' => [$role->id],
        ])->assertSessionHasErrors('roles');

        $this->assertFalse($this->admin->fresh()->hasRole('Accountant'));
    }

    public function test_the_public_register_endpoint_does_not_crash(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'زبون جديد',
            'email' => 'new.customer@example.com',
            'password' => 'secret-pass',
            'phone' => '0599000000',
        ])->assertSuccessful();

        $this->assertTrue(User::query()->where('email', 'new.customer@example.com')->firstOrFail()->hasRole('Customer'));

        $this->postJson('/api/v1/auth/register', [
            'name' => 'مدير', 'email' => 'x@example.com', 'password' => 'secret-pass', 'phone' => '0599000001', 'role' => 'Super Admin',
        ])->assertUnprocessable();
    }

    public function test_the_public_products_api_hides_cost(): void
    {
        Product::query()->create(['slug' => 'p-1', 'sku' => '00000001', 'base_price' => 10, 'cost_price' => 7.25, 'is_active' => 1]);

        $response = $this->getJson('/api/v1/items/products')->assertOk();
        $this->assertStringNotContainsString('cost_price', $response->getContent());
        $this->assertStringNotContainsString('7.25', $response->getContent());
    }
}
