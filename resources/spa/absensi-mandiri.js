import { state } from './state.js';
import { escHtml, showToast } from './utils.js';
import { authHeaders } from './auth.js';
import { icon } from './icons.js';

const PRESET_LABEL = {'setengah_pagi_preset':'Setengah Hari (masuk pagi)','setengah_siang_preset':'Setengah Hari (masuk siang)'};
let _pendingFile = null;
let _pendingBlob = null;
let _pendingFileName = null;
let _amCompressing = false; // true saat kompresi gambar lampiran masih berjalan
let _amPreviewGen = 0; // cegah hasil kompresi basi menimpa pilihan file yang lebih baru

// Kompresi gambar lampiran di sisi klien: sisi terpanjang max 1600px, re-encode JPEG q0.8.
// Foto HP ±3-5MB biasanya turun ke ±300-600KB. PDF/HEIC dilewati (canvas tidak bisa memprosesnya).
const AM_IMG_MAX_DIM = 1600;
const AM_IMG_QUALITY = 0.8;

function amCompressibleImage(file) {
  return file.type.startsWith('image/')
    && !/heic|heif/i.test(file.type)
    && !/\.hei[cf]$/i.test(file.name);
}

function compressAmImage(file) {
  return new Promise((resolve) => {
    const done = (blob, name) => resolve({ blob, name });
    const fallback = () => done(file, file.name);
    const url = URL.createObjectURL(file);
    const img = new Image();
    img.onload = () => {
      URL.revokeObjectURL(url);
      try {
        const scale = Math.min(1, AM_IMG_MAX_DIM / Math.max(img.width, img.height));
        const w = Math.max(1, Math.round(img.width * scale));
        const h = Math.max(1, Math.round(img.height * scale));
        const canvas = document.createElement('canvas');
        canvas.width = w; canvas.height = h;
        canvas.getContext('2d').drawImage(img, 0, 0, w, h);
        canvas.toBlob((blob) => {
          if (!blob) { fallback(); return; }
          let name = file.name.replace(/\.(png|gif|webp|bmp)$/i, '.jpg');
          if (!/\.jpe?g$/i.test(name)) name += '.jpg';
          done(blob, name);
        }, 'image/jpeg', AM_IMG_QUALITY);
      } catch (e) { fallback(); }
    };
    img.onerror = () => { URL.revokeObjectURL(url); fallback(); };
    img.src = url;
  });
}

function parseCatatan(tipe, catatan) {
  if (!catatan) return {note:'', jam2:''};
  if (tipe==='ganti_shift') {
    const [rawId, ...rest] = catatan.split('||');
    return {note: (PRESET_LABEL[rawId]||rawId) + (rest.length ? ', '+rest.join('||') : ''), jam2:''};
  }
  if (tipe==='customer_visit'||tipe==='lupa') {
    const m = catatan.match(/\|\|jam2=(\d{2}:\d{2})/);
    const jam2 = m ? m[1] : '';
    const note = catatan.replace(/\|\|jam2=\d{2}:\d{2}/, '').trim();
    return {note, jam2};
  }
  return {note: catatan, jam2:''};
}

// setengah_hari_* tidak ada di form karyawan, tapi data lamanya masih bisa diedit admin
const TIPE_TANPA_JAM = ['sakit','ganti_shift','setengah_hari_pagi','setengah_hari_siang'];

let _edit = null;      // pengajuan yang sedang diedit admin
let _adminRows = [];   // isi tabel admin terakhir, sumber data tombol Edit

const AM_TIPE_HINTS = {
  lembur:         'Inject scan pulang ke rekap setelah disetujui. Catatan: Lembur.',
  customer_visit: 'Inject scan pulang ke rekap setelah disetujui. Catatan: Customer Visit.',
  lupa:           'Inject scan lupa absen (maks. 3x disetujui). Isi 1 atau 2 scan.',
  sakit:          'Hanya tambah keterangan Sakit (MC) ke rekap. Tidak perlu isi jam.',
  ganti_shift:    'Override shift untuk hari ini setelah disetujui. Tidak perlu isi jam.',
};

