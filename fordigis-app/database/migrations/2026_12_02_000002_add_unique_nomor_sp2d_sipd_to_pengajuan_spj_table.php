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
        DB::table('pengajuan_spj')
            ->where('nomor_sp2d_sipd', '')
            ->update(['nomor_sp2d_sipd' => null]);

        Schema::table('pengajuan_spj', function (Blueprint $table) {
            $table->unique('nomor_sp2d_sipd', 'pengajuan_spj_nomor_sp2d_sipd_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pengajuan_spj', function (Blueprint $table) {
            $table->dropUnique('pengajuan_spj_nomor_sp2d_sipd_unique');
        });
    }
};
