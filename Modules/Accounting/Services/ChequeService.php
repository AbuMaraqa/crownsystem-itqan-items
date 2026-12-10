<?php

namespace Modules\Accounting\Services;

use DomainException;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\Account;
use Modules\Accounting\Entities\Cheque;
use Modules\Accounting\Entities\PaymentVoucher;
use Modules\Accounting\Entities\ReceiptVoucher;
use Modules\Accounting\Enums\CashAccountKind;
use Modules\Accounting\Enums\ChequeDirection;
use Modules\Accounting\Enums\ChequeStatus;

/**
 * سجل الشيكات:
 *
 *   شيك وارد:  السند  من حـ/ شيكات تحت التحصيل   الى حـ/ الزبون
 *              التحصيل من حـ/ البنك              الى حـ/ شيكات تحت التحصيل (+ فرق العملة)
 *   شيك صادر:  السند  من حـ/ المورد               الى حـ/ شيكات الدفع
 *              التحصيل من حـ/ شيكات الدفع         الى حـ/ البنك (+ فرق العملة)
 *
 * الارتجاع يعكس قيد السند بتاريخ الارتجاع، والالغاء (تصحيح خطأ) بتاريخ السند ان كانت فترته مفتوحة.
 */
class ChequeService
{
    private const SOURCE_MODULE = 'Accounting';

    /**
     * التحصيل بسعر صرف يوم التحصيل (IAS 21.28): الفرق عن سعر يوم السند ربح او خسارة فرق عملة محققة.
     */
    public function markCleared(Cheque $cheque, int $clearingAccountId): Cheque
    {
        return DB::transaction(function () use ($cheque, $clearingAccountId) {
            $cheque = Cheque::query()->lockForUpdate()->findOrFail($cheque->id);

            // يُفحص بعد القفل حتى لا يُحصَّل الشيك مرتين او يُحصَّل بعد ارتجاعه في طلبين متزامنين.
            if ($cheque->status !== ChequeStatus::UNDER_COLLECTION) {
                throw new DomainException(__('Only cheques under collection can be marked as cleared.'));
            }

            $this->assertBankAccount($clearingAccountId);

            $date = now()->toDateString();
            $rates = app(CurrencyExchangeRateService::class);
            $rate = $rates->rateFor($cheque->currency_id, $date)
                ?? throw new DomainException(__('Exchange rate is missing for the cheque currency on the clearing date.'));

            $amount = round((float) $cheque->amount, 4);
            $holdingBase = round($amount * (float) $cheque->exchange_rate, 4);
            $bankBase = round($amount * $rate, 4);
            $isIncoming = $cheque->direction === ChequeDirection::INCOMING;
            $description = __('Cheque cleared').' '.$cheque->cheque_number;

            $line = fn (int $accountId, float $lineRate, bool $debit, float $base) => [
                'account_id' => $accountId,
                'branch_id' => $cheque->branch_id,
                'currency_id' => $cheque->currency_id,
                'exchange_rate' => $lineRate,
                'debit' => $debit ? $amount : 0,
                'credit' => $debit ? 0 : $amount,
                'debit_base' => $debit ? $base : 0,
                'credit_base' => $debit ? 0 : $base,
                'description' => $description,
                'created_by' => auth()->id(),
            ];

            $lines = [
                $line($clearingAccountId, $rate, $isIncoming, $bankBase),
                $line((int) $cheque->account_id, (float) $cheque->exchange_rate, ! $isIncoming, $holdingBase),
            ];

            // وارد: البنك اكثر من المقيد = ربح. صادر: البنك اكثر من المقيد = خسارة.
            $difference = round($bankBase - $holdingBase, 4);

            if ($difference != 0.0) {
                $isGain = $isIncoming ? $difference > 0 : $difference < 0;
                $lines[] = $this->exchangeDifferenceLine($cheque, abs($difference), $isGain, $description);
            }

            $journal = app(JournalEntryService::class);
            $entry = $journal->createDraft([
                'entry_date' => $date,
                'reference_no' => $cheque->cheque_number,
                'source_module' => self::SOURCE_MODULE,
                'source_type' => 'Cheque',
                'sourceable_id' => $cheque->id,
                'sourceable_type' => $cheque::class,
                'description' => $description,
                'created_by' => auth()->id(),
            ], $lines);

            $journal->post($entry);

            $cheque->update([
                'status' => ChequeStatus::CLEARED->value(),
                'clearing_account_id' => $clearingAccountId,
                'journal_entry_id' => $entry->id,
                'cleared_at' => now(),
            ]);

            return $cheque->refresh()->load(['client', 'account', 'clearingAccount', 'currency', 'journalEntry']);
        });
    }

