<?php

namespace App\Http\Controllers\Api\Staf;

use App\Http\Controllers\Controller;
use App\Models\Transaksi;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * PATCH /staf/transaksi/{transaksi}/batal
 *
 * Mengubah status transaksi lunas -> batal. Tidak bisa diurungkan, dan
 * transaksi tidak pernah dihapus/diubah (jejak keuangan tetap ada).
 * Transaksi yang sudah batal ditolak dengan 409.
 *
 * Catatan: kunjungan_id pada transaksi bersifat unik, jadi kunjungan yang
 * transaksinya dibatalkan tidak bisa dibuatkan transaksi baru.
 */
class TransaksiBatalController extends Controller
{
    public function __invoke(Transaksi $transaksi): JsonResponse
    {
        DB::transaction(function () use ($transaksi) {
            // Ambil ulang dengan kunci baris agar dua pembatalan bersamaan tidak lolos.
            $terkunci = Transaksi::query()
                ->whereKey($transaksi->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($terkunci->status === 'batal') {
                abort(409, 'Transaksi sudah dibatalkan.');
            }

            $terkunci->status = 'batal';
            $terkunci->save();
        });

        return response()->json([
            'message' => 'Transaksi berhasil dibatalkan.',
            'data'    => $transaksi->fresh(),
        ]);
    }
}