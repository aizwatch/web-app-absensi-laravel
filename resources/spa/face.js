// ── ABSEN WAJAH (face scan + GPS), pilot, whitelist di settings.face_scan.pins ──
// Library face-api (~1 MB) + model (~12 MB, /models/face) baru dimuat saat kamera dibuka.
// Pendeteksi ssd_mobilenetv1 (bukan tiny): lebih tahan wajah yang sebagian tertutup, mis. jilbab.
import { state } from './state.js';
import { escHtml, showToast } from './utils.js';
import { authHeaders } from './auth.js';
import { loadPersonalAbsensi } from './table.js';

let faceStatus = { enabled: false, enrolled: false };
let faceapi = null;
let libPromise = null;
let stream = null;
let gpsPromise = null;
let starting = false;
let camGen = 0; // naik tiap kamera dibuka/ditutup; hasil getUserMedia lama yang telat datang dibuang
let libStage = 'unduh'; // unduh → siapkan → siap
let progTimer = null;
let progTick = null;
let capturing = false; // satu pengiriman pada satu waktu (tombol manual vs auto-scan)
let autoId = 0; // naik tiap auto-scan dimulai/dibatalkan; loop lama berhenti sendiri

// Auto-scan: wajah terbaca stabil → kirim sendiri. Tombol manual tetap ada sebagai cadangan.
const AUTO_EVERY_MS = 500;   // jeda antar deteksi (di luar waktu deteksi, jadi HP lambat otomatis lebih jarang)
const AUTO_STABLE = 3;       // deteksi berturut-turut dengan satu wajah cukup besar
const AUTO_MIN_FACE = 0.25;  // lebar wajah minimal terhadap lebar video
const AUTO_MAX_MS = 40000;   // lewat ini berhenti, karyawan tekan tombol
const AUTO_MAX_TRIES = 2;    // percobaan kirim otomatis; setelahnya manual (server membatasi 10/menit)

// ─────────────── KARYAWAN ───────────────

export async function initFaceScan() {
  const btn = document.getElementById('btn-absen-wajah');
  try {
    const res = await fetch('/api/face/status', { headers: authHeaders() });
    faceStatus = (await res.json()).data || faceStatus;
  } catch (e) {
    faceStatus = { enabled: false, enrolled: false };
    if (btn) btn.style.display = 'none';
    showToast('Absen wajah', 'Status wajah tidak bisa dimuat. Muat ulang halaman lalu coba lagi.');
  }
  if (btn) btn.style.display = faceStatus.enabled ? '' : 'none';
  const label = document.getElementById('btn-absen-wajah-label');
  if (label) label.textContent = faceStatus.enrolled ? 'Absen Wajah' : 'Daftarkan Wajah';
}

function ensureModal() {
  if (document.getElementById('modal-face')) return;
  document.body.insertAdjacentHTML('beforeend', `
  <div class="modal-overlay" id="modal-face" role="dialog" aria-modal="true" aria-labelledby="face-title">
    <div class="modal-box face-box">
      <div class="modal-title"><span id="face-title">Absen Wajah</span><button class="modal-close" onclick="closeFaceScan()" aria-label="Tutup kamera">×</button></div>
      <div class="face-stage" id="face-stage">
        <video id="face-video" autoplay playsinline muted aria-label="Pratinjau kamera"></video>
        <div class="face-guide" aria-hidden="true"></div>
        <div class="face-placeholder" id="face-placeholder">
          <svg class="icon" aria-hidden="true" viewBox="0 0 256 256" fill="currentColor"><path d="M178.39,158c-11,19.06-29.39,30-50.39,30s-39.36-10.93-50.39-30a12,12,0,0,1,20.78-12c3.89,6.73,12.91,18,29.61,18s25.72-11.28,29.61-18a12,12,0,1,1,20.78,12ZM236,128A108,108,0,1,1,128,20,108.12,108.12,0,0,1,236,128Zm-24,0a84,84,0,1,0-84,84A84.09,84.09,0,0,0,212,128ZM92,124a16,16,0,1,0-16-16A16,16,0,0,0,92,124Zm72-32a16,16,0,1,0,16,16A16,16,0,0,0,164,92Z"/></svg>
          <span>Kamera belum aktif</span>
        </div>
      </div>
      <p class="face-msg" id="face-msg" aria-live="polite"></p>
      <div class="face-progress" id="face-progress" hidden><progress aria-label="Sedang memproses"></progress><span id="face-secs" aria-hidden="true"></span></div>
      <p class="face-gps" id="face-gps"></p>
      <p class="face-note" id="face-note" hidden>Foto absen disimpan 2 bulan untuk audit.</p>
      <div class="face-actions">
        <button class="btn btn-primary" id="face-btn" data-focus onclick="captureFace()" disabled>Memuat…</button>
        <button class="btn btn-ghost" onclick="closeFaceScan()">Tutup</button>
      </div>
    </div>
  </div>`);
  // Safari mematikan kamera saat aplikasi ditinggal; nyalakan lagi saat kembali, tanpa muat ulang halaman
  document.addEventListener('visibilitychange', () => {
    if (!document.getElementById('modal-face').classList.contains('open')) return;
    if (document.hidden) stopCamera();
    else startCamera();
  });
}

