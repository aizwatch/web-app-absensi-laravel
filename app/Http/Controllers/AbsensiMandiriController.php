<?php

namespace App\Http\Controllers;

use App\Services\SettingsManager;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class AbsensiMandiriController extends Controller
{
    private static array $TIPE_LABEL = [
        'lembur'             => 'Lembur',
        'izin'               => 'Izin',
        'meeting'            => 'Meeting',
        'setengah_hari_pagi' => 'Setengah Hari Pagi',
        'setengah_hari_siang'=> 'Setengah Hari Siang',
        'customer_visit'     => 'Customer Visit',
        'lupa'               => 'Lupa',
        'sakit'              => 'Sakit (MC)',
        'ganti_shift'        => 'Ganti Shift',
    ];

    /** Kuota tipe 'lupa' (approved) per karyawan, lifetime. Sumber tunggal untuk enforcement + tampilan. */
    public const LUPA_QUOTA = 3;

    /** Karyawan boleh mengisi sampai sekian hari kerja setelah tanggal kejadian. */
    private const BATAS_HARI_KERJA = 2;

    /** POST /api/absensi-mandiri — karyawan submit request */
    public function store(Request $request)
    {
        $auth     = $request->attributes->get('auth_user');
        $pin      = $auth->pegawai_pin;

        if (! $pin) {
            return response()->json(['success' => false, 'message' => 'Akun tidak terhubung ke data karyawan'], 403);
        }

        // Verifikasi password user
        $password = $request->input('password', '');
        $pegawai  = DB::table('pegawai')->where('pegawai_pin', $pin)->first();

        if (! $pegawai) {
            return response()->json(['success' => false, 'message' => 'Data karyawan tidak ditemukan'], 404);
        }
        if (! $pegawai->password) {
            return response()->json(['success' => false, 'message' => 'Anda belum mengatur password. Ganti password dulu di ⚙️ Pengaturan Akun.'], 403);
        }
        if (! Hash::check($password, $pegawai->password)) {
            return response()->json(['success' => false, 'message' => 'Password salah, coba lagi.'], 401);
        }

        $tanggal  = $request->input('tanggal');
        $tipe     = $request->input('tipe');
        $catatan  = $request->input('catatan', '');
        $noJam    = in_array($tipe, ['setengah_hari_pagi', 'setengah_hari_siang', 'sakit', 'ganti_shift']);
        $isHalfDay = in_array($tipe, ['setengah_hari_pagi', 'setengah_hari_siang']); // keep for compat
        $jam      = $noJam ? null : $request->input('jam');

        if (! $tanggal || ! $tipe) {
            return response()->json(['success' => false, 'message' => 'Tanggal dan tipe wajib diisi'], 422);
        }
        if (! $noJam && ! $jam) {
            return response()->json(['success' => false, 'message' => 'Jam wajib diisi untuk tipe ini'], 422);
        }

        if (! array_key_exists($tipe, self::$TIPE_LABEL)) {
            return response()->json(['success' => false, 'message' => 'Tipe tidak valid'], 422);
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
            return response()->json(['success' => false, 'message' => 'Format tanggal tidak valid'], 422);
        }
        // Paling lambat 2 hari kerja setelah tanggal kejadian (tanggal ke depan boleh)
        $batas = $this->batasIsi($pin, $tanggal);
        if (now()->toDateString() > $batas) {
            return response()->json(['success' => false, 'message' => "Batas pengisian tanggal {$tanggal} sudah lewat (maks. " . self::BATAS_HARI_KERJA . " hari kerja, s/d {$batas}). Minta admin mengisikan."], 422);
        }

        // customer_visit/lupa: Scan 2 (di catatan sebagai ||jam2=HH:MM) tidak boleh sama dengan Scan 1
        if (in_array($tipe, ['customer_visit', 'lupa']) && $jam
            && preg_match('/\|\|jam2=(\d{2}:\d{2})/', $catatan ?? '', $m) && substr($jam, 0, 5) === $m[1]) {
            return response()->json(['success' => false, 'message' => 'Scan 2 tidak boleh sama dengan Scan 1'], 422);
        }

        // Tipe 'lupa' dibatasi max LUPA_QUOTA approved per karyawan (lifetime, tanpa reset)
        if ($tipe === 'lupa') {
            $lupaCount = DB::table('absensi_mandiri')
                ->where('pegawai_pin', $pin)
                ->where('tipe', 'lupa')
                ->where('status', 'approved')
                ->count();
            if ($lupaCount >= self::LUPA_QUOTA) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tipe "Lupa" sudah digunakan ' . $lupaCount . 'x. Batas maksimal ' . self::LUPA_QUOTA . 'x telah tercapai.',
                ], 422);
            }
        }

        // Lampiran wajib untuk semua tipe kecuali 'lupa'
        if ($tipe !== 'lupa' && ! $request->hasFile('attachment')) {
            return response()->json(['success' => false, 'message' => 'Lampiran (bukti) wajib diisi'], 422);
        }

        // Upload attachment
        $attachmentPath = null;
        if ($request->hasFile('attachment')) {
            $file = $request->file('attachment');
            if (! $file->isValid()) {
                return response()->json(['success' => false, 'message' => 'Upload file gagal, coba lagi'], 422);
            }
            if ($file->getSize() > 5 * 1024 * 1024) {
                return response()->json(['success' => false, 'message' => 'File maksimal 5MB'], 422);
            }
            $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif', 'pdf'];
            if (! in_array(strtolower($file->getClientOriginalExtension()), $allowed)) {
                return response()->json(['success' => false, 'message' => 'Format file tidak didukung (jpg/png/gif/webp/heic/pdf)'], 422);
            }
            $attachmentPath = $file->store('attachments', 'public');
        }

        $id = DB::table('absensi_mandiri')->insertGetId([
            'pegawai_pin' => $pin,
            'tanggal'     => $tanggal,
            'jam'         => $jam,
            'tipe'        => $tipe,
            'catatan'     => $catatan ?: null,
            'attachment'  => $attachmentPath,
            'status'      => 'pending',
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        return response()->json(['success' => true, 'message' => 'Permintaan dikirim, menunggu persetujuan admin', 'id' => $id]);
    }

    /** GET /api/absensi-mandiri/mine — request milik karyawan yg login */
    public function myRequests(Request $request)
    {
        $auth = $request->attributes->get('auth_user');
        $pin  = $auth->pegawai_pin;

        if (! $pin) {
            return response()->json(['success' => true, 'data' => []]);
        }

        // Tanggal paling awal yang masih boleh diisi; dipakai form, supaya aturannya cuma ada di server.
        $minTanggal = now()->toDateString();
        while ($this->batasIsi($pin, $kemarin = date('Y-m-d', strtotime("$minTanggal -1 day"))) >= now()->toDateString()) {
            $minTanggal = $kemarin;
        }

        $rows = DB::table('absensi_mandiri')
            ->where('pegawai_pin', $pin)
            ->orderBy('tanggal', 'desc')
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json(['success' => true, 'data' => $this->formatRows($rows), 'min_tanggal' => $minTanggal]);
    }

    /** GET /api/absensi-mandiri — semua request (admin) */
    public function adminList(Request $request)
    {
        $status = $request->input('status', 'pending');

        $query = DB::table('absensi_mandiri')
            ->join('pegawai', 'absensi_mandiri.pegawai_pin', '=', 'pegawai.pegawai_pin')
            ->select('absensi_mandiri.*', 'pegawai.pegawai_nama as nama')
            ->orderBy('absensi_mandiri.created_at', 'desc');

        if ($status !== 'all') {
            $query->where('absensi_mandiri.status', $status);
        }

        return response()->json(['success' => true, 'data' => $this->formatRows($query->get())]);
    }

    /** POST /api/absensi-mandiri/{id}/approve */
    public function approve(Request $request, int $id)
    {
        $auth   = $request->attributes->get('auth_user');
        $row    = DB::table('absensi_mandiri')->where('id', $id)->first();

        if (! $row) {
            return response()->json(['success' => false, 'message' => 'Request tidak ditemukan'], 404);
        }
        if ($row->status !== 'pending') {
            return response()->json(['success' => false, 'message' => 'Request sudah diproses'], 422);
        }

        // Ubah status + terapkan efek dalam satu transaksi: kalau efek gagal, status
        // tetap pending dan insert att_log yang sudah jalan ikut di-rollback.
        try {
            DB::transaction(function () use ($row, $id, $auth, $request) {
                // Update bersyarat status=pending → cegah double approve (klik ganda / 2 admin)
                $updated = DB::table('absensi_mandiri')
                    ->where('id', $id)->where('status', 'pending')
                    ->update([
                        'status'        => 'approved',
                        'reviewed_by'   => $auth->username,
                        'reviewed_at'   => now(),
                        'review_catatan'=> $request->input('catatan'),
                        'updated_at'    => now(),
                    ]);
                if (! $updated) {
                    throw new \RuntimeException('Request sudah diproses');
                }

                $this->applyEffect($row, $auth->username);
            });
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true, 'message' => 'Disetujui dan diterapkan']);
    }

    /** POST /api/absensi-mandiri/{id}/reject */
    public function reject(Request $request, int $id)
    {
        $auth = $request->attributes->get('auth_user');
        $row  = DB::table('absensi_mandiri')->where('id', $id)->first();

        if (! $row) {
            return response()->json(['success' => false, 'message' => 'Request tidak ditemukan'], 404);
        }
        if ($row->status !== 'pending') {
            return response()->json(['success' => false, 'message' => 'Request sudah diproses'], 422);
        }

        DB::table('absensi_mandiri')->where('id', $id)->update([
            'status'        => 'rejected',
            'reviewed_by'   => $auth->username,
            'reviewed_at'   => now(),
            'review_catatan'=> $request->input('catatan'),
            'updated_at'    => now(),
        ]);

        return response()->json(['success' => true, 'message' => 'Ditolak']);
    }

    /** POST /api/absensi-mandiri/{id}/revoke  [admin only] — undo effects, reset to pending */
    public function revoke(Request $request, int $id)
    {
        $auth = $request->attributes->get('auth_user');
        $row  = DB::table('absensi_mandiri')->where('id', $id)->first();

        if (! $row) {
            return response()->json(['success' => false, 'message' => 'Request tidak ditemukan'], 404);
        }
        if ($row->status !== 'approved') {
            return response()->json(['success' => false, 'message' => 'Hanya request yang sudah disetujui yang bisa dibatalkan'], 422);
        }

        $this->undoEffect($row);

        DB::table('absensi_mandiri')->where('id', $id)->update([
            'status'        => 'pending',
            'reviewed_by'   => null,
            'reviewed_at'   => null,
            'review_catatan'=> null,
            'updated_at'    => now(),
        ]);

        return response()->json(['success' => true, 'message' => 'Persetujuan dibatalkan, silakan setujui ulang dengan data yang benar']);
    }

    private function undoEffect(object $row): void
    {
        $pin     = $row->pegawai_pin;
        $tanggal = $row->tanggal;

        if (in_array($row->tipe, ['lembur', 'izin', 'meeting', 'customer_visit', 'lupa'])) {
            // Hapus scan MANUAL dari att_log berdasarkan jam
            if ($row->jam) {
                $jamPrefix = substr($row->jam, 0, 5); // HH:MM
                DB::table('att_log')
                    ->where('sn', 'MANUAL')->where('pin', $pin)
                    ->where('scan_date', 'like', $tanggal . ' ' . $jamPrefix . '%')
                    ->delete();
            }
            // Hapus jam2 jika ada (encoded di catatan)
            $rawCatatan = $row->catatan ?? '';
            if (preg_match('/\|\|jam2=(\d{2}:\d{2})/', $rawCatatan, $m)) {
                DB::table('att_log')
                    ->where('sn', 'MANUAL')->where('pin', $pin)
                    ->where('scan_date', 'like', $tanggal . ' ' . $m[1] . '%')
                    ->delete();
            }
            // Hapus scan_notes
            $notes = SettingsManager::get('scan_notes', []);
            $notes = array_values(array_filter($notes, fn($n) => !((string)$n['pin'] === (string)$pin && $n['tanggal'] === $tanggal)));
            SettingsManager::set('scan_notes', $notes);
            SettingsManager::save();

        } elseif ($row->tipe === 'sakit') {
            $notes = SettingsManager::get('scan_notes', []);
            $notes = array_values(array_filter($notes, fn($n) => !((string)$n['pin'] === (string)$pin && $n['tanggal'] === $tanggal)));
            SettingsManager::set('scan_notes', $notes);
            SettingsManager::save();

        } elseif ($row->tipe === 'ganti_shift') {
            $overrides = SettingsManager::get('daily_overrides', []);
            $overrides = array_values(array_filter($overrides, function ($o) use ($pin, $tanggal) {
                if (($o['tanggal'] ?? '') !== $tanggal) return true;
                if (($o['tipe'] ?? '') !== 'ganti_shift') return true;
                $berlaku = $o['berlaku_untuk'] ?? [];
                return ! (is_array($berlaku) && in_array((string)$pin, array_map('strval', $berlaku)));
            }));
            SettingsManager::set('daily_overrides', $overrides);
            SettingsManager::save();

        } elseif (in_array($row->tipe, ['setengah_hari_pagi', 'setengah_hari_siang'])) {
            // Hapus daily_overrides pulang_awal untuk pin+tanggal
            $overrides = SettingsManager::get('daily_overrides', []);
            $overrides = array_values(array_filter($overrides, function ($o) use ($pin, $tanggal) {
                if (($o['tanggal'] ?? '') !== $tanggal) return true;
                if (($o['tipe'] ?? '') !== 'pulang_awal') return true;
                $berlaku = $o['berlaku_untuk'] ?? [];
                return ! (is_array($berlaku) && in_array((string)$pin, array_map('strval', $berlaku)));
            }));
            SettingsManager::set('daily_overrides', $overrides);
            // Hapus scan_notes juga
            $notes = SettingsManager::get('scan_notes', []);
            $notes = array_values(array_filter($notes, fn($n) => !((string)$n['pin'] === (string)$pin && $n['tanggal'] === $tanggal)));
            SettingsManager::set('scan_notes', $notes);
            SettingsManager::save();
        }
    }

    /** GET /api/absensi-mandiri/{id}/attachment */
    public function attachment(Request $request, int $id)
    {
        $auth = $request->attributes->get('auth_user');

        $row = DB::table('absensi_mandiri')->where('id', $id)->first();
        if (! $row || ! $row->attachment) {
            abort(404);
        }
        if ($auth->role !== 'admin' && (string) $row->pegawai_pin !== (string) $auth->pegawai_pin) {
            return response()->json(['success' => false, 'message' => 'Tidak punya akses'], 403);
        }
        if (! Storage::disk('public')->exists($row->attachment)) {
            abort(404);
        }
        return Storage::disk('public')->response($row->attachment);
    }

    // ── helpers ──

    /** Tanggal terakhir pengisian: hari kerja ke-2 setelah kejadian, menurut shift karyawan dan Hari Libur. */
    private function batasIsi(string $pin, string $tanggal): string
    {
        $shifts    = SettingsManager::get('shifts', []);
        $shiftId   = SettingsManager::get('employee_shifts', [])[$pin] ?? 'normal';
        $shift     = collect($shifts)->firstWhere('id', $shiftId) ?? $shifts[0] ?? null;
        $hariKerja = ($shift['hari_kerja'] ?? null) ?: [1, 2, 3, 4, 5, 6];
        $libur     = array_column(SettingsManager::get('holidays', []), 'tanggal', 'tanggal');

        $hari = Carbon::parse($tanggal);
        // ponytail: dibatasi 60 langkah agar shift/libur yang salah isi tidak membuat loop tak berujung
        for ($sisa = self::BATAS_HARI_KERJA, $i = 0; $sisa > 0 && $i < 60; $i++) {
            $hari->addDay();
            if (in_array($hari->dayOfWeek, $hariKerja) && ! isset($libur[$hari->toDateString()])) {
                $sisa--;
            }
        }

        return $hari->toDateString();
    }


    private function applyEffect(object $row, string $approvedBy): void
    {
        $pin     = $row->pegawai_pin;
        $tanggal = $row->tanggal;
        $label   = self::$TIPE_LABEL[$row->tipe] ?? $row->tipe;
        $catatan = trim(($label . ($row->catatan ? (' — ' . $row->catatan) : '')));

        if (in_array($row->tipe, ['lembur', 'izin', 'meeting', 'customer_visit', 'lupa'])) {
            // customer_visit/lupa: parse jam2 dari catatan (format: user_note||jam2=HH:MM)
            $rawCatatan = $row->catatan ?? '';
            $jam2 = null;
            if (in_array($row->tipe, ['customer_visit', 'lupa']) && preg_match('/\|\|jam2=(\d{2}:\d{2})/', $rawCatatan, $m)) {
                $jam2 = $m[1];
                $rawCatatan = preg_replace('/\|\|jam2=\d{2}:\d{2}/', '', $rawCatatan);
            }
            $catatan = trim($label . ($rawCatatan ? ' — ' . $rawCatatan : ''));

            // Scan 2 sama dengan Scan 1 → cukup satu scan (kalau tidak, insert kedua kena duplicate PK)
            if ($jam2 && $row->jam && substr($row->jam, 0, 5) === $jam2) {
                $jam2 = null;
            }

            // Cek dulu apakah jam absensi ini sudah terisi (PK att_log = sn+scan_date+pin)
            if ($row->jam) {
                $scanDate = $tanggal . ' ' . $row->jam;
                if (DB::table('att_log')->where('pin', $pin)->where('scan_date', $scanDate)->exists()) {
                    throw new \RuntimeException("Absensi jam {$row->jam} tanggal {$tanggal} sudah terisi, tidak bisa disetujui.");
                }
            }
            if ($jam2) {
                $scanDate2 = $tanggal . ' ' . $jam2;
                if (DB::table('att_log')->where('pin', $pin)->where('scan_date', $scanDate2)->exists()) {
                    throw new \RuntimeException("Absensi jam {$jam2} tanggal {$tanggal} sudah terisi, tidak bisa disetujui.");
                }
            }

            // Inject scan(s) ke att_log
            if ($row->jam) {
                DB::table('att_log')->insert([
                    'sn'        => 'MANUAL',
                    'scan_date' => $tanggal . ' ' . $row->jam,
                    'pin'       => $pin,
                    'verifymode'=> 1,
                    'inoutmode' => 2,
                    'reserved'  => 0,
                    'work_code' => 0,
                    'att_id'    => '0',
                ]);
            }
            if ($jam2) {
                DB::table('att_log')->insert([
                    'sn'        => 'MANUAL',
                    'scan_date' => $tanggal . ' ' . $jam2,
                    'pin'       => $pin,
                    'verifymode'=> 1,
                    'inoutmode' => 2,
                    'reserved'  => 0,
                    'work_code' => 0,
                    'att_id'    => '0',
                ]);
            }
            // Tambah ke scan_notes
            $notes = SettingsManager::get('scan_notes', []);
            $notes = array_values(array_filter($notes,
                fn($n) => !((string)$n['pin'] === (string)$pin && $n['tanggal'] === $tanggal)
            ));
            $notes[] = ['pin' => $pin, 'tanggal' => $tanggal, 'catatan' => $catatan];
            SettingsManager::set('scan_notes', $notes);
            SettingsManager::save();

        } elseif ($row->tipe === 'sakit') {
            // Hanya scan_notes, tidak inject att_log
            $notes = SettingsManager::get('scan_notes', []);
            $notes = array_values(array_filter($notes,
                fn($n) => !((string)$n['pin'] === (string)$pin && $n['tanggal'] === $tanggal)
            ));
            $notes[] = ['pin' => $pin, 'tanggal' => $tanggal, 'catatan' => $catatan];
            SettingsManager::set('scan_notes', $notes);
            SettingsManager::save();

        } elseif ($row->tipe === 'ganti_shift') {
            $parts   = explode('||', $row->catatan ?? '', 2);
            $shiftId = trim($parts[0]);

            // Static presets — embed shift_data directly (tidak bergantung settings shifts)
            $presets = [
                'setengah_pagi_preset' => [
                    'id'                  => 'setengah_pagi_preset',
                    'nama'                => 'Setengah Hari (masuk pagi)',
                    'jam_masuk'           => '08:00',
                    'batas_terlambat'     => '08:06',
                    'batas_setengah_hari' => '',
                    'jam_pulang'          => '11:00',
                    'hari_kerja'          => [1,2,3,4,5,6],
                ],
                'setengah_siang_preset' => [
                    'id'                  => 'setengah_siang_preset',
                    'nama'                => 'Setengah Hari (masuk siang)',
                    'jam_masuk'           => '10:50',
                    'batas_terlambat'     => '',
                    'batas_setengah_hari' => '',
                    'jam_pulang'          => '17:00',
                    'hari_kerja'          => [1,2,3,4,5,6],
                ],
            ];

            $shiftData = $presets[$shiftId] ?? null;
            if (!$shiftData) {
                // fallback: cari di settings
                $shifts    = SettingsManager::get('shifts', []);
                $shiftData = collect($shifts)->firstWhere('id', $shiftId);
            }

            $overrides = SettingsManager::get('daily_overrides', []);
            $entry = [
                'id'           => uniqid('am_'),
                'tanggal'      => $tanggal,
                'nama'         => 'Ganti Shift' . ($shiftData ? ' — ' . $shiftData['nama'] : ''),
                'tipe'         => 'ganti_shift',
                'shift_id'     => $shiftId,
                'jam_pulang'   => $shiftData['jam_pulang'] ?? '17:00',
                'berlaku_untuk'=> [$pin],
                'created_by'   => $approvedBy,
                'created_at'   => now()->toISOString(),
            ];
            if ($shiftData) $entry['shift_data'] = $shiftData;
            $overrides[] = $entry;
            SettingsManager::set('daily_overrides', $overrides);
            SettingsManager::save();

        } elseif ($row->tipe === 'setengah_hari_pagi') {
            // Override pulang 12:00
            $overrides   = SettingsManager::get('daily_overrides', []);
            $overrides[] = [
                'id'           => uniqid('am_'),
                'tanggal'      => $tanggal,
                'nama'         => 'Setengah Hari Pagi' . ($row->catatan ? ' — ' . $row->catatan : ''),
                'tipe'         => 'pulang_awal',
                'jam_pulang'   => '12:00',
                'berlaku_untuk'=> [$pin],
            ];
            SettingsManager::set('daily_overrides', $overrides);
            SettingsManager::save();

        } elseif ($row->tipe === 'setengah_hari_siang') {
            // Override pulang normal, catatan siang
            $overrides   = SettingsManager::get('daily_overrides', []);
            $overrides[] = [
                'id'           => uniqid('am_'),
                'tanggal'      => $tanggal,
                'nama'         => 'Setengah Hari Siang' . ($row->catatan ? ' — ' . $row->catatan : ''),
                'tipe'         => 'pulang_awal',
                'jam_pulang'   => '17:00',
                'berlaku_untuk'=> [$pin],
            ];
            SettingsManager::set('daily_overrides', $overrides);
            // Tambah scan_note juga
            $notes = SettingsManager::get('scan_notes', []);
            $notes = array_values(array_filter($notes,
                fn($n) => !((string)$n['pin'] === (string)$pin && $n['tanggal'] === $tanggal)
            ));
            $notes[] = ['pin' => $pin, 'tanggal' => $tanggal, 'catatan' => 'Setengah Hari Siang'];
            SettingsManager::set('scan_notes', $notes);
            SettingsManager::save();
        }
    }

    private function formatRows($rows): array
    {
        return collect($rows)->map(function ($r) {
            $arr = (array) $r;
            $arr['tipe_label']    = self::$TIPE_LABEL[$r->tipe] ?? $r->tipe;
            $arr['attachment_url'] = $r->attachment
                ? '/api/absensi-mandiri/' . $r->id . '/attachment'
                : null;
            $arr['attachment_ext'] = $r->attachment
                ? strtolower(pathinfo($r->attachment, PATHINFO_EXTENSION))
                : null;
            return $arr;
        })->values()->all();
    }
}
