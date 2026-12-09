<?php

namespace Modules\Accounting\tests\Feature;

use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Modules\Accounting\Entities\Cheque;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Entities\JournalLine;
use Modules\Accounting\Entities\ReceiptVoucher;
use Modules\Accounting\Enums\AccountingPaymentMethod;
use Modules\Accounting\Enums\ChequeStatus;
use Modules\Accounting\Enums\JournalEntryStatus;
use Modules\Accounting\Enums\ReceiptVoucherStatus;
use Modules\Accounting\Services\ChequeService;
use Modules\Accounting\Services\LedgerAccounts;
use Modules\Accounting\Services\PaymentVoucherService;
use Modules\Accounting\Services\ReceiptVoucherService;
use Modules\Accounting\tests\Feature\Concerns\LedgerControlFixtures;
use Tests\TestCase;

/**
 * ضوابط النقدية والشيكات (تدقيق IFRS 4-cash-controls): حسابات السند والتحصيل، حساب الشيكات
 * تحت التحصيل، تاريخ قيد الارتجاع، فرق العملة عند التحصيل، اعادة فحص الحالة بعد القفل.
 */
class IfrsCashControlsTest extends TestCase
{
    use LedgerControlFixtures;
    use RefreshDatabase;

    private const PERMISSIONS = [
        'Receipt Voucher View List', 'Receipt Voucher View', 'Receipt Voucher Create', 'Receipt Voucher Update',
        'Receipt Voucher Delete', 'Receipt Voucher Post', 'Receipt Voucher Cancel',
        'Payment Voucher View List', 'Payment Voucher Create', 'Payment Voucher Update', 'Payment Voucher Post',
        'Cheque View List', 'Cheque Clear', 'Cheque Bounce', 'Cheque Cancel',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpLedger(self::PERMISSIONS);
    }

    private function payload(array $overrides = []): array
    {
        return [
            'client_id' => $this->customer->id,
            'branch_id' => null,
            'account_id' => $this->account('1110')->id,
            'voucher_date' => '2026-06-15',
            'currency_id' => $this->ils->id,
            'payment_method' => AccountingPaymentMethod::CASH->value(),
            'amount' => 100,
            'notes' => null,
            ...$overrides,
        ];
    }

    private function chequePayload(array $overrides = []): array
    {
        return $this->payload([
            'payment_method' => AccountingPaymentMethod::CHEQUE->value(),
            'cheque_number' => 'CHQ-1',
            'cheque_bank_name' => 'بنك فلسطين',
            'cheque_date' => '2026-07-01',
            ...$overrides,
        ]);
    }

    private function postedChequeReceipt(array $overrides = []): ReceiptVoucher
    {
        $service = app(ReceiptVoucherService::class);

        return $service->post($service->create($this->chequePayload($overrides)));
    }

    /**
     * @return array<int, array{debit: string, credit: string}>
     */
    private function baseByAccount(JournalEntry $entry): array
    {
        return $entry->lines()->get()->mapWithKeys(fn (JournalLine $line) => [
            $line->account_id => ['debit' => $line->debit_base, 'credit' => $line->credit_base],
        ])->all();
    }

    // ------------------------------------------------------------- I2 voucher and clearing accounts

    public function test_a_voucher_accepts_only_a_cash_or_bank_account(): void
    {
        $this->post(route('accounting.receipt-vouchers.store'), $this->payload(['account_id' => $this->account('4100')->id]))
            ->assertSessionHasErrors('account_id');

        $this->post(route('accounting.receipt-vouchers.store'), $this->payload(['account_id' => $this->account('1120')->id]))
            ->assertSessionHasNoErrors();

        // الخدمة ترفض ايضاً.
        $this->expectException(DomainException::class);
        app(PaymentVoucherService::class)->create($this->payload(['client_id' => $this->supplier->id, 'account_id' => $this->account('5100')->id]));
    }

    public function test_a_received_cheque_debits_cheques_under_collection_and_clears_to_a_bank(): void
    {
        $voucher = $this->postedChequeReceipt();
        $holding = $this->account('1125');

        $lines = $this->baseByAccount($voucher->journalEntry);
        $this->assertSame('100.0000', $lines[$holding->id]['debit']);
        $this->assertArrayNotHasKey($this->account('1110')->id, $lines);
        $this->assertSame($holding->id, $voucher->cheque->account_id);

        // التحصيل الى حساب غير بنكي مرفوض.
        $this->post(route('accounting.cheques.clear', $voucher->cheque->id), ['clearing_account_id' => $this->account('1110')->id])
            ->assertSessionHasErrors('clearing_account_id');

        $this->post(route('accounting.cheques.clear', $voucher->cheque->id), ['clearing_account_id' => $this->account('1120')->id])
            ->assertSessionHas('success');

        $cheque = $voucher->cheque->refresh();
        $this->assertSame(ChequeStatus::CLEARED, $cheque->status);
        $clearing = $this->baseByAccount($cheque->journalEntry);
        $this->assertSame('100.0000', $clearing[$this->account('1120')->id]['debit']);
        $this->assertSame('100.0000', $clearing[$holding->id]['credit']);
        $this->assertEquals(0, (float) JournalLine::query()->where('account_id', $holding->id)->selectRaw('SUM(debit_base) - SUM(credit_base) AS b')->value('b'));
    }

    public function test_an_issued_cheque_credits_cheques_payable_until_it_clears(): void
    {
        $service = app(PaymentVoucherService::class);
        $voucher = $service->post($service->create($this->chequePayload(['client_id' => $this->supplier->id])));
        $payable = $this->account('2115');

        $this->assertSame('100.0000', $this->baseByAccount($voucher->journalEntry)[$payable->id]['credit']);

        app(ChequeService::class)->markCleared($voucher->cheque, $this->account('1120')->id);

        $clearing = $this->baseByAccount($voucher->cheque->refresh()->journalEntry);
        $this->assertSame('100.0000', $clearing[$payable->id]['debit']);
        $this->assertSame('100.0000', $clearing[$this->account('1120')->id]['credit']);
    }

