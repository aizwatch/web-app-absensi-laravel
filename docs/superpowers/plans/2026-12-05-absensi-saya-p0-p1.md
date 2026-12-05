# Tab "Absensi Saya" — Perbaikan P0 + P1

> **For agentic workers:** REQUIRED SUB-SKILL: gunakan `superpowers:subagent-driven-development` (disarankan) atau `superpowers:executing-plans` untuk mengeksekusi rencana ini task demi task. Langkah memakai checkbox (`- [ ]`).

**Goal:** Menutup 11 temuan P0/P1 pada `docs/critique-absensi-saya.md` tanpa mengubah backend dan tanpa menambah dependency.

**Architecture:** Satu renderer (`renderPersonalTable`) tetap jadi sumber markup. Status dipusatkan di fungsi murni `deriveStatus()`; warna status dipasang lewat class CSS. Di bawah 640 px tabel yang sama berubah jadi kartu per hari lewat CSS (tanpa markup kedua). `loadPersonalAbsensi` memegang state muat/gagal/kosong dan baru mengganti label bulan setelah sukses.

**Tech Stack:** Vanilla JS ES module, Vite (`npm run build:spa`), CSS di `resources/spa/app.css`, mock server `docs/critique-mock-server.cjs`, Node `--test` untuk helper murni.

**Spec:** `docs/critique-absensi-saya.md`

## Global Constraints

- API tidak berubah. Bentuk respons tetap `{success, message?, data?}`.
- Tidak ada dependency baru, tidak ada endpoint baru, tidak ada perubahan Laravel.
- Semua data dari server masuk `innerHTML` lewat `escHtml()`.
- "Hari ini" selalu `new Date().toLocaleDateString('sv-SE')`, jangan `toISOString()` (CLAUDE.md).
- Zona waktu Asia/Jakarta. Teks UI bahasa Indonesia.
- Setelah `resources/spa/` berubah: `npm run build:spa` lalu naikkan `?v=` untuk `app.css` dan `app.js` di `public/index.html` (sekarang 25 dan 26).
- Struktur tabel desktop tidak berubah; layout kartu hanya di `max-width: 640px`.
- Jangan sentuh `filter.js`, `admin.js`, `settings.js`: temuan di file itu tidak termasuk P0/P1.

## Review Focus

1. Hari ini tanpa scan, jam berapa pun → status "Belum absen", tidak menambah alpha dan tidak menambah "Hari Kerja".
2. Bulan tanpa satu pun baris → empty state; tidak boleh jadi 25–31 baris "Tidak Hadir".
3. Pindah bulan lalu fetch gagal → label bulan dan statistik tetap milik bulan sebelumnya; "Coba lagi" memuat bulan yang sedang dipilih.
4. Baris dengan `catatan` (sakit/izin) atau `override` yang disetujui tidak dihitung alpha dan menang atas status pelanggaran.
5. Batas jam: 08:06 dihitung terlambat, 08:30 masih terlambat, 08:31 baru ½ hari (perilaku `isSetengahHari` yang sudah ada).

---

### Task 1: Model status tunggal (F2, F4, F5, F10, F15)

**Files:**
- Modify: `resources/spa/utils.js:26-32` (tambah `deriveStatus` di dekat `isSetengahHari`)
- Modify: `resources/spa/table.js:183-237` (`renderPersonalTable`)
- Modify: `resources/spa/app.css:414-466, 925-936`
- Create: `resources/spa/utils.test.js`

**Interfaces:**
- Produces: `deriveStatus(row, shift, { isToday } = {}) -> { key, text }`
- `key` ∈ `hadir | telat | setengah | missing-pulang | alpha | belum | catatan | override`
- `text` siap render: `Hadir`, `Terlambat N mnt` (atau `Terlambat` bila 0 menit), `½ Hari`, `Pulang belum tercatat`, `Tidak Hadir`, `Belum absen`, isi `row.catatan`, `row.override.nama` (fallback `Pulang Awal` / `Ganti Shift`).
- Precedence: `catatan` → `override` → (`!scan_masuk`: `belum` bila `isToday`, selain itu `alpha`) → (`!isToday && !scan_pulang`: `missing-pulang`) → `setengah` bila `isSetengahHari(scan_masuk, batas_setengah_hari)` → `telat` bila `scan_masuk.slice(0,5) >= batas_terlambat.slice(0,5)` → `hadir`.

