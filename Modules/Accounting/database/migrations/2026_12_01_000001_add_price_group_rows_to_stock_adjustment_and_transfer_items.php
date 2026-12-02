<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * سطر مجموعة السعر في التسوية (والرصيد الافتتاحي والجرد) والتحويل المخزني: كيلو (التصنيف × اللون)
 * وقيمته بلا صنف (product_id فارغ)، كما يُحمل رصيد الكيلو على المجموعة في دفتر المخزون، وألوانها
 * سطور اصناف بالعدد بلا قيمة. يُمنع حذف مجموعة سعر عليها سطور مستندات.
 */
return new class extends Migration
{
    /** @var array<string, string> الجدول => اسم المفتاح */
    private const TABLES = [
        'stock_adjustment_items' => 'acct_sa_items_cat_fin_fk',
        'stock_transfer_items' => 'acct_st_items_cat_fin_fk',
    ];

    public function up(): void
    {
        $prefix = config('accounting.table_prefix');
        $groups = config('items.table_prefix').'category_finishes';

        foreach (self::TABLES as $table => $foreignKey) {
            if (! Schema::hasTable($prefix.$table) || Schema::hasColumn($prefix.$table, 'category_finish_id')) {
                continue;
            }

            Schema::table($prefix.$table, function (Blueprint $blueprint) use ($groups, $foreignKey) {
                $blueprint->unsignedBigInteger('product_id')->nullable()->change();
                $blueprint->foreignId('category_finish_id')->nullable()->after('product_id')
                    ->constrained($groups, 'id', $foreignKey)->restrictOnDelete();
            });
        }
    }

    /**
     * لا يُحذف سطر مجموعة مرحَّل بصمت: التراجع يُرفض ما دام في احد الجدولين سطر بلا صنف، ويُفحص
     * الجدولان قبل تعديل ايّ منهما فلا يبقى احدهما معدّلاً والآخر لا.
     */
    public function down(): void
    {
        $prefix = config('accounting.table_prefix');
        $tables = array_filter(
            self::TABLES,
            fn (string $foreignKey, string $table) => Schema::hasTable($prefix.$table) && Schema::hasColumn($prefix.$table, 'category_finish_id'),
            ARRAY_FILTER_USE_BOTH,
        );

        foreach (array_keys($tables) as $table) {
            if (DB::table($prefix.$table)->whereNull('product_id')->exists()) {
                throw new RuntimeException("{$prefix}{$table} has price-group rows (no product_id); remove them before rolling back.");
            }
        }

        foreach ($tables as $table => $foreignKey) {
            Schema::table($prefix.$table, function (Blueprint $blueprint) use ($foreignKey) {
                $blueprint->dropForeign($foreignKey);
                $blueprint->dropColumn('category_finish_id');
                $blueprint->unsignedBigInteger('product_id')->nullable(false)->change();
            });
        }
    }
};
