<?php

namespace Tests\Feature\Auth;

use App\Models\Pasien;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RegistrasiPasienTest extends TestCase
{
    use RefreshDatabase;

    private const NIK = '3578010101900001';

    /** Pengaman: RefreshDatabase menghapus semua tabel, jadi hanya boleh jalan di database khusus test. */
    protected function beforeRefreshingDatabase(): void
    {
        $nama = (string) DB::connection()->getDatabaseName();
        if (! str_ends_with($nama, '_test')) {
            throw new \RuntimeException("Test dihentikan: database '{$nama}' bukan database test (harus berakhiran _test).");
        }
    }

    private function data(array $ubah = []): array
    {
        return array_merge([
            'name' => 'Calon Pasien', 'email' => 'calon@uji.test',
            'password' => 'KataSandi123', 'password_confirmation' => 'KataSandi123',
            'nik' => self::NIK, 'no_hp' => '081234567890',
            'tanggal_lahir' => '1990-01-01', 'jenis_kelamin' => 'L',
        ], $ubah);
    }

    private function buatPasienLama(?int $userId = null, string $nik = self::NIK, string $noRm = 'RM-LAMA-1'): Pasien
    {
        return Pasien::forceCreate([
            'user_id' => $userId, 'no_rm' => $noRm, 'nik' => $nik,
            'nama' => 'Pasien Lama', 'jenis_kelamin' => 'P', 'tanggal_lahir' => '1985-05-05',
        ]);
    }

    private function buatUser(string $email, ?string $username = null): User
    {
        return User::forceCreate([
            'name' => 'Pemilik Akun', 'email' => $email, 'username' => $username,
            'password' => 'tidak-dipakai', 'role' => 'pasien', 'is_active' => true,
        ]);
    }

    public function test_nik_pasien_lama_tanpa_akun_ditolak_dan_tidak_dikaitkan(): void
    {
        $lama = $this->buatPasienLama();

        $this->postJson('/api/auth/register', $this->data())
            ->assertStatus(422)->assertJsonValidationErrors(['nik']);

        $this->assertNull($lama->fresh()->user_id);
        $this->assertDatabaseMissing('users', ['email' => 'calon@uji.test']);
        $this->assertDatabaseCount('pasien', 1);
    }

    public function test_pasien_yang_sudah_tertaut_tidak_bisa_ditimpa_walau_username_sama_dengan_nik(): void
    {
        $pemilik = $this->buatUser('pemilik@uji.test', self::NIK);
        $lama = $this->buatPasienLama($pemilik->id);

        $this->postJson('/api/auth/register', $this->data())
            ->assertStatus(422)->assertJsonValidationErrors(['nik']);

        $this->assertSame($pemilik->id, $lama->fresh()->user_id);
        $this->assertDatabaseMissing('users', ['email' => 'calon@uji.test']);
    }

    public function test_pasien_yang_sudah_tertaut_tidak_bisa_ditimpa_walau_username_pemilik_berbeda(): void
    {
        $pemilik = $this->buatUser('pemilik@uji.test', null);
        $lama = $this->buatPasienLama($pemilik->id);

        $this->postJson('/api/auth/register', $this->data())
            ->assertStatus(422)->assertJsonValidationErrors(['nik']);

        $this->assertSame($pemilik->id, $lama->fresh()->user_id);
        $this->assertDatabaseMissing('users', ['email' => 'calon@uji.test']);
    }

    public function test_pasien_yang_sudah_dihapus_lunak_tetap_ditolak(): void
    {
        $lama = $this->buatPasienLama();
        $lama->delete();

        $this->postJson('/api/auth/register', $this->data())
            ->assertStatus(422)->assertJsonValidationErrors(['nik']);

        $this->assertDatabaseMissing('users', ['email' => 'calon@uji.test']);
    }

    public function test_pesan_penolakan_sama_untuk_semua_kasus_dan_tidak_menyebut_nik(): void
    {
        $nikA = '3578010101900001';
        $nikB = '3578010101900002';
        $nikC = '3578010101900003';

        $this->buatPasienLama(null, $nikA, 'RM-LAMA-A');
        $pemilikB = $this->buatUser('b@uji.test', $nikB);
        $this->buatPasienLama($pemilikB->id, $nikB, 'RM-LAMA-B');
        $this->buatUser('c@uji.test', $nikC);

        $pesan = [];
        foreach ([$nikA, $nikB, $nikC] as $i => $nik) {
            $res = $this->postJson('/api/auth/register', $this->data(['nik' => $nik, 'email' => "baru{$i}@uji.test"]));
            $res->assertStatus(422);
            $pesan[] = $res->json('message');
            $this->assertSame($res->json('message'), $res->json('errors.nik.0'));
            $this->assertStringNotContainsString($nik, (string) $res->getContent());
        }

        $this->assertCount(1, array_unique($pesan));
    }

    public function test_nik_baru_berhasil_dan_terhubung_ke_pasien_baru(): void
    {
        $this->postJson('/api/auth/register', $this->data())->assertCreated();

        $user = User::where('email', 'calon@uji.test')->firstOrFail();
        $this->assertSame('pasien', $user->role);
        $this->assertDatabaseHas('pasien', ['nik' => self::NIK, 'user_id' => $user->id, 'nama' => 'Calon Pasien']);
    }
}