<?php

namespace Database\Seeders;

use App\Models\PptkSubkegiatanAssignment;
use App\Models\UnitKerja;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class KelurahanAnggaranSeeder extends Seeder
{
    /**
     * Seed akun seluruh kelurahan beserta kode rekening dan anggaran dari file RAK Excel.
     */
    public function run(): void
    {
        $isLocalOrTesting = app()->environment(['local', 'testing']);
        $seedPassword = config('app.seed_initial_password');

        if (! $isLocalOrTesting && (empty($seedPassword) || $seedPassword === 'password')) {
            throw new \RuntimeException('SEED_INITIAL_PASSWORD wajib disetel (dan bukan "password") pada environment non-local.');
        }

        $plainPassword = is_string($seedPassword) && $seedPassword !== '' ? $seedPassword : 'password';

        // 1. Pastikan semua akun untuk 5 kelurahan tersedia
        $kelurahans = UnitKerja::where('tipe', 'KELURAHAN')->get();

        foreach ($kelurahans as $kelurahan) {
            $slug = Str::slug(str_replace('Kelurahan ', '', $kelurahan->nama_unit), '');
            $namaSingkat = str_replace('Kelurahan ', '', $kelurahan->nama_unit);

            $accounts = [
                [
                    'name' => "Lurah {$namaSingkat}",
                    'username' => "lurah.{$slug}",
                    'role' => 'LURAH',
                ],
                [
                    'name' => "Bendahara Pengeluaran Pembantu (BPP) Kelurahan {$namaSingkat}",
                    'username' => "bpp.{$slug}",
                    'role' => 'BPP',
                ],
                [
                    'name' => "PPTK Sarpras Kelurahan {$namaSingkat}",
                    'username' => "pptk.sarpras.{$slug}",
                    'role' => 'PPTK_KEL',
                    'assignment_subkegiatan' => '7.01.03.2.02.0002',
                ],
                [
                    'name' => "PPTK Pemberdayaan Kelurahan {$namaSingkat}",
                    'username' => "pptk.pemberdayaan.{$slug}",
                    'role' => 'PPTK_KEL',
                    'assignment_subkegiatan' => '7.01.03.2.02.0003',
                ],
            ];

            foreach ($accounts as $account) {
                $user = User::where('username', $account['username'])->first();

                if ($user) {
                    $user->update([
                        'name' => $account['name'],
                        'role' => $account['role'],
                        'unit_kerja_id' => $kelurahan->id,
                    ]);
                } else {
                    $user = User::create([
                        'name' => $account['name'],
                        'username' => $account['username'],
                        'email' => null,
                        'role' => $account['role'],
                        'password' => Hash::make($plainPassword),
                        'unit_kerja_id' => $kelurahan->id,
                    ]);
                }

                $user->syncRoles([$account['role']]);

                if (isset($account['assignment_subkegiatan'])) {
                    PptkSubkegiatanAssignment::firstOrCreate([
                        'user_id' => $user->id,
                        'unit_kerja_id' => $kelurahan->id,
                        'kode_sub_kegiatan' => $account['assignment_subkegiatan'],
                    ]);
                }
            }
        }

        // 2. Import kode rekening dan anggaran dari file RAK Excel
        $rakFilename = 'RAK_Belanja_7.01.0.00.0.00.41.0000 - Kecamatan Tarogong Kidul.xlsx';
        $rakPath = collect([
            storage_path('app/rak/'.$rakFilename),
            base_path('../'.$rakFilename),
        ])->first(fn (string $path) => file_exists($path));

        if ($rakPath) {
            $this->command->call('sitaliti:import-rak', ['file' => $rakPath]);
        } else {
            $this->command?->warn("File RAK tidak ditemukan: {$rakFilename}");
        }
    }
}
