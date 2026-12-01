<?php

namespace App\Http\Controllers\Api\Staf;

use App\Http\Controllers\Controller;
use App\Models\Kunjungan;
use Illuminate\Http\JsonResponse;

/**
 * Layar antrian / monitor ruang tunggu  ->  GET /api/staf/antrian/layar
 *
 * Semua kunjungan HARI INI tanpa paginasi, diurutkan menurut no_antrian.
 * Kunjungan berstatus "batal" tidak ditampilkan di monitor.
 * Pengelompokan (dipanggil / diperiksa / menunggu / selesai) dilakukan di Flutter.
 *
 * Respons: {"status": true, "message": "...", "data": [ ... ]}
 */
class AntrianLayarController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $daftar = Kunjungan::query()
            ->join('pasien', 'pasien.id', '=', 'kunjungan.pasien_id')
            ->where('kunjungan.tanggal', now()->toDateString())
            ->where('kunjungan.status', '!=', 'batal')
            ->select([
                'kunjungan.id',
                'kunjungan.no_antrian',
                'kunjungan.tanggal',
                'kunjungan.status',
                'kunjungan.waktu_dipanggil',
                'kunjungan.waktu_selesai',
                'pasien.nama as nama_pasien',
            ])
            ->orderBy('kunjungan.no_antrian')
            ->toBase()
            ->get();

        return response()->json([
            'status'  => true,
            'message' => 'Data layar antrian berhasil diambil.',
            'data'    => $daftar,
        ]);
    }
}
