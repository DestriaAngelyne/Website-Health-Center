<template>
  <div class="page">
    <div class="topbar">
      <div class="topbar-left">
        <div>
          <h1 class="page-title">Master Obat</h1>
          <p class="page-sub">Daftar obat untuk resep dokter (data demonstrasi, bukan rekomendasi klinis)</p>
        </div>
      </div>
      <div class="topbar-right">
        <button type="button" class="btn-primary" @click="bukaTambah">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
          Tambah Obat
        </button>
      </div>
    </div>

    <div class="filter-bar">
      <div class="search-box">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.35-4.35"/></svg>
        <input v-model="search" type="text" placeholder="Cari nama atau kode obat..." @input="onSearch" />
      </div>
      <span class="count-tag" v-if="!loading">{{ data.length }} obat</span>
    </div>

    <p v-if="galat" class="msg-error">{{ galat }}</p>

    <div class="card">
      <div v-if="loading" class="loading-row"><div class="spinner"></div><span>Memuat data...</span></div>
      <div v-else-if="data.length === 0" class="empty"><p>Belum ada data obat</p></div>
      <div v-else class="table-wrap">
        <table class="tbl">
          <thead>
            <tr>
              <th style="width:48px">No</th>
              <th style="width:120px">Kode</th>
              <th>Nama Obat</th>
              <th style="width:130px">Satuan</th>
              <th style="width:100px">Status</th>
              <th style="width:150px">Aksi</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(item, i) in data" :key="item.id">
              <td class="center muted">{{ i + 1 }}</td>
              <td><span class="code-tag">{{ item.kode_obat }}</span></td>
              <td class="bold">{{ item.nama_obat }}</td>
              <td class="muted">{{ item.satuan }}</td>
              <td><span class="pill" :class="item.aktif ? 'pill-green' : 'pill-red'">{{ item.aktif ? 'Aktif' : 'Nonaktif' }}</span></td>
              <td>
                <div class="actions">
                  <button type="button" class="act act-edit" title="Edit" @click="bukaEdit(item)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 3a2.85 2.83 0 1 1 4 4L7.5 20.5 2 22l1.5-5.5Z"/></svg>
                  </button>
                  <button type="button" class="act act-neutral" :title="item.aktif ? 'Nonaktifkan' : 'Aktifkan'" @click="toggleActive(item)">
                    <svg v-if="item.aktif" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="4.9" y1="4.9" x2="19.1" y2="19.1"/></svg>
                    <svg v-else viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                  </button>
                  <button type="button" class="act act-danger" title="Hapus" @click="hapus(item)">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                  </button>
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <Teleport to="body"><div v-if="showForm" class="modal-bg" @click.self="tutupForm">
      <div class="obt-modal">
        <h2 class="obt-modal-title">{{ editId ? 'Edit Obat' : 'Tambah Obat' }}</h2>

        <label class="fl">Kode obat</label>
        <input v-model="form.kode_obat" class="fi" type="text" maxlength="20" placeholder="Contoh: OBT-016" />
        <p v-if="errors.kode_obat" class="fe">{{ errors.kode_obat[0] }}</p>

        <label class="fl">Nama obat</label>
        <input v-model="form.nama_obat" class="fi" type="text" maxlength="150" placeholder="Contoh: Paracetamol 500 mg" />
        <p v-if="errors.nama_obat" class="fe">{{ errors.nama_obat[0] }}</p>

        <label class="fl">Satuan</label>
        <input v-model="form.satuan" class="fi" type="text" maxlength="30" placeholder="Contoh: tablet, kapsul, botol" />
        <p v-if="errors.satuan" class="fe">{{ errors.satuan[0] }}</p>

        <p v-if="galatForm" class="fe">{{ galatForm }}</p>

        <div class="modal-aksi">
          <button type="button" class="btn-ghost" :disabled="saving" @click="tutupForm">Batal</button>
          <button type="button" class="btn-primary" :disabled="saving" @click="simpan">{{ saving ? 'Menyimpan...' : 'Simpan' }}</button>
        </div>
      </div>
    </div>
  <div v-if="hapusItem" class="modal-bg" @click.self="hapusItem = null"><div class="obt-modal"><h2 class="obt-modal-title">Hapus obat</h2><p>Hapus obat "{{ hapusItem.nama_obat }}"?</p><p v-if="errHapus" class="fe">{{ errHapus }}</p><div class="modal-aksi"><button type="button" class="btn-ghost" @click="hapusItem = null">Batal</button><button type="button" class="btn-primary" @click="eksekusiHapus">Hapus</button></div></div></div></Teleport>
  </div>
