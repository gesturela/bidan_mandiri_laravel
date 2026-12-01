<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthFilter
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // 1. Cek apakah token valid / user terautentikasi
        if (!$user) {
            return response()->json([
                'status'  => false,
                'message' => 'Unauthenticated. Silakan login terlebih dahulu.',
            ], 401);
        }

        // 2. Cek apakah akun pengguna masih aktif (kolom `aktif` di tabel `pengguna`)
        if (!$user->aktif) {
            $user->currentAccessToken()?->delete();

            return response()->json([
                'status'  => false,
                'message' => 'Akses ditolak. Akun Anda telah dinonaktifkan.',
            ], 403);
        }

        return $next($request);
    }
}