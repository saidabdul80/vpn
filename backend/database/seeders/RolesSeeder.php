<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** Admin roles (guard "admin"). Idempotent. */
class RolesSeeder extends Seeder
{
    public const ROLES = [
        'super_admin' => ['codes.manage', 'servers.manage', 'stats.view', 'audit.view'],
        'ops' => ['servers.manage', 'stats.view'],
        'support' => ['codes.manage', 'stats.view'],
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        foreach (array_unique(array_merge(...array_values(self::ROLES))) as $p) {
            Permission::findOrCreate($p, 'admin');
        }
        foreach (self::ROLES as $role => $perms) {
            Role::findOrCreate($role, 'admin')->syncPermissions($perms);
        }
    }
}
