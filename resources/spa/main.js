import './app.css';
import './admin-view.css';

// ── IMPORTS ──
import { icon } from './icons.js';
import { state } from './state.js';
import { initClock, toggleTheme, switchTab, switchStab, switchAdminStab } from './utils.js';
import {
  doLogin, doForceChangePw, doLogout,
  loadAuthSession, loadLoginUsers, applyAuthUI,
  setAfterLogin,
} from './auth.js';
import {
  initPicker, populatePickerSelect, confirmPickerSelect,
  showPicker, selectEmployee, updatePersonalMeta,
} from './picker.js';
import { loadAppSettings } from './settings.js';
import { idcardSet, renderIdCardPreview, uploadIdCardDesign, saveIdCardLayout, exportIdCardZip, renderCutoutList, uploadCutout, deleteCutout } from './idcard.js';
import {
  saveSettings, discardSettings, isSettingsDirty,
  renderShiftsTable, openShiftForm, cancelShiftForm, submitShiftForm,
  deleteShift, autoFillBatasNew,
  filterEmpRows, assignShift,
  addHoliday, deleteHoliday,
  toggleOvFields, toggleOvAlasan, toggleOvKaryawan,
  openOvKaryawanPicker, closeOvKaryawanPicker, filterOvPicker,
  toggleOvPin, ovPickerSelectAll, ovPickerClearAll, confirmOvKaryawanPicker,
  addOverride,
  adminResetUserPassword,
  renderDepartmentsCard, addDepartment, removeDepartment, editDepartment, renameDepartment,
} from './settings.js';
import { pollAbsensi, changeMonth, goThisMonth, loadPersonalAbsensi, setLiveTanggal } from './table.js';
import { applyFilter, resetFilter, exportFilter, switchFilterStab, applyBermasalah, toggleBermasalahDetail } from './filter.js';
import {
  openInjectModal, closeInjectModal, toggleInjAlasan,
  confirmInjectModal, openRowHistory, deleteOverride, deleteScanNote,
} from './inject.js';
import {
  openAdminModal, closeAdminModal, showAdminSection, adminInit, toggleAdminNav,
  adminLoadScans, adminEditScanRow, adminCancelScanRow, adminSaveScan, adminDeleteScan,
  adminLoadPegawai, adminEditPegawaiRow, adminCancelPegawaiRow,
  adminSavePegawai, adminDeletePegawai, adminAddPegawai,
  loadSyncDevices, runBackfill, runSetTime, runSyncUserInfo, populateSyncUserSelect, devUserFetch, devUserSetPrivilege,
  openUserSettingsModal, closeSettingsModal, userChangePassword,
  openProfilModal, showAccountSection, saveProfil, uploadFoto, deleteFoto, exportFotoZip,
  cropZoom, cropSave, cropCancel,
} from './admin.js';
import {
  initFaceScan, openFaceScan, closeFaceScan, captureFace,
  faceAddLocation, faceSetLoc, faceRemoveLoc, faceRenderEmps, faceTogglePin, faceResetEnroll, faceSaveSettings,
  faceLihatFotoEnroll, faceLihatFotoScan,
} from './face.js';
import {
  openLaporanModal, closeLaporanModal, generateLaporan,
} from './laporan.js';
import {
  openDashboardModal, closeDashboardModal, switchDashTab,
  loadDashBulanan, loadDashTahunan,
} from './dashboard.js';
import {
  toggleAmFields, previewAttachment, initAbsensiMandiri,
  submitAbsensiMandiri, closeAmConfirm, submitAmConfirmed,
  loadMyRequests, loadAdminRequests, adminActionMandiri, revokeAndEditMandiri,
  updatePendingBadge, populateAmAdminPinSelect, debounceAmFilter, applyAmMode, editMandiri, batalEditMandiri,
  openAttachmentModal, closeAttachmentModal,
} from './absensi-mandiri.js';

// ── MOBILE NAV ──
const _mnavTabMap = {
  'tab-personal': 'tab-btn-personal',
  'tab-live':     'tab-btn-live',
  'tab-mandiri':  'tab-btn-mandiri',
};

function mobileNavSwitch(tabId, navItemId) {
  const desktopBtn = document.getElementById(_mnavTabMap[tabId]);
  switchTab(tabId, desktopBtn || null);
  document.querySelectorAll('.mobile-nav-item').forEach(el => {
    el.classList.remove('active');
    el.removeAttribute('aria-current');
  });
  const item = document.getElementById(navItemId);
  if (item) {
    item.classList.add('active');
    item.setAttribute('aria-current', 'page');
  }
}

