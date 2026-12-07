<?php

namespace Tests\Feature\Dokter;

use App\Events\AntrianDilewati;
use App\Events\AntrianDipanggil;
use App\Events\AntrianSelesai;
use App\Models\Antrian;
use App\Models\Dokter;
use App\Models\Obat;
use App\Models\Pasien;
use App\Models\Poli;
use App\Models\ResepObat;
use App\Models\SesiAntrian;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ResepPemeriksaanTest extends TestCase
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
        // Event status antrean tidak relevan untuk test ini.
        Event::fake([AntrianSelesai::class, AntrianDipanggil::class, AntrianDilewati::class]);
    }

    private function buatDokter(): Dokter
    {
        $n = ++$this->urut;

        $user = User::forceCreate([
            'name'     => "Dokter Uji {$n}",
            'email'    => "dokter{$n}@uji.test",
            'password' => 'tidak-dipakai',
            'role'     => 'dokter',
        ]);
        $poli = Poli::forceCreate(['kode' => "P{$n}", 'nama' => "Poli Uji {$n}"]);

        return Dokter::forceCreate(['user_id' => $user->id, 'poli_id' => $poli->id, 'nama' => "Dokter Uji {$n}"]);
    }

    private function buatAntrian(Dokter $dokter, string $status = 'diperiksa'): Antrian
    {
        $n = ++$this->urut;

        $pasien = Pasien::forceCreate([
            'no_rm' => "RM{$n}", 'nama' => "Pasien Uji {$n}",
            'jenis_kelamin' => 'L', 'tanggal_lahir' => '1990-01-01',
        ]);
        // sesi_antrian unik per (poli_id, tanggal): pakai ulang bila dokter ini sudah punya sesi hari ini.
        $sesi = SesiAntrian::where('poli_id', $dokter->poli_id)->where('tanggal', now()->toDateString())->first()
            ?? SesiAntrian::forceCreate(['poli_id' => $dokter->poli_id, 'dokter_id' => $dokter->id, 'tanggal' => now()->toDateString()]);

        return Antrian::forceCreate([
            'sesi_antrian_id' => $sesi->id, 'pasien_id' => $pasien->id,
            'poli_id' => $dokter->poli_id, 'dokter_id' => $dokter->id,
            'kode_antrian' => 'A', 'nomor_antrian' => $n,
            'tanggal' => now()->toDateString(), 'status' => $status,
        ]);
    }

    private function buatObat(string $nama, bool $aktif = true): Obat
    {
        $n = ++$this->urut;

        return Obat::create(['kode_obat' => "OB{$n}", 'nama_obat' => $nama, 'satuan' => 'tablet', 'aktif' => $aktif]);
    }

    private function simpanResep(Antrian $antrian, Obat $obat, string $snapshotNama): ResepObat
    {
        return ResepObat::create([
            'antrian_id' => $antrian->id, 'obat_id' => $obat->id, 'nama_obat' => $snapshotNama,
            'dosis' => 'dosis uji', 'jumlah' => 1, 'aturan_pakai' => 'aturan uji',
        ]);
    }

    private function baris(Obat $obat, int $jumlah = 1): array
    {
        return ['obat_id' => $obat->id, 'dosis' => 'dosis uji', 'jumlah' => $jumlah, 'aturan_pakai' => 'aturan uji'];
    }

    private function url(Antrian $antrian, string $aksi = 'catatan'): string
    {
        return "/api/dokter/pemeriksaan/{$antrian->id}/{$aksi}";
    }

    private function sebagai(Dokter $dokter): void
    {
        Sanctum::actingAs($dokter->user);
    }

    public function test_obat_aktif_baru_diterima(): void
    {
        $dokter = $this->buatDokter();
        $antrian = $this->buatAntrian($dokter);
        $obat = $this->buatObat('Obat Aktif');
        $this->sebagai($dokter);

        $this->patchJson($this->url($antrian), ['catatan_dokter' => 'uji', 'resep' => [$this->baris($obat)]])
            ->assertOk();

        $this->assertDatabaseHas('resep_obat', [
            'antrian_id' => $antrian->id, 'obat_id' => $obat->id, 'nama_obat' => 'Obat Aktif',
        ]);
    }

    public function test_obat_nonaktif_lama_pada_antrean_yang_sama_dipertahankan_dengan_snapshot_nama(): void
    {
        $dokter = $this->buatDokter();
        $antrian = $this->buatAntrian($dokter);
        $obat = $this->buatObat('Nama Lama');
        $this->simpanResep($antrian, $obat, 'Nama Lama');
        $obat->update(['aktif' => false, 'nama_obat' => 'Nama Baru di Master']);
        $this->sebagai($dokter);

        $this->patchJson($this->url($antrian), ['catatan_dokter' => 'uji', 'resep' => [$this->baris($obat, 3)]])
            ->assertOk();

        $this->assertDatabaseHas('resep_obat', [
            'antrian_id' => $antrian->id, 'obat_id' => $obat->id, 'nama_obat' => 'Nama Lama', 'jumlah' => 3,
        ]);
        $this->assertDatabaseMissing('resep_obat', ['nama_obat' => 'Nama Baru di Master']);
    }

    public function test_selesai_berhasil_dengan_obat_nonaktif_yang_sudah_ada_di_resep(): void
    {
        $dokter = $this->buatDokter();
        $antrian = $this->buatAntrian($dokter);
        $obat = $this->buatObat('Obat Lama');
        $this->simpanResep($antrian, $obat, 'Obat Lama');
        $obat->update(['aktif' => false]);
        $this->sebagai($dokter);

        $this->patchJson($this->url($antrian, 'selesai'), ['catatan_dokter' => 'uji', 'resep' => [$this->baris($obat)]])
            ->assertOk();

        $this->assertDatabaseHas('antrian', ['id' => $antrian->id, 'status' => 'selesai']);
        $this->assertDatabaseHas('resep_obat', ['antrian_id' => $antrian->id, 'obat_id' => $obat->id]);
    }

    public function test_obat_nonaktif_baru_ditolak_dan_resep_tersimpan_tidak_berubah(): void
    {
        $dokter = $this->buatDokter();
        $antrian = $this->buatAntrian($dokter);
        $lama = $this->buatObat('Obat Lama');
        $this->simpanResep($antrian, $lama, 'Obat Lama');
        $nonaktif = $this->buatObat('Obat Nonaktif', false);
        $this->sebagai($dokter);

        $this->patchJson($this->url($antrian), [
            'catatan_dokter' => 'uji',
            'resep' => [$this->baris($lama), $this->baris($nonaktif)],
        ])->assertStatus(422)->assertJsonValidationErrors(['resep.1.obat_id']);

        $this->assertDatabaseCount('resep_obat', 1);
        $this->assertDatabaseMissing('resep_obat', ['obat_id' => $nonaktif->id]);
    }

    public function test_obat_nonaktif_dari_antrean_lain_ditolak(): void
    {
        $dokter = $this->buatDokter();
        $antreanA = $this->buatAntrian($dokter);
        $antreanB = $this->buatAntrian($dokter);
        $obat = $this->buatObat('Obat Antrean B');
        $this->simpanResep($antreanB, $obat, 'Obat Antrean B');
        $obat->update(['aktif' => false]);
        $this->sebagai($dokter);

        $this->patchJson($this->url($antreanA), ['catatan_dokter' => 'uji', 'resep' => [$this->baris($obat)]])
            ->assertStatus(422)->assertJsonValidationErrors(['resep.0.obat_id']);

        $this->assertDatabaseMissing('resep_obat', ['antrian_id' => $antreanA->id]);
    }

    public function test_resep_kosong_menghapus_resep_dan_tanpa_kunci_resep_tidak_menghapus(): void
    {
        $dokter = $this->buatDokter();
        $antrian = $this->buatAntrian($dokter);
        $obat = $this->buatObat('Obat Lama');
        $this->simpanResep($antrian, $obat, 'Obat Lama');
        $this->sebagai($dokter);

        $this->patchJson($this->url($antrian), ['catatan_dokter' => 'tanpa kunci resep'])->assertOk();
        $this->assertDatabaseCount('resep_obat', 1);

        $this->patchJson($this->url($antrian), ['catatan_dokter' => 'resep kosong', 'resep' => []])->assertOk();
        $this->assertDatabaseCount('resep_obat', 0);
    }

    public function test_dokter_lain_ditolak_dan_status_selain_diperiksa_ditolak(): void
    {
        $pemilik = $this->buatDokter();
        $lain = $this->buatDokter();
        $obat = $this->buatObat('Obat Lama');

        $antrian = $this->buatAntrian($pemilik);
        $this->simpanResep($antrian, $obat, 'Obat Lama');
        $this->sebagai($lain);
        $this->patchJson($this->url($antrian), ['catatan_dokter' => 'uji', 'resep' => []])->assertNotFound();
        $this->assertDatabaseCount('resep_obat', 1);

        $siap = $this->buatAntrian($pemilik, 'siap_diperiksa');
        $this->simpanResep($siap, $obat, 'Obat Lama');
        $this->sebagai($pemilik);
        $this->patchJson($this->url($siap), ['catatan_dokter' => 'uji', 'resep' => []])->assertStatus(422);
        $this->assertDatabaseHas('resep_obat', ['antrian_id' => $siap->id]);
    }

    public function test_catatan_tidak_dikirim_tidak_menimpa_catatan_tersimpan(): void
    {
        $dokter = $this->buatDokter();
        $antrian = $this->buatAntrian($dokter);
        $antrian->forceFill(['catatan_dokter' => 'catatan awal'])->save();
        $obat = $this->buatObat('Obat Aktif');
        $this->sebagai($dokter);

        $this->patchJson($this->url($antrian), ['resep' => [$this->baris($obat)]])->assertOk();

        $this->assertDatabaseHas('antrian', ['id' => $antrian->id, 'catatan_dokter' => 'catatan awal']);
        $this->assertDatabaseHas('resep_obat', ['antrian_id' => $antrian->id, 'obat_id' => $obat->id]);
    }

    public function test_catatan_null_eksplisit_mengosongkan_catatan(): void
    {
        $dokter = $this->buatDokter();
        $antrian = $this->buatAntrian($dokter);
        $antrian->forceFill(['catatan_dokter' => 'catatan awal'])->save();
        $this->sebagai($dokter);

        $this->patchJson($this->url($antrian), ['catatan_dokter' => null])->assertOk();

        $this->assertDatabaseHas('antrian', ['id' => $antrian->id, 'catatan_dokter' => null]);
    }
}
