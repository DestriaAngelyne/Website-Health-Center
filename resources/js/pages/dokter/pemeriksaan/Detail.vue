<template>
  <div class="pm-page">
    <router-link to="/dokter/pemeriksaan" class="pm-kembali">&larr; Kembali ke daftar</router-link>

    <p v-if="loading" class="pm-sub">Memuat...</p>
    <p v-else-if="error" class="pm-error">{{ error }}</p>

    <div v-else-if="data" class="pm-grid">
      <div class="pm-box pm-pad">
        <div class="pm-judul">{{ data.nomor }} &middot; {{ data.pasien.nama }}</div>
        <div class="pm-meta">
          {{ data.pasien.no_rm }} &middot; {{ data.pasien.jenis_kelamin === 'L' ? 'Laki-laki' : 'Perempuan' }}<span v-if="data.pasien.umur !== null"> &middot; {{ data.pasien.umur }} th</span>
        </div>
        <div class="pm-meta">
          {{ data.jenis_pasien === 'bpjs' ? 'BPJS' : 'Umum' }}<span v-if="data.jenis_pasien === 'bpjs' && data.pasien.no_bpjs"> ({{ data.pasien.no_bpjs }})</span>
          &middot; {{ data.jenis_kunjungan === 'baru' ? 'Kunjungan baru' : 'Kunjungan lama' }}
        </div>
        <div class="pm-label">Keluhan pasien</div>
        <div class="pm-keluhan">{{ data.keluhan || '-' }}</div>
        <div class="pm-label">Status</div>
        <span class="pm-st" :class="'pm-st-' + data.status">{{ labelStatus }}</span>
      </div>

      <div class="pm-box pm-pad">
        <div class="pm-label">Catatan pemeriksaan</div>

        <div v-if="data.status === 'siap_diperiksa'">
          <p class="pm-sub">Pasien sudah selesai skrining. Mulai pemeriksaan untuk mengisi catatan.</p>
          <button type="button" class="pm-btn pm-btn-utama" :disabled="proses" @click="mulai">Mulai Pemeriksaan</button>
        </div>

        <div v-else-if="data.status === 'diperiksa'">
          <textarea v-model="catatan" class="pm-textarea" rows="7" maxlength="2000" placeholder="Tuliskan hasil pemeriksaan, diagnosis, dan anjuran untuk pasien."></textarea>
          <p class="pm-bantu">Catatan wajib diisi sebelum pemeriksaan diselesaikan. Resep di bawah ikut tersimpan saat Anda menekan tombol di sini.</p>
          <div class="pm-tombol">
            <button type="button" class="pm-btn" :disabled="proses" @click="simpan">Simpan Catatan</button>
            <button type="button" class="pm-btn pm-btn-utama" :disabled="proses || !catatan.trim()" @click="selesai">Selesaikan Pemeriksaan</button>
          </div>
        </div>

        <div v-else>
          <div class="pm-keluhan">{{ data.catatan_dokter || '-' }}</div>
          <p class="pm-bantu">Pemeriksaan ini sudah selesai.</p>
        </div>

        <p v-if="pesan" class="pm-ok">{{ pesan }}</p>
        <p v-if="galat" class="pm-error">{{ galat }}</p>
      </div>

      <div v-if="data.status === 'diperiksa'" class="pm-box pm-pad pm-lebar">
        <div class="pm-label pm-label-atas">Resep obat (opsional)</div>
        <p v-if="resep.length === 0" class="pm-bantu">Belum ada obat. Klik "Tambah Obat" bila pasien perlu diberi resep.</p>

        <div v-for="(row, i) in resep" :key="i" class="pm-resep-row">
          <select v-model="row.obat_id" class="pm-input" aria-label="Obat">
            <option value="">Pilih obat...</option>
            <option v-for="o in opsiObat(row)" :key="o.id" :value="o.id" :disabled="dipakaiBarisLain(o.id, i)">{{ o.nama_obat }}{{ o.satuan ? ' (' + o.satuan + ')' : '' }}</option>
          </select>
          <input v-model="row.dosis" class="pm-input" type="text" maxlength="100" placeholder="Dosis, mis. 500 mg" aria-label="Dosis" />
          <input v-model.number="row.jumlah" class="pm-input" type="number" min="1" max="999" placeholder="Jumlah" aria-label="Jumlah" />
          <input v-model="row.aturan_pakai" class="pm-input" type="text" maxlength="255" placeholder="Aturan pakai, mis. 3 x sehari" aria-label="Aturan pakai" />
          <input v-model="row.keterangan" class="pm-input" type="text" maxlength="500" placeholder="Keterangan (opsional)" aria-label="Keterangan" />
          <button type="button" class="pm-btn pm-btn-hapus" title="Hapus baris" @click="hapusBaris(i)">Hapus</button>
        </div>

        <button type="button" class="pm-btn" :disabled="resep.length >= 20" @click="tambahBaris">+ Tambah Obat</button>
      </div>

      <div v-else-if="data.status === 'selesai'" class="pm-box pm-pad pm-lebar">
        <div class="pm-label pm-label-atas">Resep obat</div>
        <p v-if="!data.resep || data.resep.length === 0" class="pm-bantu">Tidak ada resep untuk pemeriksaan ini.</p>
        <div v-else class="pm-tabel-wrap">
          <table class="pm-tabel">
            <thead>
              <tr><th>No</th><th>Obat</th><th>Dosis</th><th>Jumlah</th><th>Aturan pakai</th><th>Keterangan</th></tr>
            </thead>
            <tbody>
              <tr v-for="(r, i) in data.resep" :key="r.id">
                <td>{{ i + 1 }}</td>
                <td>{{ r.nama_obat }}</td>
                <td>{{ r.dosis }}</td>
                <td>{{ r.jumlah }}<span v-if="r.satuan"> {{ r.satuan }}</span></td>
                <td>{{ r.aturan_pakai }}</td>
                <td>{{ r.keterangan || '-' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import api from '@/services/api'

const route = useRoute()
const router = useRouter()
const id = route.params.id

const data = ref(null)
const catatan = ref('')
const resep = ref([])
const daftarObat = ref([])
const loading = ref(true)
const proses = ref(false)
const error = ref('')
const pesan = ref('')
const galat = ref('')

const LABEL = { siap_diperiksa: 'Siap Diperiksa', diperiksa: 'Sedang Diperiksa', selesai: 'Selesai' }
const labelStatus = computed(() => LABEL[data.value?.status] ?? data.value?.status)

function pesanError(e) {
  const er = e.response?.data?.errors
  if (er) {
    const pertama = Object.values(er)[0]
    if (Array.isArray(pertama) && pertama[0]) return pertama[0]
  }
  return e.response?.data?.message || 'Terjadi kesalahan.'
}

function isiDariData() {
  catatan.value = data.value.catatan_dokter ?? ''
  resep.value = (data.value.resep ?? []).map(r => ({
    obat_id: r.obat_id ?? '',
    dosis: r.dosis ?? '',
    jumlah: r.jumlah ?? 1,
    aturan_pakai: r.aturan_pakai ?? '',
    keterangan: r.keterangan ?? '',
  }))
}

async function muatObat() {
  try {
    const res = await api.get('/dokter/obat')
    daftarObat.value = res.data.data
  } catch {
    galat.value = 'Gagal memuat daftar obat.'
  }
}

// Obat yang sudah tersimpan tetapi kini dinonaktifkan tetap tampil agar baris tidak kosong.
function opsiObat(row) {
  const ada = daftarObat.value.some(o => Number(o.id) === Number(row.obat_id))
  if (!row.obat_id || ada) return daftarObat.value
  const tersimpan = (data.value?.resep ?? []).find(r => Number(r.obat_id) === Number(row.obat_id))
  return [...daftarObat.value, { id: row.obat_id, nama_obat: (tersimpan?.nama_obat ?? 'Obat') + ' (nonaktif)', satuan: '' }]
}

function dipakaiBarisLain(obatId, indeks) {
  return resep.value.some((r, j) => j !== indeks && r.obat_id !== '' && Number(r.obat_id) === Number(obatId))
}

function tambahBaris() {
  resep.value.push({ obat_id: '', dosis: '', jumlah: 1, aturan_pakai: '', keterangan: '' })
}

function hapusBaris(i) {
  resep.value.splice(i, 1)
}

// Baris yang sama sekali kosong diabaikan; baris lain harus lengkap.
function siapkanResep() {
  const hasil = []
  for (let i = 0; i < resep.value.length; i++) {
    const r = resep.value[i]
    const kosong = r.obat_id === '' && !String(r.dosis).trim() && !String(r.aturan_pakai).trim() && !String(r.keterangan).trim()
    if (kosong) continue
    if (r.obat_id === '' || !String(r.dosis).trim() || !String(r.aturan_pakai).trim() || !(Number(r.jumlah) >= 1)) {
      throw new Error(`Lengkapi data obat pada baris ${i + 1} (obat, dosis, jumlah, dan aturan pakai), atau hapus barisnya.`)
    }
    hasil.push({
      obat_id: Number(r.obat_id),
      dosis: String(r.dosis).trim(),
      jumlah: Number(r.jumlah),
      aturan_pakai: String(r.aturan_pakai).trim(),
      keterangan: String(r.keterangan).trim() || null,
    })
  }
  return hasil
}

async function muat() {
  try {
    const res = await api.get(`/dokter/pemeriksaan/${id}`)
    data.value = res.data.data
    isiDariData()
    if (data.value.status === 'diperiksa') await muatObat()
  } catch (e) {
    error.value = e.response?.status === 404 ? 'Antrean tidak ditemukan atau bukan milik Anda.' : (e.response?.data?.message || 'Gagal memuat data.')
  } finally {
    loading.value = false
  }
}

async function jalankan(fn) {
  proses.value = true; pesan.value = ''; galat.value = ''
  try { await fn() } catch (e) { galat.value = e.response ? pesanError(e) : (e.message || 'Terjadi kesalahan.') } finally { proses.value = false }
}

const mulai = () => jalankan(async () => {
  const res = await api.patch(`/dokter/pemeriksaan/${id}/mulai`)
  data.value = res.data.data
  isiDariData()
  await muatObat()
})

const simpan = () => jalankan(async () => {
  const res = await api.patch(`/dokter/pemeriksaan/${id}/catatan`, { catatan_dokter: catatan.value, resep: siapkanResep() })
  data.value = res.data.data
  isiDariData()
  pesan.value = 'Catatan dan resep tersimpan.'
})

const selesai = () => jalankan(async () => {
  const payload = { catatan_dokter: catatan.value, resep: siapkanResep() }
  if (!confirm('Selesaikan pemeriksaan pasien ini? Pasien akan menerima notifikasi selesai.')) return
  await api.patch(`/dokter/pemeriksaan/${id}/selesai`, payload)
  router.push('/dokter/pemeriksaan')
})

onMounted(muat)
</script>

<style scoped>
.pm-page { padding: .5rem 0; }
.pm-kembali { display: inline-block; margin-bottom: 1rem; text-decoration: none; opacity: .8; }
.pm-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 1.25rem; }
.pm-lebar { grid-column: 1 / -1; }
.pm-box { border: 1.5px solid rgba(128,128,128,.3); border-radius: 12px; }
.pm-pad { padding: 1.25rem; }
.pm-judul { font-size: 1.25rem; font-weight: 800; margin-bottom: .25rem; }
.pm-meta { font-size: .85rem; opacity: .75; margin-bottom: .15rem; }
.pm-label { margin-top: 1rem; margin-bottom: .35rem; font-size: .75rem; text-transform: uppercase; letter-spacing: .04em; opacity: .65; font-weight: 700; }
.pm-label-atas { margin-top: 0; }
.pm-keluhan { white-space: pre-wrap; }
.pm-sub { opacity: .75; }
.pm-textarea { width: 100%; padding: .75rem; border-radius: 10px; border: 1.5px solid rgba(128,128,128,.4); background: transparent; color: inherit; font: inherit; resize: vertical; }
.pm-bantu { font-size: .8rem; opacity: .7; margin: .4rem 0 0; }
.pm-tombol { display: flex; gap: .75rem; margin-top: 1rem; flex-wrap: wrap; }
.pm-btn { display: inline-block; padding: .55rem 1rem; border-radius: 10px; border: 1.5px solid rgba(128,128,128,.4); background: transparent; color: inherit; font-weight: 600; cursor: pointer; text-decoration: none; }
.pm-btn:disabled { opacity: .5; cursor: not-allowed; }
.pm-btn-utama { background: #0ea5e9; border-color: #0ea5e9; color: #fff; }
.pm-btn-hapus { color: #ef4444; border-color: rgba(239,68,68,.5); }
.pm-st { padding: .25rem .7rem; border-radius: 999px; font-size: .75rem; font-weight: 700; }
.pm-st-siap_diperiksa { background: rgba(14,165,233,.16); color: #0ea5e9; }
.pm-st-diperiksa { background: rgba(245,158,11,.16); color: #f59e0b; }
.pm-st-selesai { background: rgba(34,197,94,.16); color: #22c55e; }
.pm-error { color: #ef4444; margin-top: .75rem; }
.pm-ok { color: #22c55e; margin-top: .75rem; }
.pm-resep-row { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: .5rem; align-items: center; padding: .75rem; margin-bottom: .6rem; border: 1.5px dashed rgba(128,128,128,.35); border-radius: 10px; }
.pm-input { width: 100%; box-sizing: border-box; padding: .55rem .7rem; border-radius: 10px; border: 1.5px solid rgba(128,128,128,.4); background: transparent; color: inherit; font: inherit; }
.pm-input option { color: #1e1e2d; background: #fff; }
.pm-input option:disabled { color: #9ca3af; }
.pm-tabel-wrap { overflow-x: auto; }
.pm-tabel { width: 100%; border-collapse: collapse; }
.pm-tabel th, .pm-tabel td { text-align: left; padding: .6rem .75rem; border-bottom: 1px solid rgba(128,128,128,.25); }
.pm-tabel th { font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; opacity: .65; }
</style>