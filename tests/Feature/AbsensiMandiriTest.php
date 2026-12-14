<?php

namespace Tests\Feature;

use App\Services\SettingsManager;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use ReflectionProperty;
use Tests\TestCase;

class AbsensiMandiriTest extends TestCase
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

        // settings.json asli tidak boleh tersentuh tes
        $this->storage = sys_get_temp_dir() . '/am-test-' . bin2hex(random_bytes(6));
        mkdir($this->storage . '/app', 0777, true);
        mkdir($this->storage . '/logs', 0777, true);
        $this->app->useStoragePath($this->storage);
        $this->muatUlangSettings();
        Storage::fake('public');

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
            $table->dateTime('reviewed_at')->nullable();
            $table->text('review_catatan')->nullable();
            $table->timestamps();
        });

        Schema::create('att_log', function (Blueprint $table) {
            $table->string('sn', 30);
            $table->string('scan_date');
            $table->string('pin', 32);
            $table->integer('verifymode');
            $table->integer('inoutmode');
            $table->integer('reserved');
            $table->integer('work_code');
            $table->string('att_id', 50);
            $table->primary(['sn', 'scan_date', 'pin']);
        });

        DB::table('pegawai')->insert([
            ['pegawai_pin' => 'A', 'pegawai_nama' => 'Karyawan A', 'role' => 'user', 'password' => Hash::make('rahasia-a'), 'auth_token' => 'token-a'],
            ['pegawai_pin' => 'B', 'pegawai_nama' => 'Admin B', 'role' => 'admin', 'password' => Hash::make('rahasia-b'), 'auth_token' => 'token-b'],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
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

    // ── Batas pengisian karyawan: 2 hari kerja setelah kejadian ──

    public function test_kejadian_sabtu_bisa_diisi_selasa_tidak_rabu(): void
    {
        // 2026-12-12 = Sabtu; shift default Senin–Sabtu
        $this->pada('2026-12-15');
        $this->ajukan('2026-12-12')->assertOk();

        $this->pada('2026-12-16');
        $this->ajukan('2026-12-12')->assertStatus(422);
    }

    public function test_hari_libur_tidak_dihitung(): void
    {
        // Senin kejadian, Selasa libur → batas Rabu & Kamis
        $this->atur('holidays', [['tanggal' => '2026-12-15', 'nama' => 'Libur']]);

        $this->pada('2026-12-17');
        $this->ajukan('2026-12-14')->assertOk();

        $this->pada('2026-12-18');
        $this->ajukan('2026-12-14')->assertStatus(422);
    }

    public function test_ikut_hari_kerja_shift_karyawan(): void
    {
        // Senin–Jumat: kejadian Jumat → batas Selasa
        $this->atur('shifts', [['id' => 'lima', 'nama' => '5 hari', 'hari_kerja' => [1, 2, 3, 4, 5]]]);
        $this->atur('employee_shifts', ['A' => 'lima']);

        $this->pada('2026-12-15');
        $this->ajukan('2026-12-11')->assertOk();

        $this->pada('2026-12-16');
        $this->ajukan('2026-12-11')->assertStatus(422);
    }

    public function test_daftar_saya_mengirim_tanggal_paling_awal(): void
    {
        $this->pada('2026-12-15');
        $this->withToken('token-a')->getJson('/api/absensi-mandiri/mine')
            ->assertOk()->assertJsonPath('min_tanggal', '2026-12-12');
    }

    // ── helpers ──

    private function pada(string $tanggal): void
    {
        Carbon::setTestNow(Carbon::parse("$tanggal 09:00", 'Asia/Jakarta'));
    }

    private function ajukan(string $tanggal)
    {
        DB::table('absensi_mandiri')->delete();

        return $this->withToken('token-a')->postJson('/api/absensi-mandiri', [
            'tanggal' => $tanggal, 'tipe' => 'lupa', 'jam' => '08:00', 'password' => 'rahasia-a',
        ]);
    }

    private function atur(string $key, mixed $value): void
    {
        SettingsManager::set($key, $value);
        SettingsManager::save();
    }

    private function muatUlangSettings(): void
    {
        (new ReflectionProperty(SettingsManager::class, 'loaded'))->setValue(null, false);
        (new ReflectionProperty(SettingsManager::class, 'data'))->setValue(null, []);
    }
}
