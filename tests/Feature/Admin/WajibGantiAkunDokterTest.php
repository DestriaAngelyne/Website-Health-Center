<?php

namespace Tests\Feature\Admin;

use App\Models\Dokter;
use App\Models\Poli;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WajibGantiAkunDokterTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD_PETUGAS = 'DariPetugas#2026';

    /** Pengaman: RefreshDatabase menghapus semua tabel, jadi hanya boleh jalan di database khusus test. */
    protected function beforeRefreshingDatabase(): void
    {
        $nama = (string) DB::connection()->getDatabaseName();
        if (! str_ends_with($nama, '_test')) {
            throw new \RuntimeException("Test dihentikan: database '{$nama}' bukan database test (harus berakhiran _test).");
        }
    }

    private function buatPoli(): Poli
    {
        return Poli::forceCreate([
            'kode' => 'UMM', 'nama' => 'Poli Umum Uji', 'singkatan' => 'F', 'is_active' => true,
        ]);
    }

    private function masukSebagaiSuperadmin(): void
    {
        Sanctum::actingAs(User::forceCreate([
            'name' => 'Super Uji', 'email' => 'super@uji.test', 'username' => null,
            'password' => Hash::make('tidak-dipakai'), 'role' => 'superadmin', 'is_active' => true,
        ]));
    }

    /** Dokter yang sudah punya akun dan tidak wajib ganti password (mewakili akun lama). */
    private function buatDokterLama(Poli $poli, string $tag): Dokter
    {
        $akun = User::forceCreate([
            'name' => "dr. Lama {$tag}", 'email' => "lama{$tag}@uji.test", 'username' => "lama{$tag}",
            'password' => Hash::make('PasswordLama#2026'), 'role' => 'dokter', 'is_active' => true,
        ]);

        return Dokter::forceCreate([
            'user_id' => $akun->id, 'poli_id' => $poli->id, 'nip' => "NIP-{$tag}", 'nama' => "dr. Lama {$tag}",
            'spesialis' => 'Umum', 'str_number' => "STR-{$tag}", 'no_hp' => '081200000000', 'is_active' => true,
        ]);
    }

    private function isiForm(Poli $poli, array $tambahan = []): array
    {
        return array_merge([
            'nama' => 'dr. Uji', 'poli_id' => $poli->id, 'username' => 'dokter.uji',
            'email' => 'dokter.uji@uji.test', 'password' => '', 'is_active' => true,
        ], $tambahan);
    }

    public function test_akun_dokter_baru_wajib_ganti_dan_akun_lama_tidak_berubah(): void
    {
        $poli = $this->buatPoli();
        $lama = $this->buatDokterLama($poli, 'a');
        $this->masukSebagaiSuperadmin();

        $this->postJson('/api/superadmin/dokter', $this->isiForm($poli, ['password' => self::PASSWORD_PETUGAS]))
            ->assertCreated();

        $baru = User::where('email', 'dokter.uji@uji.test')->firstOrFail();
        $this->assertTrue((bool) $baru->must_change_password);
        $this->assertTrue(Hash::check(self::PASSWORD_PETUGAS, $baru->password));
        $this->assertFalse((bool) $lama->user->fresh()->must_change_password);
    }

    public function test_ubah_data_dokter_tanpa_password_tidak_memasang_flag(): void
    {
        $poli = $this->buatPoli();
        $dokter = $this->buatDokterLama($poli, 'a');
        $this->masukSebagaiSuperadmin();

        $this->putJson("/api/superadmin/dokter/{$dokter->id}", $this->isiForm($poli, [
            'username' => 'lamaa', 'email' => 'lamaa@uji.test',
        ]))->assertOk();

        $this->assertFalse((bool) $dokter->user->fresh()->must_change_password);
    }

    public function test_password_diubah_petugas_memasang_flag_hanya_pada_dokter_itu(): void
    {
        $poli = $this->buatPoli();
        $dokter = $this->buatDokterLama($poli, 'a');
        $lain = $this->buatDokterLama($poli, 'b');
        $this->masukSebagaiSuperadmin();

        $this->putJson("/api/superadmin/dokter/{$dokter->id}", $this->isiForm($poli, [
            'username' => 'lamaa', 'email' => 'lamaa@uji.test', 'password' => self::PASSWORD_PETUGAS,
        ]))->assertOk();

        $this->assertTrue((bool) $dokter->user->fresh()->must_change_password);
        $this->assertFalse((bool) $lain->user->fresh()->must_change_password);
    }

    public function test_perintah_buat_akun_hanya_menandai_akun_yang_baru_dibuat(): void
    {
        $poli = $this->buatPoli();
        $lama = $this->buatDokterLama($poli, 'a');
        $hashPasswordLama = $lama->user->password;
        $tanpaAkun = Dokter::forceCreate([
            'user_id' => null, 'poli_id' => $poli->id, 'nip' => 'NIP-c', 'nama' => 'dr. Tanpa Akun',
            'spesialis' => 'Umum', 'str_number' => 'STR-c', 'no_hp' => '081200000001', 'is_active' => true,
        ]);
        $tanpaAkunLain = Dokter::forceCreate([
            'user_id' => null, 'poli_id' => $poli->id, 'nip' => 'NIP-d', 'nama' => 'dr. Tanpa Akun Lain',
            'spesialis' => 'Umum', 'str_number' => 'STR-d', 'no_hp' => '081200000002', 'is_active' => true,
        ]);

        $statusTanpaPersetujuan = Artisan::call('dokter:buat-akun');
        $tanpaPersetujuan = Artisan::output();
        $this->assertNotSame(0, $statusTanpaPersetujuan);
        $this->assertStringNotContainsString('Password sementara', $tanpaPersetujuan);
        $this->assertNull($tanpaAkun->fresh()->user_id);
        $this->assertNull($tanpaAkunLain->fresh()->user_id);

        Artisan::call('dokter:buat-akun', ['--dry-run' => true]);
        $dryRun = Artisan::output();
        $this->assertStringNotContainsString('Password sementara', $dryRun);
        $this->assertNull($tanpaAkun->fresh()->user_id);
        $this->assertNull($tanpaAkunLain->fresh()->user_id);

        Artisan::call('dokter:buat-akun', ['--show-passwords' => true]);
        $output = Artisan::output();

        $akunBaru = $tanpaAkun->fresh()->user;
        $akunBaruLain = $tanpaAkunLain->fresh()->user;
        $password = $this->passwordDariOutput($output, $akunBaru->email);
        $passwordLain = $this->passwordDariOutput($output, $akunBaruLain->email);

        $this->assertTrue((bool) $akunBaru->must_change_password);
        $this->assertTrue((bool) $akunBaruLain->must_change_password);
        $this->assertNotSame($password, $passwordLain);
        $this->assertTrue(Hash::check($password, $akunBaru->password));
        $this->assertTrue(Hash::check($passwordLain, $akunBaruLain->password));
        $this->assertSame($hashPasswordLama, $lama->user->fresh()->password);
        $this->assertFalse((bool) $lama->user->fresh()->must_change_password);
    }

    private function passwordDariOutput(string $output, string $email): string
    {
        foreach (explode("\n", $output) as $line) {
            if (str_contains($line, $email)) {
                $kolom = array_values(array_filter(array_map('trim', explode('|', $line))));

                return (string) end($kolom);
            }
        }

        $this->fail("Password sementara untuk {$email} tidak ditemukan pada output.");
    }
}