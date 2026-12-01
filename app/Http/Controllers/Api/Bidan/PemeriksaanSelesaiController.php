<?php

namespace App\Http\Controllers\Api\Bidan;

use App\Http\Controllers\Controller;
use App\Models\Kunjungan;
use App\Models\Pemeriksaan;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * PATCH /api/bidan/pemeriksaan/{pemeriksaan}/selesai
 *
 * Menandai pemeriksaan selesai: status kunjungan menjadi 'selesai' dan
 * waktu_selesai diisi. Setelah itu kunjungan siap ditagih oleh staf.
 */
class PemeriksaanSelesaiController extends Controller
{
    public function __invoke(string $pemeriksaan): JsonResponse
    {
        $model = Pemeriksaan::query()->find((int) $pemeriksaan);
        if ($model === null) {
            return response()->json([
                'status'  => false,
                'message' => 'Pemeriksaan tidak ditemukan.',
            ], 404);
        }

        return DB::transaction(function () use ($model) {
            $kunjungan = Kunjungan::query()->lockForUpdate()->find($model->kunjungan_id);
            if ($kunjungan === null) {
                return response()->json([
                    'status'  => false,
                    'message' => 'Kunjungan pemeriksaan ini tidak ditemukan.',
                ], 404);
            }

            if ($kunjungan->status === 'selesai') {
                return response()->json([
                    'status'  => false,
                    'message' => 'Pemeriksaan sudah ditandai selesai.',
                ], 409);
            }
            if ($kunjungan->status === 'batal') {
                return response()->json([
                    'status'  => false,
                    'message' => 'Kunjungan sudah dibatalkan, pemeriksaan tidak bisa diselesaikan.',
                ], 409);
            }

            $kunjungan->forceFill([
                'status'        => 'selesai',
                'waktu_selesai' => now(),
            ])->save();

            return response()->json([
                'status'  => true,
                'message' => 'Pemeriksaan ditandai selesai.',
            ]);
        });
    }
}