</template>

<script setup>
import { ref, onMounted } from 'vue'
import api from '@/services/api'

const data = ref([])
const loading = ref(false)
const search = ref('')
const galat = ref('')
const showForm = ref(false)
const editId = ref(null)
const form = ref({ kode_obat: '', nama_obat: '', satuan: '' })
const errors = ref({})
const galatForm = ref('')
const saving = ref(false)
let t = null
const hapusItem = ref(null); const errHapus = ref('')

async function loadData() {
  loading.value = true
  galat.value = ''
  try {
    const res = await api.get('/superadmin/obat', { params: { q: search.value } })
    data.value = res.data.data
  } catch (e) {
    galat.value = e.response?.data?.message ?? 'Gagal memuat data obat.'
  } finally {
    loading.value = false
  }
}

function onSearch() {
  clearTimeout(t)
  t = setTimeout(loadData, 400)
}

function bukaTambah() {
  editId.value = null
  form.value = { kode_obat: '', nama_obat: '', satuan: '' }
  errors.value = {}; galatForm.value = ''
  showForm.value = true
}

function bukaEdit(item) {
  editId.value = item.id
  form.value = { kode_obat: item.kode_obat, nama_obat: item.nama_obat, satuan: item.satuan }
  errors.value = {}; galatForm.value = ''
  showForm.value = true
}

function tutupForm() {
  if (!saving.value) showForm.value = false
}

async function simpan() {
  saving.value = true; errors.value = {}; galatForm.value = ''
  const payload = {
    kode_obat: form.value.kode_obat.trim(),
    nama_obat: form.value.nama_obat.trim(),
    satuan: form.value.satuan.trim(),
  }
  try {
    if (editId.value) await api.put(`/superadmin/obat/${editId.value}`, payload)
    else await api.post('/superadmin/obat', payload)
    showForm.value = false
    await loadData()
  } catch (e) {
    if (e.response?.status === 422) {
      errors.value = e.response.data?.errors ?? {}
      if (!Object.keys(errors.value).length) galatForm.value = e.response.data?.message ?? 'Data tidak valid.'
    } else {
      galatForm.value = e.response?.data?.message ?? 'Gagal menyimpan data.'
    }
  } finally {
    saving.value = false
  }
}

async function toggleActive(item) {
  try {
    const res = await api.patch(`/superadmin/obat/${item.id}/toggle-active`)
    item.aktif = !!res.data.data.aktif
  } catch {
    galat.value = 'Gagal mengubah status'
  }
}

function hapus(item) {
  errHapus.value = ''; hapusItem.value = item
}

async function eksekusiHapus() {
  const item = hapusItem.value
  errHapus.value = ''
  galat.value = ''
  if (!item) return

  try {
    await api.delete(`/superadmin/obat/${item.id}`); hapusItem.value = null
    await loadData()
  } catch (e) {
    errHapus.value = e.response?.data?.message ?? 'Gagal menghapus data'
  }
}

onMounted(loadData)
</script>

