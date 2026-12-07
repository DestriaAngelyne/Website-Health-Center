<?php

namespace Tests\Feature\Admin;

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

class LoketDanLaporanTest extends TestCase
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

    private function buatUser(string $role): User
    {
        $n = ++$this->urut;

        return User::forceCreate([
            'name' => "User Uji {$n}", 'email' => "user{$n}@uji.test",
            'password' => 'tidak-dipakai', 'role' => $role, 'is_active' => true,
        ]);
    }

    private function buatPasien(): Pasien
    {
        $n = ++$this->urut;
        $user = $this->buatUser('pasien');

        return Pasien::forceCreate([
            'user_id' => $user->id, 'no_rm' => "RM-L{$n}", 'nama' => "Pasien Uji {$n}",
            'jenis_kelamin' => 'L', 'tanggal_lahir' => '1990-01-01',
        ]);
    }

    private function buatDokter(): Dokter
    {
        $n = ++$this->urut;
        $poli = Poli::forceCreate(['kode' => "P{$n}", 'nama' => "Poli Uji {$n}"]);

        return Dokter::forceCreate(['user_id' => null, 'poli_id' => $poli->id, 'nama' => "Dokter Uji {$n}"]);
    }

    private function buatSesi(Dokter $dokter, int $nomorTerakhir = 0): SesiAntrian
    {
        return SesiAntrian::forceCreate([
            'poli_id' => $dokter->poli_id, 'dokter_id' => $dokter->id,
            'tanggal' => now()->toDateString(),
            'jam_buka' => '08:00:00', 'jam_tutup' => '12:00:00',
            'kuota' => 5, 'nomor_terakhir' => $nomorTerakhir, 'status' => 'aktif',
        ]);
    }

    private function buatAntrian(SesiAntrian $sesi, Pasien $pasien, int $nomor, string $status = 'menunggu'): Antrian
    {
        return Antrian::forceCreate([
            'sesi_antrian_id' => $sesi->id, 'pasien_id' => $pasien->id,
            'poli_id' => $sesi->poli_id, 'dokter_id' => $sesi->dokter_id,
            'kode_antrian' => 'A', 'nomor_antrian' => $nomor,
            'tanggal' => now()->toDateString(), 'status' => $status,
            'waktu_daftar' => now(),
        ]);
    }

    public function test_pembatalan_loket_tidak_membuat_nomor_dipakai_ulang(): void
    {
        $dokter = $this->buatDokter();
        $sesi = $this->buatSesi($dokter, 2);
        $satu = $this->buatAntrian($sesi, $this->buatPasien(), 1);
        $this->buatAntrian($sesi, $this->buatPasien(), 2);
        Sanctum::actingAs($this->buatUser('admin'));

        $this->patchJson("/api/admin/antrian/{$satu->id}/batalkan")->assertOk();

        $this->assertDatabaseHas('antrian', ['id' => $satu->id, 'status' => 'batal']);
        $this->assertDatabaseHas('sesi_antrian', ['id' => $sesi->id, 'nomor_terakhir' => 2]);

        $baru = $this->buatPasien();
        $this->postJson('/api/admin/antrian/daftar', [
            'pasien_id' => $baru->id, 'sesi_id' => $sesi->id,
            'poli_id' => $dokter->poli_id, 'dokter_id' => $dokter->id,
        ])->assertCreated();

        $this->assertDatabaseHas('antrian', ['pasien_id' => $baru->id, 'nomor_antrian' => 3]);
        $this->assertDatabaseHas('sesi_antrian', ['id' => $sesi->id, 'nomor_terakhir' => 3]);
        $this->assertDatabaseCount('antrian', 3);
    }

    public function test_antrian_yang_sudah_dipanggil_tidak_bisa_dibatalkan_loket(): void
    {
        $sesi = $this->buatSesi($this->buatDokter(), 1);
        $a = $this->buatAntrian($sesi, $this->buatPasien(), 1, 'dipanggil');
        Sanctum::actingAs($this->buatUser('admin'));

        $this->patchJson("/api/admin/antrian/{$a->id}/batalkan")->assertStatus(422);

        $this->assertDatabaseHas('antrian', ['id' => $a->id, 'status' => 'dipanggil']);
        $this->assertDatabaseHas('sesi_antrian', ['id' => $sesi->id, 'nomor_terakhir' => 1]);
    }

    public function test_laporan_menolak_tanggal_bulan_dan_tahun_tidak_valid(): void
    {
        Sanctum::actingAs($this->buatUser('superadmin'));

        $this->getJson('/api/superadmin/laporan/harian?tanggal=bukan-tanggal')->assertStatus(422);
        $this->getJson('/api/superadmin/laporan/bulanan?bulan=13')->assertStatus(422);
        $this->getJson('/api/superadmin/laporan/bulanan?bulan=abc')->assertStatus(422);
        $this->getJson('/api/superadmin/laporan/bulanan?tahun=1999')->assertStatus(422);
        $this->getJson('/api/superadmin/laporan/bulanan?tahun=abc')->assertStatus(422);
    }

    public function test_laporan_menerima_masukan_valid(): void
    {
        $sesi = $this->buatSesi($this->buatDokter(), 1);
        $this->buatAntrian($sesi, $this->buatPasien(), 1);
        Sanctum::actingAs($this->buatUser('superadmin'));
        $hariIni = now()->toDateString();

        $this->getJson("/api/superadmin/laporan/harian?tanggal={$hariIni}")
            ->assertOk()
            ->assertJsonPath('data.tanggal', $hariIni)
            ->assertJsonPath('data.statistik.total', 1);

        $this->getJson('/api/superadmin/laporan/bulanan?bulan=' . now()->month . '&tahun=' . now()->year)
            ->assertOk()
            ->assertJsonPath('data.bulan', (int) now()->month)
            ->assertJsonPath('data.statistik.total', 1);
    }
}