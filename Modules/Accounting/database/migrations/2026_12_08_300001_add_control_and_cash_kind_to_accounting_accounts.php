<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Accounting\Support\AccountFlags;

/**
 * علامتان على الحساب (معايير IFRS - ضوابط الاستاذ العام):
 * - is_control: حساب رقابي (ذمم، مخزون، بضاعة غير مفوترة، شيكات) لا يقبل قيداً يدوياً.
 * - cash_kind: نقدية (1) او بنك (2)؛ وحدهما يقبلهما سند القبض والصرف وتحصيل الشيك.
 * تُوضع العلامات من ربط الحسابات الحالي على الحساب المربوط وفروعه.
 */
return new class extends Migration
{
    public function up(): void
    {
        $tableName = config('accounting.table_prefix').'accounts';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            if (! Schema::hasColumn($tableName, 'is_control')) {
                $table->boolean('is_control')->default(false)->after('is_postable');
            }

            if (! Schema::hasColumn($tableName, 'cash_kind')) {
                $table->unsignedTinyInteger('cash_kind')->nullable()->after('is_control');
            }
        });

        AccountFlags::sync();
    }

    public function down(): void
    {
        $tableName = config('accounting.table_prefix').'accounts';

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            foreach (['cash_kind', 'is_control'] as $column) {
                if (Schema::hasColumn($tableName, $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
