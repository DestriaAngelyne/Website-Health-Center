<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ResetPasswordOtpTest extends TestCase
{
    use RefreshDatabase;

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
        Mail::fake();
    }

    private function buatOtp(string $email, string $otp = '123456'): void
    {
        DB::table('password_reset_tokens')->insert([
            'email'      => $email,
            'token'      => bcrypt($otp),
            'created_at' => now(),
        ]);
    }

    public function test_kirim_otp_tidak_membocorkan_keberadaan_email(): void
    {
        $user = User::factory()->create(['role' => 'pasien']);

        $ada   = $this->postJson('/api/auth/send-otp', ['email' => $user->email]);
        $tidak = $this->postJson('/api/auth/send-otp', ['email' => 'tidak.ada@example.com']);

        $ada->assertOk();
        $tidak->assertOk();
        $this->assertSame($ada->json(), $tidak->json());
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'tidak.ada@example.com']);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_email_tidak_terdaftar_tidak_mengirim_email(): void
    {
        $this->postJson('/api/auth/send-otp', ['email' => 'tidak.ada@example.com'])->assertOk();

        Mail::assertNothingSent();
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'tidak.ada@example.com']);
    }

    public function test_pesan_verifikasi_sama_untuk_email_tidak_terdaftar_dan_otp_salah(): void
    {
        $user = User::factory()->create(['role' => 'pasien']);
        $this->buatOtp($user->email);

        $salah = $this->postJson('/api/auth/verify-otp', ['email' => $user->email, 'otp' => '000000']);
        $tidak = $this->postJson('/api/auth/verify-otp', ['email' => 'tidak.ada@example.com', 'otp' => '000000']);

        $salah->assertStatus(400);
        $tidak->assertStatus(400);
        $this->assertSame($salah->json(), $tidak->json());
    }

    public function test_permintaan_kode_dibatasi_per_email(): void
    {
        $user = User::factory()->create(['role' => 'pasien']);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/auth/send-otp', ['email' => $user->email])->assertOk();
        }

        $this->postJson('/api/auth/send-otp', ['email' => $user->email])->assertStatus(429);

        // email tidak terdaftar diperlakukan sama
        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/auth/send-otp', ['email' => 'x@example.com'])->assertOk();
        }
        $this->postJson('/api/auth/send-otp', ['email' => 'x@example.com'])->assertStatus(429);
    }

    public function test_otp_salah_lima_kali_membatasi_tantangan_tanpa_menghapus_otp(): void
    {
        $user = User::factory()->create(['role' => 'pasien']);
        $this->buatOtp($user->email, '123456');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/verify-otp', ['email' => $user->email, 'otp' => '000000'])
                ->assertStatus(400);
        }

        // OTP benar pun ditolak setelah tantangan mencapai batas percobaan.
        $this->postJson('/api/auth/verify-otp', ['email' => $user->email, 'otp' => '123456'])
            ->assertStatus(429);
        $this->postJson('/api/auth/new-password', [
            'email' => $user->email, 'otp' => '123456',
            'password' => 'PasswordBaru123', 'password_confirmation' => 'PasswordBaru123',
        ])->assertStatus(429);
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $user->email]);
    }

    public function test_permintaan_otp_baru_memulai_batas_percobaan_tantangan_baru(): void
    {
        $user = User::factory()->create(['role' => 'pasien']);
        $this->buatOtp($user->email, '123456');
        $tokenLama = DB::table('password_reset_tokens')->where('email', $user->email)->value('token');

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/verify-otp', ['email' => $user->email, 'otp' => '000000'])
                ->assertStatus(400);
        }

        $this->postJson('/api/auth/send-otp', ['email' => $user->email])->assertOk();
        $tokenBaru = DB::table('password_reset_tokens')->where('email', $user->email)->value('token');

        $this->assertNotSame($tokenLama, $tokenBaru);
        $this->postJson('/api/auth/verify-otp', ['email' => $user->email, 'otp' => '000000'])
            ->assertStatus(400);
    }

    public function test_percobaan_otp_email_tidak_terdaftar_dibatasi_per_identitas(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/verify-otp', [
                'email' => 'tidak.ada@example.com',
                'otp' => '000000',
            ])->assertStatus(400);
        }

        $this->postJson('/api/auth/verify-otp', [
            'email' => 'tidak.ada@example.com',
            'otp' => '000000',
        ])->assertStatus(429);
    }

    public function test_reset_password_mencabut_semua_token_sanctum(): void
    {
        $user = User::factory()->create(['role' => 'pasien']);
        $user->createToken('auth_token');
        $user->createToken('perangkat_lain');
        $this->assertSame(2, $user->tokens()->count());
        $this->buatOtp($user->email, '123456');

        $this->postJson('/api/auth/new-password', [
            'email' => $user->email, 'otp' => '123456',
            'password' => 'PasswordBaru123', 'password_confirmation' => 'PasswordBaru123',
        ])->assertOk();

        $this->assertSame(0, $user->tokens()->count());
        $this->assertTrue(Hash::check('PasswordBaru123', $user->fresh()->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
    }
}