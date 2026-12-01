<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RoleFilter
{
    /**
     * @param  string  ...$roles  Daftar nama_peran yang diizinkan (admin, bidan, staf, owner)
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $namaPeran = $request->user()?->peran?->nama_peran;

        if (!$namaPeran || !in_array($namaPeran, $roles, true)) {
            return response()->json([
                'status'  => false,
                'message' => 'Akses ditolak. Anda tidak diizinkan mengakses endpoint ini.',
            ], 403);
        }

        return $next($request);
    }
}