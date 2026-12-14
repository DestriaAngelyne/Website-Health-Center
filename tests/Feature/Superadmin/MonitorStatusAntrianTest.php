<?php

namespace Tests\Feature\Superadmin;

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

class MonitorStatusAntrianTest extends TestCase
{
    use RefreshDatabase;

    private const SEMUA_TUJUAN = ['dipanggil', 'skrining', 'siap_diperiksa', 'diperiksa', 'selesai', 'dilewati', 'batal'];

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

    private function buatAntrian(
        string $status,
        ?string $catatanDokter = null,
        string $jenisPasien = 'umum',
        string $jenisKunjungan = 'baru',
    ): Antrian
    {
        $n = ++$this->urut;

        if ($this->dasar === null) {
            $admin = User::forceCreate([
                'name' => 'Superadmin Uji', 'email' => 'superadmin@uji.test', 'username' => null,
                'password' => 'tidak-dipakai', 'role' => 'superadmin', 'is_active' => true,
            ]);
            $poli = Poli::forceCreate([
                'kode' => 'UMM', 'nama' => 'Poli Umum Uji', 'singkatan' => 'F', 'is_active' => true,
            ]);
            $dokter = Dokter::forceCreate([
                'user_id' => null, 'poli_id' => $poli->id, 'nip' => 'NIP-MON1', 'nama' => 'dr. Uji Monitor',
                'spesialis' => 'Umum', 'str_number' => 'STR-MON1', 'no_hp' => '081200000000', 'is_active' => true,
            ]);
            $sesi = SesiAntrian::forceCreate([
                'poli_id' => $poli->id, 'dokter_id' => $dokter->id, 'tanggal' => today()->toDateString(),
                'jam_buka' => '08:00:00', 'jam_tutup' => '12:00:00', 'kuota' => 100,
                'nomor_terakhir' => 1, 'status' => 'aktif', 'dibuka_oleh' => $admin->id,
            ]);
            $this->dasar = ['admin' => $admin, 'poli' => $poli, 'dokter' => $dokter, 'sesi' => $sesi];
            Sanctum::actingAs($admin);
        }

        $pasien = Pasien::forceCreate([
            'user_id' => null, 'no_rm' => "RM-M{$n}", 'nik' => '35780101019000' . str_pad((string) $n, 2, '0', STR_PAD_LEFT),
            'nama' => "Pasien Uji {$n}", 'no_hp' => '081234567890', 'jenis_kelamin' => 'P', 'tanggal_lahir' => '1985-05-05',
        ]);

        return Antrian::forceCreate([
            'sesi_antrian_id' => $this->dasar['sesi']->id, 'pasien_id' => $pasien->id, 'poli_id' => $this->dasar['poli']->id,
            'dokter_id' => $this->dasar['dokter']->id, 'loket_user_id' => $this->dasar['admin']->id, 'kode_antrian' => 'F',
            'nomor_antrian' => $n, 'tanggal' => today()->toDateString(), 'jenis_kunjungan' => $jenisKunjungan,
            'jenis_pasien' => $jenisPasien, 'status' => $status, 'catatan_dokter' => $catatanDokter, 'waktu_daftar' => now(),
        ]);
    }

    public function test_monitor_menggunakan_jenis_pasien_untuk_label_jaminan(): void
    {
        $umum = $this->buatAntrian('menunggu', null, 'umum', 'lama');
        $bpjs = $this->buatAntrian('menunggu', null, 'bpjs', 'baru');

        $antrian = collect(
            $this->getJson('/api/superadmin/antrian/monitor')->assertOk()->json('data.antrian')
        )->keyBy('id');

        $this->assertSame('Umum', $antrian->get($umum->id)['jaminan']);
        $this->assertSame('BPJS', $antrian->get($bpjs->id)['jaminan']);
    }

    private function statusDb(Antrian $a): string
    {
        return (string) Antrian::whereKey($a->id)->value('status');
    }

    private function kirim(int $id, string $status)
    {
        return $this->patchJson("/api/superadmin/antrian/{$id}/status", ['status' => $status]);
    }

