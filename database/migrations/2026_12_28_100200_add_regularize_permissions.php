<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Aditiva e idempotente: crea sales.regularize y purchases.regularize y los da a
 * developer, admin y emprendedor SIN re-sincronizar. Staff NO: registrar con fecha
 * pasada mueve la caja y el libro de días ya cerrados.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['sales.regularize', 'purchases.regularize'];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        foreach (['developer', 'admin', 'emprendedor'] as $role) {
            Role::where('name', $role)->where('guard_name', 'web')->first()?->givePermissionTo(self::PERMISSIONS);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // No-op: no revocar permisos en un rollback.
    }
};
