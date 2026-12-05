import { test } from 'node:test';
import assert from 'node:assert/strict';
import { deriveStatus } from './utils.js';

const shift = { batas_terlambat: '08:06', batas_setengah_hari: '08:30', jam_pulang_resmi: '17:00' };
const row = (over = {}) => ({ scan_masuk: '07:58:00', scan_pulang: '17:03:00', ...over });
const key = (r, opts = {}) => deriveStatus(r, shift, opts).key;

test('hari ini tanpa scan = belum', () => assert.equal(key(null, { isToday: true }), 'belum'));
test('hari lampau tanpa scan = alpha', () => assert.equal(key(null), 'alpha'));
test('catatan menang atas alpha', () => assert.equal(key({ catatan: 'Sakit (surat dokter)' }), 'catatan'));
test('override menang atas hadir', () => assert.equal(key(row({ override: { nama: 'Pulang Awal' } })), 'override'));
test('08:06 tepat = telat', () => assert.equal(key(row({ scan_masuk: '08:06:00' })), 'telat'));
test('08:30 masih telat', () => assert.equal(key(row({ scan_masuk: '08:30:00' })), 'telat'));
test('08:31 = setengah', () => assert.equal(key(row({ scan_masuk: '08:31:00' })), 'setengah'));
test('tanpa scan pulang (hari lampau) = missing-pulang', () => assert.equal(key(row({ scan_pulang: null })), 'missing-pulang'));
test('pulang sebelum jam resmi = pulang-awal', () => assert.equal(key(row({ scan_pulang: '16:45:00' })), 'pulang-awal'));
test('hari ini tanpa scan pulang = hadir', () => assert.equal(key(row({ scan_pulang: null }), { isToday: true }), 'hadir'));
test('normal = hadir', () => assert.equal(key(row()), 'hadir'));
