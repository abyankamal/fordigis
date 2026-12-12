<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kuitansi', function (Blueprint $table) {
            $table->index(['status', 'tenggat_sla'], 'idx_kuitansi_status_sla');
            $table->index(['anggaran_rekening_id', 'status', 'tanggal_transaksi'], 'idx_kuitansi_rek_status_tgl');
        });

        Schema::table('kuitansi_riwayat', function (Blueprint $table) {
            $table->index(['kuitansi_id', 'action', 'created_at'], 'idx_kuitansi_riwayat_kuitansi_action_created');
        });

        Schema::table('kuitansi_sppd_peserta', function (Blueprint $table) {
            $table->index(['tanggal_berangkat', 'tanggal_pulang'], 'idx_sppd_peserta_dates');
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX IF NOT EXISTS idx_anggaran_rekening_kode_pattern ON anggaran_rekening (kode_rekening varchar_pattern_ops)');

            $checks = [
                ['anggaran_kas_bulanan', 'chk_kas_bulan_valid', 'bulan < 1 OR bulan > 12'],
                ['anggaran_kas_bulanan', 'chk_kas_non_negative', 'alokasi_pagu < 0 OR terkunci_bulan < 0 OR realisasi_bulan < 0'],
                ['kuitansi', 'chk_kuitansi_bulan_valid', 'bulan_anggaran < 1 OR bulan_anggaran > 12'],
                ['pengajuan_spj', 'chk_spj_bulan_valid', 'bulan_periode < 1 OR bulan_periode > 12'],
            ];

            foreach ($checks as [$table, $constraint, $badWhere]) {
                $badCount = (int) DB::table($table)->whereRaw($badWhere)->count();
                if ($badCount === 0) {
                    DB::statement("ALTER TABLE {$table} VALIDATE CONSTRAINT {$constraint}");
                } else {
                    Log::warning("Skipping VALIDATE CONSTRAINT {$constraint} on {$table}: {$badCount} legacy violating rows found.");
                }
            }

            if (Schema::hasTable('anggaran_audit_logs')) {
                DB::statement('ALTER TABLE anggaran_audit_logs DROP CONSTRAINT IF EXISTS anggaran_audit_logs_anggaran_rekening_id_foreign');
                DB::statement('ALTER TABLE anggaran_audit_logs ADD CONSTRAINT anggaran_audit_logs_anggaran_rekening_id_foreign FOREIGN KEY (anggaran_rekening_id) REFERENCES anggaran_rekening(id) ON DELETE RESTRICT');
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS idx_anggaran_rekening_kode_pattern');

            if (Schema::hasTable('anggaran_audit_logs')) {
                DB::statement('ALTER TABLE anggaran_audit_logs DROP CONSTRAINT IF EXISTS anggaran_audit_logs_anggaran_rekening_id_foreign');
                DB::statement('ALTER TABLE anggaran_audit_logs ADD CONSTRAINT anggaran_audit_logs_anggaran_rekening_id_foreign FOREIGN KEY (anggaran_rekening_id) REFERENCES anggaran_rekening(id) ON DELETE CASCADE');
            }
        }

        Schema::table('kuitansi_sppd_peserta', function (Blueprint $table) {
            $table->dropIndex('idx_sppd_peserta_dates');
        });

        Schema::table('kuitansi_riwayat', function (Blueprint $table) {
            $table->dropIndex('idx_kuitansi_riwayat_kuitansi_action_created');
        });

        Schema::table('kuitansi', function (Blueprint $table) {
            $table->dropIndex('idx_kuitansi_status_sla');
            $table->dropIndex('idx_kuitansi_rek_status_tgl');
        });
    }
};
