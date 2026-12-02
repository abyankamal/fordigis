<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $rolePermissionsMap = User::defaultRolePermissions();

        $allPermissions = collect($rolePermissionsMap)
            ->flatten()
            ->unique()
            ->values();

        foreach ($allPermissions as $permName) {
            Permission::firstOrCreate(['name' => $permName, 'guard_name' => 'web']);
        }

        foreach ($rolePermissionsMap as $roleName => $perms) {
            $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
            $role->syncPermissions($perms);
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $preMigrationMap = [
            'BPP' => [
                'kuitansi.view',
                'kuitansi.create',
                'kuitansi.edit',
                'kuitansi.submit_pptk',
                'kuitansi.recall',
                'bundle.view',
                'bundle.create',
                'bundle.unbundle',
                'budget.manage',
            ],
            'BP' => [
                'kuitansi.view',
                'kuitansi.create',
                'kuitansi.edit',
                'kuitansi.submit_pptk',
                'verification.queue',
                'verification.audit',
                'verification.process_action',
                'verification.generate_qr',
                'bundle.view',
                'bundle.create',
                'bundle.unbundle',
                'bundle.record_sp2d',
                'budget.manage',
                'rekap_belanja_operasi.manage',
            ],
            'PPTK' => [
                'kuitansi.view',
                'kuitansi.pptk_approve',
                'kuitansi.pptk_reject',
                'verification.queue',
                'verification.audit',
            ],
            'VERIFIKATOR' => [
                'kuitansi.view',
                'kuitansi.create',
                'kuitansi.edit',
                'kuitansi.submit_pptk',
                'verification.queue',
                'verification.audit',
                'verification.process_action',
                'verification.generate_qr',
                'bundle.view',
                'user.manage',
                'budget.manage',
                'rekap_belanja_operasi.manage',
                'dashboard.view_all',
            ],
            'LURAH' => [
                'kuitansi.view',
                'bundle.view',
                'budget.view',
            ],
            'KPA' => [
                'kuitansi.view',
                'bundle.view',
                'budget.view',
                'dashboard.view_all',
            ],
        ];

        foreach ($preMigrationMap as $roleName => $perms) {
            $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'web']);
            $role->syncPermissions($perms);
        }

        User::where('role', 'SEKMAT')->get()->each(function (User $user): void {
            $user->syncRoles([]);
        });

        Role::where('name', 'SEKMAT')->where('guard_name', 'web')->delete();
        Permission::whereIn('name', ['pegawai.manage', 'tax_settlement.manage'])
            ->where('guard_name', 'web')
            ->delete();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
