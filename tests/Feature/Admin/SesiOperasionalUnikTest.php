<?php

namespace Tests\Feature\Admin;

use App\Models\Dokter;
use App\Models\JadwalDokter;
use App\Models\Poli;
use App\Models\SesiAntrian;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Sesi operasional bersifat per dokter: dua dokter pada poli yang sama boleh memakai
 * slot jam yang sama, masing-masing dengan antrean dan kuotanya sendiri. Yang dilarang
 * hanya sesi ganda untuk dokter yang sama pada slot yang sama.
 */
class SesiOperasionalUnikTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private int $urut = 0;

    /** Pengaman: RefreshDatabase hanya boleh memakai database yang namanya berakhiran _test. */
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
            'name' => 'Admin Sesi Uji',
            'email' => 'admin-sesi@uji.test',
            'password' => 'tidak-dipakai',
            'role' => 'admin',
            'is_active' => true,
        ]);
        Sanctum::actingAs($this->admin);
    }

    private function buatPoli(): Poli
    {
        $n = ++$this->urut;

        return Poli::forceCreate([
            'kode' => "PS{$n}",
            'nama' => "Poli Sesi {$n}",
            'is_active' => true,
        ]);
    }

    private function buatDokter(Poli $poli): Dokter
    {
        $n = ++$this->urut;

        return Dokter::forceCreate([
            'user_id' => null,
            'poli_id' => $poli->id,
            'nama' => "Dokter Sesi {$n}",
            'is_active' => true,
        ]);
    }

    private function buatJadwal(Dokter $dokter, string $jamMulai, string $jamSelesai, int $kuota = 20): JadwalDokter
    {
        return JadwalDokter::forceCreate([
            'dokter_id' => $dokter->id,
            'poli_id' => $dokter->poli_id,
            'hari' => strtolower(Carbon::today()->locale('id')->isoFormat('dddd')),
            'jam_mulai' => $jamMulai,
            'jam_selesai' => $jamSelesai,
            'kuota' => $kuota,
            'is_active' => true,
        ]);
    }

    private function bukaManual(Poli $poli, Dokter $dokter, int $kuota = 20): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/admin/sesi/buka', [
            'poli_id' => $poli->id,
            'dokter_id' => $dokter->id,
            'jam_buka' => '08:00',
            'jam_tutup' => '12:00',
            'kuota' => $kuota,
        ]);
    }

    public function test_dua_dokter_boleh_memiliki_sesi_pada_slot_jam_yang_sama(): void
    {
        $poli = $this->buatPoli();
        $dokterA = $this->buatDokter($poli);
        $dokterB = $this->buatDokter($poli);
        $this->buatJadwal($dokterA, '08:00:00', '12:00:00');
        $this->buatJadwal($dokterB, '08:00:00', '12:00:00');

        $this->bukaManual($poli, $dokterA)->assertCreated();
        $this->bukaManual($poli, $dokterB)->assertCreated();

        $sesi = SesiAntrian::where('poli_id', $poli->id)->whereDate('tanggal', today())->get();
        $this->assertCount(2, $sesi);
        $this->assertEqualsCanonicalizing(
            [$dokterA->id, $dokterB->id],
            $sesi->pluck('dokter_id')->all(),
        );
    }

    public function test_sesi_ganda_untuk_dokter_yang_sama_pada_slot_yang_sama_ditolak(): void
    {
        $poli = $this->buatPoli();
        $dokter = $this->buatDokter($poli);
        $this->buatJadwal($dokter, '08:00:00', '12:00:00');

        $this->bukaManual($poli, $dokter)->assertCreated();
        $this->bukaManual($poli, $dokter)->assertStatus(422)
            ->assertJsonPath('message', 'Sesi 08:00–12:00 untuk dokter ini sudah pernah dibuka.');

        $this->assertDatabaseCount('sesi_antrian', 1);
    }

    public function test_sesi_yang_sudah_ditutup_tidak_dapat_dibuka_ulang(): void
    {
        $poli = $this->buatPoli();
        $dokter = $this->buatDokter($poli);
        $this->buatJadwal($dokter, '08:00:00', '12:00:00');

        $this->bukaManual($poli, $dokter)->assertCreated();
        $sesi = SesiAntrian::where('poli_id', $poli->id)->firstOrFail();

        $this->patchJson("/api/admin/sesi/{$sesi->id}/tutup")->assertOk();
        $this->bukaManual($poli, $dokter)->assertStatus(422)
            ->assertJsonPath('message', 'Sesi 08:00–12:00 untuk dokter ini sudah ditutup dan tidak dapat dibuka kembali.');

        $this->assertDatabaseCount('sesi_antrian', 1);
        $this->assertDatabaseHas('sesi_antrian', ['id' => $sesi->id, 'status' => 'ditutup']);
    }

    public function test_sesi_manual_hanya_boleh_berada_pada_jadwal_aktif_dokter(): void
    {
        $poli = $this->buatPoli();
        $dokter = $this->buatDokter($poli);

        $this->bukaManual($poli, $dokter)->assertStatus(422)
            ->assertJsonPath('message', 'Dokter ini tidak memiliki jadwal aktif pada jam tersebut.');

        $this->assertDatabaseCount('sesi_antrian', 0);
    }

    public function test_buka_otomatis_membuat_sesi_untuk_setiap_dokter_yang_jadwalnya_valid(): void
    {
        $poli = $this->buatPoli();
        $dokterPagi = $this->buatDokter($poli);
        $dokterPagiLain = $this->buatDokter($poli);
        $dokterSiang = $this->buatDokter($poli);
        $this->buatJadwal($dokterSiang, '09:00:00', '13:00:00');
        $this->buatJadwal($dokterPagiLain, '08:00:00', '12:00:00');
        $this->buatJadwal($dokterPagi, '08:00:00', '12:00:00');

        $this->postJson('/api/admin/sesi/buka-semua')->assertOk()
            ->assertJsonPath('message', '3 sesi berhasil dibuka otomatis.');

        $sesi = SesiAntrian::where('poli_id', $poli->id)->orderBy('id')->get();
        $this->assertCount(3, $sesi);
        $this->assertEqualsCanonicalizing(
            [$dokterPagi->id, $dokterPagiLain->id, $dokterSiang->id],
            $sesi->pluck('dokter_id')->all(),
        );

        // Setiap dokter punya sesi dengan kuotanya sendiri.
        $this->assertSame(20, (int) $sesi->first()->kuota);

        // Jalankan lagi: tidak ada sesi baru.
        $this->postJson('/api/admin/sesi/buka-semua')->assertOk()
            ->assertJsonPath('message', '0 sesi berhasil dibuka otomatis.');
        $this->assertDatabaseCount('sesi_antrian', 3);
    }

    public function test_buka_otomatis_tidak_membuka_ulang_sesi_yang_sudah_ditutup(): void
    {
        $poli = $this->buatPoli();
        $dokter = $this->buatDokter($poli);
        $this->buatJadwal($dokter, '08:00:00', '12:00:00');

        $this->postJson('/api/admin/sesi/buka-semua')->assertOk()
            ->assertJsonPath('message', '1 sesi berhasil dibuka otomatis.');
        $sesi = SesiAntrian::where('poli_id', $poli->id)->firstOrFail();

        $this->patchJson("/api/admin/sesi/{$sesi->id}/tutup")->assertOk();
        $this->postJson('/api/admin/sesi/buka-semua')->assertOk()
            ->assertJsonPath('message', '0 sesi berhasil dibuka otomatis.');

        $this->assertDatabaseCount('sesi_antrian', 1);
        $this->assertDatabaseHas('sesi_antrian', ['id' => $sesi->id, 'status' => 'ditutup']);
    }

    public function test_schema_memakai_index_unik_per_dokter_dan_slot_bukan_per_poli_tanggal(): void
    {
        $indexes = Schema::getIndexes('sesi_antrian');

        $this->assertTrue(collect($indexes)->contains(
            fn (array $index) => $index['unique']
                && $index['columns'] === ['poli_id', 'dokter_id', 'tanggal', 'jam_buka', 'jam_tutup']
        ), 'Index unik per dokter dan slot belum ada.');

        $this->assertFalse(collect($indexes)->contains(
            fn (array $index) => $index['unique'] && $index['columns'] === ['poli_id', 'tanggal']
        ), 'Index unik (poli_id, tanggal) masih ada dan melarang sesi dua dokter pada poli yang sama.');
    }

    public function test_database_menolak_sesi_ganda_untuk_dokter_yang_sama_pada_slot_yang_sama(): void
    {
        $poli = $this->buatPoli();
        $dokterA = $this->buatDokter($poli);
        $dokterB = $this->buatDokter($poli);
        $sesi = [
            'poli_id' => $poli->id,
            'tanggal' => today()->toDateString(),
            'jam_buka' => '08:00:00',
            'jam_tutup' => '12:00:00',
            'kuota' => 20,
            'nomor_terakhir' => 0,
            'status' => 'aktif',
        ];

        // Dua dokter berbeda pada slot sama: boleh.
        SesiAntrian::forceCreate(array_merge($sesi, ['dokter_id' => $dokterA->id]));
        SesiAntrian::forceCreate(array_merge($sesi, ['dokter_id' => $dokterB->id]));
        $this->assertDatabaseCount('sesi_antrian', 2);

        // Dokter yang sama pada slot sama: ditolak database.
        $this->expectException(QueryException::class);
        SesiAntrian::forceCreate(array_merge($sesi, ['dokter_id' => $dokterA->id]));
    }
}
