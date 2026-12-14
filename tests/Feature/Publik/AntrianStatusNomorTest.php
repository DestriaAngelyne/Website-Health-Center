<?php

namespace Tests\Feature\Publik;

use App\Models\Antrian;
use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Poli;
use App\Models\SesiAntrian;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AntrianStatusNomorTest extends TestCase
{
    use RefreshDatabase;

    /** Pengaman: RefreshDatabase menghapus semua tabel, jadi hanya boleh jalan di database khusus test. */
    protected function beforeRefreshingDatabase(): void
    {
        $nama = (string) DB::connection()->getDatabaseName();
        if (! str_ends_with($nama, '_test')) {
            throw new \RuntimeException("Test dihentikan: database '{$nama}' bukan database test (harus berakhiran _test).");
        }
    }

    private function buatAntrianHariIni(): Antrian
    {
        $admin = User::forceCreate([
            'name' => 'Admin Uji', 'email' => 'admin@uji.test', 'username' => null,
            'password' => 'tidak-dipakai', 'role' => 'admin', 'is_active' => true,
        ]);
        $poli = Poli::forceCreate([
            'kode' => 'UMM', 'nama' => 'Poli Umum Uji', 'singkatan' => 'F', 'is_active' => true,
        ]);
        $dokter = Dokter::forceCreate([
            'user_id' => null, 'poli_id' => $poli->id, 'nip' => 'NIP-PUB1', 'nama' => 'dr. Uji Publik',
            'spesialis' => 'Umum', 'str_number' => 'STR-PUB1', 'no_hp' => '081200000001', 'is_active' => true,
        ]);
        $sesi = SesiAntrian::forceCreate([
            'poli_id' => $poli->id, 'dokter_id' => $dokter->id, 'tanggal' => today()->toDateString(),
            'jam_buka' => '08:00:00', 'jam_tutup' => '12:00:00', 'kuota' => 50,
            'nomor_terakhir' => 1, 'status' => 'aktif', 'dibuka_oleh' => $admin->id,
        ]);
        $pasien = Pasien::forceCreate([
            'user_id' => null, 'no_rm' => 'RM-PUB1', 'nik' => '3578010101900001',
            'nama' => 'Pasien Uji Publik', 'no_hp' => '081234567891', 'jenis_kelamin' => 'P', 'tanggal_lahir' => '1985-05-05',
        ]);

        return Antrian::forceCreate([
            'sesi_antrian_id' => $sesi->id, 'pasien_id' => $pasien->id, 'poli_id' => $poli->id,
            'dokter_id' => $dokter->id, 'loket_user_id' => $admin->id, 'kode_antrian' => 'F',
            'nomor_antrian' => 1, 'tanggal' => today()->toDateString(), 'jenis_kunjungan' => 'baru',
            'jenis_pasien' => 'umum', 'status' => 'menunggu', 'waktu_daftar' => now(),
        ]);
    }

    public function test_pencarian_nomor_antrian_hari_ini_berhasil(): void
    {
        $this->buatAntrianHariIni();

        $res = $this->getJson('/api/antrian/status?nomor=F-001');

        $res->assertOk();
        $res->assertJsonPath('data.nomor_display', 'F-001');
        $res->assertJsonPath('data.status', 'menunggu');
        $res->assertJsonMissingPath('data.pasien');
        $res->assertJsonMissingPath('data.id');
    }

    public function test_nomor_yang_tidak_dikenal_mendapat_404(): void
    {
        $this->buatAntrianHariIni();

        $this->getJson('/api/antrian/status?nomor=F-999')->assertNotFound();
    }

    public function test_pemeriksaan_kolom_nomor_display_memakai_tabel_model(): void
    {
        $tabelModel = (new Antrian())->getTable();

        $this->assertTrue(Schema::hasTable($tabelModel));
        $this->assertFalse(Schema::hasTable('antrians'), "Tabel 'antrians' tidak ada; kode tidak boleh memakai nama itu.");

        $sumber = file_get_contents(app_path('Http/Controllers/Api/Publik/AntrianStatusController.php'));
        $this->assertStringNotContainsString("'antrians'", $sumber);
    }
}