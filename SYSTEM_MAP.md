# SYSTEM_MAP

Peta navigasi proyek `web-app-absensi-laravel` (PT. Long Time). Dibuat 2026-12-07 pada commit `d762364` dengan metode trace per fungsi, bukan scan penuh. Jika kode berubah, anggap bagian terkait kedaluwarsa dan baca ulang fungsinya. Bahasa kode: PHP dan JS, komentar dan pesan UI berbahasa Indonesia.

Cakupan: satu aplikasi (bukan monorepo) di folder `app/`. Di luar repo hanya ada dump database `../ltstore_fingerspot.sql` dan `../ltstore_fingerspot 5 Des-2026.sql`. Folder yang diabaikan: `vendor`, `node_modules`, `public/build`, `storage/framework`, `.git`, `*.log`, `*.lock`.

---

# Project Summary

**Tujuan.** Sistem absensi karyawan yang membaca scan dari mesin sidik jari Fingerspot (cloud), menghitung status harian (hadir, terlambat, setengah hari, pulang awal, durasi istirahat, lembur), dan menyediakan laporan serta alur pengajuan absensi mandiri yang disetujui admin. Ada juga absen wajah plus GPS untuk karyawan pilot.

**Tech stack.**
- Backend: PHP ^8.3, Laravel ^13, MySQL/MariaDB (`finger_db`, dev: `ltstore_fingerspot`). Sanctum terpasang tetapi tidak dipakai.
- Frontend: SPA vanilla JS (ES module, tanpa framework), dibundle Vite (`vite.spa.config.js`) ke `public/build/spa/app.js` dan `app.css`. Pustaka klien: `@vladmandic/face-api` (dimuat malas, ikut chunk sendiri).
- Vite + Tailwind 4 untuk Blade (`vite.config.js`) hanya bawaan Laravel, tidak dipakai SPA.
- Integrasi: Fingerspot Developer API (`developer.fingerspot.io`) dan webhook dari mesin.
- Queue/cache: Not found (tidak ada Job class; `jobs` dan `cache` hanya tabel migration bawaan).

**Pola arsitektur.**
- API-first monolith: `routes/api.php` melayani JSON, `routes/web.php` hanya mengirim `public/index.html` (SPA) dan `public/dashboard.html` (halaman layar TV).
- Tanpa Eloquent untuk data inti: kontroler memakai `DB::table`/`DB::select` pada tabel legacy `att_log` dan `pegawai`. Satu-satunya model: `User`.
- Auth buatan sendiri: token acak di kolom `auth_token` (tabel `pegawai` dulu, lalu `users`), bukan sesi Laravel. Pengguna aktif dibaca dari `$request->attributes->get('auth_user')`.
- Konfigurasi bisnis (shift, libur, override harian, catatan scan, departemen, ID card, absen wajah) disimpan di file JSON `storage/app/settings.json` lewat `SettingsManager`, bukan di database.
- Satu mesin hitung untuk semua tampilan absensi: `AbsensiService::getAttLogGrouped`.
- Status harian (warna, label) dihitung di klien oleh `deriveStatus` di `utils.js`, bukan di server.

---

# Core Logic Flow (Function-Level Flowchart)

**1. Login dan token**
`SPA doLogin[auth.js] -> POST /api/auth/login -> AuthController[login] -> DB pegawai(pin, status=1; password kosong lolos tanpa cek) | fallback User[username] -> Str::random(60) simpan ke auth_token -> SPA saveAuthSession(localStorage) -> afterLogin[main.js] (applyAuthUI, loadAppSettings, initPicker, initFaceScan, mulai polling)`
Request berikutnya: `AuthMiddleware[handle] (Bearer saja) -> pegawai.auth_token -> users.auth_token -> tolak bila auth_token_expires_at lewat (401 'Sesi berakhir') -> perpanjang 30 hari bila sisa < 29 hari -> set auth_user; ":admin" menolak non-admin (403)`.
Ganti password wajib: `doForceChangePw[auth.js] -> POST /api/auth/change-password -> AuthController[changePassword]`.

