<?php

namespace Database\Seeders;

use App\Models\AnggaranRekening;
use App\Models\UnitKerja;
use Illuminate\Database\Seeder;

class KelurahanAnggaranSeeder extends Seeder
{
    /**
     * Seed semua unit kerja kelurahan, akun BPP kelurahan, serta kode rekening & anggarannya.
     */
    public function run(): void
    {
        $this->call([
            UnitKerjaSeeder::class,
            BppAndKasubbagUserSeeder::class,
        ]);

        $kelurahans = UnitKerja::where('tipe', 'KELURAHAN')->get();

        $kodeRekenings = [
            [
                'kode_sub_kegiatan' => '7.01.03.2.01.0001',
                'nama_sub_kegiatan' => 'Kegiatan Pemberdayaan Kelurahan',
                'kode_rekening' => '5.1.02.01.01.0024',
                'nama_rekening' => 'Belanja Alat/Bahan untuk Kegiatan Kantor - Alat Tulis Kantor',
                'pagu_murni' => 15000000,
                'pagu_perubahan' => 15000000,
                'kategori_belanja' => 'OPERASI',
            ],
            [
                'kode_sub_kegiatan' => '7.01.03.2.01.0001',
                'nama_sub_kegiatan' => 'Kegiatan Pemberdayaan Kelurahan',
                'kode_rekening' => '5.1.02.01.01.0052',
                'nama_rekening' => 'Belanja Makanan dan Minuman Rapat',
                'pagu_murni' => 25000000,
                'pagu_perubahan' => 25000000,
                'kategori_belanja' => 'OPERASI',
            ],
            [
                'kode_sub_kegiatan' => '7.01.03.2.01.0001',
                'nama_sub_kegiatan' => 'Kegiatan Pemberdayaan Kelurahan',
                'kode_rekening' => '5.1.02.02.01.0003',
                'nama_rekening' => 'Honorarium Narasumber atau Pembahas, Moderator, Pembawa Acara, dan Panitia',
                'pagu_murni' => 20000000,
                'pagu_perubahan' => 20000000,
                'kategori_belanja' => 'OPERASI',
            ],
            [
                'kode_sub_kegiatan' => '7.01.03.2.01.0001',
                'nama_sub_kegiatan' => 'Kegiatan Pemberdayaan Kelurahan',
                'kode_rekening' => '5.1.02.04.01.0001',
                'nama_rekening' => 'Belanja Perjalanan Dinas Biasa',
                'pagu_murni' => 10000000,
                'pagu_perubahan' => 10000000,
                'kategori_belanja' => 'OPERASI',
            ],
        ];

        foreach ($kelurahans as $kelurahan) {
            foreach ($kodeRekenings as $rek) {
                AnggaranRekening::updateOrCreate(
                    [
                        'unit_kerja_id' => $kelurahan->id,
                        'kode_sub_kegiatan' => $rek['kode_sub_kegiatan'],
                        'kode_rekening' => $rek['kode_rekening'],
                    ],
                    [
                        'nama_sub_kegiatan' => $rek['nama_sub_kegiatan'],
                        'nama_rekening' => $rek['nama_rekening'],
                        'pagu_murni' => $rek['pagu_murni'],
                        'pagu_perubahan' => $rek['pagu_perubahan'],
                        'kategori_belanja' => $rek['kategori_belanja'],
                        'is_leaf' => true,
                    ]
                );
            }
        }
    }
}
