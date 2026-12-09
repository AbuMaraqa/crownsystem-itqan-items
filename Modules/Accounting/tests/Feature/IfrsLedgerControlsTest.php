<?php

namespace Modules\Accounting\tests\Feature;

use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\database\seeders\AccountMappingSeeder;
use Modules\Accounting\Entities\Account;
use Modules\Accounting\Entities\AccountingPeriod;
use Modules\Accounting\Entities\AccountMapping;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Enums\AccountingPeriodStatus;
use Modules\Accounting\Enums\AccountType;
use Modules\Accounting\Enums\JournalEntryStatus;
use Modules\Accounting\Services\AccountService;
use Modules\Accounting\Services\FiscalYearService;
use Modules\Accounting\Services\InventoryAccounts;
use Modules\Accounting\Services\JournalEntryService;
use Modules\Accounting\Services\PartyAccounts;
use Modules\Accounting\tests\Feature\Concerns\LedgerControlFixtures;
use Modules\Core\Services\SettingService;
use Modules\Core\Settings\GeneralSettings;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * ضوابط الاستاذ العام (تدقيق IFRS 1-gl): تثبيت العملة الاساسية، قفل المسودة عند تعديلها،
 * سعر صرف السطر، الحسابات الرقابية، القيم السالبة، قفل الفترة، بيانات الالغاء، اعادة الفتح بسبب.
 */
class IfrsLedgerControlsTest extends TestCase
{
    use LedgerControlFixtures;
    use RefreshDatabase;