function msg(text, isErr) {
  busy(null);
  const el = document.getElementById('face-msg');
  el.textContent = text;
  el.classList.toggle('err', !!isErr);
}

function setStage(live) {
  document.getElementById('face-stage')?.classList.toggle('live', live);
}

function setGps(text, show) {
  const el = document.getElementById('face-gps');
  el.textContent = text;
  el.classList.toggle('show', show);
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
  document.getElementById('face-note').hidden = !faceStatus.enrolled;
  document.getElementById('modal-face').classList.add('open');
  msg(faceStatus.enrolled
    ? 'Hadapkan wajah ke kamera, pastikan cahaya cukup. Absen otomatis begitu wajah terbaca.'
    : 'Pendaftaran hanya sekali. Lepas masker/kacamata gelap, hadap lurus ke kamera.');
  await startCamera();
}

function loadFaceApi() {
  if (!libPromise) {
    const p = (async () => {
      libStage = 'unduh';
      const mod = await import('@vladmandic/face-api');
      await Promise.all([
        mod.nets.ssdMobilenetv1.loadFromUri('/models/face'),
        mod.nets.faceLandmark68Net.loadFromUri('/models/face'),
        mod.nets.faceRecognitionNet.loadFromUri('/models/face'),
      ]);
      // Pemanasan: proses pertama menyiapkan GPU (WebGL) dan bisa 5x lebih lama dari berikutnya.
      // Dikerjakan di sini (ada indikator progres) supaya tidak terjadi saat tombol ditekan.
      libStage = 'siapkan';
      const c = document.createElement('canvas');
      c.width = c.height = 128;
      await repaint();
      await mod.nets.ssdMobilenetv1.locateFaces(c, new mod.SsdMobilenetv1Options());
      await repaint();
      await mod.nets.faceLandmark68Net.detectLandmarks(c);
      await repaint();
      await mod.nets.faceRecognitionNet.computeFaceDescriptor(c);
      libStage = 'siap';
      return mod;
    })();
    libPromise = p;
    p.catch(() => { if (libPromise === p) libPromise = null; });
  }
  return libPromise;
}

// Tiap langkah pemanasan memblokir layar beberapa detik; perbarui teks lalu beri browser kesempatan menggambar.
// setTimeout 100 ms: requestAnimationFrame tidak jalan saat tab di latar belakang.
function repaint() {
  progTick?.();
  return new Promise(r => { requestAnimationFrame(() => setTimeout(r, 0)); setTimeout(r, 100); });
}

