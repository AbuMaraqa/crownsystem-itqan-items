<?php

namespace Modules\Accounting\Support;

use DomainException;
use Modules\Accounting\Entities\Account;
use Modules\Accounting\Entities\Cheque;
use Modules\Accounting\Enums\AccountingPaymentMethod;
use Modules\Accounting\Enums\CashAccountKind;
use Modules\Accounting\Enums\ChequeDirection;
use Modules\Accounting\Enums\ChequeStatus;
use Modules\Accounting\Services\LedgerAccounts;

/**
 * حساب سند القبض والصرف، مصدر واحد للسندين ولطلبهما:
 *
 * - النقد والتحويل: حساب نقدية او بنك (cash_kind) فقط.
 * - الشيك: حساب الشيكات من الربط — «شيكات تحت التحصيل» للوارد و«شيكات الدفع» للصادر — حتى يُحصَّل الى البنك.
 */
class CashAccounts
{
    public static function isCashOrBank(?int $accountId): bool
    {
        if (! $accountId) {
            return false;
        }

        $account = Account::query()->whereKey($accountId)->first(['id', 'cash_kind', 'is_postable', 'is_active']);

        return $account && $account->is_postable && $account->is_active && $account->cash_kind instanceof CashAccountKind;
    }

    /**
     * الحساب الذي يُقيَّد عليه السند حسب طريقة الدفع.
     */
    public static function voucherAccountId(AccountingPaymentMethod $method, ChequeDirection $direction, ?int $chosenAccountId): int
    {
        if ($method === AccountingPaymentMethod::CHEQUE) {
            return app(LedgerAccounts::class)->mapped($direction === ChequeDirection::INCOMING
                ? LedgerAccounts::CHEQUES_UNDER_COLLECTION_KEY
                : LedgerAccounts::CHEQUES_PAYABLE_KEY);
        }

        if (! self::isCashOrBank($chosenAccountId)) {
            throw new DomainException(__('A voucher accepts only a cash or bank account.'));
        }

        return (int) $chosenAccountId;
    }

    /**
     * شيك قائم بنفس الرقم والبنك والاتجاه يعني ادخالاً مكرراً؛ الشيك المرتجع او الملغى يجوز تقديمه ثانية.
     */
    public static function assertNoOpenCheque(?string $number, ?string $bank, ChequeDirection $direction): void
    {
        $open = Cheque::query()
            ->where('cheque_number', $number)
            ->where('direction', $direction->value())
            ->when(filled($bank), fn ($query) => $query->where('bank_name', $bank), fn ($query) => $query->whereNull('bank_name'))
            ->whereIn('status', [ChequeStatus::UNDER_COLLECTION->value(), ChequeStatus::CLEARED->value()])
            ->exists();

        if ($open) {
            throw new DomainException(__('This cheque is already recorded and has not bounced or been cancelled.'));
        }
    }
}