    private const PERMISSIONS = [
        'Journal Entry View List', 'Journal Entry View', 'Journal Entry Create', 'Journal Entry Update',
        'Journal Entry Delete', 'Journal Entry Post', 'Journal Entry Void',
        'Setting View List', 'Setting Update',
        'Fiscal Year View List', 'Fiscal Year Close', 'Fiscal Year Reopen', 'Accounting Period Close', 'Accounting Period Reopen',
        'Account View List', 'Account Update',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLedger(self::PERMISSIONS);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lines(string $debitCode = '1110', string $creditCode = '4100', float $amount = 100, array $extra = []): array
    {
        return [
            ['account_id' => $this->account($debitCode)->id, 'currency_id' => $this->ils->id, 'exchange_rate' => 1, 'debit' => $amount, 'credit' => 0, ...$extra],
            ['account_id' => $this->account($creditCode)->id, 'currency_id' => $this->ils->id, 'exchange_rate' => 1, 'debit' => 0, 'credit' => $amount, ...$extra],
        ];
    }

    private function draft(array $lines = []): JournalEntry
    {
        return app(JournalEntryService::class)->createDraft(['entry_date' => '2026-06-15'], $lines ?: $this->lines());
    }

    // ------------------------------------------------------------- C1 base currency

    public function test_the_base_currency_cannot_change_once_a_journal_entry_exists(): void
    {
        $settings = [
            'site_name' => 'كراون', 'email_address_for_contact' => 'info@example.com', 'site_description' => 'نظام',
            'weight_variance_tolerance' => 5, 'app_versions' => [], 'additional_cost_types' => [],
        ];

        // قبل اي قيد يجوز التغيير.
        $this->put(route('settings.update'), [...$settings, 'base_currency_id' => $this->ils->id])->assertSessionHasNoErrors();

        $this->draft();

        $this->put(route('settings.update'), [...$settings, 'base_currency_id' => $this->usd->id])
            ->assertSessionHasErrors('base_currency_id');
        $this->assertSame($this->ils->id, app(GeneralSettings::class)->refresh()->base_currency_id);

        // الخدمة نفسها ترفض، لا الطلب وحده.
        try {
            app(SettingService::class)->save([...$settings, 'base_currency_id' => $this->usd->id], null, $this->admin->id);
            $this->fail('The service changed the base currency after a journal entry.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('base_currency_id', $exception->errors());
        }

        $this->assertSame($this->ils->id, app(GeneralSettings::class)->refresh()->base_currency_id);

        // حفظ الاعدادات بنفس العملة يبقى ممكناً.
        $this->put(route('settings.update'), [...$settings, 'base_currency_id' => $this->ils->id])->assertSessionHasNoErrors();
    }

    public function test_the_switch_command_refuses_while_any_journal_entry_exists(): void
    {
        $this->usd->update(['exchange_rate' => 0.27]);
        $this->draft(); // مسودة فقط: الامر القديم كان يعدّ المرحّل وحده.

        $this->artisan('accounting:switch-base-currency', ['code' => 'USD'])->assertFailed();

        $this->assertSame($this->ils->id, app(GeneralSettings::class)->refresh()->base_currency_id);
        $this->assertTrue((bool) $this->ils->refresh()->is_default);
    }

    // ------------------------------------------------------------- I1 lock and re-check

    public function test_a_stale_draft_cannot_be_updated_or_deleted_after_it_was_posted(): void
    {
        $entry = $this->draft();
        $stale = JournalEntry::query()->findOrFail($entry->id);

        app(JournalEntryService::class)->post($entry);

        try {
            app(JournalEntryService::class)->updateDraft($stale, ['entry_date' => '2026-06-15'], $this->lines(amount: 999));
            $this->fail('A posted entry was updated through a stale draft.');
        } catch (DomainException) {
        }

        $this->expectException(DomainException::class);

        try {
            app(JournalEntryService::class)->delete($stale);
        } finally {
            $entry->refresh();
            $this->assertSame(JournalEntryStatus::POSTED, $entry->status);
            $this->assertEquals(100, (float) $entry->lines()->sum('debit'));
        }
    }

    // ------------------------------------------------------------- I3 line rates

    public function test_a_base_currency_line_has_rate_one_and_a_foreign_line_takes_the_dated_rate(): void
    {
        $this->post(route('accounting.journal-entries.store'), [
            'entry_date' => '2026-06-12',
            'lines' => [
                // عملة اساسية بسعر مكتوب خطأً: يصبح 1.
                ['account_id' => $this->account('1110')->id, 'currency_id' => $this->ils->id, 'exchange_rate' => '3.6', 'debit' => 370, 'credit' => 0],
                // دولار بلا سعر: سعر تاريخ القيد (3.7 منذ 10/06).
                ['account_id' => $this->account('4100')->id, 'currency_id' => $this->usd->id, 'exchange_rate' => '', 'debit' => 0, 'credit' => 100],
            ],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $entry = JournalEntry::query()->latest('id')->firstOrFail();
        $base = $entry->lines->firstWhere('currency_id', $this->ils->id);
        $foreign = $entry->lines->firstWhere('currency_id', $this->usd->id);

        $this->assertSame('1.00000000', $base->exchange_rate);
        $this->assertSame('370.0000', $base->debit_base);
        $this->assertSame('3.70000000', $foreign->exchange_rate);
        $this->assertSame('370.0000', $foreign->credit_base);

        // سعر يدوي لسطر العملة الاجنبية يبقى مسموحاً.
        $manual = app(JournalEntryService::class)->createDraft(['entry_date' => '2026-06-12'], [
            ['account_id' => $this->account('1110')->id, 'currency_id' => $this->ils->id, 'debit' => 365, 'credit' => 0],
            ['account_id' => $this->account('4100')->id, 'currency_id' => $this->usd->id, 'exchange_rate' => 3.65, 'debit' => 0, 'credit' => 100],
        ]);
        $this->assertSame('3.65000000', $manual->lines->firstWhere('currency_id', $this->usd->id)->exchange_rate);
    }

    public function test_a_foreign_line_without_a_rate_on_its_date_is_refused(): void
    {
        \Modules\Accounting\Entities\CurrencyExchangeRate::query()->delete();

        $this->expectException(DomainException::class);

        app(JournalEntryService::class)->createDraft(['entry_date' => '2026-06-15'], [
            ['account_id' => $this->account('1110')->id, 'currency_id' => $this->usd->id, 'debit' => 100, 'credit' => 0],
            ['account_id' => $this->account('4100')->id, 'currency_id' => $this->usd->id, 'debit' => 0, 'credit' => 100],
        ]);
    }

    // ------------------------------------------------------------- I4 control accounts

    public function test_the_mapped_control_accounts_and_their_children_are_flagged(): void
    {
        $customerAccount = app(PartyAccounts::class)->customerAccountId($this->customer->id);
        $supplierAccount = app(PartyAccounts::class)->supplierAccountId($this->supplier->id);
        $grni = app(InventoryAccounts::class)->mapped(InventoryAccounts::GRNI_KEY);

        foreach (['1130', '2110', '1140'] as $code) {
            $this->assertTrue($this->account($code)->is_control, "{$code} is a control account");
        }

        $this->assertTrue(Account::query()->findOrFail($customerAccount)->is_control);
        $this->assertTrue(Account::query()->findOrFail($supplierAccount)->is_control);
        $this->assertTrue(Account::query()->findOrFail($grni)->is_control);
        $this->assertFalse($this->account('1110')->is_control);
        $this->assertFalse($this->account('4100')->is_control);
    }

    /**
     * @return array<string, mixed>
     */
    private function manualEntryOn(int $accountId): array
    {
        return [
            'entry_date' => '2026-06-15',
            'lines' => [
                ['account_id' => $accountId, 'currency_id' => $this->ils->id, 'debit' => 100, 'credit' => 0],
                ['account_id' => $this->account('4100')->id, 'currency_id' => $this->ils->id, 'debit' => 0, 'credit' => 100],
            ],
        ];
    }

    public function test_a_manual_entry_cannot_post_to_a_control_account(): void
    {
        // المخزون حساب رقابي بلا طرف: رصيده من المستندات وحدها.
        $this->post(route('accounting.journal-entries.store'), $this->manualEntryOn($this->account('1140')->id))
            ->assertSessionHas('error');

        // حساب نهائي تحت الذمم المدينة بلا طرف (ليس حساب زبون بعينه) يرث الرقابة فيُرفض كذلك.
        $bareReceivable = app(AccountService::class)->create([
            'code' => '113099', 'name' => 'ذمم عامة', 'parent_id' => $this->account('1130')->id,
            'type' => AccountType::ASSET->value(), 'is_postable' => true,
        ]);
        $this->assertTrue($bareReceivable->refresh()->is_control);
        $this->post(route('accounting.journal-entries.store'), $this->manualEntryOn($bareReceivable->id))
            ->assertSessionHas('error');

        $this->assertSame(0, JournalEntry::query()->count());
    }

    /**
     * قرار المالك: حساب الطرف نفسه (زبون/مورد بعينه) يقبل القيد اليدوي - ارصدة افتتاحية، شطب،
     * تسوية، تحويل بين طرفين - لان لكل طرف حسابه فيبقى دفتره مطابقاً.
     */
    public function test_a_manual_entry_on_a_partys_own_account_is_allowed(): void
    {
        $customerAccount = app(PartyAccounts::class)->customerAccountId($this->customer->id);

        $this->post(route('accounting.journal-entries.store'), $this->manualEntryOn($customerAccount))
            ->assertSessionHasNoErrors()
            ->assertSessionMissing('error');

        $entry = JournalEntry::query()->sole();
        $this->assertSame(JournalEntryStatus::POSTED, app(JournalEntryService::class)->post($entry)->status);
    }

    // ------------------------------------------------------------- minor

    public function test_negative_amounts_are_refused_by_the_service(): void
    {
        $this->expectException(DomainException::class);

        app(JournalEntryService::class)->createDraft(['entry_date' => '2026-06-15'], [
            // متوازن (50 = 50) وكل سطر فيه جانب موجب: كان يُقبل.
            ['account_id' => $this->account('1110')->id, 'currency_id' => $this->ils->id, 'debit' => -100, 'credit' => 50],
            ['account_id' => $this->account('4100')->id, 'currency_id' => $this->ils->id, 'debit' => 150, 'credit' => 0],
        ]);
    }

    public function test_posting_locks_the_period_row(): void
    {
        $entry = $this->draft();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = strtolower($query->sql);
        });

        app(JournalEntryService::class)->post($entry);

        $periodTable = (new AccountingPeriod)->getTable();
        $locked = collect($queries)->contains(fn (string $sql) => str_contains($sql, $periodTable) && str_contains($sql, 'for update'));

        $this->assertTrue($locked, 'post() must read the period FOR UPDATE so closePeriod cannot race it');
    }

    public function test_a_voided_entry_records_who_voided_it_when_and_why(): void
    {
        $entry = app(JournalEntryService::class)->post($this->draft());

        $this->post(route('accounting.journal-entries.void', $entry->id), ['reason' => 'قيد مكرر'])->assertSessionHas('success');

        $entry->refresh();
        $this->assertSame(JournalEntryStatus::VOIDED, $entry->status);
        $this->assertSame($this->admin->id, $entry->voided_by);
        $this->assertNotNull($entry->voided_at);
        $this->assertSame('قيد مكرر', $entry->void_reason);
    }

    public function test_the_post_route_refuses_a_document_entry(): void
    {
        $entry = app(JournalEntryService::class)->createDraft(
            ['entry_date' => '2026-06-15', 'source_module' => 'Accounting', 'source_type' => 'SalesInvoice'],
            $this->lines(),
        );

        $this->post(route('accounting.journal-entries.post', $entry->id))->assertSessionHas('error');

        $this->assertSame(JournalEntryStatus::DRAFT, $entry->refresh()->status);
    }

    public function test_changing_a_group_account_type_moves_its_children_with_it(): void
    {
        $service = app(AccountService::class);
        $group = $service->create(['code' => '1900', 'name' => 'مجموعة', 'type' => AccountType::ASSET->value(), 'is_postable' => false]);
        $child = $service->create(['code' => '190001', 'name' => 'فرع', 'parent_id' => $group->id, 'type' => AccountType::ASSET->value(), 'is_postable' => true]);

        $service->update($group->refresh(), ['code' => '1900', 'name' => 'مجموعة', 'type' => AccountType::EXPENSE->value(), 'is_postable' => false]);

        $this->assertSame(AccountType::EXPENSE, $child->refresh()->type);
    }

    public function test_the_mapping_seeder_keeps_the_mappings_the_user_changed(): void
    {
        $mapping = AccountMapping::query()->where('source_module', 'Items')->where('source_key', 'cash')->firstOrFail();
        $mapping->update(['account_id' => $this->account('1115')->id]);

        $this->seed(AccountMappingSeeder::class);

        $this->assertSame($this->account('1115')->id, $mapping->refresh()->account_id);
    }

    public function test_the_rounding_residue_goes_to_a_non_party_line(): void
    {
        $customerAccount = app(PartyAccounts::class)->customerAccountId($this->customer->id);

        // 13.70 + 2.192 بسعر 3.6523: تقريب كل سطر وحده يُخرج فرقاً قدره 0.0001؛ سطر الزبون هو الاكبر.
        $entry = app(JournalEntryService::class)->createDraft(
            ['entry_date' => '2026-06-15', 'source_module' => 'Accounting', 'source_type' => 'SalesInvoice'],
            [
                ['account_id' => $customerAccount, 'currency_id' => $this->usd->id, 'exchange_rate' => 3.6523, 'debit' => 15.892, 'credit' => 0],
                ['account_id' => $this->account('4100')->id, 'currency_id' => $this->usd->id, 'exchange_rate' => 3.6523, 'debit' => 0, 'credit' => 13.70],
                ['account_id' => $this->account('2140')->id, 'currency_id' => $this->usd->id, 'exchange_rate' => 3.6523, 'debit' => 0, 'credit' => 2.192],
            ],
        );

        $party = $entry->lines->firstWhere('account_id', $customerAccount);
        $this->assertSame(number_format(round(15.892 * 3.6523, 4), 4, '.', ''), $party->debit_base);
        $this->assertSame(
            round((float) $entry->lines->sum('debit_base'), 4),
            round((float) $entry->lines->sum('credit_base'), 4)
        );
    }

    // ------------------------------------------------------------- I6 reopen with a reason

    public function test_reopening_a_year_needs_a_reason_and_logs_every_period(): void
    {
        $this->post(route('accounting.fiscal-years.close', $this->year->id))->assertSessionHas('success');

        $this->post(route('accounting.fiscal-years.reopen', $this->year->id))->assertSessionHasErrors('reason');
        $this->assertSame(AccountingPeriodStatus::CLOSED, $this->year->refresh()->status);

        $this->post(route('accounting.fiscal-years.reopen', $this->year->id), ['reason' => 'تصحيح قيد ديسمبر'])->assertSessionHas('success');

        $this->assertSame(AccountingPeriodStatus::OPEN, $this->year->refresh()->status);
        $periods = AccountingPeriod::query()->where('fiscal_year_id', $this->year->id)->pluck('id');
        $this->assertCount(12, $periods);

        $logged = Activity::query()
            ->where('subject_type', AccountingPeriod::class)
            ->whereIn('subject_id', $periods)
            ->where('description', 'like', '%تصحيح قيد ديسمبر%')
            ->pluck('subject_id')
            ->unique();
        $this->assertCount(12, $logged);
    }

    public function test_reopening_a_period_needs_a_reason_and_is_logged(): void
    {
        $period = AccountingPeriod::query()->where('fiscal_year_id', $this->year->id)->containsDate('2026-05-10')->firstOrFail();
        app(FiscalYearService::class)->closePeriod($period);

        $this->post(route('accounting.fiscal-years.periods.reopen', $period->id))->assertSessionHasErrors('reason');
        $this->assertSame(AccountingPeriodStatus::CLOSED, $period->refresh()->status);

        $this->post(route('accounting.fiscal-years.periods.reopen', $period->id), ['reason' => 'فاتورة متأخرة'])->assertSessionHas('success');

        $this->assertSame(AccountingPeriodStatus::OPEN, $period->refresh()->status);
        $this->assertTrue(Activity::query()
            ->where('subject_type', AccountingPeriod::class)
            ->where('subject_id', $period->id)
            ->where('description', 'like', '%فاتورة متأخرة%')
            ->exists());
    }
}
