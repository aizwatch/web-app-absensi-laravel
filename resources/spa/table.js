import { state } from './state.js';
import { escHtml, fmtTime, formatTanggal, showToast, setStatus, isSetengahHari, deriveStatus, HARI, HARI_LABELS } from './utils.js';
import { authHeaders } from './auth.js';
import { getShiftForPin } from './settings.js';
import { icon } from './icons.js';

export const POLL_INTERVAL = 5000;

const STATUS_ICONS = {
  hadir:'check-circle', telat:'clock', setengah:'alert-triangle', 'missing-pulang':'x-circle',
  alpha:'x', belum:'clock', catatan:'file-text', override:'check-circle', 'pulang-awal':'log-out',
};

// Admin: lihat Live untuk tanggal lain (null/hari ini = live normal)
export function setLiveTanggal(tgl) {
  const today = new Date().toLocaleDateString('sv-SE');
  state.liveTanggal = tgl && tgl !== today ? tgl : null;
  state.prevPins = null; state.prevTotal = 0;
  const d = state.liveTanggal ? new Date(state.liveTanggal+'T00:00:00') : new Date();
  document.getElementById('tanggal-hari-ini').textContent =
    d.toLocaleDateString('id-ID', { weekday:'long', year:'numeric', month:'long', day:'numeric' });
  pollAbsensi();
}

export async function pollAbsensi() {
  const tgl = state.liveTanggal;
  try {
    const url  = tgl ? `/api/absensi/filter?tanggal_dari=${tgl}&tanggal_sampai=${tgl}` : '/api/absensi/hari-ini';
    const res  = await fetch(url, { headers: authHeaders() });
    const json = await res.json();
    if (!json.success) throw new Error();
    if (tgl !== state.liveTanggal) return; // tanggal diganti saat fetch berjalan
    const { data, total } = json;
    renderTable('live-tbody', data, true);
    updateStats(data);
    updateLastUpdate(new Date().toISOString());
    document.getElementById('badge-total').textContent = `${total} karyawan`;
    if (!tgl && state.prevPins && state.prevTotal > 0) {
      const newEntry = data.find(r => r.scan_masuk && !state.prevPins.has(String(r.pin)));
      if (newEntry) showToast('Update Absensi', `${newEntry.nama||'PIN '+newEntry.pin}`);
    }
    state.prevPins  = new Set(data.filter(r=>r.scan_masuk).map(r=>String(r.pin)));
    state.prevTotal = total;
    if (!state.pollOnline) { state.pollOnline = true; setStatus(true); }
  } catch (_) {
    if (state.pollOnline) { state.pollOnline = false; setStatus(false); }
  }
}

export function timeCell(val, type, shift) {
  if (!val) return `<span class="td-time empty">-</span>`;
  if (type==='masuk') {
    const batas        = shift&&shift.batas_terlambat ? shift.batas_terlambat+':00' : null;
    if (isSetengahHari(val, shift&&shift.batas_setengah_hari)) return `<span class="cell-very-late">${fmtTime(val)}</span>`;
    if (batas&&val>=batas)   return `<span class="cell-late">${fmtTime(val)}</span>`;
    return `<span class="td-time cell-ok">${fmtTime(val)}</span>`;
  }
  if (type==='pulang') {
    const pulang = ((shift&&(shift.jam_pulang_resmi||shift.jam_pulang))||'17:00')+':00';
    return val<pulang
      ? `<span class="cell-early">${fmtTime(val)}</span>`
      : `<span class="td-time cell-ok">${fmtTime(val)}</span>`;
  }
  return `<span class="td-time">${fmtTime(val)}</span>`;
}