export function toggleAmFields() {
  const tipe      = document.getElementById('am-tipe').value;
  const hint      = document.getElementById('am-tipe-hint');
  const jamWrap   = document.getElementById('am-jam-wrap');
  const jam2Wrap  = document.getElementById('am-jam2-wrap');
  const jamLabel  = document.getElementById('am-jam-label');
  const shiftWrap = document.getElementById('am-shift-wrap');
  const noJam     = TIPE_TANPA_JAM.includes(tipe);
  const isCV      = tipe==='customer_visit'||tipe==='lupa';
  if (hint) hint.textContent = AM_TIPE_HINTS[tipe]||'';
  jamWrap.style.display   = noJam ? 'none' : 'grid';
  jam2Wrap.style.display  = isCV ? '' : 'none';
  shiftWrap.style.display = tipe==='ganti_shift' ? '' : 'none';
  applyAmMode();
  if (jamLabel) jamLabel.innerHTML = isCV
    ? 'Scan 1 <span style="color:#e53e3e">*</span>'
    : 'Jam <span style="color:#e53e3e">*</span>';
  if (noJam) { document.getElementById('am-jam').value=''; }
  if (!isCV) { document.getElementById('am-jam2').value=''; }
  // shift options are static presets, no dynamic population needed
}

export function previewAttachment() {
  const file = document.getElementById('am-attachment').files[0];
  const wrap  = document.getElementById('am-attachment-preview');
  const img   = document.getElementById('am-preview-img');
  const lbl   = document.getElementById('am-preview-label');
  if (!file) { wrap.style.display='none'; _pendingBlob=null; _pendingFileName=null; return; }
  if (file.type.startsWith('image/')) { img.src=URL.createObjectURL(file); img.style.display=''; }
  else { img.style.display='none'; }
  wrap.style.display = '';
  // iOS Safari bisa meng-invalidate referensi File setelah perubahan DOM (modal/keyboard),
  // jadi data dibaca ke memori segera. Gambar dikompresi dulu via canvas agar ukuran
  // upload jauh lebih kecil; PDF/HEIC dikirim apa adanya.
  _pendingBlob = null; _pendingFileName = null;
  const gen = ++_amPreviewGen;
  const setPending = (blob, name) => {
    if (gen !== _amPreviewGen) return; // abaikan hasil dari pilihan file yang sudah diganti
    _pendingBlob = blob; _pendingFileName = name;
    lbl.textContent = name+' ('+(blob.size/1024).toFixed(0)+' KB)';
  };
  lbl.textContent = file.name+' (memproses...)';
  if (amCompressibleImage(file)) {
    _amCompressing = true;
    compressAmImage(file).then(({ blob, name }) => {
      _amCompressing = false; // flag milik alur ini, selalu dibersihkan
      if (gen !== _amPreviewGen) return;
      setPending(blob, name);
    });
  } else {
    const reader = new FileReader();
    reader.onload = () => setPending(new Blob([reader.result], { type: file.type }), file.name);
    reader.readAsArrayBuffer(file);
  }
}

// Tanggal lokal (YYYY-MM-DD) bergeser offsetHari dari hari ini; toISOString() memakai UTC sehingga salah di 00:00-07:00 WIB
function localDateStr(offsetHari) {
  const d = new Date();
  d.setDate(d.getDate() + offsetHari);
  return d.toLocaleDateString('sv-SE');
}

let _minSendiri = ''; // tanggal paling awal untuk isian sendiri, dikirim server

// PIN karyawan yang sedang diisikan admin; '' = isian sendiri
function atasNama() {
  return state.authUser?.role==='admin' ? document.getElementById('am-for').value : '';
}

