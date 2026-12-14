<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\Auth\LoginController;
use App\Http\Controllers\Api\Auth\LogoutController;
use App\Http\Controllers\Api\Auth\RegisterController;
use App\Http\Controllers\Api\Auth\ForgotPasswordController;

// Admin → Superadmin (mengurus sistem)
use App\Http\Controllers\Api\Admin\DashboardController as SuperadminDashboardController;
use App\Http\Controllers\Api\Admin\UserController;
use App\Http\Controllers\Api\Admin\MonitorController;
use App\Http\Controllers\Api\Admin\LaporanController;

// Master
use App\Http\Controllers\Api\Master\PoliController;
use App\Http\Controllers\Api\Master\DokterController;
use App\Http\Controllers\Api\Master\ObatController;
use App\Http\Controllers\Api\Master\JadwalController;

// Loket → Admin Operasional (mengurus operasional)
use App\Http\Controllers\Api\Loket\AntrianController as AdminAntrianController;
use App\Http\Controllers\Api\Loket\AkunPasienController as AdminAkunPasienController;

// Perawat → Admin Operasional (mengurus operasional)
use App\Http\Controllers\Api\Perawat\DashboardController as AdminDashboardOperasionalController;
use App\Http\Controllers\Api\Perawat\AntrianController as AdminAntrianPoliController;
// Pasien
use App\Http\Controllers\Api\Pasien\ProfilController;
use App\Http\Controllers\Api\Staff\ProfilController as StaffProfilController;
use App\Http\Controllers\Api\Dokter\DashboardController as DokterDashboardController;
use App\Http\Controllers\Api\Dokter\PemeriksaanController as DokterPemeriksaanController;
use App\Http\Controllers\Api\Pasien\PendaftaranController;
use App\Http\Controllers\Api\Pasien\DaftarAntrianController;
use App\Http\Controllers\Api\Pasien\AntrianController as PasienAntrianController;
use App\Http\Controllers\Api\Pasien\RiwayatController;
use App\Http\Controllers\Api\Pasien\NotifikasiController;

// Publik
use App\Http\Controllers\Api\Publik\AntrianStatusController;
use App\Http\Controllers\Api\Display\DisplayController;

// ── Public Routes ─────────────────────────────────────────────────────────────
Route::prefix('auth')->middleware('throttle:10,1')->group(function () {
    Route::post('login',        [LoginController::class,          'login']);
    Route::post('register',     [RegisterController::class,       'register']);
    Route::post('send-otp',     [ForgotPasswordController::class, 'sendOtp']);     // Step 1: kirim OTP ke email
    Route::post('verify-otp',   [ForgotPasswordController::class, 'verifyOtp']);   // Step 2: verifikasi OTP
    Route::post('new-password', [ForgotPasswordController::class, 'newPassword']); // Step 3: simpan password baru
});

// Master Data (public)
Route::get('poli',                         [PendaftaranController::class, 'getPoli']);
Route::get('dokter/{poli_id}',             [PendaftaranController::class, 'getDokterByPoli'])->whereNumber('poli_id');
Route::get('jadwal/{dokter_id}',           [PendaftaranController::class, 'getJadwalByDokter']);
Route::get('tanggal-tersedia/{dokter_id}', [PendaftaranController::class, 'getTanggalTersedia']);

// Status Antrian Publik (untuk scan QR, tanpa login)
Route::get('antrian/status', [AntrianStatusController::class, 'show'])->middleware('throttle:60,1');

// Display TV ruang tunggu (publik, tanpa login)
Route::get('display/antrian', [DisplayController::class, 'antrian']);

