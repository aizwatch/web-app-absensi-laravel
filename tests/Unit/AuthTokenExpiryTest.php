<?php

namespace Tests\Unit;

use App\Services\AbsensiService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\TestCase;

class AuthTokenExpiryTest extends TestCase
{
    private string $db;
    private $app;
    private array $oldEnv = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->db = sys_get_temp_dir() . '/auth-test-' . bin2hex(random_bytes(6)) . '.sqlite';
        touch($this->db);

        $this->setEnv([
            'APP_ENV'       => 'testing',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE'   => $this->db,
            'CACHE_STORE'   => 'array',
            'SESSION_DRIVER'=> 'array',
        ]);

        $this->app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $this->app->make(Kernel::class)->bootstrap();

        Schema::create('pegawai', function (Blueprint $table) {
            $table->string('pegawai_pin', 32)->primary();
            $table->string('pegawai_nip', 30)->nullable();
            $table->string('pegawai_nama');
            $table->text('password')->nullable();
            $table->string('auth_token', 80)->nullable();
            $table->timestamp('auth_token_expires_at')->nullable();
            $table->boolean('must_change_password')->default(false);
            $table->string('role', 20)->default('user');
            $table->tinyInteger('pegawai_status')->default(1);
            $table->text('face_descriptor')->nullable();
            $table->string('pegawai_departemen', 100)->nullable();
        });

        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('username')->unique();
            $table->string('email')->nullable();
            $table->string('password');
            $table->string('role', 20)->default('user');
            $table->string('pegawai_pin', 32)->nullable();
            $table->boolean('must_change_password')->default(false);
            $table->string('auth_token', 80)->nullable();
            $table->timestamp('auth_token_expires_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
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
        Facade::clearResolvedInstances();
        $this->app->flush();
        restore_error_handler();
        restore_exception_handler();
        @unlink($this->db);
        $this->restoreEnv();

        parent::tearDown();
    }

    public function test_login_menyimpan_masa_berlaku_30_hari(): void
    {
        $this->insertPegawai('A', null, null, Hash::make('secret'));

        $res = $this->api('POST', '/api/auth/login', ['username' => 'A', 'password' => 'secret']);
        $this->assertSame(200, $res->getStatusCode());

        $expires = DB::table('pegawai')->where('pegawai_pin', 'A')->value('auth_token_expires_at');
        $this->assertNotNull($expires);
        $this->assertTrue(
            Carbon::parse($expires)->between(now()->addDays(29), now()->addDays(31)),
            "Masa berlaku tidak dalam 29-31 hari: $expires"
        );
    }

    public function test_token_kedaluwarsa_ditolak_401(): void
    {
        $this->insertPegawai('A', 'tok-a', now()->subMinute());

        $res = $this->api('GET', '/api/auth/me', [], 'tok-a');
        $this->assertSame(401, $res->getStatusCode());
        $this->assertSame('Sesi berakhir. Silakan login kembali.', $this->json($res)['message'] ?? null);
    }

    public function test_token_tanpa_masa_berlaku_tetap_diterima(): void
    {
        $this->insertPegawai('A', 'tok-a', null);

        $this->assertSame(200, $this->api('GET', '/api/auth/me', [], 'tok-a')->getStatusCode());
    }

    public function test_pemakaian_memperpanjang_masa_berlaku(): void
    {
        $this->insertPegawai('A', 'tok-a', now()->addDays(20));

        $this->assertSame(200, $this->api('GET', '/api/auth/me', [], 'tok-a')->getStatusCode());

        $expires = DB::table('pegawai')->where('pegawai_pin', 'A')->value('auth_token_expires_at');
        $this->assertTrue(
            Carbon::parse($expires)->between(now()->addDays(29), now()->addDays(31)),
            "Masa berlaku tidak diperpanjang: $expires"
        );
    }

    public function test_query_token_ditolak(): void
    {
        $this->insertPegawai('A', 'tok-a', now()->addDays(10));

        $res = $this->api('GET', '/api/auth/me?token=tok-a');
        $this->assertSame(401, $res->getStatusCode());
        $this->assertSame('Tidak terautentikasi', $this->json($res)['message'] ?? null);
    }

    public function test_ganti_password_mencabut_token_lama_dan_memberi_token_baru(): void
    {
        $this->insertPegawai('A', null, null, Hash::make('lama'));

        $login = $this->json($this->api('POST', '/api/auth/login', ['username' => 'A', 'password' => 'lama']));
        $tokenLama = $login['data']['token'];
        $this->assertNotEmpty($tokenLama);

        $res = $this->api('POST', '/api/auth/change-password', [
            'password'              => 'baru123',
            'password_confirmation' => 'baru123',
        ], $tokenLama);
        $this->assertSame(200, $res->getStatusCode());
        $body = $this->json($res);
        $this->assertTrue($body['success']);
        $this->assertSame('Password berhasil diubah', $body['message']);
        $tokenBaru = $body['data']['token'] ?? null;
        $this->assertNotEmpty($tokenBaru);
        $this->assertFalse($body['data']['must_change_password']);

        $this->assertSame(401, $this->api('GET', '/api/auth/me', [], $tokenLama)->getStatusCode());
        $this->assertSame(200, $this->api('GET', '/api/auth/me', [], $tokenBaru)->getStatusCode());
    }

