<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Kehamilan;
use App\Models\Pasien;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/admin/pasien/{pasien}/kehamilan
 *
 * Riwayat SEMUA kehamilan milik satu pasien (tanpa paginasi; pencarian,
 * filter, dan paginasi dikerjakan di sisi Flutter).
 *
 * Endpoint di luar CRUD -> controller sendiri dengan satu method __invoke.
 * Binding {pasien} otomatis memberi 404 bila pasien tidak ada.
 *
 * Bentuk respons (sama dengan AuthController):
 *   {
 *     "status": true,
 *     "message": "Riwayat kehamilan pasien berhasil diambil.",
 *     "data": [
 *       { "id": 1, "pasien_id": 3, "hpht": "2026-03-01",
 *         "kehamilan_ke": 2, "tanggal_berakhir": null }
 *     ]
 *   }
 *
 * tanggal_berakhir = null berarti kehamilan masih berjalan.
 */
class PasienKehamilanController extends Controller
{
    public function __invoke(Pasien $pasien): JsonResponse
    {
        // Terbaru di atas: urut HPHT turun, lalu id turun sebagai pembeda.
        $daftar = Kehamilan::query()
            ->where('pasien_id', $pasien->getKey())
            ->orderByDesc('hpht')
            ->orderByDesc('id')
            ->get();

        // Nilai kolom dibaca mentah (getRawOriginal) agar tanggal selalu
        // berformat yyyy-MM-dd apa pun cast di model.
        $data = $daftar->map(function (Kehamilan $kehamilan) {
            return [
                'id'               => (int) $kehamilan->getKey(),
                'pasien_id'        => (int) $kehamilan->getRawOriginal('pasien_id'),
                'hpht'             => $kehamilan->getRawOriginal('hpht'),
                'kehamilan_ke'     => (int) $kehamilan->getRawOriginal('kehamilan_ke'),
                'tanggal_berakhir' => $kehamilan->getRawOriginal('tanggal_berakhir'),
            ];
        })->values();

        return response()->json([
            'status'  => true,
            'message' => 'Riwayat kehamilan pasien berhasil diambil.',
            'data'    => $data,
        ]);
    }
}