// Sesuaikan batas tanggal dan tanda wajib dengan mode form
export function applyAmMode() {
  const orangLain = !!atasNama() && !_edit;
  const admin = orangLain || !!_edit;
  const tipe = document.getElementById('am-tipe').value;
  document.getElementById('am-tanggal').min = admin ? localDateStr(-31) : _minSendiri;
  document.getElementById('am-for-hint').style.display = orangLain ? '' : 'none';
  document.getElementById('am-catatan-opsional').style.display = orangLain ? 'none' : '';
  document.getElementById('am-catatan-req').style.display = orangLain ? '' : 'none';
  document.getElementById('am-attachment-req').style.display = (admin || tipe==='lupa') ? 'none' : '';
  document.getElementById('am-attachment-hint').textContent = _edit ? 'Kosongkan bila lampiran tidak diganti, maks. 5MB' : orangLain ? 'Opsional, maks. 5MB' : 'Wajib kecuali tipe Lupa, maks. 5MB';
  document.getElementById('am-submit-label').textContent = _edit ? 'Simpan Perubahan' : orangLain ? 'Simpan' : 'Kirim Permintaan';
  document.getElementById('am-form-title').textContent = _edit ? 'Edit Absensi Mandiri' : 'Ajukan Absensi Mandiri';
  document.getElementById('am-for').disabled = !!_edit;
  document.getElementById('am-edit-batal').style.display = _edit ? '' : 'none';
}

function resetAmForm() {
  _edit = null; _pendingFile = null; _pendingBlob = null; _pendingFileName = null;
  document.querySelectorAll('[data-sementara]').forEach(o=>o.remove());
  // kembali ke "saya sendiri" supaya isian berikutnya tidak salah orang
  document.getElementById('am-for').value = '';
  document.getElementById('am-tipe').value = 'lembur';
  document.getElementById('am-tanggal').value = localDateStr(0);
  ['am-jam','am-jam2','am-catatan','am-attachment'].forEach(id=>document.getElementById(id).value='');
  document.getElementById('am-attachment-preview').style.display = 'none';
  toggleAmFields();
}

// Pilih nilai di <select>, tambahkan opsi sementara bila belum ada
function pilih(id, value, label) {
  const sel = document.getElementById(id);
  if (![...sel.options].some(o=>o.value===value)) {
    const opt = new Option(label, value);
    opt.dataset.sementara = '1';
    sel.add(opt);
  }
  sel.value = value;
}

export function editMandiri(id) {
  const r = _adminRows.find(r=>r.id===id);
  if (!r) return;
  resetAmForm();
  _edit = r;
  pilih('am-for', String(r.pegawai_pin), r.nama||r.pegawai_pin);
  pilih('am-tipe', r.tipe, r.tipe_label);
  let {note, jam2} = parseCatatan(r.tipe, r.catatan);
  if (r.tipe==='ganti_shift') {
    const [shiftId, ...sisa] = (r.catatan||'').split('||');
    pilih('am-shift-id', shiftId, shiftId);
    note = sisa.join('||');
  }
  document.getElementById('am-tanggal').value = r.tanggal;
  document.getElementById('am-catatan').value = note;
  toggleAmFields();
  document.getElementById('am-jam').value = r.jam ? r.jam.slice(0,5) : '';
  document.getElementById('am-jam2').value = jam2;
  document.getElementById('am-err').classList.remove('show');
  document.getElementById('am-ok').classList.remove('show');
  document.getElementById('am-form-title').scrollIntoView({behavior:'smooth', block:'center'});
}

export function batalEditMandiri() { resetAmForm(); }

async function simpanEdit() {
  const errEl = document.getElementById('am-err');
  try {
    const res  = await fetch(`/api/absensi-mandiri/${_edit.id}/edit`, { method:'POST', headers:{...authHeaders()}, body:amFormData() });
    const json = await res.json();
    if (!json.success) { errEl.textContent=json.message||'Terjadi kesalahan.'; errEl.classList.add('show'); return; }
    resetAmForm();
    showToast('Tersimpan', json.message);
    await loadAdminRequests();
    await loadMyRequests();
  } catch(e) { errEl.textContent='Gagal terhubung ke server.'; errEl.classList.add('show'); }
}