export function renderTable(tbodyId, data, isLive) {
  const tbody = document.getElementById(tbodyId);
  const scannedRows = (data||[]).map((row,i)=>{
    const shift    = getShiftForPin(row.pin);
    const absent   = !row.scan_masuk&&!row.scan_pulang;
    const rowClass = absent?'row-absent':(i===0&&isLive&&state.prevTotal>0?'new-entry':'');
    const durasi   = row.durasi_istirahat;
    const durasiCell=durasi!=null?`<span class="td-durasi${durasi===0?' zero':''}">${durasi}</span>`:`<span class="td-durasi zero">-</span>`;
    const ist1Only=row.scan_istirahat1&&!row.scan_istirahat2;
    const ist2Only=!row.scan_istirahat1&&row.scan_istirahat2;
    const istIncomplete=row.has_ist_window&&(ist1Only||ist2Only);
    const ist1Cell=istIncomplete?`<span class="cell-ist-incomplete">${fmtTime(row.scan_istirahat1||row.scan_istirahat2)}</span>`:timeCell(row.scan_istirahat1,'ist',shift);
    const ist2Cell=istIncomplete?`<span class="td-time empty">-</span>`:timeCell(row.scan_istirahat2,'ist',shift);
    const liveHari=row.tanggal?HARI_LABELS[new Date(row.tanggal+'T00:00:00').getDay()]:'-';
    return `<tr class="${rowClass}">
      <td class="td-tanggal" data-label="">${formatTanggal(row.tanggal)}</td>
      <td class="td-hari-live" data-label="Hari">${liveHari}</td>
      <td data-label="Nama"><div class="td-name">${escHtml(row.nama||'-')}</div></td>
      <td data-label="Masuk">${timeCell(row.scan_masuk,'masuk',shift)}</td>
      <td data-label="Mulai Istirahat">${ist1Cell}</td><td data-label="Selesai Istirahat">${ist2Cell}</td>
      <td data-label="Pulang">${timeCell(row.scan_pulang,'pulang',shift)}</td>
      <td data-label="Durasi Istirahat">${durasiCell}</td>
    </tr>`;
  });

  let absentRows = [];
  if (isLive && state.pegawaiList && state.pegawaiList.length) {
    const scannedPins = new Set((data||[]).map(r=>String(r.pin)));
    const todayStr = new Date().toLocaleDateString('sv-SE');
    const todayHari = HARI_LABELS[new Date().getDay()];
    absentRows = state.pegawaiList
      .filter(p => !scannedPins.has(String(p.pin)))
      .map(p => `<tr class="row-belum-absen">
        <td class="td-tanggal" data-label="">${formatTanggal(todayStr)}</td>
        <td class="td-hari-live" data-label="Hari">${todayHari}</td>
        <td data-label="Nama"><div class="td-name">${escHtml(p.nama||'-')}</div></td>
        <td colspan="5" data-label="" style="text-align:center;font-size:12px;opacity:0.7">Belum Absen</td>
      </tr>`);
  }

  const allRows = [...scannedRows, ...absentRows];
  if (!allRows.length) {
    tbody.innerHTML=`<tr><td colspan="8"><div class="empty-state"><div class="empty-icon">${icon('clipboard-list')}</div><div class="empty-text">Belum ada data absensi</div></div></td></tr>`;
    return;
  }
  tbody.innerHTML = allRows.join('');
}

export function updateStats(data) {
  const total=state.pegawaiList.length||data.length;
  const sudahMasuk=data.filter(r=>r.scan_masuk).length;
  const sudahPulang=data.filter(r=>r.scan_pulang).length;
  const terlambat=data.filter(r=>{
    if(!r.scan_masuk) return false;
    const shift=getShiftForPin(r.pin);
    const batas=shift&&shift.batas_terlambat?shift.batas_terlambat+':00':null;
    return batas?r.scan_masuk>=batas:false;
  }).length;
  const durasiList=data.filter(r=>r.durasi_istirahat!=null&&r.durasi_istirahat>0).map(r=>r.durasi_istirahat);
  const avgIst=durasiList.length?Math.round(durasiList.reduce((a,b)=>a+b,0)/durasiList.length):null;
  document.getElementById('stat-total').textContent  =total;
  document.getElementById('stat-in').textContent     =sudahMasuk;
  document.getElementById('stat-out').textContent    =sudahPulang;
  document.getElementById('stat-late').textContent   =terlambat;
  document.getElementById('stat-avg-ist').textContent=avgIst!=null?avgIst+' mnt':'-';
}

export function updateLastUpdate(ts) {
  document.getElementById('last-update').textContent='Update: '+new Date(ts).toLocaleTimeString('id-ID');
}

let personalSeq=0;
const thisMonth=()=>new Date().toLocaleDateString('sv-SE').slice(0,7);

export async function loadPersonalAbsensi() {
  if (!state.selectedEmployee) return;
  const my=++personalSeq;
  const wrap=document.getElementById('personal-wrap');
  const [year,month]=state.currentMonth.split('-').map(Number);
  const label=new Date(year,month-1,1).toLocaleDateString('id-ID',{month:'long',year:'numeric'});
  document.getElementById('p-month-label').textContent=label;
  document.getElementById('p-table-month').textContent=label;
  document.getElementById('p-next-month').disabled=state.currentMonth>=thisMonth();
  const loading=document.createElement('div');
  loading.className='loading-overlay';
  loading.setAttribute('role','status');
  loading.innerHTML=`<div class="spinner"></div><div class="loading-text">Memuat ${escHtml(label)}…</div>`;
  wrap.appendChild(loading);
  try {
    const res=await fetch(`/api/absensi/karyawan/${encodeURIComponent(state.selectedEmployee.pin)}?bulan=${state.currentMonth}`,{headers:authHeaders()});
    const json=await res.json();
    if(my!==personalSeq) return;
    if(!res.ok||!json.success) throw new Error();
    renderPersonalTable(json.data||[]);
  } catch(_) {
    if(my!==personalSeq) return;
    ['ps-total','ps-hadir','ps-telat','ps-alpha','p-badge'].forEach(id=>document.getElementById(id).textContent='-');
    document.getElementById('personal-tbody').innerHTML=
      `<tr><td colspan="8"><div class="empty-state"><div class="empty-text">Data ${escHtml(label)} gagal dimuat. Periksa koneksi lalu coba lagi.</div><button class="btn btn-ghost" style="margin-top:12px" onclick="loadPersonalAbsensi()">Coba lagi</button></div></td></tr>`;
  } finally {
    if(wrap.contains(loading)) wrap.removeChild(loading);
  }
}

