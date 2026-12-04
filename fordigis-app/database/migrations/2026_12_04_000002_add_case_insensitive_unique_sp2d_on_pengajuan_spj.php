<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Menambahkan unique index case-insensitive pada nomor_sp2d_sipd untuk PostgreSQL 16 (dan SQLite).
     */
    public function up(): void
    {
        if (in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS uq_pengajuan_spj_nomor_sp2d_sipd_lower ON pengajuan_spj (LOWER(nomor_sp2d_sipd)) WHERE nomor_sp2d_sipd IS NOT NULL');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS uq_pengajuan_spj_nomor_sp2d_sipd_lower');
        }
    }
};