/** Bar progres + teks langkah + hitungan detik; null = selesai. msg() juga menghentikannya. */
function busy(textFn) {
  clearInterval(progTimer);
  progTimer = progTick = null;
  const bar = document.getElementById('face-progress');
  if (bar) bar.hidden = !textFn;
  if (!textFn) return;
  const el = document.getElementById('face-msg');
  const secs = document.getElementById('face-secs');
  el.classList.remove('err');
  const t0 = Date.now();
  const tick = () => {
    const t = textFn();
    if (el.textContent !== t) el.textContent = t; // teks hanya diganti saat langkah berganti, supaya pembaca layar tidak bicara tiap detik
    const s = Math.round((Date.now() - t0) / 1000);
    secs.textContent = s >= 3 ? `${s} dtk` : '';
  };
  tick();
  progTick = tick;
  progTimer = setInterval(tick, 1000);
}

async function startCamera() {
  if (starting) return;
  starting = true;
  const gen = ++camGen;
  try {
    setBtn('Menyiapkan…', false);
    setStage(false);

    if (!window.isSecureContext) { msg('Kamera & GPS hanya bisa dipakai lewat HTTPS.', true); setBtn('Coba Lagi', true); return; }

    // unduh library paralel dengan izin kamera (null bila sudah dimuat; `false?.catch` dulu melempar error di pembukaan kedua)
    const lib = faceapi ? null : loadFaceApi();

    if (faceStatus.enrolled) {
      setGps('Mencari lokasi…', true);
      gpsPromise = getGps();
      gpsPromise.then(
        c => setGps('Lokasi siap (±' + Math.round(c.accuracy) + ' m)', true),
        () => setGps('Lokasi tidak tersedia. Izinkan akses lokasi.', true),
      );
    }

    busy(() => 'Langkah 1 dari 3: membuka kamera…');
    let s;
    try {
      s = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user', width: { ideal: 640 } }, audio: false });
    } catch (e) {
      if (gen !== camGen) return;
      msg('Kamera tidak bisa dibuka. Izinkan akses kamera untuk situs ini.', true);
      setBtn('Coba Lagi', true);
      return;
    }
    if (gen !== camGen) { s.getTracks().forEach(t => t.stop()); return; }
    stream = s;
    document.getElementById('face-video').srcObject = stream;
    setStage(true);

    if (!faceapi) {
      busy(() => libStage === 'unduh'
        ? 'Langkah 2 dari 3: mengunduh pengenal wajah (±12 MB, sekali saja)…'
        : 'Langkah 3 dari 3: menyiapkan pengenal wajah…');
      try {
        faceapi = await lib;
      } catch (e) {
        if (gen !== camGen) return;
        msg('Gagal memuat pengenal wajah: ' + e.message, true);
        setBtn('Coba Lagi', true);
        return;
      }
      if (gen !== camGen) return;
    }
    msg(faceStatus.enrolled
      ? 'Hadapkan wajah ke kamera, pastikan cahaya cukup. Absen otomatis begitu wajah terbaca.'
      : 'Pendaftaran hanya sekali. Lepas masker/kacamata gelap, hadap lurus ke kamera.');
    setBtn(readyLabel(), true);
    if (faceStatus.enrolled) autoScan(gen);
  } finally {
    if (gen === camGen) starting = false;
  }
}

const sleep = ms => new Promise(r => setTimeout(r, ms));

/** SSD juga menangkap wajah kecil di latar (orang lewat); yang dihitung hanya wajah seukuran wajah terdekat. */
function mainFaces(all) {
  const maxW = Math.max(0, ...all.map(f => f.detection.box.width));
  return all.filter(f => f.detection.box.width >= maxW * 0.6);
}

