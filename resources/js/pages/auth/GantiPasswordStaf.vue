<template>
  <div class="d-flex flex-center p-5 bg-light" style="min-height:100vh">
    <div class="card shadow-sm w-100" style="max-width:480px">
      <div class="card-body p-10">
        <h1 class="fw-bold fs-3 text-gray-900 mb-2">Ganti Password</h1>
        <p class="text-gray-600 fs-7 mb-7">
          Akun Anda dibuat atau direset oleh administrator dengan password sementara. Demi keamanan,
          buat password baru sebelum melanjutkan.
        </p>

        <div v-if="berhasil" class="alert alert-success py-3 fs-7">
          Password berhasil diubah. Mengarahkan ke dashboard...
        </div>
        <div v-if="pesanUmum" class="alert alert-danger py-3 fs-7">{{ pesanUmum }}</div>

        <form @submit.prevent="kirim">
          <div class="mb-5">
            <label class="form-label required fw-semibold">Password Sementara</label>
            <div class="input-group">
              <input v-model="form.password_lama" :type="lihat.lama ? 'text' : 'password'"
                class="form-control form-control-solid" autocomplete="off"
                :class="{ 'is-invalid': errors.password_lama }" placeholder="Password dari administrator" />
              <button type="button" class="btn btn-light" @click="lihat.lama = !lihat.lama">
                {{ lihat.lama ? 'Sembunyikan' : 'Tampilkan' }}
              </button>
            </div>
            <div v-if="errors.password_lama" class="text-danger fs-7 mt-1">{{ errors.password_lama }}</div>
          </div>

          <div class="mb-5">
            <label class="form-label required fw-semibold">Password Baru</label>
            <div class="input-group">
              <input v-model="form.password_baru" :type="lihat.baru ? 'text' : 'password'"
                class="form-control form-control-solid" autocomplete="new-password"
                :class="{ 'is-invalid': errors.password_baru }" placeholder="Minimal 8 karakter" />
              <button type="button" class="btn btn-light" @click="lihat.baru = !lihat.baru">
                {{ lihat.baru ? 'Sembunyikan' : 'Tampilkan' }}
              </button>
            </div>
            <div v-if="errors.password_baru" class="text-danger fs-7 mt-1">{{ errors.password_baru }}</div>
          </div>

          <div class="mb-7">
            <label class="form-label required fw-semibold">Konfirmasi Password Baru</label>
            <div class="input-group">
              <input v-model="form.konfirmasi_password" :type="lihat.konfirmasi ? 'text' : 'password'"
                class="form-control form-control-solid" autocomplete="new-password"
                :class="{ 'is-invalid': errors.konfirmasi_password }" placeholder="Ulangi password baru" />
              <button type="button" class="btn btn-light" @click="lihat.konfirmasi = !lihat.konfirmasi">
                {{ lihat.konfirmasi ? 'Sembunyikan' : 'Tampilkan' }}
              </button>
            </div>
            <div v-if="errors.konfirmasi_password" class="text-danger fs-7 mt-1">{{ errors.konfirmasi_password }}</div>
          </div>

          <div class="d-flex justify-content-between align-items-center">
            <button type="button" class="btn btn-light" @click="keluar" :disabled="loading || berhasil">Keluar</button>
            <button type="submit" class="btn btn-primary" :disabled="loading || berhasil">
              <span v-if="!loading">Simpan Password Baru</span>
              <span v-else><span class="spinner-border spinner-border-sm me-1"></span>Menyimpan...</span>
            </button>
          </div>
        </form>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { reactive, ref, onBeforeUnmount } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth.store'
import { ProfilStaffService, type StaffRole } from '@/services/profil-staff.service'

const router    = useRouter()
const authStore = useAuthStore()

const tujuanSetelahGanti: Record<string, string> = {
  superadmin: '/superadmin/dashboard',
  admin     : '/admin/dashboard',
  dokter    : '/dokter/dashboard',
}

const form    = reactive({ password_lama: '', password_baru: '', konfirmasi_password: '' })
const errors  = reactive<Record<string, string>>({})
const lihat   = reactive({ lama: false, baru: false, konfirmasi: false })
const loading = ref(false)
const berhasil = ref(false)
const pesanUmum = ref('')

function bersihkan() {
  form.password_lama = ''
  form.password_baru = ''
  form.konfirmasi_password = ''
}

async function kirim() {
  Object.keys(errors).forEach((k) => delete errors[k])
  pesanUmum.value = ''

  let valid = true
  if (!form.password_lama) { errors.password_lama = 'Password sementara wajib diisi.'; valid = false }
  if (form.password_baru.length < 8) {
    errors.password_baru = 'Password baru minimal 8 karakter.'; valid = false
  } else if (form.password_baru === form.password_lama) {
    errors.password_baru = 'Password baru harus berbeda dari password sementara.'; valid = false
  }
  if (form.password_baru !== form.konfirmasi_password) {
    errors.konfirmasi_password = 'Konfirmasi password tidak cocok.'; valid = false
  }
  if (!valid) return

  const role = authStore.user?.role
  if (!role || !(role in tujuanSetelahGanti)) {
    pesanUmum.value = 'Peran akun tidak dikenali. Silakan keluar lalu masuk kembali.'
    return
  }

  loading.value = true
  try {
    await ProfilStaffService.gantiPassword(role as StaffRole, { ...form })
    bersihkan()
    if (authStore.user) authStore.user.must_change_password = false
    berhasil.value = true
    setTimeout(() => router.push(tujuanSetelahGanti[role]), 1000)
  } catch (e: any) {
    const serverErrors = e.response?.data?.errors
    if (serverErrors) {
      for (const key of Object.keys(serverErrors)) {
        errors[key] = Array.isArray(serverErrors[key]) ? serverErrors[key][0] : serverErrors[key]
      }
    } else {
      pesanUmum.value = e.response?.data?.message ?? 'Gagal mengganti password. Silakan coba lagi.'
    }
  } finally { loading.value = false }
}

async function keluar() { await authStore.logout() }

onBeforeUnmount(bersihkan)
</script>