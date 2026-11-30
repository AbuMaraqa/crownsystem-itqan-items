<?php

use Illuminate\Database\Migrations\Migration;
use Modules\Core\Support\CalendarPermissions;

/**
 * صلاحية صفحة التقويم تُنشأ مع الترحيل وتمنح لكل الادوار الموجودة.
 */
return new class extends Migration
{
    public function up(): void
    {
        CalendarPermissions::sync();
    }

    public function down(): void
    {
        //
    }
};
