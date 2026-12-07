<?php

namespace App\Services;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Log;

class SettingsManager
{
    protected static string $path;
    protected static array $data = [];
    protected static bool $loaded = false;
    // Data saat file terakhir dimuat; dipakai save() untuk tahu key mana yang diubah request ini.
    protected static array $saatDimuat = [];

    protected static array $defaults = [
        'pin'               => '1234',
        'ist_window_dari'   => '10:00',
        'ist_window_sampai' => '16:10',
        'shifts'            => [
            ['id' => 'normal', 'nama' => 'Normal', 'jam_masuk' => '08:00', 'batas_terlambat' => '08:06', 'jam_pulang' => '17:00'],
            ['id' => 'art',    'nama' => 'ART',    'jam_masuk' => '08:30', 'batas_terlambat' => '08:36', 'jam_pulang' => '17:00'],
        ],
        'employee_shifts'  => [],
        'holidays'         => [],
        'daily_overrides'  => [],
        'scan_notes'       => [],
    ];

    public static function load(): void
    {
        static::$path = storage_path('app/settings.json');

        if (file_exists(static::$path)) {
            $saved = json_decode(file_get_contents(static::$path), true) ?? [];

            // migrasi format lama
            if (empty($saved['shifts'])) {
                $saved['shifts'] = [
                    ['id' => 'normal', 'nama' => 'Normal',
                     'jam_masuk' => $saved['jam_masuk_normal'] ?? '08:00',
                     'batas_terlambat' => $saved['jam_masuk_batas_terlambat'] ?? '08:06',
                     'jam_pulang' => $saved['jam_pulang'] ?? '17:00'],
                    ['id' => 'art', 'nama' => 'ART', 'jam_masuk' => '08:30', 'batas_terlambat' => '08:36', 'jam_pulang' => '17:00'],
                ];
                unset($saved['jam_masuk_normal'], $saved['jam_masuk_batas_terlambat'], $saved['jam_pulang']);
            }

            static::$data = array_merge(static::$defaults, $saved);
        } else {
            static::$data = static::$defaults;
        }

        static::$loaded = true;
        static::$saatDimuat = static::$data;
    }

    public static function all(): array
    {
        if (!static::$loaded) static::load();
        return static::$data;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (!static::$loaded) static::load();
        return static::$data[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        if (!static::$loaded) static::load();
        static::$data[$key] = $value;
    }

    public static function save(): void
    {
        if (!static::$loaded) {
            static::load();
        }

        $folder = dirname(static::$path);
        $kunci = @fopen($folder . '/settings.lock', 'c');
        if ($kunci === false) {
            Log::warning('File kunci pengaturan tidak bisa dibuka, simpan dijalankan tanpa kunci.', ['folder' => $folder]);
        } elseif (!flock($kunci, LOCK_EX)) {
            Log::warning('File kunci pengaturan tidak bisa dikunci, simpan dijalankan tanpa kunci.', ['folder' => $folder]);
            fclose($kunci);
            $kunci = null;
        }

        try {
            $raw = is_file(static::$path) ? file_get_contents(static::$path) : null;
            $data = [];

            if ($raw !== null) {
                $data = json_decode($raw === false ? '' : $raw, true);
                if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
                    Log::error('File pengaturan rusak, simpan ditolak.', ['path' => static::$path]);
                    static::gagalSimpan('Gagal menyimpan. File pengaturan rusak, minta admin memeriksa storage/app/settings.json.');
                }

                $cadangan = $folder . '/settings.json.bak-' . date('Y-m-d');
                if (!file_exists($cadangan) && !@copy(static::$path, $cadangan)) {
                    Log::warning('Cadangan pengaturan gagal dibuat.', ['path' => static::$path]);
                }

                $batas = date('Y-m-d', strtotime('-14 days'));
                foreach (glob($folder . '/settings.json.bak-*') ?: [] as $file) {
                    if (preg_match('/^settings\.json\.bak-(\d{4}-\d{2}-\d{2})$/', basename($file), $cocok) && $cocok[1] < $batas) {
                        @unlink($file);
                    }
                }
            }

            // Key yang tidak diubah request ini tidak boleh menimpa perubahan proses lain yang masuk setelahnya.
            foreach (static::$data as $key => $nilai) {
                $diubah = !array_key_exists($key, static::$saatDimuat) || static::$saatDimuat[$key] !== $nilai;
                if ($diubah || !array_key_exists($key, $data)) {
                    $data[$key] = $nilai;
                }
            }

            $isi = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            $sementara = $folder . '/settings.json.tmp-' . bin2hex(random_bytes(8));
            $izin = $raw !== null ? (fileperms(static::$path) & 0777) : (0666 & ~umask());

            // Folder yang tidak mengizinkan file baru (hosting ketat) tetap harus bisa menyimpan.
            $atomik = false;
            try {
                if (@file_put_contents($sementara, $isi) !== false) {
                    @chmod($sementara, $izin);
                    $atomik = @rename($sementara, static::$path);
                }
            } catch (\Throwable) {
                $atomik = false;
            }

            if (!$atomik) {
                Log::warning('Ganti file pengaturan secara atomik gagal, menulis langsung.', ['path' => static::$path]);
                if (@file_put_contents(static::$path, $isi) === false) {
                    static::gagalSimpan('Gagal menyimpan. Folder storage/app tidak bisa ditulis.');
                }
            }

            if (file_exists($sementara)) {
                @unlink($sementara);
            }

            static::$data = $data;
            static::$saatDimuat = $data;
        } finally {
            if (is_resource($kunci)) {
                fclose($kunci);
            }
        }
    }

    // SPA tidak mengirim Accept: application/json, jadi error biasa dirender sebagai HTML dan pesannya tidak sampai ke layar.
    private static function gagalSimpan(string $pesan): never
    {
        throw new HttpResponseException(response()->json(['success' => false, 'message' => $pesan], 500));
    }

    public static function public(): array
    {
        $data = static::all();
        unset($data['pin']);
        return $data;
    }
}
