<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('anggaran_rekening', function (Blueprint $table) {
            if (! Schema::hasColumn('anggaran_rekening', 'tahun_anggaran')) {
                $table->unsignedSmallInteger('tahun_anggaran')
                    ->default(2026)
                    ->after('unit_kerja_id')
                    ->index('idx_anggaran_rekening_tahun');
            }
        });

        Schema::table('anggaran_rekening', function (Blueprint $table) {
            $table->dropUnique('uq_rekening_unit_subkeg');
            $table->unique(
                ['tahun_anggaran', 'unit_kerja_id', 'kode_sub_kegiatan', 'kode_rekening'],
                'uq_rekening_tahun_unit_subkeg'
            );
        });
    }

    /**
     * Reverse the migrations.
     * Catatan: rollback hanya aman sebelum terdapat data multi-tahun untuk rekening yang sama.
     */
    public function down(): void
    {
        Schema::table('anggaran_rekening', function (Blueprint $table) {
            $table->dropUnique('uq_rekening_tahun_unit_subkeg');
            $table->unique(
                ['unit_kerja_id', 'kode_sub_kegiatan', 'kode_rekening'],
                'uq_rekening_unit_subkeg'
            );
        });

        Schema::table('anggaran_rekening', function (Blueprint $table) {
            if (Schema::hasColumn('anggaran_rekening', 'tahun_anggaran')) {
                $table->dropIndex('idx_anggaran_rekening_tahun');
                $table->dropColumn('tahun_anggaran');
            }
        });
    }
};