    public function test_status_selesai_dan_batal_tidak_bisa_diubah(): void
    {
        foreach (['selesai', 'batal'] as $final) {
            foreach (self::SEMUA_TUJUAN as $tujuan) {
                $a = $this->buatAntrian($final, 'Catatan dokter');
                $res = $this->kirim($a->id, $tujuan);

                $this->assertSame(422, $res->getStatusCode(), "Perubahan dari {$final} ke {$tujuan} harus ditolak");
                $res->assertJsonPath('message', 'Status selesai atau batal bersifat final dan tidak bisa diubah.');
                $this->assertSame($final, $this->statusDb($a), "Status {$final} tidak boleh berubah ke {$tujuan}");
            }
        }
    }

    public function test_selesai_ditolak_jika_asal_bukan_diperiksa(): void
    {
        foreach (['menunggu', 'dipanggil', 'skrining', 'siap_diperiksa', 'dilewati'] as $asal) {
            $a = $this->buatAntrian($asal, 'Catatan dokter');
            $res = $this->kirim($a->id, 'selesai');

            $this->assertSame(422, $res->getStatusCode(), "Selesai dari {$asal} harus ditolak");
            $res->assertJsonPath('message', 'Status selesai hanya bisa ditetapkan dari status diperiksa.');
            $this->assertSame($asal, $this->statusDb($a), "Status {$asal} tidak boleh berubah");
        }
    }

    public function test_selesai_ditolak_jika_catatan_dokter_kosong(): void
    {
        foreach ([null, '', '   '] as $catatan) {
            $a = $this->buatAntrian('diperiksa', $catatan);
            $res = $this->kirim($a->id, 'selesai');

            $this->assertSame(422, $res->getStatusCode(), 'Selesai tanpa catatan dokter harus ditolak');
            $res->assertJsonPath('message', 'Status selesai memerlukan catatan dokter yang sudah terisi.');
            $this->assertSame('diperiksa', $this->statusDb($a));
        }
    }

    public function test_selesai_berhasil_dari_diperiksa_dengan_catatan(): void
    {
        $a = $this->buatAntrian('diperiksa', 'Pasien sehat');

        $this->kirim($a->id, 'selesai')->assertOk()->assertJsonPath('message', 'Status diperbarui.');

        $this->assertSame('selesai', $this->statusDb($a));
        $this->assertNotNull(Antrian::whereKey($a->id)->value('waktu_selesai'));
        Event::assertDispatchedTimes(AntrianSelesai::class, 1);
    }

    public function test_koreksi_status_non_final_tetap_diizinkan(): void
    {
        $tujuan = ['dipanggil', 'skrining', 'siap_diperiksa', 'diperiksa', 'dilewati', 'batal'];

        foreach (['menunggu', 'dipanggil', 'skrining', 'siap_diperiksa', 'diperiksa', 'dilewati'] as $asal) {
            foreach ($tujuan as $ke) {
                $a = $this->buatAntrian($asal);
                $res = $this->kirim($a->id, $ke);

                $this->assertSame(200, $res->getStatusCode(), "Koreksi dari {$asal} ke {$ke} harus diizinkan");
                $this->assertSame($ke, $this->statusDb($a), "Status harus menjadi {$ke}");
            }
        }
    }

    public function test_permintaan_ditolak_tidak_mengubah_status_dan_tidak_mengirim_notifikasi(): void
    {
        $belumPeriksa = $this->buatAntrian('menunggu', 'Catatan dokter');
        $this->kirim($belumPeriksa->id, 'selesai')->assertStatus(422);

        $sudahSelesai = $this->buatAntrian('selesai', 'Catatan dokter');
        $this->kirim($sudahSelesai->id, 'dipanggil')->assertStatus(422);

        $this->assertSame('menunggu', $this->statusDb($belumPeriksa));
        $this->assertSame('selesai', $this->statusDb($sudahSelesai));
        Event::assertNotDispatched(AntrianSelesai::class);
        Event::assertNotDispatched(AntrianDipanggil::class);
    }
}