/** Deteksi ringan (tanpa landmark/descriptor) berulang; setelah wajah stabil, panggil captureFace sekali. */
async function autoScan(gen) {
  const id = ++autoId;
  const alive = () => id === autoId && gen === camGen;
  const video = document.getElementById('face-video');
  const t0 = Date.now();
  let stable = 0, tries = 0;
  try {
    while (alive() && Date.now() - t0 < AUTO_MAX_MS) {
      await sleep(AUTO_EVERY_MS);
      if (!alive()) return;
      if (capturing || !video.videoWidth || video.readyState < 2) continue;
      const t = performance.now();
      const all = await faceapi.detectAllFaces(video, new faceapi.SsdMobilenetv1Options({ minConfidence: 0.5 }));
      console.debug('[face] deteksi', Math.round(performance.now() - t), 'ms');
      if (!alive()) return;
      const found = mainFaces(all.map(detection => ({ detection }))); // tanpa landmark hasilnya FaceDetection[] polos
      stable = found.length === 1 && found[0].detection.box.width >= video.videoWidth * AUTO_MIN_FACE ? stable + 1 : 0;
      if (stable < AUTO_STABLE) continue;

      stable = 0;
      if (await captureFace(true) === true || !alive()) return;
      if (++tries >= AUTO_MAX_TRIES) break;
      await sleep(2500); // beri waktu membaca pesan penolakan sebelum mencoba lagi
    }
  } catch (e) {
    console.error('[face] auto-scan berhenti', e);
  }
  if (alive() && !capturing && tries === 0) { // tries > 0: pesan penolakan server dibiarkan terbaca
    msg('Wajah belum terbaca otomatis. Tekan tombol untuk absen.', true);
    setBtn(readyLabel(), true);
  }
}

function stopCamera() {
  camGen++;
  starting = false;
  busy(null);
  stream?.getTracks().forEach(t => t.stop());
  stream = null;
  const v = document.getElementById('face-video');
  if (v) v.srcObject = null;
  setStage(false);
}

export function closeFaceScan() {
  stopCamera();
  setGps('', false);
  document.getElementById('modal-face')?.classList.remove('open');
}

function snapshot(video) {
  const w = Math.min(640, video.videoWidth), h = Math.round(video.videoHeight * w / video.videoWidth);
  const c = document.createElement('canvas');
  c.width = w; c.height = h;
  c.getContext('2d').drawImage(video, 0, 0, w, h);
  return new Promise(r => c.toBlob(r, 'image/jpeg', 0.8));
}

/** Dipanggil tombol (manual) atau autoScan(true). Hasil: true bila berhasil, false bila gagal. */
export async function captureFace(auto = false) {
  if (!stream) return startCamera();
  if (!faceapi || capturing) return;
  if (auto !== true) autoId++; // tombol ditekan: batalkan auto-scan
  capturing = true;
  const video = document.getElementById('face-video');
  setBtn('Memproses…', false);
  busy(() => 'Memproses wajah…');
  try {
    const all = await Promise.race([
      faceapi.detectAllFaces(video, new faceapi.SsdMobilenetv1Options({ minConfidence: 0.5 })).withFaceLandmarks().withFaceDescriptors(),
      new Promise((_, rej) => setTimeout(() => rej(new Error(`Pengenalan wajah terlalu lama. Coba lagi. (kode: ${faceapi.tf.getBackend()})`)), 20000)),
    ]);
    const found = mainFaces(all);
    if (found.length !== 1) throw new Error(found.length ? 'Terdeteksi lebih dari satu wajah. Pastikan hanya Anda di kamera.' : 'Wajah tidak terdeteksi. Dekatkan wajah & pastikan cahaya cukup.');

    const fd = new FormData();
    fd.append('descriptor', JSON.stringify(Array.from(found[0].descriptor)));
    fd.append('foto', await snapshot(video), 'foto.jpg');

    if (faceStatus.enrolled) {
      busy(() => 'Mengambil lokasi GPS…');
      const c = await (gpsPromise || getGps()).catch(() => getGps()); // GPS awal gagal/kedaluwarsa → coba lagi
      gpsPromise = null;
      fd.append('lat', c.latitude);
      fd.append('lng', c.longitude);
      fd.append('accuracy', c.accuracy);
    }
    busy(() => faceStatus.enrolled ? 'Mengirim absen…' : 'Menyimpan data wajah…');

    const res = await fetch(faceStatus.enrolled ? '/api/face/scan' : '/api/face/enroll', {
      method: 'POST', headers: { Accept: 'application/json', ...authHeaders() }, body: fd,
    });
    const json = await res.json().catch(() => ({}));
    if (!json.success) throw new Error(json.message || (res.status === 429 ? 'Terlalu banyak percobaan, tunggu 1 menit.' : 'Gagal menyimpan.'));

    if (!faceStatus.enrolled) {
      faceStatus.enrolled = true;
      document.getElementById('face-title').textContent = 'Absen Wajah';
      const label = document.getElementById('btn-absen-wajah-label');
      if (label) label.textContent = 'Absen Wajah';
      msg('Wajah terdaftar. Sekarang Anda bisa absen.');
      gpsPromise = getGps(); gpsPromise.catch(() => {});
      setBtn(readyLabel(), true);
      return;
    }
    showToast('Absen berhasil', json.message);
    closeFaceScan();
    if (state.selectedEmployee) loadPersonalAbsensi();
    return true;
  } catch (e) {
    msg(e.message, true);
    setBtn('Coba Lagi', true);
    return false;
  } finally {
    capturing = false;
  }
}