    // ------------------------------------------------------------- I1 / GL I5 status re-check

    public function test_a_cleared_cheque_cannot_be_bounced_through_a_stale_copy(): void
    {
        $voucher = $this->postedChequeReceipt();
        $stale = Cheque::query()->findOrFail($voucher->cheque->id);

        app(ChequeService::class)->markCleared($voucher->cheque, $this->account('1120')->id);
        $entries = JournalEntry::query()->count();

        try {
            app(ChequeService::class)->markBounced($stale);
            $this->fail('A cleared cheque was bounced.');
        } catch (DomainException) {
        }

        $this->assertSame(ChequeStatus::CLEARED, $stale->refresh()->status);
        $this->assertSame($entries, JournalEntry::query()->count());
        $this->assertSame(ReceiptVoucherStatus::POSTED, $voucher->refresh()->status);
    }

    // ------------------------------------------------------------- I3 bounce date

    public function test_a_bounce_is_reversed_on_the_bounce_date(): void
    {
        $voucher = $this->postedChequeReceipt(['voucher_date' => '2026-05-05']);

        Carbon::setTestNow('2026-06-20 09:00:00');
        app(ChequeService::class)->markBounced($voucher->cheque);

        $reversal = $voucher->journalEntry->reversals()->firstOrFail();
        $this->assertSame('2026-06-20', $reversal->entry_date->toDateString());
        $this->assertSame(JournalEntryStatus::VOIDED, $voucher->journalEntry->refresh()->status);
    }

    // ------------------------------------------------------------- I4 FX on clearing

    public function test_a_foreign_cheque_clears_at_the_clearing_rate_and_books_the_difference(): void
    {
        // قُبض بسعر 3.5 (05/05) وحُصِّل بسعر 3.7 (منذ 10/06): ربح فرق عملة 20.
        $voucher = $this->postedChequeReceipt(['voucher_date' => '2026-05-05', 'currency_id' => $this->usd->id]);
        $this->assertSame('350.0000', $this->baseByAccount($voucher->journalEntry)[$this->account('1125')->id]['debit']);

        app(ChequeService::class)->markCleared($voucher->cheque, $this->account('1120')->id);

        $lines = $this->baseByAccount($voucher->cheque->refresh()->journalEntry);
        $gain = app(LedgerAccounts::class)->mapped(LedgerAccounts::EXCHANGE_GAIN_KEY);

        $this->assertSame('370.0000', $lines[$this->account('1120')->id]['debit']);
        $this->assertSame('350.0000', $lines[$this->account('1125')->id]['credit']);
        $this->assertSame('20.0000', $lines[$gain]['credit']);
    }

    // ------------------------------------------------------------- I1 voucher lock / I5 post without update

    public function test_a_stale_draft_voucher_cannot_be_updated_or_deleted_after_posting(): void
    {
        $service = app(ReceiptVoucherService::class);
        $draft = $service->create($this->payload());
        $stale = ReceiptVoucher::query()->findOrFail($draft->id);
        $service->post($draft);

        try {
            $service->update($stale, $this->payload(['amount' => 999]));
            $this->fail('A posted voucher was updated through a stale copy.');
        } catch (DomainException) {
        }

        try {
            $service->delete($stale);
            $this->fail('A posted voucher was deleted through a stale copy.');
        } catch (DomainException) {
        }

        $voucher = ReceiptVoucher::query()->findOrFail($draft->id);
        $this->assertEquals(100, (float) $voucher->amount);
        $this->assertSame(JournalEntryStatus::POSTED, $voucher->journalEntry->status);
    }

    public function test_posting_without_the_update_permission_does_not_save_form_edits(): void
    {
        $draft = app(ReceiptVoucherService::class)->create($this->payload());
        $this->signInWith(['Receipt Voucher View List', 'Receipt Voucher Post']);

        $this->post(route('accounting.receipt-vouchers.post', $draft->id), $this->payload(['amount' => 5000]))
            ->assertSessionHas('success');

        $draft->refresh();
        $this->assertSame(ReceiptVoucherStatus::POSTED, $draft->status);
        $this->assertEquals(100, (float) $draft->amount);
        $this->assertEquals(100, (float) $draft->journalEntry->lines()->sum('debit'));
    }

    public function test_deleting_a_draft_voucher_refuses_a_posted_journal_entry(): void
    {
        $service = app(ReceiptVoucherService::class);
        $draft = $service->create($this->payload());
        $entry = app(\Modules\Accounting\Services\JournalEntryService::class)->post(
            app(\Modules\Accounting\Services\JournalEntryService::class)->createDraft(
                ['entry_date' => '2026-06-15', 'source_module' => 'Accounting', 'source_type' => 'ReceiptVoucher', 'sourceable_id' => $draft->id, 'sourceable_type' => ReceiptVoucher::class],
                [
                    ['account_id' => $this->account('1110')->id, 'currency_id' => $this->ils->id, 'debit' => 100, 'credit' => 0],
                    ['account_id' => $this->account('4100')->id, 'currency_id' => $this->ils->id, 'debit' => 0, 'credit' => 100],
                ],
            ),
        );
        $draft->forceFill(['journal_entry_id' => $entry->id])->save();

        $this->expectException(DomainException::class);

        try {
            $service->delete($draft);
        } finally {
            $this->assertNotNull(JournalEntry::query()->find($entry->id));
            $this->assertSame(2, $entry->lines()->count());
        }
    }
}
