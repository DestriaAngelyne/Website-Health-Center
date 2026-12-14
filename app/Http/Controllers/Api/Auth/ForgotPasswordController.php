<?php

namespace App\Http\Controllers\Api\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

class ForgotPasswordController extends Controller
{
    private const MAKS_KIRIM       = 3;    // permintaan kode per email per jendela
    private const MAKS_PERCOBAAN   = 5;    // kegagalan OTP per tantangan
    private const JENDELA_DETIK    = 600;  // 10 menit

    private const PESAN_TIDAK_VALID = 'Kode OTP salah atau sudah tidak berlaku. Silakan minta kode baru.';
    private const PESAN_TERKUNCI    = 'Terlalu banyak percobaan. Silakan coba lagi dalam beberapa menit.';

    // ── STEP 1: Kirim OTP ke email ────────────────────────────────
    public function sendOtp(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        // Batas kirim per email, berlaku sama untuk email terdaftar maupun tidak
        $kunciKirim = $this->kunciEmail('kirim', $request->email);
        if (RateLimiter::tooManyAttempts($kunciKirim, self::MAKS_KIRIM)) {
            return $this->terlaluBanyak('Terlalu banyak permintaan kode. Silakan coba lagi dalam beberapa menit.');
        }
        RateLimiter::hit($kunciKirim, self::JENDELA_DETIK);

        // Pesan generik agar keberadaan email tidak bocor
        $pesan = 'Jika email terdaftar, kode OTP telah dikirim ke email tersebut. Berlaku selama 10 menit.';

        $user = User::where('email', $request->email)->first();

        if (!$user) {
            return response()->json([
                'success' => true,
                'message' => $pesan,
            ]);
        }

        // Hapus OTP lama kalau ada
        DB::table('password_reset_tokens')
            ->where('email', $request->email)
            ->delete();

        // Generate OTP 6 digit
        $otp = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        // Simpan OTP (di-hash)
        DB::table('password_reset_tokens')->insert([
            'email'      => $request->email,
            'token'      => bcrypt($otp),
            'created_at' => Carbon::now(),
        ]);

        // Kirim email setelah response (non-blocking)
        defer(function () use ($otp, $user) {
            Mail::send(
                'emails.reset-password',
                ['otp' => $otp, 'user' => $user],
                function ($message) use ($user) {
                    $message->to($user->email)
                            ->subject('Kode OTP Reset Password - Graha Medika');
                }
            );
        });

        return response()->json([
            'success' => true,
            'message' => $pesan,
        ]);
    }

    // ── STEP 2: Verifikasi OTP ────────────────────────────────────
    public function verifyOtp(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'otp'   => 'required|string|size:6',
        ]);

        $record = DB::table('password_reset_tokens')
            ->where('email', $request->email)
            ->first();
        $kunciPercobaan = $this->kunciPercobaan($request->email, $record?->token);

        if (RateLimiter::tooManyAttempts($kunciPercobaan, self::MAKS_PERCOBAAN)) {
            return $this->terlaluBanyak(self::PESAN_TERKUNCI);
        }

        if (!$record) {
            return $this->otpGagal($kunciPercobaan);
        }

        // Cek apakah OTP sudah kadaluarsa (10 menit)
        if (Carbon::parse($record->created_at)->addMinutes(10)->isPast()) {
            DB::table('password_reset_tokens')
                ->where('email', $request->email)
                ->delete();

            return $this->otpGagal($kunciPercobaan);
        }

        // Cek apakah OTP cocok
        if (!Hash::check($request->otp, $record->token)) {
            return $this->otpGagal($kunciPercobaan);
        }

        return response()->json([
            'success' => true,
            'message' => 'Kode OTP valid.',
        ]);
    }

    // ── STEP 3: Simpan password baru ─────────────────────────────
    public function newPassword(Request $request)
    {
        $request->validate([
            'email'    => 'required|email',
            'otp'      => 'required|string|size:6',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $record = DB::table('password_reset_tokens')
            ->where('email', $request->email)
            ->first();
        $kunciPercobaan = $this->kunciPercobaan($request->email, $record?->token);

        if (RateLimiter::tooManyAttempts($kunciPercobaan, self::MAKS_PERCOBAAN)) {
            return $this->terlaluBanyak(self::PESAN_TERKUNCI);
        }

        if (!$record) {
            return $this->otpGagal($kunciPercobaan);
        }

        // Cek kadaluarsa
        if (Carbon::parse($record->created_at)->addMinutes(10)->isPast()) {
            DB::table('password_reset_tokens')
                ->where('email', $request->email)
                ->delete();

            return $this->otpGagal($kunciPercobaan);
        }

        // Cek OTP
        if (!Hash::check($request->otp, $record->token)) {
            return $this->otpGagal($kunciPercobaan);
        }

        $user = User::where('email', $request->email)->first();

        if (!$user) {
            return $this->otpGagal($kunciPercobaan);
        }

        DB::transaction(function () use ($user, $request) {
            // Update password
            $user->password = Hash::make($request->password);
            $user->must_change_password = false;
            $user->save();

            // Cabut semua sesi aktif (token Sanctum)
            $user->tokens()->delete();

            // Hapus OTP
            DB::table('password_reset_tokens')
                ->where('email', $request->email)
                ->delete();
        });

        RateLimiter::clear($kunciPercobaan);

        return response()->json([
            'success' => true,
            'message' => 'Password berhasil diubah. Silakan login.',
        ]);
    }

    // ── Helper ────────────────────────────────────────────────────
    private function kunciEmail(string $jenis, string $email): string
    {
        return $this->kunci($jenis, mb_strtolower(trim($email)));
    }

    private function kunciPercobaan(string $email, ?string $token): string
    {
        $identitas = mb_strtolower(trim($email)) . '|' . ($token ?? 'tanpa-otp');

        return $this->kunci('cek', $identitas);
    }

    private function kunci(string $jenis, string $identitas): string
    {
        return 'otp:' . $jenis . ':' . hash_hmac('sha256', $identitas, (string) config('app.key'));
    }

    private function otpGagal(string $kunci): JsonResponse
    {
        RateLimiter::hit($kunci, self::JENDELA_DETIK);

        return response()->json([
            'success' => false,
            'message' => self::PESAN_TIDAK_VALID,
        ], 400);
    }

    private function terlaluBanyak(string $pesan): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $pesan,
        ], 429);
    }
}