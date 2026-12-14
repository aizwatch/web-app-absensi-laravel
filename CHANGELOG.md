# Changelog

## 2026-12-14
- Absensi mandiri: batas pengisian karyawan jadi 2 hari kerja setelah kejadian (sebelumnya H+1 kalender). Hari kerja mengikuti shift karyawan dan daftar Hari Libur
- Absensi mandiri: admin bisa mengisi atas nama karyawan (maks. 31 hari ke belakang, langsung disetujui, lampiran opsional, catatan wajib, tetap memotong kuota Lupa)
- Absensi mandiri: admin bisa mengedit pengajuan pending dan disetujui, termasuk lampiran, dengan jejak nilai lama. Tombol "Edit" lama (membatalkan persetujuan) kini bernama "Batalkan"
- Perbaikan: membatalkan atau mengedit Ganti Shift tidak lagi ikut menghapus override ganti shift buatan admin untuk banyak orang
- Perbaikan: tombol Setuju memeriksa ulang kuota Lupa, sehingga beberapa pengajuan pending tidak bisa melewati batas 3
- Perbaikan: jendela "Pilih Karyawan" di Override Harian tidak bisa diklik (berada di luar modal Menu Admin sehingga ikut dikunci)
- Deploy perlu `php artisan migrate` (kolom `diisi_oleh` dan `riwayat_edit`)

## 2026-12-12
- Absen wajah: auto-scan. Karyawan yang sudah mendaftar wajah tidak perlu menekan "Absen Sekarang"; setelah kamera siap dan satu wajah terbaca stabil (3 deteksi berturut-turut), absen terkirim sendiri. Berhenti setelah 40 detik atau 2 percobaan kirim gagal, lalu tombol manual tetap tersedia. Pendaftaran wajah tetap manual. Tidak ada perubahan server.
- Absen wajah: server menolak scan ganda. PIN yang sudah absen wajah dalam 60 detik terakhir mendapat 409 "Absen sudah tercatat N detik lalu" (mencegah dobel dari auto-scan + tombol atau ketuk dua kali).
- Absen wajah: perbaiki auto-scan yang selalu gagal ("Wajah belum terbaca otomatis"). Hasil deteksi tanpa landmark tidak punya `.detection`, sehingga loop error di putaran pertama. Error loop kini tampil di console.
