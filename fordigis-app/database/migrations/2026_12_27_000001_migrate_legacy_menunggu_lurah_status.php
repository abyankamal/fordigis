<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('kuitansi')
            ->where('status', 'MENUNGGU_LURAH')
            ->update(['status' => 'MENUNGGU_VERIFIKASI']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Tidak di-rollback secara otomatis agar tidak mengembalikan status alur Lurah yang sudah dihapus
    }
};
