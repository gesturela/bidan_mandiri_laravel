<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Pengguna;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Aktifkan / nonaktifkan akun  ->  PATCH /api/admin/pengguna/{pengguna}/aktif
 * Body: { "aktif": true|false }
 */
class PenggunaAktifController extends Controller
{
    public function __invoke(Request $request, Pengguna $pengguna): JsonResponse
    {
        $data = $request->validate([
            'aktif' => ['required', 'boolean'],
        ], [
            'aktif.required' => 'Status akun wajib diisi.',
            'aktif.boolean'  => 'Status akun tidak valid.',
        ]);

        $aktif = filter_var($data['aktif'], FILTER_VALIDATE_BOOLEAN);

        if (! $aktif && $pengguna->id === $request->user()->id) {
            return response()->json([
                'message' => 'Anda tidak dapat menonaktifkan akun Anda sendiri.',
            ], 403);
        }

        $pengguna->aktif = $aktif;
        $pengguna->save();

        // Akun nonaktif langsung keluar dari semua perangkat.
        if (! $aktif) {
            $pengguna->tokens()->delete();
        }

        return response()->json([
            'status'  => true,
            'message' => $aktif ? 'Akun diaktifkan.' : 'Akun dinonaktifkan.',
            'data'    => ['id' => $pengguna->id, 'aktif' => $aktif],
        ]);
    }
}