<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('master_dokumen_bundel', function (Blueprint $table) {
            $table->id();
            $table->string('jenis_bundel', 30); // SPP_GU, SPP_TU, SPP_LS, LPJ_BPP
            $table->string('kode_dokumen', 40);
            $table->string('nama_dokumen', 255);
            $table->boolean('is_required')->default(true);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('urutan')->default(1);
            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(['jenis_bundel', 'kode_dokumen'], 'uq_master_dokumen_bundel_jenis_kode');
            $table->index(['jenis_bundel', 'is_active', 'urutan'], 'idx_master_dokumen_bundel_lookup');
        });

        Schema::create('pengajuan_spj_dokumen', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pengajuan_spj_id')
                ->constrained('pengajuan_spj')
                ->cascadeOnDelete();
            $table->string('kode_dokumen', 40);
            $table->string('nama_dokumen', 255);
            $table->string('file_path', 500);
            $table->string('file_name', 255);
            $table->unsignedBigInteger('file_size')->default(0);
            $table->string('mime_type', 120)->default('application/pdf');
            $table->foreignId('uploaded_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(['pengajuan_spj_id', 'kode_dokumen'], 'uq_pengajuan_spj_dokumen_kode');
        });

        $this->seedDefaultDocuments();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pengajuan_spj_dokumen');
        Schema::dropIfExists('master_dokumen_bundel');
    }

    private function seedDefaultDocuments(): void
    {
        $now = now();
        $jenisList = ['SPP_GU', 'SPP_TU', 'SPP_LS', 'LPJ_BPP'];
        $defaults = [
            ['kode' => 'A_01', 'nama' => 'Nota Pencairan Dana (NPD)'],
            ['kode' => 'A_02', 'nama' => 'Lembar Pengiriman SPJ'],
            ['kode' => 'A_03', 'nama' => 'Berita Acara Pemeriksaan Kas (BAP Kas)'],
            ['kode' => 'A_04', 'nama' => 'Register Penutupan Kas'],
            ['kode' => 'A_05', 'nama' => 'Laporan Pengeluaran Kas'],
            ['kode' => 'A_06', 'nama' => 'SPJ Fungsional'],
            ['kode' => 'A_07', 'nama' => 'Buku Kas Umum (BKU)'],
            ['kode' => 'A_08', 'nama' => 'Buku Pembantu Pajak'],
            ['kode' => 'A_09', 'nama' => 'Rekening Koran Bank Penampung'],
        ];

        $rows = [];
        foreach ($jenisList as $jenis) {
            foreach ($defaults as $idx => $doc) {
                $rows[] = [
                    'jenis_bundel' => $jenis,
                    'kode_dokumen' => $doc['kode'],
                    'nama_dokumen' => $doc['nama'],
                    'is_required' => true,
                    'is_active' => true,
                    'urutan' => $idx + 1,
                    'updated_by' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        DB::table('master_dokumen_bundel')->insert($rows);
    }
};
