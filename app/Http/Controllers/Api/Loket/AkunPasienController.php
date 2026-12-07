<?php

namespace App\Http\Controllers\Api\Loket;

use App\Http\Controllers\Controller;
use App\Models\Pasien;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AkunPasienController extends Controller
{
    /**
     * POST /api/admin/pasien/{id}/akun
     * Petugas (role admin) membuatkan akun untuk pasien lama setelah memeriksa identitas langsung.
     * Password acak hanya ada di respons ini: tidak disimpan mentah dan tidak dicatat di log.
     */
    public function store(Request $request, int $id)
    {
        $request->validate([
            'email'               => 'required|email|max:255|unique:users,email',
            'identitas_diperiksa' => 'accepted',
        ], [
            'email.required'                => 'Email wajib diisi.',
            'email.email'                   => 'Format email tidak valid.',
            'email.unique'                  => 'Email sudah dipakai akun lain.',
            'identitas_diperiksa.accepted'  => 'Konfirmasi pemeriksaan identitas pasien wajib dicentang.',
        ]);

        $password = Str::password(14, symbols: false);

        $hasil = DB::transaction(function () use ($request, $id, $password) {
            $pasien = Pasien::lockForUpdate()->find($id);

            if (! $pasien) {
                return ['status' => 404, 'message' => 'Data pasien tidak ditemukan.'];
            }
            if ($pasien->user_id !== null) {
                return ['status' => 422, 'message' => 'Pasien ini sudah memiliki akun.'];
            }
            if ($pasien->nik !== null && User::withTrashed()->where('username', $pasien->nik)->exists()) {
                return ['status' => 422, 'message' => 'NIK pasien ini sudah dipakai oleh akun lain. Hubungi superadmin.'];
            }

            $user = User::create([
                'name'      => $pasien->nama,
                'email'     => $request->email,
                'username'  => $pasien->nik,
                'password'  => Hash::make($password),
                'no_hp'     => $pasien->no_hp,
                'role'      => 'pasien',
                'is_active' => true,
            ]);
            $user->forceFill(['must_change_password' => true])->save();
            $pasien->update(['user_id' => $user->id]);

            return ['status' => 201, 'pasien_id' => $pasien->id, 'nama' => $pasien->nama, 'email' => $user->email];
        });

        if ($hasil['status'] !== 201) {
            return response()->json(['message' => $hasil['message']], $hasil['status']);
        }

        return response()->json([
            'message' => 'Akun pasien berhasil dibuat. Password hanya ditampilkan sekali, berikan langsung kepada pasien.',
            'data'    => [
                'pasien_id'            => $hasil['pasien_id'],
                'nama'                 => $hasil['nama'],
                'email'                => $hasil['email'],
                'password'             => $password,
                'wajib_ganti_password' => true,
            ],
        ], 201)->header('Cache-Control', 'no-store, private')->header('Pragma', 'no-cache');
    }
}