<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * من ألغى القيد ومتى ولماذا: القيد الملغى بقيد عكسي يحمل اثر الالغاء بنفسه (مسار التدقيق).
 */
return new class extends Migration
{
    public function up(): void
    {
        $tableName = config('accounting.table_prefix').'journal_entries';

        if (! Schema::hasTable($tableName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            if (! Schema::hasColumn($tableName, 'voided_by')) {
                $table->foreignId('voided_by')->nullable()->constrained('users', 'id', 'acct_je_voided_by_fk')->restrictOnDelete();
            }

            if (! Schema::hasColumn($tableName, 'voided_at')) {
                $table->timestamp('voided_at')->nullable();
            }

            if (! Schema::hasColumn($tableName, 'void_reason')) {
                $table->text('void_reason')->nullable();
            }
        });
    }

    public function down(): void
    {
        $tableName = config('accounting.table_prefix').'journal_entries';

        Schema::table($tableName, function (Blueprint $table) use ($tableName) {
            if (Schema::hasColumn($tableName, 'voided_by')) {
                $table->dropForeign('acct_je_voided_by_fk');
            }

            foreach (['voided_by', 'voided_at', 'void_reason'] as $column) {
                if (Schema::hasColumn($tableName, $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