export function initAbsensiMandiri() {
  const today = localDateStr(0);
  const tglEl = document.getElementById('am-tanggal');
  if (!tglEl.value) tglEl.value = today;
  const isAdmin = state.authUser?.role==='admin';
  document.getElementById('am-admin-panel').style.display = isAdmin ? '' : 'none';
  document.getElementById('am-for-wrap').style.display = isAdmin ? '' : 'none';
  if (isAdmin) populateAmAdminPinSelect();
  applyAmMode();
  loadMyRequests();
  if (isAdmin) loadAdminRequests();
  updatePendingBadge();
}

export async function updatePendingBadge() {
  const badge      = document.getElementById('am-pending-badge');
  const mnavBadge  = document.getElementById('mnav-pending-badge');
  if (!badge) return;
  if (state.authUser?.role !== 'admin' || !state.authToken) {
    badge.style.display = 'none';
    if (mnavBadge) mnavBadge.style.display = 'none';
    return;
  }
  try {
    const res  = await fetch('/api/absensi-mandiri?status=pending', { headers:authHeaders() });
    const json = await res.json();
    const count = (json.data || []).length;
    const label = count > 99 ? '99+' : String(count);
    if (count > 0) {
      badge.textContent = label;
      badge.style.display = '';
      if (mnavBadge) { mnavBadge.textContent = label; mnavBadge.style.display = ''; }
    } else {
      badge.style.display = 'none';
      if (mnavBadge) mnavBadge.style.display = 'none';
    }
  } catch (_) { /* silent */ }
}

export function submitAbsensiMandiri() {
  const errEl    = document.getElementById('am-err');
  const okEl     = document.getElementById('am-ok');
  errEl.classList.remove('show'); okEl.classList.remove('show');
  const tanggal  = document.getElementById('am-tanggal').value;
  const jam      = document.getElementById('am-jam').value;
  const tipe     = document.getElementById('am-tipe').value;
  const fileEl   = document.getElementById('am-attachment');
  const noJam    = TIPE_TANPA_JAM.includes(tipe);
  if (!tanggal) { errEl.textContent='Tanggal wajib diisi.'; errEl.classList.add('show'); return; }
  const orangLain = !!atasNama() && !_edit;
  const admin = orangLain || !!_edit;
  const minTgl = document.getElementById('am-tanggal').min;
  if (minTgl && tanggal < minTgl) { errEl.textContent=admin?'Maksimal 31 hari ke belakang.':'Batas pengisian 2 hari kerja sudah lewat. Minta admin mengisikan.'; errEl.classList.add('show'); return; }
  if (orangLain && !document.getElementById('am-catatan').value.trim()) { errEl.textContent='Catatan (alasan) wajib diisi.'; errEl.classList.add('show'); return; }
  if (!noJam&&!jam) { errEl.textContent='Jam wajib diisi.'; errEl.classList.add('show'); return; }
  if (tipe==='ganti_shift'&&!document.getElementById('am-shift-id').value) { errEl.textContent='Pilih shift pengganti.'; errEl.classList.add('show'); return; }
  // Lampiran wajib untuk semua tipe kecuali 'lupa'
  if (_amCompressing) { errEl.textContent='Tunggu kompresi gambar selesai...'; errEl.classList.add('show'); return; }
  if (!admin && tipe!=='lupa' && !fileEl.files[0] && !_pendingBlob && !_pendingFile) { errEl.textContent='Lampiran (bukti) wajib diisi.'; errEl.classList.add('show'); return; }
  const effFile = _pendingBlob || fileEl.files[0] || _pendingFile;
  if (effFile&&effFile.size>5*1024*1024) { errEl.textContent='File maksimal 5MB.'; errEl.classList.add('show'); return; }
  _pendingFile = fileEl.files[0] || null;
  if (_edit) { simpanEdit(); return; }
  document.getElementById('am-confirm-pw').value = '';
  document.getElementById('am-confirm-err').classList.remove('show');
  document.getElementById('modal-am-confirm').classList.add('open');
  setTimeout(()=>document.getElementById('am-confirm-pw').focus(), 100);
}

