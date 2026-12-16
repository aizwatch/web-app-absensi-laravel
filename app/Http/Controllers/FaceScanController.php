<?php

namespace App\Http\Controllers;

use App\Services\SettingsManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/**
 * Absen face scan + GPS (pilot, whitelist di settings.json → face_scan.pins).
 *
 * ponytail: descriptor wajah dihitung di browser (face-api), server hanya membandingkan jarak.
 * Client yang paham teknis bisa mengirim descriptor palsu, GPS bisa di-fake, dan belum ada liveness.
 * Pengaman pilot = whitelist kecil + foto audit 2 bulan. Upgrade bila diperluas: verifikasi wajah di server + liveness.
 */
class FaceScanController extends Controller
{
    private const MAX_GPS_ACCURACY_M = 100;
    private const MIN_INTERVAL_S = 60;

    /** GET /api/face/status — tombol & alur di SPA */
    public function status(Request $request)
    {
        $pin = $this->allowedPin($request);
        $enrolled = $pin && DB::table('pegawai')->where('pegawai_pin', $pin)->whereNotNull('face_descriptor')->exists();

        return $this->ok(['enabled' => (bool) $pin, 'enrolled' => $enrolled]);
    }

    /** POST /api/face/enroll — karyawan daftar wajah sendiri, sekali; reset hanya oleh admin */
    public function enroll(Request $request)
    {
        if (! $pin = $this->allowedPin($request)) return $this->fail('Akun Anda belum diaktifkan untuk absen wajah', 403);
        if ($err = $this->invalid($request, ['foto' => 'required|image|max:5120'])) return $err;
        if (! $desc = $this->descriptor($request)) return $this->fail('Data wajah tidak valid', 422);

        $updated = DB::table('pegawai')->where('pegawai_pin', $pin)->whereNull('face_descriptor')
            ->update(['face_descriptor' => json_encode($desc)]);
        if (! $updated) return $this->fail('Wajah sudah terdaftar. Minta admin untuk reset.', 409);

        $request->file('foto')->storeAs('face/enroll', "$pin.jpg");

        return $this->ok(null, 'Wajah berhasil didaftarkan');
    }

    /** POST /api/face/scan — cek wajah + lokasi, lalu tulis att_log sn='FACE' dengan jam server */
    public function scan(Request $request)
    {
        if (! $pin = $this->allowedPin($request)) return $this->fail('Akun Anda belum diaktifkan untuk absen wajah', 403);
        if ($err = $this->invalid($request, [
            'foto'     => 'required|image|max:5120',
            'lat'      => 'required|numeric|between:-90,90',
            'lng'      => 'required|numeric|between:-180,180',
            'accuracy' => 'required|numeric|min:0',
        ])) return $err;

        $stored = DB::table('pegawai')->where('pegawai_pin', $pin)->value('face_descriptor');
        if (! $stored) return $this->fail('Wajah belum didaftarkan', 409);
        if (! $desc = $this->descriptor($request)) return $this->fail('Data wajah tidak valid', 422);

        $cfg = $this->cfg();
        $selisih = round(self::euclidean($desc, json_decode($stored, true)), 3);
        if ($selisih >= $cfg['threshold']) return $this->tolak($pin, $selisih, 'Wajah tidak cocok dengan data terdaftar');

        $acc = (float) $request->input('accuracy');
        if ($acc > self::MAX_GPS_ACCURACY_M)
            return $this->tolak($pin, $selisih, 'Sinyal GPS kurang akurat (±'.round($acc).' m). Coba di tempat terbuka lalu ulangi.');

        if (! $cfg['locations']) return $this->fail('Lokasi absen belum diatur admin', 422);
        [$lokasi, $jarak] = self::nearest((float) $request->input('lat'), (float) $request->input('lng'), $cfg['locations']);
        if ($jarak > $lokasi['radius_m'])
            return $this->tolak($pin, $selisih, 'Di luar area absen ('.round($jarak).' m dari '.$lokasi['nama'].', maks '.$lokasi['radius_m'].' m)');

        $now = now();
        $error = DB::transaction(function () use ($pin, $now) {
            DB::table('pegawai')->where('pegawai_pin', $pin)->lockForUpdate()->first(['pegawai_pin']);

            // satu absen wajah per PIN per menit (auto-scan + tombol, atau ketuk dua kali)
            $terakhir = DB::table('att_log')->where('pin', $pin)->where('sn', 'FACE')
                ->where('scan_date', '>', $now->copy()->subSeconds(self::MIN_INTERVAL_S)->format('Y-m-d H:i:s'))
                ->max('scan_date');
            if ($terakhir) {
                return 'Absen sudah tercatat '.(int) now()->diffInSeconds($terakhir, true).' detik lalu. Tunggu sebentar bila ingin absen lagi.';
            }

            DB::table('att_log')->insert([
                'sn'         => 'FACE',
                'scan_date'  => $now->format('Y-m-d H:i:s'),
                'pin'        => $pin,
                'verifymode' => 1,
                'inoutmode'  => 0,
                'reserved'   => 0,
                'work_code'  => 0,
                'att_id'     => '0',
            ]);

            return null;
        });
        if ($error) return $this->fail($error, 409);

        $request->file('foto')->storeAs('face/scan/'.$now->format('Y-m-d'), "{$pin}_".$now->format('His').'.jpg');
        // selisih saat berhasil ikut dicatat: menunjukkan seberapa dekat karyawan ke batas threshold
        Log::info('face scan berhasil', ['pin' => $pin, 'selisih' => $selisih]);

        return $this->ok(['jam' => $now->format('H:i:s'), 'lokasi' => $lokasi['nama']],
            'Absen tercatat '.$now->format('H:i').' di '.$lokasi['nama']);
    }