- [ ] **Step 1: Tulis test yang gagal** — `resources/spa/utils.test.js`:

```js
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { deriveStatus } from './utils.js';

const shift = { batas_terlambat: '08:06', batas_setengah_hari: '08:30', jam_pulang_resmi: '17:00' };
const row = (over = {}) => ({ scan_masuk: '07:58:00', scan_pulang: '17:03:00', ...over });
const key = (r, opts = {}) => deriveStatus(r, shift, opts).key;

test('hari ini tanpa scan = belum', () => assert.equal(key(null, { isToday: true }), 'belum'));
test('hari lampau tanpa scan = alpha', () => assert.equal(key(null), 'alpha'));
test('catatan menang atas alpha', () => assert.equal(key({ catatan: 'Sakit (surat dokter)' }), 'catatan'));
test('override menang atas hadir', () => assert.equal(key(row({ override: { nama: 'Pulang Awal' } })), 'override'));
test('08:06 tepat = telat', () => assert.equal(key(row({ scan_masuk: '08:06:00' })), 'telat'));
test('08:30 masih telat', () => assert.equal(key(row({ scan_masuk: '08:30:00' })), 'telat'));
test('08:31 = setengah', () => assert.equal(key(row({ scan_masuk: '08:31:00' })), 'setengah'));
test('tanpa scan pulang (hari lampau) = missing-pulang', () => assert.equal(key(row({ scan_pulang: null })), 'missing-pulang'));
test('hari ini tanpa scan pulang = hadir', () => assert.equal(key(row({ scan_pulang: null }), { isToday: true }), 'hadir'));
test('normal = hadir', () => assert.equal(key(row()), 'hadir'));
```

- [ ] **Step 2: Jalankan, pastikan gagal**

Run: `node --test resources/spa/utils.test.js`
Expected: FAIL, `deriveStatus is not a function` / `does not provide an export named`.

- [ ] **Step 3: Implementasi `deriveStatus` di `utils.js`** — pakai `isSetengahHari` yang sudah ada; hitung menit telat dari `slice(0,5)`. Tidak ada I/O, tidak menyentuh `state`/DOM.

- [ ] **Step 4: Jalankan test, pastikan lulus**

Run: `node --test resources/spa/utils.test.js`
Expected: `# pass 10`.

- [ ] **Step 5: Pakai di `renderPersonalTable`** — ganti rantai `statusHtml` (`table.js:205-212`). Struktur tetap: `isWeekend` → `Libur`, `isHoliday` → nama libur, `isFuture` → `—`; sisanya `const s = deriveStatus(row, shift, { isToday }); statusHtml = <span class="td-status status-${s.key}" title="${escHtml(s.text)}">${icon(...)} ${escHtml(s.text)}</span>`. Ikon per key (semua sudah ada di `icons.js`): `check-circle` hadir, `clock` telat, `alert-triangle` setengah, `x-circle` missing-pulang, `x` alpha, `file-text` catatan, `check-circle` override, `clock` belum. Pertahankan `title` untuk teks `catatan` panjang.

- [ ] **Step 6: Perbaiki hitungan alpha (`table.js:191-201`)** — `totalKerja++` dan `alpha++` hanya untuk hari kerja yang sudah lewat (`!isFuture`) dan bukan hari ini tanpa scan. Hari ini yang sudah punya `scan_masuk` tetap dihitung hadir/telat. Ganti kondisi menjadi:

```js
const countsToday = isToday && row && row.scan_masuk;
if (!isWeekend && !isHoliday && !isFuture && (!isToday || countsToday)) { ... }
```

- [ ] **Step 7: CSS status (`app.css:925-936`)** — hapus `.td-weekend { opacity: 0.4; }`, ganti `color: var(--text-muted)`. Definisikan tone (teks/latar, terang + gelap):

| key | terang | gelap |
|---|---|---|
| `hadir` | `var(--text-muted)` / `var(--surface2)` | sama |
| `belum` | `var(--text-muted)` / transparan, border putus `var(--border)` | sama |
| `telat` | `#92400E` / `rgba(217,119,6,.14)` | `#FCD34D` / `rgba(245,158,11,.18)` |
| `setengah` | `#6D28D9` / `rgba(139,92,246,.14)` | `#C4B5FD` / `rgba(167,139,250,.18)` |
| `missing-pulang` | `#BE123C` / `rgba(244,63,94,.10)`, border putus | `#FDA4AF` |
| `alpha` | `#B91C1C` / `rgba(220,38,38,.12)` | `#FCA5A5` / `rgba(248,113,113,.15)` |
| `catatan` | `#1D4ED8` / `rgba(37,99,235,.12)` | `#93C5FD` |
| `override` | `#047857` / `rgba(4,120,87,.10)` | `#6EE7B7` |