**2. Scan masuk dari mesin (real time)**
`Mesin Fingerspot -> POST /api/webhook/fingerspot (throttle 60/mnt) -> WebhookController[fingerspot] -> cek cloud_id terhadap FINGERSPOT_CLOUD_IDS -> type attlog: DB att_log.insert (sn=cloud_id; verify/status_scan dipetakan ke angka; duplikat PK diabaikan)`
Type selain attlog (callback get/set userinfo): disimpan ke `storage/app/private/fingerspot/{type}_{cloud}_{pin}.json`, dibaca lagi oleh `SyncController[deviceUserShow]`. Semua kejadian masuk `storage/logs/webhook.log`.

**3. Sinkron cadangan dan backfill**
- Jadwal: `Schedule 18:00 -> SyncFingerspotToday[handle] -> FingerspotApiService[fetchAttlog] (pecah 2 hari per request, POST get_attlog) -> att_log.insert (duplikat dihitung, dilewati)`.
- Manual (admin): `POST /api/sync/today -> SyncController[syncToday]` (cek `X-Sync-Key` bila `SYNC_SECRET_KEY` diisi); `POST /api/sync/backfill -> SyncController[backfill]` untuk rentang tanggal; `sync/set-time` dan `sync/user-info` mengirim perintah ke mesin; `sync/device-user*` untuk privilege di mesin.
- UI: `admin.js[runBackfill, runSetTime, runSyncUserInfo, devUserFetch]`.

**4. Membaca absensi (inti sistem)**
`SPA pollAbsensi[table.js] tiap 5 dtk -> GET /api/absensi/hari-ini | filter -> AbsensiController[hariIni | filter] -> AbsensiService[getAttLogGrouped] -> DB att_log JOIN pegawai(aktif) + SettingsManager(shift, employee_shifts, daily_overrides, scan_notes) -> JSON per pin+tanggal -> renderTable/updateStats`
Varian pemakai fungsi yang sama:
- Absensi Saya: `loadPersonalAbsensi[table.js] -> GET /api/absensi/karyawan/{pin}?bulan -> AbsensiController[karyawan]` (hitung sebulan penuh lalu saring per pin) `-> renderPersonalTable[deriveStatus]`.
- Tab Filter dan Bermasalah (admin): `applyFilter[filter.js] -> /api/absensi/filter`; `applyBermasalah -> GET /api/absensi/bermasalah -> AbsensiController[bermasalah]` (scan tunggal, pulang hilang, istirahat tunggal; melewati libur, hari bukan hari kerja, dan baris bercatatan).
- Laporan dan dashboard: `generateLaporan[laporan.js] -> /api/absensi/filter -> hitungOtJam -> printLaporanPdf` (cetak lewat browser); `dashboard.js` memakai `hari-ini` dan `filter`.

Aturan klasifikasi di `getAttLogGrouped`:
- Scan berjarak kurang dari 5 menit dianggap satu. Scan pertama adalah masuk.
- Shift dengan `ist_window`: scan terakhir setelah `ist_window_sampai` adalah pulang, scan di dalam jendela adalah istirahat 1 dan 2. `durasi_istirahat` hanya dihitung bila ada jendela dan dua scan istirahat.
- Shift tanpa `ist_window`: scan sebelum `jam_pulang` adalah istirahat, sesudahnya pulang. Durasi istirahat tidak dihitung.
- Override `ganti_shift` mengganti shift hari itu; override lain mengubah `jam_pulang`. `scan_notes` tanpa att_log ditambahkan sebagai baris virtual.

**5. Absensi mandiri (pengajuan dan persetujuan)**
`submitAbsensiMandiri[absensi-mandiri.js] -> modal konfirmasi password -> submitAmConfirmed -> POST /api/absensi-mandiri (FormData) -> AbsensiMandiriController[store] (cek password, batas 2 hari kerja setelah kejadian menurut `hari_kerja` shift dan `holidays` lewat `batasIsi`, kuota "lupa" 3x seumur hidup, lampiran wajib kecuali lupa, simpan ke public/attachments) -> absensi_mandiri status=pending`
`Admin loadAdminRequests -> GET /api/absensi-mandiri[adminList] -> adminActionMandiri -> POST {id}/approve -> AbsensiMandiriController[approve] (transaksi, update bersyarat anti klik ganda) -> applyEffect[tipe]`:
- `lembur, izin, meeting, customer_visit, lupa`: insert scan ke `att_log` (sn=`MANUAL`) plus catatan di `scan_notes`.
- `sakit`: hanya `scan_notes`.
- `ganti_shift`, `setengah_hari_pagi`, `setengah_hari_siang`: tulis `daily_overrides` (setengah hari pagi pulang 12:00, siang tetap 17:00 dengan catatan).
- Simpan lewat `SettingsManager::save` ke `settings.json`.
`reject` menolak. `revoke -> undoEffect` membatalkan efek dan mengembalikan status ke pending (tombol "Batalkan").

