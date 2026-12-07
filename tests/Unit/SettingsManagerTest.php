<?php

namespace Tests\Unit;

use App\Services\SettingsManager;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Exceptions\HttpResponseException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[PreserveGlobalState(false)]
class SettingsManagerTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        $this->storage = sys_get_temp_dir() . '/settings-test-' . bin2hex(random_bytes(6));
        mkdir($this->storage . '/app', 0777, true);
        mkdir($this->storage . '/logs', 0777, true);

        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app->useStoragePath($this->storage);

        $this->resetStatics();
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->storage);

        parent::tearDown();
    }

    #[RunInSeparateProcess]
    public function test_file_tidak_ada_memakai_defaults_lalu_simpan_membuat_file(): void
    {
        $this->assertFileDoesNotExist($this->settingsPath());
        $this->assertSame($this->defaults(), SettingsManager::all());

        $holidays = [['tanggal' => '2026-08-17'], ['tanggal' => '2026-12-25']];
        SettingsManager::set('holidays', $holidays);
        SettingsManager::save();

        $this->assertFileExists($this->settingsPath());
        $saved = json_decode(file_get_contents($this->settingsPath()), true);
        $this->assertIsArray($saved);
        $this->assertSame($holidays, $saved['holidays']);
    }

    #[RunInSeparateProcess]
    public function test_simpan_kedua_proses_tidak_menghapus_perubahan_lain(): void
    {
        $holidaysBaru = [['tanggal' => '2026-08-17'], ['tanggal' => '2026-12-25']];

        // Request A dimulai saat file belum ada, jadi yang dimuatnya defaults tanpa departments.
        $dimuatA = SettingsManager::all();
        SettingsManager::set('holidays', $holidaysBaru);
        $dataA = SettingsManager::all();

        // File sudah ada dan berisi perubahan dari proses lain.
        $this->writeSettings([
            'holidays'    => [['tanggal' => '2026-01-01']],
            'departments' => ['Produksi'],
        ]);

        // Request B.
        $this->resetStatics();
        SettingsManager::set('departments', ['Produksi', 'Gudang']);
        SettingsManager::save();

        // Request A menyelesaikan simpanannya.
        $this->resetStatics();
        $this->restoreData($dataA, $dimuatA);
        SettingsManager::save();

        $saved = json_decode(file_get_contents($this->settingsPath()), true);
        $this->assertSame($holidaysBaru, $saved['holidays']);
        $this->assertSame(['Produksi', 'Gudang'], $saved['departments']);
    }

    #[RunInSeparateProcess]
    public function test_simpan_key_yang_tidak_diubah_tidak_menimpa_perubahan_proses_lain(): void
    {
        $this->writeSettings([
            'holidays'    => [['tanggal' => '2026-01-01']],
            'departments' => ['Produksi'],
        ]);

        // Request A memuat file lama, B menyimpan hari libur baru, lalu A menyimpan departemen.
        $this->resetStatics();
        $dataA = SettingsManager::all();

        $this->resetStatics();
        SettingsManager::set('holidays', [['tanggal' => '2026-08-17']]);
        SettingsManager::save();

        $this->resetStatics();
        $this->restoreData($dataA);
        SettingsManager::set('departments', ['Produksi', 'Gudang']);
        SettingsManager::save();

        $saved = json_decode(file_get_contents($this->settingsPath()), true);
        $this->assertSame([['tanggal' => '2026-08-17']], $saved['holidays'], 'Hari libur dari proses lain hilang.');
        $this->assertSame(['Produksi', 'Gudang'], $saved['departments']);
    }

    #[RunInSeparateProcess]
    public function test_file_rusak_menolak_simpan_dan_tidak_menimpa(): void
    {
        $this->writeRawSettings('{ ini bukan json');

        SettingsManager::set('holidays', [['tanggal' => '2026-08-17']]);

        try {
            SettingsManager::save();
            $this->fail('Simpan ke file rusak seharusnya ditolak.');
        } catch (HttpResponseException $e) {
            $this->assertSame(500, $e->getResponse()->getStatusCode());
            $this->assertStringContainsString('Gagal menyimpan', $e->getResponse()->getData(true)['message']);
        }

        $this->assertSame('{ ini bukan json', file_get_contents($this->settingsPath()));
        $this->assertSame([], glob($this->storage . '/app/settings.json.bak-*'));
    }

    #[RunInSeparateProcess]
    public function test_file_rusak_masih_dibaca_sebagai_defaults(): void
    {
        $this->writeRawSettings('{ ini bukan json');

        $this->assertSame($this->defaults(), SettingsManager::all());
    }

    #[RunInSeparateProcess]
    public function test_tidak_ada_pembaca_yang_melihat_file_kosong(): void
    {
        $this->writeSettings(['departments' => ['A']]);

        $sentinel = $this->storage . '/reader-stop';
        $readerScript = $this->storage . '/reader.php';
        file_put_contents($readerScript, <<<'PHP'
<?php
$file = $argv[1];
$sentinel = $argv[2];
$kosong = $rusak = $bacaan = 0;
for ($i = 0; $i < 2000000; $i++) {
    if (file_exists($sentinel)) break;
    $raw = @file_get_contents($file);
    $bacaan++;
    if ($raw === '' || $raw === false) { $kosong++; continue; }
    json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE) { $rusak++; }
}
echo json_encode(['bacaan' => $bacaan, 'kosong' => $kosong, 'rusak' => $rusak]);
PHP);

        $proses = proc_open(
            [PHP_BINARY, $readerScript, $this->settingsPath(), $sentinel],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($proses);

        $bacaanRusak = 0;
        for ($i = 0; $i < 300; $i++) {
            $this->resetStatics();
            SettingsManager::set('departments', $i % 2 === 0 ? ['A'] : ['B']);
            SettingsManager::save();

            $raw = file_get_contents($this->settingsPath());
            $decoded = json_decode($raw, true);
            if (!is_array($decoded) || !array_key_exists('departments', $decoded)) {
                $bacaanRusak++;
            }
        }

        touch($sentinel);
        $keluaran = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proses);

        $ringkasan = json_decode($keluaran, true);
        $this->assertIsArray($ringkasan, 'Pembaca paralel tidak melaporkan hasil: ' . $keluaran);
        $this->assertGreaterThan(0, $ringkasan['bacaan']);
        $this->assertSame(0, $bacaanRusak, 'Pembacaan di sela simpanan menemukan file kosong/rusak.');
        $this->assertSame(0, $ringkasan['kosong'], 'Pembaca paralel menemukan file kosong.');
        $this->assertSame(0, $ringkasan['rusak'], 'Pembaca paralel menemukan JSON rusak.');
    }

    #[RunInSeparateProcess]
    public function test_folder_tidak_bisa_ditulis_tetap_bisa_menyimpan(): void
    {
        $this->writeSettings(['departments' => ['A']]);
        chmod($this->storage . '/app', 0555);

        try {
            $this->resetStatics();
            SettingsManager::set('departments', ['A', 'B']);
            SettingsManager::save();
        } finally {
            chmod($this->storage . '/app', 0755);
        }

        $saved = json_decode(file_get_contents($this->settingsPath()), true);
        $this->assertSame(['A', 'B'], $saved['departments']);
    }

    #[RunInSeparateProcess]
    public function test_cadangan_harian_dan_pembersihan(): void
    {
        $this->writeSettings(array_merge($this->defaults(), ['departments' => ['A']]));
        $hariIni = date('Y-m-d');
        $cadanganHariIni = $this->storage . '/app/settings.json.bak-' . $hariIni;

        $this->resetStatics();
        SettingsManager::set('departments', ['A']);
        SettingsManager::save();
        $this->assertFileExists($cadanganHariIni);
        $this->assertCount(1, glob($this->storage . '/app/settings.json.bak-*'));

        $this->resetStatics();
        SettingsManager::set('departments', ['A']);
        SettingsManager::save();
        $this->assertCount(1, glob($this->storage . '/app/settings.json.bak-*'));

        $tua1 = $this->storage . '/app/settings.json.bak-2000-01-01';
        $tua2 = $this->storage . '/app/settings.json.bak-2000-01-02';
        file_put_contents($tua1, '{}');
        file_put_contents($tua2, '{}');

        $sebelumSimpanTerakhir = json_decode(file_get_contents($this->settingsPath()), true);
        $this->resetStatics();
        SettingsManager::set('departments', ['A', 'B']);
        SettingsManager::save();

        $this->assertFileDoesNotExist($tua1);
        $this->assertFileDoesNotExist($tua2);
        $this->assertFileExists($cadanganHariIni);
        $this->assertCount(1, glob($this->storage . '/app/settings.json.bak-*'));

        $cadangan = json_decode(file_get_contents($cadanganHariIni), true);
        $terakhir = json_decode(file_get_contents($this->settingsPath()), true);
        $this->assertSame($sebelumSimpanTerakhir, $cadangan, 'Cadangan harus berisi isi file sebelum simpanan terakhir.');
        $this->assertNotSame($cadangan['departments'], $terakhir['departments']);
    }

    #[RunInSeparateProcess]
    public function test_izin_file_baru_sama_dengan_file_lama(): void
    {
        $this->writeSettings($this->defaults());
        chmod($this->settingsPath(), 0640);
        clearstatcache();

        SettingsManager::save();

        clearstatcache();
        $this->assertIsArray(json_decode(file_get_contents($this->settingsPath()), true));
        $this->assertSame(0640, fileperms($this->settingsPath()) & 0777);
    }

    private function settingsPath(): string
    {
        return $this->storage . '/app/settings.json';
    }

    private function writeSettings(array $data): void
    {
        $this->writeRawSettings(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    private function writeRawSettings(string $raw): void
    {
        file_put_contents($this->settingsPath(), $raw);
    }

    private function defaults(): array
    {
        $properti = new ReflectionProperty(SettingsManager::class, 'defaults');

        return $properti->getValue();
    }

    private function resetStatics(): void
    {
        // path sengaja tidak disentuh: proses terpisah memulai dengan path belum diinisialisasi.
        foreach (['loaded' => false, 'data' => [], 'saatDimuat' => []] as $nama => $nilai) {
            if (!property_exists(SettingsManager::class, $nama)) continue; // supaya tes ini juga bisa dijalankan pada kode lama
            $properti = new ReflectionProperty(SettingsManager::class, $nama);
            $properti->setValue(null, $nilai);
        }
    }

    private function restoreData(array $data, ?array $dimuat = null): void
    {
        $properti = new ReflectionProperty(SettingsManager::class, 'data');
        $properti->setValue(null, $data);

        // $dimuat = isi file saat request dimuat, dasar untuk tahu key mana yang diubah request ini.
        if (property_exists(SettingsManager::class, 'saatDimuat')) {
            $properti = new ReflectionProperty(SettingsManager::class, 'saatDimuat');
            $properti->setValue(null, $dimuat ?? $data);
        }

        $properti = new ReflectionProperty(SettingsManager::class, 'loaded');
        $properti->setValue(null, true);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) return;

        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        ) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
