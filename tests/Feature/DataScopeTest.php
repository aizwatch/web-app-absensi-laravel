<?php

namespace Tests\Feature;

use App\Services\SettingsManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DataScopeTest extends TestCase
{
    private array $oldEnv = [];

    private string $storage;

    protected function setUp(): void
    {
        foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => ':memory:', 'CACHE_STORE' => 'array'] as $key => $value) {
            $this->oldEnv[$key] = getenv($key);
            putenv("$key=$value");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        parent::setUp();

        $this->storage = sys_get_temp_dir() . '/data-scope-' . bin2hex(random_bytes(6));
        mkdir($this->storage . '/app', 0777, true);
        mkdir($this->storage . '/logs', 0777, true);
        $this->app->useStoragePath($this->storage);
        Storage::fake('public');

        Schema::create('pegawai', function (Blueprint $table) {
            $table->string('pegawai_pin', 32)->primary();
            $table->string('pegawai_nip', 30)->nullable();
            $table->string('pegawai_nama');
            $table->string('pegawai_telp', 30)->nullable();
            $table->string('pegawai_departemen', 100)->nullable();
            $table->string('auth_token', 80)->nullable();
            $table->timestamp('auth_token_expires_at')->nullable();
            $table->boolean('must_change_password')->default(false);
            $table->string('role', 20)->default('user');
            $table->tinyInteger('pegawai_status')->default(1);
        });

        Schema::create('absensi_mandiri', function (Blueprint $table) {
            $table->id();
            $table->string('pegawai_pin', 20);
            $table->string('tipe');
            $table->string('status')->default('pending');
        });

        DB::table('pegawai')->insert([
            ['pegawai_pin' => 'A', 'pegawai_nip' => 'NIP-A', 'pegawai_nama' => 'Karyawan A', 'pegawai_telp' => '0811', 'pegawai_departemen' => 'Ops', 'role' => 'user', 'auth_token' => 'tok-a', 'pegawai_status' => 1],
            ['pegawai_pin' => 'B', 'pegawai_nip' => 'NIP-B', 'pegawai_nama' => 'Admin B', 'pegawai_telp' => '0822', 'pegawai_departemen' => 'HR', 'role' => 'admin', 'auth_token' => 'tok-b', 'pegawai_status' => 1],
        ]);

        $settings = [
            'shifts' => [['id' => 'normal', 'nama' => 'Normal', 'jam_masuk' => '08:00', 'batas_terlambat' => '08:06', 'jam_pulang' => '17:00']],
            'daily_overrides' => [[
                'id' => 'ov-1',
                'tanggal' => '2026-12-16',
                'nama' => 'Setengah Hari Pagi — anak sakit',
                'tipe' => 'pulang_awal',
                'jam_pulang' => '11:00',
                'berlaku_untuk' => ['A'],
            ]],
            'scan_notes' => [['pin' => 'A', 'tanggal' => '2026-12-16', 'catatan' => 'Sakit (MC) — demam tinggi']],
            'face_scan' => ['pins' => ['A'], 'locations' => [], 'threshold' => 0.5],
            'pin' => '1234',
        ];
        file_put_contents($this->storage . '/app/settings.json', json_encode($settings));
        SettingsManager::load();
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->storage);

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

    public function test_settings_non_admin_menyembunyikan_catatan_dan_face_scan(): void
    {
        $user = $this->withToken('tok-a')->getJson('/api/settings');
        $user->assertOk()
            ->assertJsonMissingPath('data.scan_notes')
            ->assertJsonMissingPath('data.face_scan')
            ->assertJsonPath('data.daily_overrides.0.nama', 'Setengah Hari Pagi');

        $admin = $this->withToken('tok-b')->getJson('/api/settings');
        $admin->assertOk()
            ->assertJsonPath('data.scan_notes.0.catatan', 'Sakit (MC) — demam tinggi')
            ->assertJsonPath('data.daily_overrides.0.nama', 'Setengah Hari Pagi — anak sakit')
            ->assertJsonPath('data.face_scan.pins.0', 'A');
    }

    public function test_pegawai_non_admin_tidak_menerima_pii_kontak(): void
    {
        $json = $this->withToken('tok-a')->getJson('/api/pegawai')->assertOk()->json();
        $self = collect($json['data'])->firstWhere('pin', 'A');

        $this->assertArrayNotHasKey('nip', $self);
        $this->assertArrayNotHasKey('telp', $self);
        $this->assertArrayNotHasKey('sisa_lupa', $self);

        $admin = $this->withToken('tok-b')->getJson('/api/pegawai')->assertOk()->json();
        $adminRow = collect($admin['data'])->firstWhere('pin', 'A');
        $this->assertSame('NIP-A', $adminRow['nip']);
        $this->assertSame('0811', $adminRow['telp']);
        $this->assertArrayHasKey('sisa_lupa', $adminRow);
    }
}