    /** GET /api/face/enrolled (admin) — daftar PIN yang sudah daftar wajah */
    public function enrolled()
    {
        return $this->ok(DB::table('pegawai')->whereNotNull('face_descriptor')->pluck('pegawai_pin')->map(fn ($p) => (string) $p));
    }

    /** DELETE /api/face/{pin}/enroll (admin) — reset agar karyawan bisa daftar ulang */
    public function reset(string $pin)
    {
        DB::table('pegawai')->where('pegawai_pin', $pin)->update(['face_descriptor' => null]);
        Storage::delete("face/enroll/$pin.jpg");

        return $this->ok(null, 'Wajah direset, karyawan bisa daftar ulang');
    }

    /** GET /api/face/foto?pin=&at=Y-m-d H:i:s[&enroll=1] (admin) — foto audit */
    public function foto(Request $request)
    {
        $pin = (string) $request->query('pin');
        $at  = (string) $request->query('at');
        if (! preg_match('/^\w+$/', $pin)) return $this->fail('PIN tidak valid', 422);

        if ($request->boolean('enroll')) {
            $path = "face/enroll/$pin.jpg";
        } else {
            if (! preg_match('/^(\d{4}-\d{2}-\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $at, $m)) return $this->fail('Waktu tidak valid', 422);
            $path = "face/scan/{$m[1]}/{$pin}_{$m[2]}{$m[3]}{$m[4]}.jpg";
        }

        return Storage::exists($path) ? Storage::response($path) : $this->fail('Foto tidak ada (dihapus otomatis setelah 2 bulan)', 404);
    }

    // ── helpers ──

    private function cfg(): array
    {
        return array_merge(['pins' => [], 'locations' => [], 'threshold' => 0.5], SettingsManager::get('face_scan', []));
    }

    private function allowedPin(Request $request): ?string
    {
        $pin = (string) ($request->attributes->get('auth_user')->pegawai_pin ?? '');

        return $pin !== '' && in_array($pin, array_map('strval', $this->cfg()['pins']), true) ? $pin : null;
    }

    /** descriptor dikirim sebagai JSON string (multipart bersama foto) */
    private function descriptor(Request $request): ?array
    {
        $d = json_decode((string) $request->input('descriptor'), true);
        if (! is_array($d) || count($d) !== 128 || array_filter($d, fn ($v) => ! is_int($v) && ! is_float($v))) return null;

        return array_map('floatval', array_values($d));
    }

    public static function euclidean(array $a, array $b): float
    {
        $sum = 0.0;
        foreach ($a as $i => $v) $sum += ($v - ($b[$i] ?? 0)) ** 2;

        return sqrt($sum);
    }

    /** @return array{0: array, 1: float} lokasi terdekat + jaraknya (meter, haversine) */
    public static function nearest(float $lat, float $lng, array $locations): array
    {
        $best = null;
        foreach ($locations as $loc) {
            $dLat = deg2rad($loc['lat'] - $lat);
            $dLng = deg2rad($loc['lng'] - $lng);
            $h = sin($dLat / 2) ** 2 + cos(deg2rad($lat)) * cos(deg2rad($loc['lat'])) * sin($dLng / 2) ** 2;
            $m = 6371000 * 2 * asin(min(1, sqrt($h)));
            if (! $best || $m < $best[1]) $best = [$loc, $m];
        }

        return $best;
    }

    private function invalid(Request $request, array $rules)
    {
        $v = Validator::make($request->all(), $rules);

        return $v->fails() ? $this->fail($v->errors()->first(), 422) : null;
    }

    private function ok($data = null, ?string $message = null)
    {
        return response()->json(array_filter(['success' => true, 'message' => $message, 'data' => $data], fn ($v) => $v !== null));
    }

    /** Absen ditolak: catat selisih wajah ke log supaya threshold bisa disetel dari data nyata. */
    private function tolak(string $pin, float $selisih, string $message)
    {
        Log::warning('face scan ditolak', ['pin' => $pin, 'selisih' => $selisih, 'alasan' => $message]);

        return $this->fail($message, 422);
    }

    private function fail(string $message, int $code)
    {
        return response()->json(['success' => false, 'message' => $message], $code);
    }
}
