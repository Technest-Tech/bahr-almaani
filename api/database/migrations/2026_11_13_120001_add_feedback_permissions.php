<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Who triages the team's reports. Everyone signed in may send one and follow their
 * own; only `feedback.manage` sees everyone's and changes status.
 *
 * Granted here as well as in RolesAndPermissionsSeeder because deploy.sh migrates
 * but never seeds.
 */
return new class extends Migration
{
    private const GRANTS = [
        'feedback.manage' => ['admin'],
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::GRANTS as $name => $roles) {
            $permission = Permission::findOrCreate($name, 'web');

            Role::query()
                ->whereIn('name', $roles)
                ->where('guard_name', 'web')
                ->get()
                ->each(fn (Role $role) => $role->givePermissionTo($permission));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()
            ->whereIn('name', array_keys(self::GRANTS))
            ->where('guard_name', 'web')
            ->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
