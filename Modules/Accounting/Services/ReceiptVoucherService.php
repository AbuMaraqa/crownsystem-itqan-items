<?php

namespace Modules\Accounting\Services;

use DomainException;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\Cheque;
use Modules\Accounting\Entities\JournalEntry;
use Modules\Accounting\Entities\ReceiptVoucher;
use Modules\Accounting\Enums\AccountingPaymentMethod;
use Modules\Accounting\Enums\ChequeDirection;
use Modules\Accounting\Enums\ChequeStatus;
use Modules\Accounting\Enums\JournalEntryStatus;
use Modules\Accounting\Enums\ReceiptVoucherStatus;
use Modules\Accounting\Support\CashAccounts;
use Modules\Core\Services\ReferenceNumberService;

class ReceiptVoucherService
{
    private const SOURCE_MODULE = 'Accounting';

    public function create(array $data): ReceiptVoucher
    {
        return DB::transaction(function () use ($data) {
            $data = $this->normalizeData($data);
            $data['reference_no'] = app(ReferenceNumberService::class)->generate(
                'receipt_voucher',
                $data['voucher_date'], ['branch_id' => $data['branch_id'] ?? null]);
            $data['status'] = ReceiptVoucherStatus::DRAFT->value();
            $data['created_by'] = $data['created_by'] ?? auth()->id();

            $voucher = ReceiptVoucher::create($data);

            return $voucher->refresh()->load(['client', 'branch', 'account', 'currency']);
        });
    }

    /**
     * يقفل صف السند ويعيد فحص حالته داخل المعاملة: نسخة قديمة من المسودة لا تعدّل سنداً رُحِّل للتو.
     */
    public function update(ReceiptVoucher $voucher, array $data): ReceiptVoucher
    {
        return DB::transaction(function () use ($voucher, $data) {
            $voucher = ReceiptVoucher::query()->lockForUpdate()->findOrFail($voucher->id);

            if (! $voucher->canBeEdited()) {
                throw new DomainException(__('Only draft receipt vouchers can be updated.'));
            }

            $data = $this->normalizeData($data);
            unset($data['reference_no'], $data['created_by'], $data['journal_entry_id']);

            $voucher->update($data);

            return $voucher->refresh()->load(['client', 'branch', 'account', 'currency']);
        });
    }

    /**
     * حذف المسودة بعد قفل صفها واعادة فحصها؛ قيد غير مسودة مرتبط بها يمنع الحذف (يُلغى ولا يُحذف).
     */
    public function delete(ReceiptVoucher $voucher): void
    {
        DB::transaction(function () use ($voucher) {
            $voucher = ReceiptVoucher::query()->with('journalEntry')->lockForUpdate()->findOrFail($voucher->id);

            if (! $voucher->canBeEdited()) {
                throw new DomainException(__('Only draft receipt vouchers can be deleted.'));
            }

            if ($voucher->journalEntry && $voucher->journalEntry->status !== JournalEntryStatus::DRAFT) {
                throw new DomainException(__('The voucher journal entry is not a draft. Cancel the voucher instead of deleting it.'));
            }

            if ($voucher->journalEntry) {
                $voucher->journalEntry->lines()->delete();
                $voucher->journalEntry->delete();
            }

            $voucher->delete();
        });
    }

    /**
     * زر الترحيل في صفحة السند يحفظ ما في النموذج اولاً ما دام السند مسودة، ثم يرحّله.
     */
    public function saveAndPost(ReceiptVoucher $voucher, array $data): ReceiptVoucher
    {
        if ($voucher->canBeEdited()) {
            $voucher = $this->update($voucher, $data);
        }

        return $this->post($voucher);
    }

    /**
     * الالغاء من السند ممكن ما دام السند مرحّلاً وليس له شيك قائم؛ الشيك القائم يُلغى
     * (او يُرتجع) من سجل الشيكات فيُلغى سنده معه.
     */
    public function canCancel(ReceiptVoucher $voucher): bool
    {
        $cheque = $voucher->cheque;

        return $voucher->isPosted()
            && (! $cheque || in_array($cheque->status, [ChequeStatus::BOUNCED, ChequeStatus::CANCELLED], true));
    }