Admin (form yang sama, dropdown "Karyawan" atau tombol "Edit"):
- `POST /api/absensi-mandiri/admin -> [adminStore]`: isi atas nama karyawan, maks. 31 hari ke belakang, password admin, catatan wajib, lampiran opsional, kuota "lupa" tetap berlaku, langsung `approved` + `applyEffect`, pengisi di `diisi_oleh`.
- `POST /api/absensi-mandiri/{id}/edit -> [update]`: pending/approved, semua field kecuali karyawan, maks. 31 hari. Bila approved: `undoEffect` lalu `applyEffect` dalam transaksi; gagal = `att_log` di-rollback dan `scan_notes`/`daily_overrides` dipulihkan. Jejak (waktu, pelaku, lama → baru) di `riwayat_edit`.

**6. Absen wajah plus GPS (pilot)**
`initFaceScan[face.js] -> GET /api/face/status -> FaceScanController[status] (cek whitelist settings.face_scan.pins) -> tombol Absen Wajah`
`openFaceScan -> startCamera (getUserMedia, muat face-api dan model /models/face, ambil GPS) -> [sudah terdaftar] autoScan (deteksi SSD tiap ~0,5 dtk, 3x berturut-turut satu wajah cukup besar -> captureFace(true); maks 40 dtk dan 2 percobaan kirim, lalu tombol manual) -> captureFace (satu wajah, descriptor 128 angka dihitung di browser + foto) -> POST /api/face/enroll (sekali) | /api/face/scan (throttle 10/mnt) -> FaceScanController[enroll | scan]`
`scan`: tolak (409) bila PIN sudah punya scan `FACE` dalam 60 detik terakhir -> jarak euclidean terhadap descriptor tersimpan lebih kecil dari ambang (default 0.5) -> akurasi GPS maksimal 100 m -> `nearest` (haversine) di dalam `radius_m` lokasi -> insert `att_log` (sn=`FACE`, jam server) -> foto ke `storage/app/private/face/scan/Y-m-d/`.
Foto dihapus otomatis setelah 2 bulan oleh scheduler `face:prune-foto` (01:00). Admin: `initFaceAdmin -> faceSaveSettings -> POST /api/settings`, `faceResetEnroll -> DELETE /api/face/{pin}/enroll`, foto audit via `GET /api/face/foto`.

**7. Pengaturan dan override**
`loadAppSettings[settings.js] -> GET /api/settings -> SettingsController[index] (tanpa pin) -> state`; `saveSettings -> POST /api/settings -> SettingsController[store] (shift, employee_shifts, holidays, daily_overrides, scan_notes, departments, face_scan, idcard) -> SettingsManager::save`.
Override `pulang_awal` baru: `store -> syncPulangAwalScans` menyisipkan scan `MANUAL` di jam pulang untuk karyawan yang scan terakhirnya lebih awal; override dihapus berarti scan itu dihapus.

**8. Koreksi scan manual (admin)**
`inject.js[confirmInjectModal] | admin.js[adminSaveScan, adminDeleteScan] -> /api/att_log/scan (POST, PUT, DELETE) -> AttLogController[store, update, destroy] -> att_log + scan_notes`. Daftar mentah: `GET /api/att_log/raw -> AttLogController[raw]`.

---

# Clean Tree

