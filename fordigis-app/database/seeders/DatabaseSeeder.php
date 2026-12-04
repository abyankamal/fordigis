<?php

namespace Database\Seeders;

use App\Models\PptkSubkegiatanAssignment;
use App\Models\UnitKerja;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Reset cached roles and permissions
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        // 1. Seed Master Data Unit Kerja & Checklist terlebih dahulu
        $this->call([
            UnitKerjaSeeder::class,
            PegawaiSeeder::class,
            MasterChecklistSeeder::class,
            ComplianceRulesSeeder::class,
        ]);

        $kecamatan = UnitKerja::where('tipe', 'KECAMATAN')->first();
        $pataruman = UnitKerja::where('nama_unit', 'Kelurahan Pataruman')->first();
        $sukagalih = UnitKerja::where('nama_unit', 'Kelurahan Sukagalih')->first();

        // 2. Setup Permissions & Roles dari Single Source of Truth (User::defaultRolePermissions)
        $rolePermissionsMap = User::defaultRolePermissions();

        // Kumpulkan seluruh permission unik dari seluruh role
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

        // 3. Otomatis jalankan import RAK jika file tersedia
        $rakFilename = 'RAK_Belanja_7.01.0.00.0.00.41.0000 - Kecamatan Tarogong Kidul.xlsx';
        $rakPath = collect([
            storage_path('app/rak/'.$rakFilename),
            base_path('../'.$rakFilename),
        ])->first(fn (string $path) => file_exists($path));

        if ($rakPath) {
            $this->command->call('sitaliti:import-rak', ['file' => $rakPath]);
        }

        // 4. Akun Resmi Percontohan Sesuai Struktur Brief SI-TALITI v2.0
        $officialUsers = [
            // --- Akun Tingkat Kecamatan ---
            [
                'name' => 'Bendahara Pengeluaran (BP) Kecamatan',
                'username' => 'bp',
                'email' => null,
                'role' => 'BP',
                'unit_kerja_id' => $kecamatan?->id,
            ],
            [
                'name' => 'Pejabat Pelaksana Teknis Kegiatan (PPTK) Kecamatan',
                'username' => 'pptk',
                'email' => null,
                'role' => 'PPTK_KEC',
                'unit_kerja_id' => $kecamatan?->id,
                'assignment_subkegiatan' => '7.01.01.2.01.0001',
            ],
            [
                'name' => 'Kasubag Keuangan (PPK Kecamatan)',
                'username' => 'kasubag.keuangan',
                'email' => null,
                'role' => 'VERIFIKATOR',
                'unit_kerja_id' => $kecamatan?->id,
            ],
            [
                'name' => 'Camat Tarogong Kidul (KPA)',
                'username' => 'camat',
                'email' => null,
                'role' => 'KPA',
                'unit_kerja_id' => $kecamatan?->id,
            ],
            [
                'name' => 'Sekretaris Kecamatan (Sekmat)',
                'username' => 'sekmat',
                'email' => null,
                'role' => 'SEKMAT',
                'unit_kerja_id' => $kecamatan?->id,
            ],

            // --- Akun Tingkat Kelurahan Pataruman ---
            [
                'name' => 'Lurah Pataruman',
                'username' => 'lurah.pataruman',
                'email' => null,
                'role' => 'LURAH',
                'unit_kerja_id' => $pataruman?->id,
            ],
            [
                'name' => 'PPTK Sarpras Kelurahan Pataruman',
                'username' => 'pptk.sarpras.pataruman',
                'email' => null,
                'role' => 'PPTK_KEL',
                'unit_kerja_id' => $pataruman?->id,
                'assignment_subkegiatan' => '7.01.03.2.02.0002',
            ],
            [
                'name' => 'PPTK Pemberdayaan Kelurahan Pataruman',
                'username' => 'pptk.pemberdayaan.pataruman',
                'email' => null,
                'role' => 'PPTK_KEL',
                'unit_kerja_id' => $pataruman?->id,
                'assignment_subkegiatan' => '7.01.03.2.02.0003',
            ],
            [
                'name' => 'Bendahara Pengeluaran Pembantu (BPP) Kelurahan Pataruman',
                'username' => 'bpp.pataruman',
                'email' => null,
                'role' => 'BPP',
                'unit_kerja_id' => $pataruman?->id,
            ],

            // --- Akun Tingkat Kelurahan Sukagalih ---
            [
                'name' => 'Lurah Sukagalih',
                'username' => 'lurah.sukagalih',
                'email' => null,
                'role' => 'LURAH',
                'unit_kerja_id' => $sukagalih?->id,
            ],
        ];

        $isLocalOrTesting = app()->environment(['local', 'testing']);
        $seedPassword = config('app.seed_initial_password');

        if (! $isLocalOrTesting && (empty($seedPassword) || $seedPassword === 'password')) {
            throw new \RuntimeException('SEED_INITIAL_PASSWORD wajib disetel (dan bukan "password") pada environment non-local.');
        }

        $plainPassword = is_string($seedPassword) && $seedPassword !== '' ? $seedPassword : 'password';

        foreach ($officialUsers as $userData) {
            $email = $userData['email'] ?? null;
            if (! $isLocalOrTesting && $email === 'test@example.com') {
                continue;
            }

            $username = $userData['username'] ?? Str::before((string) $email, '@');
            $user = User::query()
                ->where(function ($query) use ($username, $email) {
                    $query->where('username', $username);
                    if (filled($email)) {
                        $query->orWhere('email', $email);
                    }
                })
                ->first();

            if ($user) {
                $user->update([
                    'name' => $userData['name'],
                    'username' => $username,
                    'role' => $userData['role'],
                    'unit_kerja_id' => $userData['unit_kerja_id'] ?? null,
                ]);
            } else {
                $user = User::create([
                    'name' => $userData['name'],
                    'username' => $username,
                    'email' => $email,
                    'role' => $userData['role'],
                    'unit_kerja_id' => $userData['unit_kerja_id'] ?? null,
                    'password' => Hash::make($plainPassword),
                ]);
            }
            $user->syncSpatieRole();

            // Setup penugasan subkegiatan PPTK bila didefinisikan
            if (! empty($userData['assignment_subkegiatan'])) {
                PptkSubkegiatanAssignment::updateOrCreate(
                    [
                        'user_id' => $user->id,
                        'kode_sub_kegiatan' => $userData['assignment_subkegiatan'],
                    ],
                    [
                        'unit_kerja_id' => $userData['unit_kerja_id'],
                    ]
                );
            }
        }
    }
}
