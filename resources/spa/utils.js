import { icon } from './icons.js';

export const HARI        = ['Minggu','Senin','Selasa','Rabu','Kamis','Jumat','Sabtu'];
export const HARI_LABELS = ['Min','Sen','Sel','Rab','Kam','Jum','Sab'];

export function escHtml(str) {
  return String(str)
    .replace(/&/g,'&amp;')
    .replace(/</g,'&lt;')
    .replace(/>/g,'&gt;')
    .replace(/"/g,'&quot;');
}

export function formatTanggal(str) {
  if (!str) return '-';
  const d    = new Date(str + 'T00:00:00');
  const full = d.toLocaleDateString('id-ID', { day:'2-digit', month:'short', year:'numeric' });
  const hari = HARI_LABELS[d.getDay()];
  const tgl  = d.getDate();
  const bln  = d.toLocaleDateString('id-ID', { month:'short' });
  return `<span class="tgl-full">${full}</span><span class="tgl-short">${hari}, ${tgl} ${bln}</span><span class="tgl-m-date">${tgl}</span>`;
}

// Scan masuk sudah lewat batas setengah hari? Dibandingkan per menit, detik diabaikan:
// batas 08:30 → 08:30:59 masih dihitung Terlambat, 08:31 baru 1/2 Hari.
export function isSetengahHari(scanMasuk, batasSetengah) {
  if (!scanMasuk) return false;
  return scanMasuk.slice(0,5) > (batasSetengah || '08:30').slice(0,5);
}

// Status harian: pelanggaran terburuk menang. isToday mencegah alpha palsu sebelum absen.
export function deriveStatus(row, shift, { isToday = false } = {}) {
  if (row && row.catatan) return { key: 'catatan', text: row.catatan };
  if (row && row.override) {
    return { key: 'override', text: row.override.nama || (row.override.tipe === 'pulang_awal' ? 'Pulang Awal' : 'Ganti Shift') };
  }
  if (!row || !row.scan_masuk) return isToday ? { key: 'belum', text: 'Belum absen' } : { key: 'alpha', text: 'Tidak Hadir' };
  if (!isToday && !row.scan_pulang) return { key: 'missing-pulang', text: 'Pulang belum tercatat' };
  if (isSetengahHari(row.scan_masuk, shift && shift.batas_setengah_hari)) return { key: 'setengah', text: '½ Hari' };
  const pulangResmi = (shift && (shift.jam_pulang_resmi || shift.jam_pulang)) || '17:00';
  if (row.scan_pulang < pulangResmi + ':00') return { key: 'pulang-awal', text: 'Pulang awal' };
  const batas = shift && shift.batas_terlambat;
  if (batas && row.scan_masuk.slice(0, 5) >= batas.slice(0, 5)) {
    const toMin = t => (+t.slice(0, 2)) * 60 + (+t.slice(3, 5));
    const late = toMin(row.scan_masuk) - toMin(batas);
    return { key: 'telat', text: late > 0 ? `Terlambat ${late} mnt` : 'Terlambat' };
  }
  return { key: 'hadir', text: 'Hadir' };
}

export function fmtTime(val) {
  return `<span class="t-full">${val}</span><span class="t-short">${val.substring(0,5)}</span>`;
}

export function showToast(title, body) {
  const el = document.createElement('div');
  el.className = 'toast';
  el.innerHTML = `<div class="toast-title">${escHtml(title)}</div><div class="toast-body">${escHtml(body)}</div>`;
  document.getElementById('toast-container').appendChild(el);
  setTimeout(() => el.remove(), 4200);
}

export function setStatus(online) {
  const dot    = document.getElementById('live-dot');
  const status = document.getElementById('conn-status');
  if (online) {
    dot.className = 'live-dot';
    status.textContent = 'LIVE';
    status.style.color = 'var(--accent2)';
  } else {
    dot.className = 'live-dot offline';
    status.textContent = 'OFFLINE';
    status.style.color = 'var(--danger)';
  }
}

export function switchTab(id, btn) {
  document.querySelectorAll('.tab-content').forEach(t => t.classList.remove('active'));
  document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
  document.getElementById(id).classList.add('active');
  if (btn) btn.classList.add('active');
  document.querySelectorAll('.tab-btn').forEach(b => b.setAttribute('aria-selected', b.classList.contains('active') ? 'true' : 'false'));
}

export function switchStab(id, btn) {
  document.querySelectorAll('.stab-pane').forEach(p => p.classList.remove('active'));
  document.querySelectorAll('.stab-btn').forEach(b => b.classList.remove('active'));
  document.getElementById(id).classList.add('active');
  if (btn) btn.classList.add('active');
}

export function switchAdminStab(id, btn) {
  document.querySelectorAll('.admin-stab-pane').forEach(p => p.classList.remove('active'));
  document.querySelectorAll('.admin-stab-btn').forEach(b => b.classList.remove('active'));
  document.getElementById(id).classList.add('active');
  btn.classList.add('active');
}

export function applyTheme(dark) {
  document.documentElement.setAttribute('data-theme', dark ? 'dark' : '');
  const label = dark ? 'Mode terang' : 'Mode gelap';
  const btn = document.getElementById('theme-btn');
  // Label hanya tampil di menu ☰ (HP); di desktop tombol tetap ikon saja.
  btn.innerHTML = (dark ? icon('sun') : icon('moon')) + `<span class="hb-label">${label}</span>`;
  btn.setAttribute('aria-label', label);
}

export function toggleTheme() {
  const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
  const next = !isDark;
  localStorage.setItem('theme', next ? 'dark' : 'light');
  applyTheme(next);
}

export function initClock() {
  setInterval(() => {
    document.getElementById('clock').textContent = new Date().toLocaleTimeString('id-ID', {hour:'2-digit',minute:'2-digit'});
  }, 1000);
  document.getElementById('clock').textContent = new Date().toLocaleTimeString('id-ID', {hour:'2-digit',minute:'2-digit'});
  document.getElementById('tanggal-hari-ini').textContent =
    new Date().toLocaleDateString('id-ID', { weekday:'long', year:'numeric', month:'long', day:'numeric' });
  applyTheme(localStorage.getItem('theme') === 'dark');
}

// Foto bulat bila ada, else huruf pertama nama. Dipakai picker + modal akun.
export function renderAvatar(el, nama, foto) {
  if (!el) return;
  el.textContent = '';
  if (foto) {
    const img = document.createElement('img');
    img.alt = '';
    img.src = foto;
    img.onerror = () => { el.textContent = (nama || '?')[0].toUpperCase(); };
    el.appendChild(img);
  } else {
    el.textContent = (nama || '?')[0].toUpperCase();
  }
}