```
app/                                   (root repo)
├─ app/
│  ├─ Console/Commands/   SetPassword.php, SyncFingerspotToday.php
│  ├─ Http/
│  │  ├─ Controllers/     Absensi, AbsensiMandiri, AttLog, Auth, FaceScan, Pegawai, Settings, Sync, Webhook (+ Controller dasar)
│  │  └─ Middleware/      AuthMiddleware.php, PinMiddleware.php (tidak dipakai)
│  ├─ Models/             User.php
│  ├─ Providers/          AppServiceProvider.php (kosong)
│  └─ Services/           AbsensiService, FingerspotApiService, SettingsManager
├─ bootstrap/             app.php (routing, health /up), providers.php
├─ config/                app, auth, cache, database, filesystems, logging, mail, queue, sanctum, services, session
├─ database/
│  ├─ factories/ UserFactory.php
│  ├─ migrations/         15 file (users, cache, jobs, token, auth pegawai, absensi_mandiri, enum tipe, departemen, face_descriptor)
│  └─ seeders/            DatabaseSeeder.php (admin awal)
├─ public/
│  ├─ index.html          SPA utama (1317 baris, markup semua tab dan modal)
│  ├─ dashboard.html      layar kehadiran mandiri (JS inline)
│  ├─ index.php, .htaccess, manifest.webmanifest, favicon.*, robots.txt
│  └─ models/face/        bobot model face-api (.bin + manifest json)
├─ resources/
│  ├─ spa/                SPA: 17 modul JS + app.css + admin-view.css + utils.test.js
│  ├─ js/app.js, css/app.css, views/welcome.blade.php   (bawaan Laravel, tidak dipakai SPA)
├─ routes/                api.php, web.php, console.php (scheduler)
├─ storage/app/           settings.json (runtime), public/{foto,cutout,idcard,attachments}, private/{face,fingerspot}
├─ tests/                 Feature/ExampleTest, Unit/ExampleTest (bawaan), js/zip.test.mjs, spa/ot.test.mjs
├─ docs/                  critique-absensi-saya.md, critique-mock-server.cjs, superpowers/plans/
├─ docker/Dockerfile, compose.yaml   (dev saja, diabaikan git)
├─ composer.json, package.json, vite.config.js, vite.spa.config.js, phpunit.xml, artisan
└─ CLAUDE.md, SYSTEM_MAP.md
```
Bukan bagian aplikasi: `.claude/` (skill dan agen AI), `.impeccable/`, `anti-slop/` (hasil audit UI).

---

# Module Map (The Chapters)

## Backend: entry, routing, auth
- `routes/api.php`: seluruh endpoint `/api`; gerbang per rute (`AuthMiddleware` atau `AuthMiddleware:admin`); webhook tanpa auth.
- `routes/web.php`: `/dashboard` dan catch-all ke `index.html`.
- `routes/console.php`: scheduler `fingerspot:sync-today` (18:00) dan `face:prune-foto` (01:00).
- `app/Http/Middleware/AuthMiddleware.php`: `handle`. Validasi token dua sumber dan gerbang admin.
- `app/Http/Middleware/PinMiddleware.php`: `handle`. Cek PIN admin dari settings; tidak terpasang di rute mana pun.
- `app/Http/Controllers/AuthController.php`: `listUsers, login, logout, me, changePassword, adminResetPassword`. Login, sesi, dan reset password sementara.
- `app/Models/User.php`: model admin mandiri (tabel `users`) dengan `auth_token`, `role`, `pegawai_pin`.

## Backend: absensi dan data
- `app/Services/AbsensiService.php`: `getAttLogGrouped, getAttLogGroupedToday, getActiveOverride`. Mengubah scan mentah menjadi baris harian (masuk, istirahat, pulang, durasi).
- `app/Services/SettingsManager.php`: `load, all, get, set, save, public`. Penyimpan konfigurasi bisnis di `storage/app/settings.json` dengan nilai bawaan.
- `app/Http/Controllers/AbsensiController.php`: `hariIni, filter, karyawan, bermasalah`. Endpoint baca absensi dan deteksi data bermasalah.
- `app/Http/Controllers/AbsensiMandiriController.php`: `store, adminStore, update, myRequests, adminList, approve, reject, revoke, attachment` (+ privat `applyEffect, undoEffect`). Alur pengajuan, persetujuan, dan efeknya ke att_log dan settings. Konstanta `LUPA_QUOTA = 3`.
- `app/Http/Controllers/AttLogController.php`: `raw, store, update, destroy`. CRUD scan manual (sn `MANUAL`) oleh admin.
- `app/Http/Controllers/PegawaiController.php`: `index, store, update, destroy, profil, updateProfil, uploadFoto, deleteFoto, uploadCutout, deleteCutout, exportFoto`. Data karyawan, foto, dan pemakaian kuota "lupa".
- `app/Http/Controllers/SettingsController.php`: `index, store, uploadIdCard` (+ privat `syncPulangAwalScans`). Baca dan tulis pengaturan.
- `app/Http/Controllers/FaceScanController.php`: `status, enroll, scan, enrolled, reset, foto` (+ statis `euclidean, nearest`). Pendaftaran dan absen wajah dengan geofence.

