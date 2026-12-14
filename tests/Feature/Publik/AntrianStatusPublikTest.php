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

class AntrianStatusPublikTest extends TestCase
{
    use RefreshDatabase;

    private const NAMA_PASIEN = 'Rahasia Pasien Uji';

    /** Pengaman: RefreshDatabase menghapus semua tabel, jadi hanya boleh jalan di database khusus test. */
    protected function beforeRefreshingDatabase(): void
    {
        $nama = (string) DB::connection()->getDatabaseName();
        if (! str_ends_with($nama, '_test')) {
            throw new \RuntimeException("Test dihentikan: database '{$nama}' bukan database test (harus berakhiran _test).");
        }
    }

    private function buatAntrian(): Antrian
    {
        $tanggal = today()->toDateString();

        $loket = User::forceCreate([
            'name' => 'Petugas Uji', 'email' => 'petugas@uji.test', 'username' => null,
            'password' => 'tidak-dipakai', 'role' => 'admin', 'is_active' => true,
        ]);
        $pasien = Pasien::forceCreate([
            'user_id' => null, 'no_rm' => 'RM-PUB1', 'nik' => '3578010101900099', 'nama' => self::NAMA_PASIEN,
            'no_hp' => '081234567890', 'jenis_kelamin' => 'P', 'tanggal_lahir' => '1985-05-05',
        ]);
        $poli = Poli::forceCreate([
            'kode' => 'UMM', 'nama' => 'Poli Umum Uji', 'singkatan' => 'F', 'is_active' => true,
        ]);
        $dokter = Dokter::forceCreate([
            'user_id' => null, 'poli_id' => $poli->id, 'nip' => 'NIP-PUB1', 'nama' => 'dr. Uji Publik',
            'spesialis' => 'Umum', 'str_number' => 'STR-PUB1', 'no_hp' => '081200000000', 'is_active' => true,
        ]);
        $sesi = SesiAntrian::forceCreate([
            'poli_id' => $poli->id, 'dokter_id' => $dokter->id, 'tanggal' => $tanggal,
            'jam_buka' => '08:00:00', 'jam_tutup' => '12:00:00', 'kuota' => 20,
            'nomor_terakhir' => 1, 'status' => 'aktif', 'dibuka_oleh' => $loket->id,
        ]);

        return Antrian::forceCreate([
            'sesi_antrian_id' => $sesi->id, 'pasien_id' => $pasien->id, 'poli_id' => $poli->id,
            'dokter_id' => $dokter->id, 'loket_user_id' => $loket->id, 'kode_antrian' => 'F',
            'nomor_antrian' => 1, 'tanggal' => $tanggal, 'jenis_kunjungan' => 'baru',
            'jenis_pasien' => 'umum', 'status' => 'menunggu', 'waktu_daftar' => now(),
        ]);
    }

    public function test_status_publik_tidak_memuat_nama_pasien_dan_id_internal(): void
    {
        $this->buatAntrian();

        $res = $this->getJson('/api/antrian/status?nomor=F-001')->assertOk();

        $data = $res->json('data');
        $this->assertArrayNotHasKey('nama_pasien', $data);
        $this->assertArrayNotHasKey('id', $data);
        $this->assertStringNotContainsString(self::NAMA_PASIEN, $res->getContent());
    }

    public function test_status_publik_memakai_fallback_nomor_gabungan_tanpa_kolom_opsional(): void
    {
        $this->buatAntrian();

        $this->assertFalse(Schema::hasColumn((new Antrian())->getTable(), 'nomor_display'));

        $this->getJson('/api/antrian/status?nomor=F-001')
            ->assertOk()
            ->assertJsonPath('data.nomor_display', 'F-001')
            ->assertJsonPath('data.status', 'menunggu')
            ->assertJsonPath('data.nama_poli', 'Poli Umum Uji')
            ->assertJsonPath('data.nama_dokter', 'dr. Uji Publik')
            ->assertJsonPath('data.posisi', 0)
            ->assertJsonPath('data.total_antrian', 1);
    }

    public function test_status_publik_tidak_memuat_jaminan(): void
    {
        $this->buatAntrian();

        $res = $this->getJson('/api/antrian/status?nomor=F-001')->assertOk();

        $res->assertJsonMissingPath('data.jaminan');
        $this->assertArrayNotHasKey('jenis_pasien', $res->json('data'));
    }

    public function test_balasan_publik_sama_untuk_antrean_umum_dan_bpjs(): void
    {
        $antrian = $this->buatAntrian();

        $umum = $this->getJson('/api/antrian/status?nomor=F-001')->assertOk()->json();

        Antrian::whereKey($antrian->id)->update(['jenis_pasien' => 'bpjs']);

        $bpjs = $this->getJson('/api/antrian/status?nomor=F-001')->assertOk()->json();

        $this->assertSame($umum, $bpjs, 'Jaminan tidak boleh bisa dibedakan dari balasan publik.');
    }

    public function test_nomor_tidak_ditemukan_tetap_404(): void
    {
        $this->buatAntrian();

        $this->getJson('/api/antrian/status?nomor=Z-999')->assertNotFound();
    }

    public function test_permintaan_normal_berhasil_dan_memuat_header_batas(): void
    {
        $this->buatAntrian();

        $this->getJson('/api/antrian/status?nomor=F-001')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit', '60')
            ->assertHeader('X-RateLimit-Remaining', '59');
    }

    public function test_permintaan_melewati_batas_mendapat_429(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/antrian/status?nomor=Z-999')->assertNotFound();
        }

        $this->getJson('/api/antrian/status?nomor=Z-999')->assertStatus(429);
    }
}