// ─────────────── ADMIN ───────────────

let cfg = { pins: [], locations: [], threshold: 0.5 };
let enrolledPins = [];

async function readJson(res) {
  const text = await res.text();
  try { return JSON.parse(text); }
  catch {
    throw new Error(res.redirected
      ? 'Sesi berakhir. Muat ulang halaman lalu login lagi.'
      : 'Server membalas halaman, bukan data. Cek sesi login atau log server.');
  }
}

export async function initFaceAdmin() {
  const pane = document.getElementById('astab-face');
  pane.innerHTML = '<p class="hint">Memuat…</p>';
  try {
    const [s, e] = await Promise.all([
      fetch('/api/settings', { headers: authHeaders() }).then(readJson),
      fetch('/api/face/enrolled', { headers: authHeaders() }).then(readJson),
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
          <button class="btn btn-ghost" style="font-size:13px" onclick="faceAddLocation(true)">+ Lokasi saya sekarang</button>
          <button class="btn btn-ghost" style="font-size:13px" onclick="faceAddLocation(false)">+ Tambah</button>
        </span>
      </div>
      <div style="overflow-x:auto"><table class="data-table face-loc-table">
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
    <td data-label="Nama">${inp(i, 'nama', 'text')}</td>
    <td data-label="Latitude">${inp(i, 'lat', 'number', 'step="any"')}</td>
    <td data-label="Longitude">${inp(i, 'lng', 'number', 'step="any"')}</td>
    <td data-label="Radius (m)">${inp(i, 'radius_m', 'number', 'min="10" step="10"')}</td>
    <td class="face-loc-actions" style="white-space:nowrap"><a class="face-link" href="https://www.google.com/maps?q=${encodeURIComponent(l.lat + ',' + l.lng)}" target="_blank" rel="noopener" title="Lihat di peta">Peta</a><button class="btn-icon" onclick="faceRemoveLoc(${i})" title="Hapus" aria-label="Hapus lokasi">×</button></td>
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
        <button type="button" class="face-link" style="background:none;border:none;cursor:pointer" onclick="faceLihatFotoEnroll('${escHtml(pin)}')" title="Lihat foto pendaftaran">Foto</button>
        <button class="btn btn-ghost face-reset" onclick="event.preventDefault();faceResetEnroll('${escHtml(pin)}')">Reset wajah</button>` : ''}
    </label>`;
  }).join('') || '<p class="face-muted">Tidak ada karyawan</p>';
}

export function faceLihatFotoEnroll(pin) {
  return faceLihatFoto(`/api/face/foto?enroll=1&pin=${encodeURIComponent(pin)}`);
}

export function faceLihatFotoScan(pin, at) {
  return faceLihatFoto(`/api/face/foto?pin=${encodeURIComponent(pin)}&at=${encodeURIComponent(at)}`);
}

// Token tidak boleh ada di URL, jadi foto diambil lewat fetch lalu ditampilkan sebagai blob.
async function faceLihatFoto(url) {
  try {
    const res = await fetch(url, { headers: authHeaders() });
    if (!res.ok) { showToast('Gagal', 'Gagal memuat foto.'); return; }
    const obj = URL.createObjectURL(await res.blob());
    window.open(obj, '_blank', 'noopener');
    setTimeout(() => URL.revokeObjectURL(obj), 60000);
  } catch (e) { showToast('Gagal', 'Gagal memuat foto.'); }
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
