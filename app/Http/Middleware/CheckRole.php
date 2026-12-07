<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class CheckRole
{
    public function handle(Request $request, Closure $next, string ...$roles): mixed
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if (! $user->is_active) {
            return response()->json(['message' => 'Akun Anda tidak aktif. Hubungi administrator.'], 403);
        }

        if (!in_array($user->role, $roles)) {
            return response()->json([
                'message' => 'Anda tidak memiliki akses ke halaman ini.',
                'role'    => $user->role,
            ], 403);
        }

        if ($user->must_change_password
            && ! ($request->isMethod('PUT') && $request->is('api/pasien/profil/password'))) {
            return response()->json([
                'message' => 'Anda harus mengganti password terlebih dahulu.',
                'code'    => 'PASSWORD_CHANGE_REQUIRED',
            ], 403);
        }

        return $next($request);
    }
}
