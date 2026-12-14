<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('absensi_mandiri', function (Blueprint $table) {
            // Satu baris per edit admin: waktu, pelaku, nilai lama → baru
            $table->text('riwayat_edit')->nullable()->after('review_catatan');
        });
    }

    public function down(): void
    {
        Schema::table('absensi_mandiri', function (Blueprint $table) {
            $table->dropColumn('riwayat_edit');
        });
    }
};