    public function post(ReceiptVoucher $voucher): ReceiptVoucher
    {
        if (! $voucher->canBePosted()) {
            throw new DomainException(__('Only draft receipt vouchers can be posted.'));
        }

        return DB::transaction(function () use ($voucher) {
            $voucher = ReceiptVoucher::query()
                ->with(['journalEntry', 'cheque'])
                ->lockForUpdate()
                ->findOrFail($voucher->id);

            // يُعاد الفحص بعد القفل: طلبان متزامنان يتجاوزان الفحص الاول معاً فيُرحَّل السند مرتين.
            if (! $voucher->canBePosted()) {
                throw new DomainException(__('Only draft receipt vouchers can be posted.'));
            }

            if ((float) $voucher->amount <= 0) {
                throw new DomainException(__('Receipt voucher amount must be greater than zero.'));
            }

            if ($voucher->payment_method === AccountingPaymentMethod::CHEQUE && blank($voucher->cheque_number)) {
                throw new DomainException(__('Cheque number is required for cheque receipt vouchers.'));
            }

            if ($voucher->payment_method === AccountingPaymentMethod::CHEQUE && ! $voucher->cheque) {
                CashAccounts::assertNoOpenCheque($voucher->cheque_number, $voucher->cheque_bank_name, ChequeDirection::INCOMING);
            }

            // الحساب يُفحص ثانية عند الترحيل: مسودة قديمة قد تحمل حساباً ليس نقدية او بنكاً.
            $accountId = CashAccounts::voucherAccountId($voucher->payment_method, ChequeDirection::INCOMING, $voucher->account_id);

            if ($accountId !== (int) $voucher->account_id) {
                $voucher->update(['account_id' => $accountId]);
            }

            $entry = $this->createJournalEntry($voucher);
            app(JournalEntryService::class)->post($entry);

            $voucher->update([
                'journal_entry_id' => $entry->id,
                'status' => ReceiptVoucherStatus::POSTED->value(),
            ]);

            if ($voucher->payment_method === AccountingPaymentMethod::CHEQUE && ! $voucher->cheque) {
                Cheque::create([
                    'chequeable_type' => ReceiptVoucher::class,
                    'chequeable_id' => $voucher->id,
                    'direction' => ChequeDirection::INCOMING->value(),
                    'cheque_number' => $voucher->cheque_number,
                    'bank_name' => $voucher->cheque_bank_name,
                    'cheque_date' => $voucher->cheque_date,
                    'client_id' => $voucher->client_id,
                    'branch_id' => $voucher->branch_id,
                    'currency_id' => $voucher->currency_id,
                    'exchange_rate' => $voucher->exchange_rate,
                    'amount' => $voucher->amount,
                    'account_id' => $voucher->account_id,
                    'status' => ChequeStatus::UNDER_COLLECTION->value(),
                    'created_by' => $voucher->created_by ?? auth()->id(),
                ]);
            }

            return $voucher->refresh()->load(['client', 'branch', 'account', 'currency', 'journalEntry', 'cheque']);
        });
    }

    /**
     * الغاء سند قبض مرحّل بقيد عكسي، بعد فك تخصيصاته على الفواتير.
     * سند الشيك يُلغى من سجل الشيكات (الغاء او ارتجاع الشيك) ما دام الشيك قائماً؛
     * ChequeService يستدعيه بـ $fromCheque = true بعد ان يعكس القيد بنفسه.
     */
    public function cancel(ReceiptVoucher $voucher, ?string $reason = null, bool $fromCheque = false): ReceiptVoucher
    {
        return DB::transaction(function () use ($voucher, $reason, $fromCheque) {
            $voucher = ReceiptVoucher::query()
                ->with(['journalEntry', 'cheque'])
                ->lockForUpdate()
                ->findOrFail($voucher->id);

            if (! $voucher->isPosted()) {
                throw new DomainException(__('Only posted receipt vouchers can be cancelled.'));
            }

            $chequeIsOpen = $voucher->cheque
                && ! in_array($voucher->cheque->status, [ChequeStatus::BOUNCED, ChequeStatus::CANCELLED], true);

            if ($chequeIsOpen && ! $fromCheque) {
                throw new DomainException(__('Cancel or bounce the cheque from the cheques register first.'));
            }

            app(PaymentAllocationService::class)->deallocateAll($voucher);

            if ($voucher->journalEntry && $voucher->journalEntry->status === JournalEntryStatus::POSTED) {
                app(JournalEntryService::class)->void($voucher->journalEntry, __('Cancellation of').' '.$voucher->reference_no);
            }

            $voucher->update([
                'status' => ReceiptVoucherStatus::CANCELLED->value(),
                'cancelled_at' => now(),
                'cancelled_by' => auth()->id(),
                'cancellation_reason' => filled($reason) ? $reason : null,
            ]);

            return $voucher->refresh()->load(['client', 'branch', 'account', 'currency', 'journalEntry', 'cheque']);
        });
    }