export function closeAmConfirm() {
  document.getElementById('modal-am-confirm').classList.remove('open');
}

let _attachmentObjUrl = null;

function _attachmentId(r) {
  if (r.id != null) return r.id;
  const m = /\/api\/absensi-mandiri\/(\d+)\/attachment/.exec(r.attachment_url || '');
  return m ? m[1] : null;
}

export async function openAttachmentModal(id, ext) {
  if (!id) { showToast('Gagal', 'Gagal memuat lampiran.'); return; }
  const imgExts = ['jpg','jpeg','png','gif','webp'];
  const img = document.getElementById('attachment-modal-img');
  const nopreview = document.getElementById('attachment-modal-nopreview');
  const dl = document.getElementById('attachment-modal-download');
  if (_attachmentObjUrl) { URL.revokeObjectURL(_attachmentObjUrl); _attachmentObjUrl = null; }
  let url;
  try {
    const res = await fetch(`/api/absensi-mandiri/${id}/attachment`, { headers: authHeaders() });
    if (!res.ok) { showToast('Gagal', 'Gagal memuat lampiran.'); closeAttachmentModal(); return; }
    url = _attachmentObjUrl = URL.createObjectURL(await res.blob());
  } catch (e) { showToast('Gagal', 'Gagal memuat lampiran.'); closeAttachmentModal(); return; }
  if (ext && imgExts.includes(ext.toLowerCase())) {
    img.src = url; img.style.display = ''; nopreview.style.display = 'none';
  } else {
    img.style.display = 'none'; nopreview.style.display = ''; dl.href = url;
  }
  document.getElementById('modal-attachment').classList.add('open');
}

export function closeAttachmentModal() {
  document.getElementById('modal-attachment').classList.remove('open');
  document.getElementById('attachment-modal-img').src = '';
  const dl = document.getElementById('attachment-modal-download');
  if (dl) dl.href = '#';
  if (_attachmentObjUrl) { URL.revokeObjectURL(_attachmentObjUrl); _attachmentObjUrl = null; }
}

function amFormData() {
  const tanggal  = document.getElementById('am-tanggal').value;
  const jam      = document.getElementById('am-jam').value;
  const tipe     = document.getElementById('am-tipe').value;
  const catatan  = document.getElementById('am-catatan').value.trim();
  const shiftId  = document.getElementById('am-shift-id')?.value||'';
  const fileEl   = document.getElementById('am-attachment');
  const formData = new FormData();
  formData.append('tanggal', tanggal);
  if (jam) formData.append('jam', jam);
  formData.append('tipe', tipe);
  const jam2 = document.getElementById('am-jam2')?.value||'';
  // ganti_shift: shiftId||catatan_user (backend parse shiftId dari bagian pertama)
  // customer_visit: catatan||jam2=HH:MM jika ada scan kedua
  if (tipe==='ganti_shift') formData.append('catatan', catatan ? shiftId+'||'+catatan : shiftId);
  else if (tipe==='customer_visit'||tipe==='lupa') { const cv=catatan+(jam2?'||jam2='+jam2:''); if(cv) formData.append('catatan',cv); }
  else if (catatan) formData.append('catatan', catatan);
  if (_pendingBlob) formData.append('attachment', _pendingBlob, _pendingFileName);
  else if (_pendingFile) formData.append('attachment', _pendingFile);
  return formData;
}

