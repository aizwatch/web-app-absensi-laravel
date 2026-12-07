<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AuthTokenExpiryTest extends TestCase
{
    private array $oldEnv = [];

    protected function setUp(): void
    {
        foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array'] as $key => $value) {
            $this->oldEnv[$key] = getenv($key);
            putenv("$key=$value");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        parent::setUp();

        Schema::create('pegawai', function (Blueprint $table) {
            $table->string('pegawai_pin', 32)->primary();
            $table->string('pegawai_nama');
            $table->text('password')->nullable();
            $table->string('auth_token', 80)->nullable();
            $table->timestamp('auth_token_expires_at')->nullable();
            $table->boolean('must_change_password')->default(false);
            $table->string('role', 20)->default('user');
            $table->tinyInteger('pegawai_status')->default(1);
        });

        Schema::create('absensi_mandiri', function (Blueprint $table) {
            $table->id();
            $table->string('pegawai_pin', 20);
            $table->date('tanggal');
            $table->time('jam')->nullable();
            $table->string('tipe');
            $table->text('catatan')->nullable();
            $table->string('attachment', 255)->nullable();
            $table->string('status')->default('pending');
            $table->string('reviewed_by', 100)->nullable();
            $table->datetime('reviewed_at')->nullable();
            $table->text('review_catatan')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        foreach ($this->oldEnv as $key => $value) {
            if ($value === false || $value === null) {
                putenv($key);
                unset($_ENV[$key], $_SERVER[$key]);
            } else {
                putenv("$key=$value");
                $_ENV[$key] = $value;
                $_SERVER[$key] = $value;
            }
        }
    }

    public function test_alur_login_dan_lampiran_end_to_end(): void
    {
        Storage::fake('public');

        DB::table('pegawai')->insert([
            'pegawai_pin'    => 'A',
            'pegawai_nama'   => 'Pegawai A',
            'password'       => Hash::make('secret'),
            'pegawai_status' => 1,
        ]);
        Storage::disk('public')->put('lampiran/a.jpg', 'isi');
        $id = DB::table('absensi_mandiri')->insertGetId([
            'pegawai_pin' => 'A', 'tanggal' => '2026-12-01', 'tipe' => 'izin',
            'attachment' => 'lampiran/a.jpg', 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $login = $this->postJson('/api/auth/login', ['username' => 'A', 'password' => 'secret']);
        $login->assertOk();
        $token = $login->json('data.token');
        $this->assertNotEmpty($token);

        $this->getJson("/api/absensi-mandiri/$id/attachment")->assertUnauthorized();
        $this->withHeaders(['Authorization' => "Bearer $token"])
            ->getJson("/api/absensi-mandiri/$id/attachment")
            ->assertOk();
    }
}
