<?php

use App\Models\UnitKerja;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Memecah role PPTK menjadi PPTK_KEC & PPTK_KEL serta menyelaraskan permission SEKMAT dengan VERIFIKATOR.
     */
    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $rolePermissions = User::defaultRolePermissions();

        foreach (['PPTK_KEC', 'PPTK_KEL', 'SEKMAT', 'VERIFIKATOR'] as $roleName) {
            $perms = $rolePermissions[$roleName] ?? [];
            foreach ($perms as $permName) {
                Permission::firstOrCreate([
                    'name' => $permName,
                    'guard_name' => 'web',
                ]);
            }

            $role = Role::firstOrCreate([
                'name' => $roleName,
                'guard_name' => 'web',
            ]);
            $role->syncPermissions($perms);
        }

        $unitTypes = UnitKerja::query()->pluck('tipe', 'id');

        User::query()->where('role', 'PPTK')->each(function (User $user) use ($unitTypes): void {
            $unitTipe = $user->unit_kerja_id !== null ? ($unitTypes[$user->unit_kerja_id] ?? null) : null;
            $newRole = $unitTipe === 'KECAMATAN' ? 'PPTK_KEC' : 'PPTK_KEL';

            $user->forceFill(['role' => $newRole])->saveQuietly();
            $user->syncRoles([$newRole]);
        });

        User::query()->where('role', 'SEKMAT')->each(function (User $user): void {
            $user->syncRoles(['SEKMAT']);
        });

        Role::where('name', 'PPTK')->where('guard_name', 'web')->delete();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /**
     * Mengembalikan role PPTK_KEC & PPTK_KEL menjadi PPTK serta SEKMAT ke read-only.
     */
    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $pptkPerms = User::defaultRolePermissions('PPTK_KEC');
        foreach ($pptkPerms as $permName) {
            Permission::firstOrCreate([
                'name' => $permName,
                'guard_name' => 'web',
            ]);
        }

        $pptkRole = Role::firstOrCreate(['name' => 'PPTK', 'guard_name' => 'web']);
        $pptkRole->syncPermissions($pptkPerms);

        User::query()->whereIn('role', ['PPTK_KEC', 'PPTK_KEL'])->each(function (User $user): void {
            $user->forceFill(['role' => 'PPTK'])->saveQuietly();
            $user->syncRoles(['PPTK']);
        });

        Role::whereIn('name', ['PPTK_KEC', 'PPTK_KEL'])->where('guard_name', 'web')->delete();

        $sekmatRole = Role::firstOrCreate(['name' => 'SEKMAT', 'guard_name' => 'web']);
        $sekmatRole->syncPermissions([
            'kuitansi.view',
            'bundle.view',
            'budget.view',
            'dashboard.view_all',
        ]);

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
