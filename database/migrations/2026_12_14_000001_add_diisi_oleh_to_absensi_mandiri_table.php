<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('absensi_mandiri', function (Blueprint $table) {
            // NULL = diajukan karyawan sendiri
            $table->string('diisi_oleh', 100)->nullable()->after('attachment');
        });
    }

    public function down(): void
    {
        Schema::table('absensi_mandiri', function (Blueprint $table) {
            $table->dropColumn('diisi_oleh');
        });
    }
};
