<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * اصناف أمر الإنتاج تُدخل بجدول الاصناف الموحد كطلبيات البيع والشراء: سطر مجموعة سعر
 * (التصنيف × اللون) بلا صنف، وزنه الفعلي، وقطعه (ألوان المقاطع) في جدول خاص بها.
 */
return new class extends Migration
{
    public function up(): void
    {
        $prefix = config('accounting.table_prefix');
        $materials = $prefix.'production_order_materials';
        $pieces = $prefix.'production_order_material_pieces';

        Schema::table($materials, function (Blueprint $table) use ($materials): void {
            if (! Schema::hasColumn($materials, 'category_finish_id')) {
                $table->foreignId('category_finish_id')->nullable()->after('product_id')
                    ->constrained(config('items.table_prefix').'category_finishes', indexName: 'acct_prod_mat_group_fk')->nullOnDelete();
            }

            if (! Schema::hasColumn($materials, 'actual_weight')) {
                $table->decimal('actual_weight', 18, 4)->nullable()->after('weight');
            }

            if (! Schema::hasColumn($materials, 'total_weight')) {
                $table->decimal('total_weight', 18, 4)->default(0)->after('actual_weight');
            }
        });

        if (Schema::hasTable($pieces)) {
            return;
        }

        Schema::create($pieces, function (Blueprint $table) use ($materials): void {
            $table->id();
            $table->foreignId('production_order_material_id')->constrained($materials, indexName: 'acct_prod_mat_pieces_mat_fk')->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained(config('items.table_prefix').'products', indexName: 'acct_prod_mat_pieces_product_fk')->nullOnDelete();
            $table->string('barcode')->nullable();
            $table->string('description')->nullable();
            $table->decimal('piece_count', 18, 4)->default(1);
            $table->decimal('piece_length', 18, 4)->nullable();
            $table->decimal('weight_per_meter', 18, 4)->nullable();
            $table->decimal('total_weight', 18, 4)->default(0);
            $table->unsignedInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users', indexName: 'acct_prod_mat_pieces_creator_fk')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        $prefix = config('accounting.table_prefix');
        Schema::dropIfExists($prefix.'production_order_material_pieces');

        Schema::table($prefix.'production_order_materials', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('category_finish_id');
            $table->dropColumn(['actual_weight', 'total_weight']);
        });
    }
};
