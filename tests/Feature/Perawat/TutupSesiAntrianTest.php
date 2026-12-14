<?php

namespace Tests\Feature\Perawat;

use App\Models\Antrian;
use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Poli;
use App\Models\SesiAntrian;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TutupSesiAntrianTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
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
        $this->admin = User::forceCreate([
            'name' => 'Admin Uji', 'email' => 'admin@uji.test', 'username' => null,
            'password' => 'tidak-dipakai', 'role' => 'admin', 'is_active' => true,
        ]);
        Sanctum::actingAs($this->admin);
    }

    private function sesi(): SesiAntrian
    {
        $n = ++$this->urut;
        // Satu poli per sesi: migrasi saat ini hanya mengizinkan satu sesi per poli per hari
        $poli = Poli::forceCreate(['kode' => "P{$n}", 'nama' => "Poli Uji {$n}", 'singkatan' => "P{$n}", 'is_active' => true]);
        $dokter = Dokter::forceCreate([
            'user_id' => null, 'poli_id' => $poli->id, 'nip' => "NIP-S{$n}", 'nama' => "dr. Sesi {$n}",
            'spesialis' => 'Umum', 'str_number' => "STR-S{$n}", 'no_hp' => '081200000000', 'is_active' => true,
        ]);

        return SesiAntrian::forceCreate([
            'poli_id' => $poli->id, 'dokter_id' => $dokter->id, 'tanggal' => today()->toDateString(),
            'jam_buka' => '08:00:00', 'jam_tutup' => '12:00:00', 'kuota' => 50,
            'nomor_terakhir' => 0, 'status' => 'aktif', 'dibuka_oleh' => $this->admin->id,
        ]);
    }

    private function antrian(SesiAntrian $sesi, string $status = 'menunggu'): Antrian
    {
        $n = ++$this->urut;
        $pasien = Pasien::forceCreate([
            'user_id' => null, 'no_rm' => "RM-S{$n}", 'nik' => '35780101019100' . str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            'nama' => "Pasien {$n}", 'jenis_kelamin' => 'P', 'tanggal_lahir' => '1985-05-05',
        ]);

        return Antrian::forceCreate([
            'sesi_antrian_id' => $sesi->id, 'pasien_id' => $pasien->id, 'poli_id' => $sesi->poli_id,
            'dokter_id' => $sesi->dokter_id, 'loket_user_id' => $this->admin->id, 'kode_antrian' => 'F',
            'nomor_antrian' => $n, 'tanggal' => today()->toDateString(), 'jenis_kunjungan' => 'baru',
            'jenis_pasien' => 'umum', 'status' => $status, 'waktu_daftar' => now(),
        ]);
    }

    private function tutup(int $sesiId): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/admin/antrian/tutup-sesi', ['sesi_id' => $sesiId]);
    }

    public function test_tutup_sesi_hanya_mengenai_satu_sesi_dokter(): void
    {
        $a = $this->sesi();
        $b = $this->sesi();
        $menungguA = $this->antrian($a);
        $dipanggilA = $this->antrian($a, 'dipanggil');
        $menungguB = $this->antrian($b);

        $this->tutup($a->id)->assertOk()->assertJsonPath('dibatalkan', 1);

        $this->assertSame('ditutup', $a->fresh()->status);
        $this->assertSame($this->admin->id, (int) $a->fresh()->ditutup_oleh);
        $this->assertSame('aktif', $b->fresh()->status);
        $this->assertSame('batal', $menungguA->fresh()->status);
        $this->assertSame('dipanggil', $dipanggilA->fresh()->status);
        $this->assertSame('menunggu', $menungguB->fresh()->status);
    }

    public function test_tanpa_sesi_id_tidak_ada_yang_ditutup(): void
    {
        $a = $this->sesi();
        $menunggu = $this->antrian($a);

        $this->postJson('/api/admin/antrian/tutup-sesi')->assertStatus(422)->assertJsonValidationErrors('sesi_id');

        $this->assertSame('aktif', $a->fresh()->status);
        $this->assertSame('menunggu', $menunggu->fresh()->status);
    }

    public function test_sesi_tidak_ada_ditutup_atau_hari_lain_ditolak(): void
    {
        $tertutup = $this->sesi();
        $kemarin = $this->sesi();
        $kemarin->forceFill(['tanggal' => today()->subDay()->toDateString()])->save();

        $this->tutup(999999)->assertNotFound();
        $this->tutup($tertutup->id)->assertOk();
        $this->tutup($tertutup->id)->assertStatus(422);
        $this->tutup($kemarin->id)->assertStatus(422);

        $this->assertSame('aktif', $kemarin->fresh()->status);
    }

    public function test_daftar_antrean_dan_label_mengikuti_sesi_yang_dipilih(): void
    {
        $a = $this->sesi();
        $b = $this->sesi();
        $this->antrian($a);
        $this->antrian($b);

        $this->getJson('/api/admin/antrian/poli')->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonCount(2, 'daftar_sesi')
            ->assertJsonPath('sesi_id', null)
            ->assertJsonPath('sesi', '2 sesi aktif');

        $this->getJson("/api/admin/antrian/poli?sesi_id={$b->id}")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('sesi_id', $b->id)
            ->assertJsonPath('poli', $b->poli->nama)
            ->assertJsonPath('sesi', '08:00 - 12:00');
    }
}