export async function submitAmConfirmed() {
  const pw       = document.getElementById('am-confirm-pw').value;
  const ceEl     = document.getElementById('am-confirm-err');
  const kirimBtn = document.querySelector('#modal-am-confirm .btn-primary');
  ceEl.classList.remove('show');
  if (!pw) { ceEl.textContent='Password wajib diisi.'; ceEl.classList.add('show'); return; }
  kirimBtn.textContent='Memproses...'; kirimBtn.disabled=true;
  const formData = amFormData();
  formData.append('password', pw);
  const orangLain = atasNama();
  if (orangLain) formData.append('pegawai_pin', orangLain);
  try {
    const res  = await fetch(orangLain ? '/api/absensi-mandiri/admin' : '/api/absensi-mandiri', { method:'POST', headers:{...authHeaders()}, body:formData });
    const json = await res.json();
    if (!json.success) { ceEl.textContent=json.message||'Terjadi kesalahan.'; ceEl.classList.add('show'); return; }
    closeAmConfirm();
    const okEl = document.getElementById('am-ok');
    okEl.textContent=json.message; okEl.classList.add('show');
    resetAmForm();
    showToast(orangLain?'Tersimpan':'Terkirim', json.message);
    await loadMyRequests();
    if (state.authUser?.role==='admin') await loadAdminRequests();
    updatePendingBadge();
  } catch(e) { ceEl.textContent='Gagal terhubung ke server.'; ceEl.classList.add('show'); }
  finally { kirimBtn.textContent='Kirim'; kirimBtn.disabled=false; }
}

export async function loadMyRequests() {
  const el = document.getElementById('am-my-list');
  if (!el) return;
  try {
    const res  = await fetch('/api/absensi-mandiri/mine', { headers:authHeaders() });
    const json = await res.json();
    const data = json.data||[];
    if (json.min_tanggal) { _minSendiri = json.min_tanggal; applyAmMode(); }
    if (!data.length) { el.innerHTML='<div style="color:var(--text-muted);padding:12px 0">Belum ada permintaan.</div>'; return; }
    el.innerHTML = data.map(r=>`
      <div style="border:1px solid var(--border);border-radius:10px;padding:12px;margin-bottom:10px;background:var(--surface2)">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px">
          <div>
            <span style="font-weight:600;color:var(--text)">${escHtml(r.tipe_label)}</span>
            <span style="margin-left:8px;font-size:12px;color:var(--text-muted)">${escHtml(r.tanggal)}${r.jam?' '+escHtml(r.jam.slice(0,5)):''}${r.diisi_oleh?' · diisi admin':''}</span>
          </div>
          <span class="td-status ${r.status==='approved'?'status-hadir':r.status==='rejected'?'status-alpha':'status-terlambat'}" style="font-size:11px;white-space:nowrap">
            ${r.status==='approved'?icon('check-circle')+' Disetujui':r.status==='rejected'?icon('x-circle')+' Ditolak':icon('hourglass')+' Menunggu'}
          </span>
        </div>
        ${(()=>{const {note,jam2}=parseCatatan(r.tipe,r.catatan);const parts=[note,jam2?'Scan 2: '+jam2:''].filter(Boolean);return parts.length?`<div style="font-size:12px;color:var(--text-muted);margin-top:4px">${escHtml(parts.join(' · '))}</div>`:'';})()}
        ${r.review_catatan?`<div style="font-size:12px;color:var(--accent);margin-top:4px">Admin: ${escHtml(r.review_catatan)}</div>`:''}
        ${r.attachment_url?`<a href="#" onclick="openAttachmentModal('${_attachmentId(r)}','${r.attachment_ext||''}');return false" style="font-size:12px;color:var(--accent);display:inline-block;margin-top:4px">Lihat Lampiran</a>`:''}
      </div>`).join('');
  } catch(e) { el.innerHTML='<div style="color:var(--danger)">Gagal memuat.</div>'; }
}

let _amFilterTimer = null;
export function debounceAmFilter() {
  clearTimeout(_amFilterTimer);
  _amFilterTimer = setTimeout(() => loadAdminRequests(), 800);
}

