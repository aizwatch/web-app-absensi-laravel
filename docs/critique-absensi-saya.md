# Critique UI: tab "Absensi Saya" (`#tab-personal`)

- **Tanggal:** 2026-12-05
- **Alat:** skill Impeccable `critique`, dual-agent (review desain + detector otomatis)
- **Skor:** **17/40 (Poor)**. Desktop saja sekitar 21; tampilan HP yang menurunkan skor.
- **Temuan:** 40 (1 P0 · 10 P1 · 16 P2 · 13 P3)

## Cara pakai file ini di sesi lain

1. Buka sesi baru di repo ini lalu minta, misalnya: *"Kerjakan temuan P0 dan P1 di `docs/critique-absensi-saya.md`"*. Skill Impeccable sudah ada di `.claude/skills/impeccable`, jadi bisa juga: `/impeccable adapt tab absensi saya, lihat docs/critique-absensi-saya.md`.
2. Backend Laravel tidak wajib untuk melihat tab ini. Jalankan server tiruan (data contoh November–Desember 2026):
   ```bash
   PORT=8790 ROLE=user node docs/critique-mock-server.cjs
   ```
   Buka http://localhost:8790/ setelah mengisi `localStorage._auth = '{"token":"tok"}'` (di Playwright: `page.addInitScript`). Klik "‹" untuk melihat November. Pakai `ROLE=admin` untuk tampilan admin.
3. Setelah `resources/spa/` diubah: jalankan `npm run build:spa` dan naikkan `?v=` di `public/index.html` (lihat CLAUDE.md).
4. Setelah selesai, jalankan `/impeccable critique tab absensi saya` lagi untuk membandingkan skor.

File yang paling banyak terlibat: `resources/spa/table.js` (`renderPersonalTable`, `timeCell`), `resources/spa/app.css` (blok mobile ±baris 970–1060, `.status-*`, `.cell-*`), `public/index.html` (±baris 136–207), `resources/spa/face.js`, `resources/spa/picker.js`.

## Skor heuristik

| # | Heuristik | Skor | Masalah utama | Naik 1 poin jika |
|---|---|---|---|---|
| 1 | Status sistem terlihat | 2 | Label bulan berganti sebelum data datang; statistik lama tetap tampil saat gagal; hari ini tidak ditandai | F7, F17, F19, F21, F27 |
| 2 | Cocok dengan dunia nyata | 2 | Singkatan M/IM/IS/P/IST, durasi tanpa satuan, ½ hari berstatus "Hadir" | F4, F13, F14, F16, F34 |
| 3 | Kendali pengguna | 2 | Auto-scroll tiap dimuat, tidak ada "Bulan ini", tidak ada jalan ke koreksi | F3, F20, F26, F27 |
| 4 | Konsistensi | 2 | Merah dipakai untuk 4 arti; Status tidak mengikuti warna sel; legend tab Live salah | F4, F5, F6, F15 |
| 5 | Pencegahan error | 2 | Bulan tanpa data jadi 27 hari "Tidak Hadir"; tombol admin 21×15 px | F8, F18, F25 |
| 6 | Mengenali, bukan mengingat | 1 | Tidak ada legend/batas jam; Status hilang di HP | F1, F6, F13, F25, F36 |
| 7 | Fleksibilitas | 1 | Tidak ada lompat bulan, filter hari bermasalah, cari karyawan | F14, F27, F37 |
| 8 | Estetika minimalis | 2 | 22 chip "Hadir" menenggelamkan hari bermasalah | F28, F29, F30, F31 |
| 9 | Pemulihan error | 2 | Pesan error JSON mentah, tanpa coba lagi | F7, F8, F40 |
| 10 | Bantuan | 1 | Tidak ada legend; keterangan hanya lewat hover | F6, F14, F36 |

## Ringkasan penilaian

**Spesifisitas desain:** model datanya spesifik dan bagus (kalender lengkap, nama hari libur, keterangan sakit, sorotan di sel jam yang melanggar sesuai shift). Tampilannya generik template HR SaaS: kartu kaca yang naik saat hover, label kecil huruf besar, latar titik-titik, header bahasa Inggris "ABSENSI MONITOR". Halaman belum menjawab pertanyaan utama karyawan: **"Kemarin dihitung tidak? Saya telat atau tidak?"**