## Backend: integrasi mesin
- `app/Http/Controllers/WebhookController.php`: `fingerspot`. Penerima scan real time dan callback perintah dari mesin.
- `app/Http/Controllers/SyncController.php`: `devices, syncToday, syncSetTime, syncUserInfo, backfill, deviceUserFetch, deviceUserShow, deviceUserPrivilege`. Perintah ke API Fingerspot dari admin.
- `app/Services/FingerspotApiService.php`: `fetchAttlog` (+ privat `fetchChunk, buildDateChunks`). Klien HTTP `get_attlog` dengan pemecahan rentang 2 hari.
- `app/Console/Commands/SyncFingerspotToday.php`: `handle`. Perintah `fingerspot:sync-today`.
- `app/Console/Commands/SetPassword.php`: `handle`. Perintah `user:set-password {identifier} {password} [--pegawai]`.

## Frontend SPA (`resources/spa/`)
- `main.js`: titik masuk. Impor semua modul, ekspos fungsi ke `window` untuk `onclick` di HTML, atur polling (live 5 dtk, personal dan badge 30 dtk), fokus modal, dan inert latar. `afterLogin` disuntikkan ke `auth.js` lewat `setAfterLogin`.
- `state.js`: `state`. Objek status bersama (token, karyawan terpilih, shift, libur, override).
- `auth.js`: `authHeaders, doLogin, doForceChangePw, doLogout, loadAuthSession, applyAuthUI, loadLoginUsers`. Sesi dan header token.
- `utils.js`: `deriveStatus, isSetengahHari, escHtml, showToast, switchTab, switchStab, switchAdminStab, toggleTheme, initClock`. Pembantu umum dan penentu status harian.
- `table.js`: `pollAbsensi, renderTable, updateStats, loadPersonalAbsensi, renderPersonalTable, changeMonth`. Tab Live dan Absensi Saya.
- `picker.js`: `initPicker, showPicker, selectEmployee, updatePersonalMeta`. Pemilih karyawan (admin).
- `filter.js`: `applyFilter, renderFilterTable, exportFilter, applyBermasalah, renderBermasalah`. Tab Filter dan data bermasalah.
- `absensi-mandiri.js`: `submitAbsensiMandiri, submitAmConfirmed, loadMyRequests, loadAdminRequests, adminActionMandiri, editMandiri, batalEditMandiri, applyAmMode, revokeAndEditMandiri, updatePendingBadge`. Tab Mandiri.
- `face.js`: `initFaceScan, openFaceScan, closeFaceScan, captureFace (+ internal autoScan, mainFaces), initFaceAdmin, faceSaveSettings, faceResetEnroll`. Absen wajah karyawan dan panel admin.
- `admin.js`: `openAdminModal, showAdminSection, adminLoadScans, adminLoadPegawai, runBackfill, runSetTime, openProfilModal, uploadFoto, exportFotoZip, userChangePassword, devUser*`. Menu admin dan akun.
- `settings.js`: `loadAppSettings, saveSettings, renderShiftsTable, assignShift, addHoliday, addOverride, renderDepartmentsCard`. Pengaturan shift, libur, override, departemen (chunk `admin-pages`).
- `inject.js`: `openInjectModal, confirmInjectModal, openRowHistory, deleteScanNote, deleteOverride`. Koreksi scan per baris dan riwayatnya.
- `laporan.js`: `hitungOtJam, generateLaporan, printLaporanPdf`. Laporan bulanan dan aturan OT (chunk `admin-pages`).
- `dashboard.js`: `openDashboardModal, switchDashTab, loadDashBulanan, loadDashTahunan`. Ringkasan bulanan dan tahunan.
- `idcard.js`: `initIdCardAdmin, renderIdCardPreview, saveIdCardLayout, exportIdCardZip, uploadCutout`. Desain dan ekspor ID card.
- `icons.js`: `icon`. Kumpulan SVG ikon (Phosphor Bold) sebagai string.
- `zip.js`: `makeZip, crc32`. Pembuat ZIP di browser.
- `app.css`, `admin-view.css`: gaya seluruh SPA (token warna, tema gelap, tampilan mobile).
- `utils.test.js`: uji `deriveStatus` dan `isSetengahHari`.

