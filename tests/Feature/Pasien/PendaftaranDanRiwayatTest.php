<?php

namespace Tests\Feature\Pasien;

use App\Events\AntrianDilewati;
use App\Events\AntrianDipanggil;
use App\Events\AntrianSelesai;
use App\Models\Antrian;
use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Poli;
use App\Models\SesiAntrian;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PendaftaranDanRiwayatTest extends TestCase
{
    use RefreshDatabase;

    private int $urut = 0;

    /** Pengaman: RefreshDatabase menghapus semua tabel, jadi hanya boleh jalan di database khusus test. */
    protected function beforeRefreshingDatabase(): void
    {
        $nama = (string) DB::connection()->getDatabaseName();
        if (! str_ends_with($nama, '_test')) {
            throw new \RuntimeException("Test dihentikan: database '{$nama}' bukan database test (harus berakhiran _test).");
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([AntrianSelesai::class, AntrianDipanggil::class, AntrianDilewati::class]);
    }

    private function buatPasien(): Pasien
    {
        $n = ++$this->urut;
        $user = User::forceCreate([
            'name' => "Pasien Uji {$n}", 'email' => "pasien{$n}@uji.test",
            'password' => 'tidak-dipakai', 'role' => 'pasien',
        ]);

        return Pasien::forceCreate([
            'user_id' => $user->id, 'no_rm' => "RM-P{$n}", 'nama' => "Pasien Uji {$n}",
            'jenis_kelamin' => 'L', 'tanggal_lahir' => '1990-01-01',
        ]);
    }

    private function buatDokter(): Dokter
    {
        $n = ++$this->urut;
        $poli = Poli::forceCreate(['kode' => "P{$n}", 'nama' => "Poli Uji {$n}"]);

        return Dokter::forceCreate(['user_id' => null, 'poli_id' => $poli->id, 'nama' => "Dokter Uji {$n}"]);
    }

    private function buatSesi(Dokter $dokter, ?string $tanggal = null, string $status = 'aktif', int $kuota = 5): SesiAntrian
    {
        return SesiAntrian::forceCreate([
            'poli_id' => $dokter->poli_id, 'dokter_id' => $dokter->id,
            'tanggal' => $tanggal ?? now()->toDateString(),
            'jam_buka' => '08:00:00', 'jam_tutup' => '12:00:00',
            'kuota' => $kuota, 'nomor_terakhir' => 0, 'status' => $status,
        ]);
    }

    private function payload(Dokter $dokter, ?SesiAntrian $sesi = null, array $ubah = []): array
    {
        $data = ['poli_id' => $dokter->poli_id, 'dokter_id' => $dokter->id, 'jaminan' => 'Umum', 'keluhan' => 'demam'];
        if ($sesi) {
            $data['sesi_id'] = $sesi->id;
        }

        return array_merge($data, $ubah);
    }

    private function sebagai(Pasien $pasien): void
    {
        Sanctum::actingAs($pasien->user);
    }

    public function test_sesi_cocok_membuat_antrean_dari_data_sesi(): void
    {
        $pasien = $this->buatPasien();
        $dokter = $this->buatDokter();
        $sesi = $this->buatSesi($dokter);
        $this->sebagai($pasien);

        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($dokter, $sesi))->assertCreated();

        $this->assertDatabaseHas('antrian', [
            'pasien_id' => $pasien->id, 'sesi_antrian_id' => $sesi->id,
            'poli_id' => $dokter->poli_id, 'dokter_id' => $dokter->id,
            'nomor_antrian' => 1, 'status' => 'menunggu',
        ]);
        $this->assertDatabaseHas('sesi_antrian', ['id' => $sesi->id, 'nomor_terakhir' => 1]);
    }

    public function test_sesi_tidak_cocok_dengan_dokter_atau_poli_ditolak(): void
    {
        $pasien = $this->buatPasien();
        $dokterA = $this->buatDokter();
        $dokterB = $this->buatDokter();
        $sesiA = $this->buatSesi($dokterA);
        $this->sebagai($pasien);

        // dokter dan poli milik B, tetapi sesi milik A
        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($dokterB, $sesiA))->assertStatus(422);
        // dokter A dikirim bersama poli milik B
        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($dokterA, $sesiA, ['poli_id' => $dokterB->poli_id]))->assertStatus(422);

        $this->assertDatabaseCount('antrian', 0);
        $this->assertDatabaseHas('sesi_antrian', ['id' => $sesiA->id, 'nomor_terakhir' => 0]);
    }

    public function test_sesi_yang_sudah_lewat_dan_sesi_ditutup_ditolak(): void
    {
        $pasien = $this->buatPasien();
        $dokterLama = $this->buatDokter();
        $dokterTutup = $this->buatDokter();
        $lewat = $this->buatSesi($dokterLama, now()->subDay()->toDateString());
        $tutup = $this->buatSesi($dokterTutup, null, 'ditutup');
        $this->sebagai($pasien);

        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($dokterLama, $lewat))->assertStatus(422);
        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($dokterTutup, $tutup))->assertStatus(422);

        $this->assertDatabaseCount('antrian', 0);
    }

    public function test_tanggal_masa_lalu_tanpa_sesi_ditolak_validasi(): void
    {
        $pasien = $this->buatPasien();
        $dokter = $this->buatDokter();
        $this->sebagai($pasien);

        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($dokter, null, ['tanggal' => now()->subDay()->toDateString()]))
            ->assertStatus(422)->assertJsonValidationErrors(['tanggal']);

        $this->assertDatabaseCount('antrian', 0);
    }

    public function test_pasien_tidak_bisa_daftar_dua_kali_di_sesi_yang_sama(): void
    {
        $pasien = $this->buatPasien();
        $dokter = $this->buatDokter();
        $sesi = $this->buatSesi($dokter);
        $this->sebagai($pasien);

        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($dokter, $sesi))->assertCreated();
        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($dokter, $sesi))->assertStatus(422);

        $this->assertDatabaseCount('antrian', 1);
    }

    public function test_kuota_penuh_ditolak_dan_pembatalan_membebaskan_kuota_tanpa_memakai_ulang_nomor(): void
    {
        $pasienA = $this->buatPasien();
        $pasienB = $this->buatPasien();
        $dokter = $this->buatDokter();
        $sesi = $this->buatSesi($dokter, null, 'aktif', 1);

        $this->sebagai($pasienA);
        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($dokter, $sesi))->assertCreated();

        $this->sebagai($pasienB);
        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($dokter, $sesi))->assertStatus(422);

        Antrian::where('pasien_id', $pasienA->id)->update(['status' => 'batal']);

        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($dokter, $sesi))->assertCreated();
        $this->assertDatabaseHas('antrian', ['pasien_id' => $pasienB->id, 'nomor_antrian' => 2]);
    }

    public function test_limit_riwayat_tidak_valid_tidak_menyebabkan_galat(): void
    {
        $pasien = $this->buatPasien();
        $this->sebagai($pasien);

        foreach (['abc', '-5', '0', '100000'] as $limit) {
            $this->getJson("/api/pasien/riwayat?limit={$limit}")
                ->assertOk()->assertJsonStructure(['data', 'total', 'page']);
        }
    }
}