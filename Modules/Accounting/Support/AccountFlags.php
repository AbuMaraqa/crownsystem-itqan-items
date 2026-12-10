<?php

namespace Modules\Accounting\Support;

use Illuminate\Support\Facades\Schema;
use Modules\Accounting\Entities\Account;
use Modules\Accounting\Entities\AccountMapping;
use Modules\Accounting\Enums\CashAccountKind;

/**
 * علامات الحساب التي تقرأها القيود والسندات، من ربط الحسابات (مصدر واحد):
 *
 * - الحساب الرقابي (is_control): الذمم المدينة والدائنة والمخزون والبضاعة المستلمة غير المفوترة
 *   والشيكات تحت التحصيل وشيكات الدفع وفروعها. رصيده يُبنى من المستندات وحدها، فلا يقبل قيداً يدوياً.
 * - النقدية والبنك (cash_kind): وحدهما يقبلهما سند القبض والصرف، والبنك وحده يُحصَّل اليه الشيك.
 *
 * العلامة تُوضع على الحساب المربوط وكل فروعه عند حفظ الربط، والحساب الجديد يرث علامة ابيه.
 * لا تُزال علامة تلقائياً؛ المستخدم يغيّرها من نموذج الحساب.
 */
class AccountFlags
{
    /** @var list<array{0: string, 1: string}> */
    public const CONTROL_KEYS = [
        ['Core', 'customer_account_parent'],
        ['Core', 'supplier_account_parent'],
        ['Core', 'user_account_parent'],
        ['Items', 'accounts_receivable'],
        ['Items', 'accounts_payable'],
        ['Items', 'inventory'],
        ['Accounting', 'sales_invoice_receivable'],
        ['Accounting', 'purchase_invoice_payable'],
        ['Accounting', 'cheques_under_collection'],
        ['Accounting', 'cheques_payable'],
        ['Inventory', 'inventory'],
        ['Inventory', 'goods_received_not_invoiced'],
    ];

    /** @var array<string, CashAccountKind> */
    public const CASH_KEYS = [
        'Items.cash' => CashAccountKind::CASH,
        'Items.bank' => CashAccountKind::BANK,
    ];

    /**
     * يضع علامات كل الروابط الحالية (من الهجرة والبذور).
     */
    public static function sync(): void
    {
        if (! self::ready()) {
            return;
        }

        AccountMapping::query()->whereNotNull('account_id')->get()->each(fn (AccountMapping $mapping) => self::apply($mapping));
    }

    /**
     * علامة الربط على حسابه وفروعه (يُستدعى عند حفظ الربط).
     */
    public static function apply(AccountMapping $mapping): void
    {
        if (! $mapping->account_id || ! self::ready()) {
            return;
        }

        $key = $mapping->source_module.'.'.$mapping->source_key;
        $isControl = in_array([$mapping->source_module, $mapping->source_key], self::CONTROL_KEYS, true);
        $cashKind = self::CASH_KEYS[$key] ?? null;

        if (! $isControl && ! $cashKind) {
            return;
        }

        $account = Account::withTrashed()->find($mapping->account_id);

        if (! $account) {
            return;
        }

        $tree = Account::withTrashed()
            ->where(fn ($query) => $query->whereKey($account->id)->when(filled($account->path), fn ($query) => $query->orWhere('path', 'like', $account->path.'%')));

        if ($isControl) {
            (clone $tree)->where('is_control', false)->update(['is_control' => true]);
        }

        if ($cashKind) {
            (clone $tree)->whereNull('cash_kind')->update(['cash_kind' => $cashKind->value]);
        }
    }

    /**
     * العمودان موجودان (الهجرات القديمة تنشئ حسابات وروابط قبل اضافتهما).
     */
    public static function ready(): bool
    {
        // تُحفظ «جاهز» فقط: قبل هجرة العمودين قد يُحفظ ربط، ثم يُضاف العمودان في نفس التشغيل.
        static $ready = false;

        return $ready = $ready || (Schema::hasColumn((new Account)->getTable(), 'is_control')
            && Schema::hasColumn((new Account)->getTable(), 'cash_kind'));
    }
}
