<?php

namespace App\Http\Controllers\Api\Staf;

use App\Http\Controllers\Controller;
use App\Models\DetailTransaksi;
use App\Models\Kunjungan;
use App\Models\Pasien;
use App\Models\Pengguna;
use App\Models\Transaksi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Struk pembayaran (single-action, hanya-baca).
 *
 *   GET /api/staf/struk?transaksi_id=
 *
 * Gagal: 401 belum login, 403 bukan staf, 404 transaksi tidak ditemukan,
 *        422 transaksi_id kosong / bukan angka / tidak ada di tabel transaksi.
 *
 * Bentuk respons (dibaca StrukService.dart di Flutter):
 *   {
 *     "status": true,
 *     "message": "Struk berhasil diambil.",
 *     "data": {
 *       "transaksi": { ...kolom tabel transaksi... },
 *       "detail":    [ { ...kolom tabel detail_transaksi... } ],
 *       "kunjungan": { ...kolom tabel kunjungan... },
 *       "pasien":    { ...kolom tabel pasien... },
 *       "kasir":     { id, peran_id, nama, username, no_hp, aktif }
 *     }
 *   }
 *
 * Hanya memakai model yang sudah ada (Transaksi, DetailTransaksi, Kunjungan,
 * Pasien, Pengguna). Data diambil lewat query langsung per model, jadi tidak
 * bergantung pada nama method relasi di model. Kata sandi pengguna TIDAK
 * pernah ikut terkirim.
 *
 * Transaksi berstatus 'batal' tetap dikembalikan (status ada di data) supaya
 * aplikasi bisa menampilkan struk dengan tanda "DIBATALKAN".
 */
class StrukController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $request->validate([
            'transaksi_id' => ['required', 'integer', 'exists:transaksi,id'],
        ], [
            'transaksi_id.required' => 'ID transaksi wajib diisi.',
            'transaksi_id.integer'  => 'ID transaksi harus berupa angka.',
            'transaksi_id.exists'   => 'Transaksi tidak ditemukan.',
        ]);

        $transaksi = Transaksi::find($request->integer('transaksi_id'));

        if ($transaksi === null) {
            return response()->json([
                'status'  => false,
                'message' => 'Transaksi tidak ditemukan.',
            ], 404);
        }

        // Rincian item yang dibayar (salinan nama & harga saat pembayaran).
        $detail = DetailTransaksi::where('transaksi_id', $transaksi->id)
            ->orderBy('id')
            ->get();

        // Kunjungan -> pasien (untuk nama pasien & nomor antrian).
        $kunjungan = Kunjungan::find($transaksi->kunjungan_id);
        $pasien    = $kunjungan ? Pasien::find($kunjungan->pasien_id) : null;

        // Kasir = pengguna yang mencatat. Kolom dipilih eksplisit agar
        // kata_sandi tidak ikut terkirim.
        $kasir = Pengguna::select('id', 'peran_id', 'nama', 'username', 'no_hp', 'aktif')
            ->find($transaksi->dicatat_oleh);

        // waktu_bayar dikirim apa adanya dari database ('Y-m-d H:i:s'), supaya
        // tidak berubah menjadi UTC ('...Z') dan bergeser jamnya di aplikasi.
        $dataTransaksi = $transaksi->toArray();
        $dataTransaksi['waktu_bayar'] = $transaksi->getRawOriginal('waktu_bayar');

        return response()->json([
            'status'  => true,
            'message' => 'Struk berhasil diambil.',
            'data'    => [
                'transaksi' => $dataTransaksi,
                'detail'    => $detail->toArray(),
                'kunjungan' => $kunjungan?->toArray(),
                'pasien'    => $pasien?->toArray(),
                'kasir'     => $kasir?->toArray(),
            ],
        ]);
    }
}