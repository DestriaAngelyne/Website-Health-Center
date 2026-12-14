<?php

namespace Tests\Feature\Auth;

use App\Http\Controllers\Api\Auth\LoginController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WajibGantiPasswordStafTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD_AWAL = 'PasswordAwal#2026';
    private const PASSWORD_BARU = 'PasswordBaru#2026x';

    /** Route yang harus diblokir saat wajib ganti password, per role. */
    private const RUTE_DIBLOKIR = [
        'superadmin' => '/api/superadmin/dashboard',
        'admin'      => '/api/admin/dashboard',
        'dokter'     => '/api/dokter/obat',
    ];

    /** Pengaman: RefreshDatabase menghapus semua tabel, jadi hanya boleh jalan di database khusus test. */
    protected function beforeRefreshingDatabase(): void
    {
        $nama = (string) DB::connection()->getDatabaseName();
        if (! str_ends_with($nama, '_test')) {
            throw new \RuntimeException("Test dihentikan: database '{$nama}' bukan database test (harus berakhiran _test).");
        }
    }

    private function buatUser(string $role, bool $wajibGanti): User
    {
        $tag = $wajibGanti ? 'flag' : 'biasa';

        return User::forceCreate([
            'name' => "Uji {$role} {$tag}", 'email' => "{$role}-{$tag}@uji.test", 'username' => null,
            'password' => Hash::make(self::PASSWORD_AWAL), 'role' => $role, 'is_active' => true,
            'must_change_password' => $wajibGanti,
        ]);
    }

    private function urlLogin(): string
    {
        foreach (Route::getRoutes()->getRoutes() as $rute) {
            if ($rute->getActionName() === LoginController::class . '@login') {
                return '/' . ltrim($rute->uri(), '/');
            }
        }

        $this->fail('Rute LoginController@login tidak ditemukan.');
    }

    private function dataGanti(string $lama, string $baru): array
    {
        return ['password_lama' => $lama, 'password_baru' => $baru, 'konfirmasi_password' => $baru];
    }

    public function test_staf_wajib_ganti_diblokir_sampai_mengganti_password(): void
    {
        foreach (self::RUTE_DIBLOKIR as $role => $urlDiblokir) {
            $user = $this->buatUser($role, true);
            Sanctum::actingAs($user);

            $this->getJson($urlDiblokir)
                ->assertStatus(403)->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');

            $this->putJson("/api/{$role}/profil/password", $this->dataGanti(self::PASSWORD_AWAL, self::PASSWORD_BARU))
                ->assertOk();

            $segar = $user->fresh();
            $this->assertFalse((bool) $segar->must_change_password, "Flag {$role} harus lepas setelah ganti password");
            $this->assertTrue(Hash::check(self::PASSWORD_BARU, $segar->password));

            // Setelah flag lepas, CheckRole tidak lagi memblokir dengan kode wajib ganti.
            Sanctum::actingAs($segar);
            $res = $this->getJson($urlDiblokir);
            $this->assertNotSame('PASSWORD_CHANGE_REQUIRED', $res->json('code'), "Akun {$role} masih terkunci setelah ganti password");
        }
    }

    public function test_profil_staf_bisa_dibuka_setelah_ganti_password(): void
    {
        foreach (['superadmin', 'admin'] as $role) {
            $user = $this->buatUser($role, true);
            Sanctum::actingAs($user);

            $this->getJson("/api/{$role}/profil")
                ->assertStatus(403)->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');

            $this->putJson("/api/{$role}/profil/password", $this->dataGanti(self::PASSWORD_AWAL, self::PASSWORD_BARU))
                ->assertOk();

            Sanctum::actingAs($user->fresh());
            $this->getJson("/api/{$role}/profil")->assertOk();
        }
    }

    public function test_password_lama_salah_tidak_melepas_flag(): void
    {
        foreach (['admin', 'dokter'] as $role) {
            $user = $this->buatUser($role, true);
            Sanctum::actingAs($user);

            $this->putJson("/api/{$role}/profil/password", $this->dataGanti('salah-sekali', self::PASSWORD_BARU))
                ->assertStatus(422);

            $segar = $user->fresh();
            $this->assertTrue((bool) $segar->must_change_password);
            $this->assertTrue(Hash::check(self::PASSWORD_AWAL, $segar->password));
        }
    }

    public function test_password_baru_tidak_boleh_sama_dengan_password_lama(): void
    {
        foreach (['admin', 'dokter'] as $role) {
            $user = $this->buatUser($role, true);
            Sanctum::actingAs($user);

            $this->putJson("/api/{$role}/profil/password", $this->dataGanti(self::PASSWORD_AWAL, self::PASSWORD_AWAL))
                ->assertStatus(422)
                ->assertJsonValidationErrors('password_baru');

            $this->assertTrue((bool) $user->fresh()->must_change_password);
        }
    }

    public function test_staf_tanpa_flag_tidak_terpengaruh(): void
    {
        $user = $this->buatUser('admin', false);
        Sanctum::actingAs($user);

        $this->getJson('/api/admin/profil')->assertOk();
    }

    public function test_dokter_tidak_bisa_memakai_endpoint_password_role_lain(): void
    {
        $dokter = $this->buatUser('dokter', true);
        Sanctum::actingAs($dokter);

        $this->putJson('/api/admin/profil/password', $this->dataGanti(self::PASSWORD_AWAL, self::PASSWORD_BARU))
            ->assertStatus(403);

        $this->assertTrue((bool) $dokter->fresh()->must_change_password);
    }

    public function test_redirect_login_mengikuti_flag_dan_role(): void
    {
        $url = $this->urlLogin();

        foreach (['pasien' => '/pasien/ganti-password', 'dokter' => '/ganti-password',
                  'admin' => '/ganti-password', 'superadmin' => '/ganti-password'] as $role => $tujuan) {
            $user = $this->buatUser($role, true);

            $this->postJson($url, ['email' => $user->email, 'password' => self::PASSWORD_AWAL])
                ->assertOk()
                ->assertJsonPath('user.must_change_password', true)
                ->assertJsonPath('redirect', $tujuan);
        }

        $biasa = $this->buatUser('dokter', false);
        $this->postJson($url, ['email' => $biasa->email, 'password' => self::PASSWORD_AWAL])
            ->assertOk()
            ->assertJsonPath('redirect', '/dokter/dashboard');
    }
}