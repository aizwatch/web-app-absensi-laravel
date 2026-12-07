// Server tiruan untuk melihat tab "Absensi Saya" tanpa backend Laravel: file statis public/ + /api palsu.
// Pakai: PORT=8790 ROLE=user node docs/critique-mock-server.cjs   (ROLE=admin untuk tampilan admin)
const http = require('http'), fs = require('fs'), path = require('path');
const ROOT = path.join(__dirname, '..', 'public');
const PORT = +process.env.PORT || 8790;
const ROLE = process.env.ROLE || 'user';
const shift = { id: 'normal', nama: 'Normal', jam_masuk: '08:00', batas_terlambat: '08:06', batas_setengah_hari: '08:30',
  jam_pulang: '16:50', jam_pulang_resmi: '17:00', ist_window_dari: '09:45', ist_window_sampai: '16:10', hari_kerja: [1,2,3,4,5,6] };
const r = (tanggal, m, i1, i2, p, extra = {}) => {
  const toMin = t => t ? (+t.slice(0,2))*60 + (+t.slice(3,5)) : null;
  const dur = i1 && i2 ? toMin(i2) - toMin(i1) : null;
  return { tanggal, pin: 7, nama: 'Budi Santoso', scan_masuk: m && m+':00', scan_istirahat1: i1 && i1+':00', scan_istirahat2: i2 && i2+':00',
    scan_pulang: p && p+':00', durasi_istirahat: dur, has_ist_window: true, catatan: null, override: null, ...extra };
};
const months = {
  '2026-11': [
    r('2026-11-02','07:58','12:05','13:04','17:03'), r('2026-11-03','08:02','12:10','13:12','17:05'),
    r('2026-11-04','08:07','12:00','13:01','17:01'), r('2026-11-05','07:55','12:02','13:00','16:45'),
    r('2026-11-06','08:01','12:15','13:20','17:02'), r('2026-11-07','08:00','12:00','13:00','17:00'),
    r('2026-11-09','07:54','13:10','14:11','17:02'), r('2026-11-10','08:05','13:00','14:03','17:02'),
    r('2026-11-11','08:01','13:05','14:05','17:01'), r('2026-11-12','07:56','12:08',null,null),
    r('2026-11-13','08:06','13:02','14:03','17:02'), r('2026-11-14','08:00','13:10','14:10','17:02'),
    r('2026-11-16','08:35','12:30','13:30','17:04'), r('2026-11-17',null,null,null,null,{catatan:'Sakit (surat dokter)'}),
    r('2026-11-18','07:59','12:01','13:45','17:00'),
    r('2026-11-20','08:03','12:00','13:00','17:10'), r('2026-11-21','08:00','12:04','13:02','15:00',{override:{tipe:'pulang_awal',nama:'Pulang Awal'}}),
    r('2026-11-23','07:57','12:02','13:03','17:01'), r('2026-11-24','08:12','12:00','13:00','17:02'),
    r('2026-11-26','07:58','12:05','13:05','17:06'),
    r('2026-11-27','08:01','12:00','13:00','17:01'), r('2026-11-28','08:02','12:03','13:04','17:00'),
    r('2026-11-30','07:59','12:00','13:00','17:00'),
  ],
  '2026-12': [
    r('2026-12-01','08:00','12:00','13:00','17:00'), r('2026-12-02','08:09','12:05','13:05','17:01'),
    r('2026-12-03','07:58','12:00','13:02','17:03'), r('2026-12-04','08:01','12:10','13:08','17:00'),
    r('2026-12-05','07:57',null,null,null),
  ],
};
const api = (u) => {
  const p = u.pathname;
  if (p === '/api/auth/me') return { name: ROLE === 'admin' ? 'Admin HR' : 'Budi Santoso', username: '7', role: ROLE, pegawai_pin: '7', _source: 'pegawai', must_change_password: false };
  if (p === '/api/settings') return { shifts: [shift], employee_shifts: { '7': 'normal' }, holidays: [{ tanggal: '2026-11-19', nama: 'Cuti Bersama' }],
    daily_overrides: [], departments: ['Gudang', 'Admin'], face_scan: { pins: ['7'], locations: [{ nama: 'Kantor', lat: -6.2, lng: 106.8166, radius_m: 50 }], threshold: 0.5 } };
  if (p === '/api/pegawai') return [{ pin: 7, nama: 'Budi Santoso', status: 1, departemen: 'Gudang' }, { pin: 8, nama: 'Sari Dewi', status: 1, departemen: 'Admin' }];
  if (p === '/api/face/status') return { enabled: true, enrolled: true };
  if (p === '/api/face/enrolled') return ['7'];
  if (p.startsWith('/api/absensi/karyawan/')) return months[u.searchParams.get('bulan')] || [];
  return [];
};
const types = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.svg': 'image/svg+xml', '.png': 'image/png', '.jpg': 'image/jpeg', '.webp': 'image/webp', '.woff2': 'font/woff2', '.bin': 'application/octet-stream' };
http.createServer((req, res) => {
  const u = new URL(req.url, 'http://x');
  if (u.pathname.startsWith('/api/')) { res.writeHead(200, { 'content-type': 'application/json' }); return res.end(JSON.stringify({ success: true, data: api(u) })); }
  let f = path.join(ROOT, decodeURIComponent(u.pathname));
  if (!f.startsWith(ROOT)) { res.writeHead(403); return res.end(); }
  if (!fs.existsSync(f) || fs.statSync(f).isDirectory()) f = path.join(ROOT, 'index.html');
  if (f.endsWith('index.html') && u.searchParams.get('demo') === '1') {
    const seed = `<script>localStorage.setItem('_auth',JSON.stringify({token:'mock',user:{}}));</script>`;
    res.writeHead(200, { 'content-type': 'text/html; charset=utf-8' });
    return res.end(fs.readFileSync(f, 'utf8').replace('</head>', seed + '</head>'));
  }
  res.writeHead(200, { 'content-type': types[path.extname(f)] || 'application/octet-stream' });
  fs.createReadStream(f).pipe(res);
}).listen(PORT, () => console.log('mock on ' + PORT + ' role=' + ROLE));