// Keterangan warna di tab Absensi Saya: tersembunyi di HP, dibuka lewat tombol ikon.
function toggleLegend() {
  const legend = document.getElementById('personal-legend');
  const btn = document.getElementById('legend-toggle');
  if (!legend || !btn) return;
  const show = legend.classList.toggle('show');
  btn.setAttribute('aria-expanded', String(show));
  btn.setAttribute('aria-label', show ? 'Sembunyikan keterangan warna' : 'Tampilkan keterangan warna');
}

// Menu ☰ header (HP): tombol header tampil sebagai panel yang bisa dibuka-tutup.
function toggleHeaderMenu(force) {
  const menu = document.getElementById('header-menu');
  const btn = document.getElementById('hb-toggle');
  if (!menu || !btn) return;
  const open = typeof force === 'boolean' ? force : !menu.classList.contains('open');
  menu.classList.toggle('open', open);
  btn.setAttribute('aria-expanded', String(open));
  btn.setAttribute('aria-label', open ? 'Tutup menu' : 'Buka menu');
  if (open) [...menu.querySelectorAll('button')].find(b => b.offsetParent !== null)?.focus();
}
document.addEventListener('click', (e) => {
  if (!document.getElementById('header-menu')?.classList.contains('open')) return;
  // composedPath: toggleTheme mengganti isi tombol, jadi e.target sudah terlepas dari DOM.
  const path = e.composedPath();
  if (path.some(n => n.id === 'hb-toggle')) return;
  if (path.some(n => n.id === 'theme-btn')) return; // tema: menu tetap terbuka supaya hasilnya terlihat
  toggleHeaderMenu(false);
});
document.addEventListener('keydown', (e) => {
  if (e.key !== 'Escape' || !document.getElementById('header-menu')?.classList.contains('open')) return;
  toggleHeaderMenu(false);
  document.getElementById('hb-toggle')?.focus();
});
// ── GUARD: unsaved admin settings changes ──
window.addEventListener('beforeunload', (e) => {
  if (isSettingsDirty()) { e.preventDefault(); e.returnValue = ''; }
});
async function doLogoutGuarded() {
  if (isSettingsDirty() && !confirm('Ada perubahan pengaturan yang belum disimpan. Tetap logout? Perubahan akan hilang.')) return;
  await doLogout();
}

// ── EXPOSE TO window (required by inline onclick= in HTML) ──
Object.assign(window, {
  // absen wajah
  openFaceScan, closeFaceScan, captureFace,
  faceAddLocation, faceSetLoc, faceRemoveLoc, faceRenderEmps, faceTogglePin, faceResetEnroll, faceSaveSettings,
  faceLihatFotoEnroll, faceLihatFotoScan,

  // icons
  icon,
  // theme & nav
  toggleTheme, toggleHeaderMenu, switchTab, setLiveTanggal, switchStab, switchAdminStab,
  mobileNavSwitch,

  // auth
  doLogin, doForceChangePw, doLogout: doLogoutGuarded,

  // picker
  confirmPickerSelect, showPicker, changeMonth, goThisMonth, loadPersonalAbsensi,

  // settings — shifts
  openShiftForm, cancelShiftForm, submitShiftForm, deleteShift, autoFillBatasNew,

  // settings — assign
  filterEmpRows, assignShift,

  // settings — holidays
  addHoliday, deleteHoliday,

  // settings — overrides
  toggleOvFields, toggleOvAlasan, toggleOvKaryawan,
  openOvKaryawanPicker, closeOvKaryawanPicker, filterOvPicker,
  toggleOvPin, ovPickerSelectAll, ovPickerClearAll, confirmOvKaryawanPicker,
  addOverride, deleteOverride,

  // settings — password + departemen + save bar
  adminResetUserPassword, saveSettings, discardSettings,
  renderDepartmentsCard, addDepartment, removeDepartment, editDepartment, renameDepartment,

  // filter
  applyFilter, resetFilter, exportFilter,
  switchFilterStab, applyBermasalah, toggleBermasalahDetail,

  // inject
  openInjectModal, closeInjectModal, toggleInjAlasan,
  confirmInjectModal, openRowHistory, deleteScanNote,

  // id card
  idcardSet, renderIdCardPreview, uploadIdCardDesign, saveIdCardLayout, exportIdCardZip,
  renderCutoutList, uploadCutout, deleteCutout,

  // admin page
  applyAmMode, editMandiri, batalEditMandiri,
  openAdminModal, closeAdminModal, showAdminSection, switchAdminStab, toggleAdminNav,
  adminLoadScans, adminEditScanRow, adminCancelScanRow, adminSaveScan, adminDeleteScan,
  adminEditPegawaiRow, adminCancelPegawaiRow, adminSavePegawai,
  adminDeletePegawai, adminAddPegawai,
  loadSyncDevices, runBackfill, runSetTime, runSyncUserInfo, populateSyncUserSelect, devUserFetch, devUserSetPrivilege,
  openUserSettingsModal, closeSettingsModal, userChangePassword,
  openProfilModal, showAccountSection, saveProfil, uploadFoto, deleteFoto, exportFotoZip,
  cropZoom, cropSave, cropCancel,

  // laporan
  openLaporanModal, closeLaporanModal, generateLaporan,

  // dashboard
  openDashboardModal, closeDashboardModal, switchDashTab,
  loadDashBulanan, loadDashTahunan,

  // absensi mandiri
  toggleLegend, toggleAmFields, previewAttachment, initAbsensiMandiri,
  submitAbsensiMandiri, closeAmConfirm, submitAmConfirmed,
  loadMyRequests, loadAdminRequests, adminActionMandiri, revokeAndEditMandiri,
  populateAmAdminPinSelect, debounceAmFilter,
  openAttachmentModal, closeAttachmentModal,
});