Selaras dengan sel: `.cell-very-late` jadi violet (setengah), `.cell-early` dan `.cell-ist-incomplete` jadi rose, `.cell-missing` diberi `outline: 1px dashed` rose. Hapus warna ungu lama untuk `cell-ist-incomplete`.

- [ ] **Step 8: Commit** — `git add resources/spa/utils.js resources/spa/utils.test.js resources/spa/table.js resources/spa/app.css && git commit -m "feat(absensi-saya): status dari pelanggaran terburuk, hari ini netral"`

---

### Task 2: Kartu per hari di HP + skala huruf (F1, F3, F9, F12, F13)

**Files:**
- Modify: `resources/spa/app.css:977-1073` (blok `@media (max-width: 640px)`)
- Modify: `resources/spa/table.js:213-231` (`data-label` istirahat, hapus auto-scroll)
- Modify: `resources/spa/table.js:231` dan CSS `header`

**Interfaces:**
- Consumes: markup yang sama; `data-label` dipakai `::before`, jadi ubah hanya atributnya: `Scan Istirahat 1` → `Ist`, `Scan Istirahat 2` → `Kembali`, `Durasi Istirahat` → `""`.

- [ ] **Step 1: Ubah `data-label`** di tiga `<td>` istirahat/durasi pada `renderPersonalTable`, dan hapus `todayRow.scrollIntoView(...)` (baris 231) beserta blok `const todayRow = ...`.

- [ ] **Step 2: CSS kartu** — di dalam `@media (max-width: 640px)`, tambahkan (dan hapus aturan lama yang menyembunyikan status: `#tab-personal .th-status, #tab-personal td:nth-child(8) { display: none; }`):

```css
#tab-personal thead { position:absolute; width:1px; height:1px; overflow:hidden; clip-path:inset(50%); }
#tab-personal table { min-width:0; }
#tab-personal tbody, #tab-personal tr, #tab-personal td { display:block; }
#tab-personal tr { display:flex; flex-wrap:wrap; align-items:baseline; gap:2px 10px;
  padding:9px 12px; border-bottom:1px solid var(--border); }
#tab-personal td { padding:0; font-size:14px; white-space:normal; overflow:visible; }
#tab-personal td:nth-child(1) { order:1; font-size:13px; font-weight:600; }
#tab-personal td:nth-child(2) { display:none; }          /* hari sudah ada di tanggal */
#tab-personal td:nth-child(8) { order:2; margin-left:auto; text-align:right; }
#tab-personal td:nth-child(3) { order:3; }
#tab-personal td:nth-child(4) { order:4; }
#tab-personal td:nth-child(5) { order:5; }
#tab-personal td:nth-child(6) { order:6; }
#tab-personal td:nth-child(7) { order:7; }
#tab-personal td:nth-child(n+3):nth-child(-n+6)::before { content:attr(data-label) " "; font-size:12px; color:var(--text-muted); }
#tab-personal td:nth-child(7)::after { content:" mnt"; font-size:12px; color:var(--text-muted); }
#tab-personal .td-time, #tab-personal .td-durasi { font-size:14px; font-variant-numeric:tabular-nums; }
#tab-personal .cell-late, #tab-personal .cell-very-late, #tab-personal .cell-early,
#tab-personal .cell-ist-incomplete { padding:1px 5px; }
#tab-personal .td-status { font-size:12px; }
#tab-personal .tgl-full, #tab-personal .tgl-m-date { display:none; }
#tab-personal .tgl-short { display:inline; }              /* "Kam, 5 Des" */
#tab-personal .stat-label { font-size:12px; letter-spacing:0; white-space:normal; }
#tab-personal .stat-value { font-size:16px; }
#tab-personal .personal-name { font-size:16px; }
#tab-personal .personal-meta { font-size:12px; }
#tab-personal .table-title, #tab-personal .total-badge { font-size:12px; }
#tab-personal tr[data-today] { background:var(--accent-glow); box-shadow:inset 3px 0 0 var(--accent); }
```

