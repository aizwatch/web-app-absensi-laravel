<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AuthMiddleware
{
    public function handle(Request $request, Closure $next, string $role = null): mixed
    {
        $token = $request->bearerToken();

        if (! $token) {
            return response()->json(['success' => false, 'message' => 'Tidak terautentikasi'], 401);
        }

        // ── Cek pegawai dulu ──
        $pegawai = DB::table('pegawai')->where('auth_token', $token)->first();

        if ($pegawai) {
            // ?? null: kode bisa naik sebelum migrate dijalankan; jangan 500 di semua request.
            if ($this->kedaluwarsa($pegawai->auth_token_expires_at ?? null)) {
                return response()->json(['success' => false, 'message' => 'Sesi berakhir. Silakan login kembali.'], 401);
            }
            $this->perpanjang('pegawai', $pegawai->auth_token_expires_at ?? null, fn ($q) => $q->where('auth_token', $token));

            $auth = (object) [
                '_source'              => 'pegawai',
                'name'                 => $pegawai->pegawai_nama,
                'username'             => $pegawai->pegawai_pin,
                'nip'                  => $pegawai->pegawai_nip ?? '',
                'role'                 => $pegawai->role ?? 'user',
                'pegawai_pin'          => $pegawai->pegawai_pin,
                'must_change_password' => (bool) $pegawai->must_change_password,
            ];
            if ($role === 'admin' && $auth->role !== 'admin') {
                return response()->json(['success' => false, 'message' => 'Akses ditolak — hanya admin'], 403);
            }
            if ($auth->must_change_password && ! $request->is('api/auth/me', 'api/auth/change-password', 'api/auth/logout')) {
                return response()->json(['success' => false, 'message' => 'Wajib mengganti password terlebih dahulu'], 403);
            }
            $request->attributes->set('auth_user', $auth);
            return $next($request);
        }

        // ── Fallback: users table (standalone admin) ──
        $user = User::where('auth_token', $token)->first();

        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Token tidak valid atau sudah logout'], 401);
        }

        if ($this->kedaluwarsa($user->auth_token_expires_at)) {
            return response()->json(['success' => false, 'message' => 'Sesi berakhir. Silakan login kembali.'], 401);
        }
        $this->perpanjang('users', $user->auth_token_expires_at, fn ($q) => $q->where('auth_token', $token));

        if ($role === 'admin' && $user->role !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Akses ditolak — hanya admin'], 403);
        }

        $auth = (object) [
            '_source'              => 'users',
            'name'                 => $user->name,
            'username'             => $user->username,
            'role'                 => $user->role,
            'pegawai_pin'          => $user->pegawai_pin,
            'must_change_password' => $user->must_change_password,
        ];
        if ($auth->must_change_password && ! $request->is('api/auth/me', 'api/auth/change-password', 'api/auth/logout')) {
            return response()->json(['success' => false, 'message' => 'Wajib mengganti password terlebih dahulu'], 403);
        }
        $request->attributes->set('auth_user', $auth);

        return $next($request);
    }

    /** NULL = token lama sebelum migration, tetap sah sampai login berikutnya. */
    private function kedaluwarsa(?string $expires): bool
    {
        return $expires !== null && Carbon::parse($expires)->lte(now());
    }

    /** Rolling: perpanjang bila sisa masa berlaku sudah di bawah 29 hari. */
    private function perpanjang(string $table, ?string $expires, Closure $query): void
    {
        if ($expires === null || Carbon::parse($expires)->gte(now()->addDays(29))) {
            return;
        }
        $query(DB::table($table))->update(['auth_token_expires_at' => now()->addDays(30)]);
    }
}