<style scoped>
.page{padding:1.75rem 2rem;background:var(--bg);min-height:100vh;font-family:'Plus Jakarta Sans',system-ui,sans-serif;color:var(--text);}
.topbar{display:flex;align-items:center;justify-content:space-between;margin-bottom:1.5rem;gap:1rem}
.topbar-left{display:flex;align-items:center;gap:.75rem}
.topbar-right{display:flex;align-items:center;gap:.5rem;flex-shrink:0}
.page-title{font-size:1.75rem;font-weight:800;letter-spacing:-.035em;margin:0}.page-sub{font-size:.9rem;color:var(--text2);margin:.3rem 0 0}
.btn-primary{display:inline-flex;align-items:center;gap:.5rem;height:42px;padding:0 1.25rem;border-radius:10px;background:#0d9488;color:#fff;font-size:.9rem;font-weight:700;text-decoration:none;font-family:inherit;border:none;cursor:pointer;transition:all .2s;box-shadow:0 4px 14px rgba(13,148,136,.28)}
.btn-primary svg{width:14px;height:14px}.btn-primary:hover:not(:disabled){background:#0f766e;transform:translateY(-1px)}
.btn-primary:disabled{opacity:.6;cursor:not-allowed}
.btn-ghost{height:42px;padding:0 1.25rem;border-radius:10px;border:1.5px solid var(--border);background:transparent;color:var(--text2);font-weight:700;font-family:inherit;cursor:pointer}
.btn-ghost:hover:not(:disabled){border-color:var(--text2);color:var(--text)}
.filter-bar{display:flex;align-items:center;gap:.75rem;margin-bottom:1rem;flex-wrap:wrap}
.search-box{position:relative;flex:1;min-width:180px;max-width:340px}
.search-box svg{position:absolute;left:.7rem;top:50%;transform:translateY(-50%);width:15px;height:15px;color:var(--text3)}
.search-box input{width:100%;box-sizing:border-box;padding:.65rem .9rem .65rem 2.4rem;border:1.5px solid var(--border);border-radius:10px;background:var(--surface);color:var(--text);font-size:.9rem;font-family:inherit;outline:none;transition:border-color .18s}
.search-box input:focus{border-color:#14b8a6;box-shadow:0 0 0 3px rgba(20,184,166,.1)}.search-box input::placeholder{color:var(--text3)}
.count-tag{font-size:.85rem;color:var(--text3);font-weight:600}
.msg-error{color:#ef4444;margin:0 0 1rem}
.card{background:var(--surface);border:1.5px solid var(--border);border-radius:14px;box-shadow:var(--shadow);overflow:hidden;}
.loading-row{display:flex;align-items:center;justify-content:center;gap:.75rem;padding:3rem;color:var(--text3);font-size:.85rem}
.empty{display:flex;flex-direction:column;align-items:center;gap:.6rem;padding:3rem;color:var(--text3)}
.empty p{margin:0;font-size:.84rem}
.spinner{width:20px;height:20px;border:2px solid var(--border);border-top-color:#14b8a6;border-radius:50%;animation:spin .7s linear infinite;flex-shrink:0}
.table-wrap{overflow-x:auto}
.tbl{width:100%;border-collapse:collapse}
.tbl th{background:var(--surface2);padding:.9rem 1.25rem;text-align:left;font-size:.74rem;font-weight:700;color:var(--text3);text-transform:uppercase;letter-spacing:.07em;border-bottom:1px solid var(--border);white-space:nowrap}
.tbl td{padding:.95rem 1.25rem;border-bottom:1px solid var(--border)}
.tbl tbody tr:last-child td{border-bottom:none}
.tbl tbody tr:hover td{background:var(--surface2)}
.center{text-align:center}.bold{font-weight:600}.muted{color:var(--text2)}
.code-tag{background:var(--surface2);border:1px solid var(--border);padding:.18rem .5rem;border-radius:.35rem;font-family:"SF Mono","Fira Code",monospace;font-size:.8rem;font-weight:600}
.pill{padding:.28rem .75rem;border-radius:7px;font-size:.78rem;font-weight:700}
.pill-green{background:rgba(34,197,94,.12);color:#16a34a}.pill-red{background:rgba(239,68,68,.12);color:#dc2626}
.actions{display:flex;gap:.4rem;flex-wrap:nowrap}
.act{width:32px;height:32px;border-radius:8px;border:1.5px solid var(--border);cursor:pointer;font-family:inherit;transition:all .15s;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;background:var(--surface2);color:var(--text2);text-decoration:none}
.act svg{width:15px;height:15px}
.act-edit:hover{border-color:#0d9488;color:#0d9488;background:rgba(13,148,136,.1)}
.act-neutral:hover{border-color:var(--text2);color:var(--text)}
.act-danger:hover{border-color:#dc2626;color:#dc2626;background:rgba(220,38,38,.1)}
.modal-bg{position:fixed;inset:0;background:rgba(0,0,0,.55);display:flex;align-items:center;justify-content:center;z-index:2000;padding:1rem}
.obt-modal{background:var(--surface,#1e1e2d);color:var(--text,#e5e7eb);border:1.5px solid var(--border,#323248);border-radius:14px;width:min(460px,100%);padding:1.5rem;box-shadow:var(--shadow-md)}
.obt-modal-title{font-size:1.2rem;font-weight:800;margin:0 0 1rem}
.fl{display:block;margin:.85rem 0 .3rem;font-size:.78rem;font-weight:700;color:var(--text2);text-transform:uppercase;letter-spacing:.04em}
.fi{width:100%;box-sizing:border-box;padding:.65rem .85rem;border:1.5px solid var(--border);border-radius:10px;background:var(--surface2);color:var(--text);font-size:.9rem;font-family:inherit;outline:none}
.fi:focus{border-color:#14b8a6}
.fe{color:#ef4444;font-size:.8rem;margin:.3rem 0 0}
.modal-aksi{display:flex;justify-content:flex-end;gap:.6rem;margin-top:1.4rem}
.fi{background:var(--surface2,#2b2b40);color:var(--text,#e5e7eb)}
@keyframes spin{to{transform:rotate(360deg)}}
</style>