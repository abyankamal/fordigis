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
        Schema::table('pengajuan_spj_dokumen', function (Blueprint $table) {
            $table->string('source_type', 10)->default('FILE')->after('nama_dokumen');
            $table->string('external_url', 2048)->nullable()->after('source_type');
            $table->string('file_path', 500)->nullable()->change();
            $table->string('file_name', 255)->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('pengajuan_spj_dokumen', function (Blueprint $table) {
            $table->dropColumn(['source_type', 'external_url']);
        });
    }
};
