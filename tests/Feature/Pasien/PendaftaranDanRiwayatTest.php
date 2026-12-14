<?php

namespace Tests\Feature\Pasien;

use App\Events\AntrianDilewati;
use App\Events\AntrianDipanggil;
use App\Events\AntrianSelesai;
use App\Models\Antrian;
use App\Models\Dokter;
use App\Models\JadwalDokter;
use App\Models\Pasien;
use App\Models\Poli;
use App\Models\SesiAntrian;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use Carbon\Carbon;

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

    private function buatDokter(?Poli $poli = null, bool $aktif = true): Dokter
    {
        $n = ++$this->urut;
        $poli ??= Poli::forceCreate(['kode' => "P{$n}", 'nama' => "Poli Uji {$n}"]);

        return Dokter::forceCreate([
            'user_id' => null, 'poli_id' => $poli->id,
            'nama' => "Dokter Uji {$n}", 'is_active' => $aktif,
        ]);
    }

    private function buatSesi(Dokter $dokter, ?string $tanggal = null, string $status = 'aktif', int $kuota = 5): SesiAntrian
    {
        $tanggal ??= now()->toDateString();
        $this->buatJadwal($dokter, $tanggal, $kuota);

        return SesiAntrian::forceCreate([
            'poli_id' => $dokter->poli_id, 'dokter_id' => $dokter->id,
            'tanggal' => $tanggal,
            'jam_buka' => '08:00:00', 'jam_tutup' => '12:00:00',
            'kuota' => $kuota, 'nomor_terakhir' => 0, 'status' => $status,
        ]);
    }

    private function buatJadwal(
        Dokter $dokter,
        string $tanggal,
        int $kuota = 5,
        string $jamMulai = '08:00:00',
        string $jamSelesai = '12:00:00',
        bool $aktif = true,
    ): JadwalDokter {
        return JadwalDokter::forceCreate([
            'dokter_id' => $dokter->id,
            'poli_id' => $dokter->poli_id,
            'hari' => strtolower(Carbon::parse($tanggal)->locale('id')->isoFormat('dddd')),
            'jam_mulai' => $jamMulai,
            'jam_selesai' => $jamSelesai,
            'kuota' => $kuota,
            'is_active' => $aktif,
        ]);
    }

    private function payload(SesiAntrian $sesi, array $ubah = []): array
    {
        $data = [
            'poli_id' => $sesi->poli_id,
            'sesi_id' => $sesi->id,
            'tanggal' => $sesi->tanggal->toDateString(),
            'jaminan' => 'Umum',
            'keluhan' => 'demam',
        ];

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

        $response = $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($sesi))->assertCreated();

        $this->assertDatabaseHas('antrian', [
            'pasien_id' => $pasien->id, 'sesi_antrian_id' => $sesi->id,
            'poli_id' => $dokter->poli_id, 'dokter_id' => $dokter->id,
            'nomor_antrian' => 1, 'status' => 'menunggu',
        ]);
        $response->assertJsonPath('antrian.dokter', $dokter->nama);
        $this->assertDatabaseHas('sesi_antrian', ['id' => $sesi->id, 'nomor_terakhir' => 1]);
    }

    public function test_sesi_tidak_cocok_dengan_poli_atau_tanggal_ditolak(): void
    {
        $pasien = $this->buatPasien();
        $dokterA = $this->buatDokter();
        $dokterB = $this->buatDokter();
        $sesiA = $this->buatSesi($dokterA);
        $this->sebagai($pasien);

        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($sesiA, ['poli_id' => $dokterB->poli_id]))
            ->assertStatus(422);
        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($sesiA, ['tanggal' => now()->addDay()->toDateString()]))
            ->assertStatus(422);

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

        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($lewat, ['tanggal' => now()->toDateString()]))->assertStatus(422);
        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($tutup))->assertStatus(422);

        $this->assertDatabaseCount('antrian', 0);
    }

    public function test_tanggal_masa_lalu_ditolak_validasi(): void
    {
        $pasien = $this->buatPasien();
        $dokter = $this->buatDokter();
        $sesi = $this->buatSesi($dokter);
        $this->sebagai($pasien);

        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($sesi, ['tanggal' => now()->subDay()->toDateString()]))
            ->assertStatus(422)->assertJsonValidationErrors(['tanggal']);

        $this->assertDatabaseCount('antrian', 0);
    }

    public function test_pasien_tidak_bisa_daftar_dua_kali_di_sesi_yang_sama(): void
    {
        $pasien = $this->buatPasien();
        $dokter = $this->buatDokter();
        $sesi = $this->buatSesi($dokter);
        $this->sebagai($pasien);

        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($sesi))->assertCreated();
        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($sesi))->assertStatus(422);

        $this->assertDatabaseCount('antrian', 1);
    }

    public function test_kuota_penuh_ditolak_dan_pembatalan_membebaskan_kuota_tanpa_memakai_ulang_nomor(): void
    {
        $pasienA = $this->buatPasien();
        $pasienB = $this->buatPasien();
        $dokter = $this->buatDokter();
        $sesi = $this->buatSesi($dokter, null, 'aktif', 1);

        $this->sebagai($pasienA);
        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($sesi))->assertCreated();

        $this->sebagai($pasienB);
        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($sesi))->assertStatus(422);

        Antrian::where('pasien_id', $pasienA->id)->update(['status' => 'batal']);

        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($sesi))->assertCreated();
        $this->assertDatabaseHas('antrian', ['pasien_id' => $pasienB->id, 'nomor_antrian' => 2]);
    }

    public function test_nomor_antrean_mengikuti_nomor_tersimpan_jika_counter_sesi_tertinggal(): void
    {
        $pasienA = $this->buatPasien();
        $pasienB = $this->buatPasien();
        $dokter = $this->buatDokter();
        $sesi = $this->buatSesi($dokter);
        $this->sebagai($pasienA);
        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($sesi))->assertCreated();

        Antrian::where('pasien_id', $pasienA->id)->update(['nomor_antrian' => 4]);
        $sesi->update(['nomor_terakhir' => 1]);

        $this->sebagai($pasienB);
        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($sesi))
            ->assertCreated()->assertJsonPath('antrian.nomor_antrian', 5);

        $this->assertDatabaseHas('sesi_antrian', ['id' => $sesi->id, 'nomor_terakhir' => 5]);
    }

    public function test_pendaftaran_tanpa_sesi_tidak_membuat_sesi_operasional(): void
    {
        $pasien = $this->buatPasien();
        $dokter = $this->buatDokter();
        $this->buatJadwal($dokter, now()->toDateString());
        $this->sebagai($pasien);

        $this->postJson('/api/pasien/pendaftaran/daftar', [
            'poli_id' => $dokter->poli_id,
            'tanggal' => now()->toDateString(),
            'jaminan' => 'Umum',
            'keluhan' => 'demam',
        ])->assertStatus(422)->assertJsonValidationErrors(['sesi_id']);

        $this->assertDatabaseCount('sesi_antrian', 0);
    }

    public function test_jadwal_hanya_ditampilkan_untuk_poli_yang_diminta_dan_menyertakan_dokter_server(): void
    {
        $pasien = $this->buatPasien();
        $dokterA = $this->buatDokter();
        $dokterB = $this->buatDokter();
        $sesiA = $this->buatSesi($dokterA);
        $this->buatSesi($dokterB);
        $this->sebagai($pasien);

        $response = $this->getJson('/api/pasien/pendaftaran/sesi?' . http_build_query([
            'poli_id' => $dokterA->poli_id,
            'tanggal_mulai' => now()->toDateString(),
            'tanggal_selesai' => now()->addDays(6)->toDateString(),
        ]))->assertOk();

        $response->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $sesiA->id)
            ->assertJsonPath('data.0.dokter', $dokterA->nama)
            ->assertJsonMissingPath('data.0.dokter_id');
    }

    public function test_dokter_dipilih_merata_menurut_rasio_kuota_jadwal_dan_request_dokter_diabaikan(): void
    {
        $pasienA = $this->buatPasien();
        $pasienB = $this->buatPasien();
        $pasienC = $this->buatPasien();
        $dokterA = $this->buatDokter();
        $dokterB = $this->buatDokter(
            Poli::findOrFail($dokterA->poli_id)
        );
        $sesi = $this->buatSesi($dokterA, null, 'aktif', 10);
        $this->buatJadwal($dokterB, $sesi->tanggal->toDateString(), 1);

        foreach ([
            [$pasienA, $dokterA],
            [$pasienB, $dokterB],
            [$pasienC, $dokterA],
        ] as [$pasien, $expectedDokter]) {
            $this->sebagai($pasien);
            $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($sesi, [
                'dokter_id' => $expectedDokter->id === $dokterA->id ? $dokterB->id : $dokterA->id,
            ]))->assertCreated()->assertJsonPath('antrian.dokter', $expectedDokter->nama);
        }

        $antrianB = Antrian::where('pasien_id', $pasienB->id)->firstOrFail();
        $this->assertDatabaseHas('antrian', ['id' => $antrianB->id, 'dokter_id' => $dokterB->id]);
        $nomor = $antrianB->kode_antrian . '-' . str_pad((string) $antrianB->nomor_antrian, 3, '0', STR_PAD_LEFT);
        $this->getJson('/api/antrian/status?' . http_build_query(['nomor' => $nomor]))
            ->assertOk()->assertJsonPath('data.nama_dokter', $dokterB->nama);
    }

    public function test_dokter_atau_poli_nonaktif_membuat_sesi_tidak_tersedia(): void
    {
        $pasien = $this->buatPasien();
        $dokter = $this->buatDokter();
        $sesi = $this->buatSesi($dokter);
        $this->sebagai($pasien);

        $dokter->update(['is_active' => false]);
        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($sesi))->assertStatus(422);

        $dokter->update(['is_active' => true]);
        Poli::findOrFail($dokter->poli_id)->update(['is_active' => false]);
        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($sesi))->assertStatus(422);

        $this->assertDatabaseCount('antrian', 0);
    }

    public function test_jadwal_nonaktif_tidak_menampilkan_sesi_atau_menerima_pendaftaran(): void
    {
        $pasien = $this->buatPasien();
        $dokter = $this->buatDokter();
        $sesi = $this->buatSesi($dokter);
        JadwalDokter::where('dokter_id', $dokter->id)->update(['is_active' => false]);
        $this->sebagai($pasien);

        $this->getJson('/api/pasien/pendaftaran/sesi?' . http_build_query([
            'poli_id' => $dokter->poli_id,
            'tanggal_mulai' => now()->toDateString(),
            'tanggal_selesai' => now()->addDays(6)->toDateString(),
        ]))->assertOk()->assertJsonCount(0, 'data');
        $this->postJson('/api/pasien/pendaftaran/daftar', $this->payload($sesi))->assertStatus(422);

        $this->assertDatabaseCount('antrian', 0);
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