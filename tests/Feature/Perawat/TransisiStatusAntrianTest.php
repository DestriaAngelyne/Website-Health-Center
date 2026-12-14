<?php

namespace Tests\Feature\Perawat;

use App\Models\Antrian;
use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Poli;
use App\Models\SesiAntrian;
use App\Models\User;
use App\Events\AntrianDilewati;
use App\Events\AntrianDipanggil;
use App\Events\AntrianSelesai;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TransisiStatusAntrianTest extends TestCase
{
    use RefreshDatabase;

    private const SEMUA_STATUS = ['menunggu', 'dipanggil', 'skrining', 'siap_diperiksa', 'diperiksa', 'selesai', 'dilewati', 'batal'];

    private int $urut = 0;

    private ?array $dasar = null;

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
        Event::fake([AntrianDipanggil::class, AntrianSelesai::class, AntrianDilewati::class]);
    }

    private function buatAntrian(string $status = 'menunggu'): Antrian
    {
        $n = ++$this->urut;

        if ($this->dasar === null) {
            $admin = User::forceCreate([
                'name' => 'Admin Uji', 'email' => 'admin@uji.test', 'username' => null,
                'password' => 'tidak-dipakai', 'role' => 'admin', 'is_active' => true,
            ]);
            $poli = Poli::forceCreate([
                'kode' => 'UMM', 'nama' => 'Poli Umum Uji', 'singkatan' => 'F', 'is_active' => true,
            ]);
            $dokter = Dokter::forceCreate([
                'user_id' => null, 'poli_id' => $poli->id, 'nip' => 'NIP-TRN1', 'nama' => 'dr. Uji Transisi',
                'spesialis' => 'Umum', 'str_number' => 'STR-TRN1', 'no_hp' => '081200000000', 'is_active' => true,
            ]);
            $sesi = SesiAntrian::forceCreate([
                'poli_id' => $poli->id, 'dokter_id' => $dokter->id, 'tanggal' => today()->toDateString(),
                'jam_buka' => '08:00:00', 'jam_tutup' => '12:00:00', 'kuota' => 50,
                'nomor_terakhir' => 1, 'status' => 'aktif', 'dibuka_oleh' => $admin->id,
            ]);
            $this->dasar = ['admin' => $admin, 'poli' => $poli, 'dokter' => $dokter, 'sesi' => $sesi];
            Sanctum::actingAs($admin);
        }

        $pasien = Pasien::forceCreate([
            'user_id' => null, 'no_rm' => "RM-T{$n}", 'nik' => '35780101019000' . str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            'nama' => "Pasien Uji {$n}", 'no_hp' => '081234567890', 'jenis_kelamin' => 'P', 'tanggal_lahir' => '1985-05-05',
        ]);

        return Antrian::forceCreate([
            'sesi_antrian_id' => $this->dasar['sesi']->id, 'pasien_id' => $pasien->id, 'poli_id' => $this->dasar['poli']->id,
            'dokter_id' => $this->dasar['dokter']->id, 'loket_user_id' => $this->dasar['admin']->id, 'kode_antrian' => 'F',
            'nomor_antrian' => $n, 'tanggal' => today()->toDateString(), 'jenis_kunjungan' => 'baru',
            'jenis_pasien' => 'umum', 'status' => $status, 'waktu_daftar' => now(),
        ]);
    }

    private function statusDb(Antrian $a): string
    {
        return (string) Antrian::whereKey($a->id)->value('status');
    }

    private function kirim(string $aksi, int $id)
    {
        return match ($aksi) {
            'panggil' => $this->patchJson("/api/admin/antrian/{$id}/panggil"),
            'mulai'   => $this->postJson("/api/admin/antrian/mulai/{$id}"),
            'selesai' => $this->patchJson("/api/admin/antrian/{$id}/selesai"),
            'lewati'  => $this->patchJson("/api/admin/antrian/{$id}/lewati"),
        };
    }

    /** Coba aksi dari setiap status: hanya status yang diizinkan yang lolos, sisanya 422 dan status tidak berubah. */
    private function periksaAksi(string $aksi, array $diizinkan, string $hasil): void
    {
        foreach (self::SEMUA_STATUS as $status) {
            $a = $this->buatAntrian($status);
            $res = $this->kirim($aksi, $a->id);

            if (in_array($status, $diizinkan, true)) {
                $this->assertSame(200, $res->getStatusCode(), "Aksi {$aksi} dari {$status} harus lolos");
                $this->assertSame($hasil, $this->statusDb($a), "Aksi {$aksi} dari {$status} harus menjadi {$hasil}");
            } else {
                $this->assertSame(422, $res->getStatusCode(), "Aksi {$aksi} dari {$status} harus ditolak");
                $this->assertSame($status, $this->statusDb($a), "Aksi {$aksi} dari {$status} tidak boleh mengubah status");
            }
        }
    }

    public function test_alur_normal_dari_menunggu_sampai_siap_diperiksa(): void
    {
        $a = $this->buatAntrian('menunggu');

        $this->patchJson("/api/admin/antrian/{$a->id}/panggil")->assertOk();
        $this->assertSame('dipanggil', $this->statusDb($a));

        $this->postJson("/api/admin/antrian/mulai/{$a->id}")->assertOk();
        $this->assertSame('skrining', $this->statusDb($a));

        $this->patchJson("/api/admin/antrian/{$a->id}/selesai")->assertOk();
        $this->assertSame('siap_diperiksa', $this->statusDb($a));
    }

    public function test_panggil_hanya_dari_menunggu_atau_dilewati(): void
    {
        $this->periksaAksi('panggil', ['menunggu', 'dilewati'], 'dipanggil');
    }

    public function test_mulai_skrining_hanya_dari_dipanggil(): void
    {
        $this->periksaAksi('mulai', ['dipanggil'], 'skrining');
    }

    public function test_selesai_skrining_hanya_dari_skrining(): void
    {
        $this->periksaAksi('selesai', ['skrining'], 'siap_diperiksa');
    }

    public function test_transisi_ditolak_tidak_mengirim_notifikasi(): void
    {
        $a = $this->buatAntrian('selesai');

        $this->patchJson("/api/admin/antrian/{$a->id}/panggil")->assertStatus(422);

        Event::assertNotDispatched(AntrianDipanggil::class);
        $this->assertSame('selesai', $this->statusDb($a));
    }

    public function test_panggil_yang_sah_mengirim_satu_notifikasi(): void
    {
        $a = $this->buatAntrian('menunggu');

        $this->patchJson("/api/admin/antrian/{$a->id}/panggil")->assertOk();

        Event::assertDispatchedTimes(AntrianDipanggil::class, 1);
    }

    public function test_antrian_yang_tidak_ada_mendapat_404(): void
    {
        $this->buatAntrian();

        $this->patchJson('/api/admin/antrian/999999/panggil')->assertNotFound();
    }

    // ── Aksi lewati ───────────────────────────────────────────────

    public function test_lewati_hanya_dari_dipanggil(): void
    {
        $this->periksaAksi('lewati', ['dipanggil'], 'dilewati');
    }

    public function test_lewati_yang_sah_mengirim_satu_notifikasi(): void
    {
        $a = $this->buatAntrian('dipanggil');

        $this->patchJson("/api/admin/antrian/{$a->id}/lewati")->assertOk();

        Event::assertDispatchedTimes(AntrianDilewati::class, 1);
    }

    public function test_lewati_ditolak_tidak_mengirim_notifikasi_dan_tidak_mengubah_status(): void
    {
        $a = $this->buatAntrian('menunggu');

        $this->patchJson("/api/admin/antrian/{$a->id}/lewati")->assertStatus(422);

        Event::assertNotDispatched(AntrianDilewati::class);
        $this->assertSame('menunggu', $this->statusDb($a));
    }

    public function test_lewati_dua_kali_berturut_turut_hanya_sekali_berhasil(): void
    {
        $a = $this->buatAntrian('dipanggil');

        $this->patchJson("/api/admin/antrian/{$a->id}/lewati")->assertOk();
        $this->patchJson("/api/admin/antrian/{$a->id}/lewati")->assertStatus(422);

        $this->assertSame('dilewati', $this->statusDb($a));
        Event::assertDispatchedTimes(AntrianDilewati::class, 1);
    }

    public function test_lewati_antrian_yang_tidak_ada_mendapat_404(): void
    {
        $this->buatAntrian();

        $this->patchJson('/api/admin/antrian/999999/lewati')->assertNotFound();
    }
}