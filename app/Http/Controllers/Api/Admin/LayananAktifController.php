<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Layanan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Aktif / nonaktif layanan.
 *
 *   PATCH /api/admin/layanan/{id}/aktif
 *   body  : { "aktif": true|false }   (opsional; bila kosong, status dibalik)
 */
class LayananAktifController extends Controller
{
    public function __invoke(Request $request, string $id): JsonResponse
    {
        $layanan = Layanan::find($id);
        if ($layanan === null) {
            return response()->json([
                'status'  => false,
                'message' => 'Layanan tidak ditemukan.',
            ], 404);
        }

        $data = $request->validate(
            ['aktif' => ['sometimes', 'boolean']],
            ['aktif.boolean' => 'Status aktif harus benar atau salah.']
        );

        $layanan->aktif = array_key_exists('aktif', $data)
            ? $data['aktif']
            : ! $layanan->aktif;
        $layanan->save();

        return response()->json([
            'status'  => true,
            'message' => $layanan->aktif
                ? 'Layanan berhasil diaktifkan.'
                : 'Layanan berhasil dinonaktifkan.',
            'data'    => [
                'id'           => (int) $layanan->id,
                'nama_layanan' => $layanan->nama_layanan,
                'tarif'        => (float) $layanan->tarif,
                'aktif'        => (bool) $layanan->aktif,
            ],
        ]);
    }
}