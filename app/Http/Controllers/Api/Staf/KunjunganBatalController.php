<?php

namespace App\Http\Controllers\Api\Staf;

use App\Http\Controllers\Controller;
use App\Models\Kunjungan;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * PATCH /staf/kunjungan/{kunjungan}/batal
 * Status -> 'batal'. Data tidak dihapus. Hanya dari 'menunggu' / 'dipanggil'.
 */
class KunjunganBatalController extends Controller
{
    public function __invoke(Kunjungan $kunjungan): JsonResponse
    {
        $hasil = DB::transaction(function () use ($kunjungan) {
            // Kunci baris & baca ulang: status bisa berubah (mis. bidan baru memanggil/memeriksa).
            $terbaru = Kunjungan::query()->lockForUpdate()->findOrFail($kunjungan->getKey());

            if (! in_array($terbaru->status, ['menunggu', 'dipanggil'], true)) {
                $pesan = $terbaru->status === 'batal'
                    ? 'Kunjungan ini sudah dibatalkan.'
                    : "Kunjungan yang berstatus {$terbaru->status} tidak dapat dibatalkan.";

                throw new HttpResponseException(response()->json(['message' => $pesan], 409));
            }

            $terbaru->forceFill(['status' => 'batal'])->save();

            return $terbaru;
        });

        return response()->json([
            'message' => 'Kunjungan berhasil dibatalkan.',
            'data'    => ['id' => (int) $hasil->id, 'status' => $hasil->status],
        ]);
    }
}