**Detector otomatis:**
- `public/index.html`: 34 temuan. `resources/spa`: 3 temuan.
- Relevan untuk tab ini:
  - kontras teks putih di tombol Absen Wajah 1.9–2.1:1 (mode terang)
  - badge "30 hari" 3.5:1
  - label statistik 10 px (7 px di HP)
  - header tabel 4.4:1
  - 100 sel jam/durasi 10 px di HP
  - baris libur 1.6:1 karena `opacity: .4`
  - `.cell-ist-incomplete` 2.2:1 di mode gelap
  - avatar 1.7:1 di mode gelap
  - glow berwarna di tombol Absen Wajah (mode gelap)
- Positif palsu: font Inter (hanya di modal dashboard) dan "ai-color-palette" (ungu di sini warna status).

**Yang sudah bagus (pertahankan):**
1. Kalender dengan alasan: Minggu, "Cuti Bersama", "Sakit (surat dokter)", "Pulang Awal" tampil di barisnya. Hitungan Tidak Hadir sudah mengecualikan hari berketerangan.
2. Sorotan tepat di sel yang melanggar (masuk telat, pulang awal, scan hilang pink), batasnya mengikuti shift.
3. Sheet Absen Wajah: tombol di area jempol, GPS dicari sambil kamera menyala, pesan error jelas, tombol "Coba Lagi".

## Masalah prioritas (kerjakan duluan)

1. **[F1 · P0] Kolom Status disembunyikan di HP** (`app.css:996`). Hari sakit, cuti bersama, dan tidak hadir tampil sama (deretan "—"); tombol koreksi admin ikut hilang. → Di bawah 640 px ganti tabel dengan daftar per hari: tanggal + chip status, lalu "Masuk 07:58 · Pulang 17:03", istirahat satu baris. *(`/impeccable adapt`)*
2. **[F2 · P1] Hari ini tampil merah "Tidak Hadir" sebelum karyawan absen** dan ikut dihitung alpha (`table.js:185-210`). → Hari ini tanpa scan: "Belum absen" netral, tidak dihitung. *(`/impeccable harden`)*
3. **[F4 + F5 · P1] Status dan warna bertentangan.** Telat, ½ hari, scan pulang hilang semuanya "Hadir"; merah = ½ hari/pulang awal/scan hilang/tidak hadir; ungu = istirahat tidak lengkap/sakit. → Status dari pelanggaran terburuk; satu warna satu arti + teks/ikon. *(`/impeccable colorize`, `/impeccable clarify`)*
4. **[F6 · P1] Tidak ada legend dan batas jam; legend tab Live salah** (pulang awal disebut biru padahal merah; "setelah 08:06" padahal 08:06 sudah telat). → Legend dari shift karyawan: "Terlambat ≥ 08:06 · ½ hari ≥ 08:30 · Pulang < 17:00"; perbaiki legend Live. *(`/impeccable clarify`)*
5. **[F8 + F7 · P1] Data kosong/gagal muat terlihat seperti absen.** Bulan tanpa data = 27 "Tidak Hadir"; saat gagal, label sudah bulan baru tapi statistik bulan lama, pesan error mentah. → Empty state "Belum ada data scan untuk Juli 2026"; ganti label/statistik hanya setelah sukses; pesan jelas + [Coba lagi]. *(`/impeccable harden`)*

## Red flag per persona

- **Wati (gudang, Android murah):** tidak bisa membedakan sakit vs absen (F1); "Tidak Hadir" palsu tiap pagi (F2); teks 7–10 px (F9); titik nyasar di pill telat (F12); scan wajah pertama tertahan unduhan 7.5 MB (F21); tidak ada "Ajukan koreksi" (F26).
- **Pak Hendra (admin HR):** tombol koreksi gerigi 21×15 px tanpa label (F25), hilang di HP (F1); pemilih karyawan tanpa cari (F37); 12 Nov berstatus "Hadir" sehingga tidak ketahuan bermasalah (F4); tidak ada filter hari bermasalah (F14).
- **Pembaca layar / low vision:** arti hanya lewat warna (F5); baris libur 1.6:1 (F10); tombol bulan dibaca "‹"/"›", tabel tanpa caption (F33); modal wajah tanpa `role="dialog"`/Esc (F20).
- **Pengguna satu tangan:** tombol Absen Wajah 24 px di pojok kanan atas dan tergulung keluar layar (F3, F23); target sentuh 28 px (F24).

## Pertanyaan arah desain (belum diputuskan)

- Tambah ringkasan "Hari ini / Kemarin" di atas ("Kemarin: Hadir, tepat waktu ✓"), atau pertahankan tabel saja?
- Hari normal dibuat tenang (tanpa chip "Hadir") supaya hanya hari bermasalah yang menonjol?
- Rancang dulu sebagai daftar HP, lalu tabel desktop diturunkan dari situ?

## Semua temuan