- [ ] **Step 3: Header opak (F3)** — `header { background: var(--bg); backdrop-filter: none; -webkit-backdrop-filter: none; }` di blok mobile (konten tidak lagi tembus di bawah header sticky).

- [ ] **Step 4: Verifikasi cepat 360 px** — build, buka mock server, pastikan: tidak ada scroll horizontal, status tampil, tanggal berbentuk "Kam, 5 Des", satu baris waktu membungkus wajar, tombol/aksi tidak terpotong.

- [ ] **Step 5: Commit** — `git commit -am "feat(absensi-saya): kartu per hari di layar <640px"`

---

### Task 3: Legend dari shift (F6)

**Files:**
- Modify: `public/index.html:169-186` (setelah `.personal-stats`)
- Modify: `public/index.html:230-250` (legend Live)
- Modify: `resources/spa/table.js` (`renderPersonalTable`, helper `renderPersonalLegend`)

**Interfaces:**
- `renderPersonalLegend(shift)` tanpa return; menulis ke `#personal-legend`. Dipanggil di awal `renderPersonalTable`, termasuk saat data kosong.

- [ ] **Step 1: Tambah shell** di tab personal, tepat setelah `.personal-stats`:
```html
<div class="legend" id="personal-legend"></div>
```

- [ ] **Step 2: Isi legend** — empat item dot+teks dari shift terpilih:
`Hadir` (abu), `Terlambat ≥ {batas_terlambat}` (amber), `½ hari ≥ {batas_setengah_hari}` (violet), `Pulang < {jam_pulang_resmi || jam_pulang}` (rose). Bila `shift` null, tampilkan tiga item pertama dengan batas default `08:06` / `08:30`.

- [ ] **Step 3: Betulkan legend Live** — teks `Terlambat (setelah 08:06)` → `Terlambat ≥ 08:06`; `Sangat Terlambat (lebih dari 08:30)` → `½ hari ≥ 08:30` dengan dot violet; `Pulang awal` dot jadi rose; `Istirahat tidak lengkap (1x scan)` dot jadi rose bergaris putus.

- [ ] **Step 4: Verifikasi** — desktop dan 360 px; legend tidak mendorong tabel keluar layar; bulan tanpa data tetap menampilkan legend.

- [ ] **Step 5: Commit** — `git commit -am "feat(absensi-saya): legend batas jam dari shift"`

---

### Task 4: State muat, gagal, dan kosong (F7, F8, F17)

**Files:**
- Modify: `resources/spa/table.js:132-155` (`loadPersonalAbsensi`), `renderPersonalTable`
- Modify: `resources/spa/main.js:105` (expose `loadPersonalAbsensi`)
- Modify: `resources/spa/state.js:11` (`currentMonth`)

- [ ] **Step 1: Loading** — isi overlay: `<div class="spinner"></div><div class="loading-text">Memuat ${escHtml(label)}…</div>` (tambah `.loading-text { font-size:12px; color:var(--text-muted); margin-top:8px; text-align:center }`).

- [ ] **Step 2: Label hanya saat sukses** — hapus dua baris `p-month-label` / `p-table-month` sebelum `fetch`. Setelah `json.success` benar, baru set `p-month-label`, `p-table-month`, dan `p-badge`. Cek `res.ok` dan `json.success`; jika gagal, lempar.

- [ ] **Step 3: Error + retry** — di `catch`, jangan ganti label/statistik; isi tbody:
```html
<tr><td colspan="8"><div class="empty-state">
  <div class="empty-text">Data gagal dimuat. Periksa koneksi lalu coba lagi.</div>
  <button class="btn btn-ghost" style="margin-top:12px" onclick="loadPersonalAbsensi()">Coba lagi</button>
</div></td></tr>
```
Tambah `loadPersonalAbsensi` ke `Object.assign(window, {...})` di `main.js` dekat `changeMonth`.

- [ ] **Step 4: Empty state** — di awal `renderPersonalTable`: `if (!data.length) { tbody.innerHTML = <row colspan=8 empty-state "Belum ada data scan untuk {bulan}">; ps-* = '—'; p-badge.textContent = '0 hari'; return; }`. Jangan render grid 30 hari. Hitung nama bulan dari `state.currentMonth` dengan `new Date(y, m-1, 1).toLocaleDateString('id-ID', {month:'long', year:'numeric'})`.