export function changeMonth(delta) {
  let [y,m]=state.currentMonth.split('-').map(Number);
  m+=delta;
  if(m>12){m=1;y++;} if(m<1){m=12;y--;}
  const next=`${y}-${String(m).padStart(2,'0')}`;
  if(next>thisMonth()) return;
  state.currentMonth=next;
  loadPersonalAbsensi();
}

export function goThisMonth() {
  if(state.currentMonth===thisMonth()) return;
  state.currentMonth=thisMonth();
  loadPersonalAbsensi();
}

function renderPersonalLegend(shift) {
  const el=document.getElementById('personal-legend');
  if(!el) return;
  const batas=shift&&shift.batas_terlambat?shift.batas_terlambat:'08:06';
  const setengah=shift&&shift.batas_setengah_hari?shift.batas_setengah_hari:'08:30';
  const pulang=(shift&&(shift.jam_pulang_resmi||shift.jam_pulang))||'17:00';
  const item=(cls,text)=>`<div class="legend-item"><div class="legend-dot ${cls}"></div>${escHtml(text)}</div>`;
  el.innerHTML=[
    item('ld-hadir','Hadir'),
    item('ld-libur','Libur'),
    item('ld-telat','Terlambat ≥ '+batas),
    item('ld-setengah','½ hari ≥ '+setengah),
    item('ld-pulang','Pulang awal < '+pulang),
    item('ld-ist','Istirahat hanya 1x scan'),
  ].join('');
}

