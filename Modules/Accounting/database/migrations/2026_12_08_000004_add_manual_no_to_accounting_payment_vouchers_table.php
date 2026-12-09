<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «الرقم اليدوي»: رقم حر من المورد او من دفتر ورقي بجانب رقم المستند الآلي، يُعرض ويُطبع ويُبحث به.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $tableName = config('accounting.table_prefix').'payment_vouchers';

        if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'manual_no')) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->string('manual_no', 100)->nullable()->after('reference_no');
                $table->index('manual_no', 'acct_payment_vouchers_manual_no_idx');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $tableName = config('accounting.table_prefix').'payment_vouchers';

        if (Schema::hasColumn($tableName, 'manual_no')) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->dropIndex('acct_payment_vouchers_manual_no_idx');
                $table->dropColumn('manual_no');
            });
        }
    }
};
