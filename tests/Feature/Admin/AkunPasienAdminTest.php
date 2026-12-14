<?php

namespace Tests\Feature\Admin;

use App\Models\Pasien;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AkunPasienAdminTest extends TestCase
{
    use RefreshDatabase;

    private const NIK = '3578010101900001';

    private int $urut = 0;

    /** Pengaman: RefreshDatabase menghapus semua tabel, jadi hanya boleh jalan di database khusus test. */
    protected function beforeRefreshingDatabase(): void
    {
        $nama = (string) DB::connection()->getDatabaseName();
        if (! str_ends_with($nama, '_test')) {
            throw new \RuntimeException("Test dihentikan: database '{$nama}' bukan database test (harus berakhiran _test).");
        }
    }

    private function buatUser(string $role, ?string $username = null): User
    {
        $n = ++$this->urut;

        return User::forceCreate([
            'name' => "User Uji {$n}", 'email' => "user{$n}@uji.test", 'username' => $username,
            'password' => 'tidak-dipakai', 'role' => $role, 'is_active' => true,
        ]);
    }

    private function buatPasienLama(?int $userId = null, ?string $nik = self::NIK): Pasien
    {
        $n = ++$this->urut;

        return Pasien::forceCreate([
            'user_id' => $userId, 'no_rm' => "RM-A{$n}", 'nik' => $nik, 'nama' => 'Pasien Lama',
            'no_hp' => '081234567890', 'jenis_kelamin' => 'P', 'tanggal_lahir' => '1985-05-05',
        ]);
    }

    private function url(Pasien $pasien): string
    {
        return "/api/admin/pasien/{$pasien->id}/akun";
    }

    private function payload(array $ubah = []): array
    {
        return array_merge(['email' => 'pasien.lama@uji.test', 'identitas_diperiksa' => true], $ubah);
    }

    public function test_admin_membuat_akun_dan_mengaitkan_ke_pasien_lama(): void
    {
        $pasien = $this->buatPasienLama();
        Sanctum::actingAs($this->buatUser('admin'));

        $res = $this->postJson($this->url($pasien), $this->payload())->assertCreated();

        $password = $res->json('data.password');
        $this->assertIsString($password);
        $this->assertGreaterThanOrEqual(12, strlen($password));
        $res->assertJsonPath('data.email', 'pasien.lama@uji.test')
            ->assertJsonPath('data.wajib_ganti_password', true);
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));

        $user = User::where('email', 'pasien.lama@uji.test')->firstOrFail();
        $this->assertSame('pasien', $user->role);
        $this->assertTrue($user->is_active);
        $this->assertTrue((bool) $user->must_change_password);
        $this->assertSame(self::NIK, $user->username);
        $this->assertSame($user->id, $pasien->fresh()->user_id);
        $this->assertNotSame($password, $user->getRawOriginal('password'));
        $this->assertTrue(Hash::check($password, $user->password));
        $this->assertDatabaseCount('pasien', 1);
    }

    public function test_permintaan_berurutan_untuk_pasien_yang_sama_hanya_membuat_satu_akun(): void
    {
        $pasien = $this->buatPasienLama();
        Sanctum::actingAs($this->buatUser('admin'));

        $this->postJson($this->url($pasien), $this->payload())->assertCreated();
        $akunPertama = User::where('username', self::NIK)->firstOrFail();

        $this->postJson($this->url($pasien), $this->payload([
            'email' => 'pasien.lama.kedua@uji.test',
        ]))
            ->assertStatus(422)
            ->assertJsonPath('message', 'Pasien ini sudah memiliki akun.');

        $this->assertSame(1, User::where('username', self::NIK)->where('role', 'pasien')->count());
        $this->assertSame($akunPertama->id, $pasien->fresh()->user_id);
        $this->assertSame('pasien.lama@uji.test', $akunPertama->fresh()->email);
        $this->assertDatabaseMissing('users', ['email' => 'pasien.lama.kedua@uji.test']);
    }

    public function test_akun_yang_dibuat_admin_bisa_login_dan_diarahkan_ganti_password(): void
    {
        $pasien = $this->buatPasienLama();
        Sanctum::actingAs($this->buatUser('admin'));
        $password = $this->postJson($this->url($pasien), $this->payload())->assertCreated()->json('data.password');

        // actingAs mengganti guard default ke sanctum; login sungguhan memakai guard web.
        \Illuminate\Support\Facades\Auth::shouldUse('web');
        app('auth')->forgetGuards();

        $this->postJson('/api/auth/login', ['email' => 'pasien.lama@uji.test', 'password' => $password])
            ->assertOk()
            ->assertJsonPath('user.must_change_password', true)
            ->assertJsonPath('redirect', '/pasien/ganti-password');
    }

    public function test_tanpa_konfirmasi_identitas_ditolak(): void
    {
        $pasien = $this->buatPasienLama();
        Sanctum::actingAs($this->buatUser('admin'));

        $this->postJson($this->url($pasien), $this->payload(['identitas_diperiksa' => false]))
            ->assertStatus(422)->assertJsonValidationErrors(['identitas_diperiksa']);
        $this->postJson($this->url($pasien), ['email' => 'pasien.lama@uji.test'])
            ->assertStatus(422)->assertJsonValidationErrors(['identitas_diperiksa']);

        $this->assertNull($pasien->fresh()->user_id);
        $this->assertDatabaseMissing('users', ['email' => 'pasien.lama@uji.test']);
    }

    public function test_pasien_yang_sudah_punya_akun_tidak_bisa_ditimpa(): void
    {
        $pemilik = $this->buatUser('pasien', null);
        $pasien = $this->buatPasienLama($pemilik->id);
        Sanctum::actingAs($this->buatUser('admin'));

        $this->postJson($this->url($pasien), $this->payload())->assertStatus(422);

        $this->assertSame($pemilik->id, $pasien->fresh()->user_id);
        $this->assertDatabaseMissing('users', ['email' => 'pasien.lama@uji.test']);
    }

    public function test_role_selain_admin_ditolak_dan_tanpa_login_ditolak(): void
    {
        $pasien = $this->buatPasienLama();

        $this->postJson($this->url($pasien), $this->payload())->assertUnauthorized();

        foreach (['dokter', 'pasien', 'superadmin'] as $role) {
            Sanctum::actingAs($this->buatUser($role));
            $this->postJson($this->url($pasien), $this->payload())->assertForbidden();
        }

        $this->assertNull($pasien->fresh()->user_id);
        $this->assertDatabaseMissing('users', ['email' => 'pasien.lama@uji.test']);
    }

    public function test_email_yang_sudah_dipakai_ditolak(): void
    {
        $pasien = $this->buatPasienLama();
        User::forceCreate([
            'name' => 'Pemakai Email', 'email' => 'pasien.lama@uji.test',
            'password' => 'tidak-dipakai', 'role' => 'pasien', 'is_active' => true,
        ]);
        Sanctum::actingAs($this->buatUser('admin'));

        $this->postJson($this->url($pasien), $this->payload())
            ->assertStatus(422)->assertJsonValidationErrors(['email']);

        $this->assertNull($pasien->fresh()->user_id);
    }

    public function test_nik_yang_sudah_dipakai_akun_lain_ditolak_tanpa_perubahan(): void
    {
        $pasien = $this->buatPasienLama();
        $this->buatUser('pasien', self::NIK);
        Sanctum::actingAs($this->buatUser('admin'));

        $this->postJson($this->url($pasien), $this->payload())->assertStatus(422);

        $this->assertNull($pasien->fresh()->user_id);
        $this->assertDatabaseMissing('users', ['email' => 'pasien.lama@uji.test']);
    }

    public function test_pasien_tidak_ada_mengembalikan_404(): void
    {
        Sanctum::actingAs($this->buatUser('admin'));

        $this->postJson('/api/admin/pasien/999999/akun', $this->payload())->assertNotFound();

        $this->assertDatabaseMissing('users', ['email' => 'pasien.lama@uji.test']);
    }

    public function test_kegagalan_saat_mengaitkan_membatalkan_pembuatan_akun(): void
    {
        $pasien = $this->buatPasienLama();
        Sanctum::actingAs($this->buatUser('admin'));

        Pasien::updating(function () {
            throw new \RuntimeException('simulasi gagal');
        });
        try {
            $this->postJson($this->url($pasien), $this->payload())->assertStatus(500);
        } finally {
            Pasien::flushEventListeners();
        }

        $this->assertDatabaseMissing('users', ['email' => 'pasien.lama@uji.test']);
        $this->assertNull($pasien->fresh()->user_id);
    }

    public function test_password_tidak_dicatat_di_log_dan_tidak_muncul_di_respons_lain(): void
    {
        $pasien = $this->buatPasienLama();
        Sanctum::actingAs($this->buatUser('admin'));

        Log::spy();
        $password = $this->postJson($this->url($pasien), $this->payload())->assertCreated()->json('data.password');
        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical'] as $level) {
            Log::shouldNotHaveReceived($level);
        }

        $cari = $this->getJson('/api/admin/pasien/cari?q=Pasien')->assertOk();
        $this->assertStringNotContainsString($password, (string) $cari->getContent());
        $this->assertTrue($cari->json('data.0.punya_akun'));
    }

    public function test_pencarian_pasien_menandai_pasien_yang_sudah_punya_akun(): void
    {
        $tanpa = $this->buatPasienLama(null, '3578010101900001');
        $pemilik = $this->buatUser('pasien', null);
        $dengan = $this->buatPasienLama($pemilik->id, '3578010101900002');
        Sanctum::actingAs($this->buatUser('admin'));

        $data = collect($this->getJson('/api/admin/pasien/cari?q=Pasien Lama')->assertOk()->json('data'))->keyBy('id');

        $this->assertFalse($data[$tanpa->id]['punya_akun']);
        $this->assertTrue($data[$dengan->id]['punya_akun']);
    }
}