    public function test_lampiran_karyawan_lain_ditolak_403(): void
    {
        Storage::fake('public');
        $this->insertPegawai('A', 'tok-a', null);
        $this->insertPegawai('B', 'tok-b', null);
        DB::table('users')->insert([
            'name' => 'Admin', 'username' => 'admin', 'password' => Hash::make('x'),
            'role' => 'admin', 'auth_token' => 'tok-admin', 'created_at' => now(), 'updated_at' => now(),
        ]);

        Storage::disk('public')->put('lampiran/b.jpg', 'isi');
        $id = DB::table('absensi_mandiri')->insertGetId([
            'pegawai_pin' => 'B', 'tanggal' => '2026-12-01', 'tipe' => 'izin',
            'attachment' => 'lampiran/b.jpg', 'status' => 'pending',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $res = $this->api('GET', "/api/absensi-mandiri/$id/attachment", [], 'tok-a');
        $this->assertSame(403, $res->getStatusCode());
        $this->assertSame('Tidak punya akses', $this->json($res)['message'] ?? null);

        $this->assertSame(200, $this->api('GET', "/api/absensi-mandiri/$id/attachment", [], 'tok-admin')->getStatusCode());
    }

    public function test_login_memberi_pesan_sama_untuk_user_tidak_ada_dan_password_salah(): void
    {
        $this->insertPegawai('A', null, null, Hash::make('secret'));

        $salah = $this->api('POST', '/api/auth/login', ['username' => 'A', 'password' => 'salah']);
        $tidakAda = $this->api('POST', '/api/auth/login', ['username' => 'ZZZ', 'password' => 'x']);

        $this->assertSame(401, $salah->getStatusCode());
        $this->assertSame(401, $tidakAda->getStatusCode());
        $this->assertSame($this->json($salah)['message'], $this->json($tidakAda)['message']);
        $this->assertSame('Username atau password salah', $this->json($tidakAda)['message']);
    }

    public function test_must_change_password_hanya_boleh_endpoint_allowlist(): void
    {
        $this->insertPegawai('A', 'tok-a', null);
        DB::table('pegawai')->where('pegawai_pin', 'A')->update(['must_change_password' => true]);

        $this->assertSame(200, $this->api('GET', '/api/auth/me', [], 'tok-a')->getStatusCode());
        $this->assertSame(403, $this->api('GET', '/api/absensi/hari-ini', [], 'tok-a')->getStatusCode());
    }

    public function test_karyawan_hanya_bisa_baca_pin_sendiri_dan_bulan_valid(): void
    {
        $this->insertPegawai('A', 'tok-a', null);
        $this->insertPegawai('B', 'tok-b', null);

        $this->assertSame(403, $this->api('GET', '/api/absensi/karyawan/B?bulan=2026-12', [], 'tok-a')->getStatusCode());
        $this->assertSame(422, $this->api('GET', '/api/absensi/karyawan/A?bulan=abc', [], 'tok-a')->getStatusCode());
        $this->assertSame(422, $this->api('GET', '/api/absensi/karyawan/A?bulan=2026-13', [], 'tok-a')->getStatusCode());
        $this->assertSame(422, $this->api('GET', '/api/absensi/karyawan/A?bulan=0000-01', [], 'tok-a')->getStatusCode());
    }

    public function test_webhook_menolak_cloud_id_boolean_dan_tipe_tidak_valid(): void
    {
        $bool = $this->api('POST', '/api/webhook/fingerspot', [
            'type' => 'attlog',
            'cloud_id' => true,
            'data' => ['pin' => 'A', 'scan' => '2026-12-16 08:00:00'],
        ]);
        $this->assertSame(400, $bool->getStatusCode());

        $type = $this->api('POST', '/api/webhook/fingerspot', [
            'type' => ['attlog'],
            'cloud_id' => '12345',
            'data' => ['pin' => 'A', 'scan' => '2026-12-16 08:00:00'],
        ]);
        $this->assertSame(400, $type->getStatusCode());
    }

    public function test_override_pin_strict_dan_tahan_berlaku_untuk_rusak(): void
    {
        $settings = ['daily_overrides' => [[
            'tanggal'       => '2026-12-01',
            'nama'          => 'Test',
            'berlaku_untuk' => ['1'],
        ]]];
        $this->assertNull(AbsensiService::getActiveOverride('01', '2026-12-01', $settings));

        $rusak = ['daily_overrides' => [[
            'tanggal'       => '2026-12-01',
            'nama'          => 'Test',
            'berlaku_untuk' => [['nested']],
        ]]];
        $this->assertNull(AbsensiService::getActiveOverride('A', '2026-12-01', $rusak));
    }

    private function insertPegawai(string $pin, ?string $token, ?Carbon $expires, ?string $password = null): void
    {
        DB::table('pegawai')->insert([
            'pegawai_pin'           => $pin,
            'pegawai_nama'          => 'Pegawai ' . $pin,
            'password'              => $password ?? Hash::make('secret'),
            'auth_token'            => $token,
            'auth_token_expires_at' => $expires,
            'must_change_password'  => false,
            'role'                  => 'user',
            'pegawai_status'        => 1,
        ]);
    }

    private function api(string $method, string $uri, array $data = [], ?string $token = null)
    {
        $server = ['HTTP_ACCEPT' => 'application/json'];
        if ($token !== null) {
            $server['HTTP_AUTHORIZATION'] = "Bearer $token";
        }

        $request = Request::create($uri, $method, $data, [], [], $server);
        $request->headers->set('Accept', 'application/json');

        return $this->app->handle($request);
    }

    private function json($response): array
    {
        return json_decode((string) $response->getContent(), true) ?: [];
    }

    private function setEnv(array $values): void
    {
        foreach ($values as $key => $value) {
            $this->oldEnv[$key] = getenv($key);
            putenv("$key=$value");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }
    }

    private function restoreEnv(): void
    {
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
}
