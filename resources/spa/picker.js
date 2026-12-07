import { state } from './state.js';
import { escHtml, switchTab, renderAvatar } from './utils.js';
import { authHeaders } from './auth.js';
import { getShiftForPin } from './settings.js';
import { loadPersonalAbsensi } from './table.js';

export async function initPicker() {
  try {
    const res = await fetch('/api/pegawai', { headers: authHeaders() });
    const { data } = await res.json();
    state.pegawaiList = (data || []).filter(p => p.status === 1);
  } catch (e) { state.pegawaiList = []; }
  populatePickerSelect();
}

export function populatePickerSelect() {
  const sel = document.getElementById('picker-select');
  if (sel) {
    sel.innerHTML = `<option value="">Pilih nama karyawan</option>` +
      state.pegawaiList.map(p =>
        `<option value="${escHtml(String(p.pin))}">${escHtml(p.nama)}</option>`
      ).join('');
  }
  const dd = document.getElementById('picker-dropdown');
  if (dd) {
    dd.innerHTML = `<input type="search" class="picker-dd-search" placeholder="Cari nama…" aria-label="Cari karyawan" autocomplete="off">` +
      state.pegawaiList.map(p =>
        `<button type="button" class="picker-dd-item" data-pin="${escHtml(String(p.pin))}" data-nama="${escHtml(p.nama)}">${escHtml(p.nama)}</button>`
      ).join('') +
      `<div class="picker-dd-empty" hidden>Tidak ada yang cocok</div>`;
    dd.onclick = (e) => {
      const b = e.target.closest('.picker-dd-item');
      if (!b) return;
      closePicker();
      selectEmployee(b.dataset.pin, b.dataset.nama);
    };
    dd.oninput = (e) => {
      const q = e.target.value.trim().toLowerCase();
      let shown = 0;
      dd.querySelectorAll('.picker-dd-item').forEach(b => {
        const ok = b.dataset.nama.toLowerCase().includes(q);
        b.hidden = !ok;
        if (ok) shown++;
      });
      dd.querySelector('.picker-dd-empty').hidden = shown > 0;
    };
    dd.onkeydown = (e) => {
      if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
      const nav = [dd.querySelector('.picker-dd-search'), ...dd.querySelectorAll('.picker-dd-item:not([hidden])')];
      const i = nav.indexOf(document.activeElement);
      e.preventDefault();
      nav[e.key === 'ArrowDown' ? Math.min(i + 1, nav.length - 1) : Math.max(i - 1, 0)].focus();
    };
  }
}

export function confirmPickerSelect() {
  const sel = document.getElementById('picker-select');
  if (!sel) return;
  const pin = sel.value;
  if (!pin) { sel.focus(); return; }
  const emp = state.pegawaiList.find(p => String(p.pin) === pin);
  if (emp) selectEmployee(emp.pin, emp.nama);
}

let _pickerOutsideHandler = null;
let _pickerKeyHandler = null;
function closePicker() {
  const dd = document.getElementById('picker-dropdown');
  if (dd) dd.style.display = 'none';
  document.getElementById('btn-ganti-karyawan')?.setAttribute('aria-expanded', 'false');
  document.removeEventListener('mousedown', _pickerOutsideHandler);
  document.removeEventListener('keydown', _pickerKeyHandler);
  _pickerOutsideHandler = _pickerKeyHandler = null;
}
export function showPicker() {
  const dd = document.getElementById('picker-dropdown');
  if (!dd) return;
  if (dd.style.display !== 'none') { closePicker(); return; }
  const trigger = document.getElementById('btn-ganti-karyawan');
  const search = dd.querySelector('.picker-dd-search');
  dd.style.display = 'block';
  trigger.setAttribute('aria-expanded', 'true');
  if (search) { search.value = ''; dd.oninput({ target: search }); }
  const outside = (e) => { if (!dd.contains(e.target) && !trigger.contains(e.target)) closePicker(); };
  const onKey = (e) => { if (e.key === 'Escape') { closePicker(); trigger.focus(); } };
  _pickerOutsideHandler = outside;
  _pickerKeyHandler = onKey;
  setTimeout(() => document.addEventListener('mousedown', outside), 0);
  document.addEventListener('keydown', onKey);
  if (search && matchMedia('(hover: hover)').matches) search.focus();
}

export async function selectEmployee(pin, nama) {
  state.selectedEmployee = { pin, nama };
  document.getElementById('picker-overlay').classList.add('hidden');
  renderAvatar(document.getElementById('p-avatar'), nama, state.pegawaiList.find(p => String(p.pin) === String(pin))?.foto);
  document.getElementById('p-name').textContent = nama;
  updatePersonalMeta();
  switchTab('tab-personal', document.getElementById('tab-btn-personal'));
  await loadPersonalAbsensi();
}

export function updatePersonalMeta() {
  if (!state.selectedEmployee) return;
  const shift = getShiftForPin(state.selectedEmployee.pin);
  const shiftNama = shift ? shift.nama : '-';
  document.getElementById('p-meta').textContent =
    `PIN ${state.selectedEmployee.pin} | Shift: ${shiftNama}`;
}