## Halaman statis
- `public/index.html`: markup SPA (tab Saya, Live, Mandiri; modal admin, pengaturan, laporan, dashboard, absen wajah).
- `public/dashboard.html`: halaman layar kehadiran terpisah dengan JS inline; memanggil `/api/pegawai`, `/api/settings`, `/api/absensi/*`.

## Tes dan alat
- `tests/spa/ot.test.mjs` (aturan OT dan setengah hari), `tests/js/zip.test.mjs` (ZIP), `resources/spa/utils.test.js`. Tes PHP hanya `ExampleTest` bawaan.
- `docs/critique-mock-server.cjs`: server tiruan statis untuk melihat SPA tanpa Laravel (`PORT`, `ROLE`, `?demo=1`).

---

# Data & Config

**Konfigurasi.**
- `.env` runtime: Not found di repo (diabaikan git). Template: `.env.example`. Kunci penting: `APP_KEY`, `DB_*`, `FINGERSPOT_CLOUD_IDS`, `FINGERSPOT_API_TOKEN`; `SYNC_SECRET_KEY` dibaca `config/services.php` tetapi tidak ada di template.
- `config/services.php` (blok `fingerspot`), `config/logging.php` (channel `webhook` ke `storage/logs/webhook.log`), `config/filesystems.php` (disk `local` = `storage/app/private`, `public` = `storage/app/public`).
- `storage/app/settings.json`: konfigurasi bisnis; berada di `storage/app/.gitignore` sehingga tidak ikut git atau deploy.
- Default `DB_CONNECTION` bila tidak diisi: sqlite. Produksi memakai MySQL.

**Skema inti** (pegawai dan att_log adalah tabel legacy Fingerspot tanpa migration CREATE; definisi ada di dump SQL).
- `att_log`: `sn` (cloud_id mesin, `FACE`, atau `MANUAL`), `scan_date`, `pin`, `verifymode`, `inoutmode`, `att_id`. Kunci unik `sn+scan_date+pin` (dari komentar kode).
- `pegawai`: `pegawai_pin` (kunci bisnis), `pegawai_nama`, `pegawai_status` (1 aktif), `pegawai_departemen`; kolom tambahan migration: `password`, `auth_token`, `must_change_password`, `role`, `face_descriptor` (JSON 128 angka).
- `users`: admin mandiri, `username`, `role`, `pegawai_pin`, `auth_token`, `must_change_password`.
- `absensi_mandiri`: `pegawai_pin`, `tanggal`, `jam`, `tipe` (lembur, izin, meeting, setengah_hari_pagi, setengah_hari_siang, customer_visit, lupa, sakit, ganti_shift), `catatan`, `attachment`, `status` (pending, approved, rejected), `reviewed_by`, `reviewed_at`, `review_catatan`, `diisi_oleh`, `riwayat_edit`.
- Relasi: `att_log.pin` = `pegawai.pegawai_pin` (join dengan CAST ke CHAR); `absensi_mandiri.pegawai_pin` = `pegawai.pegawai_pin`; `users.pegawai_pin` opsional ke `pegawai`.
- Isi `settings.json`: `pin, ist_window_*, shifts, employee_shifts, holidays, daily_overrides, scan_notes, departments, face_scan{pins,locations,threshold}, idcard`.

**Migration dan seed.** `database/migrations/` (tabel `absensi_mandiri` dibuat 2026-04-30, enum `tipe` diubah dua kali, `face_descriptor` 2026-12-05). `database/seeders/DatabaseSeeder.php` membuat admin `admin` tanpa password.

**Folder runtime.**
- `storage/app/public/`: `foto/{pin}.jpg`, `cutout/{pin}.png`, `idcard/`, `attachments/`.
- `storage/app/private/`: `face/enroll/{pin}.jpg`, `face/scan/Y-m-d/`, `fingerspot/*.json`.
- `storage/logs/webhook.log`.
- Hasil build SPA: `public/build/spa/` (ikut git).

---

# External Integrations