export function populateAmAdminPinSelect() {
  const sel = document.getElementById('am-for');
  if (sel && !_edit) {
    const dipilih = sel.value;
    const sayaPin = String(state.authUser?.pegawai_pin||'');
    sel.innerHTML = `<option value="">${sayaPin?'Saya sendiri':'— pilih karyawan —'}</option>`
      + (state.pegawaiList||[]).filter(p=>String(p.pin)!==sayaPin)
        .map(p=>`<option value="${escHtml(String(p.pin))}">${escHtml(p.nama)}</option>`).join('');
    sel.value = dipilih;
  }
  const dl = document.getElementById('am-admin-nama-list');
  if (!dl) return;
  dl.innerHTML = (state.pegawaiList||[]).map(p=>`<option value="${escHtml(p.nama)}">`).join('');
}

// kode reviewed_by/diisi_oleh (PIN atau username) → nama
function namaPetugas(kode) {
  const p = state.pegawaiList.find(p=>String(p.pin)===String(kode));
  return p ? p.nama : kode;
}

export async function loadAdminRequests() {
  const el     = document.getElementById('am-admin-list');
  const status = document.getElementById('am-admin-filter').value;
  const nama     = (document.getElementById('am-admin-filter-nama')?.value || '').trim().toLowerCase();
  const tglDari  = document.getElementById('am-admin-filter-tgl-dari')?.value || '';
  const tglSampai= document.getElementById('am-admin-filter-tgl-sampai')?.value || '';
  if (!el) return;
  el.innerHTML = '<div style="color:var(--text-muted);font-size:13px">Memuat...</div>';
  try {
    const res  = await fetch(`/api/absensi-mandiri?status=${status}`, { headers:authHeaders() });
    const json = await res.json();
    let data = _adminRows = json.data||[];
    if (nama)     data = data.filter(r => (r.nama||r.pegawai_pin).toLowerCase().includes(nama));
    if (tglDari)  data = data.filter(r => r.tanggal >= tglDari);
    if (tglSampai)data = data.filter(r => r.tanggal <= tglSampai);
    if (!data.length) { el.innerHTML='<div style="color:var(--text-muted);font-size:13px;padding:12px 0">Tidak ada data.</div>'; return; }
    el.innerHTML = `<div style="overflow-x:auto"><table class="settings-table" style="table-layout:fixed;width:100%"><thead><tr>
      <th style="width:13%">Karyawan</th><th style="width:10%">Tanggal</th><th style="width:6%;text-align:center">Jam</th><th style="width:9%">Tipe</th><th style="width:18%">Catatan</th><th style="width:7%;text-align:center">Lampiran</th><th style="width:9%;text-align:center">Status</th><th style="width:28%;text-align:center">Aksi Admin</th>
    </tr></thead><tbody>`+data.map(r=>`
      <tr>
        <td>${escHtml(r.nama||r.pegawai_pin)}${r.diisi_oleh?`<div style="font-size:11px;color:var(--text-muted)">diisi ${escHtml(namaPetugas(r.diisi_oleh))}</div>`:''}</td>
        <td>${escHtml(r.tanggal)}</td>
        <td style="text-align:center">${r.jam?escHtml(r.jam.slice(0,5)):'-'}</td>
        <td><span style="white-space:nowrap">${escHtml(r.tipe_label)}</span></td>
        <td style="font-size:12px;word-break:break-word">${(()=>{const {note,jam2}=parseCatatan(r.tipe,r.catatan);const parts=[note,jam2?'Scan 2: '+jam2:''].filter(Boolean);return parts.length?escHtml(parts.join(' · ')):'-';})()}${r.review_catatan?`<div style="color:var(--accent);margin-top:2px">${escHtml(r.review_catatan)}</div>`:''}${r.riwayat_edit?`<div style="color:var(--text-muted);margin-top:4px;font-size:11px;white-space:pre-line">${escHtml(r.riwayat_edit)}</div>`:''}</td>
        <td style="text-align:center">${r.attachment_url?`<a href="#" onclick="openAttachmentModal('${_attachmentId(r)}','${r.attachment_ext||''}');return false" style="font-size:12px;color:var(--accent)">Lihat</a>`:'-'}</td>
        <td style="text-align:center"><span class="td-status ${r.status==='approved'?'status-hadir':r.status==='rejected'?'status-alpha':'status-terlambat'}" style="font-size:11px">
          ${r.status==='approved'?icon('check-circle')+' Disetujui':r.status==='rejected'?icon('x-circle')+' Ditolak':icon('hourglass')+' Menunggu'}
        </span></td>
        <td style="text-align:center">${r.status==='pending'?`
          <div style="display:flex;flex-direction:column;gap:6px">
            <input type="text" id="am-note-${r.id}" placeholder="Catatan admin (opsional)" style="font-size:11px;padding:4px 8px;border-radius:6px;border:1px solid var(--border);background:var(--surface);color:var(--text);outline:none;width:100%;box-sizing:border-box;text-align:left" />
            <div style="display:flex;gap:6px">
              <button class="btn btn-primary" style="font-size:11px;padding:4px 10px;flex:1" onclick="adminActionMandiri(${r.id},'approve')">${icon('check-circle')} Setuju</button>
              <button class="btn" style="font-size:11px;padding:4px 10px;flex:1;background:var(--danger);color:#fff;border:none;border-radius:8px;cursor:pointer" onclick="adminActionMandiri(${r.id},'reject')">${icon('x-circle')} Tolak</button>
            </div>
            <button class="btn btn-ghost" style="font-size:11px;padding:3px 10px" onclick="editMandiri(${r.id})">${icon('edit')} Edit</button>
          </div>`:r.status==='approved'?`
          <div style="display:flex;flex-direction:column;align-items:center;gap:4px">
            <span style="font-size:11px;color:var(--text-muted)">${r.reviewed_by?(()=>{const p=state.pegawaiList.find(p=>String(p.pin)===String(r.reviewed_by));return 'oleh '+escHtml(p?p.nama:r.reviewed_by);})():''}</span>
            <div style="display:flex;gap:6px">
              <button class="btn btn-ghost" style="font-size:11px;padding:3px 10px" onclick="editMandiri(${r.id})">${icon('edit')} Edit</button>
              <button class="btn btn-ghost" style="font-size:11px;padding:3px 10px" onclick="revokeAndEditMandiri(${r.id})">Batalkan</button>
            </div>
          </div>`:`<span style="font-size:11px;color:var(--text-muted)">${r.reviewed_by?(()=>{const p=state.pegawaiList.find(p=>String(p.pin)===String(r.reviewed_by));return 'oleh '+escHtml(p?p.nama:r.reviewed_by);})():''}</span>`}
        </td>
      </tr>`).join('')+'</tbody></table></div>';
  } catch(e) { el.innerHTML='<div style="color:var(--danger);font-size:13px">Gagal memuat.</div>'; }
}

export async function adminActionMandiri(id, action) {
  const catatan = document.getElementById(`am-note-${id}`)?.value.trim()||'';
  try {
    const res  = await fetch(`/api/absensi-mandiri/${id}/${action}`, {
      method:'POST', headers:{'Content-Type':'application/json',...authHeaders()},
      body:JSON.stringify({catatan})
    });
    const json = await res.json();
    if (!json.success) { alert(json.message); return; }
    showToast(action==='approve'?'Disetujui':'Ditolak', json.message);
    await loadAdminRequests();
    await loadMyRequests();
    updatePendingBadge();
  } catch(e) { alert(e.message); }
}

export async function revokeAndEditMandiri(id) {
  if (!confirm('Batalkan persetujuan ini dan kembalikan ke pending agar bisa disetujui ulang?')) return;
  try {
    const res  = await fetch(`/api/absensi-mandiri/${id}/revoke`, {
      method:'POST', headers:{'Content-Type':'application/json',...authHeaders()}
    });
    const json = await res.json();
    if (!json.success) { alert(json.message); return; }
    showToast('Dibatalkan', json.message);
    await loadAdminRequests();
    await loadMyRequests();
    updatePendingBadge();
  } catch(e) { alert(e.message); }
}
