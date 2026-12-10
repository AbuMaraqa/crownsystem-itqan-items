<?php

namespace Modules\Accounting\Support;

use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * صلاحيات اوامر الانتاج. اعادة فتح امر مكتمل تعكس مخزونه وقيده، فلها صلاحيتها لا صلاحية الانهاء.
 */
class ProductionPermissions
{
    public const REOPEN_PERMISSION = 'Production Order Reopen';

    public const GROUPS = [
        'Production Order Management' => [
            'Production Order View List',
            'Production Order Create',
            'Production Order Update',
            'Production Order Delete',
            'Production Order View',
            'Production Order Start',
            'Production Order Complete',
            self::REOPEN_PERMISSION,
            'Production Order Cancel',
        ],
    ];

    public static function sync(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $role = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $hasModuleName = Schema::hasColumn('permissions', 'module_name');

        foreach (self::GROUPS as $moduleName => $names) {
            foreach ($names as $name) {
                Permission::firstOrCreate(
                    ['name' => $name, 'guard_name' => 'web'],
                    $hasModuleName ? ['module_name' => $moduleName] : []
                );

                $role->givePermissionTo($name);
            }
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
}
