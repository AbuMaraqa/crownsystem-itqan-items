<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Modules\Accounting\Support\InventoryPermissions;
use Modules\Accounting\Support\ProductionPermissions;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * صلاحيتان (IAS 2 وضبط الصلاحيات):
 * - «Stock Adjustment Cost Update»: كلفة تُكتب يدوياً على زيادة تسوية او جرد.
 * - «Production Order Reopen»: اعادة فتح امر انتاج مكتمل، وكانت تمر بصلاحية الانهاء. كل دور كان
 *   يملك «Production Order Complete» يأخذها حتى لا يتغير ما يقدر عليه احد اليوم؛ تُسحب من الادوار بعدها.
 */
return new class extends Migration
{
    public function up(): void
    {
        InventoryPermissions::sync();
        ProductionPermissions::sync();

        if (! Schema::hasTable('roles')) {
            return;
        }

        Role::query()
            ->where('guard_name', 'web')
            ->whereHas('permissions', fn ($query) => $query->where('name', 'Production Order Complete'))
            ->get()
            ->each(fn (Role $role) => $role->givePermissionTo(ProductionPermissions::REOPEN_PERMISSION));

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        //
    }
};
