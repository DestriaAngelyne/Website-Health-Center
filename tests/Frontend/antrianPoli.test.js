import assert from 'node:assert/strict'
import test from 'node:test'
import { getJudulPoli } from '../../resources/js/utils/antrianPoli.js'

test('judul tanpa antrean merangkum beberapa sesi aktif', () => {
  assert.equal(getJudulPoli({
    daftarAntrian: [],
    daftarSesi: [{ poli: 'Poli Umum' }, { poli: 'Poli Gigi' }],
    namaPoliFallback: '-',
  }), 'Semua Poli')
})

test('judul sesi terpilih mengikuti poli sesi tersebut', () => {
  assert.equal(getJudulPoli({
    sesiTerpilih: { poli: 'Poli Gigi' },
    daftarAntrian: [{ poli: 'Poli Umum' }],
    daftarSesi: [{ poli: 'Poli Umum' }, { poli: 'Poli Gigi' }],
  }), 'Poli Gigi')
})

test('judul semua sesi mengikuti poli antrean yang ditampilkan', () => {
  assert.equal(getJudulPoli({
    daftarAntrian: [{ poli: 'Poli Umum' }, { poli: 'Poli Gigi' }],
    daftarSesi: [{ poli: 'Poli Umum' }],
  }), 'Semua Poli')
})
