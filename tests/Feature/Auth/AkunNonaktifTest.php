<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AkunNonaktifTest extends TestCase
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

    private function buatDokterUser(bool $aktif): User
    {
        return User::forceCreate([
            'name' => 'Dokter Uji', 'email' => 'dokter@uji.test', 'password' => 'tidak-dipakai',
            'role' => 'dokter', 'is_active' => $aktif,
        ]);
    }

    public function test_akun_nonaktif_ditolak_walau_token_masih_ada(): void
    {
        Sanctum::actingAs($this->buatDokterUser(false));

        $this->getJson('/api/dokter/dashboard')->assertForbidden();
    }

    public function test_akun_aktif_lolos_middleware_role(): void
    {
        Sanctum::actingAs($this->buatDokterUser(true));

        // Lolos middleware; 404 datang dari controller karena akun belum terhubung ke data dokter.
        $this->getJson('/api/dokter/dashboard')->assertStatus(404);
    }
}