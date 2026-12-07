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
  openAdminModal, closeAdminModal, showAdminSection, adminInit,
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
  updatePendingBadge, populateAmAdminPinSelect, debounceAmFilter,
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
  document.querySelectorAll('.mobile-nav-item').forEach(el => el.classList.remove('active'));
  const item = document.getElementById(navItemId);
  if (item) item.classList.add('active');
}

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

  // icons
  icon,
  // theme & nav
  toggleTheme, switchTab, setLiveTanggal, switchStab, switchAdminStab,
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
  openAdminModal, closeAdminModal, showAdminSection, switchAdminStab,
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
  toggleAmFields, previewAttachment, initAbsensiMandiri,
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