// ── afterLogin — defined here to avoid circular dep ──
async function afterLogin() {
  applyAuthUI();
  const dashBtn = document.getElementById('btn-dashboard');
  if (dashBtn) dashBtn.style.display = state.authUser?.role === 'admin' ? '' : 'none';
  await loadAppSettings();
  await initPicker();
  if (state.authUser?.pegawai_pin) {
    const emp = state.pegawaiList.find(p => String(p.pin) === String(state.authUser.pegawai_pin));
    if (emp) selectEmployee(emp.pin, emp.nama);
  }
  updatePendingBadge();
  populateAmAdminPinSelect();
  initFaceScan();
  _startPolling();
}
setAfterLogin(afterLogin);

// ── MODAL close-on-backdrop ──
document.getElementById('modal-settings').addEventListener('click', function(e) {
  if (e.target === this) closeSettingsModal();
});
document.getElementById('modal-am-confirm').addEventListener('click', function(e) {
  if (e.target === this) closeAmConfirm();
});
document.addEventListener('DOMContentLoaded', () => {
  document.getElementById('modal-admin').addEventListener('click', function(e) {
    if (e.target === this) closeAdminModal();
  });
  document.getElementById('modal-laporan').addEventListener('click', function(e) {
    if (e.target === this) closeLaporanModal();
  });
  document.getElementById('modal-dashboard').addEventListener('click', function(e) {
    if (e.target === this) closeDashboardModal();
  });
});

// ── DEFAULT FILTER DATES ──
const todayStr = new Date().toISOString().slice(0, 10);
document.getElementById('f-dari').value   = todayStr;
document.getElementById('f-sampai').value = todayStr;

// ── INIT CLOCK + THEME ──
initClock();

// ── START POLLING ──
let _pollLiveInterval    = null;
let _pollPersonalInterval = null;
let _pollBadgeInterval    = null;

function _startPolling() {
  if (!_pollLiveInterval) {
    pollAbsensi();
    _pollLiveInterval = setInterval(pollAbsensi, 5000);
  }
  if (!_pollPersonalInterval) {
    _pollPersonalInterval = setInterval(() => {
      const isCurrentMonth = state.currentMonth === new Date().toLocaleDateString('sv-SE').slice(0,7);
      if (document.getElementById('tab-personal')?.classList.contains('active') && state.selectedEmployee && isCurrentMonth) {
        loadPersonalAbsensi();
      }
    }, 30000);
  }
  if (!_pollBadgeInterval) {
    _pollBadgeInterval = setInterval(updatePendingBadge, 30000);
  }
}

function _stopPolling() {
  clearInterval(_pollLiveInterval);
  clearInterval(_pollPersonalInterval);
  clearInterval(_pollBadgeInterval);
  _pollLiveInterval    = null;
  _pollPersonalInterval = null;
  _pollBadgeInterval    = null;
}

document.addEventListener('visibilitychange', () => {
  if (document.hidden) {
    _stopPolling();
  } else {
    _startPolling();
    if (document.getElementById('tab-personal')?.classList.contains('active') && state.selectedEmployee) {
      loadPersonalAbsensi();
    }
  }
});

// Esc menutup modal teratas lewat tombol tutupnya sendiri (jadi pembersihan tiap modal tetap jalan).
document.addEventListener('keydown', (e) => {
  if (e.key !== 'Escape') return;
  const open = [...document.querySelectorAll('.modal-overlay.open, .dash-modal-overlay.open')].pop();
  open?.querySelector('.modal-close, .dash-close-btn')?.click();
});

