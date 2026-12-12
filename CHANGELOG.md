# Changelog

## 2026-12-12
- Absen wajah: auto-scan. Karyawan yang sudah mendaftar wajah tidak perlu menekan "Absen Sekarang"; setelah kamera siap dan satu wajah terbaca stabil (3 deteksi berturut-turut), absen terkirim sendiri. Berhenti setelah 40 detik atau 2 percobaan kirim gagal, lalu tombol manual tetap tersedia. Pendaftaran wajah tetap manual. Tidak ada perubahan server.
- Absen wajah: server menolak scan ganda. PIN yang sudah absen wajah dalam 60 detik terakhir mendapat 409 "Absen sudah tercatat N detik lalu" (mencegah dobel dari auto-scan + tombol atau ketuk dua kali).
