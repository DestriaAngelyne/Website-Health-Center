<?php

namespace Tests\Feature\Auth;

use App\Models\Pasien;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WajibGantiPasswordTest extends TestCase
{
    use RefreshDatabase;

    private const SEMENTARA = 'SementaraKu123';
    private const BARU = 'PasswordBaru#2026';
    private const EMAIL = 'pasien@uji.test';

    /** Pengaman: RefreshDatabase menghapus semua tabel, jadi hanya boleh jalan di database khusus test. */
    protected function beforeRefreshingDatabase(): void
    {
        $nama = (string) DB::connection()->getDatabaseName();
        if (! str_ends_with($nama, '_test')) {
            throw new \RuntimeException("Test dihentikan: database '{$nama}' bukan database test (harus berakhiran _test).");
        }
    }

    private function akun(bool $wajibGanti): User
    {
        $user = User::forceCreate([
            'name' => 'Pasien Uji', 'email' => self::EMAIL, 'username' => '3578010101900009',
            'password' => self::SEMENTARA, 'role' => 'pasien', 'is_active' => true,
            'must_change_password' => $wajibGanti,
        ]);
        Pasien::forceCreate([
            'user_id' => $user->id, 'no_rm' => 'RM-W1', 'nik' => '3578010101900009',
            'nama' => 'Pasien Uji', 'jenis_kelamin' => 'L', 'tanggal_lahir' => '1990-01-01',
        ]);

        return $user;
    }

    private function gantiPayload(string $lama, string $baru): array
    {
        return ['password_lama' => $lama, 'password_baru' => $baru, 'konfirmasi_password' => $baru];
    }

    public function test_login_akun_wajib_ganti_membawa_penanda_dan_redirect_khusus(): void
    {
        $this->akun(true);

        $this->postJson('/api/auth/login', ['email' => self::EMAIL, 'password' => self::SEMENTARA])
            ->assertOk()
            ->assertJsonPath('user.must_change_password', true)
            ->assertJsonPath('redirect', '/pasien/ganti-password');
    }

    public function test_login_akun_biasa_tidak_terpengaruh(): void
    {
        $this->akun(false);

        $this->postJson('/api/auth/login', ['email' => self::EMAIL, 'password' => self::SEMENTARA])
            ->assertOk()
            ->assertJsonPath('user.must_change_password', false)
            ->assertJsonPath('redirect', '/pasien/dashboard');
    }

    public function test_akun_wajib_ganti_tidak_bisa_memakai_api_lain_secara_langsung(): void
    {
        Sanctum::actingAs($this->akun(true));

        $endpoint = [
            ['GET', '/api/pasien/profil'],
            ['PUT', '/api/pasien/profil'],
            ['GET', '/api/pasien/riwayat'],
            ['GET', '/api/pasien/antrian/hari-ini'],
            ['GET', '/api/pasien/notifikasi'],
            ['PATCH', '/api/pasien/notifikasi/baca-semua'],
            ['GET', '/api/pasien/pendaftaran/cek-antrian-aktif'],
            ['POST', '/api/pasien/pendaftaran/daftar'],
        ];
        foreach ($endpoint as [$metode, $url]) {
            $this->json($metode, $url)
                ->assertForbidden()
                ->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');
        }
    }

    public function test_endpoint_ganti_password_dan_me_tetap_bisa_dipakai(): void
    {
        Sanctum::actingAs($this->akun(true));

        // Lolos middleware: 422 datang dari validasi controller karena password lama salah.
        $this->putJson('/api/pasien/profil/password', $this->gantiPayload('salah-sekali', self::BARU))
            ->assertStatus(422);
        $this->getJson('/api/auth/me')->assertOk();
    }

    public function test_setelah_password_diganti_akses_normal_kembali(): void
    {
        $user = $this->akun(true);
        Sanctum::actingAs($user);

        $this->putJson('/api/pasien/profil/password', $this->gantiPayload(self::SEMENTARA, self::BARU))
            ->assertOk();

        $this->assertFalse((bool) $user->fresh()->must_change_password);

        // Permintaan berikutnya memakai data terbaru dari database.
        Sanctum::actingAs($user->fresh());
        $this->getJson('/api/pasien/profil')->assertOk();
    }

    public function test_password_baru_sama_dengan_sementara_ditolak_dan_penanda_tetap(): void
    {
        $user = $this->akun(true);
        Sanctum::actingAs($user);

        $this->putJson('/api/pasien/profil/password', $this->gantiPayload(self::SEMENTARA, self::SEMENTARA))
            ->assertStatus(422)->assertJsonValidationErrors(['password_baru']);

        $this->assertTrue((bool) $user->fresh()->must_change_password);
    }

    public function test_password_lama_salah_tidak_menghapus_penanda(): void
    {
        $user = $this->akun(true);
        Sanctum::actingAs($user);

        $this->putJson('/api/pasien/profil/password', $this->gantiPayload('salah-sekali', self::BARU))
            ->assertStatus(422);

        $this->assertTrue((bool) $user->fresh()->must_change_password);
    }

    public function test_me_mengembalikan_penanda_wajib_ganti_password(): void
    {
        Sanctum::actingAs($this->akun(true));

        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.must_change_password', true);
    }

    public function test_me_akun_biasa_tidak_membawa_penanda_aktif(): void
    {
        Sanctum::actingAs($this->akun(false));

        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.must_change_password', false);
    }

    public function test_akun_biasa_tetap_bisa_mengakses_api_pasien(): void
    {
        Sanctum::actingAs($this->akun(false));

        $this->getJson('/api/pasien/profil')->assertOk();
    }

    public function test_reset_lewat_otp_mengosongkan_penanda(): void
    {
        $user = $this->akun(true);
        DB::table('password_reset_tokens')->insert([
            'email' => self::EMAIL, 'token' => bcrypt('123456'), 'created_at' => now(),
        ]);

        $this->postJson('/api/auth/new-password', [
            'email' => self::EMAIL, 'otp' => '123456',
            'password' => self::BARU, 'password_confirmation' => self::BARU,
        ])->assertOk();

        $this->assertFalse((bool) $user->fresh()->must_change_password);
        $this->postJson('/api/auth/login', ['email' => self::EMAIL, 'password' => self::BARU])
            ->assertOk()->assertJsonPath('redirect', '/pasien/dashboard');
    }
}