<?php

use App\Http\Controllers\AbsensiController;
use App\Http\Controllers\AbsensiMandiriController;
use App\Http\Controllers\AttLogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\FaceScanController;
use App\Http\Controllers\PegawaiController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\WebhookController;
use App\Http\Controllers\SyncController;
use App\Http\Middleware\AuthMiddleware;
use Illuminate\Support\Facades\Route;

// ── Auth ──
Route::prefix('auth')->group(function () {
    Route::get('users',            [AuthController::class, 'listUsers'])->middleware('throttle:login-users');
    Route::post('login',           [AuthController::class, 'login'])->middleware('throttle:login');
    Route::middleware(AuthMiddleware::class)->group(function () {
        Route::get('me',                [AuthController::class, 'me']);
        Route::post('logout',           [AuthController::class, 'logout']);
        Route::post('change-password',       [AuthController::class, 'changePassword']);
    });
    Route::middleware([AuthMiddleware::class . ':admin'])->group(function () {
        Route::post('admin-reset-password',  [AuthController::class, 'adminResetPassword']);
    });
});

// ── Absensi ──
Route::middleware(AuthMiddleware::class)->group(function () {
    Route::prefix('absensi')->group(function () {
        Route::get('hari-ini',       [AbsensiController::class, 'hariIni']);
        Route::get('karyawan/{pin}', [AbsensiController::class, 'karyawan']);
    });
});
Route::middleware([AuthMiddleware::class . ':admin'])->group(function () {
    Route::get('absensi/filter',     [AbsensiController::class, 'filter']);
    Route::get('absensi/bermasalah', [AbsensiController::class, 'bermasalah']);
});

// ── Settings ──
Route::middleware(AuthMiddleware::class)->get('settings', [SettingsController::class, 'index']);
Route::middleware([AuthMiddleware::class . ':admin'])->post('settings', [SettingsController::class, 'store']);
Route::middleware([AuthMiddleware::class . ':admin'])->post('settings/idcard/{side}', [SettingsController::class, 'uploadIdCard'])
    ->whereIn('side', ['depan', 'belakang']);

// ── Pegawai ──
Route::middleware(AuthMiddleware::class)->group(function () {
    Route::get('pegawai', [PegawaiController::class, 'index']);
    // otorisasi (diri sendiri / admin) di controller
    Route::get('pegawai/{pin}/profil',    [PegawaiController::class, 'profil']);
    Route::post('pegawai/{pin}/profil',   [PegawaiController::class, 'updateProfil']);
    Route::post('pegawai/{pin}/foto',     [PegawaiController::class, 'uploadFoto']);
    Route::delete('pegawai/{pin}/foto',   [PegawaiController::class, 'deleteFoto']);
});
Route::middleware([AuthMiddleware::class . ':admin'])->group(function () {
    Route::get('pegawai/foto/zip', [PegawaiController::class, 'exportFoto']);
    Route::post('pegawai/{pin}/cutout',   [PegawaiController::class, 'uploadCutout']);
    Route::delete('pegawai/{pin}/cutout', [PegawaiController::class, 'deleteCutout']);
    Route::post('pegawai',         [PegawaiController::class, 'store']);
    Route::put('pegawai/{pin}',    [PegawaiController::class, 'update']);
    Route::delete('pegawai/{pin}', [PegawaiController::class, 'destroy']);
});

// ── Att Log ──
Route::middleware([AuthMiddleware::class . ':admin'])->group(function () {
    Route::get('att_log/raw',     [AttLogController::class, 'raw']);
    Route::post('att_log/scan',   [AttLogController::class, 'store']);
    Route::put('att_log/scan',    [AttLogController::class, 'update']);
    Route::delete('att_log/scan', [AttLogController::class, 'destroy']);
});

// ── Face Scan (pilot, whitelist di settings face_scan.pins) ──
Route::middleware(AuthMiddleware::class)->group(function () {
    Route::get('face/status',  [FaceScanController::class, 'status']);
    Route::post('face/enroll', [FaceScanController::class, 'enroll'])->middleware('throttle:10,1');
    Route::post('face/scan',   [FaceScanController::class, 'scan'])->middleware('throttle:10,1');
});
Route::middleware([AuthMiddleware::class . ':admin'])->group(function () {
    Route::get('face/enrolled',       [FaceScanController::class, 'enrolled']);
    Route::get('face/foto',           [FaceScanController::class, 'foto']);
    Route::delete('face/{pin}/enroll', [FaceScanController::class, 'reset']);
});

// ── Webhook — validasi via cloud_id, tidak butuh auth ──
Route::post('webhook/fingerspot', [WebhookController::class, 'fingerspot'])
    ->middleware('throttle:60,1');

// ── Sync / Backfill ──
Route::middleware([AuthMiddleware::class . ':admin'])->group(function () {
    Route::get('sync/devices',     [SyncController::class, 'devices']);
    Route::post('sync/backfill',   [SyncController::class, 'backfill']);
    Route::post('sync/set-time',   [SyncController::class, 'syncSetTime']);
    Route::post('sync/user-info',  [SyncController::class, 'syncUserInfo']);
    Route::post('sync/today',      [SyncController::class, 'syncToday']);
    Route::get('sync/device-user',            [SyncController::class, 'deviceUserShow']);
    Route::post('sync/device-user/fetch',     [SyncController::class, 'deviceUserFetch']);
    Route::post('sync/device-user/privilege', [SyncController::class, 'deviceUserPrivilege']);
});

// ── Absensi Mandiri ──
Route::middleware(AuthMiddleware::class)->group(function () {
    Route::get('absensi-mandiri/{id}/attachment', [AbsensiMandiriController::class, 'attachment']);
    Route::post('absensi-mandiri',     [AbsensiMandiriController::class, 'store']);
    Route::get('absensi-mandiri/mine', [AbsensiMandiriController::class, 'myRequests']);
});
Route::middleware([AuthMiddleware::class . ':admin'])->group(function () {
    Route::get('absensi-mandiri',               [AbsensiMandiriController::class, 'adminList']);
    Route::post('absensi-mandiri/admin',        [AbsensiMandiriController::class, 'adminStore']);
    Route::post('absensi-mandiri/{id}/edit',    [AbsensiMandiriController::class, 'update']);
    Route::post('absensi-mandiri/{id}/approve', [AbsensiMandiriController::class, 'approve']);
    Route::post('absensi-mandiri/{id}/reject',  [AbsensiMandiriController::class, 'reject']);
    Route::post('absensi-mandiri/{id}/revoke',  [AbsensiMandiriController::class, 'revoke']);
});

// ── Departemen placeholder ──
Route::get('departemen', fn() => response()->json(['success' => true, 'data' => []]));
