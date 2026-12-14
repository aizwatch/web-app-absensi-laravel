<?php

namespace Tests\Feature;

use App\Services\SettingsManager;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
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
            $table->string('diisi_oleh', 100)->nullable();
            $table->text('riwayat_edit')->nullable();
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

    // ── Admin mengisi atas nama karyawan ──

    public function test_admin_mengisi_langsung_disetujui_dan_scan_masuk(): void
    {
        $this->pada('2026-12-15');

        $this->isikan()->assertOk();

        $row = DB::table('absensi_mandiri')->first();
        $this->assertSame(['A', 'approved', 'B', 'B'], [$row->pegawai_pin, $row->status, $row->diisi_oleh, $row->reviewed_by]);
        $this->assertSame(['2026-11-20 17:00:00'], $this->scan());
    }

    public function test_non_admin_tidak_bisa_mengisi_atas_nama(): void
    {
        $this->pada('2026-12-15');

        $this->isikan(token: 'token-a', ubah: ['password' => 'rahasia-a'])->assertForbidden();
        $this->assertSame(0, DB::table('absensi_mandiri')->count());
    }

    public function test_admin_ditolak_bila_lebih_31_hari_tanpa_catatan_atau_password_salah(): void
    {
        $this->pada('2026-12-15');

        $this->isikan(['tanggal' => '2026-11-13'])->assertStatus(422);
        $this->isikan(['catatan' => '||jam2=18:00'])->assertStatus(422);
        $this->isikan(['password' => 'salah'])->assertStatus(401);
        $this->assertSame(0, DB::table('absensi_mandiri')->count());
    }

    public function test_isian_admin_tetap_memotong_kuota_lupa(): void
    {
        $this->pada('2026-12-15');
        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $tanggal) {
            $this->isikan(['tanggal' => $tanggal])->assertOk();
        }

        $this->isikan(['tanggal' => '2026-12-04'])->assertStatus(422);
    }

    public function test_jam_yang_sudah_terisi_tidak_meninggalkan_apa_pun(): void
    {
        $this->pada('2026-12-15');
        $this->isikan()->assertOk();

        $this->isikan(['tipe' => 'lembur', 'attachment' => UploadedFile::fake()->create('bukti.pdf', 10)])->assertStatus(422);

        $this->assertSame(1, DB::table('absensi_mandiri')->count());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    // ── Admin mengedit ──

    public function test_edit_jam_mengganti_scan_dan_mencatat_nilai_lama(): void
    {
        $this->pada('2026-12-15');
        $this->isikan(['jam' => '05:00'])->assertOk();
        $id = DB::table('absensi_mandiri')->value('id');

        $this->edit($id, ['jam' => '17:00', 'pegawai_pin' => 'B'])->assertOk();

        $this->assertSame(['2026-11-20 17:00:00'], $this->scan());
        $row = DB::table('absensi_mandiri')->first();
        $this->assertSame(['A', 'approved'], [$row->pegawai_pin, $row->status]);
        $this->assertStringContainsString('B: jam 05:00 → 17:00', $row->riwayat_edit);
    }

    public function test_edit_bentrok_jam_tidak_mengubah_apa_pun(): void
    {
        $this->pada('2026-12-15');
        $this->isikan(['jam' => '05:00'])->assertOk();
        $id = DB::table('absensi_mandiri')->value('id');
        DB::table('att_log')->insert([
            'sn' => 'MESIN', 'scan_date' => '2026-11-20 17:00:00', 'pin' => 'A',
            'verifymode' => 1, 'inoutmode' => 1, 'reserved' => 0, 'work_code' => 0, 'att_id' => '0',
        ]);
        $catatan = $this->catatanScan();

        $this->edit($id, ['jam' => '17:00'])->assertStatus(422);

        $this->assertSame(['2026-11-20 05:00:00', '2026-11-20 17:00:00'], $this->scan());
        $this->assertSame('05:00:00', DB::table('absensi_mandiri')->value('jam'));
        $this->assertNull(DB::table('absensi_mandiri')->value('riwayat_edit'));
        $this->assertSame($catatan, $this->catatanScan());
    }

    public function test_edit_pengajuan_pending_tidak_membuat_scan_dan_bisa_ganti_lampiran(): void
    {
        $this->pada('2026-12-15');
        $id = $this->pending('pending');

        $this->edit($id, ['tipe' => 'lembur', 'attachment' => UploadedFile::fake()->create('baru.pdf', 10)])->assertOk();

        $row = DB::table('absensi_mandiri')->first();
        $this->assertSame(['pending', 'lembur'], [$row->status, $row->tipe]);
        Storage::disk('public')->assertExists($row->attachment);
        $this->assertStringContainsString('lampiran diganti', $row->riwayat_edit);
        $this->assertSame([], $this->scan());
    }

    public function test_edit_ditolak_untuk_non_admin_status_rejected_dan_tanpa_perubahan(): void
    {
        $this->pada('2026-12-15');
        $id = $this->pending('pending');

        $this->edit($id, ['jam' => '17:00'], 'token-a')->assertForbidden();
        $this->edit($id, ['tanggal' => '2026-12-14', 'jam' => '08:00', 'catatan' => 'awal'])->assertStatus(422);

        DB::table('absensi_mandiri')->update(['status' => 'rejected']);
        $this->edit($id, ['jam' => '17:00'])->assertStatus(422);
        $this->assertSame('08:00:00', DB::table('absensi_mandiri')->value('jam'));
    }

    // ── Perbaikan: batalkan/edit dan setujui ──

    public function test_batalkan_hanya_menghapus_override_buatan_mandiri(): void
    {
        $this->pada('2026-12-15');
        $this->isikan(['tipe' => 'ganti_shift', 'catatan' => 'setengah_pagi_preset||tukar jadwal'])->assertOk();
        $buatanAdmin = ['id' => 'ov-1', 'tanggal' => '2026-11-20', 'tipe' => 'ganti_shift', 'berlaku_untuk' => ['A', 'B']];
        $this->muatUlangSettings();
        $this->atur('daily_overrides', [...SettingsManager::get('daily_overrides'), $buatanAdmin]);
        $id = DB::table('absensi_mandiri')->value('id');

        $this->withToken('token-b')->postJson("/api/absensi-mandiri/$id/revoke")->assertOk();

        $this->muatUlangSettings();
        $this->assertSame(['ov-1'], array_column(SettingsManager::get('daily_overrides'), 'id'));
    }

    public function test_setujui_memeriksa_ulang_kuota_lupa(): void
    {
        $this->pada('2026-12-15');
        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $tanggal) {
            $this->isikan(['tanggal' => $tanggal])->assertOk();
        }
        $id = $this->pending('pending');

        $this->withToken('token-b')->postJson("/api/absensi-mandiri/$id/approve")->assertStatus(422);

        $this->assertSame('pending', DB::table('absensi_mandiri')->where('id', $id)->value('status'));
        $this->assertCount(3, $this->scan());
    }

    // ── helpers ──

    private function pending(string $status): int
    {
        return DB::table('absensi_mandiri')->insertGetId([
            'pegawai_pin' => 'A', 'tanggal' => '2026-12-14', 'jam' => '08:00:00', 'tipe' => 'lupa',
            'catatan' => 'awal', 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function edit(int $id, array $ubah, string $token = 'token-b')
    {
        $row = DB::table('absensi_mandiri')->where('id', $id)->first();

        return $this->withToken($token)->post("/api/absensi-mandiri/$id/edit", array_merge([
            'tanggal' => $row->tanggal, 'tipe' => $row->tipe, 'jam' => substr((string) $row->jam, 0, 5), 'catatan' => $row->catatan,
        ], $ubah));
    }

    private function catatanScan(): array
    {
        $this->muatUlangSettings();

        return SettingsManager::get('scan_notes', []);
    }

    private function isikan(array $ubah = [], string $token = 'token-b')
    {
        return $this->withToken($token)->post('/api/absensi-mandiri/admin', array_merge([
            'pegawai_pin' => 'A', 'tanggal' => '2026-11-20', 'tipe' => 'lupa', 'jam' => '17:00',
            'catatan' => 'lupa scan pulang', 'password' => 'rahasia-b',
        ], $ubah));
    }

    /** @return list<string> */
    private function scan(): array
    {
        return DB::table('att_log')->orderBy('scan_date')->pluck('scan_date')->all();
    }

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
