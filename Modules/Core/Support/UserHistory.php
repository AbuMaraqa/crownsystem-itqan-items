<?php

namespace Modules\Core\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Entities\User;

/**
 * هل للمستخدم اثر في الدفاتر او المستندات او الفروع؟ من له اثر لا يُحذف، لان حذفه يفرّغ
 * طرف المستند او المرحِّل او يحذف الفرع (معايير IFRS - GL C2). مصدر واحد لشاشة المستخدمين
 * والواجهة البرمجية (UserService::delete).
 */
class UserHistory
{
    /** المستندات المحاسبية والمخزنية: طرفها ومنشئها ومرحّلها وملغيها. */
    private const DOCUMENTS = [
        'sales_invoices', 'sales_returns', 'purchase_invoices', 'purchase_returns',
        'receipt_vouchers', 'payment_vouchers', 'cheques', 'goods_receipts', 'delivery_notes',
        'stock_adjustments', 'stock_transfers', 'production_orders', 'period_closing_vouchers', 'payment_allocations',
    ];

    private const DOCUMENT_COLUMNS = ['client_id', 'created_by', 'posted_by', 'cancelled_by'];

    public static function exists(User $user): bool
    {
        $accounting = config('accounting.table_prefix');

        $references = [
            [$accounting.'journal_entries', ['created_by', 'posted_by', 'voided_by']],
            [$accounting.'journal_lines', ['created_by']],
            [config('branch.table_prefix').'branches', ['created_by']],
        ];

        foreach (self::DOCUMENTS as $document) {
            $references[] = [$accounting.$document, self::DOCUMENT_COLUMNS];
        }

        foreach ($references as [$table, $columns]) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $columns = array_values(array_filter($columns, fn (string $column) => Schema::hasColumn($table, $column)));

            if ($columns === []) {
                continue;
            }

            $used = DB::table($table)->where(function ($query) use ($columns, $user) {
                foreach ($columns as $column) {
                    $query->orWhere($column, $user->id);
                }
            })->exists();

            if ($used) {
                return true;
            }
        }

        // حساب الطرف عليه قيود (ولو انشأها غيره).
        return DB::table($accounting.'accounts')
            ->where('user_id', $user->id)
            ->whereExists(fn ($query) => $query->select(DB::raw(1))->from($accounting.'journal_lines')->whereColumn($accounting.'journal_lines.account_id', $accounting.'accounts.id'))
            ->exists();
    }
}
