<?php

namespace App\Console\Commands;

use App\Models\Dokter;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class BuatAkunDokter extends Command
{
    protected $signature = 'dokter:buat-akun {--domain=puskesmas.com : Domain email} {--dry-run : Hanya tampilkan rencana tanpa menyimpan} {--show-passwords : Tampilkan kredensial sementara pada output sensitif}';

    protected $description = 'Buat akun login (role dokter) untuk dokter yang belum punya akun';

    public function handle(): int
    {
        $domain = ltrim((string) $this->option('domain'), '@');
        $dryRun = (bool) $this->option('dry-run');
        $showPasswords = (bool) $this->option('show-passwords');

        if (! $dryRun && ! $showPasswords) {
            $this->error('Pembuatan akun dibatalkan. Gunakan --show-passwords hanya saat menjalankan langsung di terminal privat.');

            return self::FAILURE;
        }

        $dokterList = Dokter::with('poli')->whereNull('user_id')->orderBy('id')->get();

        if ($dokterList->isEmpty()) {
            $this->info('Semua dokter sudah punya akun.');
            return self::SUCCESS;
        }

        $dipakai = [];
        $baris   = [];
        $passwordTerpakai = [];

        foreach ($dokterList as $dokter) {
            $dasar    = $this->usernameDasar($dokter->nama);
            $username = $dasar;
            $n        = 2;
            while ($this->sudahDipakai($username, $domain, $dipakai)) {
                $username = $dasar . $n;
                $n++;
            }
            $dipakai[] = $username;
            $email     = $username . '@' . $domain;

            if (! $dryRun) {
                do {
                    $password = Str::random(32);
                } while (in_array($password, $passwordTerpakai, true));
                $passwordTerpakai[] = $password;

                DB::transaction(function () use ($dokter, $username, $email, $password) {
                    $user = User::create([
                        'name'      => $dokter->nama,
                        'email'     => $email,
                        'username'  => $username,
                        'password'  => Hash::make($password),
                        'role'      => 'dokter',
                        'no_hp'     => $dokter->no_hp,
                        'is_active' => $dokter->is_active,
                    ]);
                    $user->forceFill(['must_change_password' => true])->save();
                    $dokter->update(['user_id' => $user->id]);
                });
            }

            $barisDokter = [$dokter->id, $dokter->nama, $dokter->poli?->nama, $username, $email];
            if (! $dryRun) {
                $barisDokter[] = $password;
            }
            $baris[] = $barisDokter;
        }

        $header = ['ID', 'Dokter', 'Poli', 'Username', 'Email'];
        if (! $dryRun) {
            $header[] = 'Password sementara';
        }
        $this->table($header, $baris);

        if ($dryRun) {
            $this->info('[DRY RUN] Akan dibuat: ' . count($baris) . ' | Tidak ada password dibuat.');
        } else {
            $this->warn('Akun dibuat: ' . count($baris) . ' | Output memuat password sensitif; serahkan secara privat dan jangan simpan atau arahkan output ke log/file.');
        }

        return self::SUCCESS;
    }

    private function usernameDasar(string $nama): string
    {
        $nama = preg_replace('/^\s*(drg|dr)\.?\s+/i', '', $nama);
        $nama = preg_replace('/,.*$/', '', $nama);
        $slug = Str::slug(trim($nama), '.');

        return $slug !== '' ? $slug : 'dokter';
    }

    private function sudahDipakai(string $username, string $domain, array $dipakai): bool
    {
        return in_array($username, $dipakai, true)
            || User::withTrashed()->where('username', $username)->exists()
            || User::withTrashed()->where('email', $username . '@' . $domain)->exists();
    }
}