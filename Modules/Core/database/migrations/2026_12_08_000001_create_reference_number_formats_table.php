<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * إعدادات ترقيم كل نوع مستند (صفحة «إعدادات الترقيم»): البادئة، عدد الخانات، متى يعود العدّاد
 * (سنوياً او شهرياً او لا يعود)، وعدّاد لكل فرع. نوع بلا صف يأخذ القيم الافتراضية من
 * Modules\Core\Support\DocumentTypes. العدّادات نفسها في reference_sequences.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('reference_number_formats')) {
            return;
        }

        Schema::create('reference_number_formats', function (Blueprint $table) {
            $table->id();
            $table->string('document_type', 64)->unique('reference_number_formats_type_unique');
            $table->string('prefix', 20)->default('');
            $table->unsignedTinyInteger('digits')->default(5);
            $table->string('reset', 16)->default('yearly');
            $table->boolean('per_branch')->default(false);
            $table->foreignId('updated_by')->nullable()->constrained('users', 'id', 'reference_number_formats_updated_by_fk')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reference_number_formats');
    }
};
