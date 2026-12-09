<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * حذف مستخدم او فرع لا يعيد كتابة الدفاتر (معايير IFRS - GL C2):
 *
 * - المرحِّل ومنشئ القيد وسطوره، فرع سطر القيد، صاحب حساب الطرف، طرف المستند المحاسبي،
 *   ومنشئ الفرع: كانت تُفرَّغ (او تُحذف مع الفرع) عند حذف المستخدم؛ صارت تمنع الحذف (restrict).
 * - فرع المستخدم: كان حذف الفرع يحذف مستخدميه (cascade)؛ صار يفرّغ الحقل فقط (set null).
 *
 * اسماء المفاتيح الحالية تُقرأ من القاعدة (Schema::getForeignKeys) فتعمل على MySQL و PostgreSQL،
 * والمفتاح الذي على القاعدة المطلوبة اصلاً لا يُمس، فالهجرة قابلة لاعادة التشغيل.
 */
return new class extends Migration
{
    /**
     * @return list<array{0: string, 1: string, 2: string, 3: string}> [الجدول، العمود، الجدول المرجعي، restrict|set null]
     */
    private function rules(): array
    {
        $accounting = config('accounting.table_prefix');
        $branches = config('branch.table_prefix').'branches';

        $rules = [
            [$accounting.'journal_entries', 'created_by', 'users', 'restrict'],
            [$accounting.'journal_entries', 'posted_by', 'users', 'restrict'],
            [$accounting.'journal_lines', 'created_by', 'users', 'restrict'],
            [$accounting.'journal_lines', 'branch_id', $branches, 'restrict'],
            [$accounting.'accounts', 'user_id', 'users', 'restrict'],
            [$branches, 'created_by', 'users', 'restrict'],
            ['users', 'branch_id', $branches, 'set null'],
        ];

        foreach (['sales_invoices', 'sales_returns', 'purchase_invoices', 'purchase_returns', 'receipt_vouchers', 'payment_vouchers', 'cheques', 'goods_receipts', 'delivery_notes'] as $document) {
            $rules[] = [$accounting.$document, 'client_id', 'users', 'restrict'];
        }

        return $rules;
    }

    public function up(): void
    {
        foreach ($this->rules() as [$table, $column, $foreignTable, $onDelete]) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column) || ! Schema::hasTable($foreignTable)) {
                continue;
            }

            $existing = collect(Schema::getForeignKeys($table))->first(fn (array $key) => $key['columns'] === [$column]);
            $current = strtolower((string) ($existing['on_delete'] ?? ''));
            $satisfied = $onDelete === 'set null' ? $current === 'set null' : in_array($current, ['restrict', 'no action'], true);

            if ($existing && $satisfied) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($existing, $table, $column, $foreignTable, $onDelete) {
                if ($existing) {
                    $blueprint->dropForeign($existing['name']);
                }

                $key = $blueprint->foreign($column, substr($table, 0, 40).'_'.$column.'_rfk')->references('id')->on($foreignTable);
                $onDelete === 'set null' ? $key->nullOnDelete() : $key->restrictOnDelete();
            });
        }
    }

    /**
     * لا رجوع: القاعدة القديمة (تفريغ او حذف متسلسل) هي الخلل الذي تصلحه الهجرة.
     */
    public function down(): void {}
};