- [ ] **Step 5: Timezone** — `state.js`: `currentMonth: new Date().toLocaleDateString('sv-SE').slice(0, 7)`.

- [ ] **Step 6: Verifikasi** — mock: pindah ke `2026-10` (kosong) → empty state, statistik `—`; hentikan server lalu klik bulan → pesan ramah + label/statistik lama utuh; hidupkan server → "Coba lagi" memuat bulan itu.

- [ ] **Step 7: Commit** — `git commit -am "fix(absensi-saya): state muat, gagal, dan bulan kosong"`

---

### Task 5: Kontrol koreksi admin (F25)

**Files:**
- Modify: `resources/spa/table.js:213-217` (`adminBtns`)
- Modify: `resources/spa/app.css` (dekat `.btn-icon` / blok mobile)

- [ ] **Step 1: Ganti dua tombol ikon 21×15** dengan dua tombol berlabel, handler tetap:
```html
<span class="row-actions">
  <button class="btn btn-ghost btn-xs" onclick="openInjectModal(...)">Koreksi</button>
  <button class="btn btn-ghost btn-xs" onclick="openRowHistory(...)">Riwayat</button>
</span>
```

- [ ] **Step 2: CSS** — `.row-actions { display:inline-flex; gap:6px; margin-left:6px; vertical-align:middle }`; `.btn-xs { font-size:12px; padding:4px 8px; min-height:32px; }`; di mobile `#tab-personal .btn-xs { min-height:44px; padding:8px 10px; }`.

- [ ] **Step 3: Verifikasi** — `ROLE=admin` pada mock server, desktop dan 360 px: dua tombol terbaca, tidak tumpang tindih, keduanya membuka modal yang benar; baris non-admin tidak berubah.

- [ ] **Step 4: Commit** — `git commit -am "fix(absensi-saya): tombol koreksi berlabel dan target sentuh besar"`

---

### Task 6: Build, cache-buster, verifikasi visual

**Files:**
- Modify: `public/index.html:24, 1309`

- [ ] **Step 1: Build** — `npm run build:spa` (harus sukses tanpa error Vite).

- [ ] **Step 2: Cache-buster** — `app.css?v=25` → `?v=27`, `app.js?v=26` → `?v=27`.

- [ ] **Step 3: Jalankan mock** — `PORT=8790 ROLE=user node docs/critique-mock-server.cjs` (background).

- [ ] **Step 4: Browser** — buka `http://localhost:8790/`, set `localStorage._auth='{"token":"tok"}'` lalu reload. Periksa 360×740 dan 1440×900, tema terang dan gelap, November dan Desember:
  - F1 status terlihat di HP; F2 hari ini (5 Des punya scan 07:57 → Hadir); F4 Nov 16 `08:35` = ½ Hari, Nov 12 = Pulang belum tercatat, Nov 21 = Pulang Awal netral; F5 satu warna satu arti; F6 legend sesuai 08:06/08:30/17:00; F9 label ≥12 px dan jam 14 px; F10 baris libur terbaca; F3 tanpa auto-scroll dan header opak.
  - Uji "Belum absen": komentari sementara baris `2026-12-05` di mock server, reload, pastikan status netral dan alpha/statistik tidak bertambah, lalu kembalikan baris itu.
- [ ] **Step 5: Admin** — ulangi dengan `ROLE=admin` untuk F25.

- [ ] **Step 6: Kontras** — jalankan pemeriksa kontras untuk pasangan teks/latar baru (hadir, telat, setengah, missing-pulang, alpha, catatan, override) di terang dan gelap; target ≥4.5:1 teks normal.

- [ ] **Step 7: Hentikan mock**, lalu commit — `git add public/index.html && git commit -m "chore: bump cache-buster SPA"`.

## Di luar cakupan

- P2/P3 (F11–F40) tidak dikerjakan di rencana ini; F11 kontras dan F24 target sentuh hanya disentuh bila tersentuh langsung oleh perubahan di atas.
- "Batasi navigasi ke data paling awal" (F8) butuh endpoint baru → ditunda.
- "Tandai hari belum tersinkron" (F8) butuh metadata sinkron → ditunda.
- Ringkasan "Hari ini/Kemarin", drawer baris, dan pencarian karyawan (F37) tetap ditunda sesuai keputusan: desktop table + kartu mobile dulu.
