// ── ABSEN WAJAH (face scan + GPS) — pilot, whitelist di settings.face_scan.pins ──
// Library face-api (~1 MB) + model (~6.5 MB, /models/face) baru dimuat saat kamera dibuka.
import { state } from './state.js';
import { escHtml, showToast } from './utils.js';
import { authHeaders } from './auth.js';
import { loadPersonalAbsensi } from './table.js';

let faceStatus = { enabled: false, enrolled: false };
let faceapi = null;
let stream = null;
let gpsPromise = null;

// ─────────────── KARYAWAN ───────────────

export async function initFaceScan() {
  const btn = document.getElementById('btn-absen-wajah');
  try {
    const res = await fetch('/api/face/status', { headers: authHeaders() });
    faceStatus = (await res.json()).data || faceStatus;
  } catch (e) { faceStatus = { enabled: false, enrolled: false }; }
  if (btn) btn.style.display = faceStatus.enabled ? '' : 'none';
}

function ensureModal() {
  if (document.getElementById('modal-face')) return;
  document.body.insertAdjacentHTML('beforeend', `
  <div class="modal-overlay" id="modal-face">
    <div class="modal-box" style="max-width:420px">
      <div class="modal-title"><span id="face-title">Absen Wajah</span><button class="modal-close" onclick="closeFaceScan()" aria-label="Tutup">×</button></div>
      <div style="position:relative;background:#000;border-radius:10px;overflow:hidden;aspect-ratio:3/4">
        <video id="face-video" autoplay playsinline muted style="width:100%;height:100%;object-fit:cover;transform:scaleX(-1)"></video>
      </div>
      <p id="face-msg" class="hint" style="margin:12px 0;min-height:2.6em" aria-live="polite"></p>
      <button class="btn btn-primary" id="face-btn" style="width:100%" onclick="captureFace()" disabled>Memuat…</button>
    </div>
  </div>`);
}

function msg(text, isErr) {
  const el = document.getElementById('face-msg');
  el.textContent = text;
  el.style.color = isErr ? 'var(--danger)' : '';
}

function setBtn(label, enabled) {
  const b = document.getElementById('face-btn');
  b.textContent = label;
  b.disabled = !enabled;
}

const readyLabel = () => faceStatus.enrolled ? 'Absen Sekarang' : 'Daftarkan Wajah Saya';

function getGps() {
  return new Promise((resolve, reject) => {
    if (!navigator.geolocation) return reject(new Error('Browser tidak mendukung GPS'));
    navigator.geolocation.getCurrentPosition(
      p => resolve(p.coords),
      e => reject(new Error(e.code === 1 ? 'Izin lokasi ditolak. Aktifkan lokasi untuk situs ini.' : 'Lokasi tidak bisa didapat. Pastikan GPS aktif.')),
      { enableHighAccuracy: true, timeout: 20000, maximumAge: 0 },
    );
  });
}

export async function openFaceScan() {
  ensureModal();
  document.getElementById('face-title').textContent = faceStatus.enrolled ? 'Absen Wajah' : 'Daftar Wajah (sekali saja)';
  document.getElementById('modal-face').classList.add('open');
  setBtn('Memuat…', false);
  msg(faceStatus.enrolled
    ? 'Hadapkan wajah ke kamera, pastikan cahaya cukup.'
    : 'Pendaftaran hanya sekali. Lepas masker/kacamata gelap, hadap lurus ke kamera.');

  if (!window.isSecureContext) { msg('Kamera & GPS hanya bisa dipakai lewat HTTPS.', true); return; }

  if (faceStatus.enrolled) { gpsPromise = getGps(); gpsPromise.catch(() => {}); } // mulai cari GPS sambil kamera siap
  try {
    stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 640 } }, audio: false });
    document.getElementById('face-video').srcObject = stream;
  } catch (e) {
    msg('Kamera tidak bisa dibuka. Izinkan akses kamera untuk situs ini.', true);
    return;
  }
  try {
    if (!faceapi) {
      const mod = await import('@vladmandic/face-api');
      await Promise.all([
        mod.nets.tinyFaceDetector.loadFromUri('/models/face'),
        mod.nets.faceLandmark68TinyNet.loadFromUri('/models/face'),
        mod.nets.faceRecognitionNet.loadFromUri('/models/face'),
      ]);
      faceapi = mod;
    }
    setBtn(readyLabel(), true);
  } catch (e) {
    msg('Gagal memuat pengenal wajah: ' + e.message, true);
  }
}

export function closeFaceScan() {
  stream?.getTracks().forEach(t => t.stop());
  stream = null;
  document.getElementById('modal-face')?.classList.remove('open');
}

function snapshot(video) {
  const w = Math.min(640, video.videoWidth), h = Math.round(video.videoHeight * w / video.videoWidth);
  const c = document.createElement('canvas');
  c.width = w; c.height = h;
  c.getContext('2d').drawImage(video, 0, 0, w, h);
  return new Promise(r => c.toBlob(r, 'image/jpeg', 0.8));
}