    private function normalizeData(array $data): array
    {
        $voucherDate = $data['voucher_date'] ?? now()->toDateString();
        $currencyId = (int) ($data['currency_id'] ?? 0);
        $exchangeRate = app(CurrencyExchangeRateService::class)->rateFor($currencyId, $voucherDate);

        if (! $exchangeRate) {
            throw new DomainException(__('Exchange rate is missing for selected currency and voucher date.'));
        }

        $paymentMethod = AccountingPaymentMethod::tryFrom((int) ($data['payment_method'] ?? AccountingPaymentMethod::CASH->value()))
            ?? AccountingPaymentMethod::CASH;
        $accountId = CashAccounts::voucherAccountId($paymentMethod, ChequeDirection::INCOMING, filled($data['account_id'] ?? null) ? (int) $data['account_id'] : null);

        return [
            'client_id' => (int) $data['client_id'],
            'branch_id' => filled($data['branch_id'] ?? null) ? (int) $data['branch_id'] : null,
            'account_id' => $accountId,
            'voucher_date' => $voucherDate,
            'currency_id' => $currencyId,
            'exchange_rate' => $this->decimalValue($exchangeRate, 1, 8),
            'payment_method' => $paymentMethod->value(),
            'amount' => $this->decimalValue($data['amount'] ?? 0),
            'cheque_number' => $paymentMethod === AccountingPaymentMethod::CHEQUE ? ($data['cheque_number'] ?? null) : null,
            'cheque_bank_name' => $paymentMethod === AccountingPaymentMethod::CHEQUE ? ($data['cheque_bank_name'] ?? null) : null,
            'cheque_date' => $paymentMethod === AccountingPaymentMethod::CHEQUE ? ($data['cheque_date'] ?? null) : null,
            'notes' => $data['notes'] ?? null,
            'manual_no' => filled($data['manual_no'] ?? null) ? trim((string) $data['manual_no']) : null,
        ];
    }

    private function createJournalEntry(ReceiptVoucher $voucher): JournalEntry
    {
        return app(JournalEntryService::class)->createDraft([
            'entry_date' => $voucher->voucher_date?->toDateString(),
            'reference_no' => $voucher->reference_no,
            'source_module' => self::SOURCE_MODULE,
            'source_type' => 'ReceiptVoucher',
            'sourceable_id' => $voucher->id,
            'sourceable_type' => $voucher::class,
            'description' => __('Receipt voucher').' '.$voucher->reference_no,
            'created_by' => $voucher->created_by ?? auth()->id(),
        ], [
            [
                'account_id' => $voucher->account_id,
                'branch_id' => $voucher->branch_id,
                'currency_id' => $voucher->currency_id,
                'exchange_rate' => $voucher->exchange_rate,
                'debit' => $voucher->amount,
                'credit' => 0,
                'description' => __('Receipt voucher').' '.$voucher->reference_no,
                'created_by' => $voucher->created_by ?? auth()->id(),
            ],
            [
                'account_id' => app(SalesLedgerAccounts::class)->customerAccountId($voucher->client_id),
                'branch_id' => $voucher->branch_id,
                'currency_id' => $voucher->currency_id,
                'exchange_rate' => $voucher->exchange_rate,
                'debit' => 0,
                'credit' => $voucher->amount,
                'description' => __('Receipt voucher receivable').' '.$voucher->reference_no,
                'created_by' => $voucher->created_by ?? auth()->id(),
            ],
        ]);
    }

    private function decimalValue(mixed $value, float $default = 0, int $scale = 4): float
    {
        if ($value === null || $value === '') {
            return $default;
        }

        if (is_string($value)) {
            $value = str_replace([',', ' '], '', $value);
        }

        if (! is_numeric($value)) {
            throw new DomainException(__('Invalid numeric value.'));
        }

        return round((float) $value, $scale);
    }
}
