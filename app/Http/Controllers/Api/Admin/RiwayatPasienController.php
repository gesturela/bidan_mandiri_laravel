<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Kunjungan;
use App\Models\Pemeriksaan;
use App\Models\Pengguna;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/admin/riwayat-pasien?pasien_id=
 *
 * Riwayat kunjungan satu pasien beserta pemeriksaannya (BACA SAJA).
 * Single-action controller (satu method __invoke), sesuai konvensi routes/api.php.
 *
 * "Riwayat pasien" bukan tabel, jadi tidak ada model sendiri. Data disusun dari
 * model yang sudah ada (Kunjungan, Pemeriksaan, Pengguna) memakai query biasa,
 * tanpa menambah method / relasi apa pun di model.
 *
 * Bentuk respons (urut terbaru -> terlama, tidak berhalaman):
 *   {
 *     "status": true,
 *     "message": "Riwayat pasien berhasil diambil.",
 *     "data": [
 *       {
 *         ...kolom tabel kunjungan...,
 *         "pemeriksaan": null            // kunjungan belum diperiksa
 *                      | {
 *                          ...kolom tabel pemeriksaan...,
 *                          "pemeriksa": { id, peran_id, nama, username, no_hp, aktif } | null
 *                        }
 *       }
 *     ]
 *   }
 *
 * Gagal: 422 pasien_id kosong / tidak ada di tabel pasien.
 */
class RiwayatPasienController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        // pasien_id wajib ada & harus pasien yang benar-benar ada
        $request->validate(
            [
                'pasien_id' => ['required', 'integer', 'exists:pasien,id'],
            ],
            [
                'pasien_id.required' => 'Pasien wajib dipilih.',
                'pasien_id.integer'  => 'Pasien tidak valid.',
                'pasien_id.exists'   => 'Pasien tidak ditemukan.',
            ]
        );

        $pasienId = (int) $request->query('pasien_id');

        // 1) Seluruh kunjungan pasien, terbaru dulu
        $daftarKunjungan = Kunjungan::query()
            ->where('pasien_id', $pasienId)
            ->orderByDesc('tanggal')
            ->orderByDesc('id')
            ->get();

        // 2) Pemeriksaan untuk kunjungan-kunjungan tersebut (1 kunjungan = 1 pemeriksaan)
        $pemeriksaanPerKunjungan = Pemeriksaan::query()
            ->whereIn('kunjungan_id', $daftarKunjungan->pluck('id'))
            ->get()
            ->keyBy('kunjungan_id');

        // 3) Bidan yang memeriksa. Kolom dipilih satu per satu agar
        //    kata_sandi TIDAK PERNAH ikut terkirim.
        $bidanPerId = Pengguna::query()
            ->whereIn('id', $pemeriksaanPerKunjungan->pluck('diperiksa_oleh')->unique())
            ->get(['id', 'peran_id', 'nama', 'username', 'no_hp', 'aktif'])
            ->keyBy('id');

        // 4) Susun hasil
        $data = [];
        foreach ($daftarKunjungan as $kunjungan) {
            $baris = $kunjungan->toArray();

            $pemeriksaan = $pemeriksaanPerKunjungan->get($kunjungan->id);
            if ($pemeriksaan === null) {
                $baris['pemeriksaan'] = null;
            } else {
                $dataPemeriksaan = $pemeriksaan->toArray();
                $bidan = $bidanPerId->get($pemeriksaan->diperiksa_oleh);
                $dataPemeriksaan['pemeriksa'] = $bidan === null ? null : $bidan->toArray();
                $baris['pemeriksaan'] = $dataPemeriksaan;
            }

            $data[] = $baris;
        }

        return response()->json([
            'status'  => true,
            'message' => 'Riwayat pasien berhasil diambil.',
            'data'    => $data,
        ]);
    }
}