// Fokus pindah ke isi modal saat dibuka, kembali ke pemicu saat ditutup.
const _modalTrigger = new WeakMap();

function _focusFirst(overlay) {
  const focusable = [...overlay.querySelectorAll('[data-focus]')].find(el => el.offsetParent !== null && !el.disabled);
  const field = [...overlay.querySelectorAll('input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea:not([disabled])')].find(el => el.offsetParent !== null);
  const close = [...overlay.querySelectorAll('.modal-close')].find(el => el.offsetParent !== null);
  let target = focusable || field;
  if (!target) {
    target = overlay.querySelector('.modal-box');
    if (target) target.tabIndex = -1;
    else target = close;
  }
  target?.focus({ preventScroll: true });
}

// Latar belakang tidak bisa difokus atau dibaca selama modal terbuka.
const _inertExempt = ['modal-overlay', 'dash-modal-overlay', 'picker-overlay', 'fullscreen-overlay'];

function _syncInert() {
  const on = !!document.querySelector('.modal-overlay.open, .dash-modal-overlay.open');
  for (const el of document.body.children) {
    const tag = el.tagName;
    if (tag === 'SCRIPT' || tag === 'STYLE' || tag === 'LINK' || el.id === 'toast-container') continue;
    if (_inertExempt.some(c => el.classList.contains(c))) continue;
    el.inert = on;
  }
}

function _openOverlay(el) {
  if (_modalTrigger.has(el)) return;
  _modalTrigger.set(el, document.activeElement);
  _syncInert();
  _focusFirst(el);
}

function _closeOverlay(el) {
  _syncInert();
  const trigger = _modalTrigger.get(el);
  _modalTrigger.delete(el);
  if (trigger?.isConnected) trigger.focus({ preventScroll: true });
}

// WebKit tetap memasukkan keturunan visibility:hidden ke pohon aksesibilitas.
function _syncAriaHidden(el) {
  const closed = el.classList.contains('modal-overlay') ? !el.classList.contains('open') : el.classList.contains('hidden');
  el.setAttribute('aria-hidden', closed ? 'true' : 'false');
}

document.querySelectorAll('.modal-overlay, .picker-overlay').forEach(_syncAriaHidden);
_syncInert();

new MutationObserver((records) => {
  for (const rec of records) {
    if (rec.type === 'childList') {
      rec.addedNodes.forEach(node => {
        if (node.nodeType !== 1) return;
        const list = node.matches('.modal-overlay, .picker-overlay') ? [node] : [...node.querySelectorAll('.modal-overlay, .picker-overlay')];
        list.forEach(el => {
          _syncAriaHidden(el);
          if (el.classList.contains('modal-overlay') && el.classList.contains('open')) _openOverlay(el);
        });
      });
      _syncInert();
      continue;
    }
    const el = rec.target;
    if (!el.matches('.modal-overlay, .picker-overlay')) continue;
    _syncAriaHidden(el);
    if (!el.classList.contains('modal-overlay')) continue;
    const wasOpen = rec.oldValue?.split(/\s+/).includes('open');
    const isOpen = el.classList.contains('open');
    if (isOpen && !wasOpen) _openOverlay(el);
    else if (!isOpen && wasOpen) _closeOverlay(el);
  }
}).observe(document.body, {
  childList: true,
  subtree: true,
  attributes: true,
  attributeFilter: ['class'],
  attributeOldValue: true,
});

// Tab tetap berputar di dalam modal yang terbuka.
document.addEventListener('keydown', (e) => {
  if (e.key !== 'Tab') return;
  const overlay = [...document.querySelectorAll('.modal-overlay.open')].pop();
  if (!overlay) return;
  const items = [...overlay.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]):not([type=hidden]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])')]
    .filter(el => el.offsetParent !== null);
  if (!items.length) return;
  const first = items[0];
  const last = items[items.length - 1];
  if (e.shiftKey && document.activeElement === first) {
    e.preventDefault();
    last.focus();
  } else if (!e.shiftKey && document.activeElement === last) {
    e.preventDefault();
    first.focus();
  }
});

// ── BOOT AUTH ──
(async () => {
  const valid = await loadAuthSession();
  if (!valid) {
    await loadLoginUsers();
    document.getElementById('overlay-login').classList.add('show');
    return;
  }
  if (state.authUser?.must_change_password) {
    await loadLoginUsers();
    document.getElementById('overlay-force-pw').classList.add('show');
    setTimeout(() => document.getElementById('fcp-password').focus(), 100);
    return;
  }
  await afterLogin();
})();