| ID | P | Heur. | Lokasi | Masalah | Perbaikan |
|---|---|---|---|---|---|
| F1 | P0 | 6,1 | `app.css:996-997`, HP | Kolom Status `display:none` di HP; sakit/libur/absen tampil sama; tombol admin hilang | <640 px: daftar per hari (tanggal + chip status, Masuk·Pulang, istirahat diringkas) |
| F2 | P1 | 1,4 | `table.js:185-192, 210` | Hari ini tanpa scan = merah "Tidak Hadir" + alpha++ | Hari ini tanpa row: "Belum absen" netral, tidak dihitung sampai lewat batas shift |
| F3 | P1 | 3 | `table.js:231` (`scrollIntoView`), header kaca | Tiap muat, nama/navigasi/Absen Wajah tergulung ke bawah header transparan | Jangan scroll window; ringkasan "Hari ini" di atas; header opak |
| F4 | P1 | 4,2 | `table.js:209` | Status "Hadir" untuk telat, ½ hari, scan pulang hilang | Status dari pelanggaran terburuk ("Terlambat 7 mnt", "½ Hari", "Scan pulang tidak ada") |
| F5 | P1 | 4 | `app.css:428, 437, 451, 464, 929-933` | Warna bentrok (merah 4 arti, ungu 2 arti); Libur teks hijau di latar biru | Satu skala: amber telat, violet ½ hari, rose+↓ pulang awal, garis putus+"?" scan hilang, merah absen, biru info izin/sakit, abu libur; selalu + ikon/kata |
| F6 | P1 | 6,10,4 | `index.html:136-205`; legend Live `233-250` | Tidak ada legend/batas jam; legend Live salah warna & kata | Legend dari shift terpilih; perbaiki legend Live |
| F7 | P1 | 9,1 | `table.js:142, 150` | Gagal fetch: label baru, statistik lama, error JSON mentah, tanpa retry | Ganti label/statistik hanya saat sukses (atau "—"); pesan ramah + [Coba lagi] |
| F8 | P1 | 5,9 | `table.js:185-192` | Bulan lampau tanpa data = 27 "Tidak Hadir" | Empty state; batasi navigasi ke data paling awal; tandai hari belum tersinkron |
| F9 | P1 | 8, a11y | `app.css:1042` (7 px), `1018`, `411`, `1026`, `1022` | Teks tak terbaca di HP | Label ≥12 px, jam 14–15 px `tabular-nums`; kurangi kolom, bukan ukuran huruf |
| F10 | P1 | a11y | `app.css:934` (`.td-weekend{opacity:.4}`) | Baris libur/akhir pekan 1.6–2.4:1 | Hapus opacity; tint netral + teks muted penuh |
| F11 | P2 | a11y | `app.css:932, 451, 933, 416, 428, 929`; `#btn-absen-wajah` | Kontras chip 2.3–4.1:1; putih di tombol hijau 1.9–3.8:1 | Teks chip lebih gelap (telat #92400E, absen #B91C1C, override #854D0E); override mode gelap; tombol #047857 |
| F12 | P2 | 8 | `app.css:979-986`, HP | Pill telat meluap kolom → titik nyasar "08:07." | Padding pill kecil atau teks tebal tanpa pill |
| F13 | P2 | 2,6 | `index.html:191-198`; `app.css:1000` | Header HP "T…", M/IM/IS/P/IST tanpa penjelasan | Istirahat satu baris "12:05–13:04 (59 mnt)", label Masuk/Pulang penuh, kolom tanggal lebih lebar |
| F14 | P2 | 2,1 | `index.html:162-179`; `table.js:185-192` | Angka statistik tidak menjumlah/menjelaskan; "Hari Kerja" = s.d. hari ini | "Hadir 22 / 24 hari kerja (s.d. hari ini)", kartu Izin/Sakit, "Terlambat 3 · ½ Hari 1"; kartu jadi filter |
| F15 | P2 | 4 | `table.js:52-57, 208` | Pulang Awal yang disetujui tetap merah | Jam netral + ✓ "disetujui" bila ada override |
| F16 | P2 | 2 | `table.js:196-198` | Durasi istirahat tanpa satuan | Tambah "mnt", tandai yang melebihi jatah |
| F17 | P2 | 1 | `table.js:136-143` | Saat loading label bulan baru di atas data lama | Skeleton/kosongkan + "Memuat November…" |
| F18 | P2 | 5,1 | `face.js:61-99, 115-130` | Tidak ada "akan dicatat sebagai…" dan cek lokasi di awal | Tampilkan "Lokasi: Kantor ✓ ±12 m" / "Di luar radius"; nonaktifkan tombol di luar radius |
| F19 | P2 | 1 | `face.js:144-146`; `utils.js:42` | Berhasil hanya toast 4 detik | Bukti di sheet: "Tercatat 16:58 · Kantor" + [Selesai]; sorot baris hari ini |
| F20 | P2 | 3, a11y | `face.js:24-35` | Modal tak bisa ditutup Esc/backdrop; tanpa dialog role/fokus | `role="dialog"`, `aria-modal`, fokus ke tombol, trap fokus, Esc, kembalikan fokus |
| F21 | P2 | 1 | `face.js:80-89` | Unduhan 7.5 MB pertama hanya "Memuat…" | Teks progres ("Mengunduh pengenal wajah… sekali saja") |
| F22 | P2 | 1,5 | `face.js:27-29` | Tanpa panduan oval/deteksi langsung | Oval panduan + "Wajah terdeteksi ✓" sebelum tombol aktif |
| F23 | P2 | persona | `index.html:145`; `app.css:1022` | Absen Wajah 107×24 px di pojok kanan atas, tergulung | ≥48 px di kartu "Hari ini" atau di atas bottom nav |
| F24 | P2 | a11y | `app.css:1027` | Target sentuh 28 px (navigasi bulan, ikon header) | Area sentuh ≥44×44 px |
| F25 | P1 | 6,5 | `table.js:213-217` | Tombol admin 21×15 px, ikon tanpa label, jarak 3 px | Satu tombol "Koreksi" berlabel per baris atau baris bisa diketuk → drawer |
| F26 | P2 | 3 | baris bermasalah | Tidak ada jalan ke Absensi Mandiri | "Ajukan koreksi" membuka Absensi Mandiri dengan tanggal terisi (aturan H-1) |
| F27 | P2 | 7,1 | `index.html:139-143`; `table.js:155-161` | Hari ini tak ditandai, tak ada "Bulan ini", navigasi tak terbatas | Sorot hari ini, chip "Bulan ini", ←/→, batas navigasi |
| F28 | P3 | 8 | `table.js:206` | 26 baris tanggal mendatang berisi "—" | Tampilkan s.d. hari ini + baris ringkas "26 hari berikutnya" |
| F29 | P3 | 8 | `table.js:209` | 22 chip "Hadir" berulang | Hari normal cukup ✓ halus / kosong |
| F30 | P3 | 8 | `table.js:232` (`p-badge`) | Badge "30 hari" tak bermakna | "s.d. 5 Des" / "3 hari perlu dicek" / hapus |
| F31 | P3 | 8 | `app.css:202-228, 80-90, 190-200` | Kartu non-interaktif naik/glow saat hover; blur berat di HP | Hapus efek, atau jadikan kartu filter (F14) |
| F32 | P3 | 8 | `app.css:14` | Angka jam tidak rata | `font-variant-numeric: tabular-nums` di `.td-time`, `.td-durasi`, `.stat-value` |
| F33 | P3 | a11y | `index.html:188-201, 140-142` | Tabel tanpa caption/scope; tombol "‹"/"›"; label bulan tak diumumkan | `<caption>`, `scope="col"`, `aria-label="Bulan sebelumnya"`, `aria-live="polite"` |
| F34 | P3 | 2,4 | `index.html:193-194` | "Scan Istirahat 1/2" istilah mesin | "Mulai istirahat / Selesai istirahat" |
| F35 | P3 | 2 | `index.html:33-34` | Header campur Inggris ("ABSENSI MONITOR", "Realtime Dashboard", "LIVE") | Bahasa Indonesia seluruhnya |
| F36 | P3 | 6 | `table.js:205-208`; `app.css:932-933` | Nama libur/keterangan terpotong, teks penuh hanya di hover | Chip boleh membungkus baris / ketuk untuk lihat penuh |
| F37 | P3 | 7 | `picker.js:25-33` | Pemilih karyawan tanpa cari & tanda terpilih; item terakhir tertutup bottom nav | Kolom cari, ✓ karyawan aktif, padding di atas nav |
| F38 | P3 | beban kognitif | `index.html:138-160` | Navigasi bulan sebelum identitas; aksi hari ini di antara kontrol bulan | Urutan: identitas → kartu "Hari ini" (status + Absen Wajah) → bulan + statistik → tabel |
| F39 | P3 | 5 | `face.js:132-140` | Daftar wajah langsung tersimpan tanpa pratinjau | Pratinjau foto + [Ulangi] / [Simpan] |
| F40 | P3 | 9 | `face.js:92` | Error mentah saat model gagal dimuat | "Pengenal wajah gagal dimuat. Periksa koneksi lalu coba lagi." + retry |
