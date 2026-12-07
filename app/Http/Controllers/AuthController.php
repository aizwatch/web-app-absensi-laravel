<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    /**
     * GET /api/auth/users
     * Daftar pengguna untuk dropdown login (kode = pengenal aman, tanpa PIN):
     * - Semua pegawai aktif (username = pegawai_pin)
     * - Standalone admin dari tabel users (misal 'admin')
     */
    public function listUsers()
    {
        $pegawai = DB::table('pegawai')
            ->where('pegawai_status', 1)
            ->orderBy('pegawai_nama')
            ->get(['pegawai_pin as username', 'pegawai_nama as name']);

        $admins = User::where('role', 'admin')
            ->orderBy('name')
            ->get(['username', 'name']);

        $data = $pegawai->map(fn($p) => ['kode' => $this->kodeUsername((string) $p->username), 'name' => $p->name])
            ->merge($admins->map(fn($u) => ['kode' => $this->kodeUsername((string) $u->username), 'name' => $u->name]))
            ->unique('kode')
            ->values();

        return response()->json(['success' => true, 'data' => $data]);
    }

    /** POST /api/auth/login */
    public function login(Request $request)
    {
        $username = trim($request->input('username', ''));

        if (preg_match('/^[a-f0-9]{16}$/', $username)) {
            $real = DB::table('pegawai')->where('pegawai_status', 1)->pluck('pegawai_pin')
                ->merge(User::pluck('username'))
                ->first(fn($u) => $this->kodeUsername((string) $u) === $username);
            if ($real !== null) $username = (string) $real;
        }

        $password = $request->input('password', '');

        if (! $username) {
            return response()->json(['success' => false, 'message' => 'Username wajib diisi'], 422);
        }

        // ── Coba pegawai dulu ──
        $pegawai = DB::table('pegawai')
            ->where('pegawai_pin', $username)
            ->where('pegawai_status', 1)
            ->first();

        if ($pegawai) {
            if (! $pegawai->password) {
                return response()->json(['success' => false, 'message' => 'Akun belum diaktifkan. Minta admin untuk mereset password Anda.'], 403);
            }
            if (! Hash::check($password, $pegawai->password)) {
                return response()->json(['success' => false, 'message' => 'Password salah'], 401);
            }

            $token = Str::random(60);
            DB::table('pegawai')->where('pegawai_pin', $username)->update([
                'auth_token'            => $token,
                'auth_token_expires_at' => now()->addDays(30),
            ]);

            return response()->json([
                'success' => true,
                'data'    => [
                    'token' => $token,
                    'user'  => $this->pegawaiPayload($pegawai, $token),
                ],
            ]);
        }

        // ── Fallback: users table (standalone admin) ──
        $user = User::where('username', $username)->first();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Username tidak ditemukan'], 401);
        }

        if (! $user->password || ! Hash::check($password, $user->password)) {
            return response()->json(['success' => false, 'message' => 'Password salah'], 401);
        }

        $token = Str::random(60);
        $user->auth_token = $token;
        $user->auth_token_expires_at = now()->addDays(30);
        $user->save();

        return response()->json([
            'success' => true,
            'data'    => [
                'token' => $token,
                'user'  => $this->userPayload($user),
            ],
        ]);
    }

    /** POST /api/auth/logout */
    public function logout(Request $request)
    {
        $auth = $request->attributes->get('auth_user');
        if (! $auth) return response()->json(['success' => true]);

        if ($auth->_source === 'pegawai') {
            DB::table('pegawai')->where('pegawai_pin', $auth->username)->update([
                'auth_token'            => null,
                'auth_token_expires_at' => null,
            ]);
        } else {
            User::where('username', $auth->username)->update([
                'auth_token'            => null,
                'auth_token_expires_at' => null,
            ]);
        }

        return response()->json(['success' => true]);
    }

    /** GET /api/auth/me */
    public function me(Request $request)
    {
        $auth = $request->attributes->get('auth_user');
        return response()->json(['success' => true, 'data' => $this->publicPayload($auth)]);
    }

    /** POST /api/auth/change-password */
    public function changePassword(Request $request)
    {
        $auth    = $request->attributes->get('auth_user');
        $pw      = $request->input('password', '');
        $confirm = $request->input('password_confirmation', '');

        if (strlen($pw) < 6) {
            return response()->json(['success' => false, 'message' => 'Password minimal 6 karakter'], 422);
        }
        if ($pw !== $confirm) {
            return response()->json(['success' => false, 'message' => 'Konfirmasi password tidak cocok'], 422);
        }

        $hashed = Hash::make($pw);
        $token  = Str::random(60);

        // Sesi lama dicabut, sesi baru langsung diberikan agar frontend tidak perlu login ulang.
        if ($auth->_source === 'pegawai') {
            DB::table('pegawai')->where('pegawai_pin', $auth->username)->update([
                'password'              => $hashed,
                'must_change_password'  => false,
                'auth_token'            => $token,
                'auth_token_expires_at' => now()->addDays(30),
            ]);
        } else {
            User::where('username', $auth->username)->update([
                'password'              => $hashed,
                'must_change_password'  => false,
                'auth_token'            => $token,
                'auth_token_expires_at' => now()->addDays(30),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Password berhasil diubah',
            'data'    => [
                'token'                => $token,
                'must_change_password' => false,
            ],
        ]);
    }

    /** POST /api/auth/admin-reset-password  [admin only] */
    public function adminResetPassword(Request $request)
    {
        $pin = trim($request->input('pin', ''));

        if (! $pin) {
            return response()->json(['success' => false, 'message' => 'PIN wajib diisi'], 422);
        }

        $tempPassword = Str::random(6);

        $affected = DB::table('pegawai')->where('pegawai_pin', $pin)->update([
            'password'             => Hash::make($tempPassword),
            'must_change_password'  => true,
            'auth_token'            => null,
            'auth_token_expires_at' => null,
        ]);

        if (! $affected) {
            return response()->json(['success' => false, 'message' => 'Karyawan tidak ditemukan'], 404);
        }

        return response()->json([
            'success'       => true,
            'message'       => 'Password berhasil direset.',
            'temp_password' => $tempPassword,
        ]);
    }

    // ── helpers ──

    private function kodeUsername(string $username): string
    {
        return substr(hash_hmac('sha256', $username, (string) config('app.key')), 0, 16);
    }

    private function pegawaiPayload(object $pegawai, string $token): array
    {
        return [
            '_source'              => 'pegawai',
            'name'                 => $pegawai->pegawai_nama,
            'username'             => $pegawai->pegawai_pin,
            'nip'                  => $pegawai->pegawai_nip ?? '',
            'role'                 => $pegawai->role ?? 'user',
            'pegawai_pin'          => $pegawai->pegawai_pin,
            'must_change_password' => (bool) $pegawai->must_change_password,
        ];
    }

    private function userPayload(User $user): array
    {
        return [
            '_source'              => 'users',
            'name'                 => $user->name,
            'username'             => $user->username,
            'role'                 => $user->role,
            'pegawai_pin'          => $user->pegawai_pin,
            'must_change_password' => $user->must_change_password,
        ];
    }

    private function publicPayload(object $auth): array
    {
        return [
            'name'                 => $auth->name,
            'username'             => $auth->username,
            'nip'                  => $auth->nip ?? '',
            'role'                 => $auth->role,
            'pegawai_pin'          => $auth->pegawai_pin,
            'must_change_password' => $auth->must_change_password,
        ];
    }
}
