<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pegawai', function (Blueprint $table) {
            $table->timestamp('auth_token_expires_at')->nullable()->after('auth_token');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('auth_token_expires_at')->nullable()->after('auth_token');
        });
    }

    public function down(): void
    {
        Schema::table('pegawai', function (Blueprint $table) {
            $table->dropColumn('auth_token_expires_at');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('auth_token_expires_at');
        });
    }
};
