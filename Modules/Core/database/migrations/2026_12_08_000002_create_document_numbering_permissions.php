<?php

use Illuminate\Database\Migrations\Migration;
use Modules\Core\Support\DocumentNumberingPermissions;

/**
 * صلاحيات صفحة «إعدادات الترقيم» تُنشأ مع الترحيل وتُمنح لـ Super Admin.
 */
return new class extends Migration
{
    public function up(): void
    {
        DocumentNumberingPermissions::sync();
    }

    public function down(): void
    {
        //
    }
};
