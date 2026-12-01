<?php

namespace App\Http\Controllers\Api\Admin;


use App\Http\Controllers\Controller;
use App\Models\Pengguna;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Reset kata sandi oleh admin  ->  PATCH /api/admin/pengguna/{pengguna}/reset-password
 * Body: { "kata_sandi": "minimal 8 karakter" }
 */
class PenggunaResetPasswordController extends Controller
{
    public function __invoke(Request $request, Pengguna $pengguna): JsonResponse
    {
        $data = $request->validate([
            'kata_sandi' => ['required', 'string', 'min:8', 'max:255'],
        ], [
            'kata_sandi.required' => 'Kata sandi baru wajib diisi.',
            'kata_sandi.min'      => 'Kata sandi minimal 8 karakter.',
        ]);

        $pengguna->kata_sandi = Hash::make($data['kata_sandi']);
        $pengguna->save();

        // Paksa login ulang di semua perangkat, kecuali sesi admin yang sedang
        // melakukan reset (bila ia mereset akunnya sendiri).
        $tokenSaatIni = $request->user()->id === $pengguna->id
            ? $request->user()->currentAccessToken()?->id
            : null;

        $pengguna->tokens()
            ->when($tokenSaatIni, fn ($q) => $q->where('id', '!=', $tokenSaatIni))
            ->delete();

        return response()->json([
            'status'  => true,
            'message' => 'Kata sandi berhasil direset.',
        ]);
    }
}