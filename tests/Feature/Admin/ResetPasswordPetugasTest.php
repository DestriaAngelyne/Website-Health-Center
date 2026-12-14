<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\Api\Admin\UserController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RuteLaravel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ResetPasswordPetugasTest extends TestCase
{
    use RefreshDatabase;

    /** Pengaman: RefreshDatabase menghapus semua tabel, jadi hanya boleh jalan di database khusus test. */
    protected function beforeRefreshingDatabase(): void
    {
        $nama = (string) DB::connection()->getDatabaseName();
        if (! str_ends_with($nama, '_test')) {
            throw new \RuntimeException("Test dihentikan: database '{$nama}' bukan database test (harus berakhiran _test).");
        }
    }

    private function cariRute(string $aksi): RuteLaravel
    {
        foreach (Route::getRoutes()->getRoutes() as $rute) {
            if ($rute->getActionName() === UserController::class . '@' . $aksi) {
                return $rute;
            }
        }

        $this->fail("Rute UserController@{$aksi} tidak ditemukan.");
    }

    private function peranPengakses(RuteLaravel $rute): string
    {
        foreach ($rute->gatherMiddleware() as $mw) {
            if (is_string($mw) && str_starts_with($mw, 'role:')) {
                return explode(',', substr($mw, 5))[0];
            }
        }

        return 'superadmin';
    }

    private function masukSebagaiPetugas(RuteLaravel $rute): void
    {
        $petugas = User::forceCreate([
            'name' => 'Petugas Uji', 'email' => 'petugas@uji.test', 'username' => null,
            'password' => 'tidak-dipakai', 'role' => $this->peranPengakses($rute), 'is_active' => true,
        ]);
        Sanctum::actingAs($petugas);
    }

    private function buatTarget(string $role): User
    {
        return User::forceCreate([
            'name' => "Target {$role}", 'email' => "{$role}@uji.test", 'username' => null,
            'password' => 'SandiUji#2026', 'role' => $role, 'is_active' => true,
        ]);
    }

    private function uri(RuteLaravel $rute, ?int $id = null): string
    {
        $uri = $id === null ? $rute->uri() : str_replace('{id}', (string) $id, $rute->uri());

        return '/' . ltrim($uri, '/');
    }

    public function test_reset_password_pasien_oleh_petugas_wajib_ganti(): void
    {
        $rute = $this->cariRute('resetPassword');
        $this->masukSebagaiPetugas($rute);
        $pasien = $this->buatTarget('pasien');

        $res = $this->patchJson($this->uri($rute, $pasien->id), ['password' => 'SandiUji#2026']);

        $res->assertOk();
        $res->assertJsonPath('wajib_ganti', true);
        $pasien->refresh();
        $this->assertTrue((bool) $pasien->must_change_password);
        $this->assertTrue(Hash::check('SandiUji#2026', $pasien->password));
    }

    public function test_reset_password_dokter_dan_admin_oleh_petugas_wajib_ganti(): void
    {
        $rute = $this->cariRute('resetPassword');
        $this->masukSebagaiPetugas($rute);

        foreach (['dokter', 'admin'] as $role) {
            $target = $this->buatTarget($role);

            $res = $this->patchJson($this->uri($rute, $target->id), ['password' => 'SandiUji#2026']);

            $res->assertOk();
            $res->assertJsonPath('wajib_ganti', true);
            $target->refresh();
            $this->assertTrue((bool) $target->must_change_password, "Akun {$role} harus wajib ganti password");
            $this->assertTrue(Hash::check('SandiUji#2026', $target->password));
        }
    }

    public function test_reset_password_akun_sendiri_tidak_memasang_flag(): void
    {
        $rute = $this->cariRute('resetPassword');
        $this->masukSebagaiPetugas($rute);
        $diri = User::where('email', 'petugas@uji.test')->firstOrFail();

        $res = $this->patchJson($this->uri($rute, $diri->id), ['password' => 'SandiUji#2026']);

        $res->assertOk();
        $res->assertJsonPath('wajib_ganti', false);
        $this->assertFalse((bool) $diri->fresh()->must_change_password);
    }

    public function test_pembuatan_akun_pasien_oleh_petugas_wajib_ganti(): void
    {
        $rute = $this->cariRute('store');
        $this->masukSebagaiPetugas($rute);

        $this->postJson($this->uri($rute), [
            'name' => 'Pasien Baru Uji', 'email' => 'pasienbaru@uji.test',
            'password' => 'SandiUji#2026', 'role' => 'pasien',
        ])->assertCreated();

        $baru = User::where('email', 'pasienbaru@uji.test')->firstOrFail();
        $this->assertTrue((bool) $baru->must_change_password);
    }

    public function test_pembuatan_akun_admin_oleh_petugas_wajib_ganti(): void
    {
        $rute = $this->cariRute('store');
        $this->masukSebagaiPetugas($rute);

        $this->postJson($this->uri($rute), [
            'name' => 'Admin Baru Uji', 'email' => 'adminbaru@uji.test',
            'password' => 'SandiUji#2026', 'role' => 'admin',
        ])->assertCreated();

        $baru = User::where('email', 'adminbaru@uji.test')->firstOrFail();
        $this->assertTrue((bool) $baru->must_change_password);
    }
}