export function renderPersonalTable(data) {
  const tbody=document.getElementById('personal-tbody');
  const [year,month]=state.currentMonth.split('-').map(Number);
  const daysInMonth=new Date(year,month,0).getDate();
  const map={};
  for(const r of data) map[r.tanggal]=r;
  const shift=state.selectedEmployee?getShiftForPin(state.selectedEmployee.pin):null;
  renderPersonalLegend(shift);
  if(!data.length){
    const label=new Date(year,month-1,1).toLocaleDateString('id-ID',{month:'long',year:'numeric'});
    tbody.innerHTML=`<tr><td colspan="8"><div class="empty-state"><div class="empty-icon">${icon('clipboard-list')}</div><div class="empty-text">Belum ada data scan untuk ${escHtml(label)}. Pilih bulan lain di atas.</div></div></td></tr>`;
    ['ps-total','ps-hadir','ps-telat','ps-alpha'].forEach(id=>document.getElementById(id).textContent='-');
    document.getElementById('p-badge').textContent='0 hari kerja';
    return;
  }
  const todayStr=new Date().toLocaleDateString('sv-SE');
  let totalKerja=0,hadir=0,telat=0,alpha=0;
  const rows=[];
  for(let d=1;d<=daysInMonth;d++){
    const dateStr=`${state.currentMonth}-${String(d).padStart(2,'0')}`;
    const dayOfWeek=new Date(dateStr+'T00:00:00').getDay();
    const hariKerja=shift?(shift.hari_kerja||[1,2,3,4,5,6]):[1,2,3,4,5,6];
    const isWeekend=!hariKerja.includes(dayOfWeek);
    const holiday=state.appHolidays.find(h=>h.tanggal===dateStr)||null;
    const isHoliday=!!holiday;
    const isFuture=dateStr>todayStr;
    const isToday=dateStr===todayStr;
    const isPast=!isWeekend&&!isHoliday&&!isFuture&&!isToday;
    const row=map[dateStr];
    const countsToday=isToday&&row&&row.scan_masuk;
    if(!isWeekend&&!isHoliday&&!isFuture&&(!isToday||countsToday)){
      totalKerja++;
      if(row&&row.scan_masuk){
        hadir++;
        const batas=shift&&shift.batas_terlambat?shift.batas_terlambat+':00':null;
        if(batas&&row.scan_masuk>=batas) telat++;
      } else if(row&&row.catatan) { /* keterangan - skip alpha */ }
      else { alpha++; }
    }
    const ist1Only=row&&row.scan_istirahat1&&!row.scan_istirahat2;
    const istIncomplete=(row&&row.has_ist_window)&&(ist1Only||(row&&!row.scan_istirahat1&&row.scan_istirahat2));
    const ist1Cell=!row?`<span class="td-time empty">-</span>`
      :istIncomplete?`<span class="cell-ist-incomplete">${fmtTime(row.scan_istirahat1||row.scan_istirahat2)}</span>`
      :timeCell(row?row.scan_istirahat1:null,'ist',shift);
    const ist2Cell=!row||istIncomplete?`<span class="td-time empty">-</span>`:timeCell(row?row.scan_istirahat2:null,'ist',shift);
    const durasi=row&&row.durasi_istirahat!=null
      ?`<span class="td-durasi${row.durasi_istirahat===0?' zero':''}">${row.durasi_istirahat}</span>`
      :`<span class="td-durasi zero">-</span>`;
    let statusHtml;
    if(isWeekend) statusHtml=`<span class="td-status status-libur">Libur</span>`;
    else if(isHoliday) statusHtml=`<span class="td-status status-libur" title="${escHtml(holiday.nama)}">${icon('calendar')} ${escHtml(holiday.nama)}</span>`;
    else if(isFuture) statusHtml=`<span class="td-status status-future">-</span>`;
    else {
      const s=deriveStatus(row,shift,{isToday});
      const tone=s.key==='override'&&row.override.tipe==='pulang_awal'?'pulang-awal':s.key;
      statusHtml=`<span class="td-status status-${tone}" title="${escHtml(s.text)}">${icon(STATUS_ICONS[tone])} ${escHtml(s.text)}</span>`;
    }
    const _injRowPin=row?String(row.pin):(state.selectedEmployee?String(state.selectedEmployee.pin):null);
    const _injRowNama=row?(row.nama||''):(state.selectedEmployee?(state.selectedEmployee.nama||''):'');
    const adminBtns=(!isWeekend&&!isHoliday&&!isFuture&&state.authUser?.role==='admin'&&_injRowPin)
      ?`<span class="row-actions">
           <button class="btn-icon" title="Koreksi" aria-label="Koreksi absensi ${dateStr}" onclick="openInjectModal('${escHtml(_injRowPin)}','${dateStr}','${escHtml(_injRowNama)}')">${icon('pencil')}</button>
           <button class="btn-icon" title="Riwayat" aria-label="Riwayat absensi ${dateStr}" onclick="openRowHistory('${escHtml(_injRowPin)}','${dateStr}','${escHtml(_injRowNama)}')">${icon('history')}</button>
         </span>`:'';
    const todayAttr=dateStr===todayStr?' data-today="1"':'';
    const hasScan=!!(row&&(row.scan_masuk||row.scan_istirahat1||row.scan_istirahat2||row.scan_pulang));
    rows.push(`<tr class="${(isWeekend||isHoliday||isFuture)?'td-weekend':''}${hasScan?'':' no-scans'}"${todayAttr}>
      <td class="td-tanggal" data-label="">${formatTanggal(dateStr)}</td>
      <td class="td-hari" data-label="Hari" style="font-size:12px;color:var(--text-muted)"><span class="hari-full">${HARI[dayOfWeek]}</span><span class="hari-short">${HARI_LABELS[dayOfWeek]}</span></td>
      <td data-label="Masuk">${timeCell(row?row.scan_masuk:null,'masuk',shift)}</td>
      <td data-label="Istirahat" ${isPast&&row&&row.scan_masuk&&row.has_ist_window&&(!row.scan_istirahat1||!row.scan_istirahat2)?'class="cell-missing"':''}>${ist1Cell}</td><td data-label="Kembali" ${isPast&&row&&row.scan_masuk&&row.has_ist_window&&(!row.scan_istirahat1||!row.scan_istirahat2)?'class="cell-missing"':''}>${ist2Cell}</td>
      <td data-label="Pulang" ${isPast&&row&&row.scan_masuk&&!row.scan_pulang?'class="cell-missing"':''}>${timeCell(row?row.scan_pulang:null,'pulang',shift)}</td>
      <td data-label="Durasi" data-unit="${row&&row.durasi_istirahat!=null?' mnt':''}">${durasi}</td>
      <td data-label="Status">${statusHtml}${adminBtns}</td>
    </tr>`);
  }
  tbody.innerHTML=rows.join('');
  document.getElementById('p-badge').textContent=`${totalKerja} hari kerja`;
  document.getElementById('ps-total').textContent=totalKerja;
  document.getElementById('ps-hadir').textContent=hadir;
  document.getElementById('ps-telat').textContent=telat;
  document.getElementById('ps-alpha').textContent=alpha;
}
