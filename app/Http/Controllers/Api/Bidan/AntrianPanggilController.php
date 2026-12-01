<?php

namespace App\Http\Controllers\Api\Bidan;

use App\Http\Controllers\Controller;
use App\Models\Kunjungan;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * PATCH /api/bidan/antrian/{kunjungan}/panggil
 *
 * Memanggil pasien: status menunggu -> dipanggil, waktu_dipanggil diisi.
 *
 * Gagal:
 *   404 antrian tidak ada (findOrFail)
 *   409 antrian bukan milik hari ini, atau statusnya bukan "menunggu"
 */
class AntrianPanggilController extends Controller
{
    public function __invoke(int $kunjungan): JsonResponse
    {
        // Baris dikunci agar dua bidan yang menekan "Panggil" bersamaan
        // tidak sama-sama berhasil.
        $hasil = DB::transaction(function () use ($kunjungan) {
            $data = Kunjungan::query()->lockForUpdate()->findOrFail($kunjungan);

            if (Carbon::parse($data->tanggal)->toDateString() !== now()->toDateString()) {
                return ['galat' => 'Hanya antrian hari ini yang dapat dipanggil.'];
            }

            if ($data->status !== 'menunggu') {
                return ['galat' => 'Antrian ini tidak dapat dipanggil karena statusnya sudah "' . $data->status . '".'];
            }

            $data->status = 'dipanggil';
            $data->waktu_dipanggil = now();
            $data->save();

            return ['data' => $data->fresh()];
        });

        if (isset($hasil['galat'])) {
            return response()->json([
                'status'  => false,
                'message' => $hasil['galat'],
            ], 409);
        }

        return response()->json([
            'status'  => true,
            'message' => 'Pasien berhasil dipanggil.',
            'data'    => $hasil['data'],
        ]);
    }
}