export async function captureFace() {
  const video = document.getElementById('face-video');
  setBtn('Memproses…', false);
  try {
    const found = await faceapi
      .detectAllFaces(video, new faceapi.TinyFaceDetectorOptions({ inputSize: 320, scoreThreshold: 0.5 }))
      .withFaceLandmarks(true).withFaceDescriptors();
    if (found.length !== 1) throw new Error(found.length ? 'Terdeteksi lebih dari satu wajah. Pastikan hanya Anda di kamera.' : 'Wajah tidak terdeteksi. Dekatkan wajah & pastikan cahaya cukup.');

    const fd = new FormData();
    fd.append('descriptor', JSON.stringify(Array.from(found[0].descriptor)));
    fd.append('foto', await snapshot(video), 'foto.jpg');

    if (faceStatus.enrolled) {
      msg('Mengambil lokasi GPS…');
      const c = await (gpsPromise || getGps()).catch(() => getGps()); // GPS awal gagal/kedaluwarsa → coba lagi
      gpsPromise = null;
      fd.append('lat', c.latitude);
      fd.append('lng', c.longitude);
      fd.append('accuracy', c.accuracy);
    }

    const res = await fetch(faceStatus.enrolled ? '/api/face/scan' : '/api/face/enroll', {
      method: 'POST', headers: { Accept: 'application/json', ...authHeaders() }, body: fd,
    });
    const json = await res.json().catch(() => ({}));
    if (!json.success) throw new Error(json.message || (res.status === 429 ? 'Terlalu banyak percobaan, tunggu 1 menit.' : 'Gagal menyimpan.'));

    if (!faceStatus.enrolled) {
      faceStatus.enrolled = true;
      document.getElementById('face-title').textContent = 'Absen Wajah';
      msg('Wajah terdaftar. Sekarang Anda bisa absen.');
      gpsPromise = getGps(); gpsPromise.catch(() => {});
      setBtn(readyLabel(), true);
      return;
    }
    showToast('Absen berhasil', json.message);
    closeFaceScan();
    if (state.selectedEmployee) loadPersonalAbsensi();
  } catch (e) {
    msg(e.message, true);
    setBtn('Coba Lagi', true);
  }
}

// ─────────────── ADMIN ───────────────

let cfg = { pins: [], locations: [], threshold: 0.5 };
let enrolledPins = [];

export async function initFaceAdmin() {
  const pane = document.getElementById('astab-face');
  pane.innerHTML = '<p class="hint">Memuat…</p>';
  try {
    const [s, e] = await Promise.all([
      fetch('/api/settings', { headers: authHeaders() }).then(r => r.json()),
      fetch('/api/face/enrolled', { headers: authHeaders() }).then(r => r.json()),
    ]);
    cfg = { pins: [], locations: [], threshold: 0.5, ...(s.data?.face_scan || {}) };
    enrolledPins = (e.data || []).map(String);
  } catch (err) {
    pane.innerHTML = `<p class="alert-err show">${escHtml(err.message)}</p>`;
    return;
  }
  pane.innerHTML = `
    <p class="hint" style="margin-bottom:16px">Karyawan yang dicentang bisa absen lewat kamera HP dari tab Absensi Saya, hanya di dalam radius lokasi di bawah. Wajah didaftarkan sendiri oleh karyawan (sekali). Foto absen disimpan 2 bulan untuk audit (ikon foto di Koreksi Absensi).</p>
    <div class="admin-form-card" style="margin-bottom:16px">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:10px">
        <strong>Lokasi absen</strong>
        <span style="display:flex;gap:8px">
          <button class="btn btn-ghost" style="font-size:13px" onclick="faceAddLocation(true)">＋ Lokasi saya sekarang</button>
          <button class="btn btn-ghost" style="font-size:13px" onclick="faceAddLocation(false)">＋ Tambah</button>
        </span>
      </div>
      <div style="overflow-x:auto"><table class="data-table" style="min-width:520px">
        <thead><tr><th>Nama</th><th>Latitude</th><th>Longitude</th><th>Radius (m)</th><th></th></tr></thead>
        <tbody id="face-loc-tbody"></tbody>
      </table></div>
      <label style="display:block;margin-top:14px;font-size:13px">Ketelitian wajah
        <input type="number" id="face-threshold" min="0.3" max="0.7" step="0.05" value="${Number(cfg.threshold)}" style="width:90px;margin-left:8px" />
        <span class="face-muted">lebih kecil = lebih ketat (default 0.5)</span>
      </label>
    </div>
    <div class="admin-form-card">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:10px">
        <strong>Karyawan yang boleh absen wajah</strong>
        <input type="search" placeholder="Cari nama / PIN" oninput="faceRenderEmps(this.value)" style="max-width:220px" />
      </div>
      <div id="face-emp-list" style="display:flex;flex-direction:column;gap:6px;max-height:360px;overflow-y:auto"></div>
    </div>
    <button class="btn btn-primary" style="margin-top:16px" onclick="faceSaveSettings()">Simpan Pengaturan Absen Wajah</button>`;
  faceRenderLocations();
  faceRenderEmps('');
}