// ── Protected Routes ──────────────────────────────────────────────────────────
Route::middleware('auth:sanctum')->group(function () {

    // Auth
    Route::prefix('auth')->group(function () {
        Route::post('logout', [LogoutController::class, 'logout']);
        Route::get('me',      [LogoutController::class, 'me']);
    });

    // ── Superadmin ─────────────────────────────────────────────────────────────────
    Route::middleware('role:superadmin')->prefix('superadmin')->group(function () {

        // Dashboard
        Route::get('dashboard', [SuperadminDashboardController::class, 'index']);

        // Profil
        Route::get('profil',          [StaffProfilController::class, 'show']);
        Route::put('profil',          [StaffProfilController::class, 'update']);
        Route::put('profil/password', [StaffProfilController::class, 'gantiPassword']);

        // Users
        Route::get   ('users',                     [UserController::class, 'index']);
        Route::post  ('users',                     [UserController::class, 'store']);
        Route::get   ('users/{id}',                [UserController::class, 'show']);
        Route::put   ('users/{id}',                [UserController::class, 'update']);
        Route::delete('users/{id}',                [UserController::class, 'destroy']);
        Route::patch ('users/{id}/reset-password', [UserController::class, 'resetPassword']);
        Route::patch ('users/{id}/toggle-active',  [UserController::class, 'toggleActive']);

        // Poli
        Route::get   ('poli',                      [PoliController::class, 'index']);
        Route::post  ('poli',                      [PoliController::class, 'store']);
        Route::get   ('poli/{id}',                 [PoliController::class, 'show']);
        Route::put   ('poli/{id}',                 [PoliController::class, 'update']);
        Route::delete('poli/{id}',                 [PoliController::class, 'destroy']);
        Route::patch ('poli/{id}/toggle-active',   [PoliController::class, 'toggleActive']);

        // Dokter
        Route::get   ('dokter',                    [DokterController::class, 'index']);
        Route::post  ('dokter',                    [DokterController::class, 'store']);
        Route::get   ('dokter/{id}',               [DokterController::class, 'show']);
        Route::put   ('dokter/{id}',               [DokterController::class, 'update']);
        Route::delete('dokter/{id}',               [DokterController::class, 'destroy']);
        Route::patch ('dokter/{id}/toggle-active', [DokterController::class, 'toggleActive']);
        Route::get   ('obat',                    [ObatController::class, 'index']);
        Route::post  ('obat',                    [ObatController::class, 'store']);
        Route::put   ('obat/{id}',               [ObatController::class, 'update'])->whereNumber('id');
        Route::delete('obat/{id}',               [ObatController::class, 'destroy'])->whereNumber('id');
        Route::patch ('obat/{id}/toggle-active', [ObatController::class, 'toggleActive'])->whereNumber('id');

        // Jadwal
        Route::get   ('jadwal',                    [JadwalController::class, 'index']);
        Route::post  ('jadwal',                    [JadwalController::class, 'store']);
        Route::get   ('jadwal/{id}',               [JadwalController::class, 'show']);
        Route::put   ('jadwal/{id}',               [JadwalController::class, 'update']);
        Route::delete('jadwal/{id}',               [JadwalController::class, 'destroy']);

        // Monitor Antrian
        Route::get   ('antrian/monitor',           [MonitorController::class, 'index']);
        Route::patch ('antrian/{id}/status',       [MonitorController::class, 'updateStatus']);

        // Laporan
        Route::get   ('laporan/harian',            [LaporanController::class, 'harian']);
        Route::get   ('laporan/bulanan',           [LaporanController::class, 'bulanan']);
    });

    // ── Admin Operasional (gabungan loket + perawat) ───────────────────────────
    Route::middleware('role:admin')->prefix('admin')->group(function () {

        // Dashboard Operasional
        Route::get('dashboard', [AdminDashboardOperasionalController::class, 'index']);

        // Profil
        Route::get('profil',          [StaffProfilController::class, 'show']);
        Route::put('profil',          [StaffProfilController::class, 'update']);
        Route::put('profil/password', [StaffProfilController::class, 'gantiPassword']);

        // Pendaftaran
        Route::get  ('pendaftaran',             [AdminAntrianController::class, 'dashboard']);
        Route::get  ('sesi',                    [AdminAntrianController::class, 'getSesi']);
        Route::post ('sesi/buka',               [AdminAntrianController::class, 'bukaSesi']);
        Route::post ('sesi/buka-semua',         [AdminAntrianController::class, 'bukaSesiOtomatis']);
        Route::patch('sesi/{id}/tutup',         [AdminAntrianController::class, 'tutupSesi']);
        Route::get  ('antrian',                 [AdminAntrianController::class, 'getAntrian']);
        Route::get  ('antrian/{id}',            [AdminAntrianController::class, 'show'])->whereNumber('id');
        Route::post ('antrian/daftar',          [AdminAntrianController::class, 'daftarManual']);
        Route::post ('pendaftaran/pasien-baru', [AdminAntrianController::class, 'pasienBaru']);
        Route::patch('antrian/{id}/batalkan',  [AdminAntrianController::class, 'batalkan']);
        Route::get  ('pasien/cari',             [AdminAntrianController::class, 'cariPasien']);
        Route::post ('pasien/{id}/akun',        [AdminAkunPasienController::class, 'store'])->whereNumber('id');

        // Antrian Poli (former perawat)
        Route::get  ('antrian/poli',              [AdminAntrianPoliController::class, 'index']);
        Route::get  ('antrian/panggil/{id?}',   [AdminAntrianPoliController::class, 'panggilDetail']);
        Route::patch('antrian/{id}/panggil',    [AdminAntrianPoliController::class, 'panggil']);
        Route::patch('antrian/{id}/lewati',    [AdminAntrianPoliController::class, 'lewati']);
        Route::post ('antrian/mulai/{id}',      [AdminAntrianPoliController::class, 'mulai']);
        Route::patch('antrian/{id}/selesai',    [AdminAntrianPoliController::class, 'selesai']);
        Route::post ('antrian/tutup-sesi',      [AdminAntrianPoliController::class, 'tutupSesi']);
    });

    // Dokter (tahap 1: melihat antrean pasien miliknya)
    Route::middleware('role:dokter')->prefix('dokter')->group(function () {
        Route::get('dashboard', [DokterDashboardController::class, 'index']);

        // Ganti password (dipakai alur wajib ganti password)
        Route::put('profil/password', [StaffProfilController::class, 'gantiPassword']);

        Route::get('pemeriksaan/{id}', [DokterPemeriksaanController::class, 'show'])->whereNumber('id');
        Route::get('obat', [DokterPemeriksaanController::class, 'obat']);
        Route::patch('pemeriksaan/{id}/mulai', [DokterPemeriksaanController::class, 'mulai'])->whereNumber('id');
        Route::patch('pemeriksaan/{id}/catatan', [DokterPemeriksaanController::class, 'catatan'])->whereNumber('id');
        Route::patch('pemeriksaan/{id}/selesai', [DokterPemeriksaanController::class, 'selesai'])->whereNumber('id');
    });

    // ── Pasien ────────────────────────────────────────────────────────────────
    Route::middleware('role:pasien')->prefix('pasien')->group(function () {

        // Profil
        Route::get('profil',           [ProfilController::class, 'show']);
        Route::put('profil',           [ProfilController::class, 'update']);
        Route::put('profil/password',  [ProfilController::class, 'gantiPassword']);
        Route::get('antrian/hari-ini', [PasienAntrianController::class, 'hariIni']);

        // Pendaftaran Antrian
        Route::prefix('pendaftaran')->group(function () {
            Route::get  ('poli',                 [DaftarAntrianController::class, 'getPoli']);
            Route::get  ('dokter/{poliId}',      [DaftarAntrianController::class, 'getDokterByPoli'])->whereNumber('poliId');
            Route::get  ('sesi',                 [DaftarAntrianController::class, 'getSesi']);
            Route::post ('daftar',               [DaftarAntrianController::class, 'daftar']);
            Route::get  ('cek-antrian-aktif',    [DaftarAntrianController::class, 'cekAntrianAktif']);
            Route::patch('{antrianId}/batalkan', [DaftarAntrianController::class, 'batalkan']);
        });

        // Riwayat Kunjungan
        Route::get('riwayat',      [RiwayatController::class, 'index']);
        Route::get('riwayat/{id}', [RiwayatController::class, 'show']);

        // Notifikasi
        Route::get  ('notifikasi',                  [NotifikasiController::class, 'index']);
        Route::patch('notifikasi/{id}/baca',         [NotifikasiController::class, 'tandaiBaca']);
        Route::patch('notifikasi/baca-semua',        [NotifikasiController::class, 'tandaiSemuaBaca']);

        Route::get('antrian/riwayat', [PendaftaranController::class, 'riwayatAntrian']);
        Route::get('antrian/{id}',    [PendaftaranController::class, 'detailAntrian']);
    });
});