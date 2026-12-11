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
        // 1. Indeks FK & kolom query panas (kompatibel PostgreSQL 16 & SQLite)
        Schema::table('kuitansi', function (Blueprint $table) {
            $table->index('unit_kerja_id', 'idx_kuitansi_unit_kerja_id');
            $table->index('anggaran_rekening_id', 'idx_kuitansi_anggaran_rekening_id');
            $table->index('user_id', 'idx_kuitansi_user_id');
            $table->index('status', 'idx_kuitansi_status');
            $table->index('bulan_anggaran', 'idx_kuitansi_bulan_anggaran');
            $table->index('tanggal_transaksi', 'idx_kuitansi_tanggal_transaksi');
            $table->index(['unit_kerja_id', 'status'], 'idx_kuitansi_unit_status');
            $table->index(['anggaran_rekening_id', 'status'], 'idx_kuitansi_rekening_status');
        });

        Schema::table('kuitansi_item', function (Blueprint $table) {
            $table->index('kuitansi_id', 'idx_kuitansi_item_kuitansi_id');
        });

        Schema::table('kuitansi_pajak', function (Blueprint $table) {
            $table->index('kuitansi_id', 'idx_kuitansi_pajak_kuitansi_id');
        });

        Schema::table('kuitansi_lampiran', function (Blueprint $table) {
            $table->index('kuitansi_id', 'idx_kuitansi_lampiran_kuitansi_id');
        });

        Schema::table('kuitansi_riwayat', function (Blueprint $table) {
            $table->index('kuitansi_id', 'idx_kuitansi_riwayat_kuitansi_id');
        });

        Schema::table('pengajuan_spj', function (Blueprint $table) {
            $table->index('unit_kerja_id', 'idx_pengajuan_spj_unit_kerja_id');
            $table->index('status_bundel', 'idx_pengajuan_spj_status_bundel');
        });

        Schema::table('pengajuan_spj_item', function (Blueprint $table) {
            $table->index(['pengajuan_spj_id', 'status_item'], 'idx_pengajuan_spj_item_spj_status');
            $table->index('kuitansi_id', 'idx_pengajuan_spj_item_kuitansi_id');
        });

        Schema::table('sppd_assignments', function (Blueprint $table) {
            $table->index(['status', 'tanggal_berangkat', 'tanggal_kembali'], 'idx_sppd_assignments_status_dates');
            $table->index('anggaran_rekening_id', 'idx_sppd_assignments_rekening_id');
            $table->index('user_id', 'idx_sppd_assignments_user_id');
        });

        Schema::table('sppd_peserta_biaya', function (Blueprint $table) {
            $table->index('sppd_peserta_id', 'idx_sppd_peserta_biaya_peserta_id');
        });

        Schema::table('pegawai', function (Blueprint $table) {
            $table->index('unit_kerja_id', 'idx_pegawai_unit_kerja_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->index('unit_kerja_id', 'idx_users_unit_kerja_id');
            $table->index('role', 'idx_users_role');
        });

        // 2. Normalisasi & deduplikasi pegawai.nik sebelum unique index nullable
        $seenNiks = [];
        DB::table('pegawai')
            ->whereNotNull('nik')
            ->orderByDesc('is_active')
            ->orderBy('id')
            ->get(['id', 'nik'])
            ->each(function ($row) use (&$seenNiks) {
                $normalized = preg_replace('/[\s-]+/', '', trim((string) $row->nik));
                if ($normalized === '' || isset($seenNiks[$normalized])) {
                    DB::table('pegawai')->where('id', $row->id)->update(['nik' => null]);

                    return;
                }

                $seenNiks[$normalized] = true;
                if ($normalized !== $row->nik) {
                    DB::table('pegawai')->where('id', $row->id)->update(['nik' => $normalized]);
                }
            });

        $driver = DB::getDriverName();

        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS uq_pegawai_nik_not_null ON pegawai (nik) WHERE nik IS NOT NULL');
        }

        // 3. Trim nomor_sp2d_sipd & satukan ke unique index LOWER(TRIM(...)) lintas driver (fail-fast jika ada duplikat case-insensitive)
        $sp2dSeen = [];
        $sp2dDuplicates = [];

        DB::table('pengajuan_spj')
            ->whereNotNull('nomor_sp2d_sipd')
            ->orderBy('id')
            ->get(['id', 'nomor_sp2d_sipd'])
            ->each(function ($row) use (&$sp2dSeen, &$sp2dDuplicates) {
                $trimmed = trim((string) $row->nomor_sp2d_sipd);
                if ($trimmed === '') {
                    DB::table('pengajuan_spj')->where('id', $row->id)->update(['nomor_sp2d_sipd' => null]);

                    return;
                }

                if ($trimmed !== $row->nomor_sp2d_sipd) {
                    DB::table('pengajuan_spj')->where('id', $row->id)->update(['nomor_sp2d_sipd' => $trimmed]);
                }

                $normalized = mb_strtolower($trimmed);
                if (isset($sp2dSeen[$normalized])) {
                    $sp2dDuplicates[] = sprintf('"%s" (id=%d bentrok dengan id=%d)', $trimmed, $row->id, $sp2dSeen[$normalized]);
                } else {
                    $sp2dSeen[$normalized] = $row->id;
                }
            });

        if (! empty($sp2dDuplicates)) {
            throw new RuntimeException(
                'Migrasi dihentikan: ditemukan duplikat case-insensitive pada pengajuan_spj.nomor_sp2d_sipd. Bersihkan manual terlebih dahulu: '
                .implode('; ', $sp2dDuplicates)
            );
        }

        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS uq_pengajuan_spj_nomor_sp2d_sipd_lower');
            if ($driver === 'pgsql') {
                DB::statement('ALTER TABLE pengajuan_spj DROP CONSTRAINT IF EXISTS pengajuan_spj_nomor_sp2d_sipd_unique');
            } else {
                DB::statement('DROP INDEX IF EXISTS pengajuan_spj_nomor_sp2d_sipd_unique');
            }
            DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS uq_pengajuan_spj_nomor_sp2d_sipd_lower ON pengajuan_spj (LOWER(TRIM(nomor_sp2d_sipd))) WHERE nomor_sp2d_sipd IS NOT NULL AND TRIM(nomor_sp2d_sipd) <> ''");
        }

        // 4. Hardening khusus PostgreSQL 16: ON DELETE RESTRICT + CHECK constraints (NOT VALID)
        if ($driver === 'pgsql') {
            $fkUpdates = [
                ['anggaran_rekening', 'anggaran_rekening_unit_kerja_id_foreign', 'unit_kerja_id', 'master_unit_kerja'],
                ['kuitansi', 'kuitansi_unit_kerja_id_foreign', 'unit_kerja_id', 'master_unit_kerja'],
                ['kuitansi', 'kuitansi_anggaran_rekening_id_foreign', 'anggaran_rekening_id', 'anggaran_rekening'],
                ['kuitansi_lampiran', 'kuitansi_lampiran_anggaran_rekening_id_foreign', 'anggaran_rekening_id', 'anggaran_rekening'],
                ['kuitansi_verifikasi_checklist', 'kuitansi_verifikasi_checklist_master_checklist_item_id_foreign', 'master_checklist_item_id', 'master_checklist_item'],
                ['pengajuan_spj', 'pengajuan_spj_unit_kerja_id_foreign', 'unit_kerja_id', 'master_unit_kerja'],
                ['pengajuan_spj_item', 'pengajuan_spj_item_kuitansi_id_foreign', 'kuitansi_id', 'kuitansi'],
            ];

            foreach ($fkUpdates as [$table, $constraint, $column, $refTable]) {
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$constraint}");
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$constraint} FOREIGN KEY ({$column}) REFERENCES {$refTable}(id) ON DELETE RESTRICT");
            }

            $checks = [
                ['anggaran_kas_bulanan', 'chk_kas_bulan_valid', 'bulan BETWEEN 1 AND 12'],
                ['anggaran_kas_bulanan', 'chk_kas_non_negative', 'alokasi_pagu >= 0 AND terkunci_bulan >= 0 AND realisasi_bulan >= 0'],
                ['kuitansi', 'chk_kuitansi_bulan_valid', 'bulan_anggaran BETWEEN 1 AND 12'],
                ['pengajuan_spj', 'chk_spj_bulan_valid', 'bulan_periode BETWEEN 1 AND 12'],
            ];

            foreach ($checks as [$table, $constraint, $expr]) {
                $exists = DB::selectOne(
                    'SELECT 1 FROM pg_constraint WHERE conname = ? AND conrelid = ?::regclass',
                    [$constraint, $table]
                );
                if (! $exists) {
                    DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$constraint} CHECK ({$expr}) NOT VALID");
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE anggaran_kas_bulanan DROP CONSTRAINT IF EXISTS chk_kas_bulan_valid');
            DB::statement('ALTER TABLE anggaran_kas_bulanan DROP CONSTRAINT IF EXISTS chk_kas_non_negative');
            DB::statement('ALTER TABLE kuitansi DROP CONSTRAINT IF EXISTS chk_kuitansi_bulan_valid');
            DB::statement('ALTER TABLE pengajuan_spj DROP CONSTRAINT IF EXISTS chk_spj_bulan_valid');

            $fkReverts = [
                ['anggaran_rekening', 'anggaran_rekening_unit_kerja_id_foreign', 'unit_kerja_id', 'master_unit_kerja'],
                ['kuitansi', 'kuitansi_unit_kerja_id_foreign', 'unit_kerja_id', 'master_unit_kerja'],
                ['kuitansi', 'kuitansi_anggaran_rekening_id_foreign', 'anggaran_rekening_id', 'anggaran_rekening'],
                ['kuitansi_lampiran', 'kuitansi_lampiran_anggaran_rekening_id_foreign', 'anggaran_rekening_id', 'anggaran_rekening'],
                ['kuitansi_verifikasi_checklist', 'kuitansi_verifikasi_checklist_master_checklist_item_id_foreign', 'master_checklist_item_id', 'master_checklist_item'],
                ['pengajuan_spj', 'pengajuan_spj_unit_kerja_id_foreign', 'unit_kerja_id', 'master_unit_kerja'],
                ['pengajuan_spj_item', 'pengajuan_spj_item_kuitansi_id_foreign', 'kuitansi_id', 'kuitansi'],
            ];

            foreach ($fkReverts as [$table, $constraint, $column, $refTable]) {
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$constraint}");
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$constraint} FOREIGN KEY ({$column}) REFERENCES {$refTable}(id) ON DELETE CASCADE");
            }
        }

        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS uq_pengajuan_spj_nomor_sp2d_sipd_lower');
            DB::statement('DROP INDEX IF EXISTS uq_pegawai_nik_not_null');

            Schema::table('pengajuan_spj', function (Blueprint $table) {
                $table->unique('nomor_sp2d_sipd', 'pengajuan_spj_nomor_sp2d_sipd_unique');
            });
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('idx_users_unit_kerja_id');
            $table->dropIndex('idx_users_role');
        });

        Schema::table('pegawai', function (Blueprint $table) {
            $table->dropIndex('idx_pegawai_unit_kerja_id');
        });

        Schema::table('sppd_peserta_biaya', function (Blueprint $table) {
            $table->dropIndex('idx_sppd_peserta_biaya_peserta_id');
        });

        Schema::table('sppd_assignments', function (Blueprint $table) {
            $table->dropIndex('idx_sppd_assignments_status_dates');
            $table->dropIndex('idx_sppd_assignments_rekening_id');
            $table->dropIndex('idx_sppd_assignments_user_id');
        });

        Schema::table('pengajuan_spj_item', function (Blueprint $table) {
            $table->dropIndex('idx_pengajuan_spj_item_spj_status');
            $table->dropIndex('idx_pengajuan_spj_item_kuitansi_id');
        });

        Schema::table('pengajuan_spj', function (Blueprint $table) {
            $table->dropIndex('idx_pengajuan_spj_unit_kerja_id');
            $table->dropIndex('idx_pengajuan_spj_status_bundel');
        });

        Schema::table('kuitansi_riwayat', function (Blueprint $table) {
            $table->dropIndex('idx_kuitansi_riwayat_kuitansi_id');
        });

        Schema::table('kuitansi_lampiran', function (Blueprint $table) {
            $table->dropIndex('idx_kuitansi_lampiran_kuitansi_id');
        });

        Schema::table('kuitansi_pajak', function (Blueprint $table) {
            $table->dropIndex('idx_kuitansi_pajak_kuitansi_id');
        });

        Schema::table('kuitansi_item', function (Blueprint $table) {
            $table->dropIndex('idx_kuitansi_item_kuitansi_id');
        });

        Schema::table('kuitansi', function (Blueprint $table) {
            $table->dropIndex('idx_kuitansi_unit_kerja_id');
            $table->dropIndex('idx_kuitansi_anggaran_rekening_id');
            $table->dropIndex('idx_kuitansi_user_id');
            $table->dropIndex('idx_kuitansi_status');
            $table->dropIndex('idx_kuitansi_bulan_anggaran');
            $table->dropIndex('idx_kuitansi_tanggal_transaksi');
            $table->dropIndex('idx_kuitansi_unit_status');
            $table->dropIndex('idx_kuitansi_rekening_status');
        });
    }
};