    public function markBounced(Cheque $cheque): Cheque
    {
        return $this->reverseOriginalEntry($cheque, ChequeStatus::BOUNCED);
    }

    public function cancel(Cheque $cheque): Cheque
    {
        return $this->reverseOriginalEntry($cheque, ChequeStatus::CANCELLED);
    }

    private function reverseOriginalEntry(Cheque $cheque, ChequeStatus $targetStatus): Cheque
    {
        return DB::transaction(function () use ($cheque, $targetStatus) {
            $cheque = Cheque::query()->with('chequeable.journalEntry')->lockForUpdate()->findOrFail($cheque->id);

            // يُفحص بعد القفل: شيك حُصِّل للتو لا يُرتجع ولا يُلغى بنسخة قديمة منه.
            if ($cheque->status !== ChequeStatus::UNDER_COLLECTION) {
                throw new DomainException(__('Only cheques under collection can have their status changed.'));
            }

            $originalEntry = $cheque->chequeable?->journalEntry;

            if (! $originalEntry) {
                throw new DomainException(__('The original voucher journal entry could not be found.'));
            }

            $isBounce = $targetStatus === ChequeStatus::BOUNCED;
            $description = $isBounce
                ? __('Cheque bounced').' '.$cheque->cheque_number
                : __('Cheque cancelled').' '.$cheque->cheque_number;

            // الارتجاع حدث جديد يُقيَّد بتاريخ وقوعه؛ الالغاء تصحيح فيُعكس بتاريخ السند ان أمكن.
            app(JournalEntryService::class)->void($originalEntry, $description, $isBounce ? now()->toDateString() : null);

            $reversal = $originalEntry->reversals()->latest('id')->first();

            $cheque->update([
                'status' => $targetStatus->value(),
                'journal_entry_id' => $reversal?->id,
            ]);

            // السند الذي سقط شيكه يُلغى وتُفك تخصيصاته، والا بقيت فواتيره «مسددة» بينما عاد
            // الدين في حساب الطرف. قيده عُكس اعلاه فلا يُعكس مرة ثانية.
            match (true) {
                $cheque->chequeable instanceof ReceiptVoucher => app(ReceiptVoucherService::class)->cancel($cheque->chequeable, $description, true),
                $cheque->chequeable instanceof PaymentVoucher => app(PaymentVoucherService::class)->cancel($cheque->chequeable, $description, true),
                default => null,
            };

            return $cheque->refresh()->load(['client', 'account', 'currency', 'journalEntry']);
        });
    }

    private function assertBankAccount(int $accountId): void
    {
        $account = Account::query()->whereKey($accountId)->first(['id', 'cash_kind', 'is_postable', 'is_active']);

        if (! $account || ! $account->is_postable || $account->cash_kind !== CashAccountKind::BANK) {
            throw new DomainException(__('A cheque clears into a bank account only.'));
        }
    }

    /**
     * سطر فرق العملة بالعملة الاساسية على حساب ارباح او خسائر فروقات العملة.
     */
    private function exchangeDifferenceLine(Cheque $cheque, float $value, bool $isGain, string $description): array
    {
        $ledger = app(LedgerAccounts::class);

        return [
            'account_id' => $ledger->mapped($isGain ? LedgerAccounts::EXCHANGE_GAIN_KEY : LedgerAccounts::EXCHANGE_LOSS_KEY),
            'branch_id' => $cheque->branch_id,
            'currency_id' => app(CurrencyExchangeRateService::class)->baseCurrencyId(),
            'exchange_rate' => 1,
            'debit' => $isGain ? 0 : $value,
            'credit' => $isGain ? $value : 0,
            'description' => __('Exchange difference').' - '.$description,
            'created_by' => auth()->id(),
        ];
    }
}
