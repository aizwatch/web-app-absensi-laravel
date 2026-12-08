<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('fingerspot:sync-today')->dailyAt('18:00');

// Foto audit face scan disimpan 2 bulan (folder per tanggal: face/scan/Y-m-d)
Schedule::call(function () {
    $batas = now()->subMonths(2)->toDateString();
    foreach (Storage::directories('face/scan') as $dir) {
        if (basename($dir) < $batas) Storage::deleteDirectory($dir);
    }
})->dailyAt('01:00')->name('face:prune-foto');

// Hapus semua data wajah terdaftar (mis. setelah ganti model face-api); karyawan daftar ulang sekali.
// Foto audit absen (face/scan) tidak ikut dihapus.
Artisan::command('face:reset-semua {--force : Wajib untuk benar-benar menghapus}', function () {
    if (! $this->option('force')) {
        $jumlah = DB::table('pegawai')->whereNotNull('face_descriptor')->count();
        $this->warn("$jumlah karyawan punya data wajah. Jalankan dengan --force untuk menghapus semuanya.");
        return;
    }
    $jumlah = DB::table('pegawai')->whereNotNull('face_descriptor')->update(['face_descriptor' => null]);
    Storage::deleteDirectory('face/enroll');
    $this->info("$jumlah data wajah dihapus. Karyawan perlu daftar ulang wajah.");
})->purpose('Hapus semua data wajah terdaftar');