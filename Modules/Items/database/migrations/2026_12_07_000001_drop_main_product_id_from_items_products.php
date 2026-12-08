<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * لا صنف رئيسي وهمي بعد الآن: الصنف (المقطع) أبو أصناف ألوانه بـ parent_id، وكيلو كل لون وقيمته على
 * لون تصنيفه (التصنيف × اللون). عمود main_product_id يُحذف مع مفتاحه وفهرس عدّ القائمة الذي يشمله،
 * ويُعاد الفهرس على (parent_id, deleted_at). يعمل على PostgreSQL و MySQL، ويُعاد تشغيله بأمان.
 */
return new class extends Migration
{
    private const FOREIGN_KEY = 'items_products_main_product_id_foreign';

    private const LIST_COUNT_INDEX = 'items_products_list_count_idx';

    public function up(): void
    {
        $table = config('items.table_prefix').'products';

        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'main_product_id')) {
            return;
        }

        $hasForeignKey = collect(Schema::getForeignKeys($table))->contains(fn (array $key): bool => $key['name'] === self::FOREIGN_KEY);

        Schema::table($table, function (Blueprint $blueprint) use ($hasForeignKey): void {
            if ($hasForeignKey) {
                $blueprint->dropForeign(self::FOREIGN_KEY);
            }
        });

        // MySQL يُبقي فهرس المفتاح الاجنبي باسمه بعد حذف المفتاح؛ PostgreSQL لا يُنشئه.
        foreach ([self::FOREIGN_KEY, self::LIST_COUNT_INDEX] as $index) {
            if (Schema::hasIndex($table, $index)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($index));
            }
        }

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('main_product_id'));

        if (! Schema::hasIndex($table, self::LIST_COUNT_INDEX)) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index(['parent_id', 'deleted_at'], self::LIST_COUNT_INDEX));
        }
    }

    public function down(): void
    {
        $table = config('items.table_prefix').'products';

        if (! Schema::hasTable($table) || Schema::hasColumn($table, 'main_product_id')) {
            return;
        }

        if (Schema::hasIndex($table, self::LIST_COUNT_INDEX)) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex(self::LIST_COUNT_INDEX));
        }

        Schema::table($table, function (Blueprint $blueprint) use ($table): void {
            $blueprint->foreignId('main_product_id')
                ->nullable()
                ->after('parent_id')
                ->constrained($table, 'id', self::FOREIGN_KEY)
                ->nullOnDelete();
            $blueprint->index(['parent_id', 'main_product_id', 'deleted_at'], self::LIST_COUNT_INDEX);
        });
    }
};