export function faceRenderLocations() {
  const tb = document.getElementById('face-loc-tbody');
  if (!cfg.locations.length) { tb.innerHTML = '<tr><td colspan="5" class="face-muted" style="text-align:center;padding:12px">Belum ada lokasi</td></tr>'; return; }
  const inp = (i, k, type, extra = '') => `<input type="${type}" value="${escHtml(String(cfg.locations[i][k] ?? ''))}" ${extra} oninput="faceSetLoc(${i},'${k}',this.value)" style="width:100%" />`;
  tb.innerHTML = cfg.locations.map((l, i) => `<tr>
    <td>${inp(i, 'nama', 'text')}</td>
    <td>${inp(i, 'lat', 'number', 'step="any"')}</td>
    <td>${inp(i, 'lng', 'number', 'step="any"')}</td>
    <td>${inp(i, 'radius_m', 'number', 'min="10" step="10"')}</td>
    <td style="white-space:nowrap"><a class="btn-icon" href="https://www.google.com/maps?q=${encodeURIComponent(l.lat + ',' + l.lng)}" target="_blank" rel="noopener" title="Lihat di peta">🗺</a><button class="btn-icon" onclick="faceRemoveLoc(${i})" title="Hapus" aria-label="Hapus lokasi">×</button></td>
  </tr>`).join('');
}

export function faceSetLoc(i, k, v) {
  cfg.locations[i][k] = k === 'nama' ? v : Number(v);
}

export function faceRemoveLoc(i) {
  cfg.locations.splice(i, 1);
  faceRenderLocations();
}

export async function faceAddLocation(useCurrent) {
  let lat = '', lng = '';
  if (useCurrent) {
    try {
      const c = await getGps();
      lat = +c.latitude.toFixed(6); lng = +c.longitude.toFixed(6);
      showToast('Lokasi didapat', `Akurasi ±${Math.round(c.accuracy)} m`);
    } catch (e) { showToast('Gagal', e.message); return; }
  }
  cfg.locations.push({ nama: `Lokasi ${cfg.locations.length + 1}`, lat, lng, radius_m: 100 });
  faceRenderLocations();
}

export function faceRenderEmps(q) {
  q = (q || '').toLowerCase();
  const pins = cfg.pins.map(String);
  const list = state.pegawaiList.filter(p => !q || String(p.nama).toLowerCase().includes(q) || String(p.pin).includes(q));
  document.getElementById('face-emp-list').innerHTML = list.map(p => {
    const pin = String(p.pin), on = pins.includes(pin), enr = enrolledPins.includes(pin);
    return `<label style="display:flex;align-items:center;gap:10px;padding:6px 10px;border:1px solid var(--border);border-radius:6px;font-size:13px">
      <input type="checkbox" ${on ? 'checked' : ''} onchange="faceTogglePin('${escHtml(pin)}',this.checked)" />
      <span style="flex:1">${escHtml(p.nama)} <span class="face-muted">(${escHtml(pin)})</span></span>
      ${enr ? `<span class="face-muted">wajah terdaftar</span>
        <a class="btn-icon" href="/api/face/foto?enroll=1&pin=${encodeURIComponent(pin)}&token=${encodeURIComponent(state.authToken)}" target="_blank" rel="noopener" title="Lihat foto pendaftaran">📷</a>
        <button class="btn btn-ghost" style="font-size:12px;padding:2px 8px" onclick="event.preventDefault();faceResetEnroll('${escHtml(pin)}')">Reset wajah</button>` : ''}
    </label>`;
  }).join('') || '<p class="face-muted">Tidak ada karyawan</p>';
}

export function faceTogglePin(pin, on) {
  cfg.pins = on ? [...new Set([...cfg.pins.map(String), pin])] : cfg.pins.map(String).filter(p => p !== pin);
}

export async function faceResetEnroll(pin) {
  if (!confirm('Reset wajah karyawan ini? Karyawan harus daftar wajah ulang.')) return;
  const json = await fetch(`/api/face/${encodeURIComponent(pin)}/enroll`, { method: 'DELETE', headers: authHeaders() }).then(r => r.json()).catch(() => ({}));
  if (!json.success) { showToast('Gagal', json.message || 'Gagal reset'); return; }
  enrolledPins = enrolledPins.filter(p => p !== pin);
  faceRenderEmps(document.querySelector('#astab-face input[type=search]')?.value);
  showToast('Direset', json.message);
}

export async function faceSaveSettings() {
  cfg.threshold = Number(document.getElementById('face-threshold').value) || 0.5;
  if (cfg.locations.some(l => l.lat === '' || l.lng === '' || isNaN(l.lat) || isNaN(l.lng))) {
    showToast('Belum lengkap', 'Isi latitude & longitude semua lokasi');
    return;
  }
  const json = await fetch('/api/settings', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', ...authHeaders() },
    body: JSON.stringify({ data: { face_scan: cfg } }),
  }).then(r => r.json()).catch(() => ({}));
  if (!json.success) { showToast('Gagal', json.message || 'Gagal menyimpan'); return; }
  showToast('Tersimpan', 'Pengaturan absen wajah disimpan');
  initFaceScan(); // admin yang juga dicentang langsung dapat tombolnya
}