| Layanan | Dipanggil oleh | Keterangan |
|---|---|---|
| Fingerspot `get_attlog` | `FingerspotApiService[fetchAttlog]` via `SyncController[syncToday, backfill]`, `SyncFingerspotToday[handle]` | Tarik scan per Cloud ID; token `FINGERSPOT_API_TOKEN` |
| Fingerspot `set_time` | `SyncController[syncSetTime]` | Sinkron jam mesin |
| Fingerspot `set_userinfo` | `SyncController[syncUserInfo]` | Kirim pegawai aktif ke mesin; role admin menjadi privilege 2 |
| Fingerspot get_userinfo / privilege | `SyncController[deviceUserFetch, deviceUserPrivilege]` via `fingerspotPost` | Hasil kembali lewat webhook |
| Webhook Fingerspot (masuk) | `WebhookController[fingerspot]` | Divalidasi hanya dengan `cloud_id` |
| Browser: kamera, geolokasi | `face.js[startCamera]` | Izin pengguna |
| Model face-api (`/models/face`) | `face.js` | Dimuat saat kamera dibuka |
| Odoo | Not found di kode | Komentar di `SettingsController[syncPulangAwalScans]` menyebut Odoo membaca jam pulang; modul penghubung tidak ada di repo |

Layanan lain di `config/services.php` (Postmark, Resend, SES, Slack) hanya bawaan Laravel dan tidak dipakai kode.

---

# Risks / Blind Spots

Hasil baca kode, belum diuji jalan, kecuali disebut.

**Akses dan keamanan**
- `GET /api/absensi/karyawan/{pin}`, `absensi/filter`, `absensi/hari-ini`, dan `GET /api/pegawai` hanya butuh login; tidak ada pemeriksaan bahwa pin milik pemanggil. Karyawan biasa bisa membaca data orang lain.
- `AuthController[login]`: karyawan dengan `password` kosong lolos tanpa password. Akun admin dari seeder (`password` null) ditolak di jalur `users`, jadi password perlu diisi dengan `user:set-password`; komentar seeder bilang sebaliknya.
- `GET /api/auth/users` publik dan membuka daftar username dan nama.
- Webhook hanya dijaga `cloud_id` (bukan rahasia kuat) dan throttle 60/menit.
- `FaceScanController` tercatat sendiri sebagai pilot: descriptor dihitung di browser, GPS bisa dipalsukan, tidak ada liveness.
- Token hanya lewat header `Authorization: Bearer`; unduhan (ZIP foto, foto wajah, lampiran) diambil lewat `fetch` lalu ditampilkan sebagai blob, sehingga token tidak masuk URL.
- `FingerspotApiService` dan `SyncController` memakai `withoutVerifying()` (sertifikat TLS tidak diverifikasi).
- `public/dashboard.html`: pemanggilan `/api/*` tanpa header token ditemukan; rute itu butuh token sehingga kemungkinan 401. Belum diverifikasi di runtime.

**Data dan konsistensi**
- Konfigurasi bisnis di satu file JSON tanpa kunci tulis (`SettingsManager::save` menimpa seluruh file); dua admin menyimpan bersamaan bisa saling menimpa. File juga tidak ikut git atau deploy.
- Token login tidak pernah kedaluwarsa, dan ganti password tidak mencabut token yang sedang aktif.
- `syncPulangAwalScans` menyisipkan scan hanya saat override dibuat; karyawan yang scan sesudahnya tidak ikut (tertulis di komentar kode).
- `absensi_mandiri.tipe` memakai enum yang diubah lewat `ALTER TABLE ... MODIFY COLUMN` mentah (sintaks MySQL/MariaDB).
- Tipe `lupa` dan `customer_visit` menyimpan jam kedua di dalam kolom `catatan` dengan penanda `||jam2=`.
- Perhitungan `hari kerja` dan `ist_window` bergantung isi `settings.json`; bila file hilang, nilai bawaan dipakai (shift `normal` dan `art`, tanpa `ist_window` per shift).

**Tidak bisa dipetakan pasti**
- `.env` produksi, cron `schedule:run`, dan konfigurasi webserver: Not found di repo.
- Isi tabel legacy lain di dump (jadwal kerja, izin, cuti, dll.) tidak dipakai kode aplikasi ini; Not found referensi.
- Query, relasi, dan indeks lengkap `att_log` serta `pegawai` hanya bisa dipastikan dari database hidup (dump hanya salinan).
- `public/build/spa/*` adalah hasil build; kode yang berjalan di produksi ditentukan file ini, bukan `resources/spa` langsung.
- Tes otomatis PHP ada di `tests/Unit` dan `tests/Feature` untuk penyimpanan pengaturan dan masa berlaku token; sisanya belum punya jaring pengaman tes.
- Pemuatan dinamis: `face-api` dan model diambil saat runtime; versi chunk bergantung hash build.
