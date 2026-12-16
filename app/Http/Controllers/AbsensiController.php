<?php

namespace App\Http\Controllers;

use App\Services\AbsensiService;
use App\Services\SettingsManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AbsensiController extends Controller
{
    public function hariIni(Request $request)
    {
        $data = AbsensiService::getAttLogGroupedToday();
        $auth = $request->attributes->get('auth_user');
        if (($auth->role ?? '') !== 'admin') {
            $pin = (string) ($auth->pegawai_pin ?? '');
            foreach ($data as &$row) {
                if ((string) ($row['pin'] ?? '') === $pin) {
                    continue;
                }
                $row['catatan'] = null;
                if (isset($row['override']) && is_array($row['override']) && is_string($row['override']['nama'] ?? null)) {
                    $row['override']['nama'] = explode(' — ', $row['override']['nama'], 2)[0];
                }
            }
            unset($row);
        }

        return response()->json(['success' => true, 'data' => $data, 'total' => count($data)]);
    }

    public function filter(Request $request)
    {
        $today  = now()->toDateString();
        $dari   = $request->query('tanggal_dari', $today);
        $sampai = $request->query('tanggal_sampai', $today);
        $data   = AbsensiService::getAttLogGrouped($dari, $sampai);
        return response()->json(['success' => true, 'data' => $data, 'total' => count($data)]);
    }

    public function karyawan(Request $request, string $pin)
    {
        $auth = $request->attributes->get('auth_user');
        if (($auth->role ?? '') !== 'admin' && (string) ($auth->pegawai_pin ?? '') !== (string) $pin) {
            return response()->json(['success' => false, 'message' => 'Tidak punya akses'], 403);
        }

        $bulan        = $request->query('bulan', now()->format('Y-m'));
        if (! $this->bulanValid($bulan)) {
            return response()->json(['success' => false, 'message' => 'Format bulan harus YYYY-MM'], 422);
        }
        [$year, $month] = explode('-', $bulan);
        $dari         = "{$bulan}-01";
        $sampai       = date('Y-m-t', mktime(0, 0, 0, (int)$month, 1, (int)$year));
        $data         = AbsensiService::getAttLogGrouped($dari, $sampai);
        $filtered     = array_values(array_filter($data, fn($r) => (string)$r['pin'] === (string)$pin));
        return response()->json(['success' => true, 'data' => $filtered, 'bulan' => $bulan]);
    }

    public function bermasalah(Request $request)
    {
        $bulan          = $request->query('bulan', now()->format('Y-m'));
        if (! $this->bulanValid($bulan)) {
            return response()->json(['success' => false, 'message' => 'Format bulan harus YYYY-MM'], 422);
        }
        [$year, $month] = explode('-', $bulan);
        $dari           = "{$bulan}-01";
        $sampai         = date('Y-m-t', mktime(0, 0, 0, (int)$month, 1, (int)$year));

        $today      = now()->toDateString();
        $sampai     = min($sampai, date('Y-m-d', strtotime($today . ' -1 day')));
        if ($dari > $sampai) {
            return response()->json(['success' => true, 'data' => [], 'bulan' => $bulan]);
        }

        $allRows    = AbsensiService::getAttLogGrouped($dari, $sampai);
        $settings   = SettingsManager::all();
        $holidays   = collect($settings['holidays'] ?? [])->pluck('tanggal')->flip()->all();
        $activePins = DB::table('pegawai')->where('pegawai_status', 1)
            ->pluck('pegawai_pin')->map(fn($p) => (string)$p)->flip()->all();

        $problems = [];
        foreach ($allRows as $row) {
            $pin = (string)$row['pin'];
            if (!isset($activePins[$pin])) continue;
            if ($row['catatan']) continue;

            $tanggal = $row['tanggal'];
            if (isset($holidays[$tanggal])) continue;

            $shiftId   = $settings['employee_shifts'][$pin] ?? 'normal';
            $shift     = collect($settings['shifts'])->firstWhere('id', $shiftId) ?? $settings['shifts'][0] ?? null;
            $hariKerja = $shift['hari_kerja'] ?? [1, 2, 3, 4, 5, 6];
            $dow       = (int)date('w', strtotime($tanggal));
            if (!in_array($dow, $hariKerja)) continue;

            $isScanTunggal = $row['scan_masuk']
                && !$row['scan_pulang']
                && !$row['scan_istirahat1']
                && !$row['scan_istirahat2'];

            $isMissingPulang = $row['scan_masuk']
                && !$row['scan_pulang']
                && ($row['scan_istirahat1'] || $row['scan_istirahat2']);

            $hasIstWindow = $row['has_ist_window'] ?? false;
            $istCount     = ($row['scan_istirahat1'] ? 1 : 0) + ($row['scan_istirahat2'] ? 1 : 0);
            $isIstTunggal = $hasIstWindow && $row['scan_masuk'] && $istCount === 1;

            if (!$isScanTunggal && !$isMissingPulang && !$isIstTunggal) continue;

            if (!isset($problems[$pin])) {
                $problems[$pin] = [
                    'pin'          => $pin,
                    'nama'         => $row['nama'],
                    'shift_nama'   => $row['shift_nama'],
                    'scan_tunggal' => [],
                    'ist_tunggal'  => [],
                ];
            }
            if ($isScanTunggal) {
                $jamPulang = ($row['jam_pulang_efektif'] ?? '17:00') . ':00';
                $jamScan   = $row['scan_masuk'];
                $istDari   = isset($shift['ist_window_dari'])   ? $shift['ist_window_dari']   . ':00' : null;
                $istSampai = isset($shift['ist_window_sampai']) ? $shift['ist_window_sampai'] . ':00' : null;
                if ($istDari && $istSampai && $jamScan >= $istDari && $jamScan <= $istSampai) {
                    $jenis = 'ist_only';
                } elseif ($jamScan >= $jamPulang) {
                    $jenis = 'pulang_only';
                } else {
                    $jenis = 'masuk_only';
                }
                $problems[$pin]['scan_tunggal'][] = [
                    'tanggal' => $tanggal,
                    'jam'     => $jamScan,
                    'jenis'   => $jenis,
                ];
            }
            if ($isMissingPulang) {
                $problems[$pin]['scan_tunggal'][] = [
                    'tanggal' => $tanggal,
                    'jam'     => $row['scan_masuk'],
                    'jenis'   => 'missing_pulang',
                ];
            }
            if ($isIstTunggal) {
                $problems[$pin]['ist_tunggal'][] = [
                    'tanggal'    => $tanggal,
                    'ist_keluar' => $row['scan_istirahat1'],
                    'ist_masuk'  => $row['scan_istirahat2'],
                ];
            }
        }

        usort($problems, fn($a, $b) => strcmp($a['nama'] ?? '', $b['nama'] ?? ''));
        return response()->json(['success' => true, 'data' => array_values($problems), 'bulan' => $bulan]);
    }

    private function bulanValid(mixed $bulan): bool
    {
        return is_string($bulan)
            && preg_match('/^\d{4}-(0[1-9]|1[0-2])\z/', $bulan) === 1
            && (int) substr($bulan, 0, 4) > 0;
    }
}
