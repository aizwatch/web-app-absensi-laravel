<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\SettingsManager;
use Illuminate\Http\Exceptions\HttpResponseException;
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

        [$tanggal, $tipe, $jam, $catatan] = $this->bacaIsian($request);

        // Paling lambat 2 hari kerja setelah tanggal kejadian (tanggal ke depan boleh)
        $batas = $this->batasIsi($pin, $tanggal);
        if (now()->toDateString() > $batas) {
            $this->tolak("Batas pengisian tanggal {$tanggal} sudah lewat (maks. " . self::BATAS_HARI_KERJA . " hari kerja, s/d {$batas}). Minta admin mengisikan.");
        }

        $this->cekKuotaLupa($pin, $tipe);

        // Lampiran wajib untuk semua tipe kecuali 'lupa'
        if ($tipe !== 'lupa' && ! $request->hasFile('attachment')) {
            $this->tolak('Lampiran (bukti) wajib diisi');
        }

        $attachmentPath = $this->simpanLampiran($request);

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

    /** POST /api/absensi-mandiri/admin — admin mengisi atas nama karyawan, langsung disetujui */
    public function adminStore(Request $request)
    {
        $auth = $request->attributes->get('auth_user');
        $this->cekPasswordAdmin($auth, (string) $request->input('password', ''));

        $pin = (string) $request->input('pegawai_pin', '');
        if ($pin === '' || ! DB::table('pegawai')->where('pegawai_pin', $pin)->exists()) {
            $this->tolak('Karyawan tidak ditemukan', 404);
        }

        [$tanggal, $tipe, $jam, $catatan] = $this->bacaIsian($request);
        $this->cekBatasAdmin($tanggal);

        // Alasan wajib: buang bagian teknis (id shift, ||jam2=) lalu pastikan masih ada teks
        $alasan = $tipe === 'ganti_shift'
            ? (explode('||', $catatan, 2)[1] ?? '')
            : preg_replace('/\|\|jam2=\d{2}:\d{2}/', '', $catatan);
        if (trim($alasan) === '') {
            $this->tolak('Catatan (alasan) wajib diisi');
        }

        $attachmentPath = $this->simpanLampiran($request);

        try {
            DB::transaction(function () use ($auth, $pin, $tanggal, $tipe, $jam, $catatan, $attachmentPath) {
                $this->kunciPegawai($pin);
                $this->cekKuotaLupa($pin, $tipe);
                SettingsManager::load();

                $id = DB::table('absensi_mandiri')->insertGetId([
                    'pegawai_pin' => $pin,
                    'tanggal'     => $tanggal,
                    'jam'         => $jam,
                    'tipe'        => $tipe,
                    'catatan'     => $catatan,
                    'attachment'  => $attachmentPath,
                    'status'      => 'approved',
                    'diisi_oleh'  => $auth->username,
                    'reviewed_by' => $auth->username,
                    'reviewed_at' => now(),
                    'created_at'  => now(),
                    'updated_at'  => now(),
                ]);
                $this->applyEffect(DB::table('absensi_mandiri')->where('id', $id)->first(), $auth->username);
            });
        } catch (\Throwable $e) {
            if ($attachmentPath) {
                Storage::disk('public')->delete($attachmentPath);
            }
            // Hanya pesan dari applyEffect yang diteruskan; error database (turunan RuntimeException) tidak.
            if ($e::class === \RuntimeException::class) {
                $this->tolak($e->getMessage());
            }
            throw $e;
        }

        return response()->json(['success' => true, 'message' => 'Tersimpan dan langsung disetujui']);
    }

    /** POST /api/absensi-mandiri/{id}/edit — admin mengoreksi pengajuan; karyawannya tidak bisa diganti */
    public function update(Request $request, int $id)
    {
        $auth = $request->attributes->get('auth_user');
        $row  = DB::table('absensi_mandiri')->where('id', $id)->first();

        if (! $row) {
            $this->tolak('Request tidak ditemukan', 404);
        }
        if (! in_array($row->status, ['pending', 'approved'])) {
            $this->tolak('Pengajuan yang ditolak tidak bisa diedit, isi yang baru');
        }

        [$tanggal, $tipe, $jam, $catatan] = $this->bacaIsian($request);
        $this->cekBatasAdmin($tanggal);

        $perubahan = [];
        foreach ([
            'tanggal' => [$row->tanggal, $tanggal],
            'tipe'    => [self::$TIPE_LABEL[$row->tipe] ?? $row->tipe, self::$TIPE_LABEL[$tipe]],
            'jam'     => [substr((string) $row->jam, 0, 5) ?: '-', substr((string) $jam, 0, 5) ?: '-'],
            'catatan' => [(string) $row->catatan, $catatan],
        ] as $kolom => [$lama, $baru]) {
            if ($lama !== $baru) {
                $perubahan[] = "{$kolom} {$lama} → {$baru}";
            }
        }
        if (! $perubahan && ! $request->hasFile('attachment')) {
            $this->tolak('Tidak ada perubahan');
        }

        // Lampiran lama sengaja tidak dihapus: bukti asli tetap bisa ditelusuri dari riwayat.
        $lampiranBaru = $this->simpanLampiran($request);
        if ($lampiranBaru) {
            $perubahan[] = 'lampiran diganti (lama: ' . ($row->attachment ?: '-') . ')';
        }

        $baris = now()->format('Y-m-d H:i') . " {$auth->name}: " . implode('; ', $perubahan);
        $data  = [
            'tanggal'      => $tanggal,
            'jam'          => $jam,
            'tipe'         => $tipe,
            'catatan'      => $catatan ?: null,
            'attachment'   => $lampiranBaru ?: $row->attachment,
            'riwayat_edit' => trim($row->riwayat_edit . "\n" . $baris),
            'updated_at'   => now(),
        ];

        // settings.json ada di luar transaksi database, jadi dipulihkan sendiri bila efek baru gagal.
        $pengaturan = null;

        try {
            DB::transaction(function () use ($row, $id, $data, $auth, $tipe, &$pengaturan) {
                $this->kunciPegawai($row->pegawai_pin);
                $seg = DB::table('absensi_mandiri')->where('id', $id)->lockForUpdate()->first();
                if (! $seg || ! in_array($seg->status, ['pending', 'approved'], true)) {
                    throw new \RuntimeException('Request sudah diproses, muat ulang daftar');
                }
                $this->cekKuotaLupa($seg->pegawai_pin, $tipe, $id);
                SettingsManager::load();
                $pengaturan = [
                    'scan_notes'      => SettingsManager::get('scan_notes', []),
                    'daily_overrides' => SettingsManager::get('daily_overrides', []),
                ];

                $disetujui = $seg->status === 'approved';
                if ($disetujui) {
                    $this->undoEffect($seg);
                }
                $updated = DB::table('absensi_mandiri')->where('id', $id)->where('status', $seg->status)->update($data);
                if (! $updated) {
                    throw new \RuntimeException('Request sudah diproses, muat ulang daftar');
                }
                if ($disetujui) {
                    $this->applyEffect(DB::table('absensi_mandiri')->where('id', $id)->first(), $auth->username);
                }
            });
        } catch (\Throwable $e) {
            if ($lampiranBaru) {
                Storage::disk('public')->delete($lampiranBaru);
            }
            if ($e instanceof \Illuminate\Http\Exceptions\HttpResponseException) {
                throw $e;
            }
            if ($pengaturan !== null) {
                foreach ($pengaturan as $key => $nilai) {
                    SettingsManager::set($key, $nilai);
                }
                SettingsManager::save();
            }
            if ($e::class === \RuntimeException::class) {
                $this->tolak($e->getMessage());
            }
            throw $e;
        }

        return response()->json(['success' => true, 'message' => 'Perubahan tersimpan']);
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
            DB::transaction(function () use ($id, $auth, $request) {
                $awal = DB::table('absensi_mandiri')->where('id', $id)->first();
                if (! $awal) {
                    throw new \RuntimeException('Request tidak ditemukan');
                }
                $this->kunciPegawai($awal->pegawai_pin);
                $seg = DB::table('absensi_mandiri')->where('id', $id)->lockForUpdate()->first();
                if (! $seg || $seg->status !== 'pending') {
                    throw new \RuntimeException('Request sudah diproses');
                }
                $this->cekKuotaLupa($seg->pegawai_pin, $seg->tipe);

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

                SettingsManager::load();
                $this->applyEffect($seg, $auth->username);
            });
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Illuminate\Database\QueryException $e) {
            if (in_array((int) ($e->errorInfo[1] ?? 0), [1205, 1213], true)) {
                return response()->json(['success' => false, 'message' => 'Sedang diproses, coba lagi'], 409);
            }
            throw $e;
        } catch (\RuntimeException $e) {
            if ($e::class !== \RuntimeException::class) {
                throw $e;
            }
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

        $affected = DB::table('absensi_mandiri')
            ->where('id', $id)
            ->where('status', 'pending')
            ->update([
                'status'        => 'rejected',
                'reviewed_by'   => $auth->username,
                'reviewed_at'   => now(),
                'review_catatan'=> $request->input('catatan'),
                'updated_at'    => now(),
            ]);

        if (! $affected) {
            return response()->json(['success' => false, 'message' => 'Request sudah diproses'], 422);
        }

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

        try {
            DB::transaction(function () use ($id, $row) {
                $this->kunciPegawai($row->pegawai_pin);
                $seg = DB::table('absensi_mandiri')->where('id', $id)->lockForUpdate()->first();
                if (! $seg || $seg->status !== 'approved') {
                    throw new \RuntimeException('Hanya request yang sudah disetujui yang bisa dibatalkan');
                }

                SettingsManager::load();
                $this->undoEffect($seg);
                $updated = DB::table('absensi_mandiri')->where('id', $id)->where('status', 'approved')->update([
                    'status'        => 'pending',
                    'reviewed_by'   => null,
                    'reviewed_at'   => null,
                    'review_catatan'=> null,
                    'updated_at'    => now(),
                ]);
                if (! $updated) {
                    throw new \RuntimeException('Request sudah diproses, muat ulang daftar');
                }
            });
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            throw $e;
        } catch (\Illuminate\Database\QueryException $e) {
            if (in_array((int) ($e->errorInfo[1] ?? 0), [1205, 1213], true)) {
                return response()->json(['success' => false, 'message' => 'Sedang diproses, coba lagi'], 409);
            }
            throw $e;
        } catch (\RuntimeException $e) {
            if ($e::class !== \RuntimeException::class) {
                throw $e;
            }
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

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
            $this->hapusOverrideMandiri($pin, $tanggal, 'ganti_shift');
            SettingsManager::save();

        } elseif (in_array($row->tipe, ['setengah_hari_pagi', 'setengah_hari_siang'])) {
            $this->hapusOverrideMandiri($pin, $tanggal, 'pulang_awal');
            // Hapus scan_notes juga
            $notes = SettingsManager::get('scan_notes', []);
            $notes = array_values(array_filter($notes, fn($n) => !((string)$n['pin'] === (string)$pin && $n['tanggal'] === $tanggal)));
            SettingsManager::set('scan_notes', $notes);
            SettingsManager::save();
        }
    }

    /** Hanya override buatan absensi mandiri (id am_*); override buatan admin bisa mencakup banyak orang. */
    private function hapusOverrideMandiri(string $pin, string $tanggal, string $tipe): void
    {
        $overrides = array_filter(SettingsManager::get('daily_overrides', []), fn ($o) => ! (
            str_starts_with((string) ($o['id'] ?? ''), 'am_')
            && ($o['tanggal'] ?? '') === $tanggal
            && ($o['tipe'] ?? '') === $tipe
            && in_array($pin, array_map('strval', array_filter((array) ($o['berlaku_untuk'] ?? []), 'is_scalar')), true)
        ));
        SettingsManager::set('daily_overrides', array_values($overrides));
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

    /** Batas mundur untuk admin, dalam hari kalender. */
    private const BATAS_ADMIN_HARI = 31;

    private function tolak(string $pesan, int $status = 422): never
    {
        throw new HttpResponseException(response()->json(['success' => false, 'message' => $pesan], $status));
    }

    /** @return array{0: string, 1: string, 2: ?string, 3: string} tanggal, tipe, jam (HH:MM:00), catatan */
    private function bacaIsian(Request $request): array
    {
        $tanggal = (string) $request->input('tanggal', '');
        $tipe    = (string) $request->input('tipe', '');
        $catatan = (string) $request->input('catatan', '');
        $noJam   = in_array($tipe, ['setengah_hari_pagi', 'setengah_hari_siang', 'sakit', 'ganti_shift']);
        $jam     = $noJam ? null : (string) $request->input('jam', '');

        if (! $tanggal || ! $tipe) {
            $this->tolak('Tanggal dan tipe wajib diisi');
        }
        if (! $noJam && ! $jam) {
            $this->tolak('Jam wajib diisi untuk tipe ini');
        }
        if (! array_key_exists($tipe, self::$TIPE_LABEL)) {
            $this->tolak('Tipe tidak valid');
        }
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $tanggal, $d) || ! checkdate((int) $d[2], (int) $d[3], (int) $d[1])) {
            $this->tolak('Format tanggal tidak valid');
        }
        if ($jam !== null) {
            if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', $jam)) {
                $this->tolak('Format jam tidak valid');
            }
            $jam = substr($jam, 0, 5) . ':00';
        }

        // customer_visit/lupa: Scan 2 (di catatan sebagai ||jam2=HH:MM) tidak boleh sama dengan Scan 1
        if (in_array($tipe, ['customer_visit', 'lupa']) && $jam
            && preg_match('/\|\|jam2=(\d{2}:\d{2})/', $catatan, $m) && substr($jam, 0, 5) === $m[1]) {
            $this->tolak('Scan 2 tidak boleh sama dengan Scan 1');
        }

        if ($tipe === 'ganti_shift') {
            $shiftId = trim(explode('||', $catatan, 2)[0]);
            if ($this->gantiShiftData($shiftId) === null) {
                $this->tolak('Shift pengganti tidak valid');
            }
        }

        return [$tanggal, $tipe, $jam, $catatan];
    }

    /** Lock baris pegawai agar approval dan kuota per karyawan diproses berurutan. */
    private function kunciPegawai(string $pin): void
    {
        DB::table('pegawai')->where('pegawai_pin', $pin)->lockForUpdate()->first(['pegawai_pin']);
    }

    private function gantiShiftData(string $shiftId): ?array
    {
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
        if (! $shiftData) {
            $shifts    = SettingsManager::get('shifts', []);
            $shiftData = collect($shifts)->firstWhere('id', $shiftId);
        }

        return $shiftData ?: null;
    }

    /** Tipe 'lupa' dibatasi LUPA_QUOTA approved per karyawan (lifetime, tanpa reset) */
    private function cekKuotaLupa(string $pin, string $tipe, ?int $kecualiId = null): void
    {
        if ($tipe !== 'lupa') {
            return;
        }
        $terpakai = DB::table('absensi_mandiri')
            ->where('pegawai_pin', $pin)
            ->where('tipe', 'lupa')
            ->where('status', 'approved')
            ->when($kecualiId, fn ($q) => $q->where('id', '!=', $kecualiId))
            ->count();
        if ($terpakai >= self::LUPA_QUOTA) {
            $this->tolak('Tipe "Lupa" sudah digunakan ' . $terpakai . 'x. Batas maksimal ' . self::LUPA_QUOTA . 'x telah tercapai.');
        }
    }

    private function cekBatasAdmin(string $tanggal): void
    {
        $min = now()->subDays(self::BATAS_ADMIN_HARI)->toDateString();
        if ($tanggal < $min) {
            $this->tolak('Admin hanya bisa mengisi maksimal ' . self::BATAS_ADMIN_HARI . " hari ke belakang (s/d {$min})");
        }
    }

    /** Admin bisa berasal dari tabel pegawai atau users. */
    private function cekPasswordAdmin(object $auth, string $password): void
    {
        $hash = $auth->_source === 'pegawai'
            ? DB::table('pegawai')->where('pegawai_pin', $auth->pegawai_pin)->value('password')
            : User::where('username', $auth->username)->value('password');

        if (! $hash || ! Hash::check($password, $hash)) {
            $this->tolak('Password salah, coba lagi.', 401);
        }
    }

    private function simpanLampiran(Request $request): ?string
    {
        if (! $request->hasFile('attachment')) {
            return null;
        }
        $file = $request->file('attachment');
        if (! $file->isValid()) {
            $this->tolak('Upload file gagal, coba lagi');
        }
        if ($file->getSize() > 5 * 1024 * 1024) {
            $this->tolak('File maksimal 5MB');
        }
        $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif', 'pdf'];
        if (! in_array(strtolower($file->getClientOriginalExtension()), $allowed)) {
            $this->tolak('Format file tidak didukung (jpg/png/gif/webp/heic/pdf)');
        }

        return $file->store('attachments', 'public');
    }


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
            $parts     = explode('||', $row->catatan ?? '', 2);
            $shiftId   = trim($parts[0]);
            $shiftData = $this->gantiShiftData($shiftId);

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
