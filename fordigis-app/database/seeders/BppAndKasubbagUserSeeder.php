<?php

namespace Database\Seeders;

use App\Models\Pegawai;
use App\Models\UnitKerja;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class BppAndKasubbagUserSeeder extends Seeder
{
    public function run(): void
    {
        $isLocalOrTesting = app()->environment(['local', 'testing']);
        $seedPassword = config('app.seed_initial_password');

        if (! $isLocalOrTesting && (empty($seedPassword) || $seedPassword === 'password')) {
            throw new \RuntimeException('SEED_INITIAL_PASSWORD wajib disetel (dan bukan "password") pada environment non-local.');
        }

        $plainPassword = is_string($seedPassword) && $seedPassword !== '' ? $seedPassword : 'password';

        $units = UnitKerja::whereIn('kode_unit', [
            '7.01.0.00.0.00.41.0000', // Kecamatan Tarogong Kidul
            '7.01.0.00.0.00.41.0001', // Kelurahan Pataruman
            '7.01.0.00.0.00.41.0002', // Kelurahan Sukagalih
            '7.01.0.00.0.00.41.0006', // Kelurahan Jayawaras
            '7.01.0.00.0.00.41.0009', // Kelurahan Sukakarya
            '7.01.0.00.0.00.41.0012', // Kelurahan Sukajaya
        ])->get()->keyBy('kode_unit');

        $accounts = [
            [
                'username' => 'bpp.sukajaya',
                'name' => 'Fikri Akbar, S.Kom.',
                'nip' => '199304022025041001',
                'role' => 'BPP',
                'jabatan' => 'BPP Kelurahan Sukajaya',
                'kode_unit' => '7.01.0.00.0.00.41.0012',
            ],
            [
                'username' => 'bpp.pataruman',
                'name' => 'Yadi Permana',
                'nip' => '197712122014111001',
                'role' => 'BPP',
                'jabatan' => 'BPP Kelurahan Pataruman',
                'kode_unit' => '7.01.0.00.0.00.41.0001',
            ],
            [
                'username' => 'bpp.sukagalih',
                'name' => 'Sarip Muslim',
                'nip' => '197206192014111001',
                'role' => 'BPP',
                'jabatan' => 'BPP Kelurahan Sukagalih',
                'kode_unit' => '7.01.0.00.0.00.41.0002',
            ],
            [
                'username' => 'bpp.sukakarya',
                'name' => 'Doni Kusmawan',
                'nip' => '197411152010011002',
                'role' => 'BPP',
                'jabatan' => 'BPP Kelurahan Sukakarya',
                'kode_unit' => '7.01.0.00.0.00.41.0009',
            ],
            [
                'username' => 'bpp.jayawaras',
                'name' => 'Irvan Malik',
                'nip' => '197805202010011002',
                'role' => 'BPP',
                'jabatan' => 'BPP Kelurahan Jayawaras',
                'kode_unit' => '7.01.0.00.0.00.41.0006',
            ],
            [
                'username' => 'ppk',
                'name' => 'Mulfi Akbar',
                'nip' => null,
                'role' => 'VERIFIKATOR',
                'jabatan' => 'Kasubag Keuangan (PPK Kecamatan)',
                'kode_unit' => '7.01.0.00.0.00.41.0000',
            ],
            [
                'username' => 'sekmat',
                'name' => 'Sekretaris Kecamatan (Sekmat)',
                'nip' => null,
                'role' => 'SEKMAT',
                'jabatan' => 'Sekretaris Kecamatan (PPK Kecamatan)',
                'kode_unit' => '7.01.0.00.0.00.41.0000',
            ],
            [
                'username' => 'inspektorat',
                'name' => 'Auditor Inspektorat',
                'nip' => null,
                'role' => 'INSPEKTORAT',
                'jabatan' => 'Auditor Inspektorat',
                'kode_unit' => '7.01.0.00.0.00.41.0000',
            ],
        ];

        foreach ($accounts as $acc) {
            $unit = $units->get($acc['kode_unit']);
            if (! $unit) {
                continue;
            }

            $pegawai = $acc['nip']
                ? Pegawai::where('nip', $acc['nip'])->first()
                : null;

            $user = User::where('username', $acc['username'])->first();

            if ($user) {
                $user->update([
                    'name' => $pegawai?->nama ?? $acc['name'],
                    'nip' => $pegawai?->nip ?? $acc['nip'],
                    'role' => $acc['role'],
                    'jabatan' => $acc['jabatan'],
                    'unit_kerja_id' => $unit->id,
                ]);
            } else {
                $user = User::create([
                    'username' => $acc['username'],
                    'name' => $pegawai?->nama ?? $acc['name'],
                    'email' => null,
                    'nip' => $pegawai?->nip ?? $acc['nip'],
                    'role' => $acc['role'],
                    'jabatan' => $acc['jabatan'],
                    'unit_kerja_id' => $unit->id,
                    'password' => Hash::make($plainPassword),
                    'email_verified_at' => null,
                ]);
            }

            if (method_exists($user, 'syncRoles')) {
                $user->syncRoles([$acc['role']]);
            }
        }
    }
}
