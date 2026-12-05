<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * رقم اللون في التصنيف تابع لرقم التصنيف: ألوان التصنيف 00448 هي 00448-1، 00448-2 ... ويُبحث به.
 * الرقم (number) تسلسل داخل التصنيف، والتصنيف يحفظ آخر رقم أعطاه (last_colour_number) فلا
 * يُعاد رقم لون حُذف. الألوان القائمة تُرقَّم بترتيب إضافتها.
 */
return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('items.table_prefix');
        $groups = $prefix.'category_finishes';
        $categories = $prefix.'categories';

        if (! Schema::hasTable($groups) || ! Schema::hasTable($categories)) {
            return;
        }

        if (! Schema::hasColumn($groups, 'number')) {
            Schema::table($groups, fn (Blueprint $table) => $table->unsignedInteger('number')->nullable()->after('finish_id'));
        }

        if (! Schema::hasColumn($categories, 'last_colour_number')) {
            Schema::table($categories, fn (Blueprint $table) => $table->unsignedInteger('last_colour_number')->default(0));
        }

        DB::transaction(function () use ($groups, $categories): void {
            DB::table($groups)->whereNull('number')->orderBy('category_id')->orderBy('id')->get(['id', 'category_id'])
                ->groupBy('category_id')
                ->each(function ($rows, $categoryId) use ($groups): void {
                    $next = (int) DB::table($groups)->where('category_id', $categoryId)->max('number');

                    foreach ($rows as $row) {
                        DB::table($groups)->where('id', $row->id)->update(['number' => ++$next]);
                    }
                });

            DB::table($groups)->select('category_id', DB::raw('MAX(number) as highest'))->groupBy('category_id')->get()
                ->each(fn ($row) => DB::table($categories)->where('id', $row->category_id)->where('last_colour_number', '<', (int) $row->highest)->update(['last_colour_number' => (int) $row->highest]));
        });

        if (! Schema::hasIndex($groups, 'items_cat_fin_number_unique')) {
            Schema::table($groups, fn (Blueprint $table) => $table->unique(['category_id', 'number'], 'items_cat_fin_number_unique'));
        }
    }

    public function down(): void
    {
        $prefix = config('items.table_prefix');
        $groups = $prefix.'category_finishes';

        if (Schema::hasIndex($groups, 'items_cat_fin_number_unique')) {
            Schema::table($groups, fn (Blueprint $table) => $table->dropUnique('items_cat_fin_number_unique'));
        }

        if (Schema::hasColumn($groups, 'number')) {
            Schema::table($groups, fn (Blueprint $table) => $table->dropColumn('number'));
        }

        if (Schema::hasColumn($prefix.'categories', 'last_colour_number')) {
            Schema::table($prefix.'categories', fn (Blueprint $table) => $table->dropColumn('last_colour_number'));
        }
    }
};
