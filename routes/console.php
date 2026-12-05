<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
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
